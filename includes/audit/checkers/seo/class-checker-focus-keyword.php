<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Focus Keyword Checker
 *
 * Checks if a focus keyword is set and properly used throughout
 * the content (title, description, content).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Focus_Keyword extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'focus_keyword';
		$this->name     = __( 'Focus Keyword', 'digispot-ai' );
		$this->category = 'content';
		$this->weight   = 8;
	}

	/**
	 * @return string
	 */
	public function pack() {
		return 'seo';
	}

	/**
	 * @return string[]
	 */
	public function fix_ops() {
		return array( 'set_post_meta' );
	}

	/**
	 * @return array
	 */
	public function instant_rule() {
		return array(
			'id'      => 'focus_keyword',
			'kind'    => 'keyword_in',
			'targets' => array( 'meta_title', 'meta_description', 'first_paragraph' ),
		);
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-rendered-meta.php';

		$focus_keyword = $this->get_focus_keyword( $post_id );

		// No focus keyword set — this checker alone owns that finding.
		// keyword_usage / keyword_density soft-pass so the site-wide list
		// does not show three rows for the same root cause.
		if ( empty( $focus_keyword ) ) {
			return $this->build_result(
				50,
				'info',
				__( 'No focus keyword set', 'digispot-ai' ),
				__( 'Optional: set a focus keyword to guide on-page optimization for the phrase you want to rank for.', 'digispot-ai' ),
				array(
					'has_keyword'    => false,
					'in_title'       => false,
					'in_description' => false,
					'in_content'     => false,
					'density'        => 0,
				)
			);
		}

		$confidence = $this->content_confidence( $post_id );

		// Prefer rendered title/description (what Google sees) — same source as
		// meta_title / meta_description checkers — so Digispot does not contradict
		// another SEO plugin when it owns the output.
		$rendered    = Digispot_Rendered_Meta::from_html( $this->get_rendered_page_html( $post_id ) );
		$title       = $rendered['title'];
		$description = $rendered['description'];
		// Digispot meta only when rendered empty — never excerpt/post_title synthesis.
		if ( '' === $title ) {
			$title = (string) $this->source( $post_id )->meta( '_digispot_meta_title' );
		}
		if ( '' === $description ) {
			$description = (string) $this->source( $post_id )->meta( '_digispot_meta_description' );
		}
		$content = $this->get_post_content( $post_id );

		$in_title       = $this->keyword_in_text( $focus_keyword, $title );
		$in_description = $this->keyword_in_text( $focus_keyword, $description );
		$in_content     = $this->keyword_in_text( $focus_keyword, $content );
		$density        = $this->calculate_keyword_density( $focus_keyword, $content );

		// 1.0.1: unscored length tip -- a long focus keyword rarely fits how
		// people actually search. Evidence + recommendation only, never a
		// score change (R4).
		$keyword_words   = str_word_count( trim( $focus_keyword ) );
		$long_keyword_tip = '';
		if ( $keyword_words > 6 ) {
			$long_keyword_tip = sprintf( /* translators: %s: number of words */ __( 'Your focus keyword is %s words long — a shorter, more specific phrase usually matches real searches better.', 'digispot-ai' ), $keyword_words );
		}

		$score          = 100;
		$severity       = 'success';
		$message        = __( 'Focus keyword is well optimized', 'digispot-ai' );
		$recommendation = '';
		$issues         = array();

		// Title / description placement is scored by meta_title / meta_description.
		// This checker owns: keyword is set + appears in body.
		if ( ! $in_content ) {
			$score    -= 40;
			$issues[] = __( 'not in content', 'digispot-ai' );
		}

		if ( $score >= 90 ) {
			$severity = 'success';
			$message  = sprintf( /* translators: %s: focus keyword */ __( 'Focus keyword "%s" is used in the content', 'digispot-ai' ), esc_html( $focus_keyword ) );
			if ( ! $in_title || ! $in_description ) {
				$missing_meta = array();
				if ( ! $in_title ) {
					$missing_meta[] = __( 'meta title', 'digispot-ai' );
				}
				if ( ! $in_description ) {
					$missing_meta[] = __( 'meta description', 'digispot-ai' );
				}
				$recommendation = sprintf( /* translators: %s: missing meta */ __( 'Also consider including the focus keyword in your %s (tracked under Meta Title / Meta Description).', 'digispot-ai' ), implode( __( ' and ', 'digispot-ai' ), $missing_meta ) );
			}
		} else {
			// Missing from body is guidance — never critical (dead critical path removed).
			$severity       = 'warning';
			$message        = sprintf( /* translators: %s: focus keyword */ __( 'Focus keyword "%s" is not in the page content', 'digispot-ai' ), esc_html( $focus_keyword ) );
			$recommendation = __( 'Consider using your focus keyword naturally in the page content.', 'digispot-ai' );
			if ( 'low' === $confidence ) {
				$severity       = 'info';
				$recommendation = __( 'Content could not be extracted confidently. After content is available, use the focus keyword naturally in the body.', 'digispot-ai' );
			}
		}

		// Track additional (secondary) keywords for coverage. These do NOT
		// change the primary score — they are reported so the author can see how
		// well each extra keyword is represented across title/desc/content.
		$secondary = $this->analyze_secondary_keywords( $post_id, $title, $description, $content );
		if ( ! empty( $secondary ) ) {
			$uncovered = array();
			foreach ( $secondary as $s ) {
				if ( ! $s['in_title'] && ! $s['in_description'] && ! $s['in_content'] ) {
					$uncovered[] = $s['keyword'];
				}
			}
			if ( ! empty( $uncovered ) ) {
				$note = sprintf( /* translators: %s: comma-separated keywords */ __( 'Additional keyword(s) not found anywhere: %s.', 'digispot-ai' ), implode( ', ', $uncovered ) );
				$recommendation = '' === $recommendation ? $note : trim( $recommendation . ' ' . $note );
			}
		}

		if ( '' !== $long_keyword_tip ) {
			$recommendation = '' === $recommendation ? $long_keyword_tip : trim( $recommendation . ' ' . $long_keyword_tip );
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			$recommendation,
			array(
				'has_keyword'        => true,
				'keyword'            => $focus_keyword,
				'in_title'           => $in_title,
				'in_description'     => $in_description,
				'in_content'         => $in_content,
				'density'            => $density,
				'issues'             => $issues,
				'keyword_words'      => $keyword_words,
				'secondary_keywords' => $secondary,
				'source'             => ( '' !== ( $rendered['title'] ?? '' ) || '' !== ( $rendered['description'] ?? '' ) ) ? 'rendered' : 'meta',
			),
			$confidence
		);
	}

	/**
	 * Analyze coverage of each secondary keyword across title/description/content.
	 *
	 * @return array<int, array{keyword: string, in_title: bool, in_description: bool, in_content: bool, density: float}>
	 */
	private function analyze_secondary_keywords( $post_id, $title, $description, $content ) {
		$keywords = $this->get_secondary_keywords( $post_id );
		$out      = array();
		foreach ( $keywords as $kw ) {
			$out[] = array(
				'keyword'        => $kw,
				'in_title'       => $this->keyword_in_text( $kw, $title ),
				'in_description' => $this->keyword_in_text( $kw, $description ),
				'in_content'     => $this->keyword_in_text( $kw, $content ),
				'density'        => $this->calculate_keyword_density( $kw, $content ),
			);
		}
		return $out;
	}
}
