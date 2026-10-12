<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * SSL Certificate Checker (1.0.1 site health)
 *
 * Reads the live TLS handshake (Digispot_Site_Probe::ssl_cert()) — expiry
 * within 21 days is a warning, an already-expired cert is critical.
 * Hosting-level fix (no automated op).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_SSL_Certificate extends Digispot_Checker_Base {

	const WARN_DAYS = 21;

	public function __construct() {
		$this->id       = 'ssl_certificate';
		$this->name     = __( 'SSL Certificate', 'digispot-ai' );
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
		$cert = Digispot_Site_Probe::ssl_cert();

		if ( ! $cert['applicable'] ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 20,
				'exclude_from_score' => true,
				'message'            => __( 'Site is not using HTTPS', 'digispot-ai' ),
				'recommendation'     => __( 'Install an SSL certificate and migrate to HTTPS — most hosts offer one free.', 'digispot-ai' ),
			) );
		}

		if ( null === $cert['days_left'] ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 100,
				'exclude_from_score' => true,
				'confidence'         => 'low',
				'message'            => sprintf( /* translators: %s: error */ __( 'Couldn\'t verify the SSL certificate (%s)', 'digispot-ai' ), $cert['error'] ),
			) );
		}

		if ( $cert['days_left'] < 0 ) {
			return $this->finding( array(
				'severity'       => 'critical',
				'score'          => 0,
				'impact'         => 'high',
				'message'        => __( 'SSL certificate has expired', 'digispot-ai' ),
				'recommendation' => __( 'Renew the SSL certificate immediately — browsers will warn visitors and search engines may drop the site from HTTPS results.', 'digispot-ai' ),
				'evidence'       => array( 'valid_to' => $cert['valid_to'], 'days_left' => $cert['days_left'] ),
			) );
		}

		if ( $cert['days_left'] < self::WARN_DAYS ) {
			return $this->finding( array(
				'severity'       => 'warning',
				'score'          => 50,
				'message'        => sprintf( /* translators: %s: days left */ __( 'SSL certificate expires in %s day(s)', 'digispot-ai' ), $cert['days_left'] ),
				'recommendation' => __( 'Renew the SSL certificate before it expires.', 'digispot-ai' ),
				'evidence'       => array( 'valid_to' => $cert['valid_to'], 'days_left' => $cert['days_left'] ),
			) );
		}

		return $this->finding( array(
			'severity' => 'success',
			'score'    => 100,
			'message'  => sprintf( /* translators: %s: days left */ __( 'SSL certificate is valid for %s more day(s)', 'digispot-ai' ), $cert['days_left'] ),
			'evidence' => array( 'valid_to' => $cert['valid_to'], 'days_left' => $cert['days_left'] ),
		) );
	}
}
