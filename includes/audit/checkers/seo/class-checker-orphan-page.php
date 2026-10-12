<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Orphan Page Checker (1.0.1)
 *
 * A page with no internal links pointing to it is hard for search engines
 * (and visitors) to discover, however good its own content is. Reuses the
 * link counter's own edge table (digispot_link_edges); the front page is
 * always the entry point and is never itself an orphan.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Orphan_Page extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'orphan_page';
		$this->name     = __( 'Orphan Page', 'digispot-ai' );
		$this->category = 'content';
		$this->weight   = 5;
	}

	public function pack() {
		return 'seo';
	}

	public function check( $post_id ) {
		$is_front = (int) get_option( 'page_on_front' ) === (int) $post_id;
		if ( $is_front ) {
			return $this->not_applicable( __( 'The homepage is always the entry point', 'digispot-ai' ) );
		}

		global $wpdb;
		$table = $wpdb->prefix . 'digispot_link_edges';
		if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
			return $this->not_applicable( __( 'Internal link map not built yet', 'digispot-ai' ) );
		}

		// Before the link map covers most of the site, "no inbound links"
		// means "not scanned yet", not "orphaned" (the content backfill fills
		// it on upgraded sites).
		$coverage = ( new Digispot_Link_Counter() )->map_coverage();
		if ( $coverage['published'] > 0 && ! $coverage['ready'] ) {
			return $this->not_applicable(
				__( 'Internal link map still building', 'digispot-ai' ),
				array(
					'confidence' => 'medium',
					'evidence'   => array( 'sources_scanned' => $coverage['scanned'], 'published_total' => $coverage['published'] ),
				)
			);
		}

		$inbound = (int) Digispot_Database_Helper::safe_get_var(
			"SELECT COUNT(*) FROM %i WHERE target_post_id = %d",
			$table,
			array( $post_id )
		);

		if ( $inbound > 0 ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => sprintf( /* translators: %s: inbound */ __( 'Linked from %s other page(s)', 'digispot-ai' ), $inbound ),
				'evidence' => array( 'inbound_links' => $inbound ),
			) );
		}

		// A post in site navigation (a classic menu, or a block-theme
		// navigation or page list) is discoverable site-wide even with zero
		// in-content links pointing to it -- not an orphan.
		$nav  = Digispot_Link_Counter::nav_targets();
		$type = get_post_type( $post_id );
		if ( in_array( (int) $post_id, $nav['ids'], true ) || ( $nav['all_pages'] && 'page' === $type ) ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'Linked from a navigation menu', 'digispot-ai' ),
				'evidence' => array( 'inbound_links' => 0, 'in_nav_menu' => true ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'warning',
			'score'          => 55,
			'message'        => __( 'No internal links point to this page', 'digispot-ai' ),
			'recommendation' => __( 'Link to this page from at least one other relevant page so search engines and visitors can find it.', 'digispot-ai' ),
			'evidence'       => array( 'inbound_links' => 0 ),
			'fix'            => array( 'label' => __( 'Open Pages', 'digispot-ai' ), 'href' => '/seo-audit' ),
		) );
	}
}
