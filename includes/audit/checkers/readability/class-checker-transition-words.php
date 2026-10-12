<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Transition Words Checker (1.0.1, English-only)
 *
 * Too few transition words ("however", "in addition") makes content read as
 * a list of disconnected facts rather than a flowing argument. English-only;
 * excludes itself elsewhere (R4).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Transition_Words extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'transition_words';
		$this->name     = __( 'Transition Words', 'digispot-ai' );
		$this->category = 'readability';
		$this->weight   = 3;
	}

	public function pack() {
		return 'readability';
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-text-analyzer.php';

		if ( ! Digispot_Text_Analyzer::is_english( (int) $post_id ) ) {
			return $this->not_applicable( __( 'Transition-word check is only available for English content', 'digispot-ai' ) );
		}

		$text      = wp_strip_all_tags( $this->get_post_content( $post_id ) );
		$sentences = Digispot_Text_Analyzer::sentences( $text );

		if ( empty( $sentences ) ) {
			return $this->not_applicable( __( 'Not enough content to check', 'digispot-ai' ) );
		}

		$ratio   = Digispot_Text_Analyzer::transition_ratio( $sentences );
		$percent = round( $ratio * 100 );

		if ( $ratio < 0.20 ) {
			return $this->finding( array(
				'severity'       => 'info',
				'score'          => 60,
				'confidence'     => 'medium',
				'message'        => sprintf( /* translators: %s: percent */ __( 'Only %s%% of sentences use a transition word', 'digispot-ai' ), $percent ),
				'recommendation' => __( 'Add transition words ("however", "for example", "as a result") to connect ideas and improve flow.', 'digispot-ai' ),
				'evidence'       => array( 'transition_ratio' => $ratio, 'percent' => $percent ),
			) );
		}

		if ( $ratio < 0.30 ) {
			return $this->finding( array(
				'severity'       => 'info',
				'score'          => 80,
				'confidence'     => 'medium',
				'message'        => sprintf( /* translators: %s: percent */ __( '%s%% of sentences use a transition word', 'digispot-ai' ), $percent ),
				'recommendation' => __( 'A few more transition words would improve flow between ideas.', 'digispot-ai' ),
				'evidence'       => array( 'transition_ratio' => $ratio, 'percent' => $percent ),
			) );
		}

		return $this->finding( array(
			'severity'   => 'success',
			'score'      => 100,
			'confidence' => 'medium',
			'message'    => sprintf( /* translators: %s: percent */ __( 'Good use of transition words (%s%%)', 'digispot-ai' ), $percent ),
			'evidence'   => array( 'transition_ratio' => $ratio, 'percent' => $percent ),
		) );
	}
}
