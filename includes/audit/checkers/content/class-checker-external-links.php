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
		$this->name     = __( 'External Links', 'digispot-ai' );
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
		$post = $this->source( $post_id )->post();
		if ( ! $post ) {
			return $this->build_result( 0, 'error', __( 'Post not found', 'digispot-ai' ), '', array() );
		}

		require_once dirname( __DIR__, 2 ) . '/lib/class-link-parser.php';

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
			$message        = __( 'No external links found', 'digispot-ai' );
			$recommendation = __( 'Optional: consider linking to a reputable external source when it helps readers. Outbound links are guidance, not a ranking requirement.', 'digispot-ai' );
		} elseif ( $external_count >= 1 && $external_count <= 3 ) {
			$score    = 100;
			$severity = 'success';
			$message  = sprintf( /* translators: %s: external count */ __( '%s external link(s) found', 'digispot-ai' ), $external_count );
		} elseif ( $external_count <= 10 ) {
			$score          = 90;
			$severity       = 'success';
			$message        = sprintf( /* translators: %s: external count */ __( '%s external links found', 'digispot-ai' ), $external_count );
			$recommendation = __( 'Ensure external links add value for readers.', 'digispot-ai' );
		} else {
			$score          = 70;
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: external count */ __( 'Many external links found (%s)', 'digispot-ai' ), $external_count );
			$recommendation = __( 'Consider whether every outbound link is necessary for the reader.', 'digispot-ai' );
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
