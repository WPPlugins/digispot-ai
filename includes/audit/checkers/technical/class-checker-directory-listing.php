<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Directory Listing Checker (1.0.1 site health)
 *
 * An open uploads directory listing exposes every file (including ones
 * never meant to be public) and is trivially discoverable. Hosting-level
 * fix (a note recommends the .htaccess line; no automated op).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Directory_Listing extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'directory_listing';
		$this->name     = __( 'Directory Listing', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 3;
	}

	public function pack() {
		return 'technical';
	}

	public function scope() {
		return 'site';
	}

	public function cost() {
		return 'network';
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-site-probe.php';
		$probe = Digispot_Site_Probe::uploads_index();

		if ( ! empty( $probe['listing'] ) ) {
			return $this->finding( array(
				'severity'       => 'warning',
				'score'          => 50,
				'message'        => __( 'Your uploads directory listing is publicly browsable', 'digispot-ai' ),
				'recommendation' => __( 'Add "Options -Indexes" to the .htaccess in wp-content/uploads/, or the Nginx equivalent (autoindex off;).', 'digispot-ai' ),
				'evidence'       => array( 'status' => $probe['status'] ),
			) );
		}

		return $this->finding( array(
			'severity' => 'success',
			'score'    => 100,
			'message'  => __( 'Directory listing is disabled', 'digispot-ai' ),
		) );
	}
}
