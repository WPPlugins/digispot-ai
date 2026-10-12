<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Performance Hints Checker
 *
 * Lightweight HTML heuristics only — not measured page speed.
 * Prefer the Core Web Vitals checker for real lab metrics.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Page_Speed extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'page_speed';
		$this->name     = __( 'Performance Hints', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 5;
	}

	/**
	 * @return string
	 */
	public function pack() {
		return 'performance';
	}

	/**
	 * @return string
	 */
	public function cost() {
		return 'network';
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-image-parser.php';

		$html       = $this->get_rendered_page_html( $post_id );
		$confidence = 'low'; // Heuristic only — never claim measured speed.
		if ( '' === $html ) {
			$post = $this->source( $post_id )->post();
			$html = $post ? $post->post_content : '';
		}

		$images      = Digispot_Image_Parser::from_html( $html );
		$image_count = count( $images );

		$large_images = 0;
		foreach ( $images as $image ) {
			$src = isset( $image['src'] ) ? $image['src'] : '';
			if ( '' === $src ) {
				continue;
			}
			if ( ! preg_match( '/-(scaled|optimized|compressed|\d+x\d+)\.(jpe?g|png|gif|webp)(\?|$)/i', $src )
				&& preg_match( '/\.(jpe?g|png|gif)(\?|$)/i', $src ) ) {
				$large_images++;
			}
		}

		$script_count = preg_match_all( '/<script\b/i', $html );
		$script_count = false === $script_count ? 0 : (int) $script_count;

		// 1.0.1: evidence-only additions -- neither affects score/thresholds.
		$stylesheet_count = preg_match_all( '/<link\b[^>]+rel=["\']stylesheet["\']/i', $html );
		$stylesheet_count = false === $stylesheet_count ? 0 : (int) $stylesheet_count;

		$unminified_assets = array();
		if ( preg_match_all( '/(?:src|href)=["\']([^"\']*wp-content[^"\']+\.(?:js|css))["\']/i', $html, $am ) ) {
			foreach ( $am[1] as $asset_url ) {
				if ( false === stripos( $asset_url, '.min.' ) ) {
					$unminified_assets[] = $asset_url;
				}
			}
			$unminified_assets = array_values( array_unique( $unminified_assets ) );
		}

		$content_size_kb = strlen( $html ) / 1024;

		$score = 100;
		$hints = array();

		if ( $image_count > 15 ) {
			$score  -= 15;
			$hints[] = sprintf( /* translators: %s: image count */ __( 'many images (%s)', 'digispot-ai' ), $image_count );
		}

		if ( $large_images > 5 ) {
			$score  -= 20;
			$hints[] = sprintf( /* translators: %s: large images */ __( 'possibly unoptimized image filenames (%s)', 'digispot-ai' ), $large_images );
		}

		if ( $script_count > 15 ) {
			$score  -= 10;
			$hints[] = sprintf( /* translators: %s: script count */ __( 'many scripts (%s)', 'digispot-ai' ), $script_count );
		}

		if ( $content_size_kb > 500 ) {
			$score  -= 15;
			$hints[] = sprintf( /* translators: %s: content size kb */ __( 'large HTML size (%sKB)', 'digispot-ai' ), round( $content_size_kb ) );
		}

		$score = max( 0, $score );

		if ( empty( $hints ) ) {
			$severity       = 'success';
			$message        = __( 'No obvious HTML performance hints', 'digispot-ai' );
			$recommendation = __( 'These are static HTML heuristics only. Use Core Web Vitals / PageSpeed Insights for measured performance.', 'digispot-ai' );
		} else {
			$severity       = 'info';
			$message        = __( 'Performance hints from HTML structure', 'digispot-ai' );
			$recommendation = sprintf( /* translators: %s: hints */ __( 'Suggestions: %s. Confirm with Core Web Vitals — this is not a measured speed score.', 'digispot-ai' ), implode( ', ', $hints ) );
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			$recommendation,
			array(
				'image_count'       => $image_count,
				'large_images'      => $large_images,
				'script_count'      => $script_count,
				'stylesheet_count'  => $stylesheet_count,
				'unminified_assets' => array_slice( $unminified_assets, 0, 10 ),
				'content_size_kb'   => round( $content_size_kb, 1 ),
				'hints'             => $hints,
			),
			$confidence
		);
	}
}
