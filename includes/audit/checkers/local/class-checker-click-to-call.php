<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Click-to-Call Checker (1.0.1, Local pack)
 *
 * A tel: link matching the location's phone number turns a mobile visit
 * into a one-tap call. Info-only.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Click_To_Call extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'click_to_call';
		$this->name     = __( 'Click-to-Call Link', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 1;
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
		require_once dirname( __DIR__, 2 ) . '/lib/class-link-parser.php';

		$html      = $this->main_html( $post_id );
		$tel_links = array_values( array_filter(
			Digispot_Link_Parser::from_html( $html, home_url() ),
			static fn( $l ) => 'tel' === $l['kind']
		) );

		if ( empty( $tel_links ) ) {
			return $this->finding( array(
				'severity'       => 'info',
				'score'          => 60,
				'message'        => __( 'No click-to-call link found on this location page', 'digispot-ai' ),
				'recommendation' => __( 'Add a tel: link for the phone number so mobile visitors can call in one tap.', 'digispot-ai' ),
			) );
		}

		$row   = Digispot_Page_Role::location_for( $post_id );
		$phone = '';
		if ( $row ) {
			$decoded = is_string( $row['phone_numbers'] ?? '' ) ? json_decode( $row['phone_numbers'], true ) : array();
			$phones  = Digispot_Page_Role::location_phones( (array) $decoded );
			$phone   = $phones[0] ?? '';
		}
		$last8 = Digispot_Page_Role::phone_tail( $phone );

		$matches = '' === $last8;
		foreach ( $tel_links as $link ) {
			if ( false !== strpos( preg_replace( '/\D/', '', $link['href'] ), $last8 ) ) {
				$matches = true;
				break;
			}
		}

		return $this->finding( array(
			'severity' => $matches ? 'success' : 'info',
			'score'    => $matches ? 100 : 70,
			'message'  => $matches
				? __( 'Click-to-call link present and matches the business phone', 'digispot-ai' )
				: __( 'Click-to-call link present, but its number doesn\'t match the business record', 'digispot-ai' ),
		) );
	}
}
