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
		$this->name     = __( 'Internal Links', 'digispot-ai' );
		$this->category = 'content';
		$this->weight   = 7;
	}

	/**
	 * href => true for internal links written in the content (not auto links).
	 *
	 * @param array $links Parsed links.
	 * @return array<string, bool>
	 */
	private static function content_hrefs( array $links ) {
		$out = array();
		foreach ( Digispot_Link_Parser::internal( $links ) as $l ) {
			if ( empty( $l['auto'] ) ) {
				$out[ $l['href'] ] = true;
			}
		}
		return $out;
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		$post = $this->source( $post_id )->post();
		if ( ! $post ) {
			return $this->build_result( 0, 'error', __( 'Post not found', 'digispot-ai' ), '', array() );
		}

		require_once dirname( __DIR__, 2 ) . '/lib/class-link-parser.php';

		// Parse content links from the main region (excludes nav/footer, includes
		// builder content). Mailto/tel/#anchor/js are NOT counted as content links.
		$rendered = $this->get_rendered_page_html( $post_id );
		$region   = '' !== $rendered ? $this->extract_main_region( $rendered ) : $this->get_rendered_content( $post );

		$links    = Digispot_Link_Parser::from_html( $region, home_url() );
		// Dedupe internal links by href.
		$internal = array();
		$auto     = array();
		foreach ( Digispot_Link_Parser::internal( $links ) as $l ) {
			$internal[ $l['href'] ] = true;
			if ( ! empty( $l['auto'] ) ) {
				$auto[ $l['href'] ] = true;
			}
		}
		$internal_count = count( $internal );
		// Links added on display by auto-link rules count (visitors and search
		// engines see them) but are reported apart from links in the content.
		$auto_count = count( array_diff_key( $auto, self::content_hrefs( $links ) ) );
		$word_count     = $this->word_count( $this->get_post_content( $post_id ) );

		$score          = 0;
		$severity       = 'warning';
		$message        = '';
		$recommendation = '';

		if ( $internal_count === 0 ) {
			$score          = 40;
			$severity       = 'info';
			$message        = __( 'No internal links found', 'digispot-ai' );
			$recommendation = __( 'Consider adding a few internal links to related content when it helps readers navigate.', 'digispot-ai' );
		} elseif ( $internal_count === 1 ) {
			$score          = 70;
			$severity       = 'info';
			$message        = __( 'Only 1 internal link found', 'digispot-ai' );
			$recommendation = __( 'Consider adding 1–2 more internal links to related content if useful for readers.', 'digispot-ai' );
		} elseif ( $internal_count >= 2 && $internal_count <= 5 ) {
			$score    = 100;
			$severity = 'success';
			$message  = sprintf( /* translators: %s: internal count */ __( '%s internal links found', 'digispot-ai' ), $internal_count );
		} elseif ( $internal_count <= 10 ) {
			$score    = 90;
			$severity = 'success';
			$message  = sprintf( /* translators: %s: internal count */ __( '%s internal links found', 'digispot-ai' ), $internal_count );
		} else {
			$score          = 70;
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: internal count */ __( '%s internal links found (many)', 'digispot-ai' ), $internal_count );
			$recommendation = __( 'Consider whether every link helps the reader. Link count alone is guidance, not a ranking rule.', 'digispot-ai' );
		}

		if ( $auto_count > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of links added by auto-link rules */
				_n( '(%d added automatically by an auto-link rule)', '(%d added automatically by auto-link rules)', $auto_count, 'digispot-ai' ),
				$auto_count
			);
		}

		return $this->finding( array(
			'severity'       => $severity,
			'score'          => $score,
			'impact'         => 'medium',
			'message'        => $message,
			'recommendation' => $recommendation,
			'evidence'       => array(
				'internal_links' => $internal_count,
				'auto_links'     => $auto_count,
				'word_count'     => $word_count,
			),
		) );
	}
}
