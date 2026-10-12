<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Canonical URL Checker
 *
 * Prefers the served <link rel="canonical">. Digispot post meta and Digispot
 * redirects are secondary signals.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Canonical extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'canonical_url';
		$this->name     = __( 'Canonical URL', 'digispot-ai' );
		$this->category = 'meta';
		$this->weight   = 7;
	}

	/**
	 * @return string[]
	 */
	public function fix_ops() {
		return array( 'set_canonical' );
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-rendered-meta.php';

		$html              = $this->get_rendered_page_html( $post_id );
		$rendered          = Digispot_Rendered_Meta::from_html( $html );
		$digispot_meta     = $this->source( $post_id )->meta( '_digispot_canonical_url' );
		$permalink         = $this->get_permalink( $post_id );
		$canonical_url     = $rendered['canonical'];
		$source            = 'rendered';
		$confidence        = '' !== $html ? 'high' : 'low';

		if ( '' === $canonical_url && ! empty( $digispot_meta ) ) {
			$canonical_url = $digispot_meta;
			$source        = 'meta';
			$confidence    = 'low';
		}

		// Digispot redirects table only (not server/CDN redirects).
		$permalink_redirect = $this->get_redirect_for_url( $permalink );
		if ( $permalink_redirect ) {
			$expected = $permalink_redirect['destination'];
			if ( empty( $canonical_url ) || $canonical_url !== $expected ) {
				return $this->build_result(
					40,
					'warning',
					__( 'Post is redirected in Digispot but canonical may not match', 'digispot-ai' ),
					sprintf(
						/* translators: 1: this page's URL, 2: redirect destination URL, 3: HTTP status code */
						__( 'Digispot redirects lists %1$s → %2$s (HTTP %3$d). Consider aligning the canonical with the destination. Scope: Digispot redirects only.', 'digispot-ai' ),
						$permalink,
						$expected,
						$permalink_redirect['type']
					),
					array(
						'permalink'            => $permalink,
						'redirect_destination' => $expected,
						'redirect_type'        => $permalink_redirect['type'],
						'canonical_url'        => $canonical_url ? $canonical_url : '',
						'source'               => $source,
						'redirect_scope'       => 'digispot',
					),
					$confidence
				);
			}
		}

		// Empty custom + no rendered canonical: do not invent success from WP defaults.
		if ( empty( $canonical_url ) ) {
			if ( '' === $html ) {
				return $this->build_result(
					70,
					'info',
					__( 'Canonical could not be verified on the live page', 'digispot-ai' ),
					__( 'No Digispot custom canonical is set. Confirm the theme/plugin outputs a self-referencing canonical on the live page.', 'digispot-ai' ),
					array(
						'canonical_url' => $permalink,
						'is_custom'     => false,
						'source'        => 'unverified',
					),
					'low'
				);
			}

			// HTML was fetched but no <link rel="canonical"> — evidence of absence, not success.
			return $this->build_result(
				70,
				'info',
				__( 'No canonical tag found on the rendered page', 'digispot-ai' ),
				__( 'Add a self-referencing <link rel="canonical"> (theme, Digispot, or another SEO plugin). WordPress often emits one by default — confirm it appears in the live HTML.', 'digispot-ai' ),
				array(
					'canonical_url' => $permalink,
					'is_custom'     => false,
					'is_valid'      => false,
					'source'        => 'rendered-missing',
					'has_redirect'  => false,
				),
				$confidence
			);
		}

		// Multilingual: a canonical pointing at another language's version drops this one from results.
		$other_language = class_exists( 'Digispot_Multilingual' ) ? Digispot_Multilingual::translation_language_for_url( (int) $post_id, $canonical_url ) : '';
		if ( '' !== $other_language ) {
			return $this->build_result(
				20,
				'critical',
				/* translators: %s: language name, e.g. English */
				sprintf( __( 'Canonical points to the %s version of this page', 'digispot-ai' ), $other_language ),
				sprintf(
					/* translators: 1: canonical URL, 2: language name, 3: this page's URL */
					__( 'The canonical is %1$s, the %2$s translation. Each language version must point to itself or search engines drop it from results. Clear the custom canonical so this page uses its own address: %3$s', 'digispot-ai' ),
					$canonical_url,
					$other_language,
					$permalink
				),
				array(
					'canonical_url'        => $canonical_url,
					'permalink'            => $permalink,
					'translation_language' => $other_language,
					'suggested_canonical'  => $permalink,
					'source'               => $source,
				),
				$confidence
			);
		}

		$canonical_redirect = $this->get_redirect_for_url( $canonical_url );
		if ( $canonical_redirect ) {
			$chain = $this->follow_redirect_chain( $canonical_url );
			return $this->build_result(
				30,
				'warning',
				__( 'Canonical URL redirects in Digispot redirects', 'digispot-ai' ),
				sprintf(
					/* translators: 1: canonical URL, 2: redirect destination URL, 3: final URL after all redirects */
					__( 'Canonical %1$s redirects to %2$s in Digispot redirects. Prefer the final URL as canonical: %3$s', 'digispot-ai' ),
					$canonical_url,
					$canonical_redirect['destination'],
					$chain['final_url']
				),
				array(
					'canonical_url'        => $canonical_url,
					'redirect_destination' => $canonical_redirect['destination'],
					'final_url'            => $chain['final_url'],
					'redirect_scope'       => 'digispot',
					'source'               => $source,
				),
				$confidence
			);
		}

		$is_valid       = filter_var( $canonical_url, FILTER_VALIDATE_URL );
		$is_https       = 0 === strpos( $canonical_url, 'https://' );
		$site_url       = home_url();
		$site_host      = $this->normalize_host( wp_parse_url( $site_url, PHP_URL_HOST ) );
		$canonical_host = $this->normalize_host( wp_parse_url( $canonical_url, PHP_URL_HOST ) );
		$is_same_domain = ( '' !== $canonical_host && $canonical_host === $site_host );
		$points_to_self = $this->paths_match( $canonical_url, $permalink );

		$score          = 100;
		$severity       = 'success';
		$message        = __( 'Canonical URL looks correct', 'digispot-ai' );
		$recommendation = '';

		if ( ! $is_valid ) {
			$score          = 20;
			$severity       = 'critical';
			$message        = __( 'Canonical URL is invalid', 'digispot-ai' );
			$recommendation = __( 'Set a valid canonical URL or remove it to use the default permalink.', 'digispot-ai' );
		} elseif ( $is_same_domain && ! $points_to_self ) {
			// Intentional same-site canonicals exist (pagination, products) — warning not critical.
			$score          = 50;
			$severity       = 'warning';
			$message        = __( 'Canonical URL points to a different page on this site', 'digispot-ai' );
			$recommendation = sprintf(
				/* translators: 1: canonical URL, 2: this page's URL */
				__( 'Canonical is %1$s while this page is %2$s. Confirm that is intentional (e.g. consolidated variants). Otherwise set it to the permalink.', 'digispot-ai' ),
				$canonical_url,
				$permalink
			);
		} elseif ( ! $is_https && 0 === strpos( $site_url, 'https://' ) ) {
			$score          = 70;
			$severity       = 'warning';
			$message        = __( 'Canonical URL is not using HTTPS', 'digispot-ai' );
			$recommendation = __( 'Update the canonical URL to use HTTPS.', 'digispot-ai' );
		} elseif ( ! $is_same_domain ) {
			$score          = 85;
			$severity       = 'info';
			$message        = __( 'Canonical URL points to an external domain', 'digispot-ai' );
			$recommendation = __( 'Verify this is intentional. External canonicals tell search engines the preferred source is elsewhere.', 'digispot-ai' );
		}

		$data = array(
			'canonical_url'  => $canonical_url,
			'permalink'      => $permalink,
			'is_custom'      => ! empty( $digispot_meta ) || ( 'rendered' === $source && ! $points_to_self ),
			'is_valid'       => (bool) $is_valid,
			'is_https'       => $is_https,
			'is_same_domain' => $is_same_domain,
			'points_to_self' => $points_to_self,
			'source'         => $source,
			'has_redirect'   => false,
		);

		// The saved canonical names another language's version; the head prints this page's own address instead.
		$ignored_language = ( 'success' === $severity && ! empty( $digispot_meta ) && class_exists( 'Digispot_Multilingual' ) )
			? Digispot_Multilingual::translation_language_for_url( (int) $post_id, (string) $digispot_meta )
			: '';
		if ( '' !== $ignored_language ) {
			$score                     = 90;
			$severity                  = 'info';
			/* translators: %s: language name, e.g. English */
			$message                   = sprintf( __( 'Saved canonical points to the %s version and is ignored', 'digispot-ai' ), $ignored_language );
			$recommendation            = __( 'Digispot prints this page\'s own address instead. Clear the canonical field to tidy up.', 'digispot-ai' );
			$data['ignored_canonical'] = (string) $digispot_meta;
		}

		return $this->build_result( $score, $severity, $message, $recommendation, $data, $confidence );
	}

	/**
	 * @param string|null $host Hostname from wp_parse_url().
	 * @return string
	 */
	private function normalize_host( $host ) {
		if ( empty( $host ) ) {
			return '';
		}
		$host = strtolower( $host );
		return preg_replace( '/^www\./', '', $host );
	}

	/**
	 * @param string $a First URL.
	 * @param string $b Second URL.
	 * @return bool
	 */
	private function paths_match( $a, $b ) {
		$norm = function ( $url ) {
			$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
			$path  = '/' . trim( $path, '/' );
			$query = wp_parse_url( $url, PHP_URL_QUERY );
			return $query ? $path . '?' . $query : $path;
		};
		return $norm( $a ) === $norm( $b );
	}
}
