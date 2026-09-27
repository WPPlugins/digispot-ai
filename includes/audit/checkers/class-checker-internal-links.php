<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Internal Links Checker
 *
 * Checks if content has internal links to other pages on the site.
 * Internal linking improves SEO and user navigation.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Internal_Links extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'internal_links';
		$this->name     = 'Internal Links';
		$this->category = 'content';
		$this->weight   = 7;
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return $this->build_result( 0, 'error', 'Post not found', '', array() );
		}

		require_once dirname( __DIR__ ) . '/lib/class-link-parser.php';

		// Parse content links from the main region (excludes nav/footer, includes
		// builder content). Mailto/tel/#anchor/js are NOT counted as content links.
		$rendered = $this->get_rendered_page_html( $post_id );
		$region   = '' !== $rendered ? $this->extract_main_region( $rendered ) : $this->get_rendered_content( $post );

		$links    = Digispot_Link_Parser::from_html( $region, home_url() );
		// Dedupe internal links by href.
		$internal = array();
		foreach ( Digispot_Link_Parser::internal( $links ) as $l ) {
			$internal[ $l['href'] ] = true;
		}
		$internal_count = count( $internal );
		$word_count     = $this->word_count( $this->get_post_content( $post_id ) );

		$score          = 0;
		$severity       = 'warning';
		$message        = '';
		$recommendation = '';

		if ( $internal_count === 0 ) {
			$score          = 40;
			$severity       = 'info';
			$message        = 'No internal links found';
			$recommendation = 'Consider adding a few internal links to related content when it helps readers navigate.';
		} elseif ( $internal_count === 1 ) {
			$score          = 70;
			$severity       = 'info';
			$message        = 'Only 1 internal link found';
			$recommendation = 'Consider adding 1–2 more internal links to related content if useful for readers.';
		} elseif ( $internal_count >= 2 && $internal_count <= 5 ) {
			$score    = 100;
			$severity = 'success';
			$message  = "{$internal_count} internal links found";
		} elseif ( $internal_count <= 10 ) {
			$score    = 90;
			$severity = 'success';
			$message  = "{$internal_count} internal links found";
		} else {
			$score          = 70;
			$severity       = 'info';
			$message        = "{$internal_count} internal links found (many)";
			$recommendation = 'Consider whether every link helps the reader. Link count alone is guidance, not a ranking rule.';
		}

		return $this->finding( array(
			'severity'       => $severity,
			'score'          => $score,
			'impact'         => 'medium',
			'message'        => $message,
			'recommendation' => $recommendation,
			'evidence'       => array(
				'internal_links' => $internal_count,
				'word_count'     => $word_count,
			),
		) );
	}
}
