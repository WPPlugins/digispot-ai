<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Content Freshness Checker (1.0.1, GEO pack)
 *
 * Time-sensitive content (a year in the title, "best"/"latest"/pricing
 * language, or any blog post) that hasn't been touched in over a year reads
 * as stale to an AI answer engine weighing recency. Info-only (R4).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Content_Freshness extends Digispot_Checker_Base {

	const TIME_SENSITIVE = '/\b(19|20)\d{2}\b|\b(best|latest|guide|trends|prices|cost)\b/i';

	public function __construct() {
		$this->id       = 'content_freshness';
		$this->name     = __( 'Content Freshness', 'digispot-ai' );
		$this->category = 'content';
		$this->weight   = 1;
	}

	public function pack() {
		return 'geo';
	}

	private function is_time_sensitive( $post_id ) {
		if ( 'post' === $this->source( $post_id )->post_type() ) {
			return true;
		}
		$title   = $this->get_meta_title( $post_id );
		$keyword = $this->get_focus_keyword( $post_id );
		return ( $title && preg_match( self::TIME_SENSITIVE, $title ) ) || ( $keyword && preg_match( self::TIME_SENSITIVE, $keyword ) );
	}

	public function check( $post_id ) {
		if ( ! $this->is_time_sensitive( $post_id ) ) {
			return $this->not_applicable( __( 'Not time-sensitive content', 'digispot-ai' ) );
		}

		$post = $this->source( $post_id )->post();
		if ( ! $post || empty( $post->post_modified ) ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 100,
				'exclude_from_score' => true,
				'message'            => __( 'No modified date available', 'digispot-ai' ),
			) );
		}

		$modified   = strtotime( $post->post_modified_gmt ? $post->post_modified_gmt . ' UTC' : $post->post_modified );
		$months_old = $modified ? ( time() - $modified ) / ( 30 * DAY_IN_SECONDS ) : 0;

		if ( $modified && $months_old > 12 ) {
			return $this->finding( array(
				'severity'       => 'info',
				'score'          => 60,
				'message'        => __( 'This time-sensitive page hasn\'t been updated in over 12 months', 'digispot-ai' ),
				'recommendation' => __( 'Review and refresh dates, prices, and figures, then update the page -- AI answer engines weigh recency for this kind of content.', 'digispot-ai' ),
				'evidence'       => array( 'last_modified' => $post->post_modified ),
			) );
		}

		return $this->finding( array(
			'severity' => 'success',
			'score'    => 100,
			'message'  => __( 'Content was updated within the last 12 months', 'digispot-ai' ),
		) );
	}
}
