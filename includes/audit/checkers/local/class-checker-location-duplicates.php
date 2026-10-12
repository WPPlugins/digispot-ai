<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Location Duplicates Checker (1.0.1, Local pack)
 *
 * Location pages copy-pasted from one template read as near-duplicate
 * content to search engines -- only the NAP block differs. 5-word shingle
 * Jaccard similarity against up to 10 other location pages.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Location_Duplicates extends Digispot_Checker_Base {

	const THRESHOLD = 0.6;

	public function __construct() {
		$this->id       = 'location_duplicates';
		$this->name     = __( 'Location Page Duplicates', 'digispot-ai' );
		$this->category = 'content';
		$this->weight   = 3;
	}

	public function pack() {
		return 'local';
	}

	public function applies_to( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-page-role.php';
		return Digispot_Page_Role::local_applies_to( $this->source( $post_id ), $post_id );
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-page-role.php';
		require_once dirname( __DIR__, 2 ) . '/lib/class-text-analyzer.php';

		global $wpdb;
		$table = $wpdb->prefix . 'digispot_local_seo_data';
		if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
			return $this->not_applicable( __( 'No other location pages to compare against', 'digispot-ai' ) );
		}

		$rows = $wpdb->get_results( "SELECT website_url FROM {$table} LIMIT 20", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- no user input, fixed table name.

		$this_text = wp_strip_all_tags( $this->get_post_content( $post_id ) );
		$this_shingles = Digispot_Text_Analyzer::shingles( $this_text, 5 );

		$compared = 0;
		$worst    = 0.0;
		$worst_id = 0;
		foreach ( (array) $rows as $row ) {
			if ( $compared >= 10 ) {
				break;
			}
			$path = (string) wp_parse_url( (string) ( $row['website_url'] ?? '' ), PHP_URL_PATH );
			if ( '' === $path ) {
				continue;
			}
			$other_id = url_to_postid( home_url( $path ) );
			if ( ! $other_id || (int) $other_id === (int) $post_id ) {
				continue;
			}
			$other_post = get_post( $other_id );
			if ( ! $other_post ) {
				continue;
			}
			$compared++;
			setup_postdata( $other_post );
			$other_text = wp_strip_all_tags( apply_filters( 'the_content', $other_post->post_content ) );
			wp_reset_postdata();
			$other_shingles = Digispot_Text_Analyzer::shingles( $other_text, 5 );
			$jaccard        = Digispot_Text_Analyzer::jaccard( $this_shingles, $other_shingles );
			if ( $jaccard > $worst ) {
				$worst    = $jaccard;
				$worst_id = $other_id;
			}
		}

		if ( 0 === $compared ) {
			return $this->not_applicable( __( 'No other location pages to compare against', 'digispot-ai' ) );
		}

		if ( $worst > self::THRESHOLD ) {
			return $this->finding( array(
				'severity'       => 'warning',
				'score'          => 50,
				'message'        => sprintf( /* translators: %s: worst */ __( 'This page is %s%% similar to another location page', 'digispot-ai' ), round( $worst * 100 ) ),
				'recommendation' => __( 'Rewrite each location page with its own local details (nearby landmarks, staff, hours) instead of duplicating the same template text.', 'digispot-ai' ),
				'evidence'       => array( 'similar_to_post_id' => $worst_id, 'similarity' => round( $worst, 2 ) ),
			) );
		}

		return $this->finding( array(
			'severity' => 'success',
			'score'    => 100,
			'message'  => __( 'No near-duplicate content found among other location pages', 'digispot-ai' ),
		) );
	}
}
