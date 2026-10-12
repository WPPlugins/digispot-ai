<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * H1 Tag Checker
 *
 * Checks H1 presence. Multiple H1s are informational (Google allows them).
 * Keyword in H1 is a soft recommendation.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_H1_Tag extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'h1_tag';
		$this->name     = __( 'H1 Tag', 'digispot-ai' );
		$this->category = 'content';
		$this->weight   = 9;
	}

	/**
	 * @return string[]
	 */
	public function fix_ops() {
		return array( 'set_h1' );
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		$headings      = $this->get_headings( $post_id );
		$h1_tags       = $headings['h1'];
		$h1_count      = count( $h1_tags );
		$focus_keyword = $this->get_focus_keyword( $post_id );

		$score          = 100;
		$severity       = 'success';
		$message        = '';
		$recommendation = '';
		$has_keyword    = null;

		if ( 0 === $h1_count ) {
			$score          = 30;
			$severity       = 'warning';
			$message        = __( 'No H1 tag found', 'digispot-ai' );
			$recommendation = __( 'Add a clear main heading (H1) so readers and search engines can identify the page topic.', 'digispot-ai' );
		} elseif ( 1 === $h1_count ) {
			$message = __( 'Page has one H1 tag', 'digispot-ai' );
		} else {
			$score          = 80;
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: h1 count */ __( 'Multiple H1 tags found (%s)', 'digispot-ai' ), $h1_count );
			$recommendation = __( 'Multiple H1s are allowed. Prefer one clear main title if the page topic is unclear to readers.', 'digispot-ai' );
		}

		if ( $h1_count > 0 && ! empty( $focus_keyword ) ) {
			$has_keyword = false;
			foreach ( $h1_tags as $h1 ) {
				if ( $this->keyword_in_text( $focus_keyword, $h1 ) ) {
					$has_keyword = true;
					break;
				}
			}

			if ( ! $has_keyword ) {
				$recommendation = trim(
					$recommendation . ' ' . sprintf( /* translators: %s: focus keyword */ __( 'Consider including your focus keyword "%s" in an H1 when it reads naturally.', 'digispot-ai' ), esc_html( $focus_keyword ) )
				);
			}
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			$recommendation,
			array(
				'h1_count'    => $h1_count,
				'h1_tags'     => $h1_tags,
				'has_keyword' => $has_keyword,
			)
		);
	}
}
