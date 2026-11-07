<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * llms.txt (Page) Checker (1.0.1, GEO pack)
 *
 * Whether this specific page is included in the site's llms.txt manifest.
 * Site-wide llms_txt_site (site health) covers the module itself.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Llms_Txt_Page extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'llms_txt_page';
		$this->name     = __( 'llms.txt Inclusion', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 1;
	}

	public function pack() {
		return 'geo';
	}

	public function check( $post_id ) {
		if ( ! function_exists( 'digispot_module_enabled' ) || ! digispot_module_enabled( 'llms_txt' ) ) {
			return $this->not_applicable( __( 'llms.txt is off', 'digispot-ai' ) );
		}

		require_once dirname( __DIR__, 2 ) . '/lib/class-site-probe.php';
		$is_preview = $this->source( $post_id )->is_preview();
		$body       = $is_preview ? Digispot_Site_Probe::cached_only( 'llms_txt' ) : Digispot_Site_Probe::llms_txt();

		if ( null === $body ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 100,
				'confidence'         => 'low',
				'exclude_from_score' => true,
				'message'            => __( 'Couldn\'t check llms.txt', 'digispot-ai' ),
			) );
		}

		$permalink = $this->get_permalink( $post_id );
		$path      = (string) wp_parse_url( $permalink, PHP_URL_PATH );
		$included  = '' !== $path && false !== strpos( $body, $path );

		if ( $included ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'This page is included in llms.txt', 'digispot-ai' ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'info',
			'score'          => 70,
			'message'        => __( 'This page is not listed in llms.txt yet', 'digispot-ai' ),
			'recommendation' => __( 'llms.txt refreshes on a schedule -- if this page is meant to be included, check its content type is covered.', 'digispot-ai' ),
			'fix'            => array( 'label' => __( 'Open llms.txt settings', 'digispot-ai' ), 'href' => '/appearance/llms' ),
		) );
	}
}
