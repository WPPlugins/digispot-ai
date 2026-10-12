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
		$this->name     = __( 'HTTPS/SSL', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 8;
	}

	/**
	 * Site-wide (the permalink scheme doesn't vary per page): runs once via
	 * Digispot_Site_Auditor instead of on every page.
	 *
	 * @return string
	 */
	public function scope() {
		return 'site';
	}

	/**
	 * Run the check. Site-scope now (runs once, against
	 * Digispot_Site_Auditor::representative_post_id()), so this no longer
	 * needs a per-page "this page's URL is HTTP" branch — there is only one
	 * page in play. home_url() can be forced to https by a filter/constant
	 * even when the site isn't actually reachable over it, so the
	 * representative page's own permalink is checked too.
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		$site_url      = home_url();
		$site_is_https = ( 0 === strpos( $site_url, 'https://' ) );

		if ( ! $site_is_https ) {
			return $this->build_result(
				20,
				'critical',
				__( 'Site is not using HTTPS', 'digispot-ai' ),
				__( 'Install an SSL certificate and migrate to HTTPS. This is critical for SEO, security, and user trust. Most hosting providers offer free SSL certificates.', 'digispot-ai' ),
				array( 'site_is_https' => false )
			);
		}

		$permalink    = $this->get_permalink( $post_id );
		$permalink_ok = ( '' === $permalink ) || ( 0 === strpos( $permalink, 'https://' ) );

		if ( $permalink_ok ) {
			return $this->build_result(
				100,
				'success',
				__( 'Site is using HTTPS (secure)', 'digispot-ai' ),
				'',
				array( 'site_is_https' => true )
			);
		}

		return $this->build_result(
			60,
			'warning',
			__( 'Site is configured for HTTPS, but page URLs are not', 'digispot-ai' ),
			__( 'Confirm every page permalink and internal link uses HTTPS. (This checks the URL scheme — not mixed subresources.)', 'digispot-ai' ),
			array( 'site_is_https' => true, 'permalink_is_https' => false )
		);
	}
}
