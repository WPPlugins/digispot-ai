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
		$this->name     = 'Focus Keyword';
		$this->category = 'content';
		$this->weight   = 8;
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		require_once dirname( __DIR__ ) . '/lib/class-rendered-meta.php';

		$focus_keyword = $this->get_focus_keyword( $post_id );

		// No focus keyword set — this checker alone owns that finding.
		// keyword_usage / keyword_density soft-pass so the site-wide list
		// does not show three rows for the same root cause.
		if ( empty( $focus_keyword ) ) {
			return $this->build_result(
				50,
				'info',
				'No focus keyword set',
				'Optional: set a focus keyword to guide on-page optimization for the phrase you want to rank for.',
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
		// Yoast/Rank Math/AIOSEO when they own the output.
		$rendered    = Digispot_Rendered_Meta::from_html( $this->get_rendered_page_html( $post_id ) );
		$title       = $rendered['title'];
		$description = $rendered['description'];
		// Digispot meta only when rendered empty — never excerpt/post_title synthesis.
		if ( '' === $title ) {
			$title = (string) get_post_meta( $post_id, '_digispot_meta_title', true );
		}
		if ( '' === $description ) {
			$description = (string) get_post_meta( $post_id, '_digispot_meta_description', true );
		}
		$content = $this->get_post_content( $post_id );

		$in_title       = $this->keyword_in_text( $focus_keyword, $title );
		$in_description = $this->keyword_in_text( $focus_keyword, $description );
		$in_content     = $this->keyword_in_text( $focus_keyword, $content );
		$density        = $this->calculate_keyword_density( $focus_keyword, $content );

		$score          = 100;
		$severity       = 'success';
		$message        = 'Focus keyword is well optimized';
		$recommendation = '';
		$issues         = array();

		// Title / description placement is scored by meta_title / meta_description.
		// This checker owns: keyword is set + appears in body.
		if ( ! $in_content ) {
			$score    -= 40;
			$issues[] = 'not in content';
		}

		if ( $score >= 90 ) {
			$severity = 'success';
			$message  = 'Focus keyword "' . esc_html( $focus_keyword ) . '" is used in the content';
			if ( ! $in_title || ! $in_description ) {
				$missing_meta = array();
				if ( ! $in_title ) {
					$missing_meta[] = 'meta title';
				}
				if ( ! $in_description ) {
					$missing_meta[] = 'meta description';
				}
				$recommendation = 'Also consider including the focus keyword in your ' . implode( ' and ', $missing_meta ) . ' (tracked under Meta Title / Meta Description).';
			}
		} else {
			// Missing from body is guidance — never critical (dead critical path removed).
			$severity       = 'warning';
			$message        = 'Focus keyword "' . esc_html( $focus_keyword ) . '" is not in the page content';
			$recommendation = 'Consider using your focus keyword naturally in the page content.';
			if ( 'low' === $confidence ) {
				$severity       = 'info';
				$recommendation = 'Content could not be extracted confidently. After content is available, use the focus keyword naturally in the body.';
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
				$note = 'Additional keyword(s) not found anywhere: ' . implode( ', ', $uncovered ) . '.';
				$recommendation = '' === $recommendation ? $note : trim( $recommendation . ' ' . $note );
			}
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
