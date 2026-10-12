<?php
/**
 * REST endpoints for AI provider settings.
 *
 *   GET  /ai/providers              → providers, models, key-status, selection
 *   POST /ai/providers/select       → set active provider + per-provider model
 *   POST /ai/providers/{id}/key     → save/clear a BYOK key (encrypted)
 *   POST /ai/providers/{id}/validate→ validate a key/connection
 *   POST /ai/digispot/connect       → validate + save the Digispot managed account key
 *   GET  /ai/digispot/usage         → managed AI actions used / limit this month (free, cached)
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

    register_rest_route( 'digispot-ai/v1', '/ai/digispot/usage', array(
        'methods'             => 'GET',
        'callback'            => function () {
            $p = Digispot_AI_Manager::instance()->provider( 'digispot' );
            $u = $p instanceof Digispot_Managed_Provider ? $p->usage() : null;
            return rest_ensure_response( array( 'ok' => true, 'data' => $u ) );
        },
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
            // Digispot only: connected through Settings → Cloud rather than a key saved here.
            'via_cloud'     => $is_digispot && $connected && '' === Digispot_AI_Key_Store::get_managed(),
            // Stored but undecryptable (site security keys changed) — ask for the key again.
            'key_unreadable'=> Digispot_AI_Key_Store::unreadable( $id ),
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
        return new WP_REST_Response( array( 'ok' => false, 'message' => __( 'Unknown provider.', 'digispot-ai' ) ), 400 );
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
        return new WP_REST_Response( array( 'ok' => false, 'message' => __( 'Not a BYOK provider.', 'digispot-ai' ) ), 400 );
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
        $key = ( 'digispot' === $id )
            ? ( Digispot_AI_Key_Store::get_managed() ?: ( new Digispot_Cloud_Client() )->get_token() )
            : Digispot_AI_Key_Store::get( $id );
    }

    $res = $mgr->validate( $id, $key, $model );
    if ( is_wp_error( $res ) ) {
        return rest_ensure_response( array( 'ok' => true, 'data' => array( 'valid' => false, 'message' => $res->get_error_message() ) ) );
    }
    return rest_ensure_response( array( 'ok' => true, 'data' => array( 'valid' => true ) ) );
}

function digispot_ai_rest_connect_digispot( WP_REST_Request $req ) {
    $key = trim( (string) $req->get_param( 'account_key' ) );
    $mgr = Digispot_AI_Manager::instance();
    if ( '' === $key ) {
        Digispot_AI_Key_Store::set_managed( '' );
        delete_transient( 'digispot_ai_managed_usage' );
        return rest_ensure_response( array( 'ok' => true, 'data' => array( 'connected' => $mgr->provider( 'digispot' )->is_connected(), 'selected' => $mgr->selected_provider() ) ) );
    }

    // Check the key before storing it, so a typo never shows as "connected".
    $valid = $mgr->validate( 'digispot', $key );
    if ( is_wp_error( $valid ) ) {
        return new WP_REST_Response( array( 'ok' => false, 'message' => $valid->get_error_message() ), 400 );
    }
    Digispot_AI_Key_Store::set_managed( $key );
    delete_transient( 'digispot_ai_managed_usage' );

    // First-run convenience: if nothing usable is active yet, make Digispot active.
    // A working BYOK choice the admin already made is never overridden.
    if ( ! $mgr->is_configured() ) {
        $mgr->set_selected_provider( 'digispot' );
    }
    return rest_ensure_response( array( 'ok' => true, 'data' => array( 'connected' => true, 'selected' => $mgr->selected_provider() ) ) );
}
