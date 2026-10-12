<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Open Graph Tags Checker
 *
 * Scores served og:* tags only. Digispot meta without render proof is info.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_OG_Tags extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'og_tags';
		$this->name     = __( 'Open Graph Tags', 'digispot-ai' );
		$this->category = 'meta';
		$this->weight   = 6;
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

		$og_title       = $rendered['og_title'];
		$og_description = $rendered['og_description'];
		$og_image       = $rendered['og_image'];

		$has_title       = '' !== $og_title;
		$has_description = '' !== $og_description;
		$has_image       = '' !== $og_image;

		// Configured in Digispot but not verified on page — or fetch failed entirely.
		if ( '' === $html || ( ! $has_title && ! $has_description && ! $has_image ) ) {
			$cfg_title = $this->source( $post_id )->meta( '_digispot_og_title' );
			$cfg_desc  = $this->source( $post_id )->meta( '_digispot_og_description' );
			$cfg_image = $this->get_og_image( $post_id );
			$has_cfg   = ! empty( $cfg_title ) || ! empty( $cfg_desc ) || ! empty( $cfg_image );

			if ( $has_cfg ) {
				return $this->build_result(
					60,
					'info',
					__( 'Open Graph is configured in Digispot but not verified on the live page', 'digispot-ai' ),
					__( 'Confirm og:title, og:description, and og:image appear in served HTML. Stored Digispot values alone are not proof of emission.', 'digispot-ai' ),
					array(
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
					__( 'Open Graph tags could not be verified (page HTML not fetched)', 'digispot-ai' ),
					__( 'Re-run the audit when the page is publicly reachable, or confirm og:* tags in View Source.', 'digispot-ai' ),
					array(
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

		$score    = 0;
		$missing  = array();
		if ( $has_title ) {
			$score += 40;
		} else {
			$missing[] = 'title';
		}
		if ( $has_description ) {
			$score += 30;
		} else {
			$missing[] = 'description';
		}
		if ( $has_image ) {
			$score += 30;
		} else {
			$missing[] = 'image';
		}

		$severity       = 'info';
		$message        = '';
		$recommendation = '';

		if ( 100 === $score ) {
			$severity = 'success';
			$message  = __( 'Open Graph tags are present on the page', 'digispot-ai' );
		} elseif ( $score >= 70 ) {
			$severity       = 'info';
			$message        = __( 'Open Graph tags are incomplete on the page', 'digispot-ai' );
			$recommendation = sprintf( /* translators: %s: missing */ __( 'Consider adding missing og tags: %s. Social appearance is CTR/UX guidance, not a ranking factor.', 'digispot-ai' ), implode( ', ', $missing ) );
		} else {
			$severity       = 'warning';
			$message        = __( 'Open Graph tags are missing or incomplete on the page', 'digispot-ai' );
			$recommendation = __( 'Add Open Graph tags (title, description, image) to improve how this page appears when shared socially.', 'digispot-ai' );
		}

		$image_size_ok = true;
		if ( $has_image ) {
			$image_id = attachment_url_to_postid( $og_image );
			if ( $image_id ) {
				$image_meta = wp_get_attachment_metadata( $image_id );
				if ( $image_meta && ( (int) $image_meta['width'] < 1200 || (int) $image_meta['height'] < 630 ) ) {
					$score        -= 10;
					$image_size_ok = false;
					$recommendation = trim(
						$recommendation . ' ' . sprintf(
							/* translators: 1: image width in pixels, 2: image height in pixels */
							__( 'OG image dimensions (%1$dx%2$d) are below the usual 1200x630 recommendation.', 'digispot-ai' ),
							(int) $image_meta['width'],
							(int) $image_meta['height']
						)
					);
					// Recalculate severity after dimension deduction.
					if ( $score >= 90 ) {
						$severity = 'success';
					} elseif ( $score >= 70 ) {
						$severity = 'info';
					} else {
						$severity = 'warning';
					}
				}
			}
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			trim( $recommendation ),
			array(
				'has_title'       => $has_title,
				'has_description' => $has_description,
				'has_image'       => $has_image,
				'image_url'       => $og_image,
				'image_size_ok'   => $image_size_ok,
				'missing'         => $missing,
				'source'          => 'rendered',
			)
		);
	}
}
