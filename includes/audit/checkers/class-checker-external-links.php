<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * External Links Checker
 *
 * Checks if content has external links and if they use proper attributes
 * (nofollow for untrusted sources, target blank for external sites).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_External_Links extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'external_links';
		$this->name     = 'External Links';
		$this->category = 'content';
		$this->weight   = 5;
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

		$rendered = $this->get_rendered_page_html( $post_id );
		$region   = '' !== $rendered ? $this->extract_main_region( $rendered ) : $this->get_rendered_content( $post );

		$links     = Digispot_Link_Parser::from_html( $region, home_url() );
		$external  = Digispot_Link_Parser::external( $links );

		// Followed = passes link equity (NOT nofollow/sponsored/ugc — the modern
		// Google attributes, not just 'nofollow').
		$followed = 0;
		foreach ( $external as $l ) {
			if ( Digispot_Link_Parser::is_followed( $l ) ) {
				$followed++;
			}
		}
		$external_count          = count( $external );
		$external_with_nofollow  = $external_count - $followed;

		$score          = 100;
		$severity       = 'success';
		$message        = '';
		$recommendation = '';

		if ( $external_count === 0 ) {
			$score          = 90;
			$severity       = 'info';
			$message        = 'No external links found';
			$recommendation = 'Optional: consider linking to a reputable external source when it helps readers. Outbound links are guidance, not a ranking requirement.';
		} elseif ( $external_count >= 1 && $external_count <= 3 ) {
			$score    = 100;
			$severity = 'success';
			$message  = "{$external_count} external link(s) found";
		} elseif ( $external_count <= 10 ) {
			$score          = 90;
			$severity       = 'success';
			$message        = "{$external_count} external links found";
			$recommendation = 'Ensure external links add value for readers.';
		} else {
			$score          = 70;
			$severity       = 'info';
			$message        = "Many external links found ({$external_count})";
			$recommendation = 'Consider whether every outbound link is necessary for the reader.';
		}

		return $this->finding( array(
			'severity'       => $severity,
			'score'          => $score,
			'impact'         => 'low',
			'message'        => $message,
			'recommendation' => trim( $recommendation ),
			'evidence'       => array(
				'external_links' => $external_count,
				'followed'       => $followed,
				'nofollowed'     => $external_with_nofollow,
			),
		) );
	}
}
