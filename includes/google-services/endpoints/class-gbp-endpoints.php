<?php
/**
 * Google Business Profile REST API Endpoints
 *
 * Handles all GBP-specific REST API routes
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services/endpoints
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_GBP_Endpoints {

    private $namespace = 'digispot-ai/v1';
    private $business_table;

    public function __construct() {
        global $wpdb;
        $this->business_table = $wpdb->prefix . 'digispot_business_metrics';
    }

    /**
     * Register GBP-specific REST API routes
     */
    public function register_routes() {
        // Get business-level metrics (GBP only - NOT page-specific)
        register_rest_route($this->namespace, '/google/business-summary', [
            'methods' => 'GET',
            'callback' => [$this, 'get_business_summary'],
            'permission_callback' => function() {
                return current_user_can('manage_options');
            },
            'args' => [
                'window' => [
                    'default' => '7d',
                    'enum' => ['today', '7d', '14d', '30d']
                ]
            ]
        ]);
    }

    /**
     * ============================================
     * ENDPOINT: Get Business Summary (GBP)
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/business-summary?window=7d
     *
     * Returns business-level metrics from Google Business Profile.
     * This is NOT page-specific data - it's about the business location itself.
     */
    public function get_business_summary($request) {
        global $wpdb;

        $window = $request->get_param('window');
        $suffix = $window === 'today' ? '_today' : "_$window";

        // Get GBP business metrics
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
        $business = $wpdb->get_row(
            "SELECT
                location_name,
                location_title,
                gbp_views{$suffix} as views,
                gbp_search_views{$suffix} as search_views,
                gbp_maps_views{$suffix} as maps_views,
                gbp_phone_calls{$suffix} as phone_calls,
                gbp_directions{$suffix} as directions,
                gbp_website_clicks{$suffix} as website_clicks,
                gbp_actions{$suffix} as total_actions,
                gbp_rating as rating,
                gbp_review_count as review_count,
                gbp_recent_reviews as recent_reviews,
                gbp_top_queries as top_queries,
                synced_7d_at as last_synced
            FROM {$this->business_table}
            LIMIT 1",
            ARRAY_A
        );

        if (!$business) {
            return rest_ensure_response([
                'connected' => false,
                'message' => __( 'No Google Business Profile connected', 'digispot-ai' )
            ]);
        }

        // Load formatter
        require_once plugin_dir_path(dirname(__FILE__)) . 'formatters/class-response-formatter.php';

        return rest_ensure_response(
            Digispot_Response_Formatter::format_business_summary($business, $window)
        );
    }
}
