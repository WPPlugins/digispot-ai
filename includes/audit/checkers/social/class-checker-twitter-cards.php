<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Twitter Cards Checker
 *
 * Scores served twitter:* tags (with og:* fallback for fields). Requires
 * twitter:card for "complete". Never critical.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Twitter_Cards extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'twitter_cards';
		$this->name     = __( 'Twitter Cards', 'digispot-ai' );
		$this->category = 'meta';
		$this->weight   = 5;
	}

	/**
	 * @return string
	 */
	public function pack() {
		return 'social';
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-rendered-meta.php';

		$html     = $this->get_rendered_page_html( $post_id );
		$rendered = Digispot_Rendered_Meta::from_html( $html );

		$twitter_card        = $rendered['twitter_card'];
		$twitter_title       = $rendered['twitter_title'] ?: $rendered['og_title'];
		$twitter_description = $rendered['twitter_description'] ?: $rendered['og_description'];
		$twitter_image       = $rendered['twitter_image'] ?: $rendered['og_image'];

		$has_card        = '' !== $twitter_card;
		$has_title       = '' !== $twitter_title;
		$has_description = '' !== $twitter_description;
		$has_image       = '' !== $twitter_image;

		if ( '' === $html || ( ! $has_card && ! $has_title && ! $has_description && ! $has_image ) ) {
			$source_data = $this->source( $post_id );
			$cfg         = $source_data->meta( '_digispot_twitter_title' )
				|| $source_data->meta( '_digispot_twitter_description' )
				|| $source_data->meta( '_digispot_twitter_image' )
				|| $source_data->meta( '_digispot_og_title' );
			if ( $cfg ) {
				return $this->build_result(
					60,
					'info',
					__( 'Twitter Card fields are configured but not verified on the live page', 'digispot-ai' ),
					__( 'Confirm twitter:* (or og:*) tags appear in served HTML. Stored Digispot values alone are not proof of emission.', 'digispot-ai' ),
					array(
						'has_card'        => false,
						'has_title'       => false,
						'has_description' => false,
						'has_image'       => false,
						'source'          => '' === $html ? 'unverified' : 'rendered-missing',
						'configured'      => true,
					),
					'low'
				);
			}

			if ( '' === $html ) {
				return $this->build_result(
					50,
					'info',
					__( 'Twitter Card tags could not be verified (page HTML not fetched)', 'digispot-ai' ),
					__( 'Re-run the audit when the page is publicly reachable, or confirm twitter:* tags in View Source.', 'digispot-ai' ),
					array(
						'has_card'        => false,
						'has_title'       => false,
						'has_description' => false,
						'has_image'       => false,
						'source'          => 'unverified',
						'configured'      => false,
					),
					'low'
				);
			}
		}

		$score   = 0;
		$missing = array();

		if ( $has_card ) {
			$score += 25;
		} else {
			$missing[] = 'card';
		}
		if ( $has_title ) {
			$score += 25;
		} else {
			$missing[] = 'title';
		}
		if ( $has_description ) {
			$score += 25;
		} else {
			$missing[] = 'description';
		}
		if ( $has_image ) {
			$score += 25;
		} else {
			$missing[] = 'image';
		}

		$severity       = 'info';
		$message        = '';
		$recommendation = '';

		if ( 100 === $score && $has_card ) {
			$severity = 'success';
			$message  = __( 'Twitter Card tags are present on the page', 'digispot-ai' );
		} elseif ( $score >= 75 ) {
			$severity       = 'info';
			$message        = __( 'Twitter Card tags are mostly present', 'digispot-ai' );
			$recommendation = sprintf( /* translators: %s: missing */ __( 'Consider adding: %s. twitter:card is required for a complete card.', 'digispot-ai' ), implode( ', ', $missing ) );
		} else {
			$severity       = 'info';
			$message        = __( 'Twitter Card tags are incomplete on the page', 'digispot-ai' );
			$recommendation = __( 'Optional: add Twitter Card tags (card, title, description, image) for richer X/Twitter shares. Not a ranking factor.', 'digispot-ai' );
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			trim( $recommendation ),
			array(
				'has_card'        => $has_card,
				'has_title'       => $has_title,
				'has_description' => $has_description,
				'has_image'       => $has_image,
				'card'            => $twitter_card,
				'image_url'       => $twitter_image,
				'missing'         => $missing,
				'source'          => 'rendered',
			)
		);
	}
}
