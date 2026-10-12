<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Keyword Usage Checker
 *
 * Checks if focus keyword appears in strategic locations
 * (first paragraph, headings, URL).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Keyword_Usage extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'keyword_usage';
		$this->name     = __( 'Keyword Usage', 'digispot-ai' );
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
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		$focus_keyword = $this->get_focus_keyword( $post_id );

		if ( empty( $focus_keyword ) ) {
			// Soft-pass: Focus Keyword owns "no keyword set" (one clear warning).
			return $this->build_result(
				100,
				'success',
				__( 'Set a focus keyword to check usage', 'digispot-ai' ),
				'',
				array(
					'has_keyword'        => false,
					'in_first_paragraph' => false,
					'in_headings'        => false,
					'in_url'             => false,
					'skipped'            => true,
				)
			);
		}

		$headings  = $this->get_headings( $post_id );
		$permalink = $this->get_permalink( $post_id );

		$first_para    = $this->get_first_paragraph_text( $post_id );
		$in_first_para = $this->keyword_in_text( $focus_keyword, $first_para );

		// 1.0.1: focus keyword in an image's alt text (R5 -- extends this
		// checker rather than a new one; the penalty applies only when the
		// page actually has images, so an image-less page never drifts).
		require_once dirname( __DIR__, 2 ) . '/lib/class-image-parser.php';
		$main_html  = $this->extract_main_region( $this->get_rendered_page_html( $post_id ) );
		$images     = '' !== $main_html ? Digispot_Image_Parser::from_html( $main_html ) : array();
		$has_images = ! empty( $images );
		$in_alt     = false;
		foreach ( $images as $image ) {
			if ( $this->keyword_in_text( $focus_keyword, (string) ( $image['alt'] ?? '' ) ) ) {
				$in_alt = true;
				break;
			}
		}

		// Check headings
		$in_headings = false;
		foreach ( $headings as $level => $heading_texts ) {
			foreach ( $heading_texts as $heading_text ) {
				if ( $this->keyword_in_text( $focus_keyword, $heading_text ) ) {
					$in_headings = true;
					break 2;
				}
			}
		}

		// Check URL slug — hyphen-aware so multi-word keywords match the slug
		// ("digital marketing" matches "digital-marketing").
		require_once dirname( __DIR__, 2 ) . '/lib/class-keyword-matcher.php';
		$url_slug = basename( (string) wp_parse_url( $permalink, PHP_URL_PATH ) );
		$in_url   = Digispot_Keyword_Matcher::in_slug( $focus_keyword, $url_slug );

		$score    = 100;
		$severity = 'success';
		$message  = __( 'Focus keyword is strategically placed', 'digispot-ai' );
		$recommendation = '';
		$missing  = array();

		if ( ! $in_first_para ) {
			$score  -= 30;
			$missing[] = __( 'first paragraph', 'digispot-ai' );
		}

		if ( ! $in_headings ) {
			$score  -= 25;
			$missing[] = 'headings';
		}

		if ( ! $in_url ) {
			$score  -= 20;
			$missing[] = 'URL';
		}

		if ( $has_images && ! $in_alt ) {
			$score    -= 15;
			$missing[] = __( 'image alt text', 'digispot-ai' );
		}

		if ( $score >= 90 ) {
			$severity = 'success';
			$message  = sprintf( /* translators: %s: focus keyword */ __( 'Focus keyword "%s" is well placed', 'digispot-ai' ), esc_html( $focus_keyword ) );
		} else {
			// Placement checklist is a recommendation — never critical/warning.
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: focus keyword */ __( 'Focus keyword "%s" placement could be improved', 'digispot-ai' ), esc_html( $focus_keyword ) );
			$recommendation = sprintf( /* translators: %s: missing */ __( 'Consider including your focus keyword in: %s. This is optional guidance, not a ranking rule.', 'digispot-ai' ), implode( ', ', $missing ) );
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			$recommendation,
			array(
				'has_keyword'         => true,
				'keyword'             => $focus_keyword,
				'in_first_paragraph'  => $in_first_para,
				'in_headings'         => $in_headings,
				'in_url'              => $in_url,
				'has_images'          => $has_images,
				'in_image_alt'        => $in_alt,
				'missing'             => $missing,
			)
		);
	}

	/**
	 * First intro block for keyword placement — prefer real <p> before strip_tags.
	 * Fallback: first ~180 words (not the whole body).
	 *
	 * @param int $post_id Post ID
	 * @return string
	 */
	private function get_first_paragraph_text( $post_id ) {
		$html = $this->extract_main_region( $this->get_rendered_page_html( $post_id ) );
		if ( '' === $html ) {
			$post = $this->source( $post_id )->post();
			if ( $post ) {
				$html = (string) apply_filters( 'the_content', $post->post_content );
			}
		}

		if ( '' !== $html && preg_match( '/<p\b[^>]*>(.*?)<\/p>/is', $html, $m ) ) {
			$text = trim( wp_strip_all_tags( $m[1] ) );
			if ( '' !== $text ) {
				return $text;
			}
		}

		// Block-ish separators in raw HTML (div/section) when no <p>.
		if ( '' !== $html && preg_match( '/<(?:div|section|blockquote)\b[^>]*>(.*?)<\/(?:div|section|blockquote)>/is', $html, $m ) ) {
			$text = trim( wp_strip_all_tags( $m[1] ) );
			if ( '' !== $text ) {
				return wp_trim_words( $text, 180, '' );
			}
		}

		$content = $this->get_post_content( $post_id );
		return wp_trim_words( $content, 180, '' );
	}
}
