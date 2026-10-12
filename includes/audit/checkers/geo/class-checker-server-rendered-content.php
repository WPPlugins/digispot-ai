<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Server-Rendered Content Checker (1.0.1, GEO pack)
 *
 * AI crawlers mostly don't execute JavaScript -- content injected only
 * client-side is invisible to them. Compares the fetched (server) HTML's
 * main-region text against the editor's own content word count. Never runs
 * in preview (a draft has no independently "fetched" page to compare against).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Server_Rendered_Content extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'server_rendered_content';
		$this->name     = __( 'Server-Rendered Content', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 3;
	}

	public function pack() {
		return 'geo';
	}

	public function cost() {
		return 'network';
	}

	/** Never live -- needs the real fetched page, not a draft overlay. */
	public function supports_preview() {
		return false;
	}

	public function check( $post_id ) {
		$source        = $this->source( $post_id );
		$fetched_html  = $source->rendered_html();
		if ( '' === $fetched_html ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 100,
				'confidence'         => 'low',
				'exclude_from_score' => true,
				'message'            => __( 'Couldn\'t fetch the live page to compare', 'digispot-ai' ),
			) );
		}

		$fetched_words = $this->word_count( wp_strip_all_tags( $this->extract_main_region( $fetched_html ) ) );
		$editor_words  = $this->word_count( wp_strip_all_tags( $source->content_html() ) );

		if ( $editor_words < 100 ) {
			return $this->not_applicable( __( 'Not enough content to compare reliably', 'digispot-ai' ) );
		}

		$ratio = $fetched_words / $editor_words;
		if ( $ratio < 0.5 ) {
			return $this->finding( array(
				'severity'       => 'warning',
				'score'          => 45,
				'message'        => __( 'Much of this page\'s content is missing from the server-rendered HTML', 'digispot-ai' ),
				'recommendation' => __( 'AI crawlers mostly read the server-rendered HTML, not JavaScript-injected content -- make sure the full content renders without JS.', 'digispot-ai' ),
				'evidence'       => array( 'fetched_words' => $fetched_words, 'editor_words' => $editor_words, 'ratio' => round( $ratio, 2 ) ),
			) );
		}

		return $this->finding( array(
			'severity' => 'success',
			'score'    => 100,
			'message'  => __( 'Content is fully present in the server-rendered HTML', 'digispot-ai' ),
			'evidence' => array( 'fetched_words' => $fetched_words, 'editor_words' => $editor_words ),
		) );
	}
}
