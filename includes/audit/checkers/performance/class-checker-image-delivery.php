<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Image Delivery Checker (1.0.1, Performance pack)
 *
 * Modern format, explicit dimensions (avoids layout shift) and lazy-loading
 * below the fold -- the first 2 images are exempt from the lazy-load check
 * (they're usually above the fold and SHOULD load eagerly). Info-only.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Image_Delivery extends Digispot_Checker_Base {

	const MODERN_FORMATS = array( 'webp', 'avif' );

	public function __construct() {
		$this->id       = 'image_delivery';
		$this->name     = __( 'Image Delivery', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 2;
	}

	public function pack() {
		return 'performance';
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-image-parser.php';

		$html   = $this->main_html( $post_id );
		$images = Digispot_Image_Parser::from_html( $html );

		if ( empty( $images ) ) {
			return $this->not_applicable( __( 'No images found', 'digispot-ai' ) );
		}

		$modern    = 0;
		$has_dims  = 0;
		$lazy_miss = 0;
		foreach ( $images as $i => $image ) {
			$formats = (array) ( $image['formats'] ?? array() );
			if ( array_intersect( $formats, self::MODERN_FORMATS ) || false !== stripos( $html, 'image/webp' ) ) {
				$modern++;
			}
			if ( ! empty( $image['has_dimensions'] ) ) {
				$has_dims++;
			}
			if ( $i >= 2 && empty( $image['is_lazy'] ) ) {
				$lazy_miss++;
			}
		}

		$total    = count( $images );
		$misses   = array();
		if ( $modern < $total ) {
			$misses[] = sprintf( /* translators: %s: modern */ __( '%s not in a modern format (WebP/AVIF)', 'digispot-ai' ), ( $total - $modern ) );
		}
		if ( $has_dims < $total ) {
			$misses[] = sprintf( /* translators: %s: has dims */ __( '%s missing width/height (layout shift risk)', 'digispot-ai' ), ( $total - $has_dims ) );
		}
		if ( $lazy_miss > 0 ) {
			$misses[] = sprintf( /* translators: %s: lazy miss */ __( '%s below-the-fold image(s) not lazy-loaded', 'digispot-ai' ), $lazy_miss );
		}

		if ( count( $misses ) >= 2 ) {
			return $this->finding( array(
				'severity'       => 'info',
				'score'          => 65,
				'message'        => implode( '; ', $misses ),
				'recommendation' => __( 'Serve modern image formats, set explicit width/height on every image, and lazy-load images below the fold.', 'digispot-ai' ),
				'evidence'       => array( 'total_images' => $total, 'modern' => $modern, 'has_dimensions' => $has_dims, 'lazy_load_misses' => $lazy_miss ),
			) );
		}

		return $this->finding( array(
			'severity' => 'success',
			'score'    => 100,
			'message'  => __( 'Images are well optimized for delivery', 'digispot-ai' ),
			'evidence' => array( 'total_images' => $total ),
		) );
	}
}
