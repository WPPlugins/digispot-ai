<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * URL Structure Checker
 *
 * Checks if URL is SEO-friendly (short, descriptive, lowercase, no special chars).
 * Good URLs improve click-through rates and SEO.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_URL_Structure extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'url_structure';
		$this->name     = __( 'URL Structure', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 7;
	}

	/**
	 * SEO-labelled pack even though the legacy category stays 'technical'
	 * (URL structure is on-page SEO guidance, not a site-technical check).
	 *
	 * @return string
	 */
	public function pack() {
		return 'seo';
	}

	/**
	 * @return array
	 */
	public function instant_rule() {
		return array(
			'id'      => 'url_structure',
			'kind'    => 'keyword_in',
			'targets' => array( 'slug' ),
		);
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		$permalink   = $this->get_permalink( $post_id );
		$url_path    = wp_parse_url( $permalink, PHP_URL_PATH );
		$slug        = basename( $url_path );
		$focus_keyword = $this->get_focus_keyword( $post_id );

		// Check if this URL redirects
		$redirect = $this->get_redirect_for_url( $permalink );

		if ( $redirect ) {
			// Digispot redirect table only — do not claim destination slug was analyzed.
			$destination_path = wp_parse_url( $redirect['destination'], PHP_URL_PATH );
			$destination_slug = basename( (string) $destination_path );

			return $this->build_result(
				70,
				'info',
				__( 'This page has a Digispot redirect configured', 'digispot-ai' ),
				sprintf(
					/* translators: 1: this page's URL, 2: redirect destination URL, 3: HTTP status code */
					__( 'The permalink %1$s redirects to %2$s (HTTP %3$d) in Digispot redirects. Slug quality was not re-scored for the destination. Confirm the redirect is intentional.', 'digispot-ai' ),
					$permalink,
					$redirect['destination'],
					$redirect['type']
				),
				array(
					'source_url'       => $permalink,
					'destination_url'  => $redirect['destination'],
					'redirect_type'    => $redirect['type'],
					'source_slug'      => $slug,
					'destination_slug' => $destination_slug,
					'is_redirected'    => true,
					'note'             => 'Redirect detected in Digispot redirects table only; destination slug not scored',
				)
			);
		}

		$slug_length = strlen( $slug );
		$word_count  = str_word_count( str_replace( '-', ' ', $slug ) );

		$score          = 100;
		$severity       = 'success';
		$message        = __( 'URL structure is SEO-friendly', 'digispot-ai' );
		$recommendation = '';
		$issues         = array();

		// Check length (ideal: 3-5 words, max 75 chars)
		if ( $slug_length > 75 ) {
			$score  -= 20;
			$issues[] = __( 'URL too long', 'digispot-ai' );
		} elseif ( $slug_length > 60 ) {
			$score  -= 10;
			$issues[] = __( 'URL slightly long', 'digispot-ai' );
		}

		// Check if it has words (not just numbers)
		if ( $word_count < 2 ) {
			$score  -= 15;
			$issues[] = __( 'URL not descriptive', 'digispot-ai' );
		}

		// Check for characters outside lowercase letters, numbers, hyphens.
		// Uppercase and underscores are covered here once (no double penalty).
		if ( preg_match( '/[^a-z0-9\-]/', $slug ) ) {
			$score -= 15;
			if ( preg_match( '/[A-Z]/', $slug ) ) {
				$issues[] = __( 'contains uppercase letters', 'digispot-ai' );
			} elseif ( false !== strpos( $slug, '_' ) ) {
				$issues[] = __( 'uses underscores instead of hyphens', 'digispot-ai' );
			} else {
				$issues[] = __( 'contains special characters', 'digispot-ai' );
			}
		}

		// Bonus / note: focus keyword in URL (hyphen-aware — same as keyword_usage).
		// Do not hard-penalize here; keyword_usage already scores URL placement.
		$has_keyword = false;
		if ( ! empty( $focus_keyword ) ) {
			require_once dirname( __DIR__, 2 ) . '/lib/class-keyword-matcher.php';
			$has_keyword = Digispot_Keyword_Matcher::in_slug( $focus_keyword, $slug );
			if ( $has_keyword ) {
				$score = min( 100, $score + 10 );
			} elseif ( $score >= 90 ) {
				$recommendation = __( 'Consider including your focus keyword in the URL slug for stronger relevance.', 'digispot-ai' );
			}
		}

		// Slug hygiene is informational guidance only.
		if ( $score >= 90 ) {
			$severity = 'success';
			$message  = __( 'URL structure looks SEO-friendly', 'digispot-ai' );
		} else {
			$severity       = 'info';
			$message        = __( 'URL structure could be improved', 'digispot-ai' );
			$recommendation = ( ! empty( $issues )
				/* translators: %s: comma-separated URL problems */
				? sprintf( __( 'Suggestions: %s.', 'digispot-ai' ), implode( ', ', $issues ) ) . ' '
				: '' ) . __( 'Prefer short, descriptive, lowercase slugs with hyphens when practical.', 'digispot-ai' );
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			$recommendation,
			array(
				'slug'         => $slug,
				'slug_length'  => $slug_length,
				'word_count'   => $word_count,
				'has_keyword'  => $has_keyword,
				'issues'       => $issues,
			)
		);
	}
}
