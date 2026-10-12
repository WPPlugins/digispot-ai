<?php
/**
 * Analytics tag (module `analytics_tag`, default off): installs the owner's
 * GA4 tag with consent defaults and contact/form/shop events.
 *
 * Routes (namespace digispot-ai/v1, manage_options):
 *   GET  /analytics-tag           settings + status
 *   POST /analytics-tag           {enabled, measurement_id, exclude_roles[], consent_mode, events{}}
 *                                 Switching on also turns the module on, looks up the
 *                                 measurement ID when none is saved, and checks for an existing tag.
 *   POST /analytics-tag/detect    check the home page for another GA4 tag now
 *   POST /analytics-tag/lookup    read the measurement ID from the connected Analytics property
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-analytics-tag.php';
require_once __DIR__ . '/class-analytics-providers.php';
require_once __DIR__ . '/providers/class-shop-woocommerce.php';

/** Settings plus status, as the card reads them. */
function digispot_analytics_tag_payload() {
	return array(
		'settings' => Digispot_Analytics_Tag::settings(),
		'status'   => Digispot_Analytics_Tag::status(),
	);
}

add_action(
	'rest_api_init',
	function () {
		$admin = static function () {
			return current_user_can( 'manage_options' );
		};

		register_rest_route(
			'digispot-ai/v1',
			'/analytics-tag',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $admin,
					'callback'            => static function () {
						return rest_ensure_response( digispot_analytics_tag_payload() );
					},
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => $admin,
					'callback'            => 'digispot_analytics_tag_save_callback',
					'args'                => array(
						'enabled'        => array( 'type' => 'boolean' ),
						'measurement_id' => array(
							'type'      => 'string',
							'maxLength' => 30,
						),
						'exclude_roles'  => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'consent_mode'   => array( 'type' => 'boolean' ),
						'events'         => array(
							'type'       => 'object',
							'properties' => array(
								'contact_clicks' => array( 'type' => 'boolean' ),
								'forms'          => array( 'type' => 'boolean' ),
								'shop'           => array( 'type' => 'boolean' ),
							),
						),
					),
				),
			)
		);

		register_rest_route(
			'digispot-ai/v1',
			'/analytics-tag/detect',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => static function () {
					Digispot_Analytics_Tag::detect();
					return rest_ensure_response( digispot_analytics_tag_payload() );
				},
			)
		);

		register_rest_route(
			'digispot-ai/v1',
			'/analytics-tag/lookup',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => static function () {
					$id = Digispot_Analytics_Tag::lookup_measurement_id();
					if ( '' === $id ) {
						return new WP_Error( 'no_measurement_id', __( 'Google did not return a measurement ID for your Analytics property. Copy it from Google Analytics → Admin → Data streams and paste it here.', 'digispot-ai' ), array( 'status' => 404 ) );
					}
					$saved = Digispot_Analytics_Tag::save( array( 'measurement_id' => $id ) );
					return is_wp_error( $saved ) ? $saved : rest_ensure_response( digispot_analytics_tag_payload() );
				},
			)
		);
	}
);

/**
 * POST /analytics-tag. Switching on: module on, measurement ID looked up when
 * missing, then a check for an existing tag (ours stays off if one is found).
 */
function digispot_analytics_tag_save_callback( WP_REST_Request $request ) {
	$input = array_intersect_key( (array) $request->get_json_params() + (array) $request->get_body_params(), array_flip( array( 'enabled', 'measurement_id', 'exclude_roles', 'consent_mode', 'events' ) ) );
	$was   = Digispot_Analytics_Tag::settings();
	$saved = Digispot_Analytics_Tag::save( $input );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	if ( ! empty( $input['enabled'] ) ) {
		if ( class_exists( 'Digispot_Module_Registry' ) && ! Digispot_Analytics_Tag::module_on() ) {
			$on = Digispot_Module_Registry::instance()->set_enabled( 'analytics_tag', true );
			if ( is_wp_error( $on ) ) {
				return $on;
			}
		}
		if ( '' === $saved['measurement_id'] ) {
			$id = Digispot_Analytics_Tag::lookup_measurement_id();
			if ( '' !== $id ) {
				Digispot_Analytics_Tag::save( array( 'measurement_id' => $id ) );
			}
		}
		if ( ! $was['enabled'] || array_key_exists( 'measurement_id', $input ) ) {
			Digispot_Analytics_Tag::detect();
		}
	}
	return rest_ensure_response( digispot_analytics_tag_payload() );
}
