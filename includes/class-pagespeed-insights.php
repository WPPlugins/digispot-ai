<?php
/**
 * PageSpeed Insights helpers (API key + runPagespeed client).
 *
 * Key resolution order:
 * 1. DIGISPOT_PSI_API_KEY constant (wp-config override)
 * 2. digispot_psi_api_key option (Settings → PageSpeed)
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Resolve the PageSpeed Insights API key.
 *
 * @return string Empty when not configured.
 */
function digispot_get_psi_api_key() {
	if ( defined( 'DIGISPOT_PSI_API_KEY' ) && '' !== (string) DIGISPOT_PSI_API_KEY ) {
		return (string) DIGISPOT_PSI_API_KEY;
	}

	$option = get_option( 'digispot_psi_api_key', '' );
	return is_string( $option ) ? trim( $option ) : '';
}

/**
 * Shared PageSpeed Insights v5 client.
 *
 * @see https://developers.google.com/speed/docs/insights/rest
 */
class Digispot_PageSpeed_Insights {

	const CACHE_TTL = HOUR_IN_SECONDS;

	/**
	 * Analyze a public URL via runPagespeed.
	 *
	 * @param string $url      Absolute URL.
	 * @param string $strategy mobile|desktop.
	 * @param bool   $force    Bypass cache.
	 * @param int    $timeout  HTTP timeout seconds.
	 * @return array{status:string,message?:string,data?:array}
	 */
	public static function analyze( $url, $strategy = 'mobile', $force = false, $timeout = 60 ) {
		$url      = esc_url_raw( $url );
		$strategy = ( 'desktop' === $strategy ) ? 'desktop' : 'mobile';
		$timeout  = max( 10, min( 90, (int) $timeout ) );

		if ( empty( $url ) ) {
			return array(
				'status'  => 'error',
				'message' => __( 'No URL to analyze.', 'digispot-ai' ),
			);
		}

		$api_key = digispot_get_psi_api_key();
		if ( '' === $api_key ) {
			return array(
				'status'  => 'no_key',
				'message' => __( 'Add a PageSpeed Insights API key in Settings → PageSpeed.', 'digispot-ai' ),
			);
		}

		$cache_key = 'digispot_psi_v2_' . md5( $url . '|' . $strategy );
		if ( ! $force ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && isset( $cached['status'] ) && 'ok' === $cached['status'] ) {
				$cached['cached'] = true;
				return $cached;
			}
		}

		$api_url = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';
		$request_url = add_query_arg(
			array(
				'url'      => $url,
				'key'      => $api_key,
				'category' => 'performance',
				'strategy' => $strategy,
			),
			$api_url
		);

		$response = wp_remote_get(
			$request_url,
			array(
				'timeout' => $timeout,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'status'  => 'error',
				'message' => $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || ! is_array( $body ) ) {
			$api_message = '';
			if ( is_array( $body ) && isset( $body['error']['message'] ) ) {
				$api_message = (string) $body['error']['message'];
			}
			return array(
				'status'  => 'error',
				'message' => $api_message
					? sprintf( /* translators: 1: HTTP status, 2: API message */ __( 'PageSpeed API HTTP %1$d: %2$s', 'digispot-ai' ), $code, $api_message )
					: sprintf( /* translators: %d: HTTP status */ __( 'PageSpeed API returned HTTP %d', 'digispot-ai' ), $code ),
			);
		}

		if ( empty( $body['lighthouseResult']['audits'] ) ) {
			return array(
				'status'  => 'error',
				'message' => __( 'PageSpeed API response missing audit data.', 'digispot-ai' ),
			);
		}

		$parsed = self::parse_response( $body, $url, $strategy );
		$result = array(
			'status'     => 'ok',
			'cached'     => false,
			'fetched_at' => gmdate( 'c' ),
			'data'       => $parsed,
		);

		set_transient( $cache_key, $result, self::CACHE_TTL );

		return $result;
	}

	/**
	 * Normalize a PSI v5 payload for UI + audit checkers.
	 *
	 * @param array  $body     Decoded API JSON.
	 * @param string $url      Analyzed URL.
	 * @param string $strategy mobile|desktop.
	 * @return array
	 */
	public static function parse_response( array $body, $url, $strategy ) {
		$audits = $body['lighthouseResult']['audits'];

		$num = static function ( $key, $divisor = 1 ) use ( $audits ) {
			if ( ! isset( $audits[ $key ]['numericValue'] ) || ! is_numeric( $audits[ $key ]['numericValue'] ) ) {
				return null;
			}
			return $audits[ $key ]['numericValue'] / $divisor;
		};

		$perf_score = null;
		if ( isset( $body['lighthouseResult']['categories']['performance']['score'] )
			&& is_numeric( $body['lighthouseResult']['categories']['performance']['score'] ) ) {
			$perf_score = (int) round( $body['lighthouseResult']['categories']['performance']['score'] * 100 );
		}

		// WordPress-useful lab set (homepage only). Full CrUX / multi-URL → Digispot Cloud.
		return array(
			'url'               => $url,
			'strategy'          => $strategy,
			'performance_score' => $perf_score,
			'lcp'               => $num( 'largest-contentful-paint', 1000 ),
			'inp'               => $num( 'interaction-to-next-paint' ),
			'fid'               => $num( 'max-potential-fid' ),
			'cls'               => $num( 'cumulative-layout-shift' ),
			'fcp'               => $num( 'first-contentful-paint', 1000 ),
			'tbt'               => $num( 'total-blocking-time' ),
			'si'                => $num( 'speed-index', 1000 ),
			'tti'               => $num( 'interactive', 1000 ),
			'opportunities'     => self::top_opportunities( $audits, 5 ),
		);
	}

	/**
	 * Top Lighthouse opportunities by estimated savings (ms).
	 *
	 * @param array $audits Lighthouse audits map.
	 * @param int   $limit  Max items.
	 * @return array<int,array{id:string,title:string,display:string,savings_ms:float|null}>
	 */
	private static function top_opportunities( array $audits, $limit = 5 ) {
		$ops = array();

		foreach ( $audits as $id => $audit ) {
			if ( ! is_array( $audit ) ) {
				continue;
			}
			$details = isset( $audit['details'] ) && is_array( $audit['details'] ) ? $audit['details'] : array();
			if ( ( $details['type'] ?? '' ) !== 'opportunity' ) {
				continue;
			}
			$savings = isset( $details['overallSavingsMs'] ) && is_numeric( $details['overallSavingsMs'] )
				? (float) $details['overallSavingsMs']
				: 0.0;
			if ( $savings <= 0 ) {
				continue;
			}
			$ops[] = array(
				'id'         => (string) $id,
				'title'      => isset( $audit['title'] ) ? (string) $audit['title'] : (string) $id,
				'display'    => isset( $audit['displayValue'] ) ? (string) $audit['displayValue'] : '',
				'savings_ms' => $savings,
			);
		}

		usort(
			$ops,
			static function ( $a, $b ) {
				return ( $b['savings_ms'] ?? 0 ) <=> ( $a['savings_ms'] ?? 0 );
			}
		);

		return array_slice( $ops, 0, max( 1, (int) $limit ) );
	}
}
