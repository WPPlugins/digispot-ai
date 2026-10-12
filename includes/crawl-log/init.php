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
 * IP origin (Digispot_Ip_Intel): every crawler IP is resolved in cron to its
 * published crawler range (if any), ASN/owner/country (Team Cymru DNS, RDAP
 * fallback) and confirmed reverse DNS, cached in wp_digispot_ip_intel for 14 days.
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
 *   GET    /crawl-log/ip-intel?ip=      → origin of one IP (&refresh=1 re-resolves)
 *   GET    /crawl-log/ip-ranges         → documented published crawler ranges + cache state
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
require_once __DIR__ . '/class-ip-intel.php';
require_once __DIR__ . '/class-crawl-store.php';
require_once __DIR__ . '/class-crawl-cron.php';

/**
 * Initialize the module: wire the request-path logger + cron handlers, and
 * ensure the cron events are scheduled. Called from Digispot_AI::run() only when
 * the `crawl_log` module is enabled.
 */
/** Bump when any crawl-log table definition changes (drives ensure_schema). */
const DIGISPOT_CRAWL_DB_VERSION = '1.3.0';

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
                // Schedules can be read before translations may load (a missing
                // event is scheduled early): translate only once it is allowed.
                'display'  => did_action( 'after_setup_theme' ) ? __( 'Every Minute', 'digispot-ai' ) : 'Every Minute',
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
    global $wpdb;
    // Stamp the version only once the tables exist, so a failed create is retried.
    foreach ( array( 'digispot_crawl_hot', 'digispot_crawl_referrals' ) as $table ) {
        if ( ! Digispot_Database_Helper::table_exists( $wpdb->prefix . $table ) ) {
            return;
        }
    }
    update_option( 'digispot_crawl_db_version', DIGISPOT_CRAWL_DB_VERSION, false );
}

function digispot_crawl_log_init() {
    // Tables first — the logger below writes on this very request.
    digispot_crawl_log_ensure_schema();

    ( new Digispot_Crawl_Logger() )->init();
    ( new Digispot_Crawl_Cron() )->init();

    // Schedule missing cron events on init, not at file load: scheduling reads
    // the cron_schedules filters, whose labels are translated.
    add_action( 'init', 'digispot_crawl_log_schedule_events', 20 );
}

/**
 * Schedule the crawl-log cron events that are missing. 'every_minute' is
 * registered by this module's own filter above.
 */
function digispot_crawl_log_schedule_events() {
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
        if ( empty( $ranges['lists'] ) ) {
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
    ( new Digispot_Ip_Intel() )->create_table();
}

/**
 * Clear scheduled crawl-log cron events. Called on deactivation / module disable.
 */
function digispot_crawl_log_clear_cron() {
    wp_clear_scheduled_hook( 'digispot_crawl_verify' );
    wp_clear_scheduled_hook( 'digispot_crawl_maintain' );
    wp_clear_scheduled_hook( 'digispot_crawl_bootstrap_ranges' );
}

// Switching the Crawl Log off stops its background jobs (they used to keep
// firing every minute with no handler); switching it on reschedules them.
add_action(
    'digispot_module_toggled',
    static function ( $id, $enabled ) {
        if ( 'crawl_log' === $id && ! $enabled ) {
            digispot_crawl_log_clear_cron();
        }
    },
    10,
    2
);

/** manage_options permission callback shared by all crawl-log routes. */
function digispot_crawl_admin_permission() {
    // Site SEO settings level: the people who manage robots.txt and redirects.
    return class_exists( 'Digispot_Role_Manager' ) ? Digispot_Role_Manager::rest_can_manage_settings() : current_user_can( 'manage_options' );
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
            '/crawl-log/ip-intel',
            array(
                'methods'             => 'GET',
                'permission_callback' => $perm,
                'callback'            => 'digispot_crawl_ip_intel_callback',
                'args'                => array(
                    'ip'      => array(
                        'required'          => true,
                        'type'              => 'string',
                        'validate_callback' => function ( $v ) {
                            return false !== filter_var( trim( (string) $v ), FILTER_VALIDATE_IP );
                        },
                    ),
                    'refresh' => array(
                        'type'    => 'boolean',
                        'default' => false,
                    ),
                ),
            )
        );
        register_rest_route(
            'digispot-ai/v1',
            '/crawl-log/ip-ranges',
            array(
                'methods'             => 'GET',
                'permission_callback' => $perm,
                'callback'            => 'digispot_crawl_ip_ranges_callback',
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
    // Resolve a few pending verifications so the list rarely shows "Verifying…":
    // published-range checks only, the cron does DNS / ASN lookups (they would
    // hold up the admin screen and every agent call to crawl-urls).
    ( new Digispot_Crawl_Cron() )->verify_pending( 10, true );

    $store = new Digispot_Crawl_Store();
    $data  = $store->get_recent(
        (int) $request->get_param( 'page' ) ?: 1,
        (int) $request->get_param( 'per_page' ) ?: 50,
        (string) $request->get_param( 'bot_id' ),
        (string) $request->get_param( 'verification' )
    );
    $data['items'] = ( new Digispot_Ip_Intel() )->annotate( (array) $data['items'] );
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
    $data['items'] = ( new Digispot_Ip_Intel() )->annotate( $data['items'] );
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
            'spoofed_networks' => digispot_crawl_spoofed_networks(),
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

/**
 * Where fake crawlers come from: spoofed hot rows grouped by owning network
 * (from the IP-origin cache). "Fake Googlebot from AS14061 DigitalOcean, NL" is
 * the line an SEO takes to their firewall/CDN rules.
 *
 * @return array<int, array>
 */
function digispot_crawl_spoofed_networks() {
    global $wpdb;
    $hot   = $wpdb->prefix . 'digispot_crawl_hot';
    $intel = ( new Digispot_Ip_Intel() )->table();

    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are built from $wpdb->prefix; no user input.
    $rows = $wpdb->get_results(
        "SELECT i.asn, i.as_name, i.country, i.network_type,
                SUM(h.hits) AS hits, COUNT(DISTINCT h.ip) AS ips,
                GROUP_CONCAT(DISTINCT h.bot_id ORDER BY h.bot_id SEPARATOR ',') AS bots
         FROM {$hot} h JOIN {$intel} i ON i.ip = h.ip
         WHERE h.verification = 'spoofed' AND i.asn IS NOT NULL
         GROUP BY i.asn, i.as_name, i.country, i.network_type
         ORDER BY hits DESC
         LIMIT 5",
        ARRAY_A
    ) ?: array();

    $hosting = digispot_hosting_asns();
    return array_map(
        function ( $r ) use ( $hosting ) {
            $asn = (int) $r['asn'];
            return array(
                'asn'          => $asn,
                'org'          => Digispot_Ip_Intel::org_from_as_name( $r['as_name'] ),
                'country'      => $r['country'],
                'network_type' => $r['network_type'],
                'hosting'      => isset( $hosting[ $asn ] ) ? $hosting[ $asn ] : null,
                'hits'         => (int) $r['hits'],
                'ips'          => (int) $r['ips'],
                'bots'         => array_values( array_filter( explode( ',', (string) $r['bots'] ) ) ),
            );
        },
        $rows
    );
}

/** Origin of one IP (cached; ?refresh=1 re-resolves). */
function digispot_crawl_ip_intel_callback( WP_REST_Request $request ) {
    $origin = ( new Digispot_Ip_Intel() )->lookup( trim( (string) $request->get_param( 'ip' ) ), (bool) $request->get_param( 'refresh' ) );
    if ( null === $origin ) {
        return new WP_Error( 'digispot_invalid_ip', __( 'Enter a valid IPv4 or IPv6 address.', 'digispot-ai' ), array( 'status' => 400 ) );
    }
    return rest_ensure_response( $origin );
}

/**
 * The documented crawler IP ranges: every published list, which bots it
 * verifies, how many prefixes are cached and when they were fetched.
 */
function digispot_crawl_ip_ranges_callback() {
    $ranges = get_option( Digispot_Crawl_Verifier::OPT_RANGES, array() );
    $lists  = isset( $ranges['lists'] ) && is_array( $ranges['lists'] ) ? $ranges['lists'] : array();

    $bots_by_set = array();
    foreach ( digispot_crawler_dictionary() as $c ) {
        $bots_by_set[ $c['verify'] ][] = $c['name'];
    }

    $sources = array();
    foreach ( digispot_ip_range_sources() as $id => $src ) {
        $sources[] = array(
            'id'       => $id,
            'operator' => $src['operator'],
            'label'    => $src['label'],
            'url'      => $src['url'],
            'docs'     => $src['docs'],
            'bots'     => isset( $bots_by_set[ $src['set'] ] ) ? $bots_by_set[ $src['set'] ] : array(),
            'prefixes' => isset( $lists[ $id ] ) ? count( (array) $lists[ $id ] ) : 0,
        );
    }

    // Bots verified another way, so the page documents the whole picture.
    $other = array();
    foreach ( digispot_crawler_dictionary() as $c ) {
        if ( 'dns' === $c['verify'] || 'none' === $c['verify'] || 0 === strpos( $c['verify'], 'asn:' ) ) {
            $other[] = array(
                'name'   => $c['name'],
                'method' => 0 === strpos( $c['verify'], 'asn:' ) ? 'asn' : $c['verify'],
                'asn'    => 0 === strpos( $c['verify'], 'asn:' ) ? (int) substr( $c['verify'], 4 ) : null,
            );
        }
    }

    return rest_ensure_response(
        array(
            'fetched_at' => isset( $ranges['fetched_at'] ) ? $ranges['fetched_at'] : null,
            'sources'    => $sources,
            'other_bots' => $other,
        )
    );
}
