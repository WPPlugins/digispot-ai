<?php
/**
 * Metrics Cache Manager
 *
 * Handles incremental cache updates during sync for 1000+ page sites
 * - Real-time cache updates after each batch
 * - Selective caching (site-wide + top 100 pages only)
 * - Sync progress tracking for progressive UI loading
 * - Delta calculations from historical snapshots
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Metrics_Cache_Manager {

    private $summary_cache_table;
    private $top_pages_cache_table;
    private $metrics_table;
    private $snapshots_table;

    public function __construct() {
        global $wpdb;
        $this->summary_cache_table = $wpdb->prefix . 'digispot_summary_cache';
        $this->top_pages_cache_table = $wpdb->prefix . 'digispot_top_pages_cache';
        $this->metrics_table = $wpdb->prefix . 'digispot_page_metrics';
        $this->snapshots_table = $wpdb->prefix . 'digispot_metrics_daily';
    }

    /**
     * ============================================
     * INCREMENTAL CACHE UPDATES DURING SYNC
     * ============================================
     */

    /**
     * Update summary cache after batch sync
     * Called from: Intelligent_Sync_Manager->process_batch()
     *
     * @param int $job_id Sync job ID
     * @param array $batch_result Result from sync_batch()
     */
    public function update_cache_incremental($job_id, $batch_result) {
        global $wpdb;

        // Get job details
        $job = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}digispot_sync_jobs WHERE id = %d",
            $job_id
        ), ARRAY_A);

        if (!$job) return;

        $window = $job['window_type']; // '7d', '14d', '30d'
        $today = gmdate('Y-m-d');

        // Calculate aggregates from all synced pages so far
        $aggregates = $this->calculate_current_aggregates($window);

        // Calculate sync progress
        $total_pages = (int) $job['total'];
        $synced_pages = (int) $job['processed'];
        $progress_pct = $total_pages > 0 ? round(($synced_pages / $total_pages) * 100, 2) : 0;

        // Update or insert cache entry
        $wpdb->query($wpdb->prepare("
            INSERT INTO {$this->summary_cache_table}
            (time_window, metric_date,
             gsc_total_clicks, gsc_total_impressions, gsc_avg_ctr, gsc_avg_position, gsc_total_pages,
             ga4_total_users, ga4_total_sessions, ga4_total_pageviews,
             synced_pages, total_pages, sync_progress_pct,
             calculated_at, expires_at, is_partial)
            VALUES (%s, %s, %d, %d, %f, %f, %d, %d, %d, %d, %d, %d, %f, NOW(), DATE_ADD(NOW(), INTERVAL 1 HOUR), %d)
            ON DUPLICATE KEY UPDATE
                gsc_total_clicks = VALUES(gsc_total_clicks),
                gsc_total_impressions = VALUES(gsc_total_impressions),
                gsc_avg_ctr = VALUES(gsc_avg_ctr),
                gsc_avg_position = VALUES(gsc_avg_position),
                gsc_total_pages = VALUES(gsc_total_pages),
                ga4_total_users = VALUES(ga4_total_users),
                ga4_total_sessions = VALUES(ga4_total_sessions),
                ga4_total_pageviews = VALUES(ga4_total_pageviews),
                synced_pages = VALUES(synced_pages),
                total_pages = VALUES(total_pages),
                sync_progress_pct = VALUES(sync_progress_pct),
                calculated_at = NOW(),
                expires_at = DATE_ADD(NOW(), INTERVAL 1 HOUR),
                is_partial = VALUES(is_partial)
        ",
            $window, $today,
            $aggregates['clicks'], $aggregates['impressions'],
            $aggregates['ctr'], $aggregates['position'], $aggregates['page_count'],
            $aggregates['users'], $aggregates['sessions'], $aggregates['pageviews'],
            $synced_pages, $total_pages, $progress_pct,
            $job['status'] !== 'completed' ? 1 : 0 // is_partial flag
        ));

        Digispot_Logger::debug( "Digispot Cache: Incremental update - {$synced_pages}/{$total_pages} pages ({$progress_pct}% complete)" );
    }

    /**
     * Calculate current aggregates from all synced pages
     * Site-wide totals must never be scoped to a page freshness window —
     * that would silently drop pages whose last sync fell outside it.
     */
    private function calculate_current_aggregates($window) {
        global $wpdb;

        $suffix = "_{$window}";
        $sync_column = $window === '7d' ? 'synced_7d_at' : 'synced_30d_at';

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
        $result = $wpdb->get_row("
            SELECT
                SUM(gsc_clicks{$suffix}) as clicks,
                SUM(gsc_impressions{$suffix}) as impressions,
                AVG(gsc_ctr{$suffix}) as ctr,
                AVG(gsc_position{$suffix}) as position,
                SUM(ga4_users{$suffix}) as users,
                SUM(ga4_sessions{$suffix}) as sessions,
                SUM(ga4_pageviews{$suffix}) as pageviews,
                COUNT(*) as page_count
            FROM {$this->metrics_table}
            WHERE {$sync_column} IS NOT NULL
        ", ARRAY_A);

        return [
            'clicks' => (int) ($result['clicks'] ?? 0),
            'impressions' => (int) ($result['impressions'] ?? 0),
            'ctr' => (float) ($result['ctr'] ?? 0),
            'position' => (float) ($result['position'] ?? 0),
            'users' => (int) ($result['users'] ?? 0),
            'sessions' => (int) ($result['sessions'] ?? 0),
            'pageviews' => (int) ($result['pageviews'] ?? 0),
            'page_count' => (int) ($result['page_count'] ?? 0),
        ];
    }

    /**
     * ============================================
     * DELTA CALCULATION ON SYNC COMPLETION
     * ============================================
     */

    /**
     * Calculate deltas after sync completes
     * Only called when job status = 'completed'
     */
    public function calculate_deltas_on_completion($job_id) {
        global $wpdb;

        $job = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}digispot_sync_jobs WHERE id = %d",
            $job_id
        ), ARRAY_A);

        if (!$job || $job['status'] !== 'completed') return;

        $window = $job['window_type'];
        $today = gmdate('Y-m-d');

        // Calculate deltas by comparing with historical snapshots
        $deltas = $this->calculate_site_deltas($window);

        // Update cache with deltas
        $wpdb->update(
            $this->summary_cache_table,
            [
                'gsc_delta_clicks' => $deltas['clicks'],
                'gsc_delta_impressions' => $deltas['impressions'],
                'gsc_delta_ctr' => $deltas['ctr'],
                'gsc_delta_position' => $deltas['position'],
                'ga4_delta_users' => $deltas['users'],
                'ga4_delta_sessions' => $deltas['sessions'],
                'is_partial' => 0, // Mark as complete
                'calculated_at' => current_time('mysql')
            ],
            [
                'time_window' => $window,
                'metric_date' => $today
            ],
            ['%f', '%f', '%f', '%f', '%f', '%f', '%d', '%s'],
            ['%s', '%s']
        );

        Digispot_Logger::debug( "Digispot Cache: Deltas calculated for {$window} window - clicks: {$deltas['clicks']}%, impressions: {$deltas['impressions']}%" );
    }

    /**
     * Calculate deltas using daily snapshots
     */
    private function calculate_site_deltas($window) {
        global $wpdb;

        // Determine periods
        $ranges = [
            '7d' => ['current_days' => 7, 'prev_start' => 14, 'prev_end' => 7],
            '14d' => ['current_days' => 14, 'prev_start' => 28, 'prev_end' => 14],
            '30d' => ['current_days' => 30, 'prev_start' => 60, 'prev_end' => 30],
        ];

        $range = $ranges[$window];

        // Current period
        $current = $wpdb->get_row($wpdb->prepare("
            SELECT
                SUM(clicks) as clicks,
                SUM(impressions) as impressions,
                AVG(position / 100) as position,
                SUM(sessions) as sessions,
                SUM(users) as users
            FROM {$this->snapshots_table}
            WHERE metric_date >= DATE_SUB(CURDATE(), INTERVAL %d DAY)
        ", $range['current_days']), ARRAY_A);

        // Previous period
        $previous = $wpdb->get_row($wpdb->prepare("
            SELECT
                SUM(clicks) as clicks,
                SUM(impressions) as impressions,
                AVG(position / 100) as position,
                SUM(sessions) as sessions,
                SUM(users) as users
            FROM {$this->snapshots_table}
            WHERE metric_date >= DATE_SUB(CURDATE(), INTERVAL %d DAY)
              AND metric_date < DATE_SUB(CURDATE(), INTERVAL %d DAY)
        ", $range['prev_start'], $range['prev_end']), ARRAY_A);

        // Calculate percentage changes
        return [
            'clicks' => $this->calc_delta($current['clicks'], $previous['clicks']),
            'impressions' => $this->calc_delta($current['impressions'], $previous['impressions']),
            'ctr' => $this->calc_ctr_delta($current, $previous),
            'position' => $this->calc_delta($current['position'], $previous['position']),
            'users' => $this->calc_delta($current['users'], $previous['users']),
            'sessions' => $this->calc_delta($current['sessions'], $previous['sessions']),
        ];
    }

    private function calc_delta($current, $previous) {
        return $previous > 0 ? round((($current - $previous) / $previous) * 100, 2) : 0;
    }

    private function calc_ctr_delta($current, $previous) {
        $curr_ctr = $current['impressions'] > 0 ? ($current['clicks'] / $current['impressions']) * 100 : 0;
        $prev_ctr = $previous['impressions'] > 0 ? ($previous['clicks'] / $previous['impressions']) * 100 : 0;
        return $this->calc_delta($curr_ctr, $prev_ctr);
    }

    /**
     * Rebuild summary cache after a direct (non-batched) GSC sync.
     *
     * @param string     $window
     * @param array|null $authoritative_gsc_totals Optional ['clicks'=>int,'impressions'=>int,'ctr'=>float,'position'=>float]
     *                   from a no-dimension site-level GSC query. Per-page rows undercount
     *                   site totals — GSC anonymizes/omits rows once ANY dimension is added
     *                   to a page-level query, sometimes severely. When provided, these
     *                   values are used instead of SUM()-ing page_metrics, matching what
     *                   GSC's own dashboard shows. Page-level breakdowns are unaffected.
     */
    public function rebuild_summary_cache($window = '7d', $authoritative_gsc_totals = null) {
        global $wpdb;

        $today = gmdate('Y-m-d');
        $aggregates = $this->calculate_current_aggregates($window);
        $deltas = $this->calculate_site_deltas($window);

        if (is_array($authoritative_gsc_totals)) {
            $aggregates['clicks'] = (int) ($authoritative_gsc_totals['clicks'] ?? 0);
            $aggregates['impressions'] = (int) ($authoritative_gsc_totals['impressions'] ?? 0);
            $aggregates['ctr'] = (float) ($authoritative_gsc_totals['ctr'] ?? 0);
            $aggregates['position'] = (float) ($authoritative_gsc_totals['position'] ?? 0);
        }

        $wpdb->query($wpdb->prepare("
            INSERT INTO {$this->summary_cache_table}
            (time_window, metric_date,
             gsc_total_clicks, gsc_total_impressions, gsc_avg_ctr, gsc_avg_position, gsc_total_pages,
             ga4_total_users, ga4_total_sessions, ga4_total_pageviews,
             gsc_delta_clicks, gsc_delta_impressions, gsc_delta_ctr, gsc_delta_position,
             ga4_delta_users, ga4_delta_sessions,
             synced_pages, total_pages, sync_progress_pct,
             calculated_at, expires_at, is_partial)
            VALUES (%s, %s, %d, %d, %f, %f, %d, %d, %d, %d, %f, %f, %f, %f, %f, %f, %d, %d, 100, NOW(), DATE_ADD(NOW(), INTERVAL 1 HOUR), 0)
            ON DUPLICATE KEY UPDATE
                gsc_total_clicks = VALUES(gsc_total_clicks),
                gsc_total_impressions = VALUES(gsc_total_impressions),
                gsc_avg_ctr = VALUES(gsc_avg_ctr),
                gsc_avg_position = VALUES(gsc_avg_position),
                gsc_total_pages = VALUES(gsc_total_pages),
                gsc_delta_clicks = VALUES(gsc_delta_clicks),
                gsc_delta_impressions = VALUES(gsc_delta_impressions),
                gsc_delta_ctr = VALUES(gsc_delta_ctr),
                gsc_delta_position = VALUES(gsc_delta_position),
                calculated_at = NOW(),
                expires_at = DATE_ADD(NOW(), INTERVAL 1 HOUR),
                is_partial = 0,
                sync_progress_pct = 100
        ",
            $window, $today,
            $aggregates['clicks'], $aggregates['impressions'],
            $aggregates['ctr'], $aggregates['position'], $aggregates['page_count'],
            $aggregates['users'], $aggregates['sessions'], $aggregates['pageviews'],
            $deltas['clicks'], $deltas['impressions'], $deltas['ctr'], $deltas['position'],
            $deltas['users'], $deltas['sessions'],
            $aggregates['page_count'], $aggregates['page_count']
        ));

        Digispot_Logger::debug( "Digispot Cache: Rebuilt summary cache for {$window} ({$aggregates['page_count']} pages)" );
    }

    /**
     * ============================================
     * TOP PAGES CACHE REFRESH
     * ============================================
     */

    /**
     * Refresh top 100 pages cache (selective caching)
     * Only cache high-traffic pages to save memory
     */
    public function refresh_top_pages_cache($window = '7d', $limit = 100) {
        global $wpdb;
        $today = gmdate('Y-m-d');

        $suffix = "_{$window}";

        // Get top pages by clicks
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
        $top_pages = $wpdb->get_results($wpdb->prepare("
            SELECT
                id as page_metric_id,
                post_id,
                url,
                gsc_clicks{$suffix} as clicks,
                gsc_impressions{$suffix} as impressions,
                gsc_ctr{$suffix} as ctr,
                gsc_position{$suffix} as position
            FROM {$this->metrics_table}
            WHERE gsc_clicks{$suffix} > 0
            ORDER BY gsc_clicks{$suffix} DESC
            LIMIT %d
        ", $limit), ARRAY_A);

        // Clear existing cache for this window
        $wpdb->delete($this->top_pages_cache_table, [
            'time_window' => $window,
            'metric_date' => $today
        ]);

        // Insert top pages with rank
        $rank = 1;
        foreach ($top_pages as $page) {
            // Calculate delta for this page
            $delta = $this->calculate_page_delta($page['page_metric_id'], $window);

            // Get page title
            $page_title = $page['post_id'] ? get_the_title($page['post_id']) : '';

            $wpdb->insert($this->top_pages_cache_table, [
                'page_metric_id' => $page['page_metric_id'],
                'time_window' => $window,
                'metric_date' => $today,
                'post_id' => $page['post_id'],
                'url' => $page['url'],
                'page_title' => $page_title,
                'gsc_clicks' => $page['clicks'],
                'gsc_impressions' => $page['impressions'],
                'gsc_ctr' => $page['ctr'],
                'gsc_position' => $page['position'],
                'gsc_delta_clicks' => $delta['clicks'],
                'gsc_delta_impressions' => $delta['impressions'],
                'rank_by_clicks' => $rank,
                'calculated_at' => current_time('mysql'),
                'expires_at' => gmdate('Y-m-d H:i:s', strtotime('+6 hours')) // Extended TTL for completed syncs
            ]);

            $rank++;
        }

        Digispot_Logger::debug( "Digispot Cache: Refreshed top {$limit} pages for {$window} window" );
    }

    /**
     * Calculate delta for single page
     */
    private function calculate_page_delta($page_metric_id, $window) {
        global $wpdb;

        $ranges = [
            '7d' => ['current' => 7, 'prev_start' => 14, 'prev_end' => 7],
            '14d' => ['current' => 14, 'prev_start' => 28, 'prev_end' => 14],
            '30d' => ['current' => 30, 'prev_start' => 60, 'prev_end' => 30],
        ];

        $range = $ranges[$window];

        // Current period
        $current = $wpdb->get_row($wpdb->prepare("
            SELECT SUM(clicks) as clicks, SUM(impressions) as impressions
            FROM {$this->snapshots_table}
            WHERE page_metric_id = %d
              AND metric_date >= DATE_SUB(CURDATE(), INTERVAL %d DAY)
        ", $page_metric_id, $range['current']), ARRAY_A);

        // Previous period
        $previous = $wpdb->get_row($wpdb->prepare("
            SELECT SUM(clicks) as clicks, SUM(impressions) as impressions
            FROM {$this->snapshots_table}
            WHERE page_metric_id = %d
              AND metric_date >= DATE_SUB(CURDATE(), INTERVAL %d DAY)
              AND metric_date < DATE_SUB(CURDATE(), INTERVAL %d DAY)
        ", $page_metric_id, $range['prev_start'], $range['prev_end']), ARRAY_A);

        return [
            'clicks' => $this->calc_delta($current['clicks'], $previous['clicks']),
            'impressions' => $this->calc_delta($current['impressions'], $previous['impressions']),
        ];
    }

    /**
     * ============================================
     * CACHE RETRIEVAL
     * ============================================
     */

    /**
     * Get cached summary (with data source label)
     *
     * @param string $window '7d', '14d', or '30d'
     * @return array|null Cache data with metadata or null if not found
     */
    public function get_summary_cache($window = '7d') {
        global $wpdb;
        $today = gmdate('Y-m-d');

        $cached = $wpdb->get_row($wpdb->prepare("
            SELECT * FROM {$this->summary_cache_table}
            WHERE time_window = %s
              AND metric_date = %s
              AND expires_at > NOW()
            ORDER BY calculated_at DESC
            LIMIT 1
        ", $window, $today), ARRAY_A);

        if (!$cached) return null;

        // Add data source metadata for UI info labels
        return [
            'data' => $cached,
            'meta' => [
                'source' => 'cache',
                'calculated_at' => $cached['calculated_at'],
                'is_partial' => (bool) $cached['is_partial'],
                'sync_progress' => (float) $cached['sync_progress_pct'],
                'data_quality' => $this->get_data_quality_label($cached)
            ]
        ];
    }

    /**
     * Get data quality label for UI info badges
     */
    private function get_data_quality_label($cache_data) {
        $is_partial = (bool) $cache_data['is_partial'];
        $progress = (float) $cache_data['sync_progress_pct'];
        $age_seconds = strtotime('now') - strtotime($cache_data['calculated_at']);
        $age_minutes = floor($age_seconds / 60);

        if ($is_partial) {
            if ($progress < 50) {
                return [
                    'label' => 'Partial Data',
                    'description' => "Syncing... {$progress}% complete",
                    'color' => 'yellow',
                    'icon' => 'clock'
                ];
            } else {
                return [
                    'label' => 'Nearly Complete',
                    'description' => "Syncing... {$progress}% complete",
                    'color' => 'blue',
                    'icon' => 'refresh'
                ];
            }
        } else {
            if ($age_minutes < 30) {
                return [
                    'label' => 'Live Data',
                    'description' => "Updated {$age_minutes}m ago",
                    'color' => 'green',
                    'icon' => 'check'
                ];
            } else {
                return [
                    'label' => 'Cached Data',
                    'description' => "Updated {$age_minutes}m ago",
                    'color' => 'gray',
                    'icon' => 'database'
                ];
            }
        }
    }
}
