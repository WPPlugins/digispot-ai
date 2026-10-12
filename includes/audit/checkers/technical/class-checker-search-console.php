<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Search Console Checker (1.0.1 site health)
 *
 * Whether Google Search Console is connected — free (uses the site's own
 * Google account through Digispot's OAuth flow), advisory only.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Search_Console extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'search_console';
		$this->name     = __( 'Search Console', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 3;
	}

	public function pack() {
		return 'technical';
	}

	public function scope() {
		return 'site';
	}

	public function check( $post_id ) {
		$connected = function_exists( 'digispot_google_service_is_connected' ) && digispot_google_service_is_connected( 'gsc' );

		if ( $connected ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'Google Search Console is connected', 'digispot-ai' ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'info',
			'score'          => 60,
			'message'        => __( 'Google Search Console is not connected', 'digispot-ai' ),
			'recommendation' => __( 'Connect Search Console to see real search queries, rankings, and indexing status alongside this audit.', 'digispot-ai' ),
			'fix'            => array( 'label' => __( 'Connect Search Console', 'digispot-ai' ), 'href' => '/settings/connections' ),
		) );
	}
}
