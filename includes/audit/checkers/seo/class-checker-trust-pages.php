<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Trust Pages Checker (1.0.1 site health)
 *
 * An About page and a Contact page are a trust signal for visitors, search
 * engines (E-E-A-T) and AI answer engines (entity clarity) alike. One query,
 * site-scope.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Trust_Pages extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'trust_pages';
		$this->name     = __( 'About & Contact Pages', 'digispot-ai' );
		$this->category = 'seo';
		$this->weight   = 3;
	}

	public function pack() {
		return 'seo';
	}

	public function scope() {
		return 'site';
	}

	public function check( $post_id ) {
		global $wpdb;

		$has_about = (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type = 'page' AND (post_name LIKE %s OR post_title LIKE %s) LIMIT 1",
				'about%',
				'About%'
			)
		);
		$has_contact = (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type = 'page' AND (post_name LIKE %s OR post_title LIKE %s) LIMIT 1",
				'contact%',
				'Contact%'
			)
		);
		$has_privacy = (bool) (int) get_option( 'wp_page_for_privacy_policy' );

		$missing = array();
		if ( ! $has_about ) {
			$missing[] = __( 'About page', 'digispot-ai' );
		}
		if ( ! $has_contact ) {
			$missing[] = __( 'Contact page', 'digispot-ai' );
		}
		if ( ! $has_privacy ) {
			$missing[] = __( 'Privacy policy page', 'digispot-ai' );
		}

		if ( empty( $missing ) ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'About, Contact and Privacy Policy pages are set up', 'digispot-ai' ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'info',
			'score'          => 100 - ( 15 * count( $missing ) ),
			'message'        => sprintf( /* translators: %s: missing */ __( 'Missing trust page(s): %s', 'digispot-ai' ), implode( ', ', $missing ) ),
			'recommendation' => __( 'An About and Contact page build trust with visitors and search engines; a Privacy Policy page is expected by most jurisdictions.', 'digispot-ai' ),
			'evidence'       => array( 'has_about' => $has_about, 'has_contact' => $has_contact, 'has_privacy' => $has_privacy ),
			'fix'            => array( 'label' => __( 'Add a page', 'digispot-ai' ), 'href' => admin_url( 'post-new.php?post_type=page' ) ),
		) );
	}
}
