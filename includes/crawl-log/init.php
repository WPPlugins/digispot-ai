<?php
/**
 * Crawl Log module — bootstrap, cron scheduling, and self-registered REST.
 *
 * Captures verified-crawler traffic hitting WordPress (user-agent match +
 * Google/Bing IP-range / reverse-DNS verification) with a three-tier retention
 * model that keeps the footprint tiny:
 *   - events table: one row per request, ~48h, hard-capped at 50k rows
 *                   → "exactly what happened" (time, UA, IP, path, status)
 *   - hot table   : per (bot, path, day), ~7 days  → deep per-URL insight
 *   - daily table : per (bot, day) counts, ~90 days → trend, then deleted
 *
 * Detail decays into counts and counts expire, so nothing grows without bound.
 * The events tier is the only one whose size tracks raw traffic rather than
 * distinct activity, which is why it carries a hard row cap enforced on write.
 *
 * Performance contract: the request path only does a single indexed upsert for
 * recognized crawlers, on `shutdown` (after the response). All slow work (DNS,
 * range fetches, verification, roll-up, pruning) runs in cron. See the class
 * docblocks for detail.
 *
 * Self-registers REST routes on rest_api_init (google-services/cloud pattern) so
 * the class-digispot-ai.php monolith doesn't grow. All routes admin-gated.
 *
 * Routes (namespace digispot-ai/v1, all manage_options):
 *   GET    /crawl-log                  → paginated recent per-URL hits (bot/verification filter)
 *   GET    /crawl-log/events            → raw per-request log, newest first
 *                                         (bot_id/status/search/hours filters,
 *                                          + crawl-budget summary and bot facets)
 *   GET    /crawl-log/trends            → daily series for the trend view
 *   GET    /crawl-log/stats             → per-bot totals, spoofed count, AI breakdown, funnel
 *   GET    /crawl-log/referrals         → recent AI-referral landings (platform filter)
 *   GET    /crawl-log/referrals/trends  → daily referral series per platform
 *   DELETE /crawl-log/{id}              → delete one hot row
 *   GET    /crawl-log/settings          → { trust_proxy }
 *   POST   /crawl-log/settings          → update { trust_proxy }
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

require_once __DIR__ . '/crawler-dictionary.php';
require_once __DIR__ . '/class-referral-detector.php';
require_once __DIR__ . '/class-referral-store.php';
require_once __DIR__ . '/class-crawl-logger.php';
require_once __DIR__ . '/class-crawl-events.php';
require_once __DIR__ . '/class-crawl-verifier.php';
require_once __DIR__ . '/class-crawl-store.php';
require_once __DIR__ . '/class-crawl-cron.php';

/**
 * Initialize the module: wire the request-path logger + cron handlers, and
 * ensure the cron events are scheduled. Called from Digispot_AI::run() only when
 * the `crawl_log` module is enabled.
 */
/** Bump when any crawl-log table definition changes (drives ensure_schema). */
const DIGISPOT_CRAWL_DB_VERSION = '1.1.0';

/**
 * Register the every-minute interval this module depends on.
 *
 * Registered by the module itself rather than relying on the audit subsystem's
 * filter: that one lives in init_seo_audit(), which is gated behind the
 * seo_analysis module AND runs after this module boots. wp_schedule_event()
 * silently returns false for an unregistered interval, so depending on it meant
 * the verify cron was never scheduled at all. Adding the filter here is
 * idempotent (same key, same value) and keeps this module self-contained.
 */
add_filter(
    'cron_schedules', // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected
    function ( $schedules ) {
        if ( ! isset( $schedules['every_minute'] ) ) {
            $schedules['every_minute'] = array(
                'interval' => 60,
                'display'  => __( 'Every Minute', 'digispot-ai' ),
            );
        }
        return $schedules;
    }
);

/**
 * Create the module's tables if they are missing or out of date.
 *
 * Activation is not the only way this module turns on: it is off by default and
 * can be enabled from the Modules screen long after activation, at which point
 * the logger would otherwise write to tables that do not exist. Version-stamped
 * so this costs one option read per load, not a dbDelta.
 */
function digispot_crawl_log_ensure_schema() {
    if ( get_option( 'digispot_crawl_db_version' ) === DIGISPOT_CRAWL_DB_VERSION ) {
        return;
    }
    digispot_crawl_log_create_tables();
    update_option( 'digispot_crawl_db_version', DIGISPOT_CRAWL_DB_VERSION, false );
}

function digispot_crawl_log_init() {
    // Tables first — the logger below writes on this very request.
    digispot_crawl_log_ensure_schema();

    ( new Digispot_Crawl_Logger() )->init();
    ( new Digispot_Crawl_Cron() )->init();

    // Schedule cron events if missing. 'every_minute' is registered by this
    // module's own filter above, so this no longer depends on load order.
    if ( ! wp_next_scheduled( 'digispot_crawl_verify' ) ) {
        wp_schedule_event( time() + 60, 'every_minute', 'digispot_crawl_verify' );
    }
    if ( ! wp_next_scheduled( 'digispot_crawl_maintain' ) ) {
        wp_schedule_event( time() + 300, 'daily', 'digispot_crawl_maintain' );
    }

    // Fetch the vendor IP ranges once, soon after enabling, instead of waiting
    // for the daily maintenance job. Without ranges the verifier can only return
    // 'claimed', so the whole verified/spoofed story would read blank for a day.
    if ( ! wp_next_scheduled( 'digispot_crawl_bootstrap_ranges' ) ) {
        $ranges = get_option( Digispot_Crawl_Verifier::OPT_RANGES, array() );
        if ( empty( $ranges['google'] ) && empty( $ranges['bing'] ) ) {
            wp_schedule_single_event( time() + 30, 'digispot_crawl_bootstrap_ranges' );
        }
    }
}

/**
 * Create both crawl-log tables. Called on activation.
 */
function digispot_crawl_log_create_tables() {
    ( new Digispot_Crawl_Logger() )->create_table();
    ( new Digispot_Crawl_Store() )->create_table();
    ( new Digispot_Referral_Store() )->create_table();
    ( new Digispot_Crawl_Events() )->create_table();
}

/**
 * Clear scheduled crawl-log cron events. Called on deactivation / module disable.
 */
function digispot_crawl_log_clear_cron() {
    wp_clear_scheduled_hook( 'digispot_crawl_verify' );
    wp_clear_scheduled_hook( 'digispot_crawl_maintain' );
    wp_clear_scheduled_hook( 'digispot_crawl_bootstrap_ranges' );
}

/** manage_options permission callback shared by all crawl-log routes. */
function digispot_crawl_admin_permission() {
    return current_user_can( 'manage_options' );
}

add_action(
    'rest_api_init',
    function () {
        $perm = 'digispot_crawl_admin_permission';

        register_rest_route(
            'digispot-ai/v1',
            '/crawl-log',
            array(
                'methods'             => 'GET',
                'permission_callback' => $perm,
                'callback'            => 'digispot_crawl_list_callback',
            )
        );
        register_rest_route(
            'digispot-ai/v1',
            '/crawl-log/events',
            array(
                'methods'             => 'GET',
                'permission_callback' => $perm,
                'callback'            => 'digispot_crawl_events_callback',
            )
        );
        register_rest_route(
            'digispot-ai/v1',
            '/crawl-log/trends',
            array(
                'methods'             => 'GET',
                'permission_callback' => $perm,
                'callback'            => 'digispot_crawl_trends_callback',
            )
        );
        register_rest_route(
            'digispot-ai/v1',
            '/crawl-log/stats',
            array(
                'methods'             => 'GET',
                'permission_callback' => $perm,
                'callback'            => 'digispot_crawl_stats_callback',
            )
        );
        register_rest_route(
            'digispot-ai/v1',
            '/crawl-log/referrals',
            array(
                'methods'             => 'GET',
                'permission_callback' => $perm,
                'callback'            => 'digispot_crawl_referrals_callback',
            )
        );
        register_rest_route(
            'digispot-ai/v1',
            '/crawl-log/referrals/trends',
            array(
                'methods'             => 'GET',
                'permission_callback' => $perm,
                'callback'            => 'digispot_crawl_referrals_trends_callback',
            )
        );
        register_rest_route(
            'digispot-ai/v1',
            '/crawl-log/(?P<id>\d+)',
            array(
                'methods'             => 'DELETE',
                'permission_callback' => $perm,
                'callback'            => 'digispot_crawl_delete_callback',
            )
        );
        register_rest_route(
            'digispot-ai/v1',
            '/crawl-log/settings',
            array(
                array(
                    'methods'             => 'GET',
                    'permission_callback' => $perm,
                    'callback'            => 'digispot_crawl_get_settings_callback',
                ),
                array(
                    'methods'             => 'POST',
                    'permission_callback' => $perm,
                    'callback'            => 'digispot_crawl_set_settings_callback',
                ),
            )
        );
    }
);

function digispot_crawl_list_callback( WP_REST_Request $request ) {
    // Proactively resolve any pending verifications so the UI never gets stuck on "Verifying..."
    ( new Digispot_Crawl_Cron() )->verify_pending();

    $store = new Digispot_Crawl_Store();
    $data  = $store->get_recent(
        (int) $request->get_param( 'page' ) ?: 1,
        (int) $request->get_param( 'per_page' ) ?: 50,
        (string) $request->get_param( 'bot_id' ),
        (string) $request->get_param( 'verification' )
    );
    return rest_ensure_response( $data );
}

/**
 * Raw per-request log (tier 0) — newest first.
 *
 * The aggregate view answers "how much"; this answers "exactly what happened",
 * with timestamp, UA, IP, path and status. Short window + hard row cap, so it
 * stays small — see Digispot_Crawl_Events.
 */
function digispot_crawl_events_callback( WP_REST_Request $request ) {
    $events = new Digispot_Crawl_Events();
    $hours  = (int) $request->get_param( 'hours' );

    $data              = $events->get_recent(
        (int) $request->get_param( 'page' ) ?: 1,
        (int) $request->get_param( 'per_page' ) ?: 50,
        (string) $request->get_param( 'bot_id' ),
        (int) $request->get_param( 'status' ),
        trim( (string) $request->get_param( 'search' ) ),
        $hours
    );
    // Summary rides along so the UI shows the crawl-budget insight without a
    // second round-trip.
    $data['summary']   = $events->get_summary( $hours );
    $data['bots']      = $events->get_bot_facets( $hours );

    return rest_ensure_response( $data );
}

function digispot_crawl_trends_callback( WP_REST_Request $request ) {
    $store = new Digispot_Crawl_Store();
    $days  = (int) $request->get_param( 'days' ) ?: 30;
    return rest_ensure_response( array( 'series' => $store->get_trends( $days ) ) );
}

/**
 * Per-bot totals across the live hot window + spoofed count + AI breakdown.
 * Ties the AI-crawler totals back to the robots/llms.txt AI-controls story.
 */
function digispot_crawl_stats_callback( WP_REST_Request $request ) {
    global $wpdb;
    $hot = $wpdb->prefix . 'digispot_crawl_hot';

    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is built from $wpdb->prefix; all values are bound via $wpdb->prepare().
    $rows = $wpdb->get_results(
        "SELECT bot_id, category,
                SUM(hits) AS hits,
                SUM(CASE WHEN verification LIKE 'verified_%' THEN hits ELSE 0 END) AS verified,
                SUM(CASE WHEN verification = 'spoofed' THEN hits ELSE 0 END) AS spoofed
         FROM {$hot}
         GROUP BY bot_id, category
         ORDER BY hits DESC",
        ARRAY_A
    ) ?: array();

    $ai_ids   = array_flip( digispot_crawler_ai_ids() );
    $by_bot   = array();
    $totals   = array( 'hits' => 0, 'verified' => 0, 'spoofed' => 0, 'ai_hits' => 0 );

    foreach ( $rows as $r ) {
        $hits     = (int) $r['hits'];
        $verified = (int) $r['verified'];
        $spoofed  = (int) $r['spoofed'];
        $by_bot[] = array(
            'bot_id'   => $r['bot_id'],
            'category' => $r['category'],
            'hits'     => $hits,
            'verified' => $verified,
            'spoofed'  => $spoofed,
        );
        $totals['hits']     += $hits;
        $totals['verified'] += $verified;
        $totals['spoofed']  += $spoofed;
        if ( isset( $ai_ids[ $r['bot_id'] ] ) ) {
            $totals['ai_hits'] += $hits;
        }
    }

    $ranges = get_option( Digispot_Crawl_Verifier::OPT_RANGES, array() );

    // Funnel: AI crawler hits → human click-throughs from AI answer engines.
    // The differentiated number — no competitor closes this loop in one view.
    // Both sides read the ~7-day hot window, so the ratio is apples-to-apples
    // (the UI labels these as 7d). Older data lives in the daily trend series.
    $referrals      = ( new Digispot_Referral_Store() )->get_summary();
    $referral_hits  = (int) $referrals['total'];
    $ai_crawl_hits  = (int) $totals['ai_hits'];
    $funnel         = array(
        'crawl_ai_hits' => $ai_crawl_hits,
        'referral_hits' => $referral_hits,
        // referrals per 100 AI crawls — "how much AI crawling converts to visits".
        'ratio'         => $ai_crawl_hits > 0 ? round( ( $referral_hits / $ai_crawl_hits ) * 100, 1 ) : null,
        'by_platform'   => $referrals['by_platform'],
    );

    return rest_ensure_response(
        array(
            // The module is off by default. Without this the UI cannot tell
            // "no crawlers yet" from "logging was never switched on" — which
            // reads as a broken feature.
            'module_enabled'   => digispot_module_enabled( 'crawl_log' ),
            // Drives the log's inline "create a 301" action — hidden when the
            // redirects module is off, so we never offer a fix that can't apply.
            'redirects_enabled' => digispot_module_enabled( 'redirects' ),
            'totals'           => $totals,
            'by_bot'           => $by_bot,
            'funnel'           => $funnel,
            'ranges_fetched_at' => isset( $ranges['fetched_at'] ) ? $ranges['fetched_at'] : null,
            'note'             => 'Best-effort within PHP; requests served from a full-page cache or CDN may not reach WordPress and are not counted.',
        )
    );
}

/**
 * Recent per-URL AI referrals (humans arriving from an AI answer engine).
 * Optional ?platform= filter.
 */
function digispot_crawl_referrals_callback( WP_REST_Request $request ) {
    $store = new Digispot_Referral_Store();
    $data  = $store->get_recent(
        (int) $request->get_param( 'page' ) ?: 1,
        (int) $request->get_param( 'per_page' ) ?: 50,
        (string) $request->get_param( 'platform' )
    );
    return rest_ensure_response( $data );
}

/** Daily referral trend series (per platform per day). */
function digispot_crawl_referrals_trends_callback( WP_REST_Request $request ) {
    $store = new Digispot_Referral_Store();
    $days  = (int) $request->get_param( 'days' ) ?: 30;
    return rest_ensure_response( array( 'series' => $store->get_trends( $days ) ) );
}

function digispot_crawl_delete_callback( WP_REST_Request $request ) {
    global $wpdb;
    $hot = $wpdb->prefix . 'digispot_crawl_hot';
    $ok  = false !== $wpdb->delete( $hot, array( 'id' => (int) $request['id'] ), array( '%d' ) );
    return rest_ensure_response( array( 'deleted' => $ok ) );
}

function digispot_crawl_get_settings_callback() {
    return rest_ensure_response(
        array(
            'trust_proxy' => (bool) get_option( 'digispot_crawl_trust_proxy', false ),
        )
    );
}

function digispot_crawl_set_settings_callback( WP_REST_Request $request ) {
    $trust = (bool) $request->get_param( 'trust_proxy' );
    update_option( 'digispot_crawl_trust_proxy', $trust, false );
    return rest_ensure_response( array( 'trust_proxy' => $trust ) );
}
