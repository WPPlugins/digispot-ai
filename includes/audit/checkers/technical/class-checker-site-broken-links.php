<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Site Broken Links Checker (1.0.1 site health, C4)
 *
 * One Site health finding from the background link checks
 * (Digispot_Link_Health): how many links in posts and pages are broken.
 * Reads the stored results only; never makes a request. Silent until the
 * link_health module is on and at least one link has been checked.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Site_Broken_Links extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'site_broken_links';
		$this->name     = __( 'Broken links', 'digispot-ai' );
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
		if ( ! class_exists( 'Digispot_Link_Health' ) || ! Digispot_Link_Health::enabled() || ! Digispot_Link_Health::ready() ) {
			return null;
		}
		$summary = Digispot_Link_Health::summary();
		if ( $summary['checked'] <= 0 ) {
			return null;
		}
		$broken = (int) $summary['broken'];
		if ( $broken > 0 ) {
			return $this->finding( array(
				'severity'       => $broken > 10 ? 'critical' : 'warning',
				'score'          => max( 0, 100 - $broken * 5 ),
				'impact'         => $broken > 10 ? 'high' : 'medium',
				/* translators: %d: number of broken links */
				'message'        => sprintf( _n( '%d broken link', '%d broken links', $broken, 'digispot-ai' ), $broken ),
				'recommendation' => __( 'Open Technical SEO → Broken links to change, remove or redirect each one. Visitors who follow a broken link leave, and search engines stop trusting pages that point nowhere.', 'digispot-ai' ),
				'evidence'       => array(
					'broken'   => $broken,
					'redirect' => (int) $summary['redirect'],
					'checked'  => (int) $summary['checked'],
				),
			) );
		}
		return $this->finding( array(
			'severity' => 'success',
			'score'    => 100,
			/* translators: %d: number of links checked */
			'message'  => sprintf( _n( 'No broken links among %d checked', 'No broken links among %d checked', (int) $summary['checked'], 'digispot-ai' ), (int) $summary['checked'] ),
			'evidence' => array( 'checked' => (int) $summary['checked'] ),
		) );
	}
}
