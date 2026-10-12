<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * WWW / Non-WWW Consistency Checker (1.0.1 site health)
 *
 * The three host/scheme variants that are NOT the configured home_url()
 * should all 301/308 to it — otherwise search engines see duplicate copies
 * of every page under a different host. Hosting-level fix (no automated op).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_WWW_Consistency extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'www_consistency';
		$this->name     = __( 'WWW / HTTPS Consistency', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 4;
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
		$variants = Digispot_Site_Probe::host_variants();

		if ( empty( $variants ) ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 100,
				'exclude_from_score' => true,
				'confidence'         => 'medium',
				'message'            => __( 'Couldn\'t check host-variant redirects (timeout or unreachable)', 'digispot-ai' ),
			) );
		}

		$home_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$bad       = array();
		$skipped   = 0;
		foreach ( $variants as $v ) {
			// status 0 = connection failed/timed out -- unreachable is not the
			// same finding as "reachable but doesn't redirect"; skip it rather
			// than counting it as a failure.
			if ( 0 === (int) $v['status'] ) {
				$skipped++;
				continue;
			}
			$location_host  = strtolower( (string) wp_parse_url( (string) $v['location'], PHP_URL_HOST ) );
			$redirects_home = in_array( (int) $v['status'], array( 301, 308 ), true ) && $location_host === $home_host;
			if ( ! $redirects_home ) {
				$bad[] = $v['url'];
			}
		}

		if ( $skipped === count( $variants ) ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 100,
				'exclude_from_score' => true,
				'confidence'         => 'medium',
				'message'            => __( 'Couldn\'t check host-variant redirects (timeout or unreachable)', 'digispot-ai' ),
			) );
		}

		$confidence = $skipped > 0 ? 'medium' : 'high';

		if ( empty( $bad ) ) {
			return $this->finding( array(
				'severity'   => 'success',
				'score'      => 100,
				'confidence' => $confidence,
				'message'    => __( 'Every reachable host/scheme variant redirects to your main URL', 'digispot-ai' ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'warning',
			'score'          => 60,
			'confidence'     => $confidence,
			'message'        => sprintf( /* translators: %s: bad */ __( '%s host variant(s) do not redirect to your main site URL', 'digispot-ai' ), count( $bad ) ),
			'recommendation' => sprintf( /* translators: %s: home url */ __( 'Add a permanent redirect at the hosting/DNS level from each of these to %s.', 'digispot-ai' ), home_url() ),
			'evidence'       => array( 'not_redirecting' => $bad, 'unreachable_skipped' => $skipped ),
		) );
	}
}
