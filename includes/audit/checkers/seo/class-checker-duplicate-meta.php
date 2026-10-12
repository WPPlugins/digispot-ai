<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Duplicate Meta Checker (1.0.1)
 *
 * The same meta title or meta description reused across the site confuses
 * search engines about which page to show, and looks identical to a
 * visitor scanning results. Trimmed, case-insensitive comparison; two
 * indexed lookups (title, description).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Duplicate_Meta extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'duplicate_meta';
		$this->name     = __( 'Duplicate Meta Title / Description', 'digispot-ai' );
		$this->category = 'meta';
		$this->weight   = 6;
	}

	public function pack() {
		return 'seo';
	}

	public function fix_ops() {
		return array( 'set_post_meta' );
	}

	public function check( $post_id ) {
		$title       = trim( (string) $this->source( $post_id )->meta( '_digispot_meta_title' ) );
		$description = trim( (string) $this->source( $post_id )->meta( '_digispot_meta_description' ) );

		$dup_titles = '' !== $title ? $this->find_duplicates( '_digispot_meta_title', $title, $post_id ) : array();
		$dup_descs  = '' !== $description ? $this->find_duplicates( '_digispot_meta_description', $description, $post_id ) : array();

		if ( empty( $dup_titles ) && empty( $dup_descs ) ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'Meta title and description are unique', 'digispot-ai' ),
			) );
		}

		$parts = array();
		if ( ! empty( $dup_titles ) ) {
			$parts[] = sprintf( /* translators: %s: dup titles */ __( 'title shared with %s other page(s)', 'digispot-ai' ), count( $dup_titles ) );
		}
		if ( ! empty( $dup_descs ) ) {
			$parts[] = sprintf( /* translators: %s: dup descs */ __( 'description shared with %s other page(s)', 'digispot-ai' ), count( $dup_descs ) );
		}

		return $this->finding( array(
			'severity'       => 'warning',
			'score'          => 60,
			'message'        => sprintf( /* translators: %s: parts */ __( 'Duplicate meta: %s', 'digispot-ai' ), implode( ', ', $parts ) ),
			'recommendation' => __( 'Give every page a unique title and description — duplicates make it hard for search engines to know which page to rank for a query.', 'digispot-ai' ),
			'evidence'       => array( 'duplicate_titles' => $dup_titles, 'duplicate_descriptions' => $dup_descs ),
		) );
	}

	/**
	 * @return array<int,array{post_id:int,title:string,href:string}>
	 */
	private function find_duplicates( $meta_key, $value, $post_id ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title
				 FROM {$wpdb->postmeta} pm
				 JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s
				   AND LOWER(TRIM(pm.meta_value)) = LOWER(%s)
				   AND p.ID != %d
				   AND p.post_status = 'publish'
				 LIMIT 5",
				$meta_key,
				$value,
				$post_id
			)
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'post_id' => (int) $row->ID,
				'title'   => $row->post_title,
				'href'    => get_edit_post_link( (int) $row->ID, '' ),
			);
		}
		return $out;
	}
}
