<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Viewport Meta Checker
 *
 * Checks the rendered page for a viewport meta tag with width=device-width.
 * Presence is necessary for mobile layout — not a full "mobile friendly" test.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Mobile_Friendly extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'mobile_friendly';
		$this->name     = 'Viewport Meta';
		$this->category = 'technical';
		$this->weight   = 9;
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		$html = $this->get_rendered_page_html( $post_id );

		// Never invent success from out-of-context wp_head() — only rendered HTML.
		if ( '' === $html ) {
			return $this->build_result(
				40,
				'warning',
				'Viewport meta could not be verified (page HTML not fetched)',
				'Re-run when the page is publicly reachable, or confirm <meta name="viewport" content="width=device-width, initial-scale=1"> in View Source.',
				array(
					'has_viewport'     => false,
					'has_device_width' => false,
					'viewport_content' => '',
					'source'           => 'unverified',
				),
				'low'
			);
		}

		$viewport = $this->parse_viewport_from_html( $html, 'rendered' );

		if ( $viewport['present'] && $viewport['has_device_width'] ) {
			$score          = 100;
			$severity       = 'success';
			$message        = 'Page includes a viewport meta tag with width=device-width';
			$recommendation = 'For a fuller mobile UX check, use PageSpeed Insights / Core Web Vitals — this check only verifies the viewport tag.';
			$confidence     = 'high';
		} elseif ( $viewport['present'] ) {
			$score          = 70;
			$severity       = 'info';
			$message        = 'Viewport meta tag found but may not use width=device-width';
			$recommendation = 'Prefer content="width=device-width, initial-scale=1". A viewport alone does not prove the page is mobile-friendly.';
			$confidence     = 'high';
		} else {
			$score          = 40;
			$severity       = 'warning';
			$message        = 'No viewport meta tag detected on the rendered page';
			$recommendation = 'Add <meta name="viewport" content="width=device-width, initial-scale=1"> in the document head. Google uses mobile-first indexing.';
			$confidence     = 'high';
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			$recommendation,
			array(
				'has_viewport'     => $viewport['present'],
				'has_device_width' => $viewport['has_device_width'],
				'viewport_content' => $viewport['content'],
				'source'           => $viewport['source'],
			),
			$confidence
		);
	}

	/**
	 * @param string $html   HTML fragment.
	 * @param string $source Source label.
	 * @return array{present:bool,has_device_width:bool,content:string,source:string}
	 */
	private function parse_viewport_from_html( $html, $source ) {
		if ( preg_match( '/<meta[^>]+name=["\']viewport["\'][^>]*>/i', $html, $m ) ) {
			$content = '';
			if ( preg_match( '/content=(["\'])(.*?)\1/i', $m[0], $c ) ) {
				$content = $c[2];
			}
			$has_device_width = (bool) preg_match( '/width\s*=\s*device-width/i', $content );
			return array(
				'present'          => true,
				'has_device_width' => $has_device_width,
				'content'          => $content,
				'source'           => $source,
			);
		}

		return array(
			'present'          => false,
			'has_device_width' => false,
			'content'          => '',
			'source'           => $source,
		);
	}
}
