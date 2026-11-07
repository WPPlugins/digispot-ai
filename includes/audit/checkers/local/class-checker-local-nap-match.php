<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Local NAP Match Checker (1.0.1, Local pack)
 *
 * The Name, Address and Phone visible on a location page should match the
 * business record (or, absent one, the page's own LocalBusiness schema) --
 * a mismatch confuses both visitors and local-pack ranking signals.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Local_Nap_Match extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'local_nap_match';
		$this->name     = __( 'Local NAP Match', 'digispot-ai' );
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

	private function digits( $value ) {
		return preg_replace( '/\D/', '', (string) $value );
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-page-role.php';
		require_once dirname( __DIR__, 2 ) . '/lib/class-jsonld-extractor.php';

		// Full rendered page, not just the main region -- a footer-level NAP
		// block (common on location pages) should count too. Falls back to
		// post content only when there's no rendered page (e.g. preview).
		$html = $this->get_rendered_page_html( $post_id );
		if ( '' === $html ) {
			$html = $this->get_post_content( $post_id );
		}
		$text        = wp_strip_all_tags( $html );
		$text_digits = $this->digits( $text );

		$row = Digispot_Page_Role::location_for( $post_id );

		if ( $row ) {
			$name    = (string) ( $row['business_name'] ?? '' );
			$postal  = (string) ( $row['postal_code'] ?? '' );
			$street  = trim( (string) ( $row['street_address'] ?? '' ) );
			// A business that travels to customers (or is online only) keeps its
			// street private, so the page is never asked to show it. Postcode too.
			$mode = class_exists( 'Digispot_Business_Profile' ) ? Digispot_Business_Profile::sanitize_service_mode( $row['service_mode'] ?? 'storefront' ) : 'storefront';
			if ( 'storefront' !== $mode ) {
				$street = '';
				$postal = '';
			}
			$decoded = is_string( $row['phone_numbers'] ?? '' ) ? json_decode( $row['phone_numbers'], true ) : ( $row['phone_numbers'] ?? array() );
			$phones  = Digispot_Page_Role::location_phones( (array) $decoded );

			$phone_match = false;
			foreach ( $phones as $phone ) {
				$last8 = Digispot_Page_Role::phone_tail( $phone );
				if ( '' !== $last8 && false !== strpos( $text_digits, $last8 ) ) {
					$phone_match = true;
					break;
				}
			}

			$checks = array(
				'business_name' => '' !== $name && false !== stripos( $text, $name ),
				'phone'         => empty( $phones ) ? true : $phone_match,
				'postal_code'   => '' === $postal || false !== stripos( $text, $postal ),
				'street'        => '' === $street || false !== stripos( $text, substr( $street, 0, 12 ) ),
			);
		} else {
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
				return $this->not_applicable( __( 'No location record or LocalBusiness schema to compare against', 'digispot-ai' ) );
			}
			$name    = (string) ( $node['name'] ?? '' );
			$phone   = (string) ( $node['telephone'] ?? '' );
			$address = $node['address'] ?? array();
			$postal  = is_array( $address ) ? (string) ( $address['postalCode'] ?? '' ) : '';
			$street  = is_array( $address ) ? trim( (string) ( $address['streetAddress'] ?? '' ) ) : '';
			$last8   = Digispot_Page_Role::phone_tail( $phone );

			$checks = array(
				'business_name' => '' === $name || false !== stripos( $text, $name ),
				'phone'         => '' === $last8 || false !== strpos( $text_digits, $last8 ),
				'postal_code'   => '' === $postal || false !== stripos( $text, $postal ),
				'street'        => '' === $street || false !== stripos( $text, substr( $street, 0, 12 ) ),
			);
		}

		$missing = array_keys( array_filter( $checks, static fn( $ok ) => ! $ok ) );

		if ( empty( $missing ) ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'Name, address and phone on the page match the business record', 'digispot-ai' ),
			) );
		}

		$labels = array(
			'business_name' => __( 'business name', 'digispot-ai' ),
			'street'        => __( 'address', 'digispot-ai' ),
			'postal_code'   => __( 'postcode', 'digispot-ai' ),
			'phone'         => __( 'phone', 'digispot-ai' ),
		);

		if ( 4 === count( $missing ) ) {
			$message = __( 'Business name, address and phone aren\'t shown on this page', 'digispot-ai' );
		} else {
			$message = sprintf( /* translators: %s: missing */ __( 'NAP mismatch: %s don\'t appear to match on this page', 'digispot-ai' ), implode( ', ', array_map( static fn( $k ) => $labels[ $k ] ?? $k, $missing ) ) );
		}

		return $this->finding( array(
			'severity'       => 'warning',
			'score'          => max( 30, 100 - ( 20 * count( $missing ) ) ),
			'message'        => $message,
			'recommendation' => __( 'Make sure the visible name, address and phone number on this page exactly match your business record.', 'digispot-ai' ),
			'evidence'       => array( 'mismatched' => $missing ),
			'fix'            => array( 'label' => __( 'Open Local SEO', 'digispot-ai' ), 'href' => '/appearance/local-seo' ),
		) );
	}
}
