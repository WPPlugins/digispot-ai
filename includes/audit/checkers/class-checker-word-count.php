<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Word Count Checker
 *
 * Checks if content has sufficient word count for SEO.
 * Longer content tends to rank better.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Word_Count extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'word_count';
		$this->name     = 'Word Count';
		$this->category = 'content';
		$this->weight   = 7;
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		$content    = $this->get_post_content( $post_id );
		$word_count = $this->word_count( $content );
		$post       = get_post( $post_id );
		$post_type  = $post ? $post->post_type : 'post';

		// Different thresholds for different post types
		$min_recommended = ( $post_type === 'page' ) ? 500 : 300;
		$good_count      = ( $post_type === 'page' ) ? 1000 : 600;
		$excellent_count = ( $post_type === 'page' ) ? 1500 : 1000;

		$score          = 0;
		$severity       = 'info';
		$message        = '';
		$recommendation = '';

		if ( $word_count === 0 ) {
			$score          = 0;
			$severity       = 'info';
			$message        = 'No content found';
			$recommendation = 'Add content so search engines can understand the page. Length alone does not determine rankings.';
		} elseif ( $word_count < $min_recommended ) {
			$score          = 40;
			$severity       = 'info';
			$message        = "Content is relatively short ({$word_count} words)";
			$recommendation = "Consider expanding if the topic needs more depth (rough guide: {$min_recommended}+ words). Quality and intent matter more than length.";
		} elseif ( $word_count < $good_count ) {
			$score          = 70;
			$severity       = 'info';
			$message        = "Content length is acceptable ({$word_count} words)";
			$recommendation = "You may expand toward {$good_count}+ words if it helps cover the topic thoroughly.";
		} elseif ( $word_count < $excellent_count ) {
			$score    = 90;
			$severity = 'success';
			$message  = "Good content length ({$word_count} words)";
		} else {
			$score    = 100;
			$severity = 'success';
			$message  = "Strong content length ({$word_count} words)";
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			$recommendation,
			array(
				'word_count'       => $word_count,
				'min_recommended'  => $min_recommended,
				'good_count'       => $good_count,
				'excellent_count'  => $excellent_count,
				'post_type'        => $post_type,
			)
		);
	}
}
