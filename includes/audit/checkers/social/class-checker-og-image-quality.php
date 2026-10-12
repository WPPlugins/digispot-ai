<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * OG Image Quality Checker (1.0.1, Social pack)
 *
 * The recommended Open Graph image size is 1200x630 -- smaller gets
 * cropped/blurred on Facebook/LinkedIn/X previews. Reads the RENDERED
 * og:image (what's actually served), not just the stored meta field.
 * Never live -- a preview's og:image may point at an unsaved attachment
 * this check can't yet resolve reliably.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Og_Image_Quality extends Digispot_Checker_Base {

	const MIN_WIDTH  = 1200;
	const MIN_HEIGHT = 630;

	public function __construct() {
		$this->id       = 'og_image_quality';
		$this->name     = __( 'Social Image Quality', 'digispot-ai' );
		$this->category = 'meta';
		$this->weight   = 2;
	}

	public function pack() {
		return 'social';
	}

	public function cost() {
		return 'network';
	}

	/** Stored-only -- never runs from a draft preview. */
	public function supports_preview() {
		return false;
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-rendered-meta.php';

		$rendered = Digispot_Rendered_Meta::from_html( $this->get_rendered_page_html( $post_id ) );
		$image    = (string) ( $rendered['og_image'] ?? '' );
		if ( '' === $image ) {
			$image = $this->get_og_image( $post_id );
		}

		if ( '' === $image ) {
			return $this->not_applicable( __( 'No social share image set', 'digispot-ai' ) );
		}

		$attachment_id = attachment_url_to_postid( $image );
		if ( $attachment_id ) {
			$meta = wp_get_attachment_metadata( $attachment_id );
			$w    = (int) ( $meta['width'] ?? 0 );
			$h    = (int) ( $meta['height'] ?? 0 );
			if ( $w >= self::MIN_WIDTH && $h >= self::MIN_HEIGHT ) {
				return $this->finding( array(
					'severity' => 'success',
					'score'    => 100,
					'message'  => sprintf( /* translators: 1: w, 2: h */ __( 'Social image is %1$sx%2$s -- meets the 1200x630 recommendation', 'digispot-ai' ), $w, $h ),
				) );
			}
			return $this->finding( array(
				'severity'       => 'info',
				'score'          => 65,
				'message'        => ( $w && $h ) ? sprintf( /* translators: 1: w, 2: h */ __( 'Social image is only %1$sx%2$s', 'digispot-ai' ), $w, $h ) : __( 'Could not read the social image dimensions', 'digispot-ai' ),
				'recommendation' => __( 'Use an image at least 1200x630 so it isn\'t cropped or blurred when shared.', 'digispot-ai' ),
			) );
		}

		// External/remote image -- just confirm it's reachable.
		$status = $this->http_probe_status( $image );
		if ( 200 === $status ) {
			return $this->finding( array(
				'severity'   => 'info',
				'score'      => 80,
				'confidence' => 'low',
				'message'    => __( 'Social image is reachable but its dimensions could not be verified (external URL)', 'digispot-ai' ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'info',
			'score'          => 50,
			'message'        => sprintf( /* translators: %s: status */ __( 'Social image returned status %s', 'digispot-ai' ), $status ),
			'recommendation' => __( 'Confirm the social share image URL is reachable and at least 1200x630.', 'digispot-ai' ),
		) );
	}
}
