<?php
/**
 * Google Search Console Sync Service
 *
 * Fetches and saves GSC metrics with real API examples
 *
 * API Documentation: https://developers.google.com/webmaster-tools/search-console-api-original/v3/searchanalytics/query
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once plugin_dir_path(__FILE__) . 'class-url-utils.php';

// Load Database Helper for secure queries
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-database-helper.php';

// Load Logger for centralized logging
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-logger.php';

class Digispot_GSC_Sync_Service {

    private $oauth;
    private $metrics_table;

    public function __construct() {
        global $wpdb;
        $this->oauth = digispot_init_google_oauth();
        $this->metrics_table = $wpdb->prefix . 'digispot_page_metrics';
    }

    /**
     * ============================================
     * REAL API EXAMPLE 1: Fetch TODAY's Metrics
     * ============================================
     *
     * This runs every hour to update "today" columns
     */
    public function sync_today_metrics() {
        $access_token = $this->oauth->get_access_token('gsc');
        if (is_wp_error($access_token)) {
            return $access_token;
        }

        $property = $this->get_selected_property();
        if (!$property) {
            return new WP_Error('no_property', __( 'No GSC property selected', 'digispot-ai' ));
        }

        // API Request: Get today's data
        $today = gmdate('Y-m-d');

        $response = wp_remote_post(
            'https://www.googleapis.com/webmasters/v3/sites/' . urlencode($property) . '/searchAnalytics/query',
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ],
                'body' => json_encode([
                    'startDate' => $today,
                    'endDate' => $today,
                    'dimensions' => ['page', 'device'], // Get page + device breakdown
                    'rowLimit' => 25000 // Maximum allowed
                ]),
                'timeout' => 30
            ]
        );

        if (is_wp_error($response)) {
            return $response;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);

        /**
         * REAL API RESPONSE EXAMPLE:
         * {
         *   "rows": [
         *     {
         *       "keys": ["https://example.com/blog/post-1", "DESKTOP"],
         *       "clicks": 15,
         *       "impressions": 450,
         *       "ctr": 0.03333,
         *       "position": 8.2
         *     },
         *     {
         *       "keys": ["https://example.com/blog/post-1", "MOBILE"],
         *       "clicks": 25,
         *       "impressions": 800,
         *       "ctr": 0.03125,
         *       "position": 7.5
         *     },
         *     {
         *       "keys": ["https://example.com/about", "DESKTOP"],
         *       "clicks": 8,
         *       "impressions": 120,
         *       "ctr": 0.06667,
         *       "position": 4.3
         *     }
         *   ]
         * }
         */

        // Process and save data
        $saved = $this->save_today_metrics($data);

        return [
            'status' => 'success',
            'pages_updated' => $saved,
            'timestamp' => current_time('mysql')
        ];
    }

    /**
     * Save today's metrics to database
     */
    private function save_today_metrics($api_data) {
        global $wpdb;

        if (empty($api_data['rows'])) {
            return 0;
        }

        // Group data by URL
        $pages = [];
        foreach ($api_data['rows'] as $row) {
            $url = $row['keys'][0];
            $device = $row['keys'][1]; // DESKTOP, MOBILE, TABLET

            if (!isset($pages[$url])) {
                $pages[$url] = [
                    'clicks_total' => 0,
                    'impressions_total' => 0,
                    'clicks_mobile' => 0,
                    'clicks_desktop' => 0,
                    'clicks_tablet' => 0
                ];
            }

            $pages[$url]['clicks_total'] += $row['clicks'];
            $pages[$url]['impressions_total'] += $row['impressions'];

            // Device breakdown
            if ($device === 'MOBILE') {
                $pages[$url]['clicks_mobile'] += $row['clicks'];
            } elseif ($device === 'DESKTOP') {
                $pages[$url]['clicks_desktop'] += $row['clicks'];
            } elseif ($device === 'TABLET') {
                $pages[$url]['clicks_tablet'] += $row['clicks'];
            }
        }

        // Batch update database
        $updated = 0;
        foreach ($pages as $url => $metrics) {
            // Use standardized slug extraction for correlation across all data sources
            $url_key = Digispot_URL_Utils::get_slug_key($url);
            $post_id = Digispot_URL_Utils::find_post_id($url, $url_key);

            $result = Digispot_Database_Helper::safe_query(
                "INSERT INTO %i
                (post_id, url, url_hash, gsc_clicks_today, gsc_impressions_today, synced_today_at)
                VALUES (%d, %s, %s, %d, %d, %s)
                ON DUPLICATE KEY UPDATE
                    gsc_clicks_today = %d,
                    gsc_impressions_today = %d,
                    synced_today_at = %s",
                $this->metrics_table,
                array(
                    $post_id ?: null,
                    $url,
                    $url_key, // Use slug-based key
                    $metrics['clicks_total'],
                    $metrics['impressions_total'],
                    current_time('mysql'),
                    // ON DUPLICATE KEY UPDATE values
                    $metrics['clicks_total'],
                    $metrics['impressions_total'],
                    current_time('mysql')
                )
            );

            if ($result) {
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * Full sync: 7d metrics + keywords, 14d/30d metrics, 90d (additive,
     * page_metrics_ext), and country stats for all four windows. Used by
     * force-sync and by first-connect (property selection), so every widget
     * (queries, pages, devices, countries, trends) has data in one pass
     * instead of waiting on staggered cron.
     *
     * Stops at the first step that hits a Google rate limit and returns
     * whatever completed, rather than failing the whole sync — later steps
     * would hit the same wall anyway.
     *
     * @return array|WP_Error ['status'=>'success', 'steps'=>[...]] or
     *                        WP_Error('rate_limited', ..., ['steps'=>[...]]) if
     *                        nothing at all completed before the limit hit.
     */
    public function sync_all($backfill_days = 90) {
        $steps = [];

        // Full dated backfill — this one call populates every window and every
        // breakdown (summary, top pages, device, country, trend), because they
        // are all derived from these rows rather than fetched separately.
        $daily = $this->sync_daily($backfill_days);
        if (is_wp_error($daily)) {
            if ($daily->get_error_code() === 'rate_limited') {
                return new WP_Error('rate_limited', $daily->get_error_message(), ['steps' => $steps]);
            }
            return $daily;
        }
        $steps['daily'] = $daily;

        // Query grain for striking distance. Non-fatal: the rest of the
        // dashboard is already usable without it.
        $queries = $this->sync_query_daily(min(30, $backfill_days));
        if (is_wp_error($queries)) {
            if ($queries->get_error_code() === 'rate_limited') {
                return new WP_Error('rate_limited', $queries->get_error_message(), ['steps' => $steps]);
            }
            Digispot_Logger::error( 'GSC Sync WARN: query-daily step failed (' . $queries->get_error_message() . ')' );
        } else {
            $steps['queries'] = $queries;
        }

        // Keyword list stays a 7d-scoped sync: GSC anonymizes query-level data
        // beyond a short window, so a longer keyword window would present
        // numbers Google itself won't stand behind.
        $seven_day = $this->sync_7day_window();
        if (is_wp_error($seven_day)) {
            Digispot_Logger::error( 'GSC Sync WARN: 7d keyword step failed (' . $seven_day->get_error_message() . ')' );
        } else {
            $steps['7d_keywords'] = $seven_day;
        }

        return [
            'status' => 'success',
            'steps' => $steps,
            'timestamp' => current_time('mysql')
        ];
    }

    /**
     * ============================================
     * REAL API EXAMPLE 2: Fetch 7-DAY Window
     * ============================================
     *
     * This runs every 6 hours to update 7d columns
     */
    public function sync_7day_window() {
        Digispot_Logger::debug( 'GSC Sync: Starting 7-day window sync' );

        $access_token = $this->oauth->get_access_token('gsc');
        if (is_wp_error($access_token)) {
            Digispot_Logger::error( 'GSC Sync ERROR: Failed to get access token - ' . $access_token->get_error_message() );
            return $access_token;
        }

        $property = $this->get_selected_property();
        Digispot_Logger::debug( 'GSC Sync: Property = ' . $property );

        if (!$property) {
            Digispot_Logger::error( 'GSC Sync ERROR: No property selected' );
            return new WP_Error('no_property', __( 'No GSC property selected', 'digispot-ai' ));
        }

        // Date range: Last 7 days
        $end_date = gmdate('Y-m-d', strtotime('-1 day')); // Yesterday (GSC has 1-day lag)
        $start_date = gmdate('Y-m-d', strtotime('-7 days'));
        Digispot_Logger::debug( "GSC Sync: Date range = $start_date to $end_date" );

        $url = 'https://www.googleapis.com/webmasters/v3/sites/' . urlencode($property) . '/searchAnalytics/query';
        $data = $this->fetch_all_gsc_rows($url, [
            'startDate'  => $start_date,
            'endDate'    => $end_date,
            'dimensions' => array('page', 'query', 'device'), // Include keywords!
        ], $access_token);

        if (is_wp_error($data)) {
            Digispot_Logger::error( 'GSC Sync ERROR: ' . $data->get_error_message() );
            return $data;
        }

        $row_count = count($data['rows']);
        Digispot_Logger::debug( "GSC Sync: Received $row_count rows from API (paginated)" );

        /**
         * REAL API RESPONSE EXAMPLE (with keywords):
         * {
         *   "rows": [
         *     {
         *       "keys": ["https://example.com/blog/post-1", "best seo plugin wordpress", "DESKTOP"],
         *       "clicks": 45,
         *       "impressions": 1200,
         *       "ctr": 0.0375,
         *       "position": 8.2
         *     },
         *     {
         *       "keys": ["https://example.com/blog/post-1", "wordpress seo tool", "MOBILE"],
         *       "clicks": 32,
         *       "impressions": 890,
         *       "ctr": 0.036,
         *       "position": 12.5
         *     },
         *     {
         *       "keys": ["https://example.com/blog/post-1", "best seo plugin", "DESKTOP"],
         *       "clicks": 28,
         *       "impressions": 650,
         *       "ctr": 0.043,
         *       "position": 6.8
         *     }
         *   ]
         * }
         */

        $saved = $this->save_7day_metrics($data);
        Digispot_Logger::info( "GSC Sync: Saved $saved pages to database" );

        return [
            'status' => 'success',
            'pages_updated' => $saved,
            'rows_received' => $row_count,
            'timestamp' => current_time('mysql')
        ];
    }

    /**
     * Sync raw daily GSC rows into digispot_gsc_daily.
     *
     * This is the ONLY GSC page-metrics sync that needs to run: it requests the
     * `date` dimension alongside page/device/country, so every duration window
     * (7/14/30/90d) is later derived by slicing this table instead of being
     * re-fetched as its own pre-aggregated call. That is what makes the summary,
     * device and geographic widgets agree — they read the same rows.
     *
     * Rows upsert on (metric_date, page_key, device, country), so re-syncing a
     * day replaces it rather than double-counting. Because of that, the daily
     * cron only needs the recent tail (Search Console revises the last few days
     * and runs 2-3 days behind); a full backfill is only needed on connect.
     *
     * @param int $days How many days back to fetch.
     * @return array|WP_Error
     */
    public function sync_daily($days = 90) {
        global $wpdb;

        $access_token = $this->oauth->get_access_token('gsc');
        if (is_wp_error($access_token)) {
            Digispot_Logger::error( 'GSC Daily ERROR: no access token - ' . $access_token->get_error_message() );
            return $access_token;
        }

        $property = $this->get_selected_property();
        if (!$property) {
            return new WP_Error('no_property', __( 'No GSC property selected', 'digispot-ai' ));
        }

        // GSC finalises data 2-3 days late; yesterday is the newest day worth asking for.
        $end_date   = gmdate('Y-m-d', strtotime('-1 day'));
        $start_date = gmdate('Y-m-d', strtotime('-' . max(1, (int) $days) . ' days'));

        Digispot_Logger::debug( "GSC Daily: fetching $start_date to $end_date" );

        $data = $this->fetch_all_gsc_rows(
            'https://www.googleapis.com/webmasters/v3/sites/' . urlencode($property) . '/searchAnalytics/query',
            array(
                'startDate'  => $start_date,
                'endDate'    => $end_date,
                'dimensions' => array('date', 'page', 'device', 'country'),
            ),
            $access_token
        );

        if (is_wp_error($data)) {
            Digispot_Logger::error( 'GSC Daily ERROR: ' . $data->get_error_message() );
            return $data;
        }

        $table  = $wpdb->prefix . 'digispot_gsc_daily';
        $now    = current_time('mysql');
        $saved  = 0;

        // Several Search Console addresses can share one page key (http/https,
        // www, trailing slash, query strings): add them up, never overwrite.
        $merged = array();
        foreach ($data['rows'] as $row) {
            $keys = isset($row['keys']) ? $row['keys'] : array();
            if (count($keys) < 4) {
                continue;
            }
            list($date, $page, $device, $country) = $keys;
            $grain = array($date, Digispot_URL_Utils::get_slug_key($page), strtolower($device), strtoupper($country));
            $id    = implode("\0", $grain);
            if (!isset($merged[$id])) {
                $merged[$id] = array('grain' => $grain, 'clicks' => 0, 'impressions' => 0, 'position_sum' => 0.0);
            }
            $impressions = (int) ($row['impressions'] ?? 0);
            $merged[$id]['clicks'] += (int) ($row['clicks'] ?? 0);
            $merged[$id]['impressions'] += $impressions;
            // Store the weighted numerator, never the average itself — an
            // average cannot be re-aggregated into a different window.
            $merged[$id]['position_sum'] += (float) ($row['position'] ?? 0) * $impressions;
        }

        foreach ($merged as $m) {
            $result = Digispot_Database_Helper::safe_query(
                "INSERT INTO %i
                    (metric_date, page_key, device, country, clicks, impressions, position_sum, synced_at)
                 VALUES (%s, %s, %s, %s, %d, %d, %f, %s)
                 ON DUPLICATE KEY UPDATE
                    clicks = VALUES(clicks),
                    impressions = VALUES(impressions),
                    position_sum = VALUES(position_sum),
                    synced_at = VALUES(synced_at)",
                $table,
                array_merge($m['grain'], array($m['clicks'], $m['impressions'], $m['position_sum'], $now))
            );

            if ($result !== false) {
                $saved++;
            }
        }

        Digispot_Logger::info( "GSC Daily: upserted $saved rows" );

        // Page-level rows feed content decay; drop the cached insight lists.
        if ($saved > 0 && function_exists('digispot_gsc_flush_all_insight_caches')) {
            digispot_gsc_flush_all_insight_caches();
        }

        return array(
            'status'     => 'success',
            'rows_saved' => $saved,
            'days'       => (int) $days,
            'timestamp'  => $now,
            'partial'    => (string) ($data['partial'] ?? ''),
        );
    }

    /**
     * Sync raw daily QUERY-level rows into digispot_gsc_query_daily.
     *
     * Separate from sync_daily() because query grain is far wider and only
     * needed for striking-distance analysis. Striking distance must be computed
     * per query: a page has no single position, so averaging its queries into a
     * page-level number and filtering 11-20 reports a page ranking #4 and #40
     * as "near page one" when neither query is.
     *
     * @param int $days
     * @return array|WP_Error
     */
    public function sync_query_daily($days = 30) {
        global $wpdb;

        $access_token = $this->oauth->get_access_token('gsc');
        if (is_wp_error($access_token)) {
            return $access_token;
        }

        $property = $this->get_selected_property();
        if (!$property) {
            return new WP_Error('no_property', __( 'No GSC property selected', 'digispot-ai' ));
        }

        $end_date   = gmdate('Y-m-d', strtotime('-1 day'));
        $start_date = gmdate('Y-m-d', strtotime('-' . max(1, (int) $days) . ' days'));

        $data = $this->fetch_all_gsc_rows(
            'https://www.googleapis.com/webmasters/v3/sites/' . urlencode($property) . '/searchAnalytics/query',
            array(
                'startDate'  => $start_date,
                'endDate'    => $end_date,
                'dimensions' => array('date', 'query', 'page', 'device'),
            ),
            $access_token
        );

        if (is_wp_error($data)) {
            Digispot_Logger::error( 'GSC Query Daily ERROR: ' . $data->get_error_message() );
            return $data;
        }

        $table = $wpdb->prefix . 'digispot_gsc_query_daily';
        $now   = current_time('mysql');
        $saved = 0;

        $merged = array(); // Same page key from several addresses: add up (see sync_daily()).
        foreach ($data['rows'] as $row) {
            $keys = isset($row['keys']) ? $row['keys'] : array();
            if (count($keys) < 4) {
                continue;
            }
            list($date, $query, $page, $device) = $keys;
            $grain = array($date, mb_substr($query, 0, 255), Digispot_URL_Utils::get_slug_key($page), strtolower($device));
            $id    = implode("\0", $grain);
            if (!isset($merged[$id])) {
                $merged[$id] = array('grain' => $grain, 'clicks' => 0, 'impressions' => 0, 'position_sum' => 0.0);
            }
            $impressions = (int) ($row['impressions'] ?? 0);
            $merged[$id]['clicks'] += (int) ($row['clicks'] ?? 0);
            $merged[$id]['impressions'] += $impressions;
            $merged[$id]['position_sum'] += (float) ($row['position'] ?? 0) * $impressions;
        }

        foreach ($merged as $m) {
            $result = Digispot_Database_Helper::safe_query(
                "INSERT INTO %i
                    (metric_date, query, page_key, device, clicks, impressions, position_sum, synced_at)
                 VALUES (%s, %s, %s, %s, %d, %d, %f, %s)
                 ON DUPLICATE KEY UPDATE
                    clicks = VALUES(clicks),
                    impressions = VALUES(impressions),
                    position_sum = VALUES(position_sum),
                    synced_at = VALUES(synced_at)",
                $table,
                array_merge($m['grain'], array($m['clicks'], $m['impressions'], $m['position_sum'], $now))
            );

            if ($result !== false) {
                $saved++;
            }
        }

        Digispot_Logger::info( "GSC Query Daily: upserted $saved rows" );

        // New query rows invalidate the query-level insights (opportunity, cannibalization, decay).
        if ($saved > 0 && function_exists('digispot_gsc_flush_all_insight_caches')) {
            digispot_gsc_flush_all_insight_caches();
        }

        if ($saved > 0) {
            /**
             * Fires after query-level Search Console rows were refreshed.
             *
             * @param string $start_date First day fetched (Y-m-d).
             * @param string $end_date   Last day fetched (Y-m-d).
             */
            do_action('digispot_gsc_query_daily_synced', $start_date, $end_date);
        }

        return array(
            'status'     => 'success',
            'rows_saved' => $saved,
            'days'       => (int) $days,
            'timestamp'  => $now,
            'partial'    => (string) ($data['partial'] ?? ''),
        );
    }

    /**
     * Page through a searchAnalytics/query result set with startRow — GSC
     * caps a single response at rowLimit rows, so a large site would
     * silently drop its long-tail pages/keywords without this loop. Shared
     * by every window sync (7d/14d/30d/90d) so none of them undercount on
     * high-volume sites. The shared API client adds 429/backoff/Retry-After
     * handling for the extra calls this incurs.
     *
     * @param string $url          searchAnalytics/query endpoint for the property.
     * @param array  $query_params startDate/endDate/dimensions (rowLimit/startRow added here).
     * @param string $access_token OAuth token.
     * @return array|WP_Error ['rows' => [...]] or WP_Error if the first page fails.
     */
    private function fetch_all_gsc_rows($url, array $query_params, $access_token) {
        $row_limit = 25000;
        $start_row = 0;
        $max_rows = 250000; // hard safety cap (~10 pages) so a runaway can't loop forever
        $all_rows = array();
        $partial  = '';

        while (true) {
            $data = Digispot_Google_API_Client::post_json($url, array_merge($query_params, [
                'rowLimit' => $row_limit,
                'startRow' => $start_row,
            ]), $access_token, 30);

            if (is_wp_error($data)) {
                // If we already collected some rows, save what we have rather
                // than losing the whole sync to a late-page rate limit.
                if (!empty($all_rows)) {
                    Digispot_Logger::warning( 'GSC Sync WARN: paging stopped early (' . $data->get_error_code() . ')' );
                    $partial = $data->get_error_message();
                    break;
                }
                return $data;
            }

            $rows = isset($data['rows']) ? $data['rows'] : array();
            $count = count($rows);
            if ($count > 0) {
                $all_rows = array_merge($all_rows, $rows);
            }
            // Last page reached when GSC returns fewer than rowLimit rows.
            if ($count < $row_limit) {
                break;
            }
            if (count($all_rows) >= $max_rows) {
                $partial = sprintf('stopped at the %d-row safety limit', $max_rows);
                break;
            }
            $start_row += $row_limit;
            // Space successive page requests to stay well under the per-site QPM
            // ceiling (proactive throttle, not just reactive 429 backoff).
            Digispot_Google_API_Client::throttle_gsc_page();
        }

        // partial: why the long tail is missing (saved rows are still real); the
        // sync reports it so the job isn't recorded as complete.
        return array('rows' => $all_rows, 'partial' => $partial);
    }

    /**
     * Save 7-day window metrics
     */
    private function save_7day_metrics($api_data) {
        global $wpdb;

        if (empty($api_data['rows'])) {
            Digispot_Logger::debug( 'GSC Sync: No rows in API data' );
            return 0;
        }

        Digispot_Logger::debug( 'GSC Sync: Processing ' . count($api_data['rows']) . ' rows' );

        // Group by URL and aggregate
        $pages = [];

        foreach ($api_data['rows'] as $row) {
            $url = $row['keys'][0];
            $query = $row['keys'][1]; // Keyword
            $device = $row['keys'][2]; // Device

            if (!isset($pages[$url])) {
                $pages[$url] = [
                    'clicks_total' => 0,
                    'impressions_total' => 0,
                    'ctr_sum' => 0,
                    'position_sum' => 0,
                    'count' => 0,
                    'clicks_mobile' => 0,
                    'clicks_desktop' => 0,
                    'clicks_tablet' => 0,
                    'keywords' => [] // Store top keywords
                ];
            }

            $pages[$url]['clicks_total'] += $row['clicks'];
            $pages[$url]['impressions_total'] += $row['impressions'];
            $pages[$url]['ctr_sum'] += $row['ctr'];
            $pages[$url]['position_sum'] += $row['position'];
            $pages[$url]['count']++;

            // Device breakdown
            if ($device === 'MOBILE') {
                $pages[$url]['clicks_mobile'] += $row['clicks'];
            } elseif ($device === 'DESKTOP') {
                $pages[$url]['clicks_desktop'] += $row['clicks'];
            } elseif ($device === 'TABLET') {
                $pages[$url]['clicks_tablet'] += $row['clicks'];
            }

            // Aggregate keyword data
            $keyword_key = $query;
            if (!isset($pages[$url]['keywords'][$keyword_key])) {
                $pages[$url]['keywords'][$keyword_key] = [
                    'query' => $query,
                    'clicks' => 0,
                    'impressions' => 0,
                    'ctr' => 0,
                    'position' => 0,
                    'count' => 0
                ];
            }

            $pages[$url]['keywords'][$keyword_key]['clicks'] += $row['clicks'];
            $pages[$url]['keywords'][$keyword_key]['impressions'] += $row['impressions'];
            $pages[$url]['keywords'][$keyword_key]['ctr'] += $row['ctr'];
            $pages[$url]['keywords'][$keyword_key]['position'] += $row['position'];
            $pages[$url]['keywords'][$keyword_key]['count']++;
        }

        // Save to database
        $updated = 0;
        foreach ($pages as $url => $metrics) {
            // Use standardized slug extraction for correlation across all data sources
            $url_key = Digispot_URL_Utils::get_slug_key($url);
            $post_id = Digispot_URL_Utils::find_post_id($url, $url_key);

            // Calculate averages
            $avg_ctr = $metrics['count'] > 0 ? ($metrics['ctr_sum'] / $metrics['count']) * 100 : 0;
            $avg_position = $metrics['count'] > 0 ? $metrics['position_sum'] / $metrics['count'] : 0;

            // Get top 10 keywords by clicks
            $top_keywords = array_values($metrics['keywords']);
            usort($top_keywords, function($a, $b) {
                return $b['clicks'] - $a['clicks'];
            });
            $top_keywords = array_slice($top_keywords, 0, 10);

            // Calculate keyword averages
            foreach ($top_keywords as &$kw) {
                $kw['ctr'] = $kw['count'] > 0 ? ($kw['ctr'] / $kw['count']) * 100 : 0;
                $kw['position'] = $kw['count'] > 0 ? $kw['position'] / $kw['count'] : 0;
                unset($kw['count']); // Remove internal counter
            }

            $keywords_json = json_encode($top_keywords);

            $result = Digispot_Database_Helper::safe_query(
                "INSERT INTO %i
                (post_id, url, url_hash,
                 gsc_clicks_7d, gsc_impressions_7d, gsc_ctr_7d, gsc_position_7d,
                 gsc_clicks_mobile_7d, gsc_clicks_desktop_7d, gsc_clicks_tablet_7d,
                 gsc_top_keywords, synced_7d_at)
                VALUES (%d, %s, %s, %d, %d, %f, %f, %d, %d, %d, %s, %s)
                ON DUPLICATE KEY UPDATE
                    gsc_clicks_7d = %d,
                    gsc_impressions_7d = %d,
                    gsc_ctr_7d = %f,
                    gsc_position_7d = %f,
                    gsc_clicks_mobile_7d = %d,
                    gsc_clicks_desktop_7d = %d,
                    gsc_clicks_tablet_7d = %d,
                    gsc_top_keywords = %s,
                    synced_7d_at = %s",
                $this->metrics_table,
                array(
                    $post_id ?: null,
                    $url,
                    $url_key, // Use slug-based key
                    $metrics['clicks_total'],
                    $metrics['impressions_total'],
                    $avg_ctr,
                    $avg_position,
                    $metrics['clicks_mobile'],
                    $metrics['clicks_desktop'],
                    $metrics['clicks_tablet'],
                    $keywords_json,
                    current_time('mysql'),
                    // ON DUPLICATE KEY UPDATE values
                    $metrics['clicks_total'],
                    $metrics['impressions_total'],
                    $avg_ctr,
                    $avg_position,
                    $metrics['clicks_mobile'],
                    $metrics['clicks_desktop'],
                    $metrics['clicks_tablet'],
                    $keywords_json,
                    current_time('mysql')
                )
            );

            if ($result === false) {
                Digispot_Logger::error( "GSC Sync ERROR: Failed to save URL $url - " . $wpdb->last_error );
            } else {
                $updated++;
            }
        }

        Digispot_Logger::info( "GSC Sync: Database save complete. Updated $updated out of " . count($pages) . " pages" );
        return $updated;
    }

    /**
     * Find the page_metrics row ID for a URL, or create a bare row if the
     * page has never appeared in a 7d/14d/30d sync (90d can reach further
     * back than those windows have ever run).
     */
    private function find_or_create_page_metric_row($post_id, $url, $url_key) {
        global $wpdb;
        $existing_id = Digispot_Database_Helper::safe_get_var(
            "SELECT id FROM %i WHERE url_hash = %s",
            $this->metrics_table,
            array($url_key)
        );

        if ($existing_id) {
            return (int) $existing_id;
        }

        Digispot_Database_Helper::safe_query(
            "INSERT INTO %i (post_id, url, url_hash, first_seen) VALUES (%d, %s, %s, %s)",
            $this->metrics_table,
            array($post_id ?: null, $url, $url_key, current_time('mysql'))
        );

        return (int) $wpdb->insert_id;
    }

    /**
     * ============================================
     * REAL API EXAMPLE 4: Fetch Single Page Metrics
     * ============================================
     *
     * Used for on-demand refresh from edit screen
     */
    public function sync_single_page($url, $days = 7) {
        $access_token = $this->oauth->get_access_token('gsc');
        if (is_wp_error($access_token)) {
            return $access_token;
        }

        $property = $this->get_selected_property();
        $end_date = gmdate('Y-m-d', strtotime('-1 day'));
        $start_date = gmdate('Y-m-d', strtotime("-{$days} days"));

        // Filter for specific URL
        $response = wp_remote_post(
            'https://www.googleapis.com/webmasters/v3/sites/' . urlencode($property) . '/searchAnalytics/query',
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ],
                'body' => json_encode([
                    'startDate' => $start_date,
                    'endDate' => $end_date,
                    'dimensions' => ['query', 'device'],
                    'dimensionFilterGroups' => [[
                        'filters' => [[
                            'dimension' => 'page',
                            'operator' => 'equals',
                            'expression' => $url
                        ]]
                    ]],
                    'rowLimit' => 100
                ]),
                'timeout' => 15
            ]
        );

        if (is_wp_error($response)) {
            return $response;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);

        /**
         * REAL API RESPONSE (filtered by page):
         * {
         *   "rows": [
         *     {
         *       "keys": ["best wordpress seo plugin", "MOBILE"],
         *       "clicks": 45,
         *       "impressions": 1200,
         *       "ctr": 0.0375,
         *       "position": 8.2
         *     }
         *   ]
         * }
         */

        return $data;
    }

    /**
     * Get selected GSC property
     */
    /**
     * ============================================
     * BATCH SYNC: For Intelligent Sync Manager
     * ============================================
     *
     * Syncs a specific batch of URLs (chunked processing for large sites)
     *
     * @param array $urls Array of URLs to sync
     * @param string $window Time window (7d or 30d)
     * @return array|WP_Error
     */
    public function sync_batch($urls, $window = '7d') {
        Digispot_Logger::debug( 'GSC Batch Sync: Starting batch of ' . count($urls) . ' URLs' );

        $access_token = $this->oauth->get_access_token('gsc');
        if (is_wp_error($access_token)) {
            return $access_token;
        }

        $property = $this->get_selected_property();
        if (!$property) {
            return new WP_Error('no_property', __( 'No GSC property selected', 'digispot-ai' ));
        }

        // Date range based on window
        $days = $window === '7d' ? 7 : 30;
        $end_date = gmdate('Y-m-d', strtotime('-1 day'));
        $start_date = gmdate('Y-m-d', strtotime("-{$days} days"));

        Digispot_Logger::debug( "GSC Batch: Date range = $start_date to $end_date (window: $window)" );

        // CRITICAL FIX: Don't use URL filters - they're broken in GSC API
        // Instead, fetch all data and filter in PHP (more reliable)
        // URL filters with 'and' groupType require ALL URLs to match (impossible)
        // URL filters with 'or' are not supported by GSC API

        $start_time = microtime(true);

        // API Request WITHOUT URL filtering (fetch all, filter later)
        $response = wp_remote_post(
            'https://www.googleapis.com/webmasters/v3/sites/' . urlencode($property) . '/searchAnalytics/query',
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ],
                'body' => json_encode([
                    'startDate' => $start_date,
                    'endDate' => $end_date,
                    'dimensions' => ['page', 'query', 'device'],
                    'rowLimit' => 25000
                ]),
                'timeout' => 60 // Longer timeout for batches
            ]
        );

        $duration_ms = round((microtime(true) - $start_time) * 1000);

        global $wpdb;
        $log_table = $wpdb->prefix . 'digispot_api_logs';

        if (is_wp_error($response)) {
            Digispot_Logger::error( 'GSC Batch ERROR: ' . $response->get_error_message() );

            // Log failed request
            $wpdb->insert($log_table, [
                'service' => 'gsc',
                'endpoint' => '/searchAnalytics/query',
                'method' => 'POST',
                'request_params' => json_encode(['startDate' => $start_date, 'endDate' => $end_date, 'window' => $window]),
                'status_code' => null,
                'error_message' => $response->get_error_message(),
                'is_success' => 0,
                'duration_ms' => $duration_ms
            ]);

            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if ($status_code !== 200) {
            $api_message = Digispot_Google_API_Client::parse_error_message($body, "GSC API returned status $status_code");
            $is_rate_limited = Digispot_Google_API_Client::is_rate_limited_response($status_code, $body);

            Digispot_Logger::error( "GSC Batch ERROR: Status $status_code — $api_message" );

            $wpdb->insert($log_table, [
                'service' => 'gsc',
                'endpoint' => '/searchAnalytics/query',
                'method' => 'POST',
                'request_params' => json_encode(['startDate' => $start_date, 'endDate' => $end_date, 'window' => $window]),
                'status_code' => $status_code,
                'response_body' => substr($body, 0, 1000),
                'error_message' => $api_message,
                'is_success' => 0,
                'duration_ms' => $duration_ms
            ]);

            if ($is_rate_limited) {
                return new WP_Error('rate_limited', __( 'Google API rate limit exceeded. Try again in 15 minutes.', 'digispot-ai' ), ['status' => $status_code]);
            }

            return new WP_Error('api_error', $api_message, ['status' => $status_code, 'body' => $body]);
        }

        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            Digispot_Logger::error( 'GSC Batch ERROR: JSON decode failed' );

            $wpdb->insert($log_table, [
                'service' => 'gsc',
                'endpoint' => '/searchAnalytics/query',
                'method' => 'POST',
                'request_params' => json_encode(['startDate' => $start_date, 'endDate' => $end_date, 'window' => $window]),
                'status_code' => $status_code,
                'error_message' => 'JSON decode error: ' . json_last_error_msg(),
                'is_success' => 0,
                'duration_ms' => $duration_ms
            ]);

            return new WP_Error('json_error', __( 'Failed to parse GSC API response', 'digispot-ai' ));
        }

        $rows_received = isset($data['rows']) ? count($data['rows']) : 0;

        // Save metrics (reuse existing save method)
        $saved = $window === '7d'
            ? $this->save_7day_metrics($data)
            : $this->save_30day_metrics($data);

        Digispot_Logger::info( "GSC Batch: Saved $saved pages from batch (received $rows_received rows)" );

        // Log successful request
        $wpdb->insert($log_table, [
            'service' => 'gsc',
            'endpoint' => '/searchAnalytics/query',
            'method' => 'POST',
            'request_params' => json_encode([
                'startDate' => $start_date,
                'endDate' => $end_date,
                'window' => $window,
                'dimensions' => ['page', 'query', 'device']
            ]),
            'status_code' => $status_code,
            'response_body' => $rows_received > 0 ? "Received $rows_received rows" : 'Empty response',
            'rows_returned' => $rows_received,
            'rows_saved' => $saved,
            'is_success' => 1,
            'duration_ms' => $duration_ms
        ]);

        return [
            'pages_synced' => $saved,
            'urls_requested' => count($urls),
            'rows_received' => $rows_received
        ];
    }

    private function get_selected_property() {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_google_connections';

        $property = Digispot_Database_Helper::safe_get_var(
            "SELECT selected_property FROM %i WHERE service_type = 'gsc' LIMIT 1",
            $table
        );

        return $property ?: get_site_url();
    }

    /**
     * EXAMPLE: Get metrics for a specific page (for display)
     */
    public function get_page_metrics($url_or_post_id) {
        global $wpdb;

        // Determine if it's a URL or post ID
        if (is_numeric($url_or_post_id)) {
            $row = Digispot_Database_Helper::safe_get_row(
                "SELECT * FROM %i WHERE post_id = %d",
                $this->metrics_table,
                array($url_or_post_id),
                ARRAY_A
            );
        } else {
            $url_hash = md5($url_or_post_id);
            $row = Digispot_Database_Helper::safe_get_row(
                "SELECT * FROM %i WHERE url_hash = %s",
                $this->metrics_table,
                array($url_hash),
                ARRAY_A
            );
        }

        if (!$row) {
            return null;
        }

        // Decode JSON fields
        $row['gsc_top_keywords'] = json_decode($row['gsc_top_keywords'], true);

        return $row;
    }

    /**
     * Get country names from ISO codes
     * Maps 3-letter codes from GSC API to display names
     */
    public static function get_country_names() {
        return [
            'USA' => 'United States',
            'IND' => 'India',
            'GBR' => 'United Kingdom',
            'CAN' => 'Canada',
            'AUS' => 'Australia',
            'DEU' => 'Germany',
            'FRA' => 'France',
            'JPN' => 'Japan',
            'BRA' => 'Brazil',
            'MEX' => 'Mexico',
            'ESP' => 'Spain',
            'ITA' => 'Italy',
            'NLD' => 'Netherlands',
            'SGP' => 'Singapore',
            'CHN' => 'China',
            'KOR' => 'South Korea',
            'POL' => 'Poland',
            'SWE' => 'Sweden',
            'NOR' => 'Norway',
            'DNK' => 'Denmark',
            'FIN' => 'Finland',
            'BEL' => 'Belgium',
            'CHE' => 'Switzerland',
            'AUT' => 'Austria',
            'IRL' => 'Ireland',
            'NZL' => 'New Zealand',
            'ZAF' => 'South Africa',
            'ARG' => 'Argentina',
            'CHL' => 'Chile',
            'COL' => 'Colombia',
            'PRT' => 'Portugal',
            'GRC' => 'Greece',
            'CZE' => 'Czech Republic',
            'ROU' => 'Romania',
            'HUN' => 'Hungary',
            'TUR' => 'Turkey',
            'ISR' => 'Israel',
            'THA' => 'Thailand',
            'MYS' => 'Malaysia',
            'IDN' => 'Indonesia',
            'PHL' => 'Philippines',
            'VNM' => 'Vietnam',
            'PAK' => 'Pakistan',
            'BGD' => 'Bangladesh',
            'EGY' => 'Egypt',
            'SAU' => 'Saudi Arabia',
            'ARE' => 'United Arab Emirates',
            'RUS' => 'Russia',
            'UKR' => 'Ukraine',
            'TWN' => 'Taiwan',
            'HKG' => 'Hong Kong',
            'KEN' => 'Kenya',
            'NGA' => 'Nigeria',
        ];
    }

    /**
     * ============================================
     * NEW: Fetch Daily Time-Series Data from GSC API
     * ============================================
     *
     * Fetches historical performance data directly from GSC API
     * Used when database doesn't have historical snapshots yet
     */
    public function fetch_historical_trends($days = 30) {
        $access_token = $this->oauth->get_access_token('gsc');
        if (is_wp_error($access_token)) {
            return $access_token;
        }

        $property = $this->get_selected_property();
        if (!$property) {
            return new WP_Error('no_property', __( 'No GSC property selected', 'digispot-ai' ));
        }

        // GSC data has 2-3 day lag, so end date is yesterday
        $end_date = gmdate('Y-m-d', strtotime('-1 day'));
        $start_date = gmdate('Y-m-d', strtotime("-{$days} days"));

        Digispot_Logger::debug( "GSC API: Fetching trends from $start_date to $end_date" );

        $response = wp_remote_post(
            'https://www.googleapis.com/webmasters/v3/sites/' . urlencode($property) . '/searchAnalytics/query',
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ],
                'body' => json_encode([
                    'startDate' => $start_date,
                    'endDate' => $end_date,
                    'dimensions' => ['date'], // Group by date for time-series
                    'rowLimit' => 1000
                ]),
                'timeout' => 30
            ]
        );

        if (is_wp_error($response)) {
            Digispot_Logger::error( 'GSC API ERROR: ' . $response->get_error_message() );
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        if ($status_code !== 200) {
            $body = wp_remote_retrieve_body($response);
            Digispot_Logger::error( "GSC API ERROR: Status $status_code, Body: $body" );
            return new WP_Error('api_error', sprintf( /* translators: %s: status code */ __( 'GSC API returned status %s', 'digispot-ai' ), $status_code ));
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);

        if (empty($data['rows'])) {
            Digispot_Logger::debug( 'GSC API: No data returned for date range' );
            return ['rows' => []];
        }

        Digispot_Logger::debug( 'GSC API: Received ' . count($data['rows']) . ' days of data' );

        // Format response to match our database structure
        $formatted_trends = [];
        foreach ($data['rows'] as $row) {
            $formatted_trends[] = [
                'date' => $row['keys'][0],
                'total_clicks' => (int) $row['clicks'],
                'total_impressions' => (int) $row['impressions'],
                'ctr' => round($row['ctr'] * 100, 2),
                'avg_position' => round($row['position'], 2),
                'total_sessions' => 0, // GA4 data not available via this endpoint
                'total_users' => 0
            ];
        }

        return $formatted_trends;
    }
}
