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

	// Thresholds by post type (words). Shared with instant_rule() so the
	// browser's typing hint and the server score never disagree.
	const PAGE_MIN       = 500;
	const PAGE_GOOD      = 1000;
	const PAGE_EXCELLENT = 1500;
	const POST_MIN       = 300;
	const POST_GOOD      = 600;
	const POST_EXCELLENT = 1000;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'word_count';
		$this->name     = __( 'Word Count', 'digispot-ai' );
		$this->category = 'content';
		$this->weight   = 7;
	}

	/**
	 * @return array
	 */
	public function instant_rule() {
		return array(
			'id'            => 'word_count',
			'kind'          => 'count_band',
			'field'         => 'content_words',
			'bands_by_type' => array(
				'page' => array( self::PAGE_MIN, self::PAGE_GOOD, self::PAGE_EXCELLENT ),
				'post' => array( self::POST_MIN, self::POST_GOOD, self::POST_EXCELLENT ),
			),
		);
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
		$post       = $this->source( $post_id )->post();
		$post_type  = $post ? $post->post_type : 'post';

		// Different thresholds for different post types
		$min_recommended = ( $post_type === 'page' ) ? self::PAGE_MIN : self::POST_MIN;
		$good_count      = ( $post_type === 'page' ) ? self::PAGE_GOOD : self::POST_GOOD;
		$excellent_count = ( $post_type === 'page' ) ? self::PAGE_EXCELLENT : self::POST_EXCELLENT;

		$score          = 0;
		$severity       = 'info';
		$message        = '';
		$recommendation = '';

		if ( $word_count === 0 ) {
			$score          = 0;
			$severity       = 'info';
			$message        = __( 'No content found', 'digispot-ai' );
			$recommendation = __( 'Add content so search engines can understand the page. Length alone does not determine rankings.', 'digispot-ai' );
		} elseif ( $word_count < $min_recommended ) {
			$score          = 40;
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: word count */ __( 'Content is relatively short (%s words)', 'digispot-ai' ), $word_count );
			$recommendation = sprintf( /* translators: %s: min recommended */ __( 'Consider expanding if the topic needs more depth (rough guide: %s+ words). Quality and intent matter more than length.', 'digispot-ai' ), $min_recommended );
		} elseif ( $word_count < $good_count ) {
			$score          = 70;
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: word count */ __( 'Content length is acceptable (%s words)', 'digispot-ai' ), $word_count );
			$recommendation = sprintf( /* translators: %s: good count */ __( 'You may expand toward %s+ words if it helps cover the topic thoroughly.', 'digispot-ai' ), $good_count );
		} elseif ( $word_count < $excellent_count ) {
			$score    = 90;
			$severity = 'success';
			$message  = sprintf( /* translators: %s: word count */ __( 'Good content length (%s words)', 'digispot-ai' ), $word_count );
		} else {
			$score    = 100;
			$severity = 'success';
			$message  = sprintf( /* translators: %s: word count */ __( 'Strong content length (%s words)', 'digispot-ai' ), $word_count );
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
