<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Schema Completeness Checker (1.0.1)
 *
 * Beyond the required-property check (schema_markup), lists RECOMMENDED
 * properties (dateModified, sameAs, aggregateRating, …) via
 * Digispot_Schema_Validator::validate_recommended() — informational, never
 * a hard failure.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Schema_Completeness extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'schema_completeness';
		$this->name     = __( 'Schema Completeness', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 2;
	}

	public function pack() {
		return 'schema';
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-jsonld-extractor.php';
		require_once dirname( __DIR__, 2 ) . '/lib/class-schema-validator.php';
		require_once dirname( __DIR__, 2 ) . '/lib/class-page-role.php';

		$html  = $this->get_rendered_page_html( $post_id );
		$nodes = Digispot_JsonLd_Extractor::from_html( $html );

		if ( empty( $nodes ) ) {
			return $this->not_applicable( __( 'No schema to check completeness of', 'digispot-ai' ) );
		}

		$missing = array_slice( Digispot_Schema_Validator::validate_recommended( $nodes ), 0, 6 );

		if ( empty( $missing ) ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'Schema includes the recommended properties', 'digispot-ai' ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'info',
			'score'          => 80,
			'message'        => sprintf( /* translators: %s: missing */ __( 'Schema is missing recommended properties: %s', 'digispot-ai' ), implode( ', ', $missing ) ),
			'recommendation' => __( 'These are not required for validity, but improve how rich search results and AI answers can present this page.', 'digispot-ai' ),
			'evidence'       => array( 'missing' => $missing ),
		) );
	}
}
