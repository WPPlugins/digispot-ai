<?php
/**
 * Google Business Profile Sync Service
 *
 * Fetches and saves GBP metrics with real API examples
 *
 * API Documentation:
 * - Metrics: https://developers.google.com/my-business/reference/performance/rest/v1/locations/getDailyMetricsTimeSeries
 * - Reviews: https://developers.google.com/my-business/reference/businessinformation/rest/v1/accounts.locations.reviews/list
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_GBP_Sync_Service {

    private $oauth;
    private $business_table;
    private $location_name;

    public function __construct() {
        global $wpdb;
        $this->oauth = digispot_init_google_oauth();
        $this->business_table = $wpdb->prefix . 'digispot_business_metrics';
        $this->location_name = $this->get_selected_location();
    }

    /**
     * ============================================
     * REAL API EXAMPLE 1: Fetch TODAY's Metrics
     * ============================================
     */
    public function sync_today_metrics() {
        // businessprofileperformance scope isn't authorized on this OAuth
        // client's consent screen, so this endpoint always 403s. Short-circuit
        // rather than burn an API call that can never succeed.
        return new WP_Error('scope_not_authorized', __( 'GBP performance metrics require the businessprofileperformance scope, which is not yet authorized', 'digispot-ai' ));

        $access_token = $this->oauth->get_access_token('gbp');
        if (is_wp_error($access_token)) {
            return $access_token;
        }

        if (!$this->location_name) {
            return new WP_Error('no_location', __( 'No GBP location selected', 'digispot-ai' ));
        }

        $today = gmdate('Y-m-d');

        // API Request: Get today's daily metrics
        $response = wp_remote_post(
            "https://businessprofileperformance.googleapis.com/v1/{$this->location_name}:fetchMultiDailyMetricsTimeSeries",
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ],
                'body' => json_encode([
                    'dailyMetrics' => [
                        'BUSINESS_IMPRESSIONS_DESKTOP_MAPS',
                        'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH',
                        'BUSINESS_IMPRESSIONS_MOBILE_MAPS',
                        'BUSINESS_IMPRESSIONS_MOBILE_SEARCH',
                        'CALL_CLICKS',
                        'WEBSITE_CLICKS',
                        'BUSINESS_DIRECTION_REQUESTS'
                    ],
                    'dailyRange' => [
                        'startDate' => [
                            'year' => (int) gmdate('Y'),
                            'month' => (int) gmdate('m'),
                            'day' => (int) gmdate('d')
                        ],
                        'endDate' => [
                            'year' => (int) gmdate('Y'),
                            'month' => (int) gmdate('m'),
                            'day' => (int) gmdate('d')
                        ]
                    ]
                ]),
                'timeout' => 15
            ]
        );

        if (is_wp_error($response)) {
            return $response;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);

        /**
         * REAL API RESPONSE EXAMPLE:
         * {
         *   "multiDailyMetricTimeSeries": [
         *     {
         *       "dailyMetric": "BUSINESS_IMPRESSIONS_DESKTOP_MAPS",
         *       "dailyMetricTimeSeries": {
         *         "timeSeries": {
         *           "datedValues": [
         *             {
         *               "date": {"year": 2025, "month": 1, "day": 15},
         *               "value": "45"
         *             }
         *           ]
         *         }
         *       }
         *     },
         *     {
         *       "dailyMetric": "BUSINESS_IMPRESSIONS_MOBILE_MAPS",
         *       "dailyMetricTimeSeries": {
         *         "timeSeries": {
         *           "datedValues": [
         *             {
         *               "date": {"year": 2025, "month": 1, "day": 15},
         *               "value": "128"
         *             }
         *           ]
         *         }
         *       }
         *     },
         *     {
         *       "dailyMetric": "CALL_CLICKS",
         *       "dailyMetricTimeSeries": {
         *         "timeSeries": {
         *           "datedValues": [
         *             {
         *               "date": {"year": 2025, "month": 1, "day": 15},
         *               "value": "8"
         *             }
         *           ]
         *         }
         *       }
         *     },
         *     {
         *       "dailyMetric": "WEBSITE_CLICKS",
         *       "dailyMetricTimeSeries": {
         *         "timeSeries": {
         *           "datedValues": [
         *             {
         *               "date": {"year": 2025, "month": 1, "day": 15},
         *               "value": "23"
         *             }
         *           ]
         *         }
         *       }
         *     }
         *   ]
         * }
         */

        $saved = $this->save_today_metrics($data);

        return [
            'status' => 'success',
            'location' => $this->location_name,
            'metrics_saved' => $saved
        ];
    }

    /**
     * Parse and save today's GBP metrics
     */
    private function save_today_metrics($api_data) {
        global $wpdb;

        if (empty($api_data['multiDailyMetricTimeSeries'])) {
            return false;
        }

        $metrics = [
            'views' => 0,
            'search_views' => 0,
            'maps_views' => 0,
            'calls' => 0,
            'directions' => 0,
            'website_clicks' => 0
        ];

        // Parse the complex API response
        foreach ($api_data['multiDailyMetricTimeSeries'] as $series) {
            $metric_type = $series['dailyMetric'];
            $values = $series['dailyMetricTimeSeries']['timeSeries']['datedValues'] ?? [];

            if (empty($values)) {
                continue;
            }

            $value = (int) $values[0]['value'];

            // Map API metrics to our schema
            switch ($metric_type) {
                case 'BUSINESS_IMPRESSIONS_DESKTOP_MAPS':
                case 'BUSINESS_IMPRESSIONS_MOBILE_MAPS':
                    $metrics['maps_views'] += $value;
                    $metrics['views'] += $value;
                    break;

                case 'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH':
                case 'BUSINESS_IMPRESSIONS_MOBILE_SEARCH':
                    $metrics['search_views'] += $value;
                    $metrics['views'] += $value;
                    break;

                case 'CALL_CLICKS':
                    $metrics['calls'] = $value;
                    break;

                case 'BUSINESS_DIRECTION_REQUESTS':
                    $metrics['directions'] = $value;
                    break;

                case 'WEBSITE_CLICKS':
                    $metrics['website_clicks'] = $value;
                    break;
            }
        }

        // Save to business_metrics table (GBP is business-level, NOT page-level)
        $total_actions = $metrics['calls'] + $metrics['directions'] + $metrics['website_clicks'];

        // Get location title for display
        $location_title = get_option('digispot_gbp_location_title', '');

        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$this->business_table}
            (location_name, location_title, gbp_views_today, gbp_actions_today,
             gbp_phone_calls_today, gbp_directions_today, gbp_website_clicks_today, synced_today_at)
            VALUES (%s, %s, %d, %d, %d, %d, %d, %s)
            ON DUPLICATE KEY UPDATE
                gbp_views_today = %d,
                gbp_actions_today = %d,
                gbp_phone_calls_today = %d,
                gbp_directions_today = %d,
                gbp_website_clicks_today = %d,
                synced_today_at = %s",
            $this->location_name,
            $location_title,
            $metrics['views'],
            $total_actions,
            $metrics['calls'],
            $metrics['directions'],
            $metrics['website_clicks'],
            current_time('mysql'),
            // ON DUPLICATE KEY UPDATE values
            $metrics['views'],
            $total_actions,
            $metrics['calls'],
            $metrics['directions'],
            $metrics['website_clicks'],
            current_time('mysql')
        ));

        return $result !== false;
    }

    /**
     * ============================================
     * REAL API EXAMPLE 2: Fetch 7-DAY Window
     * ============================================
     */
    public function sync_7day_window() {
        // businessprofileperformance scope isn't authorized on this OAuth
        // client's consent screen, so this endpoint always 403s. Short-circuit
        // rather than burn an API call that can never succeed.
        return new WP_Error('scope_not_authorized', __( 'GBP performance metrics require the businessprofileperformance scope, which is not yet authorized', 'digispot-ai' ));

        $access_token = $this->oauth->get_access_token('gbp');
        if (is_wp_error($access_token)) {
            return $access_token;
        }

        // Date range: last 7 days
        $end_date = strtotime('-1 day');
        $start_date = strtotime('-7 days');

        $response = wp_remote_post(
            "https://businessprofileperformance.googleapis.com/v1/{$this->location_name}:fetchMultiDailyMetricsTimeSeries",
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ],
                'body' => json_encode([
                    'dailyMetrics' => [
                        'BUSINESS_IMPRESSIONS_DESKTOP_MAPS',
                        'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH',
                        'BUSINESS_IMPRESSIONS_MOBILE_MAPS',
                        'BUSINESS_IMPRESSIONS_MOBILE_SEARCH',
                        'CALL_CLICKS',
                        'WEBSITE_CLICKS',
                        'BUSINESS_DIRECTION_REQUESTS'
                    ],
                    'dailyRange' => [
                        'startDate' => [
                            'year' => (int) gmdate('Y', $start_date),
                            'month' => (int) gmdate('m', $start_date),
                            'day' => (int) gmdate('d', $start_date)
                        ],
                        'endDate' => [
                            'year' => (int) gmdate('Y', $end_date),
                            'month' => (int) gmdate('m', $end_date),
                            'day' => (int) gmdate('d', $end_date)
                        ]
                    ]
                ]),
                'timeout' => 15
            ]
        );

        if (is_wp_error($response)) {
            return $response;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        $saved = $this->save_7day_metrics($data);

        return [
            'status' => 'success',
            'metrics_saved' => $saved
        ];
    }

    /**
     * Save 7-day GBP metrics
     */
    private function save_7day_metrics($api_data) {
        global $wpdb;

        if (empty($api_data['multiDailyMetricTimeSeries'])) {
            return false;
        }

        $metrics = [
            'views' => 0,
            'search_views' => 0,
            'maps_views' => 0,
            'calls' => 0,
            'directions' => 0,
            'website_clicks' => 0
        ];

        // Aggregate all days
        foreach ($api_data['multiDailyMetricTimeSeries'] as $series) {
            $metric_type = $series['dailyMetric'];
            $values = $series['dailyMetricTimeSeries']['timeSeries']['datedValues'] ?? [];

            foreach ($values as $dated_value) {
                $value = (int) $dated_value['value'];

                switch ($metric_type) {
                    case 'BUSINESS_IMPRESSIONS_DESKTOP_MAPS':
                    case 'BUSINESS_IMPRESSIONS_MOBILE_MAPS':
                        $metrics['maps_views'] += $value;
                        $metrics['views'] += $value;
                        break;

                    case 'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH':
                    case 'BUSINESS_IMPRESSIONS_MOBILE_SEARCH':
                        $metrics['search_views'] += $value;
                        $metrics['views'] += $value;
                        break;

                    case 'CALL_CLICKS':
                        $metrics['calls'] += $value;
                        break;

                    case 'BUSINESS_DIRECTION_REQUESTS':
                        $metrics['directions'] += $value;
                        break;

                    case 'WEBSITE_CLICKS':
                        $metrics['website_clicks'] += $value;
                        break;
                }
            }
        }

        // Save to business_metrics table (business-level data)
        $location_title = get_option('digispot_gbp_location_title', '');
        $total_actions = $metrics['calls'] + $metrics['directions'] + $metrics['website_clicks'];

        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$this->business_table}
            (location_name, location_title,
             gbp_views_7d, gbp_search_views_7d, gbp_maps_views_7d,
             gbp_phone_calls_7d, gbp_directions_7d, gbp_website_clicks_7d, gbp_actions_7d,
             synced_7d_at)
            VALUES (%s, %s, %d, %d, %d, %d, %d, %d, %d, %s)
            ON DUPLICATE KEY UPDATE
                gbp_views_7d = %d,
                gbp_search_views_7d = %d,
                gbp_maps_views_7d = %d,
                gbp_phone_calls_7d = %d,
                gbp_directions_7d = %d,
                gbp_website_clicks_7d = %d,
                gbp_actions_7d = %d,
                synced_7d_at = %s",
            $this->location_name,
            $location_title,
            $metrics['views'],
            $metrics['search_views'],
            $metrics['maps_views'],
            $metrics['calls'],
            $metrics['directions'],
            $metrics['website_clicks'],
            $total_actions,
            current_time('mysql'),
            // ON DUPLICATE KEY UPDATE values
            $metrics['views'],
            $metrics['search_views'],
            $metrics['maps_views'],
            $metrics['calls'],
            $metrics['directions'],
            $metrics['website_clicks'],
            $total_actions,
            current_time('mysql')
        ));

        return $result !== false;
    }

    /**
     * ============================================
     * REAL API EXAMPLE 3: Fetch 30-DAY Window (includes 14d)
     * ============================================
     *
     * This runs daily to update 14d and 30d columns efficiently
     * Makes 2 API calls to fetch both windows in one job
     */
    public function sync_30day_window() {
        // businessprofileperformance scope isn't authorized on this OAuth
        // client's consent screen, so this endpoint always 403s. Short-circuit
        // rather than burn an API call that can never succeed.
        return new WP_Error('scope_not_authorized', __( 'GBP performance metrics require the businessprofileperformance scope, which is not yet authorized', 'digispot-ai' ));

        Digispot_Logger::debug( 'GBP Sync: Starting 30-day window sync (includes 14d)' );

        $access_token = $this->oauth->get_access_token('gbp');
        if (is_wp_error($access_token)) {
            Digispot_Logger::error( 'GBP Sync ERROR: Failed to get access token - ' . $access_token->get_error_message() );
            return $access_token;
        }

        if (!$this->location_name) {
            Digispot_Logger::error( 'GBP Sync ERROR: No location selected' );
            return new WP_Error('no_location', __( 'No GBP location selected', 'digispot-ai' ));
        }

        Digispot_Logger::debug( 'GBP Sync: Location = ' . $this->location_name );

        // ============================================
        // CALL 1: Fetch 14-day window
        // ============================================
        $end_date = strtotime('-1 day'); // Yesterday (GBP has 1-day lag)
        $start_date_14d = strtotime('-14 days');

        Digispot_Logger::debug( "GBP Sync: Fetching 14d window" );

        $response_14d = wp_remote_post(
            "https://businessprofileperformance.googleapis.com/v1/{$this->location_name}:fetchMultiDailyMetricsTimeSeries",
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ],
                'body' => json_encode([
                    'dailyMetrics' => [
                        'BUSINESS_IMPRESSIONS_DESKTOP_MAPS',
                        'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH',
                        'BUSINESS_IMPRESSIONS_MOBILE_MAPS',
                        'BUSINESS_IMPRESSIONS_MOBILE_SEARCH',
                        'CALL_CLICKS',
                        'WEBSITE_CLICKS',
                        'BUSINESS_DIRECTION_REQUESTS'
                    ],
                    'dailyRange' => [
                        'startDate' => [
                            'year' => (int) gmdate('Y', $start_date_14d),
                            'month' => (int) gmdate('m', $start_date_14d),
                            'day' => (int) gmdate('d', $start_date_14d)
                        ],
                        'endDate' => [
                            'year' => (int) gmdate('Y', $end_date),
                            'month' => (int) gmdate('m', $end_date),
                            'day' => (int) gmdate('d', $end_date)
                        ]
                    ]
                ]),
                'timeout' => 30
            ]
        );

        if (is_wp_error($response_14d)) {
            Digispot_Logger::error( 'GBP Sync ERROR: 14d API request failed - ' . $response_14d->get_error_message() );
            return $response_14d;
        }

        $status_code_14d = wp_remote_retrieve_response_code($response_14d);
        $body_14d = wp_remote_retrieve_body($response_14d);
        Digispot_Logger::debug( "GBP Sync: 14d API response status = $status_code_14d" );

        if ($status_code_14d !== 200) {
            Digispot_Logger::error( "GBP Sync ERROR: 14d API returned status $status_code_14d. Body: $body_14d" );
            return new WP_Error('api_error', sprintf( /* translators: %s: status code 14d */ __( 'GBP API returned status %s', 'digispot-ai' ), $status_code_14d ), ['body' => $body_14d]);
        }

        $data_14d = json_decode($body_14d, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            Digispot_Logger::error( 'GBP Sync ERROR: 14d JSON decode failed - ' . json_last_error_msg() );
            return new WP_Error('json_error', __( 'Failed to parse GBP 14d API response', 'digispot-ai' ));
        }

        // Save 14-day data
        $saved_14d = $this->save_14day_metrics($data_14d);
        Digispot_Logger::info( "GBP Sync: Saved 14d metrics - success: " . ($saved_14d ? 'yes' : 'no') );

        // ============================================
        // CALL 2: Fetch 30-day window
        // ============================================
        $start_date_30d = strtotime('-30 days');
        Digispot_Logger::debug( "GBP Sync: Fetching 30d window" );

        $response_30d = wp_remote_post(
            "https://businessprofileperformance.googleapis.com/v1/{$this->location_name}:fetchMultiDailyMetricsTimeSeries",
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ],
                'body' => json_encode([
                    'dailyMetrics' => [
                        'BUSINESS_IMPRESSIONS_DESKTOP_MAPS',
                        'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH',
                        'BUSINESS_IMPRESSIONS_MOBILE_MAPS',
                        'BUSINESS_IMPRESSIONS_MOBILE_SEARCH',
                        'CALL_CLICKS',
                        'WEBSITE_CLICKS',
                        'BUSINESS_DIRECTION_REQUESTS'
                    ],
                    'dailyRange' => [
                        'startDate' => [
                            'year' => (int) gmdate('Y', $start_date_30d),
                            'month' => (int) gmdate('m', $start_date_30d),
                            'day' => (int) gmdate('d', $start_date_30d)
                        ],
                        'endDate' => [
                            'year' => (int) gmdate('Y', $end_date),
                            'month' => (int) gmdate('m', $end_date),
                            'day' => (int) gmdate('d', $end_date)
                        ]
                    ]
                ]),
                'timeout' => 30
            ]
        );

        if (is_wp_error($response_30d)) {
            Digispot_Logger::error( 'GBP Sync ERROR: 30d API request failed - ' . $response_30d->get_error_message() );
            return $response_30d;
        }

        $status_code_30d = wp_remote_retrieve_response_code($response_30d);
        $body_30d = wp_remote_retrieve_body($response_30d);
        Digispot_Logger::debug( "GBP Sync: 30d API response status = $status_code_30d" );

        if ($status_code_30d !== 200) {
            Digispot_Logger::error( "GBP Sync ERROR: 30d API returned status $status_code_30d. Body: $body_30d" );
            return new WP_Error('api_error', sprintf( /* translators: %s: status code 30d */ __( 'GBP API returned status %s', 'digispot-ai' ), $status_code_30d ), ['body' => $body_30d]);
        }

        $data_30d = json_decode($body_30d, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            Digispot_Logger::error( 'GBP Sync ERROR: 30d JSON decode failed - ' . json_last_error_msg() );
            return new WP_Error('json_error', __( 'Failed to parse GBP 30d API response', 'digispot-ai' ));
        }

        // Save 30-day data
        $saved_30d = $this->save_30day_metrics($data_30d);
        Digispot_Logger::info( "GBP Sync: Saved 30d metrics - success: " . ($saved_30d ? 'yes' : 'no') );

        return [
            'status' => 'success',
            'metrics_14d' => $saved_14d,
            'metrics_30d' => $saved_30d,
            'timestamp' => current_time('mysql')
        ];
    }

    /**
     * Save 14-day GBP metrics
     */
    private function save_14day_metrics($api_data) {
        global $wpdb;

        if (empty($api_data['multiDailyMetricTimeSeries'])) {
            Digispot_Logger::debug( 'GBP Sync: No 14d data in API response' );
            return false;
        }

        $metrics = [
            'views' => 0,
            'search_views' => 0,
            'maps_views' => 0,
            'calls' => 0,
            'directions' => 0,
            'website_clicks' => 0
        ];

        // Aggregate all days
        foreach ($api_data['multiDailyMetricTimeSeries'] as $series) {
            $metric_type = $series['dailyMetric'];
            $values = $series['dailyMetricTimeSeries']['timeSeries']['datedValues'] ?? [];

            foreach ($values as $dated_value) {
                $value = (int) $dated_value['value'];

                switch ($metric_type) {
                    case 'BUSINESS_IMPRESSIONS_DESKTOP_MAPS':
                    case 'BUSINESS_IMPRESSIONS_MOBILE_MAPS':
                        $metrics['maps_views'] += $value;
                        $metrics['views'] += $value;
                        break;

                    case 'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH':
                    case 'BUSINESS_IMPRESSIONS_MOBILE_SEARCH':
                        $metrics['search_views'] += $value;
                        $metrics['views'] += $value;
                        break;

                    case 'CALL_CLICKS':
                        $metrics['calls'] += $value;
                        break;

                    case 'BUSINESS_DIRECTION_REQUESTS':
                        $metrics['directions'] += $value;
                        break;

                    case 'WEBSITE_CLICKS':
                        $metrics['website_clicks'] += $value;
                        break;
                }
            }
        }

        // Save to business_metrics table
        $location_title = get_option('digispot_gbp_location_title', '');
        $total_actions = $metrics['calls'] + $metrics['directions'] + $metrics['website_clicks'];

        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$this->business_table}
            (location_name, location_title,
             gbp_views_14d, gbp_search_views_14d, gbp_maps_views_14d,
             gbp_phone_calls_14d, gbp_directions_14d, gbp_website_clicks_14d, gbp_actions_14d,
             synced_14d_at)
            VALUES (%s, %s, %d, %d, %d, %d, %d, %d, %d, %s)
            ON DUPLICATE KEY UPDATE
                gbp_views_14d = %d,
                gbp_search_views_14d = %d,
                gbp_maps_views_14d = %d,
                gbp_phone_calls_14d = %d,
                gbp_directions_14d = %d,
                gbp_website_clicks_14d = %d,
                gbp_actions_14d = %d,
                synced_14d_at = %s",
            $this->location_name,
            $location_title,
            $metrics['views'],
            $metrics['search_views'],
            $metrics['maps_views'],
            $metrics['calls'],
            $metrics['directions'],
            $metrics['website_clicks'],
            $total_actions,
            current_time('mysql'),
            // ON DUPLICATE KEY UPDATE values
            $metrics['views'],
            $metrics['search_views'],
            $metrics['maps_views'],
            $metrics['calls'],
            $metrics['directions'],
            $metrics['website_clicks'],
            $total_actions,
            current_time('mysql')
        ));

        Digispot_Logger::error( "GBP Sync: 14d database save " . ($result !== false ? 'successful' : 'failed') );
        return $result !== false;
    }

    /**
     * Save 30-day GBP metrics
     */
    private function save_30day_metrics($api_data) {
        global $wpdb;

        if (empty($api_data['multiDailyMetricTimeSeries'])) {
            Digispot_Logger::debug( 'GBP Sync: No 30d data in API response' );
            return false;
        }

        $metrics = [
            'views' => 0,
            'search_views' => 0,
            'maps_views' => 0,
            'calls' => 0,
            'directions' => 0,
            'website_clicks' => 0
        ];

        // Aggregate all days
        foreach ($api_data['multiDailyMetricTimeSeries'] as $series) {
            $metric_type = $series['dailyMetric'];
            $values = $series['dailyMetricTimeSeries']['timeSeries']['datedValues'] ?? [];

            foreach ($values as $dated_value) {
                $value = (int) $dated_value['value'];

                switch ($metric_type) {
                    case 'BUSINESS_IMPRESSIONS_DESKTOP_MAPS':
                    case 'BUSINESS_IMPRESSIONS_MOBILE_MAPS':
                        $metrics['maps_views'] += $value;
                        $metrics['views'] += $value;
                        break;

                    case 'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH':
                    case 'BUSINESS_IMPRESSIONS_MOBILE_SEARCH':
                        $metrics['search_views'] += $value;
                        $metrics['views'] += $value;
                        break;

                    case 'CALL_CLICKS':
                        $metrics['calls'] += $value;
                        break;

                    case 'BUSINESS_DIRECTION_REQUESTS':
                        $metrics['directions'] += $value;
                        break;

                    case 'WEBSITE_CLICKS':
                        $metrics['website_clicks'] += $value;
                        break;
                }
            }
        }

        // Save to business_metrics table
        $location_title = get_option('digispot_gbp_location_title', '');
        $total_actions = $metrics['calls'] + $metrics['directions'] + $metrics['website_clicks'];

        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$this->business_table}
            (location_name, location_title,
             gbp_views_30d, gbp_search_views_30d, gbp_maps_views_30d,
             gbp_phone_calls_30d, gbp_directions_30d, gbp_website_clicks_30d, gbp_actions_30d,
             synced_30d_at)
            VALUES (%s, %s, %d, %d, %d, %d, %d, %d, %d, %s)
            ON DUPLICATE KEY UPDATE
                gbp_views_30d = %d,
                gbp_search_views_30d = %d,
                gbp_maps_views_30d = %d,
                gbp_phone_calls_30d = %d,
                gbp_directions_30d = %d,
                gbp_website_clicks_30d = %d,
                gbp_actions_30d = %d,
                synced_30d_at = %s",
            $this->location_name,
            $location_title,
            $metrics['views'],
            $metrics['search_views'],
            $metrics['maps_views'],
            $metrics['calls'],
            $metrics['directions'],
            $metrics['website_clicks'],
            $total_actions,
            current_time('mysql'),
            // ON DUPLICATE KEY UPDATE values
            $metrics['views'],
            $metrics['search_views'],
            $metrics['maps_views'],
            $metrics['calls'],
            $metrics['directions'],
            $metrics['website_clicks'],
            $total_actions,
            current_time('mysql')
        ));

        Digispot_Logger::error( "GBP Sync: 30d database save " . ($result !== false ? 'successful' : 'failed') );
        return $result !== false;
    }

    /**
     * ============================================
     * REAL API EXAMPLE 4: Fetch Reviews
     * ============================================
     */
    public function sync_reviews() {
        $access_token = $this->oauth->get_access_token('gbp');
        if (is_wp_error($access_token)) {
            return $access_token;
        }

        // API Request: Get recent reviews
        $response = wp_remote_get(
            "https://mybusiness.googleapis.com/v4/{$this->location_name}/reviews",
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $access_token
                ],
                'timeout' => 15
            ]
        );

        if (is_wp_error($response)) {
            return $response;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);

        /**
         * REAL API RESPONSE EXAMPLE:
         * {
         *   "reviews": [
         *     {
         *       "name": "accounts/123/locations/456/reviews/789",
         *       "reviewId": "789",
         *       "reviewer": {
         *         "profilePhotoUrl": "https://...",
         *         "displayName": "John Smith",
         *         "isAnonymous": false
         *       },
         *       "starRating": "FIVE",
         *       "comment": "Excellent service! The team was professional and helpful. Highly recommend for anyone looking for quality work.",
         *       "createTime": "2025-01-10T14:32:18Z",
         *       "updateTime": "2025-01-10T14:32:18Z",
         *       "reviewReply": {
         *         "comment": "Thank you so much for your kind words, John! We're thrilled to have served you.",
         *         "updateTime": "2025-01-11T09:15:22Z"
         *       }
         *     },
         *     {
         *       "name": "accounts/123/locations/456/reviews/790",
         *       "reviewId": "790",
         *       "reviewer": {
         *         "displayName": "Sarah Johnson",
         *         "isAnonymous": false
         *       },
         *       "starRating": "FOUR",
         *       "comment": "Great experience overall. Quick response time and good quality.",
         *       "createTime": "2025-01-08T10:15:33Z",
         *       "updateTime": "2025-01-08T10:15:33Z"
         *     }
         *   ],
         *   "averageRating": 4.7,
         *   "totalReviewCount": 127,
         *   "nextPageToken": "..."
         * }
         */

        $saved = $this->save_reviews($data);

        return [
            'status' => 'success',
            'reviews_saved' => $saved
        ];
    }

    /**
     * Save reviews and rating data
     */
    private function save_reviews($api_data) {
        global $wpdb;

        if (empty($api_data['reviews'])) {
            return false;
        }

        // Parse star rating to numeric (FIVE -> 5, FOUR -> 4, etc.)
        $star_map = [
            'FIVE' => 5,
            'FOUR' => 4,
            'THREE' => 3,
            'TWO' => 2,
            'ONE' => 1
        ];

        // Get last 5 reviews
        $recent_reviews = [];
        $reviews = array_slice($api_data['reviews'], 0, 5);

        foreach ($reviews as $review) {
            $recent_reviews[] = [
                'author' => $review['reviewer']['displayName'] ?? 'Anonymous',
                'rating' => $star_map[$review['starRating']] ?? 0,
                'text' => substr($review['comment'] ?? '', 0, 200), // Limit to 200 chars
                'date' => isset($review['createTime']) ? gmdate('Y-m-d', strtotime($review['createTime'])) : null,
                'reply' => isset($review['reviewReply']['comment']) ? substr($review['reviewReply']['comment'], 0, 200) : null
            ];
        }

        $reviews_json = json_encode($recent_reviews);
        $avg_rating = (float) ($api_data['averageRating'] ?? 0);
        $total_reviews = (int) ($api_data['totalReviewCount'] ?? 0);
        $location_title = get_option('digispot_gbp_location_title', '');

        // Save to business_metrics table (business-level data)
        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$this->business_table}
            (location_name, location_title, gbp_rating, gbp_review_count, gbp_recent_reviews, synced_7d_at)
            VALUES (%s, %s, %f, %d, %s, %s)
            ON DUPLICATE KEY UPDATE
                gbp_rating = %f,
                gbp_review_count = %d,
                gbp_recent_reviews = %s,
                synced_7d_at = %s",
            $this->location_name,
            $location_title,
            $avg_rating,
            $total_reviews,
            $reviews_json,
            current_time('mysql'),
            // ON DUPLICATE KEY UPDATE values
            $avg_rating,
            $total_reviews,
            $reviews_json,
            current_time('mysql')
        ));

        return $result !== false;
    }

    /**
     * Get selected GBP location
     */
    private function get_selected_location() {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_google_connections';

        $location = $wpdb->get_var(
            "SELECT selected_property FROM $table WHERE service_type = 'gbp' LIMIT 1"
        );

        // Location format: "locations/1234567890"
        return $location;
    }

    /**
     * Window sync for the Intelligent Sync Manager. GBP data is
     * business-level, so there are no pages to sync and no URL list to build.
     */
    public function sync_window($window = '7d') {
        return [
            'pages_synced' => 0,
            'rows_received' => 0,
            'partial' => '',
        ];
    }

    /**
     * BATCH SYNC: For Intelligent Sync Manager
     * GBP is business-level, not page-level, so batch sync doesn't apply
     */
    public function sync_batch($urls, $window = '7d') {
        Digispot_Logger::debug( 'GBP Batch: Not applicable (business-level, not page-level)' );

        return [
            'pages_synced' => 0,
            'urls_requested' => 0
        ];
    }
}
