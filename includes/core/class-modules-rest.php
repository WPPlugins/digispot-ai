<?php
/**
 * REST endpoints for the Modules screen.
 *
 *   GET  /digispot-ai/v1/modules            → list modules + enabled state
 *   POST /digispot-ai/v1/modules/{id}/toggle → enable/disable a module
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

function digispot_register_modules_rest() {

    register_rest_route(
        'digispot-ai/v1',
        '/modules',
        array(
            'methods'             => 'GET',
            'callback'            => 'digispot_rest_get_modules',
            'permission_callback' => function () {
                return current_user_can( 'manage_options' );
            },
        )
    );

    register_rest_route(
        'digispot-ai/v1',
        '/modules/(?P<id>[a-z0-9_]+)/toggle',
        array(
            'methods'             => 'POST',
            'callback'            => 'digispot_rest_toggle_module',
            'permission_callback' => function () {
                return current_user_can( 'manage_options' );
            },
            'args'                => array(
                'enabled' => array(
                    'required' => true,
                    'type'     => 'boolean',
                ),
            ),
        )
    );
}

function digispot_rest_get_modules() {
    $registry = Digispot_Module_Registry::instance();
    return rest_ensure_response(
        array(
            'ok'   => true,
            'data' => $registry->to_array(),
        )
    );
}

function digispot_rest_toggle_module( WP_REST_Request $request ) {
    $registry = Digispot_Module_Registry::instance();
    $id       = (string) $request['id'];
    $enabled  = (bool) $request->get_param( 'enabled' );

    $result = $registry->set_enabled( $id, $enabled );

    if ( is_wp_error( $result ) ) {
        return new WP_REST_Response(
            array(
                'ok'      => false,
                'error'   => $result->get_error_code(),
                'message' => $result->get_error_message(),
                'data'    => $result->get_error_data(),
            ),
            409
        );
    }

    return rest_ensure_response(
        array(
            'ok'   => true,
            'data' => array(
                'id'      => $id,
                'enabled' => $registry->is_enabled( $id ),
            ),
        )
    );
}
