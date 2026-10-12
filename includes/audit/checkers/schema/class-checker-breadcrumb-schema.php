<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Breadcrumb Schema Checker (1.0.1)
 *
 * Whether a BreadcrumbList node is present, so search engines can show the
 * page's path in results. The front page is skipped — Digispot's own
 * breadcrumbs emit none there (there is nothing above the homepage).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Breadcrumb_Schema extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'breadcrumb_schema';
		$this->name     = __( 'Breadcrumb Schema', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 2;
	}

	public function pack() {
		return 'schema';
	}

	public function check( $post_id ) {
		$is_front = (int) get_option( 'page_on_front' ) === (int) $post_id;
		if ( $is_front ) {
			return $this->not_applicable( __( 'The homepage has no breadcrumb trail above it', 'digispot-ai' ) );
		}

		require_once dirname( __DIR__, 2 ) . '/lib/class-jsonld-extractor.php';
		$types = Digispot_JsonLd_Extractor::types( Digispot_JsonLd_Extractor::from_html( $this->get_rendered_page_html( $post_id ) ) );

		if ( in_array( 'BreadcrumbList', $types, true ) ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'Breadcrumb schema is present', 'digispot-ai' ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'info',
			'score'          => 70,
			'message'        => __( 'No breadcrumb schema found on this page', 'digispot-ai' ),
			'recommendation' => __( 'Turn on breadcrumbs to help search engines show the page path in results.', 'digispot-ai' ),
			'fix'            => array( 'label' => __( 'Open breadcrumbs setting', 'digispot-ai' ), 'href' => '/technical' ),
		) );
	}
}
