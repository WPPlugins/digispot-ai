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
/**
 * Where PageSpeed data can come from: 'google_key' (own API key, own quota),
 * 'digispot' (the connected Digispot account's free lookup), or '' (neither).
 * An explicit key always wins so users keep their own quota when they set one.
 */
function digispot_pagespeed_source() {
	if ( '' !== digispot_get_psi_api_key() ) {
		return 'google_key';
	}
	if ( class_exists( 'Digispot_Cloud_Client' ) && ( new Digispot_Cloud_Client() )->is_connected() ) {
		return 'digispot';
	}
	return '';
}

/** True when a PageSpeed run is possible through either source. */
function digispot_pagespeed_available() {
	return '' !== digispot_pagespeed_source();
}

class Digispot_PageSpeed_Insights {

	const CACHE_TTL = HOUR_IN_SECONDS;

	/** How long a good measurement stands in when PageSpeed fails. */
	const LAST_GOOD_TTL = 7 * DAY_IN_SECONDS;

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
		$result = self::fetch( $url, $strategy, $force, $timeout );
		if ( 'ok' === ( $result['status'] ?? '' ) && empty( $result['cached'] ) ) {
			set_transient( self::last_good_key( $url, $strategy ), $result, self::LAST_GOOD_TTL );
		}
		return $result;
	}

	/**
	 * The last successful measurement of a URL (up to LAST_GOOD_TTL old), for
	 * when PageSpeed doesn't answer now. Null when there is none.
	 *
	 * @param string $url      URL.
	 * @param string $strategy mobile|desktop.
	 * @return array|null
	 */
	public static function last_good( $url, $strategy = 'mobile' ) {
		$hit = get_transient( self::last_good_key( $url, $strategy ) );
		return is_array( $hit ) && 'ok' === ( $hit['status'] ?? '' ) ? $hit : null;
	}

	private static function last_good_key( $url, $strategy ) {
		return 'digispot_psi_last_' . md5( esc_url_raw( $url ) . '|' . ( 'desktop' === $strategy ? 'desktop' : 'mobile' ) );
	}

	/** Seconds before each background retry (then it gives up until the next audit). */
	const RETRY_DELAYS = array( 2 * MINUTE_IN_SECONDS, 10 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS );

	/**
	 * PageSpeed didn't answer during an audit (it often needs 15-40 s, longer
	 * than an audit batch can wait): measure again in the background with a
	 * full timeout, then re-audit the page. One pending retry per URL.
	 *
	 * @param string $url     URL.
	 * @param int    $post_id Page to re-audit once measured (0: none).
	 * @param int    $attempt 1-based attempt number.
	 */
	public static function schedule_retry( $url, $post_id = 0, $attempt = 1 ) {
		$attempt = max( 1, (int) $attempt );
		if ( $attempt > count( self::RETRY_DELAYS ) ) {
			return false;
		}
		$lock = 'digispot_psi_retry_' . md5( (string) $url );
		if ( 1 === $attempt && get_transient( $lock ) ) {
			return false;
		}
		set_transient( $lock, 1, self::RETRY_DELAYS[ $attempt - 1 ] + 10 * MINUTE_IN_SECONDS );
		return (bool) wp_schedule_single_event( time() + self::RETRY_DELAYS[ $attempt - 1 ], 'digispot_psi_retry', array( (string) $url, (int) $post_id, $attempt ) );
	}

	/**
	 * Measure a URL once in the background with the full timeout, so the next request finds a
	 * last measurement (the desktop snapshot; mobile goes through schedule_retry()). One per
	 * URL and strategy at a time.
	 *
	 * @param string $url      URL.
	 * @param string $strategy mobile|desktop.
	 * @return bool Whether a measurement is pending.
	 */
	public static function measure_later( $url, $strategy ) {
		$strategy = 'desktop' === $strategy ? 'desktop' : 'mobile';
		$args     = array( (string) $url, $strategy );
		if ( wp_next_scheduled( 'digispot_psi_measure', $args ) ) {
			return true;
		}
		return (bool) wp_schedule_single_event( time() + 5, 'digispot_psi_measure', $args );
	}

	/** Cron: the measurement measure_later() booked. */
	public static function measure( $url, $strategy ) {
		self::analyze( (string) $url, (string) $strategy, true, 60 );
	}

	/**
	 * Cron: one background measurement.
	 *
	 * @param string $url     URL.
	 * @param int    $post_id Page to re-audit.
	 * @param int    $attempt Attempt number.
	 */
	public static function retry( $url, $post_id = 0, $attempt = 1 ) {
		$result = self::analyze( (string) $url, 'mobile', true, 60 );
		if ( 'ok' === ( $result['status'] ?? '' ) ) {
			delete_transient( 'digispot_psi_retry_' . md5( (string) $url ) );
			if ( $post_id && get_post( $post_id ) ) {
				require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-async-handler.php';
				( new Digispot_SEO_Async_Handler() )->queue_analysis( (int) $post_id, 4 );
			}
			return;
		}
		if ( 'no_key' === ( $result['status'] ?? '' ) || ! self::schedule_retry( $url, $post_id, (int) $attempt + 1 ) ) {
			delete_transient( 'digispot_psi_retry_' . md5( (string) $url ) );
		}
	}

	/** One measurement (cache, own Google key, or the Digispot account). */
	private static function fetch( $url, $strategy, $force, $timeout ) {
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
			// No own key: the connected Digispot account runs it through the server's key.
			if ( 'digispot' === digispot_pagespeed_source() && class_exists( 'Digispot_Cloud_Lookups' ) ) {
				return ( new Digispot_Cloud_Lookups() )->pagespeed( $url, $strategy, $force, $timeout );
			}
			return array(
				'status'  => 'no_key',
				'message' => __( 'Connect your Digispot account or add a PageSpeed Insights API key in Settings → PageSpeed.', 'digispot-ai' ),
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
			'source'     => 'google_key',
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
			'lcp_element'       => self::lcp_element( $audits ),
		);
	}

	/**
	 * The Largest Contentful Paint element from a Lighthouse result, or null.
	 *
	 * Lighthouse renamed these audits over time; both sets are read:
	 * - up to v12: largest-contentful-paint-element (a table, or since v10 a
	 *   list whose first table holds the node), lcp-lazy-loaded and
	 *   prioritize-lcp-image (which carries the image URL);
	 * - v12+: lcp-discovery-insight (a checklist with priorityHinted and
	 *   eagerlyLoaded, plus the node) and lcp-breakdown-insight (node only).
	 *
	 * @param array $audits Lighthouse audits map.
	 * @return array{type:string,url:string,selector:string,snippet:string,is_lazy:bool,has_priority:bool}|null
	 */
	public static function lcp_element( array $audits ) {
		$node      = null;
		$checklist = null;
		foreach ( array( 'lcp-discovery-insight', 'lcp-breakdown-insight', 'lcp-phases-insight', 'largest-contentful-paint-element' ) as $id ) {
			$details = $audits[ $id ]['details'] ?? null;
			if ( ! is_array( $details ) ) {
				continue;
			}
			foreach ( self::detail_nodes( $details ) as $found ) {
				if ( 'checklist' === $found['kind'] && null === $checklist ) {
					$checklist = $found['value'];
				} elseif ( 'node' === $found['kind'] && null === $node ) {
					$node = $found['value'];
				}
			}
		}
		if ( ! $node ) {
			return null;
		}
		$snippet = (string) ( $node['snippet'] ?? '' );
		$url     = '';
		foreach ( (array) ( $audits['prioritize-lcp-image']['details']['items'] ?? array() ) as $item ) {
			if ( is_array( $item ) && ! empty( $item['url'] ) && is_string( $item['url'] ) ) {
				$url = $item['url'];
				break;
			}
		}
		$is_img = (bool) preg_match( '/^<img\b/i', ltrim( $snippet ) );
		if ( '' === $url ) {
			// Lighthouse shortens long attribute values with "…"; a shortened URL is unusable.
			if ( $is_img && preg_match( '/\bsrc="([^"]+)"/i', $snippet, $m ) && false === strpos( $m[1], '…' ) ) {
				$url = html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' );
			} elseif ( preg_match( '/background(?:-image)?\s*:[^;]*?url\(\s*[\'"]?([^\'")]+)/i', html_entity_decode( $snippet, ENT_QUOTES, 'UTF-8' ), $m ) && false === strpos( $m[1], '…' ) ) {
				$url = trim( $m[1] );
			}
		}
		$type = $is_img ? 'image' : ( '' !== $url ? 'background' : ( preg_match( '/^<(p|h[1-6]|span|div|a|li|blockquote)\b/i', ltrim( $snippet ) ) ? 'text' : 'other' ) );

		$is_lazy = (bool) preg_match( '/\bloading="lazy"/i', $snippet );
		if ( isset( $audits['lcp-lazy-loaded']['score'] ) && 0 === (int) $audits['lcp-lazy-loaded']['score'] && null !== $audits['lcp-lazy-loaded']['score'] ) {
			$is_lazy = true;
		}
		if ( is_array( $checklist ) && isset( $checklist['eagerlyLoaded']['value'] ) ) {
			$is_lazy = ! $checklist['eagerlyLoaded']['value'];
		}
		$has_priority = (bool) preg_match( '/\bfetchpriority="high"/i', $snippet );
		if ( is_array( $checklist ) && isset( $checklist['priorityHinted']['value'] ) ) {
			$has_priority = (bool) $checklist['priorityHinted']['value'];
		}

		return array(
			'type'         => $type,
			'url'          => esc_url_raw( $url ),
			'selector'     => (string) ( $node['selector'] ?? '' ),
			'snippet'      => function_exists( 'mb_substr' ) ? mb_substr( $snippet, 0, 300 ) : substr( $snippet, 0, 300 ),
			'is_lazy'      => $is_lazy,
			'has_priority' => $has_priority,
		);
	}

	/**
	 * The same element shape from a server summary's `lcpElement` (already
	 * extracted server-side), with every field checked.
	 */
	public static function lcp_element_from_summary( array $el ) {
		$type = in_array( $el['type'] ?? '', array( 'image', 'background', 'text', 'other' ), true ) ? $el['type'] : 'other';
		return array(
			'type'         => $type,
			'url'          => esc_url_raw( (string) ( $el['url'] ?? '' ) ),
			'selector'     => (string) ( $el['selector'] ?? '' ),
			'snippet'      => substr( (string) ( $el['snippet'] ?? '' ), 0, 300 ),
			'is_lazy'      => ! empty( $el['isLazy'] ),
			'has_priority' => ! empty( $el['hasPriority'] ),
		);
	}

	/**
	 * Nodes and checklists inside a Lighthouse details object: a node item
	 * (`type: node` or a row with a `node`), or a checklist's items.
	 *
	 * @return array<int,array{kind:string,value:array}>
	 */
	private static function detail_nodes( array $details ) {
		$out  = array();
		$type = (string) ( $details['type'] ?? '' );
		if ( 'node' === $type ) {
			return array( array( 'kind' => 'node', 'value' => $details ) );
		}
		if ( 'checklist' === $type && is_array( $details['items'] ?? null ) ) {
			return array( array( 'kind' => 'checklist', 'value' => $details['items'] ) );
		}
		foreach ( (array) ( $details['items'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( isset( $item['type'] ) ) {
				$out = array_merge( $out, self::detail_nodes( $item ) );
			} elseif ( isset( $item['node'] ) && is_array( $item['node'] ) ) {
				$out[] = array( 'kind' => 'node', 'value' => $item['node'] );
			}
		}
		return $out;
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

add_action( 'digispot_psi_retry', array( 'Digispot_PageSpeed_Insights', 'retry' ), 10, 3 );
add_action( 'digispot_psi_measure', array( 'Digispot_PageSpeed_Insights', 'measure' ), 10, 2 );
