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
		$this->name     = 'Canonical URL';
		$this->category = 'meta';
		$this->weight   = 7;
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		require_once dirname( __DIR__ ) . '/lib/class-rendered-meta.php';

		$html              = $this->get_rendered_page_html( $post_id );
		$rendered          = Digispot_Rendered_Meta::from_html( $html );
		$digispot_meta     = get_post_meta( $post_id, '_digispot_canonical_url', true );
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
					'Post is redirected in Digispot but canonical may not match',
					sprintf(
						'Digispot redirects lists %s → %s (HTTP %d). Consider aligning the canonical with the destination. Scope: Digispot redirects only.',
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
					'Canonical could not be verified on the live page',
					'No Digispot custom canonical is set. Confirm the theme/plugin outputs a self-referencing canonical on the live page.',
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
				'No canonical tag found on the rendered page',
				'Add a self-referencing <link rel="canonical"> (theme, Digispot, or another SEO plugin). WordPress often emits one by default — confirm it appears in the live HTML.',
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

		$canonical_redirect = $this->get_redirect_for_url( $canonical_url );
		if ( $canonical_redirect ) {
			$chain = $this->follow_redirect_chain( $canonical_url );
			return $this->build_result(
				30,
				'warning',
				'Canonical URL redirects in Digispot redirects',
				sprintf(
					'Canonical %s redirects to %s in Digispot redirects. Prefer the final URL as canonical: %s',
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
		$message        = 'Canonical URL looks correct';
		$recommendation = '';

		if ( ! $is_valid ) {
			$score          = 20;
			$severity       = 'critical';
			$message        = 'Canonical URL is invalid';
			$recommendation = 'Set a valid canonical URL or remove it to use the default permalink.';
		} elseif ( $is_same_domain && ! $points_to_self ) {
			// Intentional same-site canonicals exist (pagination, products) — warning not critical.
			$score          = 50;
			$severity       = 'warning';
			$message        = 'Canonical URL points to a different page on this site';
			$recommendation = sprintf(
				'Canonical is %s while this page is %s. Confirm that is intentional (e.g. consolidated variants). Otherwise set it to the permalink.',
				$canonical_url,
				$permalink
			);
		} elseif ( ! $is_https && 0 === strpos( $site_url, 'https://' ) ) {
			$score          = 70;
			$severity       = 'warning';
			$message        = 'Canonical URL is not using HTTPS';
			$recommendation = 'Update the canonical URL to use HTTPS.';
		} elseif ( ! $is_same_domain ) {
			$score          = 85;
			$severity       = 'info';
			$message        = 'Canonical URL points to an external domain';
			$recommendation = 'Verify this is intentional. External canonicals tell search engines the preferred source is elsewhere.';
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			$recommendation,
			array(
				'canonical_url'  => $canonical_url,
				'permalink'      => $permalink,
				'is_custom'      => ! empty( $digispot_meta ) || ( 'rendered' === $source && ! $points_to_self ),
				'is_valid'       => (bool) $is_valid,
				'is_https'       => $is_https,
				'is_same_domain' => $is_same_domain,
				'points_to_self' => $points_to_self,
				'source'         => $source,
				'has_redirect'   => false,
			),
			$confidence
		);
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
