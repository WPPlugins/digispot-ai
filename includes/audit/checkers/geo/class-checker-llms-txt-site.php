<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * llms.txt (Site) Checker (1.0.1 site health, GEO pack)
 *
 * Whether the llms.txt module is on and configured — a curated,
 * AI-friendly index of the site. Page-scope llms_txt_page (B3b) checks
 * whether a specific page is included.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Llms_Txt_Site extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'llms_txt_site';
		$this->name     = 'llms.txt';
		$this->category = 'technical';
		$this->weight   = 3;
	}

	public function pack() {
		return 'geo';
	}

	public function scope() {
		return 'site';
	}

	public function check( $post_id ) {
		if ( ! function_exists( 'digispot_module_enabled' ) || ! digispot_module_enabled( 'llms_txt' ) ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 100,
				'exclude_from_score' => true,
				'message'            => __( 'llms.txt is off — a curated index of your content that AI answer engines can read directly', 'digispot-ai' ),
				'fix'                => array( 'label' => __( 'Enable llms.txt', 'digispot-ai' ), 'href' => '/appearance/llms' ),
			) );
		}

		$config  = function_exists( 'digispot_get_llms_txt_config' ) ? digispot_get_llms_txt_config() : array();
		$enabled = ! empty( $config['enabled'] );

		if ( $enabled ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'llms.txt is enabled', 'digispot-ai' ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'info',
			'score'          => 70,
			'message'        => __( 'llms.txt module is on but not enabled', 'digispot-ai' ),
			'recommendation' => __( 'Turn on llms.txt so AI answer engines have a curated, up-to-date index of your content.', 'digispot-ai' ),
			'fix'            => array( 'label' => __( 'Enable llms.txt', 'digispot-ai' ), 'href' => '/appearance/llms' ),
		) );
	}
}
