<?php
/**
 * REST endpoints for AI provider settings.
 *
 *   GET  /ai/providers              → providers, models, key-status, selection
 *   POST /ai/providers/select       → set active provider + per-provider model
 *   POST /ai/providers/{id}/key     → save/clear a BYOK key (encrypted)
 *   POST /ai/providers/{id}/validate→ validate a key/connection
 *   POST /ai/digispot/connect       → save the Digispot managed account key
 *   GET  /ai/actions                → list registered action types
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

require_once __DIR__ . '/class-ai-manager.php';

function digispot_register_ai_settings_rest() {
    $perm = function () {
        return current_user_can( 'manage_options' );
    };

    register_rest_route( 'digispot-ai/v1', '/ai/providers', array(
        'methods'             => 'GET',
        'callback'            => 'digispot_ai_rest_get_providers',
        'permission_callback' => $perm,
    ) );

    register_rest_route( 'digispot-ai/v1', '/ai/providers/select', array(
        'methods'             => 'POST',
        'callback'            => 'digispot_ai_rest_select',
        'permission_callback' => $perm,
    ) );

    register_rest_route( 'digispot-ai/v1', '/ai/providers/(?P<id>[a-z]+)/key', array(
        'methods'             => 'POST',
        'callback'            => 'digispot_ai_rest_save_key',
        'permission_callback' => $perm,
    ) );

    register_rest_route( 'digispot-ai/v1', '/ai/providers/(?P<id>[a-z]+)/validate', array(
        'methods'             => 'POST',
        'callback'            => 'digispot_ai_rest_validate',
        'permission_callback' => $perm,
    ) );

    register_rest_route( 'digispot-ai/v1', '/ai/digispot/connect', array(
        'methods'             => 'POST',
        'callback'            => 'digispot_ai_rest_connect_digispot',
        'permission_callback' => $perm,
    ) );

    register_rest_route( 'digispot-ai/v1', '/ai/actions', array(
        'methods'             => 'GET',
        'callback'            => function () {
            return rest_ensure_response( array( 'ok' => true, 'data' => Digispot_AI_Actions::list() ) );
        },
        'permission_callback' => $perm,
    ) );
}

function digispot_ai_rest_get_providers() {
    $mgr      = Digispot_AI_Manager::instance();
    $selected = $mgr->selected_provider();
    $out      = array();

    foreach ( $mgr->providers() as $id => $p ) {
        $is_digispot = ( 'digispot' === $id );
        $connected   = $is_digispot
            ? ( $p instanceof Digispot_Managed_Provider && $p->is_connected() )
            : Digispot_AI_Key_Store::has( $id );

        $out[] = array(
            'id'            => $id,
            'label'         => $p->label(),
            'requires_key'  => $p->requires_key(),
            'is_digispot'   => $is_digispot,
            'configured'    => $connected,
            'masked_key'    => $is_digispot ? '' : Digispot_AI_Key_Store::masked( $id ),
            'models'        => $p->models(),
            'selected_model'=> $mgr->model_for( $id ),
        );
    }

    return rest_ensure_response( array(
        'ok'   => true,
        'data' => array(
            'providers' => $out,
            'selected'  => $selected,
        ),
    ) );
}

function digispot_ai_rest_select( WP_REST_Request $req ) {
    $mgr      = Digispot_AI_Manager::instance();
    $provider = sanitize_text_field( (string) $req->get_param( 'provider' ) );
    $model    = sanitize_text_field( (string) $req->get_param( 'model' ) );

    if ( ! $mgr->provider( $provider ) ) {
        return new WP_REST_Response( array( 'ok' => false, 'message' => 'Unknown provider.' ), 400 );
    }
    $mgr->set_selected_provider( $provider );
    if ( $model ) {
        $mgr->set_model_for( $provider, $model );
    }
    return rest_ensure_response( array( 'ok' => true, 'data' => array( 'selected' => $provider, 'model' => $mgr->model_for( $provider ) ) ) );
}

function digispot_ai_rest_save_key( WP_REST_Request $req ) {
    $id  = sanitize_text_field( (string) $req['id'] );
    $key = (string) $req->get_param( 'api_key' ); // do not sanitize — keys may contain special chars.
    $mgr = Digispot_AI_Manager::instance();
    if ( ! $mgr->provider( $id ) || 'digispot' === $id ) {
        return new WP_REST_Response( array( 'ok' => false, 'message' => 'Not a BYOK provider.' ), 400 );
    }
    Digispot_AI_Key_Store::set( $id, trim( $key ) );
    return rest_ensure_response( array( 'ok' => true, 'data' => array( 'masked_key' => Digispot_AI_Key_Store::masked( $id ), 'configured' => Digispot_AI_Key_Store::has( $id ) ) ) );
}

function digispot_ai_rest_validate( WP_REST_Request $req ) {
    $id    = sanitize_text_field( (string) $req['id'] );
    $mgr   = Digispot_AI_Manager::instance();
    $model = sanitize_text_field( (string) $req->get_param( 'model' ) );

    // Use the stored key (or, for digispot, the stored ext key) unless one is passed.
    $key = (string) $req->get_param( 'api_key' );
    if ( '' === $key ) {
        $key = ( 'digispot' === $id ) ? (string) get_option( 'digispot_ext_key', '' ) : Digispot_AI_Key_Store::get( $id );
    }

    $res = $mgr->validate( $id, $key, $model );
    if ( is_wp_error( $res ) ) {
        return rest_ensure_response( array( 'ok' => true, 'data' => array( 'valid' => false, 'message' => $res->get_error_message() ) ) );
    }
    return rest_ensure_response( array( 'ok' => true, 'data' => array( 'valid' => true ) ) );
}

function digispot_ai_rest_connect_digispot( WP_REST_Request $req ) {
    $key = trim( (string) $req->get_param( 'account_key' ) );
    if ( '' === $key ) {
        delete_option( 'digispot_ext_key' );
        return rest_ensure_response( array( 'ok' => true, 'data' => array( 'connected' => false ) ) );
    }
    update_option( 'digispot_ext_key', $key, false );
    return rest_ensure_response( array( 'ok' => true, 'data' => array( 'connected' => true ) ) );
}
