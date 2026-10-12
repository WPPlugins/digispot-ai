<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Definition Intro Checker (1.0.1, AEO pack)
 *
 * "What is X" style content should open with a plain-language definition
 * sentence -- what AI answer engines lift verbatim. Applies only to
 * definitional titles/keywords/H1s; info-only (R4).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Definition_Intro extends Digispot_Checker_Base {

	const TRIGGER = '/\b(what is|what are|define|meaning of)\b/i';
	const DEFINES = '/\b(is|are|refers to|means)\b/i';

	public function __construct() {
		$this->id       = 'definition_intro';
		$this->name     = __( 'Definition Intro', 'digispot-ai' );
		$this->category = 'content';
		$this->weight   = 1;
	}

	public function pack() {
		return 'aeo';
	}

	private function is_definitional( $post_id ) {
		$title   = $this->get_meta_title( $post_id );
		$keyword = $this->get_focus_keyword( $post_id );
		$h1      = $this->get_headings( $post_id )['h1'][0] ?? '';
		foreach ( array( $title, $keyword, $h1 ) as $text ) {
			if ( $text && preg_match( self::TRIGGER, $text ) ) {
				return true;
			}
		}
		return false;
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-text-analyzer.php';

		if ( ! $this->is_definitional( $post_id ) ) {
			return $this->not_applicable( __( 'Not a "what is" style page', 'digispot-ai' ) );
		}

		$content   = $this->get_post_content( $post_id );
		$sentences = array_slice( Digispot_Text_Analyzer::sentences( $content ), 0, 2 );
		$intro     = implode( ' ', $sentences );
		$has_def   = '' !== $intro && preg_match( self::DEFINES, $intro );

		if ( $has_def ) {
			return $this->finding( array(
				'severity'   => 'success',
				'score'      => 100,
				'confidence' => 'medium',
				'message'    => __( 'The intro opens with a direct definition', 'digispot-ai' ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'info',
			'score'          => 65,
			'confidence'     => 'medium',
			'message'        => __( 'This page\'s title/keyword expects a definition, but the intro doesn\'t open with one', 'digispot-ai' ),
			'recommendation' => __( 'Open with a plain sentence like "X is..." or "X refers to..." in the first two sentences.', 'digispot-ai' ),
		) );
	}
}
