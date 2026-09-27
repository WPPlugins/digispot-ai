<?php
/**
 * Google Analytics 4 REST API Endpoints
 *
 * Handles all GA4-specific REST API routes
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services/endpoints
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once plugin_dir_path(dirname(__FILE__)) . 'queries/class-ga4-query-helper.php';

class Digispot_GA4_Endpoints {

    private $namespace = 'digispot-ai/v1';
    private $metrics_table;
    private $query_helper;

    public function __construct() {
        global $wpdb;
        $this->metrics_table = $wpdb->prefix . 'digispot_page_metrics';
        $this->query_helper = new Digispot_GA4_Query_Helper();
    }

    /**
     * Register GA4-specific REST API routes
     */
    public function register_routes() {
        // /google/summary is registered by Digispot_Google_Services_REST_API (cache-aware).

        // Get page trends (combines GSC + GA4)
        register_rest_route($this->namespace, '/google/trends/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'get_page_trends'],
            'permission_callback' => function() {
                return current_user_can('edit_posts');
            },
            'args' => [
                'id' => [
                    'required' => true,
                    'validate_callback' => function($param) {
                        return is_numeric($param);
                    }
                ],
                'days' => [
                    'default' => 30,
                    'validate_callback' => function($param) {
                        return is_numeric($param) && $param > 0 && $param <= 90;
                    }
                ]
            ]
        ]);

        // Site-wide GA4 insights: KPIs + top pages + channels + countries +
        // devices + 30-day trend, sourced entirely from already-synced tables.
        register_rest_route($this->namespace, '/google/analytics/insights', [
            'methods' => 'GET',
            'callback' => [$this, 'get_insights'],
            'permission_callback' => function () {
                return current_user_can('manage_options');
            },
            'args' => [
                'window' => [
                    'default' => '7d',
                    'enum' => ['7d', '14d', '30d', '90d']
                ]
            ]
        ]);
    }

    /**
     * ============================================
     * ENDPOINT: Get Site-Wide GA4 Insights
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/analytics/insights?window=7d
     */
    public function get_insights($request) {
        $window = $request->get_param('window') ?: '7d';
        if (! in_array($window, array('7d', '14d', '30d', '90d'), true)) {
            $window = '7d';
        }
        $window_days = array('7d' => 7, '14d' => 14, '30d' => 30, '90d' => 90)[$window];

        $cache_key = 'digispot_ga4_insights_' . $window;
        $cached    = get_transient($cache_key);
        if (is_array($cached)) {
            return rest_ensure_response($cached);
        }

        try {
            $payload = array(
                'window'           => $window,
                'summary'          => $this->query_helper->get_summary($window),
                'top_pages'        => $this->query_helper->get_top_pages($window, 10),
                'traffic_channels' => $this->query_helper->get_traffic_channels($window, 8),
                'countries'        => $this->query_helper->get_country_stats($window, 10),
                'devices'          => $this->query_helper->get_device_breakdown($window),
                'trend'            => $this->query_helper->get_trend($window_days),
            );
            set_transient($cache_key, $payload, 300); // 5 minutes cache
            return rest_ensure_response($payload);
        } catch (\Throwable $e) {
            if (class_exists('Digispot_Logger')) {
                Digispot_Logger::error('GA4 insights failed', array('error' => $e->getMessage()));
            }
            return rest_ensure_response(array(
                'window'  => $window,
                'summary' => array(
                    'pages_with_data'      => 0,
                    'daily_users_sum'      => 0,
                    'total_sessions'       => 0,
                    'total_pageviews'      => 0,
                    'avg_bounce_rate'      => 0,
                    'avg_session_duration' => null,
                    'total_conversions'    => 0,
                    'coverage_through'     => null,
                    'synced_at'            => null,
                ),
                'top_pages'        => array(),
                'traffic_channels' => array('total_sessions' => 0, 'channels' => array()),
                'countries'        => array(),
                'devices'          => array('total_sessions' => 0, 'devices' => array()),
                'trend'            => array(),
            ));
        }
    }

    /**
     * ============================================
     * ENDPOINT: Get Page Trends (GSC + GA4 + GBP)
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/trends/123?days=30
     */
    public function get_page_trends($request) {
        global $wpdb;

        $post_id = $request->get_param('id');
        $days = $request->get_param('days');

        // Get page metric ID
        $page_metric_id = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->metrics_table} WHERE post_id = %d",
            $post_id
        ));

        if (!$page_metric_id) {
            return new WP_Error('no_data', 'No metrics found', ['status' => 404]);
        }

        // Get daily snapshots
        $snapshots_table = $wpdb->prefix . 'digispot_metrics_daily';

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
        $snapshots = $wpdb->get_results($wpdb->prepare(
            "SELECT
                metric_date,
                clicks,
                impressions,
                position / 100 as position,
                sessions,
                users,
                pageviews
            FROM {$snapshots_table}
            WHERE page_metric_id = %d
              AND metric_date >= DATE_SUB(CURDATE(), INTERVAL %d DAY)
            ORDER BY metric_date ASC",
            $page_metric_id,
            $days
        ), ARRAY_A);

        // Load formatter
        require_once plugin_dir_path(dirname(__FILE__)) . 'formatters/class-response-formatter.php';

        return rest_ensure_response([
            'post_id' => $post_id,
            'days' => $days,
            'data_points' => count($snapshots),
            'trends' => Digispot_Response_Formatter::format_trend_data($snapshots)
        ]);
    }

}
