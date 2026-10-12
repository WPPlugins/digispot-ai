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
 *   /cloud/keywords/*         → Keyword Pulse (free keyword demand), see keyword-pulse.php;
 *                               per-page demand (page, pages, site-map), see page-demand.php;
 *                               paid keyword research (credits, research, exact, trend), see cloud-keywords.php
 *   /cloud/site-age, /cloud/web-vitals → free domain-age + CrUX lookups, see lookups.php
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

require_once __DIR__ . '/class-digispot-cloud-client.php';
require_once __DIR__ . '/class-lookup-cache.php';
require_once __DIR__ . '/class-keyword-demand.php';
require_once __DIR__ . '/lookups.php';
require_once __DIR__ . '/keyword-pulse.php';
require_once __DIR__ . '/page-demand.php';
require_once __DIR__ . '/cloud-keywords.php';

/** manage_options permission callback shared by all cloud routes. */
function digispot_cloud_admin_permission() {
    return current_user_can( 'manage_options' );
}

/** Build the status payload (no secrets beyond a masked token). */
function digispot_cloud_status_payload( Digispot_Cloud_Client $client ) {
    $meta = $client->meta();
    return array(
        'connected'    => $client->is_connected(),
        // 'cloud' = token pasted here; 'ai' = the managed-AI key from Settings → AI Provider is standing in.
        'token_source' => $client->token_source(),
        'base_url'     => $client->base_url(),
        'domain'       => $client->site_domain(),
        'masked_token' => $client->masked_token(),
        'plan'         => isset( $meta['plan'] ) ? $meta['plan'] : null,
        'connected_at' => isset( $meta['connected_at'] ) ? $meta['connected_at'] : null,
        // Locally cached free-lookup answers (keyword demand, domain age, CrUX, PageSpeed).
        'lookup_cache' => Digispot_Lookup_Cache::stats(),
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
                'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_use_workspace' ),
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
                'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_use_workspace' ),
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
        return new WP_Error( 'missing_token', __( 'A Digispot account key is required.', 'digispot-ai' ), array( 'status' => 400 ) );
    }

    $client->set_token( $token );

    // Validate against the server's extension auth endpoint.
    $res = $client->post( '/api/v1/extension/auth/validate' );
    if ( empty( $res['ok'] ) || true !== $res['data'] ) {
        $client->set_token( '' ); // never persist a token the server rejects
        $msg = ! empty( $res['error'] ) ? $res['error'] : __( 'The server rejected this token.', 'digispot-ai' );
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
                'message'   => __( 'Connect your Digispot account to track keyword rankings.', 'digispot-ai' ),
            )
        );
    }

    $domain = $client->site_domain();
    // SERP lives on the data host: the edge on the default API host only lets
    // extension and lookup paths through.
    $res = $client->get( '/api/v1/serp/domain-positions', array( 'domain' => $domain ), array( 'host' => 'data' ) );

    if ( empty( $res['ok'] ) ) {
        $code  = isset( $res['code'] ) ? $res['code'] : 'server_error';
        $error = $res['error'];
        // The server answers 403 when no project in the account has this
        // site's address; the token itself is fine (401 means a bad token).
        if ( 403 === (int) $res['status'] ) {
            $code  = 'no_project';
            $error = sprintf(
                /* translators: %s: site domain */
                __( 'Rankings show only for websites added as a project in your Digispot account. Add a project with the website address %s, track keywords there, then refresh.', 'digispot-ai' ),
                $domain
            );
        } elseif ( 401 === (int) $res['status'] ) {
            $error = __( 'Digispot AI did not accept this token. Disconnect and connect again with a new token.', 'digispot-ai' );
        }
        return rest_ensure_response(
            array(
                'connected' => true,
                'domain'    => $domain,
                'keywords'  => array(),
                'summary'   => null,
                'error'     => $error,
                'code'      => $code,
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

    // The server returns one row per SERP check (rankGroup = organic position,
    // serpDatetime = when it was checked), so keep the newest check per keyword,
    // device and location and take the change from the check before it.
    $groups = array();
    foreach ( (array) $rows as $row ) {
        if ( ! is_array( $row ) ) {
            continue;
        }
        $keyword = (string) ( $row['keyword'] ?? ( $row['query'] ?? '' ) );
        if ( '' === $keyword ) {
            continue;
        }
        $position = $row['rankGroup'] ?? ( $row['position'] ?? ( $row['rankAbsolute'] ?? ( $row['rank'] ?? null ) ) );
        $key      = strtolower( $keyword ) . '|' . ( $row['device'] ?? '' ) . '|' . ( $row['locationCode'] ?? '' );

        $groups[ $key ][] = array(
            'keyword'  => $keyword,
            'position' => is_numeric( $position ) ? (int) $position : null,
            'url'      => (string) ( $row['url'] ?? ( $row['rankedUrl'] ?? ( $row['landingUrl'] ?? '' ) ) ),
            'change'   => $row['change'] ?? ( $row['positionChange'] ?? ( $row['delta'] ?? null ) ),
            'volume'   => $row['volume'] ?? ( $row['searchVolume'] ?? null ),
            'at'       => digispot_cloud_checked_at( $row['serpDatetime'] ?? null ),
        );
    }

    $out = array();
    foreach ( $groups as $checks ) {
        usort(
            $checks,
            static function ( $a, $b ) {
                return $b['at'] <=> $a['at'];
            }
        );
        $latest = $checks[0];
        $change = $latest['change'];
        if ( ! is_numeric( $change ) && isset( $checks[1] ) && null !== $latest['position'] && null !== $checks[1]['position'] ) {
            $change = $latest['position'] - $checks[1]['position'];
        }
        $out[] = array(
            'keyword'  => $latest['keyword'],
            'position' => $latest['position'],
            'url'      => $latest['url'],
            'change'   => is_numeric( $change ) ? (int) $change : null,
            'volume'   => is_numeric( $latest['volume'] ) ? (int) $latest['volume'] : null,
        );
    }
    usort(
        $out,
        static function ( $a, $b ) {
            return ( $a['position'] ?? PHP_INT_MAX ) <=> ( $b['position'] ?? PHP_INT_MAX );
        }
    );
    return $out;
}

/** Unix time of a SERP check: the server may send an ISO date or epoch seconds. */
function digispot_cloud_checked_at( $value ) {
    if ( is_numeric( $value ) ) {
        return (float) $value;
    }
    if ( is_string( $value ) && '' !== $value ) {
        $time = strtotime( $value );
        return false === $time ? 0.0 : (float) $time;
    }
    return 0.0;
}
