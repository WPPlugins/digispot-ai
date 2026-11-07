<?php
/**
 * Google Analytics 4 Sync Service
 *
 * Fetches and saves GA4 metrics with real API examples
 * Mirrors GSC sync architecture for consistency
 *
 * API Documentation: https://developers.google.com/analytics/devguides/reporting/data/v1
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

class Digispot_GA4_Sync_Service {

    private $oauth;
    private $metrics_table;
    private $property_id;

    public function __construct() {
        global $wpdb;
        $this->oauth = digispot_init_google_oauth();
        $this->metrics_table = $wpdb->prefix . 'digispot_page_metrics';
        require_once plugin_dir_path(__FILE__) . 'class-google-api-client.php';
        $this->property_id = Digispot_Google_API_Client::normalize_ga4_property_id($this->get_selected_property());
    }

    /**
     * ============================================
     * REAL API EXAMPLE 1: Fetch TODAY's Metrics
     * ============================================
     */
    public function sync_today_metrics() {
        Digispot_Logger::info('GA4 Sync: Starting today metrics sync');

        $access_token = $this->oauth->get_access_token('analytics');
        if (is_wp_error($access_token)) {
            Digispot_Logger::error('GA4 Sync: Failed to get access token', [
                'error' => $access_token->get_error_message()
            ]);
            return $access_token;
        }

        if (!$this->property_id) {
            Digispot_Logger::error('GA4 Sync: No property selected');
            return new WP_Error('no_property', __( 'No GA4 property selected', 'digispot-ai' ));
        }

        Digispot_Logger::info('GA4 Sync: Property = ' . $this->property_id);

        $start_time = microtime(true);

        // API Request: Get today's page-level data
        $request_body = [
            'dateRanges' => [[
                'startDate' => 'today',
                'endDate' => 'today'
            ]],
            'dimensions' => [
                ['name' => 'pagePath'],
                ['name' => 'pageTitle']
            ],
            'metrics' => [
                ['name' => 'activeUsers'],
                ['name' => 'sessions'],
                ['name' => 'screenPageViews']
            ],
            'limit' => 10000
        ];

        // Route through the shared client: 429/Retry-After/backoff + retry cap,
        // and returnPropertyQuota for self-governing. Returns decoded body or
        // WP_Error, so the legacy status-code branch below is bypassed on the
        // success/error paths.
        $client_data = Digispot_Google_API_Client::ga4_run_report($this->property_id, $request_body, $access_token, 30);
        $duration_ms = round((microtime(true) - $start_time) * 1000);
        if (is_wp_error($client_data)) {
            Digispot_Logger::error('GA4 Sync: API request failed', [
                'error' => $client_data->get_error_message(),
                'duration_ms' => $duration_ms
            ]);
            $this->log_api_call($request_body, null, $client_data->get_error_message(), false, $duration_ms);
            return $client_data;
        }
        // Synthesize the shape the downstream code expects (200 + body string).
        $response = null;
        $status_code = 200;
        $body = wp_json_encode($client_data);

        Digispot_Logger::info('GA4 Sync: API response received', [
            'status_code' => $status_code,
            'duration_ms' => $duration_ms
        ]);

        if ($status_code !== 200) {
            Digispot_Logger::error('GA4 Sync: API error', [
                'status_code' => $status_code,
                'body' => substr($body, 0, 500)
            ]);
            $this->log_api_call($request_body, $status_code, "HTTP $status_code: " . substr($body, 0, 200), false, $duration_ms);
            return new WP_Error('api_error', sprintf( /* translators: %s: status code */ __( 'GA4 API returned status %s', 'digispot-ai' ), $status_code ), ['body' => $body]);
        }

        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            Digispot_Logger::error('GA4 Sync: JSON decode failed', [
                'error' => json_last_error_msg()
            ]);
            $this->log_api_call($request_body, $status_code, 'JSON decode error', false, $duration_ms);
            return new WP_Error('json_error', __( 'Failed to parse GA4 API response', 'digispot-ai' ));
        }

        $row_count = isset($data['rows']) ? count($data['rows']) : 0;
        Digispot_Logger::info('GA4 Sync: Received ' . $row_count . ' rows from API');

        /**
         * REAL API RESPONSE EXAMPLE:
         * {
         *   "dimensionHeaders": [
         *     {"name": "pagePath"},
         *     {"name": "pageTitle"}
         *   ],
         *   "metricHeaders": [
         *     {"name": "activeUsers", "type": "TYPE_INTEGER"},
         *     {"name": "sessions", "type": "TYPE_INTEGER"},
         *     {"name": "screenPageViews", "type": "TYPE_INTEGER"}
         *   ],
         *   "rows": [
         *     {
         *       "dimensionValues": [
         *         {"value": "/blog/seo-tips"},
         *         {"value": "10 SEO Tips for WordPress"}
         *       ],
         *       "metricValues": [
         *         {"value": "45"}, // activeUsers
         *         {"value": "52"}, // sessions
         *         {"value": "68"}  // pageviews
         *       ]
         *     }
         *   ]
         * }
         */

        $saved = $this->save_today_metrics($data);
        $this->log_api_call($request_body, $status_code, "Saved $saved pages", true, $duration_ms, $row_count, $saved);

        Digispot_Logger::info('GA4 Sync: Today sync completed', [
            'pages_saved' => $saved
        ]);

        return [
            'status' => 'success',
            'pages_updated' => $saved,
            'rows_received' => $row_count,
            'timestamp' => current_time('mysql')
        ];
    }

    /**
     * Save today's GA4 metrics
     */
    private function save_today_metrics($api_data) {
        global $wpdb;

        if (empty($api_data['rows'])) {
            Digispot_Logger::info('GA4 Sync: No rows in API data for today');
            return 0;
        }

        $site_url = get_site_url();
        $updated = 0;

        foreach ($api_data['rows'] as $row) {
            $page_path = $row['dimensionValues'][0]['value'];
            $full_url = $site_url . $page_path;

            // Use standardized slug extraction for correlation across all data sources
            $url_key = Digispot_URL_Utils::get_slug_key($full_url);
            $post_id = Digispot_URL_Utils::find_post_id($full_url, $url_key);

            // Extract metrics
            $users = (int) $row['metricValues'][0]['value'];
            $sessions = (int) $row['metricValues'][1]['value'];
            $pageviews = (int) $row['metricValues'][2]['value'];

            $result = Digispot_Database_Helper::safe_query(
                "INSERT INTO %i
                (post_id, url, url_hash, ga4_users_today, ga4_sessions_today, synced_today_at)
                VALUES (%d, %s, %s, %d, %d, %s)
                ON DUPLICATE KEY UPDATE
                    ga4_users_today = %d,
                    ga4_sessions_today = %d,
                    synced_today_at = %s",
                $this->metrics_table,
                array(
                    $post_id ?: null,
                    $full_url,
                    $url_key,
                    $users,
                    $sessions,
                    current_time('mysql'),
                    // ON DUPLICATE KEY UPDATE values
                    $users,
                    $sessions,
                    current_time('mysql')
                )
            );

            if ($result !== false) {
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * Sync raw daily GA4 rows into digispot_ga4_daily.
     *
     * Mirrors Digispot_GSC_Sync_Service::sync_daily(): requests the `date`
     * dimension so every window is derived from one table rather than
     * re-fetched per window, keeping the KPI cards, device split, geo split and
     * trend line consistent with each other.
     *
     * Stores engagedSessions and userEngagementDuration as COUNTS/SUMS, not the
     * ready-made bounceRate/averageSessionDuration metrics. Those are already
     * averaged by Google over the requested range, so summing them across days
     * or pages would be averaging averages — a 1-session page would weigh as
     * much as a 10,000-session one. The rates are derived at read time instead.
     *
     * @param int $days
     * @return array|WP_Error
     */
    public function sync_daily($days = 90) {
        global $wpdb;

        $access_token = $this->oauth->get_access_token('analytics');
        if (is_wp_error($access_token)) {
            return $access_token;
        }

        if (!$this->property_id) {
            return new WP_Error('no_property', __( 'No GA4 property selected', 'digispot-ai' ));
        }

        $request_body = [
            'dateRanges' => [[
                'startDate' => max(1, (int) $days) . 'daysAgo',
                'endDate'   => 'yesterday',
            ]],
            'dimensions' => [
                ['name' => 'date'],
                ['name' => 'pagePath'],
                ['name' => 'deviceCategory'],
                // countryId returns a stable ISO code; `country` returns a
                // localized display name, which is unsuitable as a key column.
                ['name' => 'countryId'],
            ],
            'metrics' => [
                ['name' => 'activeUsers'],
                ['name' => 'sessions'],
                ['name' => 'screenPageViews'],
                ['name' => 'conversions'],
                ['name' => 'engagedSessions'],
                ['name' => 'userEngagementDuration'],
            ],
            'limit' => 100000,
        ];

        $data = Digispot_Google_API_Client::ga4_run_report($this->property_id, $request_body, $access_token, 60);

        if (is_wp_error($data)) {
            Digispot_Logger::error('GA4 Daily: API request failed', ['error' => $data->get_error_message()]);
            return $data;
        }

        $table = $wpdb->prefix . 'digispot_ga4_daily';
        $now   = current_time('mysql');
        $saved = 0;

        foreach (($data['rows'] ?? []) as $row) {
            $dims = array_column($row['dimensionValues'] ?? [], 'value');
            $mets = array_column($row['metricValues'] ?? [], 'value');

            if (count($dims) < 4 || count($mets) < 6) {
                continue;
            }

            list($date, $page_path, $device, $country) = $dims;

            // GA4 returns YYYYMMDD; the column is a DATE.
            $metric_date = preg_match('/^\d{8}$/', $date)
                ? substr($date, 0, 4) . '-' . substr($date, 4, 2) . '-' . substr($date, 6, 2)
                : $date;

            $result = Digispot_Database_Helper::safe_query(
                "INSERT INTO %i
                    (metric_date, page_key, device, country, users, sessions, pageviews,
                     conversions, engaged_sessions, engagement_time_sum, synced_at)
                 VALUES (%s, %s, %s, %s, %d, %d, %d, %d, %d, %f, %s)
                 ON DUPLICATE KEY UPDATE
                    users = VALUES(users),
                    sessions = VALUES(sessions),
                    pageviews = VALUES(pageviews),
                    conversions = VALUES(conversions),
                    engaged_sessions = VALUES(engaged_sessions),
                    engagement_time_sum = VALUES(engagement_time_sum),
                    synced_at = VALUES(synced_at)",
                $table,
                array(
                    $metric_date,
                    Digispot_URL_Utils::get_slug_key($page_path),
                    strtolower($device),
                    strtoupper(substr((string) $country, 0, 3)),
                    (int) $mets[0],
                    (int) $mets[1],
                    (int) $mets[2],
                    (int) $mets[3],
                    (int) $mets[4],
                    (float) $mets[5],
                    $now,
                )
            );

            if ($result !== false) {
                $saved++;
            }
        }

        Digispot_Logger::info('GA4 Daily: upserted rows', ['rows' => $saved, 'days' => (int) $days]);

        return array(
            'status'     => 'success',
            'rows_saved' => $saved,
            'days'       => (int) $days,
            'timestamp'  => $now,
        );
    }

    /**
     * Sync the channel and city grain into digispot_ga4_dims_daily.
     *
     * Two reports: date x sessionDefaultChannelGroup, and date x city x
     * countryId (top 10,000 rows by sessions). Same metrics as sync_daily so
     * shares and rates agree with the page grain. A failure here is logged
     * and returned; callers treat it as a warning, never a failed sync.
     *
     * @param int $days
     * @return array|WP_Error
     */
    public function sync_dims_daily($days = 90) {
        global $wpdb;

        $access_token = $this->oauth->get_access_token('analytics');
        if (is_wp_error($access_token)) {
            return $access_token;
        }
        if (!$this->property_id) {
            return new WP_Error('no_property', __( 'No GA4 property selected', 'digispot-ai' ));
        }

        $range   = [[
            'startDate' => max(1, (int) $days) . 'daysAgo',
            'endDate'   => 'yesterday',
        ]];
        $metrics = [
            ['name' => 'sessions'],
            ['name' => 'conversions'],
            ['name' => 'engagedSessions'],
        ];
        $reports = [
            'channel' => [
                'dateRanges' => $range,
                'dimensions' => [['name' => 'date'], ['name' => 'sessionDefaultChannelGroup']],
                'metrics'    => $metrics,
                'limit'      => 10000,
            ],
            'city' => [
                'dateRanges' => $range,
                'dimensions' => [['name' => 'date'], ['name' => 'city'], ['name' => 'countryId']],
                'metrics'    => $metrics,
                'orderBys'   => [['metric' => ['metricName' => 'sessions'], 'desc' => true]],
                'limit'      => 10000,
            ],
        ];

        $table = $wpdb->prefix . 'digispot_ga4_dims_daily';
        $now   = current_time('mysql');
        $saved = 0;
        $error = null;

        $flush = function (array &$values) use ($wpdb, $table, &$saved) {
            if (!$values) {
                return;
            }
            // One multi-row upsert per ~500 rows instead of a query per row.
            $sql = "INSERT INTO {$table}
                        (metric_date, dim, dim_value, country, sessions, engaged_sessions, conversions, synced_at)
                    VALUES " . implode(',', $values) . "
                    ON DUPLICATE KEY UPDATE
                        sessions = VALUES(sessions),
                        engaged_sessions = VALUES(engaged_sessions),
                        conversions = VALUES(conversions),
                        synced_at = VALUES(synced_at)";
            if (false !== $wpdb->query($sql)) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every value tuple is built with $wpdb->prepare().
                $saved += count($values);
            }
            $values = array();
        };

        foreach ($reports as $dim => $body) {
            $data = Digispot_Google_API_Client::ga4_run_report($this->property_id, $body, $access_token, 60);
            if (is_wp_error($data)) {
                Digispot_Logger::error('GA4 dims: API request failed', ['dim' => $dim, 'error' => $data->get_error_message()]);
                $error = $data;
                continue;
            }
            $values = array();
            foreach (($data['rows'] ?? []) as $row) {
                $dims = array_column($row['dimensionValues'] ?? [], 'value');
                $mets = array_column($row['metricValues'] ?? [], 'value');
                if (count($dims) < 2 || count($mets) < 3) {
                    continue;
                }
                $date        = (string) $dims[0];
                $metric_date = preg_match('/^\d{8}$/', $date)
                    ? substr($date, 0, 4) . '-' . substr($date, 4, 2) . '-' . substr($date, 6, 2)
                    : $date;
                $value = trim((string) $dims[1]);
                if ('' === $value || '(not set)' === $value) {
                    continue;
                }
                $country  = 'city' === $dim ? strtoupper(substr((string) ($dims[2] ?? ''), 0, 3)) : '';
                $values[] = $wpdb->prepare(
                    '(%s, %s, %s, %s, %d, %d, %d, %s)',
                    $metric_date,
                    $dim,
                    mb_substr($value, 0, 100),
                    $country,
                    (int) $mets[0],
                    (int) $mets[2],
                    (int) $mets[1],
                    $now
                );
                if (count($values) >= 500) {
                    $flush($values);
                }
            }
            $flush($values);
        }

        // Retention: long enough for a year of Overview trends.
        Digispot_Database_Helper::safe_query(
            "DELETE FROM %i WHERE metric_date < DATE_SUB(CURDATE(), INTERVAL 400 DAY)",
            $table
        );

        if ($error && 0 === $saved) {
            return $error;
        }

        Digispot_Logger::info('GA4 dims: upserted rows', ['rows' => $saved, 'days' => (int) $days]);
        if (function_exists('digispot_overview_flush_cache')) {
            digispot_overview_flush_cache();
        }
        return array(
            'status'     => 'success',
            'rows_saved' => $saved,
            'days'       => (int) $days,
            'timestamp'  => $now,
        );
    }

    /**
     * ============================================
     * REAL API EXAMPLE 2: Fetch 7-DAY Window
     * ============================================
     */
    public function sync_7day_window() {
        Digispot_Logger::info('GA4 Sync: Starting 7-day window sync');

        $access_token = $this->oauth->get_access_token('analytics');
        if (is_wp_error($access_token)) {
            Digispot_Logger::error('GA4 Sync: Failed to get access token');
            return $access_token;
        }

        if (!$this->property_id) {
            Digispot_Logger::error('GA4 Sync: No property selected');
            return new WP_Error('no_property', __( 'No GA4 property selected', 'digispot-ai' ));
        }

        $start_time = microtime(true);

        // Fetch comprehensive metrics for last 7 days
        $request_body = [
            'dateRanges' => [[
                'startDate' => '7daysAgo',
                'endDate' => 'yesterday'
            ]],
            'dimensions' => [
                ['name' => 'pagePath'],
                ['name' => 'sessionDefaultChannelGroup'] // Traffic source
            ],
            'metrics' => [
                ['name' => 'activeUsers'],
                ['name' => 'sessions'],
                ['name' => 'screenPageViews'],
                ['name' => 'bounceRate'],
                ['name' => 'averageSessionDuration'],
                ['name' => 'conversions']
            ],
            'limit' => 10000
        ];

        $client_data = Digispot_Google_API_Client::ga4_run_report($this->property_id, $request_body, $access_token, 30);
        $duration_ms = round((microtime(true) - $start_time) * 1000);

        if (is_wp_error($client_data)) {
            Digispot_Logger::error('GA4 Sync: 7d API request failed', [
                'error' => $client_data->get_error_message()
            ]);
            $this->log_api_call($request_body, null, $client_data->get_error_message(), false, $duration_ms);
            return $client_data;
        }

        $data = $client_data;
        $status_code = 200;
        $body = wp_json_encode($client_data);

        if ($status_code !== 200) {
            Digispot_Logger::error('GA4 Sync: 7d API error', [
                'status_code' => $status_code
            ]);
            $this->log_api_call($request_body, $status_code, "HTTP $status_code", false, $duration_ms);
            return new WP_Error('api_error', sprintf( /* translators: %s: status code */ __( 'GA4 API returned status %s', 'digispot-ai' ), $status_code ));
        }

        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            Digispot_Logger::error('GA4 Sync: 7d JSON decode failed');
            $this->log_api_call($request_body, $status_code, 'JSON decode error', false, $duration_ms);
            return new WP_Error('json_error', __( 'Failed to parse GA4 API response', 'digispot-ai' ));
        }

        $row_count = isset($data['rows']) ? count($data['rows']) : 0;
        Digispot_Logger::info('GA4 Sync: Received ' . $row_count . ' rows for 7d window');

        /**
         * REAL API RESPONSE EXAMPLE (with traffic sources):
         * {
         *   "rows": [
         *     {
         *       "dimensionValues": [
         *         {"value": "/blog/seo-tips"},
         *         {"value": "Organic Search"}
         *       ],
         *       "metricValues": [
         *         {"value": "320"},  // activeUsers
         *         {"value": "385"},  // sessions
         *         {"value": "512"},  // pageviews
         *         {"value": "0.42"}, // bounceRate
         *         {"value": "145.5"}, // avgSessionDuration (seconds)
         *         {"value": "8"}     // conversions
         *       ]
         *     }
         *   ]
         * }
         */

        $saved = $this->save_7day_metrics($data);
        $this->log_api_call($request_body, $status_code, "Saved $saved pages", true, $duration_ms, $row_count, $saved);

        Digispot_Logger::info('GA4 Sync: 7d sync completed', [
            'pages_saved' => $saved
        ]);

        return [
            'status' => 'success',
            'pages_updated' => $saved,
            'rows_received' => $row_count,
            'timestamp' => current_time('mysql')
        ];
    }

    /**
     * Save 7-day window metrics with traffic sources
     */
    private function save_7day_metrics($api_data) {
        global $wpdb;

        if (empty($api_data['rows'])) {
            Digispot_Logger::info('GA4 Sync: No rows in 7d API data');
            return 0;
        }

        $site_url = get_site_url();

        // Group by page path
        $pages = [];

        foreach ($api_data['rows'] as $row) {
            $page_path = $row['dimensionValues'][0]['value'];
            $source = $row['dimensionValues'][1]['value']; // Organic Search, Direct, Social, etc.

            if (!isset($pages[$page_path])) {
                $pages[$page_path] = [
                    'users' => 0,
                    'sessions' => 0,
                    'pageviews' => 0,
                    'bounce_rate_sum' => 0,
                    'duration_sum' => 0,
                    'conversions' => 0,
                    'count' => 0,
                    'sources' => []
                ];
            }

            $users = (int) $row['metricValues'][0]['value'];
            $sessions = (int) $row['metricValues'][1]['value'];
            $pageviews = (int) $row['metricValues'][2]['value'];
            $bounce_rate = (float) $row['metricValues'][3]['value'];
            $duration = (float) $row['metricValues'][4]['value'];
            $conversions = (int) $row['metricValues'][5]['value'];

            $pages[$page_path]['users'] += $users;
            $pages[$page_path]['sessions'] += $sessions;
            $pages[$page_path]['pageviews'] += $pageviews;
            $pages[$page_path]['bounce_rate_sum'] += $bounce_rate;
            $pages[$page_path]['duration_sum'] += $duration;
            $pages[$page_path]['conversions'] += $conversions;
            $pages[$page_path]['count']++;

            // Track traffic sources
            if (!isset($pages[$page_path]['sources'][$source])) {
                $pages[$page_path]['sources'][$source] = [
                    'source' => $source,
                    'users' => 0,
                    'sessions' => 0
                ];
            }

            $pages[$page_path]['sources'][$source]['users'] += $users;
            $pages[$page_path]['sources'][$source]['sessions'] += $sessions;
        }

        // Save to database
        $updated = 0;

        foreach ($pages as $page_path => $metrics) {
            $full_url = $site_url . $page_path;

            // Use standardized slug extraction for correlation across all data sources
            $url_key = Digispot_URL_Utils::get_slug_key($full_url);
            $post_id = Digispot_URL_Utils::find_post_id($full_url, $url_key);

            // Calculate averages
            $avg_bounce = $metrics['count'] > 0 ? $metrics['bounce_rate_sum'] / $metrics['count'] : 0;
            $avg_duration = $metrics['count'] > 0 ? $metrics['duration_sum'] / $metrics['count'] : 0;

            // Get top 5 traffic sources
            $top_sources = array_values($metrics['sources']);
            usort($top_sources, function($a, $b) {
                return $b['sessions'] - $a['sessions'];
            });
            $top_sources = array_slice($top_sources, 0, 5);
            $sources_json = json_encode($top_sources);

            $result = Digispot_Database_Helper::safe_query(
                "INSERT INTO %i
                (post_id, url, url_hash,
                 ga4_users_7d, ga4_sessions_7d, ga4_pageviews_7d,
                 ga4_bounce_rate_7d, ga4_avg_duration_7d, ga4_conversions_7d,
                 ga4_top_sources, synced_7d_at)
                VALUES (%d, %s, %s, %d, %d, %d, %f, %d, %d, %s, %s)
                ON DUPLICATE KEY UPDATE
                    ga4_users_7d = %d,
                    ga4_sessions_7d = %d,
                    ga4_pageviews_7d = %d,
                    ga4_bounce_rate_7d = %f,
                    ga4_avg_duration_7d = %d,
                    ga4_conversions_7d = %d,
                    ga4_top_sources = %s,
                    synced_7d_at = %s",
                $this->metrics_table,
                array(
                    $post_id ?: null,
                    $full_url,
                    $url_key,
                    $metrics['users'],
                    $metrics['sessions'],
                    $metrics['pageviews'],
                    $avg_bounce * 100, // Convert to percentage
                    (int) $avg_duration,
                    $metrics['conversions'],
                    $sources_json,
                    current_time('mysql'),
                    // ON DUPLICATE KEY UPDATE values
                    $metrics['users'],
                    $metrics['sessions'],
                    $metrics['pageviews'],
                    $avg_bounce * 100,
                    (int) $avg_duration,
                    $metrics['conversions'],
                    $sources_json,
                    current_time('mysql')
                )
            );

            if ($result !== false) {
                $updated++;
            }
        }

        Digispot_Logger::info('GA4 Sync: 7d database save complete', [
            'updated' => $updated,
            'total_pages' => count($pages)
        ]);

        return $updated;
    }

    /**
     * ============================================
     * NEW: Fetch 14-DAY Window (mirrors GSC)
     * ============================================
     */
    public function sync_14day_window() {
        Digispot_Logger::info('GA4 Sync: Starting 14-day window sync');

        $access_token = $this->oauth->get_access_token('analytics');
        if (is_wp_error($access_token)) {
            Digispot_Logger::error('GA4 Sync: Failed to get access token for 14d');
            return $access_token;
        }

        if (!$this->property_id) {
            Digispot_Logger::error('GA4 Sync: No property selected');
            return new WP_Error('no_property', __( 'No GA4 property selected', 'digispot-ai' ));
        }

        $start_time = microtime(true);

        // Fetch 14-day metrics
        $request_body = [
            'dateRanges' => [[
                'startDate' => '14daysAgo',
                'endDate' => 'yesterday'
            ]],
            'dimensions' => [
                ['name' => 'pagePath']
            ],
            'metrics' => [
                ['name' => 'activeUsers'],
                ['name' => 'sessions'],
                ['name' => 'screenPageViews'],
                ['name' => 'bounceRate'],
                ['name' => 'conversions']
            ],
            'limit' => 10000
        ];

        $response = wp_remote_post(
            "https://analyticsdata.googleapis.com/v1beta/properties/{$this->property_id}:runReport",
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ],
                'body' => json_encode($request_body),
                'timeout' => 30
            ]
        );

        $duration_ms = round((microtime(true) - $start_time) * 1000);

        if (is_wp_error($response)) {
            Digispot_Logger::error('GA4 Sync: 14d API request failed', [
                'error' => $response->get_error_message()
            ]);
            $this->log_api_call($request_body, null, $response->get_error_message(), false, $duration_ms);
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if ($status_code !== 200) {
            Digispot_Logger::error('GA4 Sync: 14d API error', [
                'status_code' => $status_code
            ]);
            $this->log_api_call($request_body, $status_code, "HTTP $status_code", false, $duration_ms);
            return new WP_Error('api_error', sprintf( /* translators: %s: status code */ __( 'GA4 API returned status %s', 'digispot-ai' ), $status_code ));
        }

        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            Digispot_Logger::error('GA4 Sync: 14d JSON decode failed');
            $this->log_api_call($request_body, $status_code, 'JSON decode error', false, $duration_ms);
            return new WP_Error('json_error', __( 'Failed to parse GA4 API response', 'digispot-ai' ));
        }

        $row_count = isset($data['rows']) ? count($data['rows']) : 0;
        Digispot_Logger::info('GA4 Sync: Received ' . $row_count . ' rows for 14d window');

        $saved = $this->save_14day_metrics($data);
        $this->log_api_call($request_body, $status_code, "Saved $saved pages", true, $duration_ms, $row_count, $saved);

        Digispot_Logger::info('GA4 Sync: 14d sync completed', [
            'pages_saved' => $saved
        ]);

        return [
            'status' => 'success',
            'pages_updated' => $saved,
            'rows_received' => $row_count,
            'timestamp' => current_time('mysql')
        ];
    }
















    /**
     * Find the page_metrics row ID for a URL, or create a bare row if the
     * page has never appeared in a 7d/14d/30d sync.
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
     * BATCH SYNC: For Intelligent Sync Manager
     * ============================================
     *
     * Syncs a specific batch of URLs (chunked processing for large sites)
     */
    public function sync_batch($urls, $window = '7d') {
        Digispot_Logger::info('GA4 Batch Sync: Starting batch', [
            'url_count' => count($urls),
            'window' => $window
        ]);

        $access_token = $this->oauth->get_access_token('analytics');
        if (is_wp_error($access_token)) {
            return $access_token;
        }

        if (!$this->property_id) {
            return new WP_Error('no_property', __( 'No GA4 property selected', 'digispot-ai' ));
        }

        // Build dimension filters for specific URLs
        $site_url = get_site_url();
        $page_paths = [];

        foreach ($urls as $url) {
            $path = str_replace($site_url, '', $url);
            if (empty($path)) {
                $path = '/';
            }
            $page_paths[] = $path;
        }

        // Determine date range based on window
        list($start_date, $end_date) = $this->get_date_range($window);

        Digispot_Logger::info('GA4 Batch: Date range', [
            'start' => $start_date,
            'end' => $end_date,
            'window' => $window
        ]);

        // Choose metrics based on window
        $metrics_config = $this->get_metrics_config($window);

        // Build request
        $request_body = [
            'dateRanges' => [[
                'startDate' => $start_date,
                'endDate' => $end_date
            ]],
            'dimensions' => $metrics_config['dimensions'],
            'metrics' => $metrics_config['metrics'],
            'limit' => 10000
        ];

        // NOTE: GA4 API doesn't handle large IN_LIST filters well
        // Fetch all data and filter in PHP (more reliable like GSC does)
        $start_time = microtime(true);

        $response = wp_remote_post(
            "https://analyticsdata.googleapis.com/v1beta/properties/{$this->property_id}:runReport",
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ],
                'body' => json_encode($request_body),
                'timeout' => 60
            ]
        );

        $duration_ms = round((microtime(true) - $start_time) * 1000);

        global $wpdb;
        $log_table = $wpdb->prefix . 'digispot_api_logs';

        if (is_wp_error($response)) {
            Digispot_Logger::error('GA4 Batch: API request failed', [
                'error' => $response->get_error_message()
            ]);

            $wpdb->insert($log_table, [
                'service' => 'ga4',
                'endpoint' => '/runReport',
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

        // Check for rate limiting
        if ($status_code === 429 || $status_code === 403) {
            Digispot_Logger::error('GA4 Batch: Rate limited', [
                'status_code' => $status_code
            ]);

            $wpdb->insert($log_table, [
                'service' => 'ga4',
                'endpoint' => '/runReport',
                'method' => 'POST',
                'request_params' => json_encode(['startDate' => $start_date, 'endDate' => $end_date, 'window' => $window]),
                'status_code' => $status_code,
                'response_body' => substr($body, 0, 1000),
                'error_message' => 'Rate limited',
                'is_success' => 0,
                'duration_ms' => $duration_ms
            ]);

            return new WP_Error('rate_limited', __( 'Google Analytics API rate limit exceeded', 'digispot-ai' ), ['status' => $status_code]);
        }

        if ($status_code !== 200) {
            Digispot_Logger::error('GA4 Batch: API error', [
                'status_code' => $status_code
            ]);

            $wpdb->insert($log_table, [
                'service' => 'ga4',
                'endpoint' => '/runReport',
                'method' => 'POST',
                'request_params' => json_encode(['startDate' => $start_date, 'endDate' => $end_date, 'window' => $window]),
                'status_code' => $status_code,
                'response_body' => substr($body, 0, 1000),
                'error_message' => "HTTP $status_code",
                'is_success' => 0,
                'duration_ms' => $duration_ms
            ]);

            return new WP_Error('api_error', sprintf( /* translators: %s: status code */ __( 'GA4 API returned status %s', 'digispot-ai' ), $status_code ), ['status' => $status_code]);
        }

        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            Digispot_Logger::error('GA4 Batch: JSON decode failed');

            $wpdb->insert($log_table, [
                'service' => 'ga4',
                'endpoint' => '/runReport',
                'method' => 'POST',
                'request_params' => json_encode(['startDate' => $start_date, 'endDate' => $end_date, 'window' => $window]),
                'status_code' => $status_code,
                'error_message' => 'JSON decode error: ' . json_last_error_msg(),
                'is_success' => 0,
                'duration_ms' => $duration_ms
            ]);

            return new WP_Error('json_error', __( 'Failed to parse GA4 API response', 'digispot-ai' ));
        }

        $rows_received = isset($data['rows']) ? count($data['rows']) : 0;

        // Save metrics using appropriate method based on window
        $saved = 0;
        if ($window === 'today') {
            $saved = $this->save_today_metrics($data);
        } elseif ($window === '14d') {
            $saved = $this->save_14day_metrics($data);
        } elseif ($window === '30d') {
            $saved = $this->save_30day_metrics($data);
        } else { // 7d
            $saved = $this->save_7day_metrics($data);
        }

        Digispot_Logger::info('GA4 Batch: Sync completed', [
            'pages_synced' => $saved,
            'rows_received' => $rows_received
        ]);

        // Log successful request
        $wpdb->insert($log_table, [
            'service' => 'ga4',
            'endpoint' => '/runReport',
            'method' => 'POST',
            'request_params' => json_encode([
                'startDate' => $start_date,
                'endDate' => $end_date,
                'window' => $window,
                'dimensions' => $metrics_config['dimensions']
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

    /**
     * ============================================
     * NEW: Fetch Daily Time-Series Data
     * ============================================
     *
     * Fetches historical performance data with date dimension
     * Used for trend charts
     */
    public function fetch_historical_trends($days = 30) {
        Digispot_Logger::info('GA4: Fetching historical trends', [
            'days' => $days
        ]);

        $access_token = $this->oauth->get_access_token('analytics');
        if (is_wp_error($access_token)) {
            return $access_token;
        }

        if (!$this->property_id) {
            return new WP_Error('no_property', __( 'No GA4 property selected', 'digispot-ai' ));
        }

        $end_date = gmdate('Y-m-d', strtotime('-1 day'));
        $start_date = gmdate('Y-m-d', strtotime("-{$days} days"));

        $request_body = [
            'dateRanges' => [[
                'startDate' => $start_date,
                'endDate' => $end_date
            ]],
            'dimensions' => [
                ['name' => 'date'] // Group by date for time-series
            ],
            'metrics' => [
                ['name' => 'activeUsers'],
                ['name' => 'sessions'],
                ['name' => 'screenPageViews']
            ],
            'limit' => 1000
        ];

        $data = Digispot_Google_API_Client::ga4_run_report($this->property_id, $request_body, $access_token, 30);

        if (is_wp_error($data)) {
            Digispot_Logger::error('GA4: Historical trends API failed', [
                'error' => $data->get_error_message()
            ]);
            return $data;
        }

        if (empty($data['rows'])) {
            Digispot_Logger::info('GA4: No historical data returned');
            return ['rows' => []];
        }

        Digispot_Logger::info('GA4: Historical trends fetched', [
            'days_count' => count($data['rows'])
        ]);

        // Format response to match database structure
        $formatted_trends = [];
        foreach ($data['rows'] as $row) {
            $date_str = $row['dimensionValues'][0]['value']; // Format: YYYYMMDD
            $formatted_date = gmdate('Y-m-d', strtotime($date_str));

            $formatted_trends[] = [
                'date' => $formatted_date,
                'total_users' => (int) $row['metricValues'][0]['value'],
                'total_sessions' => (int) $row['metricValues'][1]['value'],
                'total_pageviews' => (int) $row['metricValues'][2]['value']
            ];
        }

        return $formatted_trends;
    }

    /**
     * Get date range for window type
     */
    private function get_date_range($window) {
        if ($window === 'today') {
            return ['today', 'today'];
        } elseif ($window === '14d') {
            return ['14daysAgo', 'yesterday'];
        } elseif ($window === '30d') {
            return ['30daysAgo', 'yesterday'];
        } elseif ($window === '90d') {
            return ['90daysAgo', 'yesterday'];
        } else { // 7d
            return ['7daysAgo', 'yesterday'];
        }
    }

    /**
     * Get metrics configuration based on window type
     */
    private function get_metrics_config($window) {
        if ($window === 'today') {
            return [
                'dimensions' => [
                    ['name' => 'pagePath'],
                    ['name' => 'pageTitle']
                ],
                'metrics' => [
                    ['name' => 'activeUsers'],
                    ['name' => 'sessions'],
                    ['name' => 'screenPageViews']
                ]
            ];
        } elseif ($window === '14d' || $window === '30d') {
            return [
                'dimensions' => [
                    ['name' => 'pagePath']
                ],
                'metrics' => [
                    ['name' => 'activeUsers'],
                    ['name' => 'sessions'],
                    ['name' => 'screenPageViews'],
                    ['name' => 'bounceRate'],
                    ['name' => 'conversions']
                ]
            ];
        } else { // 7d
            return [
                'dimensions' => [
                    ['name' => 'pagePath'],
                    ['name' => 'sessionDefaultChannelGroup']
                ],
                'metrics' => [
                    ['name' => 'activeUsers'],
                    ['name' => 'sessions'],
                    ['name' => 'screenPageViews'],
                    ['name' => 'bounceRate'],
                    ['name' => 'averageSessionDuration'],
                    ['name' => 'conversions']
                ]
            ];
        }
    }

    /**
     * Get selected GA4 property ID
     */
    private function get_selected_property() {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_google_connections';

        $property = Digispot_Database_Helper::safe_get_var(
            "SELECT selected_property FROM %i WHERE service_type = 'analytics' LIMIT 1",
            $table
        );

        // Property format: "properties/123456789"
        if ($property && strpos($property, 'properties/') === 0) {
            return $property;
        }

        return null;
    }







    /**
     * Create GA4 country stats table if it doesn't exist
     */
    private function create_ga4_country_stats_table_if_not_exists() {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_ga4_country_stats';

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `window` ENUM('7d','14d','30d','90d') NOT NULL,
            country_rank TINYINT UNSIGNED NOT NULL COMMENT 'Rank 1-10, 11=Others',
            country_name VARCHAR(100) NOT NULL COMMENT 'Display name from GA4',
            users INT UNSIGNED DEFAULT 0,
            sessions INT UNSIGNED DEFAULT 0,
            pageviews INT UNSIGNED DEFAULT 0,
            bounce_rate DECIMAL(5,2) DEFAULT 0.00 COMMENT 'Bounce rate %',
            percentage DECIMAL(5,2) DEFAULT 0.00 COMMENT 'Percentage of total sessions',
            synced_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY idx_window_rank (`window`, country_rank),
            KEY idx_window (`window`),
            KEY idx_rank (country_rank),
            KEY idx_synced (synced_at)
        ) $charset_collate ENGINE=InnoDB;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);

        Digispot_Logger::info('GA4: Country stats table created/verified');
    }




    /**
     * Sync device breakdown for a specific time window
     */
    private function sync_device_window($window, $access_token) {
        global $wpdb;
        $device_table = $wpdb->prefix . 'digispot_ga4_device_stats';

        list($start_date, $end_date) = $this->get_date_range($window);

        $request_body = [
            'dateRanges' => [[
                'startDate' => $start_date,
                'endDate' => $end_date
            ]],
            'dimensions' => [
                ['name' => 'deviceCategory']
            ],
            'metrics' => [
                ['name' => 'activeUsers'],
                ['name' => 'sessions'],
                ['name' => 'screenPageViews'],
                ['name' => 'bounceRate']
            ],
            'limit' => 10
        ];

        $data = Digispot_Google_API_Client::ga4_run_report($this->property_id, $request_body, $access_token, 30);

        if (is_wp_error($data)) {
            Digispot_Logger::error('GA4 Device Sync: API request failed', [
                'window' => $window,
                'error' => $data->get_error_message()
            ]);
            if ($data->get_error_code() === 'rate_limited') {
                return ['error' => $data->get_error_message(), 'rate_limited' => true];
            }
            return ['error' => $data->get_error_message()];
        }

        if (empty($data['rows'])) {
            Digispot_Logger::info('GA4 Device Sync: No data for ' . $window . ' window');
            return ['devices_saved' => 0];
        }

        $total_sessions = array_sum(array_map(function ($row) {
            return (int) $row['metricValues'][1]['value'];
        }, $data['rows']));

        $this->create_ga4_device_stats_table_if_not_exists();

        Digispot_Database_Helper::safe_query(
            "DELETE FROM %i WHERE `window` = %s",
            $device_table,
            array($window)
        );

        $saved = 0;

        foreach ($data['rows'] as $row) {
            $device_category = strtolower($row['dimensionValues'][0]['value']); // mobile, desktop, tablet
            $users = (int) $row['metricValues'][0]['value'];
            $sessions = (int) $row['metricValues'][1]['value'];
            $pageviews = (int) $row['metricValues'][2]['value'];
            $bounce_rate = (float) $row['metricValues'][3]['value'];
            $percentage = $total_sessions > 0 ? ($sessions / $total_sessions) * 100 : 0;

            $result = $wpdb->insert(
                $device_table,
                [
                    'window' => $window,
                    'device_category' => $device_category,
                    'users' => $users,
                    'sessions' => $sessions,
                    'pageviews' => $pageviews,
                    'bounce_rate' => round($bounce_rate * 100, 2),
                    'percentage' => round($percentage, 2),
                    'synced_at' => current_time('mysql')
                ],
                ['%s', '%s', '%d', '%d', '%d', '%f', '%f', '%s']
            );

            if ($result) {
                $saved++;
            }
        }

        Digispot_Logger::info('GA4 Device Sync: Saved ' . $saved . ' devices for ' . $window . ' window');

        return ['devices_saved' => $saved];
    }

    /**
     * Create GA4 device stats table if it doesn't exist
     */
    private function create_ga4_device_stats_table_if_not_exists() {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_ga4_device_stats';

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `window` ENUM('7d','14d','30d','90d') NOT NULL,
            device_category VARCHAR(20) NOT NULL COMMENT 'mobile, desktop, tablet',
            users INT UNSIGNED DEFAULT 0,
            sessions INT UNSIGNED DEFAULT 0,
            pageviews INT UNSIGNED DEFAULT 0,
            bounce_rate DECIMAL(5,2) DEFAULT 0.00 COMMENT 'Bounce rate %',
            percentage DECIMAL(5,2) DEFAULT 0.00 COMMENT 'Percentage of total sessions',
            synced_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY idx_window_device (`window`, device_category),
            KEY idx_window (`window`),
            KEY idx_synced (synced_at)
        ) $charset_collate ENGINE=InnoDB;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);

        Digispot_Logger::info('GA4: Device stats table created/verified');
    }




    /**
     * Create GA4 daily trends table if it doesn't exist
     */
    private function create_ga4_daily_trends_table_if_not_exists() {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_ga4_daily_trends';

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            metric_date DATE NOT NULL,
            users INT UNSIGNED DEFAULT 0,
            sessions INT UNSIGNED DEFAULT 0,
            pageviews INT UNSIGNED DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY idx_metric_date (metric_date)
        ) $charset_collate ENGINE=InnoDB;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);

        Digispot_Logger::info('GA4: Daily trends table created/verified');
    }

    /**
     * Full sync: 7d page metrics, 14d/30d metrics, 90d (additive,
     * page_metrics_ext), country stats, device stats, and 90 days of daily
     * trends. Used by force-sync and first-connect, so every widget has data
     * in one pass instead of waiting on staggered cron.
     *
     * Stops at the first step that hits a Google rate limit and returns
     * whatever completed, rather than failing the whole sync.
     *
     * @return array|WP_Error ['status'=>'success', 'steps'=>[...]] or
     *                        WP_Error('rate_limited', ..., ['steps'=>[...]])
     */
    public function sync_all($backfill_days = 90) {
        $steps = [];

        // One dated backfill populates every window and every breakdown —
        // KPI cards, device split, geo split and the trend line all derive
        // from these rows, so they cannot disagree with each other.
        $daily = $this->sync_daily($backfill_days);
        if (is_wp_error($daily)) {
            if ($daily->get_error_code() === 'rate_limited') {
                return new WP_Error('rate_limited', $daily->get_error_message(), ['steps' => $steps]);
            }
            return $daily;
        }
        $steps['daily'] = $daily;

        // Channel and city grain for the Overview. Never fails the sync.
        $dims = $this->sync_dims_daily($backfill_days);
        if (is_wp_error($dims)) {
            Digispot_Logger::error('GA4 Sync WARN: dims step failed; continuing', ['error' => $dims->get_error_message()]);
        } else {
            $steps['dims'] = $dims;
        }

        // Traffic-channel breakdown still needs its own call: the channel
        // dimension isn't part of the daily grain (it would multiply rows for
        // one widget), so it keeps a dedicated 7d sync.
        $seven_day = $this->sync_7day_window();
        if (is_wp_error($seven_day)) {
            Digispot_Logger::error('GA4 Sync WARN: 7d channel step failed; continuing', ['error' => $seven_day->get_error_message()]);
        } else {
            $steps['7d_channels'] = $seven_day;
        }

        return [
            'status' => 'success',
            'steps' => $steps,
            'timestamp' => current_time('mysql')
        ];
    }

    /**
     * Log API call to database
     */
    private function log_api_call($request_params, $status_code, $message, $is_success, $duration_ms, $rows_returned = 0, $rows_saved = 0) {
        global $wpdb;
        $log_table = $wpdb->prefix . 'digispot_api_logs';

        $wpdb->insert($log_table, [
            'service' => 'ga4',
            'endpoint' => '/runReport',
            'method' => 'POST',
            'request_params' => json_encode($request_params),
            'status_code' => $status_code,
            'response_body' => substr($message, 0, 1000),
            'rows_returned' => $rows_returned,
            'rows_saved' => $rows_saved,
            'error_message' => $is_success ? null : $message,
            'is_success' => $is_success ? 1 : 0,
            'duration_ms' => $duration_ms
        ]);
    }
}
