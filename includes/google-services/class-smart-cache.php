<?php
/**
 * Smart Cache Manager for Google Services Data
 *
 * Prevents rate limiting by implementing TTL-based caching with delta calculations
 *
 * Strategy:
 * 1. Cache site-wide aggregates (trends, summaries) with 1-hour TTL
 * 2. Store delta/growth % in page metrics (avoid recalculation)
 * 3. Refresh only stale data (TTL-based)
 * 4. Auto-cleanup old snapshots (>60 days)
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Smart_Cache {

    const CACHE_GROUP = 'digispot_gsc';
    const SITE_TRENDS_TTL = 3600; // 1 hour
    const PAGE_METRICS_TTL = 1800; // 30 minutes
    const INSIGHTS_TTL = 7200; // 2 hours (insights change less frequently)

    /**
     * Get site-wide trends with smart caching
     *
     * @param int $days Number of days
     * @return array Cached or fresh data
     */
    public function get_site_trends_cached($days = 30) {
        $cache_key = "site_trends_{$days}d";
        $cached = wp_cache_get($cache_key, self::CACHE_GROUP);

        if ($cached !== false) {
            Digispot_Logger::debug( "Digispot Cache HIT: $cache_key" );
            return $cached;
        }

        Digispot_Logger::debug( "Digispot Cache MISS: $cache_key - fetching from DB" );

        // Fetch from database (daily snapshots)
        global $wpdb;
        $snapshots_table = $wpdb->prefix . 'digispot_metrics_daily';

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
        $trends = $wpdb->get_results($wpdb->prepare(
            "SELECT
                metric_date as date,
                SUM(clicks) as total_clicks,
                SUM(impressions) as total_impressions,
                AVG(position / 100) as avg_position,
                SUM(sessions) as total_sessions,
                SUM(users) as total_users
            FROM $snapshots_table
            WHERE metric_date >= DATE_SUB(CURDATE(), INTERVAL %d DAY)
            GROUP BY metric_date
            ORDER BY metric_date ASC",
            $days
        ), ARRAY_A);

        // Calculate CTR and cast types
        foreach ($trends as &$day) {
            $impressions = (int) $day['total_impressions'];
            $clicks = (int) $day['total_clicks'];
            $day['ctr'] = $impressions > 0 ? round(($clicks / $impressions) * 100, 2) : 0;
            $day['total_clicks'] = $clicks;
            $day['total_impressions'] = $impressions;
            $day['avg_position'] = round((float) $day['avg_position'], 2);
            $day['total_sessions'] = (int) $day['total_sessions'];
            $day['total_users'] = (int) $day['total_users'];
        }

        // Cache for 1 hour
        wp_cache_set($cache_key, $trends, self::CACHE_GROUP, self::SITE_TRENDS_TTL);

        return $trends;
    }

    /**
     * Calculate and store delta/growth percentages
     *
     * Called after syncing 7d/30d windows
     *
     * @param int $page_metric_id Page metric row ID
     */
    public function calculate_deltas($page_metric_id) {
        global $wpdb;
        $metrics_table = $wpdb->prefix . 'digispot_page_metrics';
        $snapshots_table = $wpdb->prefix . 'digispot_metrics_daily';

        // Get current 7d metrics
        $current = $wpdb->get_row($wpdb->prepare(
            "SELECT gsc_clicks_7d, gsc_impressions_7d, gsc_position_7d
             FROM {$wpdb->prefix}digispot_page_metrics WHERE id = %d",
            $page_metric_id
        ), ARRAY_A);

        if (!$current) return;

        // Get previous 7d (days 8-14)
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
        $previous = $wpdb->get_row($wpdb->prepare(
            "SELECT
                SUM(clicks) as prev_clicks,
                SUM(impressions) as prev_impressions,
                AVG(position / 100) as prev_position
             FROM $snapshots_table
             WHERE page_metric_id = %d
               AND metric_date >= DATE_SUB(CURDATE(), INTERVAL 14 DAY)
               AND metric_date < DATE_SUB(CURDATE(), INTERVAL 7 DAY)",
            $page_metric_id
        ), ARRAY_A);

        $prev_clicks = (int) ($previous['prev_clicks'] ?? 0);
        $prev_impressions = (int) ($previous['prev_impressions'] ?? 0);

        // Calculate growth %
        $clicks_delta = 0;
        $impressions_delta = 0;

        if ($prev_clicks > 0) {
            $clicks_delta = round((($current['gsc_clicks_7d'] - $prev_clicks) / $prev_clicks) * 100, 1);
        }

        if ($prev_impressions > 0) {
            $impressions_delta = round((($current['gsc_impressions_7d'] - $prev_impressions) / $prev_impressions) * 100, 1);
        }

        // Store deltas in metadata (avoid adding columns)
        update_post_meta($page_metric_id, '_digispot_clicks_delta_7d', $clicks_delta);
        update_post_meta($page_metric_id, '_digispot_impressions_delta_7d', $impressions_delta);

        return [
            'clicks_delta' => $clicks_delta,
            'impressions_delta' => $impressions_delta
        ];
    }

    /**
     * Check if page metrics need refresh
     *
     * @param int $page_metric_id
     * @param string $window 7d or 30d
     * @return bool True if stale and needs refresh
     */
    public function is_stale($page_metric_id, $window = '7d') {
        global $wpdb;
        $metrics_table = $wpdb->prefix . 'digispot_page_metrics';

        $sync_column = $window === '7d' ? 'synced_7d_at' : 'synced_30d_at';
        $ttl = $window === '7d' ? self::PAGE_METRICS_TTL : 3600; // 30min for 7d, 1h for 30d

        $last_sync = $wpdb->get_var($wpdb->prepare(
            "SELECT UNIX_TIMESTAMP($sync_column) FROM $metrics_table WHERE id = %d",
            $page_metric_id
        ));

        if (!$last_sync) return true; // Never synced

        $age_seconds = time() - $last_sync;
        return $age_seconds > $ttl;
    }

    /**
     * Invalidate all caches (call after manual sync)
     */
    public function flush_all() {
        // wp_cache_flush_group() landed in WP 6.1; the plugin supports 6.0.
        // It is also a no-op on object caches that do not support groups, so
        // fall back to a full flush rather than silently keeping stale data.
        if (function_exists('wp_cache_flush_group')) {
            wp_cache_flush_group(self::CACHE_GROUP);
        } else {
            wp_cache_flush();
        }
        Digispot_Logger::debug( 'Digispot: Flushed all GSC caches' );
    }

    /**
     * Extended cleanup - keep 60 days instead of 30
     * For better historical analysis
     */
    public function cleanup_extended() {
        global $wpdb;
        $snapshots_table = $wpdb->prefix . 'digispot_metrics_daily';

        // Delete snapshots older than 60 days (extended retention)
        $deleted = $wpdb->query(
            "DELETE FROM $snapshots_table
             WHERE metric_date < DATE_SUB(CURDATE(), INTERVAL 60 DAY)"
        );

        Digispot_Logger::info( "Digispot Smart Cache: Cleaned up $deleted snapshots (>60 days)" );

        return $deleted;
    }

    /**
     * Get cache statistics
     */
    public function get_cache_stats() {
        global $wpdb;
        $metrics_table = $wpdb->prefix . 'digispot_page_metrics';
        $snapshots_table = $wpdb->prefix . 'digispot_metrics_daily';

        $stats = [];

        // Pages with fresh data (synced in last 30 minutes)
        $stats['fresh_pages'] = $wpdb->get_var(
            "SELECT COUNT(*) FROM $metrics_table
             WHERE synced_7d_at > DATE_SUB(NOW(), INTERVAL 30 MINUTE)"
        );

        // Pages with stale data
        $stats['stale_pages'] = $wpdb->get_var(
            "SELECT COUNT(*) FROM $metrics_table
             WHERE synced_7d_at IS NULL
                OR synced_7d_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE)"
        );

        // Snapshot storage (days of data)
        $stats['snapshot_days'] = $wpdb->get_var(
            "SELECT DATEDIFF(MAX(metric_date), MIN(metric_date)) + 1
             FROM $snapshots_table"
        );

        // Total snapshot rows
        $stats['snapshot_rows'] = $wpdb->get_var(
            "SELECT COUNT(*) FROM $snapshots_table"
        );

        // Average snapshots per page
        $stats['avg_snapshots_per_page'] = $stats['snapshot_rows'] > 0 && $stats['fresh_pages'] > 0
            ? round($stats['snapshot_rows'] / $stats['fresh_pages'], 1)
            : 0;

        return $stats;
    }
}
