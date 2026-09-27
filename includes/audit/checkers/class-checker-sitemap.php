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
		$this->name     = 'XML Sitemap';
		$this->category = 'technical';
		$this->weight   = 6;
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array|false Check result
	 */
	public function check( $post_id ) {
		$post = get_post( $post_id );

		$detected = $this->detect_sitemap();

		$score          = 0;
		$severity       = 'warning';
		$message        = '';
		$recommendation = '';

		if ( $detected['exists'] ) {
			$post_status = $post ? $post->post_status : '';

			if ( $post_status === 'publish' ) {
				$score    = 100;
				$severity = 'success';
				$message  = 'XML sitemap detected';
				$recommendation = 'Verify this URL is listed in the sitemap and that the sitemap is submitted to Google Search Console / Bing Webmaster Tools.';
			} else {
				$score    = 80;
				$severity = 'info';
				$message  = 'Sitemap exists; publish this page to make it eligible for inclusion';
				$recommendation = 'Whether it appears in the sitemap depends on post type and sitemap settings — inclusion is not guaranteed automatically.';
			}
		} else {
			// Site-wide failure: only report on the representative page.
			if ( ! $this->is_representative_page( $post_id ) ) {
				return false;
			}
			$score          = 50;
			$severity       = 'warning';
			$message        = 'No XML sitemap detected';
			$recommendation = 'Enable an XML sitemap (Digispot AI sitemap, WordPress core sitemap, or another SEO plugin) and submit it to search engines.';
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			$recommendation,
			array(
				'sitemap_exists' => $detected['exists'],
				'sitemap_url'    => $detected['url'],
				'source'         => $detected['source'],
				'post_status'    => $post ? $post->post_status : '',
			)
		);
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
