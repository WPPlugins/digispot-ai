<?php
/**
 * Contact Form 7: the events script listens for its `wpcf7mailsent` event.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Analytics_Form_Contact_Form_7 {
	const SLUG = 'cf7';

	public static function is_active() {
		return defined( 'WPCF7_VERSION' );
	}
}
