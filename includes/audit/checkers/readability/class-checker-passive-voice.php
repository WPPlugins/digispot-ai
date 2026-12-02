<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Passive Voice Checker (1.0.1, English-only)
 *
 * Too much passive voice reads as vague and indirect. English-only
 * heuristic (Digispot_Text_Analyzer); excludes itself on any other locale
 * rather than produce an unreliable result (R4).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Passive_Voice extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'passive_voice';
		$this->name     = __( 'Passive Voice', 'digispot-ai' );
		$this->category = 'readability';
		$this->weight   = 3;
	}

	public function pack() {
		return 'readability';
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-text-analyzer.php';

		if ( ! Digispot_Text_Analyzer::is_english( (int) $post_id ) ) {
			return $this->not_applicable( __( 'Passive voice check is only available for English content', 'digispot-ai' ) );
		}

		$text      = wp_strip_all_tags( $this->get_post_content( $post_id ) );
		$sentences = Digispot_Text_Analyzer::sentences( $text );

		if ( empty( $sentences ) ) {
			return $this->not_applicable( __( 'Not enough content to check', 'digispot-ai' ) );
		}

		$ratio   = Digispot_Text_Analyzer::passive_ratio( $sentences );
		$percent = round( $ratio * 100 );

		if ( $ratio > 0.20 ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 50,
				'exclude_from_score' => true,
				'confidence'         => 'medium',
				'message'    => sprintf( /* translators: %s: percent */ __( '%s%% of sentences use passive voice', 'digispot-ai' ), $percent ),
				'recommendation' => __( 'Optional: consider active phrasing where it makes a sentence clearer. Passive voice is appropriate in some contexts.', 'digispot-ai' ),
				'evidence'   => array( 'passive_ratio' => $ratio, 'percent' => $percent, 'sentence_count' => count( $sentences ) ),
			) );
		}

		if ( $ratio > 0.10 ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 70,
				'exclude_from_score' => true,
				'confidence'         => 'medium',
				'message'    => sprintf( /* translators: %s: percent */ __( '%s%% of sentences use passive voice', 'digispot-ai' ), $percent ),
				'recommendation' => __( 'Optional: consider active phrasing where it makes a sentence clearer. Passive voice is appropriate in some contexts.', 'digispot-ai' ),
				'evidence'   => array( 'passive_ratio' => $ratio, 'percent' => $percent, 'sentence_count' => count( $sentences ) ),
			) );
		}

		return $this->finding( array(
			'severity'           => 'success',
			'score'              => 100,
			'exclude_from_score' => true,
			'confidence'         => 'medium',
			'message'    => sprintf( /* translators: %s: percent */ __( 'Passive voice is used sparingly (%s%%)', 'digispot-ai' ), $percent ),
			'evidence'   => array( 'passive_ratio' => $ratio, 'percent' => $percent ),
		) );
	}
}
