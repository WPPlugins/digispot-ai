<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Local Schema Completeness Checker (1.0.1, Local pack)
 *
 * A LocalBusiness node missing address/geo/hours/phone/url loses Google's
 * local-pack eligibility, not just a Rich Result. Warning (R4 exception).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Local_Schema_Completeness extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'local_schema_completeness';
		$this->name     = __( 'Local Schema Completeness', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 3;
	}

	public function pack() {
		return 'local';
	}

	public function applies_to( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-page-role.php';
		return Digispot_Page_Role::local_applies_to( $this->source( $post_id ), $post_id );
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-page-role.php';
		require_once dirname( __DIR__, 2 ) . '/lib/class-jsonld-extractor.php';

		$nodes       = Digispot_JsonLd_Extractor::from_html( $this->get_rendered_page_html( $post_id ) );
		$local_types = Digispot_Page_Role::local_business_types();
		$node        = null;
		foreach ( $nodes as $candidate ) {
			if ( array_intersect( (array) ( $candidate['@type'] ?? array() ), $local_types ) ) {
				$node = $candidate;
				break;
			}
		}

		if ( ! $node ) {
			return $this->finding( array(
				'severity'       => 'warning',
				'score'          => 40,
				'message'        => __( 'No LocalBusiness schema found on this location page', 'digispot-ai' ),
				'recommendation' => __( 'Add LocalBusiness schema with address, geo, opening hours and phone.', 'digispot-ai' ),
				'fix'            => array( 'label' => __( 'Open Local SEO', 'digispot-ai' ), 'href' => '/appearance/local-seo' ),
			) );
		}

		$address = $node['address'] ?? array();
		$missing = array();
		// A service-area business (areaServed, no street address) hides its address and map pin on purpose.
		$service_area = ! empty( $node['areaServed'] ) && ( ! is_array( $address ) || empty( $address['streetAddress'] ) );
		$address_keys = $service_area ? array( 'addressLocality' ) : array( 'streetAddress', 'addressLocality', 'postalCode' );
		foreach ( $address_keys as $key ) {
			if ( ! is_array( $address ) || empty( $address[ $key ] ) ) {
				$missing[] = "address.{$key}";
			}
		}
		$node_keys = $service_area ? array( 'openingHoursSpecification', 'telephone', 'url' ) : array( 'geo', 'openingHoursSpecification', 'telephone', 'url' );
		foreach ( $node_keys as $key ) {
			if ( empty( $node[ $key ] ) ) {
				$missing[] = $key;
			}
		}

		if ( empty( $missing ) ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'LocalBusiness schema is complete', 'digispot-ai' ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'warning',
			'score'          => max( 30, 100 - ( 10 * count( $missing ) ) ),
			'message'        => sprintf( /* translators: %s: missing */ __( 'LocalBusiness schema is missing: %s', 'digispot-ai' ), implode( ', ', $missing ) ),
			'recommendation' => __( 'Complete the LocalBusiness schema -- these fields are what make a location eligible for Google\'s local pack.', 'digispot-ai' ),
			'evidence'       => array( 'missing' => $missing ),
			'fix'            => array( 'label' => __( 'Open Local SEO', 'digispot-ai' ), 'href' => '/appearance/local-seo' ),
		) );
	}
}
