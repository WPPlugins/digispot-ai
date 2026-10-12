<?php
/**
 * WPForms: the events script listens for its `wpformsAjaxSubmitSuccess` event
 * (forms submitted without a page reload).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Analytics_Form_Wpforms {
	const SLUG = 'wpforms';

	public static function is_active() {
		return defined( 'WPFORMS_VERSION' );
	}
}
