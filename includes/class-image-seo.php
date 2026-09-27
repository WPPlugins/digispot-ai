<?php
/**
 * Automated Image SEO Module
 *
 * Automatically injects missing alt attributes and title tags into images
 * based on the filename or post title, mimicking Rank Math PRO's image SEO features.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Image_SEO {

	/**
	 * Initialize the module
	 */
	public function __construct() {
		// Filter content on the frontend to inject missing alt tags dynamically.
		// Priority 99 to run after most other filters (like do_shortcode or wpautop).
		add_filter( 'the_content', array( $this, 'add_missing_alt_tags' ), 99 );
		add_filter( 'post_thumbnail_html', array( $this, 'add_missing_alt_tags' ), 99 );
	}

	/**
	 * Parse HTML content and add missing alt attributes to <img> tags.
	 *
	 * @param string $content The HTML content.
	 * @return string The modified HTML content.
	 */
	public function add_missing_alt_tags( $content ) {
		// Only run on frontend
		if ( is_admin() || empty( $content ) || ! is_string( $content ) ) {
			return $content;
		}

		// Don't run in REST API or feed context
		if ( wp_is_json_request() || is_feed() ) {
			return $content;
		}

		// Find all image tags
		if ( ! preg_match_all( '/<img[^>]+>/i', $content, $matches, PREG_SET_ORDER ) ) {
			return $content;
		}

		$post = get_post();
		$post_title = $post ? $post->post_title : '';

		foreach ( $matches as $match ) {
			$img_tag = $match[0];

			// Check if alt attribute exists and is not empty
			$has_alt = preg_match( '/alt=[\'"]([^\'"]+)[\'"]/i', $img_tag, $alt_match );
			
			// If alt is missing or empty, generate one
			if ( ! $has_alt || empty( trim( $alt_match[1] ?? '' ) ) ) {
				$generated_alt = $this->generate_alt_text( $img_tag, $post_title );
				
				if ( ! empty( $generated_alt ) ) {
					$escaped_alt = esc_attr( $generated_alt );
					
					if ( ! $has_alt ) {
						// Alt attribute completely missing, append it
						$new_img_tag = str_replace( '<img ', '<img alt="' . $escaped_alt . '" ', $img_tag );
					} else {
						// Alt attribute exists but is empty (e.g. alt="")
						$new_img_tag = preg_replace( '/alt=[\'"][\'"]/i', 'alt="' . $escaped_alt . '"', $img_tag );
					}
					
					$content = str_replace( $img_tag, $new_img_tag, $content );
				}
			}
		}

		return $content;
	}

	/**
	 * Generate an alt text for an image based on its source URL or post title.
	 *
	 * @param string $img_tag The full <img> tag.
	 * @param string $post_title The title of the current post.
	 * @return string The generated alt text.
	 */
	private function generate_alt_text( $img_tag, $post_title ) {
		// First try to extract the image filename from the src attribute
		if ( preg_match( '/src=[\'"]([^\'"]+)[\'"]/i', $img_tag, $src_match ) ) {
			$url = $src_match[1];
			$filename = pathinfo( wp_basename( $url ), PATHINFO_FILENAME );
			
			// Clean up the filename: remove dimensions (e.g. image-150x150) and convert hyphens/underscores to spaces
			$filename = preg_replace( '/-\d+x\d+$/i', '', $filename );
			$clean_name = str_replace( array( '-', '_' ), ' ', $filename );
			
			if ( ! empty( trim( $clean_name ) ) ) {
				return ucwords( $clean_name );
			}
		}

		// Fallback to post title
		if ( ! empty( $post_title ) ) {
			return $post_title;
		}

		return 'Image';
	}
}
