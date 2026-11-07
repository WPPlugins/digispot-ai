<?php
/**
 * Google Services REST API
 *
 * Exposes metrics data to React frontend
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services
 */

if (!defined('ABSPATH')) {
    exit;
}

// Load modular endpoint classes
require_once plugin_dir_path(__FILE__) . 'endpoints/class-gsc-endpoints.php';
require_once plugin_dir_path(__FILE__) . 'endpoints/class-ga4-endpoints.php';
require_once plugin_dir_path(__FILE__) . 'endpoints/class-gbp-endpoints.php';
require_once plugin_dir_path(__FILE__) . 'queries/class-gsc-query-helper.php';
require_once plugin_dir_path(__FILE__) . 'formatters/class-response-formatter.php';

class Digispot_Google_Services_REST_API {

    private $namespace = 'digispot-ai/v1';
    private $metrics_table;
    private $gsc_endpoints;
    private $ga4_endpoints;
    private $gbp_endpoints;
    private $gsc_query_helper;

    public function __construct() {
        global $wpdb;
        $this->metrics_table = $wpdb->prefix . 'digispot_page_metrics';

        // Initialize modular endpoint handlers
        $this->gsc_endpoints = new Digispot_GSC_Endpoints();
        $this->ga4_endpoints = new Digispot_GA4_Endpoints();
        $this->gbp_endpoints = new Digispot_GBP_Endpoints();
        $this->gsc_query_helper = new Digispot_GSC_Query_Helper();
    }

    /**
     * Register all REST API routes
     */
    public function register_routes() {
        // Register service-specific endpoints via modular classes
        $this->gsc_endpoints->register_routes();
        $this->ga4_endpoints->register_routes();
        $this->gbp_endpoints->register_routes();
        // Get metrics for a specific page
        register_rest_route($this->namespace, '/google/metrics/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'get_page_metrics'],
            'permission_callback' => function ($request) {
                return Digispot_Role_Manager::can_edit_post_seo((int) $request['id']);
            },
            'args' => [
                'id' => [
                    'required' => true,
                    'validate_callback' => function($param) {
                        return is_numeric($param);
                    }
                ],
                'window' => [
                    'default' => '7d',
                    'enum' => ['today', '7d', '30d']
                ]
            ]
        ]);

        // Get top performing pages
        register_rest_route($this->namespace, '/google/top-pages', [
            'methods' => 'GET',
            'callback' => [$this, 'get_top_pages'],
            'permission_callback' => function() {
                return current_user_can('edit_posts');
            },
            'args' => [
                'window' => [
                    'default' => '7d',
                    'type' => 'string', 'enum' => Digispot_Google_Window::keys()
                ],
                'metric' => [
                    'default' => 'clicks',
                    'enum' => ['clicks', 'sessions', 'position']
                ],
                'limit' => [
                    'default' => 20,
                    'validate_callback' => function($param) {
                        return is_numeric($param) && $param > 0 && $param <= 100;
                    }
                ]
            ]
        ]);

        // NOTE: /google/trends, /google/summary, and /google/business-summary
        // are now handled by GA4 and GBP endpoint modules

        // Force sync a specific page
        register_rest_route($this->namespace, '/google/sync/(?P<id>\d+)', [
            'methods' => 'POST',
            'callback' => [$this, 'sync_page'],
            'permission_callback' => function ($request) {
                return Digispot_Role_Manager::can_edit_post_seo((int) $request['id']);
            },
            'args' => [
                'id' => [
                    'required' => true,
                    'validate_callback' => function($param) {
                        return is_numeric($param);
                    }
                ]
            ]
        ]);

        // Get sync status
        register_rest_route($this->namespace, '/google/sync-status', [
            'methods' => 'GET',
            'callback' => [$this, 'get_sync_status'],
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_use_workspace' )
        ]);

        // Get database statistics
        register_rest_route($this->namespace, '/google/stats', [
            'methods' => 'GET',
            'callback' => [$this, 'get_stats'],
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_use_workspace' )
        ]);

        // Trigger service-wide sync
        register_rest_route($this->namespace, '/google/sync/(?P<service>gsc|ga4|gbp)', [
            'methods' => 'POST',
            'callback' => [$this, 'sync_service'],
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
            'args' => [
                'service' => [
                    'required' => true,
                    'enum' => ['gsc', 'ga4', 'gbp']
                ],
                // Optional: run the GSC/GA4 sync in WP-Cron and return at once;
                // the screen polls /google/sync-history. Without it the sync
                // runs inside this request, as in 1.0.2.
                'background' => [
                    'type' => 'boolean',
                    'default' => false,
                ],
            ]
        ]);

        // Get sync progress
        register_rest_route($this->namespace, '/google/sync-progress/(?P<job_id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'get_sync_progress'],
            'permission_callback' => function() {
                return current_user_can('edit_posts');
            },
            'args' => [
                'job_id' => [
                    'required' => true,
                    'validate_callback' => function($param) {
                        return is_numeric($param);
                    }
                ]
            ]
        ]);

        // Get site summary with cache support (overrides GA4 endpoint for cache-aware version)
        register_rest_route($this->namespace, '/google/summary', [
            'methods' => 'GET',
            'callback' => [$this, 'get_gsc_summary_cached'],
            'permission_callback' => function() {
                return current_user_can('edit_posts');
            },
            'args' => [
                'period' => [
                    'default' => '7d',
                    // 90d intentionally has no summary_cache row (that table is
                    // tied to page_metrics, not the additive page_metrics_ext) —
                    // it always falls through to a live get_site_summary('90d')
                    // calculation below, which is correct, just uncached.
                    'type' => 'string', 'enum' => Digispot_Google_Window::keys(),
                    'sanitize_callback' => 'sanitize_text_field'
                ]
            ],
            'override' => true
        ]);

        // Get sync history with pagination
        register_rest_route($this->namespace, '/google/sync-history', [
            'methods' => 'GET',
            'callback' => [$this, 'get_sync_history'],
            'permission_callback' => function() {
                return current_user_can('edit_posts');
            },
            'args' => [
                'page' => [
                    'default' => 1,
                    'validate_callback' => function($param) {
                        return is_numeric($param) && $param > 0;
                    }
                ],
                'per_page' => [
                    'default' => 10,
                    'validate_callback' => function($param) {
                        return is_numeric($param) && $param > 0 && $param <= 50;
                    }
                ],
                'service' => [
                    'default' => '',
                    'sanitize_callback' => function($param) {
                        return sanitize_text_field($param);
                    }
                ]
            ]
        ]);

        // Force clear stuck sync jobs
        register_rest_route($this->namespace, '/google/clear-stuck-jobs', [
            'methods' => 'POST',
            'callback' => [$this, 'clear_stuck_jobs'],
            'permission_callback' => function() {
                return current_user_can('manage_options');
            }
        ]);

        // Get housekeeping status
        register_rest_route($this->namespace, '/google/housekeeping-status', [
            'methods' => 'GET',
            'callback' => [$this, 'get_housekeeping_status'],
            'permission_callback' => function() {
                return current_user_can('manage_options');
            }
        ]);

        // Get API logs for debugging
        register_rest_route($this->namespace, '/google/api-logs', [
            'methods' => 'GET',
            'callback' => [$this, 'get_api_logs'],
            'permission_callback' => function() {
                return current_user_can('manage_options');
            },
            'args' => [
                'service' => [
                    'default' => '',
                    'enum' => ['', 'gsc', 'ga4', 'gbp']
                ],
                'limit' => [
                    'default' => 20,
                    'validate_callback' => function($param) {
                        return is_numeric($param) && $param > 0 && $param <= 100;
                    }
                ],
                'status' => [
                    'default' => 'all',
                    'enum' => ['all', 'success', 'failed']
                ]
            ]
        ]);

        // NOTE: GSC-specific endpoints (trends, keywords, device breakdown, etc.)
        // are now registered via $this->gsc_endpoints->register_routes() above

        // Limited homepage PageSpeed snapshot for Performance → PageSpeed tab.
        // Full field CrUX / multi-URL vitals live in Digispot Cloud (SEO Audit → Web Vitals).
        register_rest_route($this->namespace, '/google/pagespeed', [
            'methods' => 'GET',
            'callback' => [$this, 'get_pagespeed_snapshot'],
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_use_workspace' ),
            'args' => [
                'strategy' => [
                    'default' => 'mobile',
                    'enum' => ['mobile', 'desktop'],
                    'sanitize_callback' => 'sanitize_text_field',
                ],
                'force' => [
                    'default' => false,
                    'sanitize_callback' => function ($v) {
                        return filter_var($v, FILTER_VALIDATE_BOOLEAN);
                    },
                ],
            ],
        ]);
    }

    /**
     * Limited PageSpeed snapshot for the site homepage (lab metrics only).
     *
     * GET /wp-json/digispot-ai/v1/google/pagespeed?strategy=mobile&force=0
     */
    public function get_pagespeed_snapshot($request) {
        if (!function_exists('digispot_pagespeed_available') || !digispot_pagespeed_available()) {
            return new WP_REST_Response([
                'status' => 'no_key',
                'configured' => false,
                'message' => __('Connect your Digispot account or add a PageSpeed Insights API key in Settings → PageSpeed.', 'digispot-ai'),
            ], 200);
        }

        $strategy = $request->get_param('strategy') ?: 'mobile';
        $force = (bool) $request->get_param('force');
        $url = home_url('/');

        if (!class_exists('Digispot_PageSpeed_Insights')) {
            return new WP_Error('pagespeed_unavailable', __('PageSpeed client unavailable.', 'digispot-ai'), ['status' => 500]);
        }

        // 25 s keeps the request inside shared-host limits (~30 s). A slower
        // answer falls back to the last measurement below while a background
        // retry measures again with the full timeout.
        $result = Digispot_PageSpeed_Insights::analyze($url, $strategy, $force, 25);
        $stale  = null;
        if (!in_array($result['status'] ?? '', array('ok', 'no_key'), true)) {
            // PageSpeed didn't answer: show the last measurement (marked) and measure again in the background.
            $last = Digispot_PageSpeed_Insights::last_good($url, $strategy);
            if ('mobile' === $strategy) {
                Digispot_PageSpeed_Insights::schedule_retry($url, (int) get_option('page_on_front'));
            } else {
                Digispot_PageSpeed_Insights::measure_later($url, $strategy);
            }
            if ($last) {
                $stale  = (string) ($result['message'] ?? '');
                $result = $last;
            } elseif ('timeout' === ($result['status'] ?? '') || false !== stripos((string) ($result['message'] ?? ''), 'timed out')) {
                $result['message'] = __('PageSpeed is still measuring this page. It finishes in the background; check again in a minute.', 'digispot-ai');
            }
        }
        if ('ok' !== ($result['status'] ?? '')) {
            $code = ('no_key' === ($result['status'] ?? '')) ? 200 : 502;
            return new WP_REST_Response([
                'status' => $result['status'] ?? 'error',
                'configured' => true,
                'message' => $result['message'] ?? __('PageSpeed request failed.', 'digispot-ai'),
                'url' => $url,
                'strategy' => $strategy,
            ], $code);
        }

        $data = is_array($result['data'] ?? null) ? $result['data'] : [];

        // Lab Lighthouse often omits INP; fall back to FID proxy (same as CWV checker).
        $inp = $data['inp'] ?? null;
        if ($inp === null && isset($data['fid']) && $data['fid'] !== null) {
            $inp = $data['fid'];
        }

        // Intentionally homepage-scoped — full CrUX / multi-page vitals are Digispot Cloud.
        return new WP_REST_Response([
            'status' => 'ok',
            'configured' => true,
            'source' => $result['source'] ?? 'google_key',
            'cached' => !empty($result['cached']) || null !== $stale,
            'fetched_at' => $result['fetched_at'] ?? null,
            // Set when this is an earlier measurement because the new one failed (the reason).
            'stale' => $stale,
            'url' => $url,
            'strategy' => $strategy,
            'performance_score' => $data['performance_score'] ?? null,
            'lcp' => $data['lcp'] ?? null,
            'inp' => $inp,
            'cls' => $data['cls'] ?? null,
            'fcp' => $data['fcp'] ?? null,
            'tbt' => $data['tbt'] ?? null,
            'si' => $data['si'] ?? null,
            'tti' => $data['tti'] ?? null,
            'opportunities' => is_array($data['opportunities'] ?? null) ? $data['opportunities'] : [],
        ], 200);
    }

    /**
     * ============================================
     * ENDPOINT: Get Page Metrics
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/metrics/123?window=7d
     */
    public function get_page_metrics($request) {
        global $wpdb;

        $post_id = $request->get_param('id');
        $window = $request->get_param('window');

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->metrics_table} WHERE post_id = %d",
            $post_id
        ), ARRAY_A);

        if (!$row) {
            return new WP_Error(
                'no_data',
                __( 'No metrics found for this page', 'digispot-ai' ),
                ['status' => 404]
            );
        }

        // Decode JSON fields
        $row['gsc_top_keywords'] = json_decode($row['gsc_top_keywords'], true) ?: [];
        $row['ga4_top_sources'] = json_decode($row['ga4_top_sources'], true) ?: [];
        $row['gbp_recent_reviews'] = json_decode($row['gbp_recent_reviews'], true) ?: [];

        // Build response based on window
        $metrics = $this->format_metrics_by_window($row, $window);

        return rest_ensure_response([
            'post_id' => $post_id,
            'url' => $row['url'],
            'window' => $window,
            'metrics' => $metrics,
            'last_synced' => [
                'today' => $row['synced_today_at'],
                '7d' => $row['synced_7d_at'],
                '30d' => $row['synced_30d_at']
            ]
        ]);
    }

    /**
     * Format metrics based on time window
     */
    private function format_metrics_by_window($row, $window) {
        $suffix = $window === 'today' ? '_today' : "_$window";

        return [
            'gsc' => [
                'clicks' => (int) ($row['gsc_clicks' . $suffix] ?? 0),
                'impressions' => (int) ($row['gsc_impressions' . $suffix] ?? 0),
                'ctr' => (float) ($row['gsc_ctr' . $suffix] ?? 0),
                'position' => (float) ($row['gsc_position' . $suffix] ?? 0),
                'keywords' => $window !== 'today' ? $row['gsc_top_keywords'] : [],
                'device_breakdown' => $window === '7d' ? [
                    'mobile' => (int) $row['gsc_clicks_mobile_7d'],
                    'desktop' => (int) $row['gsc_clicks_desktop_7d'],
                    'tablet' => (int) $row['gsc_clicks_tablet_7d']
                ] : null
            ],
            'ga4' => [
                'users' => (int) ($row['ga4_users' . $suffix] ?? 0),
                'sessions' => (int) ($row['ga4_sessions' . $suffix] ?? 0),
                'pageviews' => (int) ($row['ga4_pageviews' . $suffix] ?? 0),
                'bounce_rate' => (float) ($row['ga4_bounce_rate' . $suffix] ?? 0),
                'avg_duration' => (int) ($row['ga4_avg_duration' . $suffix] ?? 0),
                'conversions' => (int) ($row['ga4_conversions' . $suffix] ?? 0),
                'sources' => $window !== 'today' ? $row['ga4_top_sources'] : []
            ],
            'gbp' => [
                'views' => (int) ($row['gbp_views' . $suffix] ?? 0),
                'search_views' => (int) ($row['gbp_search_views' . $suffix] ?? 0),
                'maps_views' => (int) ($row['gbp_maps_views' . $suffix] ?? 0),
                'phone_calls' => (int) ($row['gbp_phone_calls' . $suffix] ?? 0),
                'directions' => (int) ($row['gbp_directions' . $suffix] ?? 0),
                'website_clicks' => (int) ($row['gbp_website_clicks' . $suffix] ?? 0),
                'rating' => (float) $row['gbp_rating'],
                'review_count' => (int) $row['gbp_review_count'],
                'recent_reviews' => $row['gbp_recent_reviews']
            ]
        ];
    }

    /**
     * ============================================
     * ENDPOINT: Get Top Pages
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/top-pages?window=7d&metric=clicks&limit=20
     */
    public function get_top_pages($request) {
        $window = $request->get_param('window');
        $metric = $request->get_param('metric');
        $limit = $request->get_param('limit');

        // Delegate to GSC query helper for GSC metrics
        if (in_array($metric, ['clicks', 'impressions', 'position'])) {
            $pages = $this->gsc_query_helper->get_top_pages($window, $metric, $limit);
        } else {
            // For GA4 metrics, keep existing query inline
            global $wpdb;
            $column_map = [
                'sessions' => "ga4_sessions_{$window}",
            ];
            $order_by = $column_map[$metric] ?? "ga4_sessions_{$window}";

            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
            $pages = $wpdb->get_results($wpdb->prepare(
                "SELECT
                    post_id,
                    url,
                    gsc_clicks_{$window} as gsc_clicks,
                    gsc_impressions_{$window} as gsc_impressions,
                    ga4_sessions_{$window} as ga4_sessions
                FROM {$this->metrics_table}
                WHERE {$order_by} > 0
                ORDER BY {$order_by} DESC
                LIMIT %d",
                $limit
            ), ARRAY_A);

            // Add post titles
            foreach ($pages as &$row) {
                if ($row['post_id']) {
                    $row['post_title'] = get_the_title($row['post_id']);
                    $row['edit_link'] = get_edit_post_link($row['post_id'], 'raw');
                } else {
                    $row['post_title'] = wp_parse_url($row['url'], PHP_URL_PATH);
                }
            }
        }

        return rest_ensure_response([
            'window' => $window,
            'metric' => $metric,
            'pages' => $pages,
            'total' => count($pages)
        ]);
    }

    /**
     * NOTE: get_page_trends, get_site_summary, get_business_summary methods
     * have been moved to modular endpoint classes (GA4/GBP endpoints)
     */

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
        $business_table = $wpdb->prefix . 'digispot_business_metrics';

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
            FROM {$business_table}
            LIMIT 1",
            ARRAY_A
        );

        if (!$business) {
            return rest_ensure_response([
                'connected' => false,
                'message' => __( 'No Google Business Profile connected', 'digispot-ai' )
            ]);
        }

        // Decode JSON fields
        if ($business['recent_reviews']) {
            $business['recent_reviews'] = json_decode($business['recent_reviews'], true);
        }
        if ($business['top_queries']) {
            $business['top_queries'] = json_decode($business['top_queries'], true);
        }

        return rest_ensure_response([
            'connected' => true,
            'window' => $window,
            'location' => [
                'name' => $business['location_name'],
                'title' => $business['location_title'] ?: 'Business Location'
            ],
            'metrics' => [
                'views' => (int) $business['views'],
                'search_views' => (int) $business['search_views'],
                'maps_views' => (int) $business['maps_views'],
                'phone_calls' => (int) $business['phone_calls'],
                'directions' => (int) $business['directions'],
                'website_clicks' => (int) $business['website_clicks'],
                'total_actions' => (int) $business['total_actions']
            ],
            'reputation' => [
                'rating' => (float) $business['rating'],
                'review_count' => (int) $business['review_count'],
                'recent_reviews' => $business['recent_reviews'] ?: []
            ],
            'top_queries' => $business['top_queries'] ?: [],
            'last_synced' => $business['last_synced']
        ]);
    }

    /**
     * ============================================
     * ENDPOINT: Force Sync Page
     * ============================================
     *
     * POST /wp-json/digispot-ai/v1/google/sync/123
     */
    public function sync_page($request) {
        $post_id = $request->get_param('id');

        // Check rate limiting (max once per 5 minutes)
        $last_sync = get_transient("digispot_manual_sync_$post_id");
        if ($last_sync) {
            return new WP_Error(
                'rate_limited',
                __( 'Please wait 5 minutes between manual syncs', 'digispot-ai' ),
                ['status' => 429]
            );
        }

        require_once plugin_dir_path(__FILE__) . 'class-sync-orchestrator.php';
        $orchestrator = new Digispot_Google_Sync_Orchestrator();

        $result = $orchestrator->sync_single_page($post_id, '7d');

        // Set rate limit
        set_transient("digispot_manual_sync_$post_id", time(), 300);

        if (is_wp_error($result)) {
            return $result;
        }

        return rest_ensure_response([
            'status' => 'success',
            'post_id' => $post_id,
            'message' => __( 'Page metrics refreshed successfully', 'digispot-ai' ),
            'timestamp' => current_time('mysql')
        ]);
    }

    /**
     * ============================================
     * ENDPOINT: Get Sync Status
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/sync-status
     */
    public function get_sync_status($request) {
        try {
            // Ensure tables exist (auto-create if missing)
            global $wpdb;
            $jobs_table = $wpdb->prefix . 'digispot_sync_jobs';
            $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$jobs_table'") === $jobs_table;

            if (!$table_exists) {
                Digispot_Logger::warning( 'Digispot: sync_jobs table missing, creating now...' );
                require_once plugin_dir_path(__FILE__) . 'class-database-installer.php';
                $db = new Digispot_Google_Services_Database();
                $db->install();
            }

            require_once plugin_dir_path(__FILE__) . 'class-sync-orchestrator.php';
            $orchestrator = new Digispot_Google_Sync_Orchestrator();

            $status = $orchestrator->get_sync_status();

            // Format next run times
            if (isset($status['next_scheduled']) && is_array($status['next_scheduled'])) {
                foreach ($status['next_scheduled'] as $key => $timestamp) {
                    if ($timestamp) {
                        $status['next_scheduled'][$key] = [
                            'timestamp' => $timestamp,
                            'formatted' => gmdate('Y-m-d H:i:s', $timestamp),
                            'relative' => human_time_diff($timestamp, current_time('timestamp'))
                        ];
                    }
                }
            }

            return rest_ensure_response($status);
        } catch (Exception $e) {
            Digispot_Logger::error( 'Digispot: get_sync_status error - ' . $e->getMessage() );
            return new WP_Error('sync_status_error', $e->getMessage(), ['status' => 500]);
        }
    }

    /**
     * ============================================
     * ENDPOINT: Get Database Stats
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/stats
     */
    public function get_stats($request) {
        require_once plugin_dir_path(__FILE__) . 'class-database-installer.php';
        $db = new Digispot_Google_Services_Database();

        return rest_ensure_response($db->get_stats());
    }

    /**
     * ============================================
     * ENDPOINT: Get Site Summary with Cache
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/summary?period=7d
     */
    public function get_gsc_summary_cached($request) {
        $period = $request->get_param('period') ?: '7d';

        require_once plugin_dir_path(__FILE__) . 'class-metrics-cache-manager.php';
        $cache_manager = new Digispot_Metrics_Cache_Manager();

        // Search Console numbers are always computed from the daily table (a
        // cheap SUM): the cache was built from per-page window columns that
        // undercount and averaged CTR/position, and its deltas were percentages
        // where the UI expects absolute differences, so the Dashboard and the
        // Search Console tab disagreed. GA4 users/sessions still come from it.
        $cached = $cache_manager->get_summary_cache($period);
        $ga4    = is_array($cached) && isset($cached['data']) ? $cached['data'] : array();


        require_once plugin_dir_path(__FILE__) . 'queries/class-gsc-query-helper.php';
        $helper = new Digispot_GSC_Query_Helper();
        $summary = $helper->get_site_summary($period);

        return rest_ensure_response([
            'source' => 'live',
            'is_partial' => false,
            'sync_progress' => 100,
            'data_quality' => [
                'label' => __( 'Live Calculation', 'digispot-ai' ),
                'description' => 'Calculated on demand',
                'color' => 'blue',
                'icon' => 'zap'
            ],
            'current' => [
                'total_clicks' => (int) ($summary['total_clicks'] ?? 0),
                'total_impressions' => (int) ($summary['total_impressions'] ?? 0),
                'avg_ctr' => (float) ($summary['avg_ctr'] ?? 0),
                'avg_position' => (float) ($summary['avg_position'] ?? 0),
                'total_users' => (int) ($ga4['ga4_total_users'] ?? 0),
                'total_sessions' => (int) ($ga4['ga4_total_sessions'] ?? 0),
                'total_pages' => (int) ($summary['total_pages'] ?? 0),
            ],
            'deltas' => [
                'delta_clicks' => (float) ($summary['delta_clicks'] ?? 0),
                'delta_impressions' => (float) ($summary['delta_impressions'] ?? 0),
                'delta_ctr' => (float) ($summary['delta_ctr'] ?? 0),
                'delta_position' => (float) ($summary['delta_position'] ?? 0),
                'delta_users' => (float) ($ga4['ga4_delta_users'] ?? 0),
                'delta_sessions' => (float) ($ga4['ga4_delta_sessions'] ?? 0),
            ],
            'has_deltas' => !empty($summary['has_deltas']),
            'calculated_at' => current_time('mysql')
        ]);
    }

    /**
     * ============================================
     * ENDPOINT: Get Sync Progress
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/sync-progress/123
     */
    public function get_sync_progress($request) {
        $job_id = $request->get_param('job_id');

        require_once plugin_dir_path(__FILE__) . 'class-intelligent-sync-manager.php';

        // Create manager with dummy service (only need progress method)
        $manager = new Digispot_Intelligent_Sync_Manager(null);

        $progress = $manager->get_job_progress($job_id);

        if (!$progress) {
            return new WP_Error('job_not_found', __( 'Sync job not found', 'digispot-ai' ), ['status' => 404]);
        }

        return rest_ensure_response($progress);
    }

    /**
     * ============================================
     * ENDPOINT: Sync Entire Service
     * ============================================
     *
     * POST /wp-json/digispot-ai/v1/google/sync/gsc
     * POST /wp-json/digispot-ai/v1/google/sync/ga4
     * POST /wp-json/digispot-ai/v1/google/sync/gbp
     */
    public function sync_service($request) {
        $service = $request->get_param('service');

        if (in_array($service, ['gsc', 'ga4'], true) && $request->get_param('background')) {
            return $this->queue_background_sync($service);
        }

        // GSC: one API call for the whole property (not per-WP-page batches)
        if ($service === 'gsc') {
            return $this->sync_gsc_direct();
        }

        // GA4: one API call for the whole property
        if ($service === 'ga4') {
            return $this->sync_ga4_direct();
        }

        // Load appropriate sync service
        switch ($service) {
            case 'gbp':
                require_once plugin_dir_path(__FILE__) . 'class-gbp-sync-service.php';
                $sync_service = new Digispot_GBP_Sync_Service();
                break;
            default:
                return new WP_Error('invalid_service', __( 'Invalid service type', 'digispot-ai' ));
        }

        // Use Intelligent Sync Manager for chunked, rate-limit-aware processing
        require_once plugin_dir_path(__FILE__) . 'class-intelligent-sync-manager.php';
        $manager = new Digispot_Intelligent_Sync_Manager($sync_service);

        // Start sync (will handle chunking, rate limits, resume automatically)
        $result = $manager->start_sync($service, '7d');

        if (is_wp_error($result)) {
            return $result;
        }

        return rest_ensure_response($result);
    }

    /**
     * Start a full GSC/GA4 sync in WP-Cron. A full sync pages through several
     * Google reports and can run past a shared host's 30-second request limit.
     *
     * @param string $service gsc|ga4
     * @return WP_REST_Response {status: queued|running, service, requested_at}
     */
    private function queue_background_sync($service) {
        global $wpdb;
        $jobs_table = $wpdb->prefix . 'digispot_sync_jobs';
        require_once plugin_dir_path(__FILE__) . 'class-intelligent-sync-manager.php';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table.
        $running = $wpdb->get_row($wpdb->prepare("SELECT id, started_at FROM {$jobs_table} WHERE job_type = %s AND status = 'running' ORDER BY id DESC LIMIT 1", $service), ARRAY_A);
        if ($running) {
            $started = Digispot_Intelligent_Sync_Manager::mysql_local_to_unix($running['started_at']);
            if ($started && time() - $started < Digispot_Intelligent_Sync_Manager::LOCK_TIMEOUT) {
                return rest_ensure_response([
                    'status' => 'running',
                    'service' => $service,
                    'requested_at' => (int) $started,
                ]);
            }
            // Stuck past the lock timeout: same clean-up the direct sync does.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table.
            $wpdb->query($wpdb->prepare("UPDATE {$jobs_table} SET status = 'failed', completed_at = %s, error_message = 'Superseded by a new sync' WHERE job_type = %s AND status IN ('running', 'pending')", current_time('mysql'), $service));
        }

        $hook = 'digispot_full_sync_' . $service;
        if (!wp_next_scheduled($hook)) {
            wp_schedule_single_event(time(), $hook);
        }
        if (function_exists('spawn_cron')) {
            spawn_cron();
        }

        return rest_ensure_response([
            'status' => 'queued',
            'service' => $service,
            'requested_at' => time(),
        ]);
    }

    /**
     * Fast GSC sync: fetch all Search Console data in one API call.
     */
    private function sync_gsc_direct() {
        global $wpdb;

        require_once plugin_dir_path(__FILE__) . 'class-gsc-sync-service.php';
        $sync_service = new Digispot_GSC_Sync_Service();

        // Clear stale paused/running GSC jobs so sync is not blocked
        $jobs_table = $wpdb->prefix . 'digispot_sync_jobs';
        // completed_at stays site-local, same clock as started_at. Not MySQL NOW().
        $site_now = current_time('mysql');
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$jobs_table}
                 SET status = 'failed',
                     completed_at = %s,
                     error_message = 'Superseded by direct sync'
                 WHERE job_type = 'gsc'
                   AND status IN ('running', 'pending')",
                $site_now
            )
        );

        $started_at = current_time('mysql');
        // Full sync: 7d+keywords, 14d/30d, and countries — not just the 7d slice,
        // so force-sync actually populates every widget (queries, pages, devices,
        // countries, trends) instead of leaving country/30d data to the 3am cron.
        $result = $sync_service->sync_all();

        if (is_wp_error($result)) {
            $error_data = $result->get_error_data();
            $completed_steps = is_array($error_data) ? ($error_data['steps'] ?? []) : [];
            $pages_synced = (int) ($completed_steps['7d']['pages_updated'] ?? 0);

            $wpdb->insert($jobs_table, [
                'job_type' => 'gsc',
                'window_type' => '7d',
                'status' => $result->get_error_code() === 'rate_limited' && !empty($completed_steps) ? 'completed' : 'failed',
                'target_urls' => '[]',
                'total' => $pages_synced,
                'processed' => $pages_synced,
                'pages_synced' => $pages_synced,
                'started_at' => $started_at,
                'completed_at' => current_time('mysql'),
                'error_message' => $result->get_error_message(),
            ]);

            // Rate limit with at least the 7d step done: report partial success,
            // not a hard failure — the site has usable data, just not everything.
            if ($result->get_error_code() === 'rate_limited' && !empty($completed_steps)) {
                require_once plugin_dir_path(__FILE__) . 'class-metrics-cache-manager.php';
                $cache_manager = new Digispot_Metrics_Cache_Manager();
                $cache_manager->rebuild_summary_cache('7d', $completed_steps['7d']['site_totals'] ?? null);
                $cache_manager->refresh_top_pages_cache('7d', 100);

                return rest_ensure_response([
                    'status' => 'partial',
                    'service' => 'gsc',
                    'pages_synced' => $pages_synced,
                    'completed_steps' => array_keys($completed_steps),
                    'message' => sprintf( /* translators: %s: completed steps */ __( 'Google API rate limit reached after partial sync (%s). Try again shortly for the rest.', 'digispot-ai' ), implode(', ', array_keys($completed_steps)) ),
                ]);
            }

            $status = 502;
            $error_data_status = isset($error_data['status']) ? (int) $error_data['status'] : 0;
            if ($error_data_status === 403) {
                $status = 403;
            } elseif ($result->get_error_code() === 'rate_limited') {
                $status = 429;
            }

            return new WP_Error('sync_failed', $result->get_error_message(), ['status' => $status]);
        }

        $steps = $result['steps'] ?? [];
        $pages_synced = (int) ($steps['7d']['pages_updated'] ?? 0);

        $wpdb->insert($jobs_table, [
            'job_type' => 'gsc',
            'window_type' => '7d',
            'status' => 'completed',
            'target_urls' => '[]',
            'total' => $pages_synced,
            'processed' => $pages_synced,
            'pages_synced' => $pages_synced,
            'started_at' => $started_at,
            'completed_at' => current_time('mysql'),
        ]);

        require_once plugin_dir_path(__FILE__) . 'class-metrics-cache-manager.php';
        $cache_manager = new Digispot_Metrics_Cache_Manager();
        $cache_manager->rebuild_summary_cache('7d', $steps['7d']['site_totals'] ?? null);
        $cache_manager->refresh_top_pages_cache('7d', 100);

        return rest_ensure_response([
            'status' => 'completed',
            'service' => 'gsc',
            'pages_synced' => $pages_synced,
            'rows_received' => (int) ($steps['7d']['rows_received'] ?? 0),
            'completed_steps' => array_keys($steps),
            'message' => $pages_synced > 0
                ? sprintf( /* translators: %s: pages synced */ __( 'Synced %s pages from Search Console (queries, pages, devices, countries)', 'digispot-ai' ), $pages_synced )
                : __( 'Sync completed — no GSC data for this date range yet', 'digispot-ai' ),
        ]);
    }

    /**
     * Fast GA4 sync: fetch all Analytics data in one API call.
     */
    private function sync_ga4_direct() {
        global $wpdb;

        require_once plugin_dir_path(__FILE__) . 'class-ga4-sync-service.php';
        $sync_service = new Digispot_GA4_Sync_Service();

        $jobs_table = $wpdb->prefix . 'digispot_sync_jobs';
        // completed_at stays site-local, same clock as started_at. Not MySQL NOW().
        $site_now = current_time('mysql');
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$jobs_table}
                 SET status = 'failed',
                     completed_at = %s,
                     error_message = 'Superseded by direct sync'
                 WHERE job_type = 'ga4'
                   AND status IN ('running', 'pending')",
                $site_now
            )
        );

        $started_at = current_time('mysql');
        // Full sync: 7d, 14d/30d, countries, devices, and daily trends — not
        // just the 7d slice — so force-sync populates every widget instead of
        // leaving country/device/30d data to the 3am cron.
        $result = $sync_service->sync_all();

        if (is_wp_error($result)) {
            $error_data = $result->get_error_data();
            $completed_steps = is_array($error_data) ? ($error_data['steps'] ?? []) : [];
            $pages_synced = (int) ($completed_steps['7d']['pages_updated'] ?? 0);

            $wpdb->insert($jobs_table, [
                'job_type' => 'ga4',
                'window_type' => '7d',
                'status' => $result->get_error_code() === 'rate_limited' && !empty($completed_steps) ? 'completed' : 'failed',
                'target_urls' => '[]',
                'total' => $pages_synced,
                'processed' => $pages_synced,
                'pages_synced' => $pages_synced,
                'started_at' => $started_at,
                'completed_at' => current_time('mysql'),
                'error_message' => $result->get_error_message(),
            ]);

            // Rate limit with at least the 7d step done: report partial success.
            if ($result->get_error_code() === 'rate_limited' && !empty($completed_steps)) {
                require_once plugin_dir_path(__FILE__) . 'class-metrics-cache-manager.php';
                $cache_manager = new Digispot_Metrics_Cache_Manager();
                $cache_manager->rebuild_summary_cache('7d');

                return rest_ensure_response([
                    'status' => 'partial',
                    'service' => 'ga4',
                    'pages_synced' => $pages_synced,
                    'completed_steps' => array_keys($completed_steps),
                    'message' => sprintf( /* translators: %s: completed steps */ __( 'Google API rate limit reached after partial sync (%s). Try again shortly for the rest.', 'digispot-ai' ), implode(', ', array_keys($completed_steps)) ),
                ]);
            }

            $status = 502;
            $error_data_status = isset($error_data['status']) ? (int) $error_data['status'] : 0;
            if ($error_data_status === 403) {
                $status = 403;
            } elseif ($error_data_status === 404) {
                $status = 404;
            } elseif ($result->get_error_code() === 'rate_limited') {
                $status = 429;
            }

            return new WP_Error('sync_failed', $result->get_error_message(), ['status' => $status]);
        }

        $steps = $result['steps'] ?? [];
        $pages_synced = (int) ($steps['7d']['pages_updated'] ?? 0);

        $wpdb->insert($jobs_table, [
            'job_type' => 'ga4',
            'window_type' => '7d',
            'status' => 'completed',
            'target_urls' => '[]',
            'total' => $pages_synced,
            'processed' => $pages_synced,
            'pages_synced' => $pages_synced,
            'started_at' => $started_at,
            'completed_at' => current_time('mysql'),
        ]);

        require_once plugin_dir_path(__FILE__) . 'class-metrics-cache-manager.php';
        $cache_manager = new Digispot_Metrics_Cache_Manager();
        $cache_manager->rebuild_summary_cache('7d');

        return rest_ensure_response([
            'status' => 'completed',
            'service' => 'ga4',
            'pages_synced' => $pages_synced,
            'completed_steps' => array_keys($steps),
            'message' => $pages_synced > 0
                ? sprintf( /* translators: %s: pages synced */ __( 'Synced %s pages from Google Analytics (countries, devices, trends)', 'digispot-ai' ), $pages_synced )
                : __( 'Sync completed — no GA4 data for this date range yet', 'digispot-ai' ),
        ]);
    }

    /**
     * ============================================
     * ENDPOINT: Get Sync History
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/sync-history?page=1&per_page=10&service=gsc
     */
    public function get_sync_history($request) {
        global $wpdb;
        $jobs_table = $wpdb->prefix . 'digispot_sync_jobs';

        $page = $request->get_param('page');
        $per_page = $request->get_param('per_page');
        $service_filter = $request->get_param('service');
        $offset = ($page - 1) * $per_page;

        // Build WHERE clause
        $where = '1=1';
        $where_params = [];

        if ($service_filter) {
            $where .= ' AND job_type = %s';
            $where_params[] = $service_filter;
        }

        // Get total count
        $total_query = "SELECT COUNT(*) FROM $jobs_table WHERE $where";
        if (!empty($where_params)) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
            $total = $wpdb->get_var($wpdb->prepare($total_query, $where_params));
        } else {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
            $total = $wpdb->get_var($total_query);
        }

        // Get paginated results
        $query = "
            SELECT
                id,
                job_type,
                window_type,
                status,
                pages_synced,
                error_message,
                started_at,
                completed_at
            FROM $jobs_table
            WHERE $where
            ORDER BY created_at DESC
            LIMIT %d OFFSET %d
        ";

        $where_params[] = $per_page;
        $where_params[] = $offset;

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
        $jobs = $wpdb->get_results(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
            $wpdb->prepare($query, $where_params),
            ARRAY_A
        );

        // Format response
        require_once plugin_dir_path(__FILE__) . 'class-intelligent-sync-manager.php';
        // started_at is site-local. Duration and started_at_unix use the mutex
        // clock (get_gmt_from_date), not MySQL NOW(). The local string stays
        // so the history table can keep displaying site time.
        $formatted_jobs = array_map(function($job) {
            $started_unix = Digispot_Intelligent_Sync_Manager::mysql_local_to_unix($job['started_at']);
            $completed_unix = Digispot_Intelligent_Sync_Manager::mysql_local_to_unix($job['completed_at']);
            $end = $completed_unix ? $completed_unix : time();
            $duration = $started_unix ? max(0, $end - $started_unix) : 0;
            return [
                'id' => (int) $job['id'],
                'service' => $job['job_type'],
                'window' => $job['window_type'],
                'status' => $job['status'],
                'pages_synced' => (int) $job['pages_synced'],
                'error' => $job['error_message'],
                'started_at' => $job['started_at'],
                'started_at_unix' => $started_unix,
                'completed_at' => $job['completed_at'],
                'completed_at_unix' => $completed_unix,
                'duration' => (int) $duration,
            ];
        }, $jobs);

        return rest_ensure_response([
            'items' => $formatted_jobs,
            'total' => (int) $total,
            'page' => (int) $page,
            'per_page' => (int) $per_page,
            'total_pages' => ceil($total / $per_page)
        ]);
    }

    /**
     * ============================================
     * ENDPOINT: Clear Stuck Sync Jobs
     * ============================================
     *
     * POST /wp-json/digispot-ai/v1/google/clear-stuck-jobs
     */
    public function clear_stuck_jobs($request) {
        global $wpdb;
        $jobs_table = $wpdb->prefix . 'digispot_sync_jobs';
        require_once plugin_dir_path(__FILE__) . 'class-intelligent-sync-manager.php';
        // started_at is site-local current_time('mysql') for old and new rows.
        // Compare and stamp completion on that clock, never MySQL NOW().
        $site_now = Digispot_Intelligent_Sync_Manager::site_mysql_now();
        $predicate = "(
                 status = 'running'
                 AND TIMESTAMPDIFF(MINUTE, started_at, %s) > 10
             ) OR (
                 status = 'pending'
                 AND paused_at IS NULL
                 AND TIMESTAMPDIFF(MINUTE, started_at, %s) > 10
             )";

        // Find jobs stuck in running, or orphaned pending (no rate-limit pause timestamp)
        $stuck_jobs = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, job_type, status, started_at,
                        TIMESTAMPDIFF(MINUTE, started_at, %s) as running_minutes
                 FROM {$jobs_table}
                 WHERE {$predicate}",
                $site_now,
                $site_now,
                $site_now
            ),
            ARRAY_A
        );

        if (empty($stuck_jobs)) {
            return rest_ensure_response([
                'status' => 'success',
                'message' => __( 'No stuck jobs found', 'digispot-ai' ),
                'cleared_count' => 0
            ]);
        }

        // Clear stuck jobs (never rate-limited pending jobs — they have paused_at set)
        $cleared_count = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$jobs_table}
                 SET status = 'failed',
                     completed_at = %s,
                     error_message = COALESCE(NULLIF(error_message, ''), 'Sync timed out — click Sync to retry')
                 WHERE {$predicate}",
                $site_now,
                $site_now,
                $site_now
            )
        );

        Digispot_Logger::debug( "Digispot: Manually cleared $cleared_count stuck sync jobs" );

        return rest_ensure_response([
            'status' => 'success',
            'message' => sprintf( /* translators: %s: cleared count */ __( 'Cleared %s stuck job(s)', 'digispot-ai' ), $cleared_count ),
            'cleared_count' => $cleared_count,
            'cleared_jobs' => array_map(function($job) {
                return [
                    'id' => (int) $job['id'],
                    'service' => $job['job_type'],
                    'running_minutes' => (int) $job['running_minutes']
                ];
            }, $stuck_jobs)
        ]);
    }

    /**
     * ============================================
     * ENDPOINT: Get Housekeeping Status
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/housekeeping-status
     */
    public function get_housekeeping_status($request) {
        require_once plugin_dir_path(__FILE__) . 'class-sync-housekeeping.php';

        $housekeeping = new Digispot_Sync_Housekeeping();
        $status = $housekeeping->get_status();

        return rest_ensure_response([
            'status' => 'success',
            'housekeeping' => $status
        ]);
    }

    /**
     * Get API logs for debugging
     */
    public function get_api_logs($request) {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_api_logs';

        $service = $request->get_param('service');
        $limit = $request->get_param('limit');
        $status = $request->get_param('status');

        // Build query
        $where_clauses = [];
        $params = [];

        if (!empty($service)) {
            $where_clauses[] = 'service = %s';
            $params[] = $service;
        }

        if ($status === 'success') {
            $where_clauses[] = 'is_success = 1';
        } elseif ($status === 'failed') {
            $where_clauses[] = 'is_success = 0';
        }

        $where_sql = !empty($where_clauses) ? 'WHERE ' . implode(' AND ', $where_clauses) : '';

        $query = "SELECT * FROM $table $where_sql ORDER BY created_at DESC LIMIT %d";
        $params[] = $limit;

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
        $logs = $wpdb->get_results($wpdb->prepare($query, ...$params), ARRAY_A);

        // Decode JSON fields for easier reading
        foreach ($logs as &$log) {
            if (!empty($log['request_params'])) {
                $log['request_params'] = json_decode($log['request_params'], true);
            }
        }

        return rest_ensure_response([
            'status' => 'success',
            'logs' => $logs,
            'total' => count($logs)
        ]);
    }

}
