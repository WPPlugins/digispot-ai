<?php
/**
 * Google Services Database Schema
 * Fresh installation - no migration needed
 *
 * Tables:
 * 1. digispot_page_metrics - Page-level metrics (GSC + GA4 only)
 * 2. digispot_business_metrics - Business-level metrics (GBP only)
 * 3. digispot_metrics_daily - Daily snapshots for page trends
 * 4. digispot_sync_jobs - Background sync tracking
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services
 */

if (!defined('ABSPATH')) {
    exit;
}

// Load Database Helper for secure queries
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-database-helper.php';

// Load Logger for centralized logging
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-logger.php';

class Digispot_Google_Services_Database {

    const DB_VERSION = '3.3.0'; // 3.0.0 raw daily grain; 3.1.0 adds google_incidents (Search status feed); 3.2.0 adds tracked keywords + their daily history; 3.3.0 adds ga4_dims_daily (channel + city grain for the Overview).

    /**
     * Install all tables
     */
    public function install() {
        global $wpdb;
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');

        $charset_collate = $wpdb->get_charset_collate();

        // Raw daily grain — the source of truth every window is derived from.
        $this->create_gsc_daily_table($charset_collate);
        $this->create_ga4_daily_table($charset_collate);
        $this->create_ga4_dims_daily_table($charset_collate);
        $this->create_gsc_query_daily_table($charset_collate);
        $this->create_google_incidents_table($charset_collate);
        $this->create_tracked_keywords_tables($charset_collate);

        $this->create_page_metrics_table($charset_collate);
        $this->create_business_metrics_table($charset_collate);
        $this->create_daily_snapshots_table($charset_collate);
        $this->create_sync_jobs_table($charset_collate);
        $this->create_summary_cache_table($charset_collate);
        $this->create_top_pages_cache_table($charset_collate);
        $this->create_api_log_table($charset_collate);
        $this->schedule_cleanup_jobs();

        // Stamp the version only when the tables really exist, so a failed
        // create is retried on the next load instead of being skipped for good.
        $missing = array_filter(
            array('digispot_gsc_daily', 'digispot_gsc_query_daily', 'digispot_ga4_dims_daily', 'digispot_page_metrics', 'digispot_business_metrics'),
            static function ($t) use ($wpdb) {
                return !Digispot_Database_Helper::table_exists($wpdb->prefix . $t);
            }
        );
        if ($missing) {
            Digispot_Logger::error('Google services tables missing after install', array('tables' => array_values($missing)));
            return;
        }
        update_option('digispot_google_services_db_version', self::DB_VERSION);

        Digispot_Logger::info('Database tables created successfully');
    }

    /**
     * Table 1: Page Metrics (Core table with time windows)
     */
    private function create_page_metrics_table($charset_collate) {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_page_metrics';

        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            post_id BIGINT UNSIGNED NULL COMMENT 'WordPress post ID (NULL for external URLs)',
            url VARCHAR(500) NOT NULL COMMENT 'Full URL',
            url_hash CHAR(32) NOT NULL COMMENT 'MD5 hash for fast lookup',
            gsc_clicks_today SMALLINT UNSIGNED DEFAULT 0,
            gsc_impressions_today MEDIUMINT UNSIGNED DEFAULT 0,
            gsc_clicks_7d MEDIUMINT UNSIGNED DEFAULT 0,
            gsc_impressions_7d INT UNSIGNED DEFAULT 0,
            gsc_ctr_7d DECIMAL(5,2) DEFAULT 0.00 COMMENT 'Click-through rate %',
            gsc_position_7d DECIMAL(5,2) DEFAULT 0.00 COMMENT 'Average SERP position',
            gsc_clicks_14d MEDIUMINT UNSIGNED DEFAULT 0,
            gsc_impressions_14d INT UNSIGNED DEFAULT 0,
            gsc_ctr_14d DECIMAL(5,2) DEFAULT 0.00,
            gsc_position_14d DECIMAL(5,2) DEFAULT 0.00,
            gsc_clicks_30d INT UNSIGNED DEFAULT 0,
            gsc_impressions_30d INT UNSIGNED DEFAULT 0,
            gsc_ctr_30d DECIMAL(5,2) DEFAULT 0.00,
            gsc_position_30d DECIMAL(5,2) DEFAULT 0.00,
            delta_clicks_pct DECIMAL(6,2) DEFAULT 0.00 COMMENT 'Clicks growth % (current 30d vs previous 30d)',
            delta_impressions_pct DECIMAL(6,2) DEFAULT 0.00 COMMENT 'Impressions growth %',
            delta_ctr_pct DECIMAL(6,2) DEFAULT 0.00 COMMENT 'CTR growth %',
            delta_position_pct DECIMAL(6,2) DEFAULT 0.00 COMMENT 'Position change %',
            gsc_clicks_mobile_7d SMALLINT UNSIGNED DEFAULT 0,
            gsc_clicks_desktop_7d SMALLINT UNSIGNED DEFAULT 0,
            gsc_clicks_tablet_7d SMALLINT UNSIGNED DEFAULT 0,
            gsc_top_keywords JSON DEFAULT NULL COMMENT 'Top 10 ranking keywords with metrics',
            ga4_users_today SMALLINT UNSIGNED DEFAULT 0,
            ga4_sessions_today SMALLINT UNSIGNED DEFAULT 0,
            ga4_users_7d MEDIUMINT UNSIGNED DEFAULT 0,
            ga4_sessions_7d MEDIUMINT UNSIGNED DEFAULT 0,
            ga4_pageviews_7d MEDIUMINT UNSIGNED DEFAULT 0,
            ga4_bounce_rate_7d DECIMAL(5,2) DEFAULT 0.00 COMMENT 'Bounce rate %',
            ga4_avg_duration_7d SMALLINT UNSIGNED DEFAULT 0 COMMENT 'Avg session duration in seconds',
            ga4_conversions_7d SMALLINT UNSIGNED DEFAULT 0,
            ga4_users_14d MEDIUMINT UNSIGNED DEFAULT 0,
            ga4_sessions_14d MEDIUMINT UNSIGNED DEFAULT 0,
            ga4_pageviews_14d MEDIUMINT UNSIGNED DEFAULT 0,
            ga4_bounce_rate_14d DECIMAL(5,2) DEFAULT 0.00,
            ga4_conversions_14d SMALLINT UNSIGNED DEFAULT 0,
            ga4_users_30d INT UNSIGNED DEFAULT 0,
            ga4_sessions_30d INT UNSIGNED DEFAULT 0,
            ga4_pageviews_30d INT UNSIGNED DEFAULT 0,
            ga4_bounce_rate_30d DECIMAL(5,2) DEFAULT 0.00,
            ga4_conversions_30d SMALLINT UNSIGNED DEFAULT 0,
            ga4_top_sources JSON DEFAULT NULL COMMENT 'Top 5 traffic sources',
            synced_today_at DATETIME NULL COMMENT 'Last sync of today metrics',
            synced_7d_at DATETIME NULL COMMENT 'Last 7-day window recalculation',
            synced_14d_at DATETIME NULL COMMENT 'Last 14-day window recalculation',
            synced_30d_at DATETIME NULL COMMENT 'Last 30-day window recalculation',
            sync_error TEXT NULL COMMENT 'Last error message if sync failed',
            first_seen DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_updated DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY idx_url_hash (url_hash),
            KEY idx_post_id (post_id),
            KEY idx_url (url(191)),
            KEY idx_gsc_clicks_7d (gsc_clicks_7d DESC),
            KEY idx_gsc_clicks_30d (gsc_clicks_30d DESC),
            KEY idx_ga4_sessions_7d (ga4_sessions_7d DESC),
            KEY idx_synced_7d (synced_7d_at),
            KEY idx_last_updated (last_updated)
        ) $charset_collate ENGINE=InnoDB;";

        Digispot_Database_Helper::delta($sql);
    }

    /**
     * Table 2: Business Metrics (GBP location-level data)
     * NOTE: GBP is business-level, not page-level. One row per GBP location.
     */
    private function create_business_metrics_table($charset_collate) {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_business_metrics';

        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            location_name VARCHAR(255) NOT NULL COMMENT 'GBP location resource name (locations/xxx)',
            location_title VARCHAR(255) NULL COMMENT 'Human-readable business name',
            gbp_views_today SMALLINT UNSIGNED DEFAULT 0 COMMENT 'Profile views today',
            gbp_search_views_today SMALLINT UNSIGNED DEFAULT 0,
            gbp_maps_views_today SMALLINT UNSIGNED DEFAULT 0,
            gbp_actions_today TINYINT UNSIGNED DEFAULT 0 COMMENT 'Total actions (calls + directions + clicks)',
            gbp_phone_calls_today TINYINT UNSIGNED DEFAULT 0,
            gbp_directions_today TINYINT UNSIGNED DEFAULT 0,
            gbp_website_clicks_today TINYINT UNSIGNED DEFAULT 0,
            gbp_views_7d MEDIUMINT UNSIGNED DEFAULT 0,
            gbp_search_views_7d MEDIUMINT UNSIGNED DEFAULT 0 COMMENT 'Views from Google Search',
            gbp_maps_views_7d MEDIUMINT UNSIGNED DEFAULT 0 COMMENT 'Views from Google Maps',
            gbp_phone_calls_7d SMALLINT UNSIGNED DEFAULT 0,
            gbp_directions_7d SMALLINT UNSIGNED DEFAULT 0,
            gbp_website_clicks_7d SMALLINT UNSIGNED DEFAULT 0,
            gbp_actions_7d SMALLINT UNSIGNED DEFAULT 0 COMMENT 'Total actions in 7 days',
            gbp_views_30d INT UNSIGNED DEFAULT 0,
            gbp_search_views_30d INT UNSIGNED DEFAULT 0,
            gbp_maps_views_30d INT UNSIGNED DEFAULT 0,
            gbp_phone_calls_30d SMALLINT UNSIGNED DEFAULT 0,
            gbp_directions_30d SMALLINT UNSIGNED DEFAULT 0,
            gbp_website_clicks_30d SMALLINT UNSIGNED DEFAULT 0,
            gbp_actions_30d MEDIUMINT UNSIGNED DEFAULT 0,
            gbp_rating DECIMAL(2,1) DEFAULT 0.0 COMMENT 'Current average rating (1.0-5.0)',
            gbp_review_count SMALLINT UNSIGNED DEFAULT 0 COMMENT 'Total reviews (all time)',
            gbp_recent_reviews JSON DEFAULT NULL COMMENT 'Last 5 reviews with business replies',
            gbp_top_queries JSON DEFAULT NULL COMMENT 'Top 10 search queries (7-day window)',
            synced_today_at DATETIME NULL COMMENT 'Last sync of today metrics',
            synced_7d_at DATETIME NULL COMMENT 'Last 7-day window recalculation',
            synced_14d_at DATETIME NULL COMMENT 'Last 14-day window recalculation',
            synced_30d_at DATETIME NULL COMMENT 'Last 30-day window recalculation',
            sync_error TEXT NULL COMMENT 'Last error message if sync failed',
            first_connected DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_updated DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY idx_location_name (location_name),
            KEY idx_synced_7d (synced_7d_at),
            KEY idx_last_updated (last_updated)
        ) $charset_collate ENGINE=InnoDB;";

        Digispot_Database_Helper::delta($sql);
    }

    /**
     * Table 3: Daily Snapshots (for 30-day page trend charts)
     * NOTE: Only for pages (GSC + GA4), NOT for business metrics
     */
    private function create_daily_snapshots_table($charset_collate) {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_metrics_daily';

        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            page_metric_id BIGINT UNSIGNED NOT NULL,
            metric_date DATE NOT NULL,
            clicks SMALLINT UNSIGNED DEFAULT 0 COMMENT 'GSC clicks on this date',
            impressions MEDIUMINT UNSIGNED DEFAULT 0 COMMENT 'GSC impressions on this date',
            position SMALLINT UNSIGNED DEFAULT 0 COMMENT 'Avg position * 100 (e.g., 1245 = 12.45)',
            sessions SMALLINT UNSIGNED DEFAULT 0 COMMENT 'GA4 sessions on this date',
            users SMALLINT UNSIGNED DEFAULT 0 COMMENT 'GA4 users on this date',
            pageviews SMALLINT UNSIGNED DEFAULT 0 COMMENT 'GA4 pageviews on this date',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY idx_page_date (page_metric_id, metric_date),
            KEY idx_date (metric_date),
            KEY idx_page_id (page_metric_id)
        ) $charset_collate ENGINE=InnoDB;";

        Digispot_Database_Helper::delta($sql);
    }

    /**
     * Table 4: Sync Jobs Tracking
     */
    private function create_sync_jobs_table($charset_collate) {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_sync_jobs';

        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            job_type ENUM('gsc','ga4','gbp','full','manual') NOT NULL,
            window_type ENUM('today','7d','30d','90d','snapshot','today_and_7d') NOT NULL,
            status ENUM('pending','running','completed','failed') DEFAULT 'pending',
            target_urls JSON NULL COMMENT 'Array of URLs to sync, or null for all',
            processed SMALLINT UNSIGNED DEFAULT 0,
            total SMALLINT UNSIGNED DEFAULT 0,
            pages_synced SMALLINT UNSIGNED DEFAULT 0 COMMENT 'Number of pages successfully synced',
            error_message VARCHAR(500) NULL,
            retry_count TINYINT UNSIGNED DEFAULT 0,
            max_retries TINYINT UNSIGNED DEFAULT 3,
            started_at DATETIME NULL,
            paused_at DATETIME NULL COMMENT 'When job was paused for rate limiting',
            completed_at DATETIME NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_status (status),
            KEY idx_job_type (job_type),
            KEY idx_window (window_type),
            KEY idx_created (created_at),
            KEY idx_paused (paused_at)
        ) $charset_collate ENGINE=InnoDB;";

        Digispot_Database_Helper::delta($sql);
    }

    /**
     * Table 5: Site-Wide Summary Cache
     * Pre-calculated aggregates with deltas for instant dashboard loading
     */
    private function create_summary_cache_table($charset_collate) {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_summary_cache';

        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            time_window ENUM('7d','14d','30d') NOT NULL,
            metric_date DATE NOT NULL COMMENT 'Calculation base date',
            gsc_total_clicks INT UNSIGNED DEFAULT 0,
            gsc_total_impressions INT UNSIGNED DEFAULT 0,
            gsc_avg_ctr DECIMAL(5,2) DEFAULT 0.00,
            gsc_avg_position DECIMAL(5,2) DEFAULT 0.00,
            gsc_total_pages SMALLINT UNSIGNED DEFAULT 0 COMMENT 'Pages with data',
            gsc_delta_clicks DECIMAL(6,2) DEFAULT 0.00,
            gsc_delta_impressions DECIMAL(6,2) DEFAULT 0.00,
            gsc_delta_ctr DECIMAL(6,2) DEFAULT 0.00,
            gsc_delta_position DECIMAL(6,2) DEFAULT 0.00,
            ga4_total_users INT UNSIGNED DEFAULT 0,
            ga4_total_sessions INT UNSIGNED DEFAULT 0,
            ga4_total_pageviews INT UNSIGNED DEFAULT 0,
            ga4_avg_bounce DECIMAL(5,2) DEFAULT 0.00,
            ga4_delta_users DECIMAL(6,2) DEFAULT 0.00,
            ga4_delta_sessions DECIMAL(6,2) DEFAULT 0.00,
            synced_pages SMALLINT UNSIGNED DEFAULT 0 COMMENT 'Pages synced so far',
            total_pages SMALLINT UNSIGNED DEFAULT 0 COMMENT 'Total pages in site',
            sync_progress_pct DECIMAL(5,2) DEFAULT 0.00 COMMENT 'Sync completion %',
            calculated_at DATETIME NOT NULL,
            expires_at DATETIME NOT NULL,
            is_partial TINYINT(1) DEFAULT 0 COMMENT 'True if sync still in progress',
            PRIMARY KEY (id),
            UNIQUE KEY idx_window_date (time_window, metric_date),
            KEY idx_expires (expires_at),
            KEY idx_partial (is_partial)
        ) $charset_collate ENGINE=InnoDB;";

        Digispot_Database_Helper::delta($sql);
    }

    /**
     * Table 6: Top Pages Cache (Selective - Top 100 Only)
     * Denormalized page data for fast leaderboard rendering
     */
    private function create_top_pages_cache_table($charset_collate) {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_top_pages_cache';

        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            page_metric_id BIGINT UNSIGNED NOT NULL,
            time_window ENUM('7d','14d','30d') NOT NULL,
            metric_date DATE NOT NULL,
            post_id BIGINT UNSIGNED NULL,
            url VARCHAR(500),
            page_title VARCHAR(200),
            gsc_clicks MEDIUMINT UNSIGNED DEFAULT 0,
            gsc_impressions INT UNSIGNED DEFAULT 0,
            gsc_ctr DECIMAL(5,2) DEFAULT 0.00,
            gsc_position DECIMAL(5,2) DEFAULT 0.00,
            gsc_delta_clicks DECIMAL(6,2) DEFAULT 0.00,
            gsc_delta_impressions DECIMAL(6,2) DEFAULT 0.00,
            rank_by_clicks SMALLINT UNSIGNED COMMENT 'Position in top 100',
            calculated_at DATETIME NOT NULL,
            expires_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY idx_page_window_date (page_metric_id, time_window, metric_date),
            KEY idx_window_rank (time_window, rank_by_clicks),
            KEY idx_expires (expires_at)
        ) $charset_collate ENGINE=InnoDB;";

        Digispot_Database_Helper::delta($sql);
    }

    /**
     * Table 7: API Request/Response Logs
     * High-level logging for debugging sync issues
     */
    private function create_api_log_table($charset_collate) {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_api_logs';

        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            service ENUM('gsc','ga4','gbp') NOT NULL,
            endpoint VARCHAR(200) NOT NULL COMMENT 'API endpoint called',
            method VARCHAR(10) DEFAULT 'POST',
            request_params JSON NULL COMMENT 'Request body/parameters',
            status_code SMALLINT UNSIGNED NULL COMMENT 'HTTP status code',
            response_body TEXT NULL COMMENT 'API response (truncated if large)',
            rows_returned INT UNSIGNED DEFAULT 0 COMMENT 'Number of rows in response',
            rows_saved INT UNSIGNED DEFAULT 0 COMMENT 'Number of rows saved to DB',
            error_message TEXT NULL,
            is_success TINYINT(1) DEFAULT 1,
            duration_ms INT UNSIGNED NULL COMMENT 'Request duration in milliseconds',
            job_id BIGINT UNSIGNED NULL COMMENT 'Associated sync job ID',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_service (service),
            KEY idx_job_id (job_id),
            KEY idx_status (status_code),
            KEY idx_created (created_at),
            KEY idx_success (is_success)
        ) $charset_collate ENGINE=InnoDB;";

        Digispot_Database_Helper::delta($sql);
    }

    /**
     * Table 8: Country Stats (Top 10 + Others per window)
     * Stores aggregated country-level data from GSC
     */
    private function create_gsc_daily_table($charset_collate) {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_gsc_daily';

        // One row per (day x page x device x country). Every duration window is
        // a WHERE metric_date >= ... slice of this table, and every breakdown
        // widget is a GROUP BY of the same rows — so summary/device/geo totals
        // reconcile by construction. (They previously came from separate
        // per-window API calls with different dimension sets, which Google's
        // anonymization thresholds pruned differently: the summary card read 0
        // clicks while the geo widget read 4, for the same window.)
        //
        // NOTE: only additive facts are stored. position_sum is
        // position * impressions, so a weighted average can be recovered as
        // SUM(position_sum)/SUM(impressions) over ANY window. Storing an
        // already-averaged position (as the old schema did) makes it
        // mathematically impossible to re-aggregate across days.
        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            metric_date DATE NOT NULL COMMENT 'GSC date dimension (site timezone, per Google)',
            page_key VARCHAR(190) NOT NULL COMMENT 'Digispot_URL_Utils::get_slug_key()',
            device VARCHAR(10) NOT NULL DEFAULT '' COMMENT 'mobile, desktop or tablet',
            country VARCHAR(3) NOT NULL DEFAULT '' COMMENT 'ISO-3 as GSC returns it',
            clicks INT UNSIGNED NOT NULL DEFAULT 0,
            impressions INT UNSIGNED NOT NULL DEFAULT 0,
            position_sum DECIMAL(16,4) NOT NULL DEFAULT 0 COMMENT 'position * impressions (weighted numerator)',
            synced_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY idx_grain (metric_date, page_key, device, country),
            KEY idx_date (metric_date),
            KEY idx_page (page_key),
            KEY idx_country (country),
            KEY idx_device (device)
        ) $charset_collate ENGINE=InnoDB;";

        Digispot_Database_Helper::delta($sql);
    }

    private function create_ga4_daily_table($charset_collate) {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_ga4_daily';

        // Same contract as gsc_daily: additive facts only. Bounce rate and
        // average engagement time are DERIVED at read time from
        // engaged_sessions/sessions and engagement_time_sum/sessions. Storing
        // them pre-averaged (as the old schema did) means averaging averages,
        // which weights a 1-session page equally with a 10,000-session one.
        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            metric_date DATE NOT NULL COMMENT 'GA4 date dimension (property timezone)',
            page_key VARCHAR(190) NOT NULL COMMENT 'Digispot_URL_Utils::get_slug_key()',
            device VARCHAR(10) NOT NULL DEFAULT '' COMMENT 'mobile, desktop or tablet',
            country VARCHAR(3) NOT NULL DEFAULT '' COMMENT 'ISO-3',
            users INT UNSIGNED NOT NULL DEFAULT 0,
            sessions INT UNSIGNED NOT NULL DEFAULT 0,
            pageviews INT UNSIGNED NOT NULL DEFAULT 0,
            conversions INT UNSIGNED NOT NULL DEFAULT 0,
            engaged_sessions INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'bounce rate derives from this over sessions',
            engagement_time_sum DECIMAL(18,4) NOT NULL DEFAULT 0 COMMENT 'total seconds, averaged over sessions at read time',
            synced_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY idx_grain (metric_date, page_key, device, country),
            KEY idx_date (metric_date),
            KEY idx_page (page_key),
            KEY idx_country (country),
            KEY idx_device (device)
        ) $charset_collate ENGINE=InnoDB;";

        Digispot_Database_Helper::delta($sql);
    }

    /**
     * GA4 channel and city grain (3.3.0).
     *
     * Kept apart from ga4_daily: adding a channel or city dimension to the
     * page grain would multiply its rows for two Overview cells. One row per
     * date x dimension value; `dim` is 'channel' or 'city'.
     */
    private function create_ga4_dims_daily_table($charset_collate) {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_ga4_dims_daily';

        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            metric_date DATE NOT NULL,
            dim VARCHAR(10) NOT NULL COMMENT 'channel or city',
            dim_value VARCHAR(100) NOT NULL,
            country VARCHAR(3) NOT NULL DEFAULT '',
            sessions INT UNSIGNED NOT NULL DEFAULT 0,
            engaged_sessions INT UNSIGNED NOT NULL DEFAULT 0,
            conversions INT UNSIGNED NOT NULL DEFAULT 0,
            synced_at DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY idx_grain (metric_date, dim, dim_value, country),
            KEY idx_dim_date (dim, metric_date)
        ) $charset_collate ENGINE=InnoDB;";

        Digispot_Database_Helper::delta($sql);
    }

    private function create_gsc_query_daily_table($charset_collate) {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_gsc_query_daily';

        // Query-grained, kept separate from gsc_daily because it is far wider
        // and has a shorter useful life. This exists so striking distance is
        // computed the way an SEO actually means it: per QUERY. A page has no
        // single position — it ranks differently for every query, so a page
        // averaging #15 might sit at #4 for one term and #40 for another, and
        // neither is "near page one". The old page-average filter reported
        // exactly that false positive.
        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            metric_date DATE NOT NULL,
            query VARCHAR(255) NOT NULL,
            page_key VARCHAR(190) NOT NULL,
            device VARCHAR(10) NOT NULL DEFAULT '',
            clicks INT UNSIGNED NOT NULL DEFAULT 0,
            impressions INT UNSIGNED NOT NULL DEFAULT 0,
            position_sum DECIMAL(16,4) NOT NULL DEFAULT 0 COMMENT 'position * impressions',
            synced_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY idx_grain (metric_date, query, page_key, device),
            KEY idx_date (metric_date),
            KEY idx_query (query),
            KEY idx_page (page_key)
        ) $charset_collate ENGINE=InnoDB;";

        Digispot_Database_Helper::delta($sql);
    }

    private function create_google_incidents_table($charset_collate) {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_google_incidents';

        // Google Search status feed (status.search.google.com), public data.
        // One row per incident, upserted by Google's id. begin_date and end_date
        // are Search Console reporting days (America Los_Angeles) so the chart
        // overlay lines up with gsc_daily rows.
        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            incident_id VARCHAR(40) NOT NULL,
            incident_number VARCHAR(32) NOT NULL DEFAULT '',
            kind VARCHAR(20) NOT NULL DEFAULT 'other',
            service_key VARCHAR(40) NOT NULL DEFAULT '',
            service_name VARCHAR(60) NOT NULL DEFAULT '',
            title VARCHAR(255) NOT NULL DEFAULT '',
            severity VARCHAR(10) NOT NULL DEFAULT '',
            status_impact VARCHAR(40) NOT NULL DEFAULT '',
            latest_status VARCHAR(40) NOT NULL DEFAULT '',
            latest_text TEXT NULL,
            begin_at DATETIME NOT NULL,
            end_at DATETIME NULL,
            begin_date DATE NOT NULL,
            end_date DATE NULL,
            modified_at DATETIME NULL,
            uri VARCHAR(120) NOT NULL DEFAULT '',
            updates LONGTEXT NULL,
            affected_products TEXT NULL,
            fetched_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY idx_incident (incident_id),
            KEY idx_begin (begin_date),
            KEY idx_end (end_date),
            KEY idx_kind (kind)
        ) $charset_collate ENGINE=InnoDB;";

        Digispot_Database_Helper::delta($sql);
    }

    /**
     * Keywords the owner chose to watch, and a long daily history for them only.
     *
     * The query grain above is pruned at 60 days, so a tracked keyword keeps its
     * own rolled-up history (all devices summed, busiest page kept) filled after
     * each Search Console sync by Digispot_Tracked_Keywords::rollup().
     */
    private function create_tracked_keywords_tables($charset_collate) {
        global $wpdb;

        dbDelta("CREATE TABLE {$wpdb->prefix}digispot_tracked_keywords (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            keyword VARCHAR(191) NOT NULL,
            keyword_hash CHAR(32) NOT NULL,
            post_id BIGINT UNSIGNED NULL,
            source VARCHAR(20) NOT NULL DEFAULT 'manual',
            created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY keyword_hash (keyword_hash),
            KEY keyword (keyword)
        ) $charset_collate;");

        dbDelta("CREATE TABLE {$wpdb->prefix}digispot_tracked_keyword_daily (
            keyword_id BIGINT UNSIGNED NOT NULL,
            metric_date DATE NOT NULL,
            clicks INT UNSIGNED NOT NULL DEFAULT 0,
            impressions INT UNSIGNED NOT NULL DEFAULT 0,
            position_sum DECIMAL(16,4) NOT NULL DEFAULT 0,
            top_page_key VARCHAR(190) NOT NULL DEFAULT '',
            PRIMARY KEY  (keyword_id,metric_date),
            KEY metric_date (metric_date)
        ) $charset_collate;");
    }

    /**
     * Schedule automated cleanup jobs
     */
    private function schedule_cleanup_jobs() {
        // WP Cron cleanup (runs daily)
        if (!wp_next_scheduled('digispot_google_cleanup')) {
            wp_schedule_event(strtotime('tomorrow 3:00 AM'), 'daily', 'digispot_google_cleanup');
        }
    }

    /**
     * Cleanup old data (called by WP Cron)
     */
    public function cleanup() {
        global $wpdb;

        $snapshots_table = $wpdb->prefix . 'digispot_metrics_daily';
        $jobs_table = $wpdb->prefix . 'digispot_sync_jobs';
        $summary_cache_table = $wpdb->prefix . 'digispot_summary_cache';
        $top_pages_cache_table = $wpdb->prefix . 'digispot_top_pages_cache';
        $api_logs_table = $wpdb->prefix . 'digispot_api_logs';

        // Delete snapshots older than 95 days (90d window + 5-day buffer for trend calc)
        $deleted_snapshots = Digispot_Database_Helper::safe_query(
            "DELETE FROM %i WHERE metric_date < DATE_SUB(CURDATE(), INTERVAL 95 DAY)",
            $snapshots_table
        );

        // Retention for the raw daily grain. The longest window the UI offers is
        // 90d and the "previous period" comparison needs another 90 behind it,
        // so 190 days keeps every derivable window intact with a buffer.
        foreach (array('digispot_gsc_daily', 'digispot_ga4_daily') as $daily_table) {
            Digispot_Database_Helper::safe_query(
                "DELETE FROM %i WHERE metric_date < DATE_SUB(CURDATE(), INTERVAL 190 DAY)",
                $wpdb->prefix . $daily_table
            );
        }

        // Incident history: long enough to explain any window the daily grain holds.
        Digispot_Database_Helper::safe_query(
            "DELETE FROM %i WHERE begin_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 400 DAY)",
            $wpdb->prefix . 'digispot_google_incidents'
        );

        // Query grain is much wider per day and only feeds striking distance,
        // which is a recent-behaviour signal — prune it far harder.
        Digispot_Database_Helper::safe_query(
            "DELETE FROM %i WHERE metric_date < DATE_SUB(CURDATE(), INTERVAL 60 DAY)",
            $wpdb->prefix . 'digispot_gsc_query_daily'
        );

        // Tracked keywords keep a year of history (+ a buffer for year-on-year).
        Digispot_Database_Helper::safe_query(
            "DELETE FROM %i WHERE metric_date < DATE_SUB(CURDATE(), INTERVAL 400 DAY)",
            $wpdb->prefix . 'digispot_tracked_keyword_daily'
        );

        // Delete completed/failed jobs older than 24 hours
        $deleted_jobs = Digispot_Database_Helper::safe_query(
            "DELETE FROM %i WHERE status IN ('completed', 'failed') AND completed_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)",
            $jobs_table
        );

        // Delete expired cache entries (older than 7 days or expired)
        $deleted_summary_cache = Digispot_Database_Helper::safe_query(
            "DELETE FROM %i WHERE metric_date < DATE_SUB(CURDATE(), INTERVAL 7 DAY) OR expires_at < NOW()",
            $summary_cache_table
        );

        $deleted_pages_cache = Digispot_Database_Helper::safe_query(
            "DELETE FROM %i WHERE metric_date < DATE_SUB(CURDATE(), INTERVAL 7 DAY) OR expires_at < NOW()",
            $top_pages_cache_table
        );

        // Delete API logs older than 7 days
        $deleted_api_logs = Digispot_Database_Helper::safe_query(
            "DELETE FROM %i WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)",
            $api_logs_table
        );

        Digispot_Logger::info('Cleanup completed', array(
            'snapshots_deleted' => $deleted_snapshots,
            'jobs_deleted' => $deleted_jobs,
            'summary_cache_deleted' => $deleted_summary_cache,
            'pages_cache_deleted' => $deleted_pages_cache,
            'api_logs_deleted' => $deleted_api_logs
        ));

        return [
            'snapshots_deleted' => $deleted_snapshots,
            'jobs_deleted' => $deleted_jobs,
            'summary_cache_deleted' => $deleted_summary_cache,
            'pages_cache_deleted' => $deleted_pages_cache,
            'api_logs_deleted' => $deleted_api_logs
        ];
    }

    /**
     * Get database statistics
     */
    public function get_stats() {
        global $wpdb;

        $metrics_table = $wpdb->prefix . 'digispot_page_metrics';
        $business_table = $wpdb->prefix . 'digispot_business_metrics';
        $snapshots_table = $wpdb->prefix . 'digispot_metrics_daily';

        $stats = [
            'total_pages' => Digispot_Database_Helper::safe_get_var("SELECT COUNT(*) FROM %i", $metrics_table),
            'pages_with_gsc_data' => Digispot_Database_Helper::safe_get_var("SELECT COUNT(*) FROM %i WHERE gsc_clicks_7d > 0", $metrics_table),
            'pages_with_ga4_data' => Digispot_Database_Helper::safe_get_var("SELECT COUNT(*) FROM %i WHERE ga4_sessions_7d > 0", $metrics_table),
            'gbp_locations_connected' => Digispot_Database_Helper::safe_get_var("SELECT COUNT(*) FROM %i", $business_table),
            'total_snapshots' => Digispot_Database_Helper::safe_get_var("SELECT COUNT(*) FROM %i", $snapshots_table),
            'oldest_snapshot' => Digispot_Database_Helper::safe_get_var("SELECT MIN(metric_date) FROM %i", $snapshots_table),
            'newest_snapshot' => Digispot_Database_Helper::safe_get_var("SELECT MAX(metric_date) FROM %i", $snapshots_table)
        ];

        return $stats;
    }

    /**
     * Uninstall - drop all tables
     */
    public function uninstall() {
        global $wpdb;

        Digispot_Database_Helper::safe_query("DROP TABLE IF EXISTS %i", $wpdb->prefix . 'digispot_sync_jobs');
        Digispot_Database_Helper::safe_query("DROP TABLE IF EXISTS %i", $wpdb->prefix . 'digispot_metrics_daily');
        Digispot_Database_Helper::safe_query("DROP TABLE IF EXISTS %i", $wpdb->prefix . 'digispot_business_metrics');
        Digispot_Database_Helper::safe_query("DROP TABLE IF EXISTS %i", $wpdb->prefix . 'digispot_page_metrics');

        delete_option('digispot_google_services_db_version');
        wp_clear_scheduled_hook('digispot_google_cleanup');

        Digispot_Logger::info('Database tables removed');
    }
}
