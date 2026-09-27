<?php
/**
 * Digispot Cloud bridge — REST surface (Phase 1: connect + rank tracker).
 *
 * Self-registers its routes on rest_api_init (the google-services pattern), so
 * the 5.5k-line class-digispot-ai.php monolith doesn't grow. All routes are
 * admin-gated (manage_options) and degrade gracefully when not connected — the
 * UI can always render a "Connect" state instead of erroring.
 *
 * Routes (namespace digispot-ai/v1):
 *   GET    /cloud/status      → { connected, base_url, domain, masked_token, plan? }
 *   POST   /cloud/connect     → { token } stores + validates → status
 *   POST   /cloud/disconnect  → clears token
 *   GET    /cloud/ranks       → rank-tracker data for this site's domain
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

require_once __DIR__ . '/class-digispot-cloud-client.php';

/** manage_options permission callback shared by all cloud routes. */
function digispot_cloud_admin_permission() {
    return current_user_can( 'manage_options' );
}

/** Build the status payload (no secrets beyond a masked token). */
function digispot_cloud_status_payload( Digispot_Cloud_Client $client ) {
    $meta = $client->meta();
    return array(
        'connected'    => $client->is_connected(),
        'base_url'     => $client->base_url(),
        'domain'       => $client->site_domain(),
        'masked_token' => $client->masked_token(),
        'plan'         => isset( $meta['plan'] ) ? $meta['plan'] : null,
        'connected_at' => isset( $meta['connected_at'] ) ? $meta['connected_at'] : null,
    );
}

add_action(
    'rest_api_init',
    function () {
        $perm = 'digispot_cloud_admin_permission';

        register_rest_route(
            'digispot-ai/v1',
            '/cloud/status',
            array(
                'methods'             => 'GET',
                'permission_callback' => $perm,
                'callback'            => function () {
                    return rest_ensure_response( digispot_cloud_status_payload( new Digispot_Cloud_Client() ) );
                },
            )
        );

        register_rest_route(
            'digispot-ai/v1',
            '/cloud/connect',
            array(
                'methods'             => 'POST',
                'permission_callback' => $perm,
                'callback'            => 'digispot_cloud_connect_callback',
                'args'                => array(
                    'token' => array( 'required' => true, 'type' => 'string' ),
                ),
            )
        );

        register_rest_route(
            'digispot-ai/v1',
            '/cloud/disconnect',
            array(
                'methods'             => 'POST',
                'permission_callback' => $perm,
                'callback'            => function () {
                    $client = new Digispot_Cloud_Client();
                    $client->set_token( '' );
                    return rest_ensure_response( digispot_cloud_status_payload( $client ) );
                },
            )
        );

        register_rest_route(
            'digispot-ai/v1',
            '/cloud/ranks',
            array(
                'methods'             => 'GET',
                'permission_callback' => $perm,
                'callback'            => 'digispot_cloud_ranks_callback',
            )
        );
    }
);

/**
 * Store the token, validate it against the server, cache plan/connection meta.
 * On an invalid token the stored value is cleared so we never persist garbage.
 */
function digispot_cloud_connect_callback( WP_REST_Request $request ) {
    $client = new Digispot_Cloud_Client();
    $token  = (string) $request->get_param( 'token' );

    if ( '' === trim( $token ) ) {
        return new WP_Error( 'missing_token', 'A Digispot Cloud token is required.', array( 'status' => 400 ) );
    }

    $client->set_token( $token );

    // Validate against the server's extension auth endpoint.
    $res = $client->post( '/api/v1/extension/auth/validate' );
    if ( empty( $res['ok'] ) || true !== $res['data'] ) {
        $client->set_token( '' ); // never persist a token the server rejects
        $msg = ! empty( $res['error'] ) ? $res['error'] : 'The server rejected this token.';
        return new WP_Error( 'invalid_token', $msg, array( 'status' => 400 ) );
    }

    // Best-effort: fetch usage/plan to cache in meta (don't fail connect if absent).
    // Digispot Cloud exposes this as GET /api/v1/extension/usage (not .../ai/usage).
    $plan  = null;
    $usage = $client->get( '/api/v1/extension/usage' );
    if ( ! empty( $usage['ok'] ) && is_array( $usage['data'] ) && ! empty( $usage['data']['planCode'] ) ) {
        $plan = $usage['data']['planCode'];
    }

    update_option(
        Digispot_Cloud_Client::OPT_META,
        array(
            'connected_at'   => current_time( 'mysql' ),
            'plan'           => $plan,
            'project_domain' => $client->site_domain(),
        ),
        false
    );

    return rest_ensure_response( digispot_cloud_status_payload( $client ) );
}

/**
 * Rank-tracker data for this site's domain.
 *
 * Consumes the server's SERP endpoints (domain positions + a summary). Returns a
 * normalized, UI-ready shape. When not connected, returns a 200 with
 * connected=false so the panel renders its Connect state instead of erroring.
 */
function digispot_cloud_ranks_callback( WP_REST_Request $request ) {
    $client = new Digispot_Cloud_Client();

    if ( ! $client->is_connected() ) {
        return rest_ensure_response(
            array(
                'connected' => false,
                'domain'    => $client->site_domain(),
                'keywords'  => array(),
                'summary'   => null,
                'message'   => 'Connect Digispot Cloud to track keyword rankings.',
            )
        );
    }

    $domain = $client->site_domain();
    $res    = $client->get( '/api/v1/serp/domain-positions', array( 'domain' => $domain ) );

    if ( empty( $res['ok'] ) ) {
        return rest_ensure_response(
            array(
                'connected' => true,
                'domain'    => $domain,
                'keywords'  => array(),
                'summary'   => null,
                'error'     => $res['error'],
                'code'      => isset( $res['code'] ) ? $res['code'] : 'server_error',
            )
        );
    }

    $rows     = is_array( $res['data'] ) ? $res['data'] : array();
    $keywords = digispot_cloud_normalize_positions( $rows );

    // Lightweight summary derived client-side (top-3 / top-10 counts, avg position).
    $top3 = 0;
    $top10 = 0;
    $sum  = 0;
    $n    = 0;
    foreach ( $keywords as $k ) {
        if ( null === $k['position'] ) {
            continue;
        }
        $n++;
        $sum += $k['position'];
        if ( $k['position'] <= 3 ) {
            $top3++;
        }
        if ( $k['position'] <= 10 ) {
            $top10++;
        }
    }

    return rest_ensure_response(
        array(
            'connected' => true,
            'domain'    => $domain,
            'keywords'  => $keywords,
            'summary'   => array(
                'tracked'      => count( $keywords ),
                'top3'         => $top3,
                'top10'        => $top10,
                'avg_position' => $n ? round( $sum / $n, 1 ) : null,
            ),
        )
    );
}

/**
 * Normalize the server's domain-positions payload into a stable UI shape.
 * Tolerant of field-name variants so a server-side rename doesn't break the panel.
 *
 * @return array<int, array{keyword:string, position:?int, url:string, change:?int, volume:?int}>
 */
function digispot_cloud_normalize_positions( $rows ) {
    // The server may wrap rows under "items"/"positions"/"data".
    if ( isset( $rows['items'] ) && is_array( $rows['items'] ) ) {
        $rows = $rows['items'];
    } elseif ( isset( $rows['positions'] ) && is_array( $rows['positions'] ) ) {
        $rows = $rows['positions'];
    }

    $out = array();
    foreach ( (array) $rows as $row ) {
        if ( ! is_array( $row ) ) {
            continue;
        }
        $keyword  = $row['keyword'] ?? ( $row['query'] ?? '' );
        $position = $row['position'] ?? ( $row['rank'] ?? null );
        $url      = $row['url'] ?? ( $row['rankedUrl'] ?? ( $row['landingUrl'] ?? '' ) );
        $change   = $row['change'] ?? ( $row['positionChange'] ?? ( $row['delta'] ?? null ) );
        $volume   = $row['volume'] ?? ( $row['searchVolume'] ?? null );

        if ( '' === (string) $keyword ) {
            continue;
        }
        $out[] = array(
            'keyword'  => (string) $keyword,
            'position' => is_numeric( $position ) ? (int) $position : null,
            'url'      => (string) $url,
            'change'   => is_numeric( $change ) ? (int) $change : null,
            'volume'   => is_numeric( $volume ) ? (int) $volume : null,
        );
    }
    return $out;
}
