<?php
/**
 * Google Services Module Initialization
 *
 * Bootstraps the Google Services module - a built-in feature of Digispot AI plugin
 * that integrates with Google Search Console, Analytics 4, and Business Profile.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services
 */

if (!defined('ABSPATH')) {
    exit;
}

// Load all service classes
require_once plugin_dir_path(__FILE__) . 'queries/class-google-window.php';
require_once plugin_dir_path(__FILE__) . 'class-google-api-client.php';
require_once plugin_dir_path(__FILE__) . 'class-database-installer.php';
require_once plugin_dir_path(__FILE__) . 'class-sync-orchestrator.php';
require_once plugin_dir_path(__FILE__) . 'class-sync-housekeeping.php';
require_once plugin_dir_path(__FILE__) . 'class-rest-api.php';
require_once plugin_dir_path(__FILE__) . 'class-gsc-index-inspector.php';
require_once plugin_dir_path(__FILE__) . 'class-google-incidents.php';
require_once plugin_dir_path(__FILE__) . 'class-dashboard-widgets.php';
require_once plugin_dir_path(__FILE__) . 'class-page-performance-card.php';

/**
 * Register custom cron schedules
 */
function digispot_google_services_cron_schedules($schedules)
{
    $schedules['digispot_5min'] = [
        'interval' => 300,
        // Translate only once translations may load (schedules can be read early).
        'display' => did_action('after_setup_theme') ? __('Every 5 Minutes (Digispot Housekeeping)', 'digispot-ai') : 'Every 5 Minutes (Digispot Housekeeping)'
    ];
    return $schedules;
}
if (digispot_module_enabled('google_services')) {
    add_filter('cron_schedules', 'digispot_google_services_cron_schedules');
}

/**
 * Initialize Google Services module on plugin activation
 */
function digispot_google_services_activate()
{
    Digispot_Logger::debug( 'Digispot: Activating Google Services module...' );

    // Install database tables
    $db = new Digispot_Google_Services_Database();
    $db->install();

    // Initialize sync orchestrator
    $orchestrator = new Digispot_Google_Sync_Orchestrator();
    $orchestrator->init();

    // Initialize housekeeping
    $housekeeping = new Digispot_Sync_Housekeeping();
    $housekeeping->register_housekeeping();

    // Google Search status is public: fetch it right away so a fresh install
    // shows it within a minute, then hourly via digispot_google_services_ensure_schedules().
    if (!wp_next_scheduled(Digispot_Google_Incidents::CRON_HOOK)) {
        wp_schedule_single_event(time() + 30, Digispot_Google_Incidents::CRON_HOOK);
    }

    Digispot_Logger::debug( 'Digispot: Google Services module activated successfully' );
}

/**
 * Deactivate Google Services module
 */
function digispot_google_services_deactivate()
{
    Digispot_Logger::debug( 'Digispot: Deactivating Google Services module...' );

    // Clear all scheduled cron jobs
    $orchestrator = new Digispot_Google_Sync_Orchestrator();
    $orchestrator->deactivate();

    // Clear housekeeping cron
    $housekeeping = new Digispot_Sync_Housekeeping();
    $housekeeping->unregister_housekeeping();

    // URL-inspection cron (re-scheduled on the next admin load after reactivation)
    wp_clear_scheduled_hook('digispot_index_inspect');
    wp_clear_scheduled_hook(Digispot_Google_Incidents::CRON_HOOK);

    Digispot_Logger::debug( 'Digispot: Google Services module deactivated (database preserved)' );
}

/**
 * Register REST API routes
 */
function digispot_google_services_register_rest_routes()
{
    $api = new Digispot_Google_Services_REST_API();
    $api->register_routes();
}
add_action('rest_api_init', 'digispot_google_services_register_rest_routes');

/**
 * Add admin menu item
 * NOTE: This is now handled by the main Digispot_AI class which adds all submenu items
 * Keeping this commented out to avoid duplicate menu items
 */
// function digispot_google_services_admin_menu() {
//     add_submenu_page(
//         'digispot-ai',
//         'Google Services',
//         'Google Services',
//         'manage_options',
//         'digispot-ai-google-services',
//         'digispot_google_services_admin_page'
//     );
// }
// add_action('admin_menu', 'digispot_google_services_admin_menu');

/**
 * Check whether a Google service is connected and ready.
 *
 * @param string|null $service 'gsc' or 'analytics' (null to reset cache)
 * @param bool $reset Whether to clear the cached status
 * @return bool
 */
function digispot_google_service_is_connected($service, $reset = false)
{
    static $status_cache = [];
    if ($reset) {
        $status_cache = [];
        return false;
    }
    if (isset($status_cache[$service])) {
        return $status_cache[$service];
    }

    if (!function_exists('digispot_init_google_oauth')) {
        $status_cache[$service] = false;
        return false;
    }

    $oauth = digispot_init_google_oauth();
    if (!is_object($oauth) || !method_exists($oauth, 'get_connection_status')) {
        $status_cache[$service] = false;
        return false;
    }

    $status = $oauth->get_connection_status($service);
    if (empty($status) || !is_array($status)) {
        $status_cache[$service] = false;
        return false;
    }

    if (!empty($status['needs_reconnect'])) {
        $status_cache[$service] = false;
        return false;
    }

    $property = isset($status['selected_property']) ? trim((string) $status['selected_property']) : '';
    if ($property === '') {
        $status_cache[$service] = false;
        return false;
    }

    if ('analytics' === $service && strpos($property, 'properties/') !== 0) {
        $status_cache[$service] = false;
        return false;
    }

    $status_cache[$service] = true;
    return true;
}

/**
 * Check whether Google Search Console is connected
 *
 * @return bool
 */
function digispot_google_services_is_gsc_connected()
{
    return digispot_google_service_is_connected('gsc');
}

/**
 * Check whether Google Analytics 4 is connected
 *
 * @return bool
 */
function digispot_google_services_is_ga4_connected()
{
    return digispot_google_service_is_connected('analytics');
}

/**
 * Reset the Google services connection status cache
 */
function digispot_google_services_reset_connection_cache()
{
    digispot_google_service_is_connected(null, true);
}

if (digispot_module_enabled('google_services')) {
    add_action('wp_dashboard_setup', 'digispot_google_services_register_dashboard_widgets');
    add_action('add_meta_boxes', 'digispot_google_services_add_meta_box');
    add_action('init', 'digispot_google_services_check_db_version', 5);
    add_action('init', 'digispot_google_services_init_housekeeping');
    add_action('init', 'digispot_google_services_register_sync_hooks');
    add_action('init', 'digispot_google_services_ensure_schedules', 20);
    add_action(Digispot_Google_Incidents::CRON_HOOK, array('Digispot_Google_Incidents', 'sync'));
    // A new audit score changes the pages report's score column.
    add_action('digispot_seo_analysis_complete', 'digispot_google_services_flush_pages_report');
}

function digispot_google_services_flush_pages_report()
{
    foreach (Digispot_Google_Window::keys() as $window) {
        delete_transient('digispot_pages_perf_' . $window);
    }
}

/**
 * Register dashboard widgets
 */
function digispot_google_services_register_dashboard_widgets()
{
    $widgets = new Digispot_Google_Dashboard_Widgets();
    $widgets->register_widgets();
}

/**
 * Add enhanced meta box to post edit screen
 */
function digispot_google_services_add_meta_box()
{
    // Skip if neither Google service is connected
    if (!digispot_google_services_is_gsc_connected() && !digispot_google_services_is_ga4_connected()) {
        return;
    }

    // Skip when Gutenberg is active — performance data is accessible from the
    // SPA Performance page and the bottom metabox hides the content editor.
    global $post;
    if ( $post && function_exists( 'use_block_editor_for_post' ) && use_block_editor_for_post( $post ) ) {
        return;
    }

    add_meta_box(
        'digispot-google-metrics',
        '📊 Google Performance Metrics',
        'digispot_google_services_render_meta_box',
        ['post', 'page'],
        'normal',
        'high'
    );
}

/**
 * Render enhanced performance card in meta box
 */
function digispot_google_services_render_meta_box($post)
{
    $performance_card = new Digispot_Page_Performance_Card();
    $performance_card->render_performance_card($post->ID, '7d');
}

/**
 * Check database version and upgrade if needed
 */
function digispot_google_services_check_db_version()
{
    $current_version = get_option('digispot_google_services_db_version', '0.0.0');
    $required_version = Digispot_Google_Services_Database::DB_VERSION;

    if (version_compare($current_version, $required_version, '<')) {
        Digispot_Logger::debug( "Digispot: Database upgrade needed ($current_version -> $required_version)" );
        $db = new Digispot_Google_Services_Database();
        $db->install();
    }
}

/**
 * Initialize housekeeping on every page load (ensure it's registered)
 */
function digispot_google_services_init_housekeeping()
{
    $housekeeping = new Digispot_Sync_Housekeeping();
    $housekeeping->register_housekeeping();
}

/**
 * Attach the recurring-sync cron handlers on every page load. The scheduled
 * digispot_sync_* events persist in the DB, but their add_action handlers
 * were previously only registered on activation — so WP-Cron fired the
 * events with no listener and automatic GSC/GA4/GBP syncs never ran.
 *
 * The orchestrator is constructed LAZILY inside each callback: its
 * constructor builds the GSC/GA4/GBP services (2 uncached DB queries +
 * OAuth objects), which must not run on every frontend request just to
 * register listeners for events that fire at most a few times a day.
 */
function digispot_google_services_register_sync_hooks()
{
    $handlers = array(
        'digispot_sync_today'       => 'run_today_sync',
        'digispot_sync_7day'        => 'run_7day_sync',
        // Now the raw daily-grain sync: one dated call per source backs every
        // duration window, replacing the old per-window fan-out.
        'digispot_sync_30day'       => 'run_daily_sync',
        'digispot_sync_reviews'     => 'run_reviews_sync',
        'digispot_create_snapshots' => 'create_daily_snapshots',
        'digispot_google_cleanup'   => 'run_cleanup',
        'digispot_resume_sync'      => 'handle_resume_sync',
        'digispot_process_batch'    => 'handle_process_batch',
        // Fired once, immediately, when a user selects a GSC/GA4 property —
        // syncs everything (queries, pages, devices, countries, trends) right
        // away instead of waiting for the next staggered cron window.
        'digispot_full_sync_gsc'    => 'run_full_sync_gsc',
        'digispot_full_sync_ga4'    => 'run_full_sync_ga4',
    );

    foreach ($handlers as $hook => $method) {
        add_action($hook, function (...$args) use ($method) {
            $orchestrator = new Digispot_Google_Sync_Orchestrator();
            return $orchestrator->{$method}(...$args);
        });
    }
}

// Log initialization — activation/deactivation messages are logged in their hooks.

/**
 * Keep recurring Google jobs present with the intended recurrence. Activation
 * never runs on a WordPress.org update, so schedule changes land here. Runs on
 * admin and cron requests only; the cron option is autoloaded, so it's cheap.
 */
function digispot_google_services_ensure_schedules()
{
    if (!is_admin() && !wp_doing_cron()) {
        return;
    }
    // Raw GSC + GA4 daily grain: every 12 hours (was once a day at 3 AM).
    if (wp_get_schedule('digispot_sync_30day') !== 'twicedaily') {
        wp_clear_scheduled_hook('digispot_sync_30day');
        wp_schedule_event(time() + 300, 'twicedaily', 'digispot_sync_30day');
    }
    // Google Search status feed: hourly (replaces the one-off activation run).
    if (!wp_get_schedule(Digispot_Google_Incidents::CRON_HOOK)) {
        wp_clear_scheduled_hook(Digispot_Google_Incidents::CRON_HOOK);
        wp_schedule_event(time() + 60, 'hourly', Digispot_Google_Incidents::CRON_HOOK);
    }
}
