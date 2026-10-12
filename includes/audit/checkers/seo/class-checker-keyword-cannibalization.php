<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Keyword Cannibalization Checker (1.0.1)
 *
 * Two published pages targeting the SAME focus keyword compete against each
 * other in search results instead of one page ranking well — a problem no
 * local competitor checks. Case-insensitive match, up to 5 competing pages.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Keyword_Cannibalization extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'keyword_cannibalization';
		$this->name     = __( 'Keyword Cannibalization', 'digispot-ai' );
		$this->category = 'content';
		$this->weight   = 6;
	}

	public function pack() {
		return 'seo';
	}

	public function check( $post_id ) {
		$focus_keyword = $this->get_focus_keyword( $post_id );
		if ( empty( $focus_keyword ) ) {
			return $this->not_applicable( __( 'No focus keyword set', 'digispot-ai' ) );
		}

		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title
				 FROM {$wpdb->postmeta} pm
				 JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = '_digispot_focus_keyword'
				   AND LOWER(pm.meta_value) = LOWER(%s)
				   AND p.ID != %d
				   AND p.post_status = 'publish'
				 LIMIT 5",
				$focus_keyword,
				$post_id
			)
		);

		if ( empty( $rows ) ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'This focus keyword is unique to this page', 'digispot-ai' ),
			) );
		}

		$competitors = array();
		foreach ( $rows as $row ) {
			$competitors[] = array(
				'post_id' => (int) $row->ID,
				'title'   => $row->post_title,
				'href'    => get_edit_post_link( (int) $row->ID, '' ),
				'url'     => get_permalink( (int) $row->ID ),
			);
		}

		return $this->finding( array(
			'severity'       => 'warning',
			'score'          => 60,
			'message'        => sprintf( /* translators: 1: focus keyword, 2: competitors */ __( 'Focus keyword "%1$s" also targeted by %2$s other page(s)', 'digispot-ai' ), esc_html( $focus_keyword ), count( $competitors ) ),
			'recommendation' => __( 'Consolidate into one page, or give each page a distinct focus keyword — competing pages usually rank WORSE than one clear page would.', 'digispot-ai' ),
			'evidence'       => array( 'keyword' => $focus_keyword, 'competing_pages' => $competitors ),
		) );
	}
}
