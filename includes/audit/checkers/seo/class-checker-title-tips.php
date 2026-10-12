<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Title CTR Tips Checker (1.0.1)
 *
 * Unscored, positive-only hints (a number, a power word, brackets) that
 * correlate with higher click-through — never penalized, since none of
 * these is an actual ranking rule (R4).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Title_Tips extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'title_tips';
		$this->name     = __( 'Title CTR Tips', 'digispot-ai' );
		$this->category = 'meta';
		$this->weight   = 1;
	}

	public function pack() {
		return 'seo';
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-rendered-meta.php';
		require_once dirname( __DIR__, 2 ) . '/lib/class-text-analyzer.php';

		$rendered = Digispot_Rendered_Meta::from_html( $this->get_rendered_page_html( $post_id ) );
		$title    = '' !== ( $rendered['title'] ?? '' ) ? $rendered['title'] : $this->get_meta_title( $post_id );

		$has_number = (bool) preg_match( '/\d/', $title );
		$has_bracket = (bool) preg_match( '/[\[\(].+[\]\)]/', $title );
		$power_words = array();
		foreach ( Digispot_Text_Analyzer::power_words() as $word ) {
			if ( false !== stripos( $title, $word ) ) {
				$power_words[] = $word;
			}
		}
		$has_power_word = ! empty( $power_words );

		$hits = array();
		if ( $has_number ) {
			$hits[] = __( 'includes a number', 'digispot-ai' );
		}
		if ( $has_power_word ) {
			$hits[] = sprintf( /* translators: %s: power words */ __( 'includes a power word (%s)', 'digispot-ai' ), implode( ', ', array_slice( $power_words, 0, 2 ) ) );
		}
		if ( $has_bracket ) {
			$hits[] = __( 'includes a bracketed clarifier', 'digispot-ai' );
		}

		if ( empty( $hits ) ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 100,
				'exclude_from_score' => true,
				'message'            => __( 'Optional: a number, power word, or bracket in the title can improve click-through', 'digispot-ai' ),
				'evidence'           => array( 'has_number' => false, 'has_power_word' => false, 'has_bracket' => false ),
			) );
		}

		return $this->finding( array(
			'severity'           => 'success',
			'score'              => 100,
			'exclude_from_score' => true,
			'message'            => sprintf( /* translators: %s: what the title does well, e.g. "includes a number and includes a power word" */ __( 'Title %s', 'digispot-ai' ), implode( __( ' and ', 'digispot-ai' ), $hits ) ),
			'evidence'           => array( 'has_number' => $has_number, 'has_power_word' => $has_power_word, 'has_bracket' => $has_bracket ),
		) );
	}
}
