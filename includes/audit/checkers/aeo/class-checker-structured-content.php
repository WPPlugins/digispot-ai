<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Structured Content Checker (1.0.1, AEO pack)
 *
 * "How to"/"steps"/"guide"/comparison content reads better -- and lifts
 * better into an AI answer -- as a list or table than as prose. Info-only (R4).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Structured_Content extends Digispot_Checker_Base {

	const TRIGGER = '/\b(how to|steps|guide|vs|versus|compare|best|top \d)\b/i';

	public function __construct() {
		$this->id       = 'structured_content';
		$this->name     = __( 'Structured Content', 'digispot-ai' );
		$this->category = 'content';
		$this->weight   = 1;
	}

	public function pack() {
		return 'aeo';
	}

	private function triggers( $post_id ) {
		$title    = $this->get_meta_title( $post_id );
		$keyword  = $this->get_focus_keyword( $post_id );
		$headings = $this->get_headings( $post_id );
		$texts    = array( $title, $keyword );
		foreach ( $headings as $level_texts ) {
			$texts = array_merge( $texts, $level_texts );
		}
		foreach ( $texts as $text ) {
			if ( $text && preg_match( self::TRIGGER, $text ) ) {
				return true;
			}
		}
		return false;
	}

	public function check( $post_id ) {
		if ( ! $this->triggers( $post_id ) ) {
			return $this->not_applicable( __( 'Not how-to/guide/comparison style content', 'digispot-ai' ) );
		}

		$html = $this->main_html( $post_id );

		$has_table = (bool) preg_match( '/<table\b/i', $html );
		$has_list  = false;
		if ( preg_match_all( '/<(ol|ul)\b[^>]*>(.*?)<\/\1>/is', $html, $lm ) ) {
			foreach ( $lm[2] as $list_html ) {
				if ( preg_match_all( '/<li\b/i', $list_html ) >= 3 ) {
					$has_list = true;
					break;
				}
			}
		}

		if ( $has_table || $has_list ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'Content uses a list or table to structure steps/comparisons', 'digispot-ai' ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'info',
			'score'          => 65,
			'message'        => __( 'This looks like how-to/guide/comparison content with no list or table', 'digispot-ai' ),
			'recommendation' => __( 'Use a numbered/bulleted list (3+ items) or a table -- structured content is easier to scan and more likely to be lifted into an AI answer.', 'digispot-ai' ),
		) );
	}
}
