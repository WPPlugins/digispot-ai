<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Sitemap Checker
 *
 * Checks if an XML sitemap is available and whether this published post
 * is likely included. Avoids the old false-positive that always treated
 * wp-sitemap.xml as present without verifying it.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Sitemap extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'sitemap';
		$this->name     = __( 'XML Sitemap', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 6;
	}

	/**
	 * Site-wide (sitemap existence doesn't vary per page): runs once via
	 * Digispot_Site_Auditor instead of on every page.
	 *
	 * @return string
	 */
	public function scope() {
		return 'site';
	}

	/**
	 * @return string
	 */
	public function cost() {
		return 'network';
	}

	/**
	 * @return string[]
	 */
	public function fix_ops() {
		return array( 'regenerate_sitemap' );
	}

	/**
	 * Run the check. 1.0.1: reads Digispot_Site_Probe::sitemap() (one fetch
	 * per audit run, shared with other site checkers) instead of its own
	 * HTTP probe, and additionally flags a noindexed URL still listed in the
	 * sitemap. Legacy result keys (sitemap_exists/sitemap_url/source/
	 * post_status) are unchanged; noindex_in_sitemap/in_robots are additive.
	 *
	 * @param int $post_id Post ID
	 * @return array|false Check result
	 */
	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-site-probe.php';

		$post    = $this->source( $post_id )->post();
		$probe   = Digispot_Site_Probe::sitemap();
		$exists  = ! empty( $probe['valid'] );

		if ( ! $exists ) {
			// Fall back to the legacy multi-source detector (Digispot upload
			// path / WordPress core sitemap / a generic /sitemap.xml) in case
			// the probe's fixed digispot_ai_sitemap_url() guess doesn't match
			// what's actually serving sitemaps on this install.
			$detected = $this->detect_sitemap();
			if ( ! $detected['exists'] ) {
				// regenerate_sitemap only actually does something when the
				// Digispot sitemap module itself is on; otherwise send the
				// owner to turn it on (or check whatever else is serving
				// sitemaps) instead of offering a fix that fixes nothing.
				$sitemap_module_on = function_exists( 'digispot_module_enabled' ) && digispot_module_enabled( 'sitemap' );
				$fix               = $sitemap_module_on
					? array( 'label' => __( 'Regenerate sitemap', 'digispot-ai' ), 'op' => 'regenerate_sitemap' )
					: array( 'label' => __( 'Turn on the sitemap', 'digispot-ai' ), 'href' => '/technical' );

				return $this->build_result(
					50,
					'warning',
					__( 'No XML sitemap detected', 'digispot-ai' ),
					__( 'Enable an XML sitemap (Digispot AI sitemap, WordPress core sitemap, or another SEO plugin) and submit it to search engines.', 'digispot-ai' ),
					array(
						'sitemap_exists' => false,
						'sitemap_url'    => $probe['url'],
						'source'         => 'none',
						'post_status'    => $post ? $post->post_status : '',
						'fix'            => $fix,
					)
				);
			}
			return $this->build_result(
				100,
				'success',
				__( 'XML sitemap detected', 'digispot-ai' ),
				__( 'Verify this URL is listed in the sitemap and that the sitemap is submitted to Google Search Console / Bing Webmaster Tools.', 'digispot-ai' ),
				array(
					'sitemap_exists' => true,
					'sitemap_url'    => $detected['url'],
					'source'         => $detected['source'],
					'post_status'    => $post ? $post->post_status : '',
				)
			);
		}

		$noindex_urls = $this->noindex_urls_in_sitemap( $probe['urls'] );
		if ( ! empty( $noindex_urls ) ) {
			return $this->build_result(
				70,
				'warning',
				sprintf( /* translators: %d: number of URLs */ _n( 'Sitemap lists %d noindexed URL', 'Sitemap lists %d noindexed URLs', count( $noindex_urls ), 'digispot-ai' ), count( $noindex_urls ) ),
				__( 'Remove noindexed pages from the sitemap, or drop noindex if they should be indexed after all.', 'digispot-ai' ),
				array(
					'sitemap_exists'     => true,
					'sitemap_url'        => $probe['url'],
					'source'             => 'digispot',
					'post_status'        => $post ? $post->post_status : '',
					'in_robots'          => $probe['in_robots'],
					'noindex_in_sitemap' => $noindex_urls,
					'fix'                => array( 'label' => __( 'Regenerate sitemap', 'digispot-ai' ), 'op' => 'regenerate_sitemap' ),
				)
			);
		}

		return $this->build_result(
			100,
			'success',
			__( 'XML sitemap is valid and reachable', 'digispot-ai' ),
			'',
			array(
				'sitemap_exists' => true,
				'sitemap_url'    => $probe['url'],
				'source'         => 'digispot',
				'post_status'    => $post ? $post->post_status : '',
				'in_robots'      => $probe['in_robots'],
			)
		);
	}

	/**
	 * Cross-reference sitemap URLs against published posts whose robots meta
	 * says noindex. Bounded by the probe's own 500-URL cap and a small
	 * postmeta scan; returns at most 10 offending URLs as evidence.
	 *
	 * @param string[] $sitemap_urls
	 * @return string[]
	 */
	private function noindex_urls_in_sitemap( array $sitemap_urls ) {
		if ( empty( $sitemap_urls ) ) {
			return array();
		}

		global $wpdb;
		$noindex_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_digispot_meta_robots' AND meta_value LIKE %s",
				'%noindex%'
			)
		);
		if ( empty( $noindex_ids ) ) {
			return array();
		}

		$noindex_paths = array();
		foreach ( $noindex_ids as $pid ) {
			$permalink = get_permalink( (int) $pid );
			if ( $permalink ) {
				$noindex_paths[ untrailingslashit( $permalink ) ] = true;
			}
		}

		$hits = array();
		foreach ( $sitemap_urls as $url ) {
			if ( isset( $noindex_paths[ untrailingslashit( $url ) ] ) ) {
				$hits[] = $url;
			}
		}

		return array_slice( $hits, 0, 10 );
	}

	/**
	 * Detect a usable sitemap URL.
	 *
	 * Order: Digispot upload sitemap → core WP sitemaps (if enabled) →
	 * common /sitemap.xml HTTP probe.
	 *
	 * @return array{exists:bool,url:string,source:string}
	 */
	private function detect_sitemap() {
		$digispot_path = digispot_ai_sitemap_dir() . 'sitemap.xml';
		$digispot_url  = digispot_ai_sitemap_url() . 'sitemap.xml';

		if ( file_exists( $digispot_path ) ) {
			// File on disk is not enough — verify it is publicly reachable as XML.
			if ( $this->url_looks_like_sitemap( $digispot_url ) ) {
				return array(
					'exists' => true,
					'url'    => $digispot_url,
					'source' => 'digispot',
				);
			}
		}

		// WordPress 5.5+ core sitemaps — only if not disabled by theme/plugin.
		$core_enabled = true;
		if ( function_exists( 'wp_sitemaps_get_server' ) ) {
			$core_enabled = (bool) apply_filters( 'wp_sitemaps_enabled', true );
		} else {
			$core_enabled = false;
		}

		if ( $core_enabled ) {
			$core_url = home_url( '/wp-sitemap.xml' );
			if ( $this->url_looks_like_sitemap( $core_url ) ) {
				return array(
					'exists' => true,
					'url'    => $core_url,
					'source' => 'wordpress_core',
				);
			}
		}

		// Common plugin sitemap endpoint.
		$generic_url = home_url( '/sitemap.xml' );
		if ( $this->url_looks_like_sitemap( $generic_url ) ) {
			return array(
				'exists' => true,
				'url'    => $generic_url,
				'source' => 'http',
			);
		}

		return array(
			'exists' => false,
			'url'    => '',
			'source' => 'none',
		);
	}

	/**
	 * Lightweight HEAD/GET probe — accepts 200 with XML-ish body or content-type.
	 *
	 * @param string $url Sitemap URL
	 * @return bool
	 */
	private function url_looks_like_sitemap( $url ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 5,
				'redirection' => 3,
				'sslverify'   => digispot_ai_sslverify(),
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 400 ) {
			return false;
		}

		$body = (string) wp_remote_retrieve_body( $response );

		// Require sitemap root elements only — bare <url>/<sitemap> is not enough.
		return (bool) preg_match( '/<(urlset|sitemapindex)\b/i', $body );
	}
}
