<?php
/**
 * Google Search Console REST API Endpoints
 *
 * Handles all GSC-specific API routes and responses
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services/endpoints
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once plugin_dir_path(dirname(__FILE__)) . 'queries/class-gsc-query-helper.php';
require_once plugin_dir_path(dirname(__FILE__)) . 'queries/class-pages-performance.php';
require_once plugin_dir_path(dirname(__FILE__)) . 'class-google-incidents.php';

class Digispot_GSC_Endpoints {

    private $namespace = 'digispot-ai/v1';
    private $query_helper;

    public function __construct() {
        $this->query_helper = new Digispot_GSC_Query_Helper();
    }

    /**
     * Register all GSC-specific routes
     */
    public function register_routes() {
        // Site-wide time-series trends
        register_rest_route($this->namespace, '/google/gsc/trends', [
            'methods' => 'GET',
            'callback' => [$this, 'get_trends'],
            'permission_callback' => [$this, 'check_permission'],
            'args' => [
                'days' => [
                    'default' => 30,
                    'validate_callback' => function($param) {
                        return is_numeric($param) && $param > 0 && $param <= 90;
                    }
                ]
            ]
        ]);

        // Site-wide top keywords
        register_rest_route($this->namespace, '/google/gsc/top-keywords', [
            'methods' => 'GET',
            'callback' => [$this, 'get_top_keywords'],
            'permission_callback' => [$this, 'check_permission'],
            'args' => [
                'window' => [
                    'default' => '7d',
                    // 7d only: GSC anonymizes query-level data beyond a 7-day
                    // window at scale — 14d/30d/90d keyword breakdowns don't
                    // exist. Was silently accepting 14d/30d and returning
                    // mislabeled 7d data; now rejected explicitly.
                    'enum' => ['7d']
                ],
                'limit' => [
                    'default' => 20,
                    'validate_callback' => function($param) {
                        return is_numeric($param) && $param > 0 && $param <= 100;
                    }
                ]
            ]
        ]);

        // Device breakdown
        register_rest_route($this->namespace, '/google/gsc/device-breakdown', [
            'methods' => 'GET',
            'callback' => [$this, 'get_device_breakdown'],
            'permission_callback' => [$this, 'check_permission'],
            'args' => [
                'window' => [
                    'default' => '7d',
                    'type' => 'string', 'enum' => Digispot_Google_Window::keys()
                ]
            ]
        ]);

        // Country performance
        register_rest_route($this->namespace, '/google/gsc/country-stats', [
            'methods' => 'GET',
            'callback' => [$this, 'get_country_stats'],
            'permission_callback' => [$this, 'check_permission'],
            'args' => [
                'window' => [
                    'default' => '7d',
                    'type' => 'string', 'enum' => Digispot_Google_Window::keys()
                ],
                'limit' => [
                    'default' => 10,
                    'validate_callback' => function($param) {
                        return is_numeric($param) && $param > 0 && $param <= 50;
                    }
                ]
            ]
        ]);

        // Page-specific keywords
        register_rest_route($this->namespace, '/google/gsc/page-keywords/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'get_page_keywords'],
            'permission_callback' => [$this, 'check_permission'],
            'args' => [
                'id' => [
                    'required' => true,
                    'validate_callback' => function($param) {
                        return is_numeric($param);
                    }
                ]
            ]
        ]);

        // SEO INSIGHTS: Trending pages (winners & losers)
        register_rest_route($this->namespace, '/google/gsc/insights/trending', [
            'methods' => 'GET',
            'callback' => [$this, 'get_trending_pages'],
            'permission_callback' => [$this, 'check_permission'],
            'args' => [
                'window' => [
                    'default' => '30d',
                    'validate_callback' => function($param) {
                        return Digispot_Google_Window::is_valid($param);
                    }
                ],

                'limit' => [
                    'default' => 10,
                    'validate_callback' => function($param) {
                        return is_numeric($param) && $param > 0 && $param <= 50;
                    }
                ]
            ]
        ]);

        // SEO INSIGHTS: Low-hanging fruit (high impressions, low CTR)
        register_rest_route($this->namespace, '/google/gsc/insights/low-hanging-fruit', [
            'methods' => 'GET',
            'callback' => [$this, 'get_low_hanging_fruit'],
            'permission_callback' => [$this, 'check_permission'],
            'args' => [
                'window' => [
                    'default' => '30d',
                    'validate_callback' => function($param) {
                        return Digispot_Google_Window::is_valid($param);
                    }
                ],

                'limit' => [
                    'default' => 10,
                    'validate_callback' => function($param) {
                        return is_numeric($param) && $param > 0 && $param <= 50;
                    }
                ]
            ]
        ]);

        // SEO INSIGHTS: Opportunity score — striking-distance queries ranked by clicks a realistic push would add
        register_rest_route($this->namespace, '/google/gsc/insights/opportunity-score', [
            'methods' => 'GET',
            'callback' => [$this, 'get_opportunity_score'],
            'permission_callback' => [$this, 'check_permission'],
            'args' => [
                'window' => [
                    'default' => '30d',
                    'validate_callback' => function($param) {
                        return Digispot_Google_Window::is_valid($param);
                    }
                ],
                'limit' => [
                    'default' => 20,
                    'validate_callback' => function($param) {
                        return is_numeric($param) && $param > 0 && $param <= 100;
                    }
                ]
            ]
        ]);

        // SEO INSIGHTS: Keyword cannibalization — queries split between two or more own pages
        register_rest_route($this->namespace, '/google/gsc/insights/cannibalization', [
            'methods' => 'GET',
            'callback' => [$this, 'get_cannibalization'],
            'permission_callback' => [$this, 'check_permission'],
            'args' => [
                'window' => [
                    'default' => '30d',
                    'validate_callback' => function($param) {
                        return Digispot_Google_Window::is_valid($param);
                    }
                ],
                'limit' => [
                    'default' => 50,
                    'validate_callback' => function($param) {
                        return is_numeric($param) && $param > 0 && $param <= 100;
                    }
                ],
                'include_resolved' => [ 'default' => false ],
            ]
        ]);
        register_rest_route($this->namespace, '/google/gsc/insights/cannibalization/page/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'get_page_cannibalization'],
            'permission_callback' => [$this, 'check_permission'],
        ]);

        // SEO INSIGHTS: Content decay — pages losing ≥25 % of clicks vs the previous 28 days
        register_rest_route($this->namespace, '/google/gsc/insights/decay', [
            'methods' => 'GET',
            'callback' => [$this, 'get_decay'],
            'permission_callback' => [$this, 'check_permission'],
            'args' => [
                'window' => [
                    'default' => '30d',
                    'validate_callback' => function($param) {
                        return Digispot_Google_Window::is_valid($param);
                    }
                ],
                'limit' => [
                    'default' => 20,
                    'validate_callback' => function($param) {
                        return is_numeric($param) && $param > 0 && $param <= 50;
                    }
                ]
            ]
        ]);

        // SEO INSIGHTS: Position improvement opportunities (pages ranking 4-20)
        register_rest_route($this->namespace, '/google/gsc/insights/position-opportunities', [
            'methods' => 'GET',
            'callback' => [$this, 'get_position_opportunities'],
            'permission_callback' => [$this, 'check_permission'],
            'args' => [
                'window' => [
                    'default' => '30d',
                    'validate_callback' => function($param) {
                        return Digispot_Google_Window::is_valid($param);
                    }
                ],

                'limit' => [
                    'default' => 10,
                    'validate_callback' => function($param) {
                        return is_numeric($param) && $param > 0 && $param <= 50;
                    }
                ]
            ]
        ]);

        // SEO INSIGHTS: Index coverage (published vs indexed)
        register_rest_route($this->namespace, '/google/gsc/insights/index-coverage', [
            'methods' => 'GET',
            'callback' => [$this, 'get_index_coverage'],
            'permission_callback' => [$this, 'check_permission']
        ]);

        // SITE SUMMARY: Get summary metrics with deltas
        register_rest_route($this->namespace, '/google/gsc/summary', [
            'methods' => 'GET',
            'callback' => [$this, 'get_summary'],
            'permission_callback' => [$this, 'check_permission'],
            'args' => [
                'window' => [
                    'default' => '30d',
                    'validate_callback' => function($param) {
                        // 'today' is not offered: GSC finalises data 2-3 days
                        // late, so a 1-day window always returns zeros.
                        return Digispot_Google_Window::is_valid($param);
                    }
                ]
            ]
        ]);

        // COMBINED INSIGHTS: Performance insights for dashboard
        register_rest_route($this->namespace, '/google-services/gsc/insights', [
            'methods' => 'GET',
            'callback' => [$this, 'get_performance_insights'],
            'permission_callback' => [$this, 'check_permission'],
            'args' => [
                'window' => [
                    'default' => '30d',
                    'validate_callback' => function($param) {
                        return Digispot_Google_Window::is_valid($param);
                    }
                ]
            ]
        ]);

        // Google Search status (public feed) + what each update did to this site.
        register_rest_route($this->namespace, '/google/incidents', [
            'methods' => 'GET',
            'callback' => [$this, 'get_incidents'],
            'permission_callback' => [$this, 'check_permission'],
            'args' => [
                'window' => Digispot_Google_Window::rest_arg('90d'),
            ]
        ]);

        register_rest_route($this->namespace, '/google/incidents/refresh', [
            'methods' => 'POST',
            'callback' => [$this, 'refresh_incidents'],
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_use_workspace' ),
        ]);

        register_rest_route($this->namespace, '/google/incidents/(?P<id>[A-Za-z0-9_-]{1,40})/impact', [
            'methods' => 'GET',
            'callback' => [$this, 'get_incident_impact'],
            'permission_callback' => [$this, 'check_permission'],
        ]);

        // One table: SEO score + Search Console + Analytics per page.
        register_rest_route($this->namespace, '/google/pages-performance', [
            'methods' => 'GET',
            'callback' => [$this, 'get_pages_performance'],
            'permission_callback' => [$this, 'check_permission'],
            'args' => [
                'window' => Digispot_Google_Window::rest_arg('30d'),
                'orderby' => ['default' => 'clicks', 'enum' => Digispot_Pages_Performance::ORDERBY],
                'order' => ['default' => 'desc', 'enum' => ['asc', 'desc']],
                'page' => ['default' => 1, 'type' => 'integer', 'minimum' => 1],
                'per_page' => ['default' => 25, 'type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                'search' => ['default' => '', 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                'insight' => ['default' => 'all', 'type' => 'string', 'enum' => Digispot_Pages_Performance::INSIGHTS],
            ]
        ]);
    }

    /**
     * GET /google/incidents?window=90d — incidents overlapping the window, the
     * active ones, and (with Search Console) each one's impact summary.
     */
    public function get_incidents($request) {
        return rest_ensure_response($this->incidents_payload($request->get_param('window') ?: '90d'));
    }

    private function incidents_payload($window) {
        $days  = Digispot_Google_Window::days($window, 90);
        $since = gmdate('Y-m-d', strtotime('-' . $days . ' days'));
        $gsc   = digispot_google_services_is_gsc_connected();

        $incidents = Digispot_Google_Incidents::list_since($since);
        $active    = Digispot_Google_Incidents::active();
        if ($gsc) {
            foreach (array(&$incidents, &$active) as &$list) {
                foreach ($list as &$incident) {
                    $incident['impact'] = Digispot_Google_Incidents::impact_summary($incident);
                }
                unset($incident);
            }
            unset($list);
        }

        return array(
            'incidents'     => $incidents,
            'active'        => $active,
            'window'        => $window,
            'since'         => $since,
            'gsc_connected' => $gsc,
            'fetch'         => Digispot_Google_Incidents::status(),
        );
    }

    /** POST /google/incidents/refresh — fetch the feed now (admins). */
    public function refresh_incidents($request) {
        $result = Digispot_Google_Incidents::sync();
        if (is_wp_error($result)) {
            return new WP_Error('feed_unavailable', $result->get_error_message(), array('status' => 502));
        }
        return rest_ensure_response($this->incidents_payload('90d'));
    }

    /** GET /google/incidents/{id}/impact — before/after totals plus losing and winning pages. */
    public function get_incident_impact($request) {
        $incident = Digispot_Google_Incidents::find((string) $request['id']);
        if (!$incident) {
            return new WP_Error('not_found', __('Unknown incident.', 'digispot-ai'), array('status' => 404));
        }
        if (!digispot_google_services_is_gsc_connected()) {
            return rest_ensure_response(array('connected' => false, 'incident' => $incident));
        }
        return rest_ensure_response(array(
            'connected' => true,
            'incident'  => $incident,
            'impact'    => Digispot_Google_Incidents::impact_summary($incident),
            'pages'     => Digispot_Google_Incidents::impact_pages($incident),
            'coverage_through' => (new Digispot_GSC_Daily_Query())->coverage_through(),
        ));
    }

    /** GET /google/pages-performance — paged, sorted pages report for one window. */
    public function get_pages_performance($request) {
        $report = new Digispot_Pages_Performance();
        return rest_ensure_response($report->get(
            $request->get_param('window'),
            $request->get_param('orderby'),
            $request->get_param('order'),
            $request->get_param('page'),
            $request->get_param('per_page'),
            $request->get_param('search'),
            $request->get_param('insight')
        ) + array('gsc_connected' => digispot_google_services_is_gsc_connected()));
    }

    /**
     * Permission check
     */
    public function check_permission() {
        return current_user_can('edit_posts');
    }

    /**
     * ============================================
     * ENDPOINT: Get Site-Wide GSC Trends
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/gsc/trends?days=30
     */
    public function get_trends($request) {
        $days = $request->get_param('days');

        $trends = $this->query_helper->get_daily_trends($days);

        return rest_ensure_response([
            'days' => $days,
            'data_points' => count($trends),
            'trends' => $trends
        ]);
    }

    /**
     * ============================================
     * ENDPOINT: Get Top Keywords Site-Wide
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/gsc/top-keywords?window=7d&limit=20
     */
    public function get_top_keywords($request) {
        $window = $request->get_param('window');
        $limit = $request->get_param('limit');

        $result = $this->query_helper->get_top_keywords($window, $limit);

        return rest_ensure_response([
            'window' => $window,
            'total_keywords' => $result['total'],
            'keywords' => $result['keywords']
        ]);
    }

    /**
     * ============================================
     * ENDPOINT: Get Device Breakdown
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/gsc/device-breakdown?window=7d
     */
    public function get_device_breakdown($request) {
        $window = $request->get_param('window');

        $breakdown = $this->query_helper->get_device_breakdown($window);

        return rest_ensure_response([
            'window' => $window,
            'total_clicks' => $breakdown['total_clicks'],
            'total_impressions' => $breakdown['total_impressions'],
            'devices' => $breakdown['devices']
        ]);
    }

    /**
     * ============================================
     * ENDPOINT: Get Country Stats
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/gsc/country-stats?window=7d&limit=10
     */
    public function get_country_stats($request) {
        $window = $request->get_param('window') ?: '7d';
        $limit = $request->get_param('limit') ?: 10;

        $stats = $this->query_helper->get_country_stats($window, $limit);

        return rest_ensure_response($stats);
    }

    /**
     * ============================================
     * ENDPOINT: Get Keywords for Specific Page
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/gsc/page-keywords/123
     */
    public function get_page_keywords($request) {
        $post_id = $request->get_param('id');

        $keywords = $this->query_helper->get_page_keywords($post_id);

        if (is_wp_error($keywords)) {
            return $keywords;
        }

        return rest_ensure_response([
            'post_id' => $post_id,
            'keywords' => $keywords
        ]);
    }

    /**
     * ============================================
     * SEO INSIGHT: Get Trending Pages
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/gsc/insights/trending?limit=10
     *
     * Returns pages with biggest click changes (winners & losers)
     */
    public function get_trending_pages($request) {
        $limit = $request->get_param('limit');

        $window = $request->get_param('window') ?: '7d';
        $trending = $this->query_helper->get_trending_pages($limit, $window);

        return rest_ensure_response([
            'winners' => $trending['winners'],
            'losers' => $trending['losers']
        ]);
    }

    /**
     * ============================================
     * SEO INSIGHT: Get Low-Hanging Fruit
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/gsc/insights/low-hanging-fruit?limit=10
     *
     * Returns pages with high impressions but low CTR (easy wins)
     */
    /** GET /google/gsc/insights/opportunity-score?window=30d&limit=20 */
    public function get_opportunity_score($request) {
        $rows = $this->query_helper->get_opportunity_score((int) $request->get_param('limit'), $request->get_param('window') ?: '30d');
        return rest_ensure_response([
            'opportunities' => $rows,
            'total' => count($rows),
            'window' => $request->get_param('window') ?: '30d',
        ]);
    }

    /** GET /google/gsc/insights/decay?window=30d&limit=20 */
    public function get_decay($request) {
        $rows = $this->query_helper->get_decaying_pages((int) $request->get_param('limit'), $request->get_param('window') ?: '30d');
        return rest_ensure_response([
            'pages' => $rows,
            'total' => count($rows),
        ]);
    }

    /** GET /google/gsc/insights/cannibalization?window=30d&limit=50 */
    public function get_cannibalization($request) {
        $rows = $this->query_helper->get_cannibalization(
            (int) $request->get_param('limit'),
            $request->get_param('window') ?: '30d',
            rest_sanitize_boolean($request->get_param('include_resolved'))
        );
        return rest_ensure_response([
            'queries' => $rows,
            'total' => count($rows),
        ]);
    }

    /** GET /google/gsc/insights/cannibalization/page/{id} — pairs where this page is the loser */
    public function get_page_cannibalization($request) {
        $rows = $this->query_helper->get_page_cannibalization((int) $request->get_param('id'));
        return rest_ensure_response([
            'post_id' => (int) $request->get_param('id'),
            'competes' => $rows,
            'total' => count($rows),
        ]);
    }

    public function get_low_hanging_fruit($request) {
        $limit = $request->get_param('limit');

        $window = $request->get_param('window') ?: '30d';
        $opportunities = $this->query_helper->get_low_hanging_fruit($limit, $window);

        return rest_ensure_response([
            'opportunities' => $opportunities,
            'total' => count($opportunities)
        ]);
    }

    /**
     * ============================================
     * SEO INSIGHT: Get Position Opportunities
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/gsc/insights/position-opportunities?limit=10
     *
     * Returns pages ranking 4-20 (close to page 1, push to top 3)
     */
    public function get_position_opportunities($request) {
        $limit = $request->get_param('limit');

        $window = $request->get_param('window') ?: '30d';
        $opportunities = $this->query_helper->get_position_opportunities($limit, $window);

        return rest_ensure_response([
            'opportunities' => $opportunities,
            'total' => count($opportunities)
        ]);
    }

    /**
     * ============================================
     * SEO INSIGHT: Get Index Coverage
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/gsc/insights/index-coverage
     *
     * Returns published pages vs pages in GSC (coverage stats)
     */
    public function get_index_coverage($request) {
        $coverage = $this->query_helper->get_index_coverage();

        return rest_ensure_response($coverage);
    }

    /**
     * ============================================
     * GET SITE SUMMARY WITH DELTAS
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google/gsc/summary?window=30d
     *
     * Returns site-wide metrics with delta percentages (current vs previous period)
     */
    public function get_summary($request) {
        $window = $request->get_param('window');
        $summary = $this->query_helper->get_site_summary($window);

        return rest_ensure_response($summary);
    }

    /**
     * ============================================
     * GET PERFORMANCE INSIGHTS
     * ============================================
     *
     * GET /wp-json/digispot-ai/v1/google-services/gsc/insights
     *
     * Returns combined insights data for "What's Working" and "Opportunities"
     */
    public function get_performance_insights($request) {
        global $wpdb;
        $metrics_table = $wpdb->prefix . 'digispot_page_metrics';

        // Honour the selected window instead of a hardcoded 30d, so this panel
        // agrees with the summary cards above it.
        $window = $request->get_param('window') ?: '30d';
        $summary = $this->query_helper->get_site_summary($window);

        require_once plugin_dir_path(dirname(__FILE__)) . 'queries/class-gsc-daily-query.php';
        $daily = new Digispot_GSC_Daily_Query();

        // Calculate "What's Working" metrics
        $whats_working = [
            'clicksIncrease' => 0,
            'clicksDelta' => 0,
            'ctrImprovement' => 0,
            'pagesImproved' => 0
        ];

        if (isset($summary['delta_clicks']) && $summary['total_clicks'] > 0) {
            $previous_clicks = $summary['total_clicks'] - $summary['delta_clicks'];
            if ($previous_clicks > 0) {
                $whats_working['clicksIncrease'] = ($summary['delta_clicks'] / $previous_clicks) * 100;
                $whats_working['clicksDelta'] = (int) $summary['delta_clicks'];
            }
        }

        if (isset($summary['delta_ctr']) && $summary['delta_ctr'] > 0) {
            $whats_working['ctrImprovement'] = $summary['delta_ctr'];
        }

        // Pages whose click count grew vs the previous equal-length window.
        // The old query read gsc_position_30d_delta, a column the daily-grain
        // sync no longer maintains, so it always returned 0.
        $improved = 0;
        foreach ($daily->trending_pages(Digispot_GSC_Query_Helper::window_to_days($window), 500) as $page) {
            if ($page['delta'] > 0) {
                $improved++;
            }
        }
        $whats_working['pagesImproved'] = $improved;

        // Calculate "Opportunities" metrics
        $opportunities = [
            'nearPageOne' => 0,
            'lowCTRPages' => 0
        ];

        // Striking distance — counted per QUERY, not per page.
        //
        // A page has no single ranking position: it ranks differently for every
        // query it surfaces for. Averaging those into one page-level number and
        // filtering 11-20 (as this did previously) reports a page ranking #4 for
        // one term and #40 for another as "near page one", when neither query
        // is anywhere near it. The impressions floor inside striking_distance()
        // keeps one-off noise out of the opportunity count.
        $opportunities['nearPageOne'] = count($daily->striking_distance(Digispot_GSC_Query_Helper::window_to_days($window)));

        // Pages with volume but weak CTR, over the SELECTED window, derived
        // from the daily grain (the gsc_*_30d columns are no longer synced).
        $opportunities['lowCTRPages'] = count(
            $daily->low_ctr_pages(Digispot_GSC_Query_Helper::window_to_days($window), 3.0, 500, 100)
        );

        return rest_ensure_response([
            'whatsWorking' => $whats_working,
            'opportunities' => $opportunities
        ]);
    }
}
