<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Direct Answers Checker (1.0.1, AEO pack)
 *
 * A question-style heading followed by a direct 15-80 word answer is what
 * wins a featured snippet / AI Overview. Heuristic, info-only (R4).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Direct_Answers extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'direct_answers';
		$this->name     = __( 'Direct Answers', 'digispot-ai' );
		$this->category = 'content';
		$this->weight   = 2;
	}

	public function pack() {
		return 'aeo';
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-text-analyzer.php';

		$html = $this->main_html( $post_id );
		if ( '' === $html ) {
			return $this->not_applicable( __( 'No content to check', 'digispot-ai' ), array( 'confidence' => 'low' ) );
		}

		preg_match_all( '/<h[1-6]([^>]*)>(.*?)<\/h[1-6]>\s*(?:<p[^>]*>(.*?)<\/p>)?/is', $html, $m, PREG_SET_ORDER );

		$questions = array();
		foreach ( $m as $set ) {
			// Another post's title in a listing (the theme's "More posts" query loop,
			// related posts): a link away, not a question this page answers.
			if ( false !== stripos( $set[1], 'wp-block-post-title' ) || preg_match( '/^\s*<a\s[^>]*href=(["\'])(?!#)[^"\']*\1[^>]*>.*<\/a>\s*$/is', $set[2] ) ) {
				continue;
			}
			$heading = trim( wp_strip_all_tags( $set[2] ) );
			if ( '' === $heading || empty( Digispot_Text_Analyzer::question_headings( array( $heading ) ) ) ) {
				continue;
			}
			$answer = isset( $set[3] ) ? trim( wp_strip_all_tags( $set[3] ) ) : '';
			$words  = '' !== $answer ? str_word_count( $answer ) : 0;
			$questions[] = array( 'heading' => $heading, 'answered' => ( $words >= 15 && $words <= 80 ) );
		}

		if ( empty( $questions ) ) {
			return $this->not_applicable( __( 'No question-style headings on this page', 'digispot-ai' ), array( 'confidence' => 'medium' ) );
		}

		// A single question heading is too small a sample -- one unanswered
		// question would swing this check's whole score to 0 (same guard
		// citable_content uses for < 3 facts).
		if ( count( $questions ) < 2 ) {
			return $this->not_applicable( __( 'Not enough question headings on this page to check reliably', 'digispot-ai' ), array( 'confidence' => 'medium' ) );
		}

		$total    = count( $questions );
		$answered = count( array_filter( $questions, static fn( $q ) => $q['answered'] ) );
		$share    = $answered / $total;
		// Floor at 60 like the sibling info checkers -- a partial match is
		// still "worth fixing", not a 0.
		$score    = max( 60, (int) round( $share * 100 ) );

		// PHP's / operator returns an int when it divides evenly, so compare
		// counts directly rather than a strict === on $share (a classic
		// int(1) !== float(1.0) trap).
		if ( $answered === $total ) {
			return $this->finding( array(
				'severity'   => 'success',
				'score'      => 100,
				'confidence' => 'medium',
				'message'    => __( 'Every question heading is answered directly (15-80 words)', 'digispot-ai' ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'info',
			'score'          => $score,
			'confidence'     => 'medium',
			'message'        => sprintf( /* translators: 1: answered, 2: questions */ __( '%1$s of %2$s question heading(s) have a direct 15-80 word answer', 'digispot-ai' ), $answered, count( $questions ) ),
			'recommendation' => __( 'Answer each question heading in the first paragraph after it, in 15-80 words, so it can be lifted into a featured snippet or AI answer.', 'digispot-ai' ),
			'evidence'       => array( 'questions' => $questions ),
		) );
	}
}
