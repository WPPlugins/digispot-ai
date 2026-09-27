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
		$this->name     = 'Performance Hints';
		$this->category = 'technical';
		$this->weight   = 5;
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		require_once dirname( __DIR__ ) . '/lib/class-image-parser.php';

		$html       = $this->get_rendered_page_html( $post_id );
		$confidence = 'low'; // Heuristic only — never claim measured speed.
		if ( '' === $html ) {
			$post = get_post( $post_id );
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

		$content_size_kb = strlen( $html ) / 1024;

		$score = 100;
		$hints = array();

		if ( $image_count > 15 ) {
			$score  -= 15;
			$hints[] = "many images ({$image_count})";
		}

		if ( $large_images > 5 ) {
			$score  -= 20;
			$hints[] = "possibly unoptimized image filenames ({$large_images})";
		}

		if ( $script_count > 15 ) {
			$score  -= 10;
			$hints[] = "many scripts ({$script_count})";
		}

		if ( $content_size_kb > 500 ) {
			$score  -= 15;
			$hints[] = 'large HTML size (' . round( $content_size_kb ) . 'KB)';
		}

		$score = max( 0, $score );

		if ( empty( $hints ) ) {
			$severity       = 'success';
			$message        = 'No obvious HTML performance hints';
			$recommendation = 'These are static HTML heuristics only. Use Core Web Vitals / PageSpeed Insights for measured performance.';
		} else {
			$severity       = 'info';
			$message        = 'Performance hints from HTML structure';
			$recommendation = 'Suggestions: ' . implode( ', ', $hints ) . '. Confirm with Core Web Vitals — this is not a measured speed score.';
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			$recommendation,
			array(
				'image_count'     => $image_count,
				'large_images'    => $large_images,
				'script_count'    => $script_count,
				'content_size_kb' => round( $content_size_kb, 1 ),
				'hints'           => $hints,
			),
			$confidence
		);
	}
}
