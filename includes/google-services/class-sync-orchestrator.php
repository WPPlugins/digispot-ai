<?php
/**
 * Google Services Sync Orchestrator
 *
 * Manages automated synchronization of GSC, GA4, and GBP metrics
 * using WordPress Cron system
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Google_Sync_Orchestrator {

    /**
     * Days of recent history the daily cron re-fetches. Covers Search
     * Console's 2-3 day reporting lag plus the window in which Google still
     * revises already-published days. Older days never change, so re-fetching
     * them would burn quota for identical rows.
     */
    const DAILY_TAIL_DAYS = 5;

    /** Query grain is wide and only feeds striking distance — keep it short. */
    const QUERY_TAIL_DAYS = 5;

    /** Full history pulled once when a property is first connected. */
    const BACKFILL_DAYS = 90;

    private $gsc_service;
    private $ga4_service;
    private $gbp_service;

    public function __construct() {
        require_once plugin_dir_path(__FILE__) . 'class-gsc-sync-service.php';
        require_once plugin_dir_path(__FILE__) . 'class-ga4-sync-service.php';
        require_once plugin_dir_path(__FILE__) . 'class-gbp-sync-service.php';

        $this->gsc_service = new Digispot_GSC_Sync_Service();
        $this->ga4_service = new Digispot_GA4_Sync_Service();
        $this->gbp_service = new Digispot_GBP_Sync_Service();
    }

    /**
     * Initialize sync orchestrator
     * Called on plugin activation
     */
    public function init() {
        $this->schedule_cron_jobs();
        $this->register_cron_hooks();
    }

    // NOTE: per-load registration of the digispot_sync_* handlers lives in
    // init.php (digispot_google_services_register_sync_hooks), which
    // constructs this class lazily inside the callbacks — instantiating it
    // on every request just to add_action would cost 2 DB queries + 3
    // service objects per page view.

    /**
     * ============================================
     * CRON SCHEDULE REGISTRATION
     * ============================================
     */
    private function schedule_cron_jobs() {
        // Combined TODAY + 7-DAY metrics: Twice daily (every 12 hours)
        // Google data updates infrequently, more frequent syncs are wasteful
        if (!wp_next_scheduled('digispot_sync_today')) {
            wp_schedule_event(time(), 'twicedaily', 'digispot_sync_today');
            Digispot_Logger::debug( 'Digispot: Scheduled twice-daily TODAY + 7-DAY metrics sync' );
        }

        // Keep 7-day sync for backward compatibility (will be merged with today sync)
        if (!wp_next_scheduled('digispot_sync_7day')) {
            wp_schedule_event(time(), 'twicedaily', 'digispot_sync_7day');
            Digispot_Logger::debug( 'Digispot: Scheduled twice-daily 7-DAY window sync' );
        }

        // Raw daily-grain GSC + GA4 sync: every 12 hours
        if (!wp_next_scheduled('digispot_sync_30day')) {
            wp_schedule_event(time() + 300, 'twicedaily', 'digispot_sync_30day');
            Digispot_Logger::debug( 'Digispot: Scheduled 12-hourly raw metrics sync' );
        }

        // Reviews: Weekly on Sunday at 2 AM
        if (!wp_next_scheduled('digispot_sync_reviews')) {
            $next_sunday = strtotime('next sunday 2:00 AM');
            wp_schedule_event($next_sunday, 'weekly', 'digispot_sync_reviews');
            Digispot_Logger::debug( 'Digispot: Scheduled weekly reviews sync' );
        }

        // Daily snapshots: Daily at 2 AM (before 30d recalc)
        if (!wp_next_scheduled('digispot_create_snapshots')) {
            $tomorrow_2am = strtotime('tomorrow 2:00 AM');
            wp_schedule_event($tomorrow_2am, 'daily', 'digispot_create_snapshots');
            Digispot_Logger::debug( 'Digispot: Scheduled daily snapshot creation' );
        }

        // Cleanup: Daily at 4 AM
        if (!wp_next_scheduled('digispot_google_cleanup')) {
            $tomorrow_4am = strtotime('tomorrow 4:00 AM');
            wp_schedule_event($tomorrow_4am, 'daily', 'digispot_google_cleanup');
            Digispot_Logger::debug( 'Digispot: Scheduled daily cleanup' );
        }
    }

    /**
     * Register WordPress action hooks for cron jobs
     */
    private function register_cron_hooks() {
        add_action('digispot_sync_today', array($this, 'run_today_sync'));
        add_action('digispot_sync_7day', array($this, 'run_7day_sync'));
        add_action('digispot_sync_30day', array($this, 'run_daily_sync'));
        add_action('digispot_sync_reviews', array($this, 'run_reviews_sync'));
        add_action('digispot_create_snapshots', array($this, 'create_daily_snapshots'));
        add_action('digispot_google_cleanup', array($this, 'run_cleanup'));

        // Intelligent Sync Manager hooks (for pause/resume and batch processing)
        add_action('digispot_resume_sync', array($this, 'handle_resume_sync'));
        add_action('digispot_process_batch', array($this, 'handle_process_batch'));
    }

    /**
     * ============================================
     * SYNC JOB HANDLERS
     * ============================================
     */

    /**
     * Sync TODAY + 7-DAY metrics (runs every 6 hours)
     * Combined sync reduces API calls and is appropriate for Google's update frequency
     * Duration: ~1-2 minutes for 100 pages
     */
    public function run_today_sync() {
        Digispot_Logger::debug( 'Digispot: Starting TODAY + 7-DAY metrics sync (6-hour cycle)...' );

        $job_id = $this->create_sync_job('full', 'today_and_7d');
        if (!$job_id) {
            Digispot_Logger::info('Digispot: skipped sync; a running job already exists for this service');
            return new WP_Error('sync_in_progress', __('A sync for this service is already running.', 'digispot-ai'));
        }
        $results = [];

        try {
            // GSC: Today + 7-day window with keywords
            $gsc_today = $this->gsc_service->sync_today_metrics();
            $gsc_7day = $this->gsc_service->sync_7day_window();
            $results['gsc'] = ['today' => $gsc_today, '7day' => $gsc_7day];

            if (is_wp_error($gsc_today)) {
                Digispot_Logger::error( 'Digispot GSC TODAY sync failed: ' . $gsc_today->get_error_message() );
            } else {
                Digispot_Logger::info( 'Digispot GSC: Updated ' . ($gsc_today['pages_updated'] ?? 0) . ' pages (today) + ' . ($gsc_7day['pages_updated'] ?? 0) . ' pages (7d)' );
            }

            // GA4: Today + 7-day window with sources
            $ga4_today = $this->ga4_service->sync_today_metrics();
            $ga4_7day = $this->ga4_service->sync_7day_window();
            $results['ga4'] = ['today' => $ga4_today, '7day' => $ga4_7day];

            if (is_wp_error($ga4_today)) {
                Digispot_Logger::error( 'Digispot GA4 TODAY sync failed: ' . $ga4_today->get_error_message() );
            } else {
                Digispot_Logger::info( 'Digispot GA4: Updated ' . ($ga4_today['pages_updated'] ?? 0) . ' pages (today) + ' . ($ga4_7day['pages_updated'] ?? 0) . ' pages (7d)' );
            }

            // GBP: Today + 7-day window
            $gbp_today = $this->gbp_service->sync_today_metrics();
            $gbp_7day = $this->gbp_service->sync_7day_window();
            $results['gbp'] = ['today' => $gbp_today, '7day' => $gbp_7day];

            if (is_wp_error($gbp_today)) {
                Digispot_Logger::error( 'Digispot GBP TODAY sync failed: ' . $gbp_today->get_error_message() );
            } else {
                Digispot_Logger::info( 'Digispot GBP: Updated (today) + ' . ($gbp_7day['pages_updated'] ?? 0) . ' pages (7d)' );
            }

            $this->complete_sync_job($job_id, 'completed');
            Digispot_Logger::info( 'Digispot: TODAY + 7-DAY sync completed successfully (next run in 6 hours)' );

        } catch (Exception $e) {
            $this->complete_sync_job($job_id, 'failed', $e->getMessage());
            Digispot_Logger::error( 'Digispot: TODAY sync failed with exception: ' . $e->getMessage() );
        }

        return $results;
    }

    /**
     * Sync 7-DAY window (runs every 6 hours)
     * Moderate sync: ~2 minutes for 100 pages with keywords
     */
    public function run_7day_sync() {
        Digispot_Logger::debug( 'Digispot: Starting 7-DAY window sync...' );

        $job_id = $this->create_sync_job('full', '7d');
        if (!$job_id) {
            Digispot_Logger::info('Digispot: skipped sync; a running job already exists for this service');
            return new WP_Error('sync_in_progress', __('A sync for this service is already running.', 'digispot-ai'));
        }
        $results = [];

        try {
            // GSC 7-day with keywords
            $gsc_result = $this->gsc_service->sync_7day_window();
            $results['gsc'] = $gsc_result;

            if (is_wp_error($gsc_result)) {
                Digispot_Logger::error( 'Digispot GSC 7D sync failed: ' . $gsc_result->get_error_message() );
            } else {
                Digispot_Logger::info( 'Digispot GSC 7D: Updated ' . ($gsc_result['pages_updated'] ?? 0) . ' pages' );
            }

            // GA4 7-day with traffic sources
            $ga4_result = $this->ga4_service->sync_7day_window();
            $results['ga4'] = $ga4_result;

            if (is_wp_error($ga4_result)) {
                Digispot_Logger::error( 'Digispot GA4 7D sync failed: ' . $ga4_result->get_error_message() );
            } else {
                Digispot_Logger::info( 'Digispot GA4 7D: Updated ' . ($ga4_result['pages_updated'] ?? 0) . ' pages' );
            }

            // GBP 7-day
            $gbp_result = $this->gbp_service->sync_7day_window();
            $results['gbp'] = $gbp_result;

            if (is_wp_error($gbp_result)) {
                Digispot_Logger::error( 'Digispot GBP 7D sync failed: ' . $gbp_result->get_error_message() );
            } else {
                Digispot_Logger::debug( 'Digispot GBP 7D: Synced successfully' );
            }

            $this->complete_sync_job($job_id, 'completed');
            Digispot_Logger::info( 'Digispot: 7-DAY sync completed successfully' );

        } catch (Exception $e) {
            $this->complete_sync_job($job_id, 'failed', $e->getMessage());
            Digispot_Logger::error( 'Digispot: 7-DAY sync failed with exception: ' . $e->getMessage() );
        }

        return $results;
    }

    /**
     * Raw-metrics sync (runs every 12 hours).
     *
     * Replaces the old per-window fan-out (7d + 14d/30d + 90d + country +
     * device + trends = 7+ API calls, whose results could disagree with each
     * other). One dated call per source now backs every window and breakdown.
     *
     * Only the recent tail is re-fetched: rows upsert on their date key, and
     * Search Console both lags 2-3 days and revises recent days, so refetching
     * a short tail keeps the store current at a fraction of the quota. The full
     * history is backfilled once at connect time via sync_all().
     *
     * @param int $tail_days Days of recent history to refresh.
     */
    public function run_daily_sync($tail_days = self::DAILY_TAIL_DAYS) {
        Digispot_Logger::debug( 'Digispot: Starting daily raw-metrics sync...' );

        // 'today_and_7d': a value the window_type ENUM accepts ('daily' isn't,
        // so this, the main recurring sync, never appeared in Sync History).
        $job_id  = $this->create_sync_job('full', 'today_and_7d');
        if (!$job_id) {
            Digispot_Logger::info('Digispot: skipped sync; a running job already exists for this service');
            return new WP_Error('sync_in_progress', __('A sync for this service is already running.', 'digispot-ai'));
        }
        $results = [];

        try {
            $gsc = $this->gsc_service->sync_daily($tail_days);
            $results['gsc_daily'] = $gsc;
            if (is_wp_error($gsc)) {
                Digispot_Logger::error( 'Digispot GSC daily sync failed: ' . $gsc->get_error_message() );
            } else {
                Digispot_Logger::debug( 'Digispot GSC daily: ' . ($gsc['rows_saved'] ?? 0) . ' rows' );
            }

            $ga4 = $this->ga4_service->sync_daily($tail_days);
            $results['ga4_daily'] = $ga4;
            if (is_wp_error($ga4)) {
                Digispot_Logger::error( 'Digispot GA4 daily sync failed: ' . $ga4->get_error_message() );
            } else {
                Digispot_Logger::debug( 'Digispot GA4 daily: ' . ($ga4['rows_saved'] ?? 0) . ' rows' );
            }

            // Channel and city grain (Overview). A failure is logged, never a job failure.
            if (!is_wp_error($ga4)) {
                $dims = $this->ga4_service->sync_dims_daily($tail_days);
                if (is_wp_error($dims)) {
                    Digispot_Logger::error( 'Digispot GA4 dims sync failed: ' . $dims->get_error_message() );
                }
            }

            // Query grain drives striking distance only, and GSC's query data
            // is heavily anonymized past a short window, so keep it narrow.
            $queries = $this->gsc_service->sync_query_daily(self::QUERY_TAIL_DAYS);
            $results['gsc_query_daily'] = $queries;
            if (is_wp_error($queries)) {
                Digispot_Logger::error( 'Digispot GSC query sync failed: ' . $queries->get_error_message() );
            } else {
                Digispot_Logger::debug( 'Digispot GSC queries: ' . ($queries['rows_saved'] ?? 0) . ' rows' );
            }

            // GBP is business-level, not page-level, and unaffected by the
            // daily-grain rewrite.
            $results['gbp'] = $this->calculate_gbp_30day();

            // A Google call that failed (expired access, quota, API error) makes
            // the job "failed" with the reason; a service that simply isn't
            // connected or has no property chosen is not a failure.
            $failures = array();
            foreach (array('gsc_daily' => 'Search Console', 'ga4_daily' => 'Analytics', 'gsc_query_daily' => 'Search Console queries') as $key => $label) {
                $r = $results[$key] ?? null;
                if (is_wp_error($r) && !in_array($r->get_error_code(), array('not_connected', 'no_property'), true)) {
                    $failures[] = $label . ': ' . $r->get_error_message();
                } elseif (is_array($r) && !empty($r['partial'])) {
                    /* translators: %s: which part of the data is missing */
                    $failures[] = $label . ': ' . sprintf(__('only part of the data arrived (%s)', 'digispot-ai'), $r['partial']);
                }
            }
            $this->complete_sync_job($job_id, $failures ? 'failed' : 'completed', $failures ? implode(' · ', $failures) : null);
            Digispot_Logger::info( 'Digispot: daily raw-metrics sync completed' );

        } catch (Exception $e) {
            $this->complete_sync_job($job_id, 'failed', $e->getMessage());
            Digispot_Logger::error( 'Digispot: daily sync failed with exception: ' . $e->getMessage() );
        }

        return $results;
    }

    /**
     * Full GSC sync, fired once via wp_schedule_single_event right after a
     * user selects a GSC property — the real "connect" moment. Runs 7d +
     * 14d/30d + country stats in the background so every widget (queries,
     * pages, devices, countries, trends) has data without waiting for the
     * next staggered cron window (today: 6h, 30d: next 3am).
     *
     * Stops early and reports whatever completed if Google rate-limits us —
     * see Digispot_GSC_Sync_Service::sync_all().
     */
    public function run_full_sync_gsc() {
        Digispot_Logger::debug( 'Digispot: Starting full GSC sync (triggered by property connect)...' );

        $job_id = $this->create_sync_job('gsc', '30d');
        if (!$job_id) {
            Digispot_Logger::info('Digispot: skipped sync; a running job already exists for this service');
            return new WP_Error('sync_in_progress', __('A sync for this service is already running.', 'digispot-ai'));
        }

        try {
            $result = $this->gsc_service->sync_all();

            if (is_wp_error($result)) {
                $error_data = $result->get_error_data();
                $completed = is_array($error_data) ? ($error_data['steps'] ?? []) : [];
                $status = ($result->get_error_code() === 'rate_limited' && !empty($completed)) ? 'completed' : 'failed';
                $this->complete_sync_job($job_id, $status, $result->get_error_message());
                Digispot_Logger::debug( 'Digispot: Full GSC connect-sync ' . $status . ' - ' . $result->get_error_message() );

                if (!empty($completed['7d'])) {
                    require_once plugin_dir_path(__FILE__) . 'class-metrics-cache-manager.php';
                    $cache_manager = new Digispot_Metrics_Cache_Manager();
                    $cache_manager->rebuild_summary_cache('7d', $completed['7d']['site_totals'] ?? null);
                    $cache_manager->refresh_top_pages_cache('7d', 100);
                }

                return $result;
            }

            $steps = $result['steps'] ?? [];
            require_once plugin_dir_path(__FILE__) . 'class-metrics-cache-manager.php';
            $cache_manager = new Digispot_Metrics_Cache_Manager();
            $cache_manager->rebuild_summary_cache('7d', $steps['7d']['site_totals'] ?? null);
            $cache_manager->refresh_top_pages_cache('7d', 100);

            $this->complete_sync_job($job_id, 'completed');
            Digispot_Logger::info( 'Digispot: Full GSC connect-sync completed - steps: ' . implode(', ', array_keys($steps)) );

            return $result;

        } catch (Exception $e) {
            $this->complete_sync_job($job_id, 'failed', $e->getMessage());
            Digispot_Logger::error( 'Digispot: Full GSC connect-sync failed with exception: ' . $e->getMessage() );
            return new WP_Error('sync_exception', $e->getMessage());
        }
    }

    /**
     * Full GA4 sync, fired once via wp_schedule_single_event right after a
     * user selects a GA4 property. Mirrors run_full_sync_gsc().
     */
    public function run_full_sync_ga4() {
        Digispot_Logger::debug( 'Digispot: Starting full GA4 sync (triggered by property connect)...' );

        $job_id = $this->create_sync_job('ga4', '30d');
        if (!$job_id) {
            Digispot_Logger::info('Digispot: skipped sync; a running job already exists for this service');
            return new WP_Error('sync_in_progress', __('A sync for this service is already running.', 'digispot-ai'));
        }

        try {
            $result = $this->ga4_service->sync_all();

            if (is_wp_error($result)) {
                $error_data = $result->get_error_data();
                $completed = is_array($error_data) ? ($error_data['steps'] ?? []) : [];
                $status = ($result->get_error_code() === 'rate_limited' && !empty($completed)) ? 'completed' : 'failed';
                $this->complete_sync_job($job_id, $status, $result->get_error_message());
                Digispot_Logger::debug( 'Digispot: Full GA4 connect-sync ' . $status . ' - ' . $result->get_error_message() );

                if (!empty($completed['7d'])) {
                    require_once plugin_dir_path(__FILE__) . 'class-metrics-cache-manager.php';
                    $cache_manager = new Digispot_Metrics_Cache_Manager();
                    $cache_manager->rebuild_summary_cache('7d');
                }

                return $result;
            }

            require_once plugin_dir_path(__FILE__) . 'class-metrics-cache-manager.php';
            $cache_manager = new Digispot_Metrics_Cache_Manager();
            $cache_manager->rebuild_summary_cache('7d');

            $this->complete_sync_job($job_id, 'completed');
            Digispot_Logger::info( 'Digispot: Full GA4 connect-sync completed - steps: ' . implode(', ', array_keys($result['steps'] ?? [])) );

            return $result;

        } catch (Exception $e) {
            $this->complete_sync_job($job_id, 'failed', $e->getMessage());
            Digispot_Logger::error( 'Digispot: Full GA4 connect-sync failed with exception: ' . $e->getMessage() );
            return new WP_Error('sync_exception', $e->getMessage());
        }
    }

    /**
     * Sync reviews (runs weekly)
     */
    public function run_reviews_sync() {
        Digispot_Logger::debug( 'Digispot: Starting reviews sync...' );

        $job_id = $this->create_sync_job('gbp', '7d');
        if (!$job_id) {
            Digispot_Logger::info('Digispot: skipped sync; a running job already exists for this service');
            return new WP_Error('sync_in_progress', __('A sync for this service is already running.', 'digispot-ai'));
        }

        try {
            $result = $this->gbp_service->sync_reviews();

            if (is_wp_error($result)) {
                Digispot_Logger::error( 'Digispot GBP reviews sync failed: ' . $result->get_error_message() );
                $this->complete_sync_job($job_id, 'failed', $result->get_error_message());
            } else {
                Digispot_Logger::debug( 'Digispot GBP reviews: Synced successfully' );
                $this->complete_sync_job($job_id, 'completed');
            }

            return $result;

        } catch (Exception $e) {
            $this->complete_sync_job($job_id, 'failed', $e->getMessage());
            Digispot_Logger::error( 'Digispot: Reviews sync failed with exception: ' . $e->getMessage() );
        }
    }

    /**
     * ============================================
     * DAILY SNAPSHOT CREATION
     * ============================================
     */
    public function create_daily_snapshots() {
        Digispot_Logger::debug( 'Digispot: Creating daily snapshots...' );

        global $wpdb;
        $metrics_table = $wpdb->prefix . 'digispot_page_metrics';
        $snapshots_table = $wpdb->prefix . 'digispot_metrics_daily';

        // Copy yesterday's metrics to snapshots table
        $yesterday = gmdate('Y-m-d', strtotime('-1 day'));

        $query = "
            INSERT INTO $snapshots_table
            (page_metric_id, metric_date, clicks, impressions, position, sessions, users, pageviews, gbp_views, gbp_actions)
            SELECT
                id,
                %s,
                gsc_clicks_today,
                gsc_impressions_today,
                ROUND(gsc_position_7d * 100),
                ga4_sessions_today,
                ga4_users_today,
                0,
                gbp_views_today,
                gbp_actions_today
            FROM $metrics_table
            WHERE synced_today_at >= DATE_SUB(NOW(), INTERVAL 25 HOURS)
            ON DUPLICATE KEY UPDATE
                clicks = VALUES(clicks),
                impressions = VALUES(impressions),
                sessions = VALUES(sessions),
                users = VALUES(users)
        ";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
        $result = $wpdb->query($wpdb->prepare($query, $yesterday));

        Digispot_Logger::info( "Digispot: Created $result daily snapshots for $yesterday" );

        // Reset TODAY metrics to 0 (start fresh for new day)
        $wpdb->query("
            UPDATE $metrics_table
            SET gsc_clicks_today = 0,
                gsc_impressions_today = 0,
                ga4_users_today = 0,
                ga4_sessions_today = 0,
                gbp_views_today = 0,
                gbp_actions_today = 0
            WHERE synced_today_at IS NOT NULL
        ");

        Digispot_Logger::debug( 'Digispot: Reset TODAY counters to 0 for new day' );

        return $result;
    }

    /**
     * ============================================
     * HELPER METHODS
     * ============================================
     */

    /**
     * Calculate GBP 30-day metrics from snapshots
     */
    private function calculate_gbp_30day() {
        global $wpdb;
        $metrics_table = $wpdb->prefix . 'digispot_page_metrics';
        $snapshots_table = $wpdb->prefix . 'digispot_metrics_daily';

        // Sum last 30 days from snapshots
        $wpdb->query("
            UPDATE $metrics_table AS m
            INNER JOIN (
                SELECT
                    page_metric_id,
                    SUM(gbp_views) AS views_30d,
                    SUM(gbp_actions) AS actions_30d
                FROM $snapshots_table
                WHERE metric_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
                GROUP BY page_metric_id
            ) AS s ON m.id = s.page_metric_id
            SET
                m.gbp_views_30d = s.views_30d,
                m.gbp_actions_30d = s.actions_30d,
                m.synced_30d_at = NOW()
        ");

        return ['status' => 'success', 'calculated_from_snapshots' => true];
    }

    /**
     * Create sync job tracking record
     */
    private function create_sync_job($job_type, $window_type) {
        require_once plugin_dir_path(__FILE__) . 'class-intelligent-sync-manager.php';
        // One running row per service. Returns 0 if one already exists.
        return Digispot_Intelligent_Sync_Manager::claim_running_job($job_type, $window_type);
    }

    /**
     * Complete sync job
     */
    private function complete_sync_job($job_id, $status, $error_message = null) {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_sync_jobs';

        $wpdb->update(
            $table,
            [
                'status' => $status,
                'completed_at' => current_time('mysql'),
                'error_message' => $error_message
            ],
            ['id' => $job_id],
            ['%s', '%s', '%s'],
            ['%d']
        );
    }

    /**
     * Run cleanup
     */
    public function run_cleanup() {
        require_once plugin_dir_path(__FILE__) . 'class-database-installer.php';
        $db = new Digispot_Google_Services_Database();
        return $db->cleanup();
    }

    /**
     * ============================================
     * MANUAL SYNC TRIGGERS (for admin UI)
     * ============================================
     */

    /**
     * Force sync specific page (on-demand from edit screen)
     */
    public function sync_single_page($post_id_or_url, $window = '7d') {
        Digispot_Logger::debug( "Digispot: Manual sync requested for: $post_id_or_url ($window)" );

        $results = [];

        try {
            if (is_numeric($post_id_or_url)) {
                $url = get_permalink($post_id_or_url);
            } else {
                $url = $post_id_or_url;
            }

            // GSC single page
            $gsc_result = $this->gsc_service->sync_single_page($url, $window === '7d' ? 7 : 30);
            $results['gsc'] = $gsc_result;

            // GA4 single page would need similar method (to be implemented)

            return [
                'status' => 'success',
                'url' => $url,
                'results' => $results
            ];

        } catch (Exception $e) {
            Digispot_Logger::error( 'Digispot: Single page sync failed: ' . $e->getMessage() );
            return new WP_Error('sync_failed', $e->getMessage());
        }
    }

    /**
     * Get sync status for admin dashboard
     */
    public function get_sync_status() {
        global $wpdb;
        $jobs_table = $wpdb->prefix . 'digispot_sync_jobs';

        // Check if table exists
        $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$jobs_table'") === $jobs_table;

        $recent_jobs = [];
        if ($table_exists) {
            $recent_jobs = $wpdb->get_results(
                "SELECT * FROM $jobs_table
                 ORDER BY created_at DESC
                 LIMIT 10",
                ARRAY_A
            );

            // Handle query errors
            if ($wpdb->last_error) {
                Digispot_Logger::error( 'Digispot: Error fetching sync jobs - ' . $wpdb->last_error );
                $recent_jobs = [];
            }
        }

        $next_runs = [
            'today' => wp_next_scheduled('digispot_sync_today'),
            '7day' => wp_next_scheduled('digispot_sync_7day'),
            '30day' => wp_next_scheduled('digispot_sync_30day'),
            'reviews' => wp_next_scheduled('digispot_sync_reviews')
        ];

        return [
            'recent_jobs' => $recent_jobs ?: [],
            'next_scheduled' => $next_runs,
            'timezone' => wp_timezone_string()
        ];
    }

    /**
     * ============================================
     * INTELLIGENT SYNC MANAGER HANDLERS
     * ============================================
     */

    /**
     * Handle resume sync hook (called after 15-minute rate limit cooldown)
     */
    public function handle_resume_sync($job_id) {
        Digispot_Logger::debug( "Digispot Orchestrator: Resuming sync job $job_id" );

        require_once plugin_dir_path(__FILE__) . 'class-intelligent-sync-manager.php';

        // Load the manager with null service (will be loaded from job record)
        $manager = new Digispot_Intelligent_Sync_Manager(null);

        // Resume the job
        $result = $manager->resume_job($job_id);

        if (is_wp_error($result)) {
            Digispot_Logger::error( "Digispot Orchestrator: Failed to resume job $job_id - " . $result->get_error_message() );
        }
    }

    /**
     * Handle process batch hook (called to process next chunk)
     */
    public function handle_process_batch($job_id) {
        Digispot_Logger::debug( "Digispot Orchestrator: Processing next batch for job $job_id" );

        global $wpdb;
        $jobs_table = $wpdb->prefix . 'digispot_sync_jobs';

        // Get job details to load correct service
        $job = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM $jobs_table WHERE id = %d", $job_id),
            ARRAY_A
        );

        if (!$job) {
            Digispot_Logger::info( "Digispot Orchestrator: Job $job_id not found" );
            return;
        }

        // Load appropriate sync service
        $service_type = $job['job_type'];
        $sync_service = null;

        switch ($service_type) {
            case 'gsc':
                require_once plugin_dir_path(__FILE__) . 'class-gsc-sync-service.php';
                $sync_service = new Digispot_GSC_Sync_Service();
                break;
            case 'ga4':
                require_once plugin_dir_path(__FILE__) . 'class-ga4-sync-service.php';
                $sync_service = new Digispot_GA4_Sync_Service();
                break;
            case 'gbp':
                require_once plugin_dir_path(__FILE__) . 'class-gbp-sync-service.php';
                $sync_service = new Digispot_GBP_Sync_Service();
                break;
        }

        if (!$sync_service) {
            Digispot_Logger::debug( "Digispot Orchestrator: Unknown service type '$service_type' for job $job_id" );
            return;
        }

        // Create manager and process batch
        require_once plugin_dir_path(__FILE__) . 'class-intelligent-sync-manager.php';
        $manager = new Digispot_Intelligent_Sync_Manager($sync_service);

        $result = $manager->process_batch($job_id);

        if (is_wp_error($result)) {
            Digispot_Logger::error( "Digispot Orchestrator: Failed to process batch for job $job_id - " . $result->get_error_message() );
        }
    }

    /**
     * Deactivation - clear all scheduled jobs
     */
    public function deactivate() {
        wp_clear_scheduled_hook('digispot_sync_today');
        wp_clear_scheduled_hook('digispot_sync_7day');
        wp_clear_scheduled_hook('digispot_sync_30day');
        wp_clear_scheduled_hook('digispot_sync_reviews');
        wp_clear_scheduled_hook('digispot_create_snapshots');
        wp_clear_scheduled_hook('digispot_google_cleanup');

        Digispot_Logger::debug( 'Digispot: All scheduled sync jobs cleared' );
    }
}
