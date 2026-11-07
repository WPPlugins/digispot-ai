<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Homepage Indexable Checker (1.0.1 site health)
 *
 * Reads the ACTUAL fetched home page (Digispot_Site_Probe::home()) for a
 * noindex meta tag or X-Robots-Tag header — a plugin/theme/hosting override
 * that a per-page meta_robots checker on the front page might not catch if
 * the front page itself has no analysis row yet.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Homepage_Indexable extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'homepage_indexable';
		$this->name     = __( 'Homepage Indexability', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 9;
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
		$home = Digispot_Site_Probe::home();

		if ( 0 === (int) $home['status'] ) {
			return $this->finding( array(
				'severity'   => 'info',
				'score'      => 70,
				'confidence' => 'low',
				'message'    => __( 'Couldn\'t check whether the homepage is indexable', 'digispot-ai' ),
				'evidence'   => array( 'status' => $home['status'] ),
			) );
		}

		$header_noindex = false;
		foreach ( $home['headers'] as $name => $value ) {
			if ( 'x-robots-tag' === strtolower( (string) $name ) && false !== stripos( (string) $value, 'noindex' ) ) {
				$header_noindex = true;
			}
		}

		$meta_noindex = (bool) preg_match(
			'/<meta[^>]+name=["\']robots["\'][^>]+content=["\'][^"\']*noindex[^"\']*["\']/i',
			$home['html']
		);

		if ( $header_noindex || $meta_noindex ) {
			return $this->finding( array(
				'severity'       => 'critical',
				'score'          => 0,
				'impact'         => 'high',
				'message'        => __( 'The homepage is set to noindex', 'digispot-ai' ),
				'recommendation' => __( 'Remove the noindex directive from the homepage — search engines cannot list a noindexed homepage at all.', 'digispot-ai' ),
				'evidence'       => array( 'header_noindex' => $header_noindex, 'meta_noindex' => $meta_noindex ),
				'fix'            => array( 'label' => __( 'Open SEO settings', 'digispot-ai' ), 'href' => '/appearance/schema' ),
			) );
		}

		return $this->finding( array(
			'severity' => 'success',
			'score'    => 100,
			'message'  => __( 'The homepage is indexable', 'digispot-ai' ),
		) );
	}
}
