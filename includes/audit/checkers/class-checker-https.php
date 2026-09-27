<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * HTTPS Checker
 *
 * Checks if site is using HTTPS (SSL certificate).
 * HTTPS is a ranking factor and builds user trust.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_HTTPS extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'https';
		$this->name     = 'HTTPS/SSL';
		$this->category = 'technical';
		$this->weight   = 8;
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		$permalink = $this->get_permalink( $post_id );
		$site_url  = home_url();

		$is_https      = strpos( $permalink, 'https://' ) === 0;
		$site_is_https = strpos( $site_url, 'https://' ) === 0;

		$score          = 0;
		$severity       = 'critical';
		$message        = '';
		$recommendation = '';

		if ( $is_https && $site_is_https ) {
			$score    = 100;
			$severity = 'success';
			$message  = 'Site is using HTTPS (secure)';
		} elseif ( $site_is_https && ! $is_https ) {
			$score          = 60;
			$severity       = 'warning';
			$message        = 'Site uses HTTPS but this page URL is HTTP';
			$recommendation = 'Ensure this page permalink uses HTTPS. (This checks the page URL scheme — not mixed subresources.)';
		} else {
			// Site-wide HTTPS failure. Only report it on the representative page
			// to prevent spamming the UI with redundant errors.
			if ( ! $this->is_representative_page( $post_id ) ) {
				return false;
			}
			$score          = 20;
			$severity       = 'critical';
			$message        = 'Site is not using HTTPS';
			$recommendation = 'Install an SSL certificate and migrate to HTTPS. This is critical for SEO, security, and user trust. Most hosting providers offer free SSL certificates.';
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			$recommendation,
			array(
				'is_https'      => $is_https,
				'site_is_https' => $site_is_https,
			)
		);
	}
}
