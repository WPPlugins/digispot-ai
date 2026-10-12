<?php
/**
 * Elementor forms (Elementor Pro): the events script listens for the form
 * widget's `submit_success` event.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Analytics_Form_Elementor {
	const SLUG = 'elementor';

	public static function is_active() {
		return defined( 'ELEMENTOR_PRO_VERSION' );
	}
}
