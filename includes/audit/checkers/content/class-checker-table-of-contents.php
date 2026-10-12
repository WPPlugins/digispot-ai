<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Table of Contents Checker (1.0.1)
 *
 * Long content (>1500 words) without a table of contents is harder to
 * scan and less likely to win a "jump to section" featured snippet.
 * Detects a nav/TOC block, a table-of-contents Gutenberg block comment, or
 * enough in-page anchor links to headings.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Table_Of_Contents extends Digispot_Checker_Base {

	const WORD_THRESHOLD = 1500;

	public function __construct() {
		$this->id       = 'table_of_contents';
		$this->name     = __( 'Table of Contents', 'digispot-ai' );
		$this->category = 'content';
		$this->weight   = 3;
	}

	public function pack() {
		return 'content';
	}

	public function check( $post_id ) {
		$content = $this->get_post_content( $post_id );
		$words   = $this->word_count( $content );

		if ( $words <= self::WORD_THRESHOLD ) {
			return $this->not_applicable(
				__( 'Content is short enough that a table of contents is optional', 'digispot-ai' ),
				array( 'evidence' => array( 'word_count' => $words ) )
			);
		}

		$html = $this->main_html( $post_id );

		$has_nav_toc   = (bool) preg_match( '/<nav\b[^>]*(?:class|id)=["\'][^"\']*toc[^"\']*["\']/i', $html );
		$has_toc_block = false !== strpos( $html, 'wp:table-of-contents' ) || false !== strpos( $html, 'wp:*table-of-contents' );
		$anchor_count  = preg_match_all( '/href=["\']#[^"\']+["\']/i', $html );
		$has_anchors   = $anchor_count >= 3;

		if ( $has_nav_toc || $has_toc_block || $has_anchors ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'Long content includes a table of contents', 'digispot-ai' ),
				'evidence' => array( 'word_count' => $words ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'info',
			'score'          => 75,
			'message'        => sprintf( /* translators: %s: words */ __( 'Long content (%s words) has no table of contents', 'digispot-ai' ), $words ),
			'recommendation' => __( 'Add a table of contents so readers (and search engines) can jump to the section they need.', 'digispot-ai' ),
			'evidence'       => array( 'word_count' => $words ),
		) );
	}
}
