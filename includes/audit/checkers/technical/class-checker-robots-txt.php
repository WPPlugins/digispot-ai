<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Robots.txt Checker (1.0.1 site health)
 *
 * Reachable, references the sitemap, and doesn't block the whole site or
 * CSS/JS/rendering-critical paths a search engine needs to render the page.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Robots_Txt extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'robots_txt';
		$this->name     = 'robots.txt';
		$this->category = 'technical';
		$this->weight   = 7;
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
		$robots = Digispot_Site_Probe::robots_txt();

		$status = (int) $robots['status'];

		// 0 = connection failed/timed out -- we learned nothing, so this isn't
		// a warning about the site's own robots.txt (spec section 6 failure table).
		if ( 0 === $status ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 100,
				'confidence'         => 'low',
				'exclude_from_score' => true,
				'message'            => __( 'robots.txt couldn\'t be checked', 'digispot-ai' ),
			) );
		}

		if ( 200 !== $status || '' === $robots['body'] ) {
			return $this->finding( array(
				'severity'       => 'warning',
				'score'          => 40,
				'message'        => 200 === $status ? __( 'robots.txt is empty', 'digispot-ai' ) : __( 'Couldn\'t reach robots.txt', 'digispot-ai' ),
				'recommendation' => __( 'Make sure robots.txt is reachable and references your sitemap.', 'digispot-ai' ),
				'evidence'       => array( 'status' => $status ),
				'fix'            => array( 'label' => __( 'Open Robots.txt settings', 'digispot-ai' ), 'href' => '/technical/robots' ),
			) );
		}

		$body           = $robots['body'];
		$has_sitemap    = false !== stripos( $body, 'Sitemap:' );
		$blocks_all     = (bool) preg_match( '/User-agent:\s*\*\s*\n(?:\s*\n)*Disallow:\s*\/\s*(?:\n|$)/i', $body );
		$blocks_assets  = (bool) preg_match( '#Disallow:\s*/wp-content/#i', $body ) || (bool) preg_match( '#Disallow:\s*/wp-includes/js#i', $body );

		if ( $blocks_all ) {
			return $this->finding( array(
				'severity'       => 'critical',
				'score'          => 0,
				'impact'         => 'high',
				'message'        => __( 'robots.txt disallows the entire site', 'digispot-ai' ),
				'recommendation' => __( 'A blanket "Disallow: /" under User-agent: * blocks every search engine from crawling any page.', 'digispot-ai' ),
				'evidence'       => array( 'blocks_all' => true ),
				'fix'            => array( 'label' => __( 'Open Robots.txt settings', 'digispot-ai' ), 'href' => '/technical/robots' ),
			) );
		}

		if ( ! $has_sitemap || $blocks_assets ) {
			$missing = array();
			if ( ! $has_sitemap ) {
				$missing[] = __( 'no sitemap reference', 'digispot-ai' );
			}
			if ( $blocks_assets ) {
				$missing[] = __( 'blocks CSS/JS needed to render the page', 'digispot-ai' );
			}
			return $this->finding( array(
				'severity'       => 'warning',
				'score'          => 60,
				'message'        => sprintf( /* translators: %s: missing */ __( 'robots.txt has issues: %s', 'digispot-ai' ), implode( ', ', $missing ) ),
				'recommendation' => __( 'Add a Sitemap: line and avoid disallowing /wp-content/ or /wp-includes/js — search engines need those to render the page.', 'digispot-ai' ),
				'evidence'       => array( 'has_sitemap' => $has_sitemap, 'blocks_assets' => $blocks_assets ),
				'fix'            => array( 'label' => __( 'Open Robots.txt settings', 'digispot-ai' ), 'href' => '/technical/robots' ),
			) );
		}

		return $this->finding( array(
			'severity' => 'success',
			'score'    => 100,
			'message'  => __( 'robots.txt looks correct', 'digispot-ai' ),
			'evidence' => array( 'has_sitemap' => true ),
		) );
	}
}
