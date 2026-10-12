<?php
/**
 * Event providers for the analytics tag. A form provider is a file
 * providers/class-form-{name}.php defining Digispot_Analytics_Form_{Name}
 * with a SLUG and is_active(); the events script handles that slug. Adding a
 * form plugin = dropping in a file and its listener in analytics-events.js.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Analytics_Providers {

	/** @var string[]|null Form provider class names. */
	private static $forms = null;

	/** @return string[] Class names of every form provider. */
	public static function form_classes() {
		if ( null === self::$forms ) {
			self::$forms = array();
			foreach ( (array) glob( __DIR__ . '/providers/class-form-*.php' ) as $file ) {
				require_once $file;
				$name  = substr( basename( $file, '.php' ), strlen( 'class-form-' ) );
				$class = 'Digispot_Analytics_Form_' . implode( '_', array_map( 'ucfirst', explode( '-', $name ) ) );
				if ( class_exists( $class ) ) {
					self::$forms[] = $class;
				}
			}
		}
		return self::$forms;
	}

	/** @return string[] Slugs of the form plugins active on this site. */
	public static function active_forms() {
		$out = array();
		foreach ( self::form_classes() as $class ) {
			if ( $class::is_active() ) {
				$out[] = $class::SLUG;
			}
		}
		return $out;
	}

	public static function shop_active() {
		return class_exists( 'WooCommerce' ) && function_exists( 'WC' );
	}
}
