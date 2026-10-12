<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Permalink Structure Checker (1.0.1 site health)
 *
 * The default "plain" permalink structure (?p=123) has no keywords and no
 * clean, crawlable URL — a one-time fix in Settings → Permalinks.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Permalink_Structure extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'permalink_structure';
		$this->name     = __( 'Permalink Structure', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 5;
	}

	public function pack() {
		return 'technical';
	}

	public function scope() {
		return 'site';
	}

	public function check( $post_id ) {
		$structure = (string) get_option( 'permalink_structure', '' );

		if ( '' === $structure ) {
			return $this->finding( array(
				'severity'       => 'warning',
				'score'          => 40,
				'impact'         => 'medium',
				'message'        => __( 'Permalinks use the default, non-SEO-friendly structure', 'digispot-ai' ),
				'recommendation' => __( 'Switch to a "Post name" or custom permalink structure in Settings → Permalinks.', 'digispot-ai' ),
				'evidence'       => array( 'permalink_structure' => '' ),
				'fix'            => array( 'label' => __( 'Open Permalinks settings', 'digispot-ai' ), 'href' => admin_url( 'options-permalink.php' ) ),
			) );
		}

		return $this->finding( array(
			'severity' => 'success',
			'score'    => 100,
			'message'  => __( 'Permalinks use a readable structure', 'digispot-ai' ),
			'evidence' => array( 'permalink_structure' => $structure ),
		) );
	}
}
