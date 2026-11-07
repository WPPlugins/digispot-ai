<?php
/**
 * Google Search Console Query Helper
 *
 * Encapsulates all GSC-related database queries
 * Keeps queries separate from endpoint logic for maintainability
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services/queries
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-google-window.php';

// Load database helper for secure queries
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-database-helper.php';

class Digispot_GSC_Query_Helper {

    private $metrics_table;
    private $snapshots_table;

    public function __construct() {
        global $wpdb;
        $this->metrics_table = $wpdb->prefix . 'digispot_page_metrics';
        $this->snapshots_table = $wpdb->prefix . 'digispot_metrics_daily';
    }

    /**
     * Get daily time-series trends (aggregated across all pages)
     *
     * @param int $days Number of days to retrieve
     * @return array Array of daily metrics
     */
    public function get_daily_trends($days = 30) {
        // Straight from the daily grain — the trend line is literally the same
        // rows the summary card sums, so the chart and the KPI always agree.
        // (This previously read digispot_metrics_daily, a table nothing ever
        // wrote, so the chart silently fell back to a live API call.)
        require_once plugin_dir_path(__FILE__) . 'class-gsc-daily-query.php';
        $daily = new Digispot_GSC_Daily_Query();

        $trends = array();
        foreach ($daily->daily_series($days) as $row) {
            $trends[] = array(
                'date'               => $row['metric_date'],
                'total_clicks'       => $row['clicks'],
                'total_impressions'  => $row['impressions'],
                'ctr'                => $row['ctr'],
                'avg_position'       => $row['position'],
                'total_sessions'     => 0,
                'total_users'        => 0,
            );
        }

        return $trends;
    }

    /**
     * Get top keywords aggregated across all pages
     *
     * @param string $window Time window (7d or 30d)
     * @param int $limit Max number of keywords to return
     * @return array Contains 'total' and 'keywords' array
     */
    public function get_top_keywords($window = '7d', $limit = 20) {
        global $wpdb;

        // Get all pages' keyword data
        // Only pages refreshed by the latest 7-day sync (within a day of it):
        // a page Search Console no longer reports kept its old keywords.
        $results = $wpdb->get_results(
            "SELECT gsc_top_keywords, url, post_id
             FROM {$this->metrics_table}
             WHERE gsc_top_keywords IS NOT NULL
               AND synced_7d_at IS NOT NULL
               AND synced_7d_at >= (SELECT DATE_SUB(MAX(m.synced_7d_at), INTERVAL 1 DAY) FROM {$this->metrics_table} m)
             LIMIT 1000",
            ARRAY_A
        );

        // Aggregate keywords across all pages
        $keywords_map = [];

        foreach ($results as $row) {
            $keywords = json_decode($row['gsc_top_keywords'], true);
            if (!$keywords) continue;

            foreach ($keywords as $kw) {
                $query = $kw['query'];

                if (!isset($keywords_map[$query])) {
                    $keywords_map[$query] = [
                        'query' => $query,
                        'clicks' => 0,
                        'impressions' => 0,
                        'ctr' => 0,
                        'position' => 0,
                        'count' => 0,
                        'pages' => []
                    ];
                }

                $keywords_map[$query]['clicks'] += $kw['clicks'];
                $keywords_map[$query]['impressions'] += $kw['impressions'];
                // Position weighted by impressions (CTR is clicks / impressions below).
                $keywords_map[$query]['position'] += (float) $kw['position'] * max(1, (int) $kw['impressions']);
                $keywords_map[$query]['count'] += max(1, (int) $kw['impressions']);

                // Track top 3 pages ranking for this keyword
                if (count($keywords_map[$query]['pages']) < 3) {
                    $keywords_map[$query]['pages'][] = [
                        'url' => $row['url'],
                        'post_id' => $row['post_id'],
                        'position' => round($kw['position'], 1)
                    ];
                }
            }
        }

        // Calculate averages and sort by clicks
        $keywords = array_values($keywords_map);
        foreach ($keywords as &$kw) {
            $kw['ctr'] = $kw['impressions'] > 0 ? round($kw['clicks'] / $kw['impressions'] * 100, 2) : 0;
            $kw['position'] = round($kw['position'] / max(1, $kw['count']), 1);
            unset($kw['count']);

            // Add post titles
            foreach ($kw['pages'] as &$page) {
                if ($page['post_id']) {
                    $page['title'] = get_the_title($page['post_id']);
                }
            }
        }

        usort($keywords, function($a, $b) {
            return $b['clicks'] - $a['clicks'];
        });

        $keywords = array_slice($keywords, 0, $limit);

        return [
            'total' => count($keywords_map),
            'keywords' => $keywords
        ];
    }

    /**
     * Get device breakdown statistics
     *
     * @param string $window Time window (7d or 30d)
     * @return array Device breakdown with clicks and percentages
     */
    public function get_device_breakdown($window = '7d') {
        global $wpdb;

        // Same rows as get_site_summary(), grouped by device — so the split
        // always sums to the headline total, for every window.
        require_once plugin_dir_path(__FILE__) . 'class-gsc-daily-query.php';
        $daily = new Digispot_GSC_Daily_Query();
        $rows  = $daily->by_device(self::window_to_days($window));

        $by_device = array();
        foreach ($rows as $row) {
            $by_device[$row['device']] = $row;
        }

        $devices = array();
        foreach (array('mobile', 'desktop', 'tablet') as $device) {
            $devices[] = array(
                'device'     => $device,
                'label'      => ucfirst($device),
                'clicks'     => (int) ($by_device[$device]['clicks'] ?? 0),
                'percentage' => (float) ($by_device[$device]['percentage'] ?? 0),
            );
        }

        $totals = $daily->site_totals(self::window_to_days($window));

        return array(
            'total_clicks'      => $totals['clicks'],
            'total_impressions' => $totals['impressions'],
            'devices'           => $devices,
        );
    }

    /**
     * Get keywords for a specific page
     *
     * @param int $post_id WordPress post ID
     * @return array|WP_Error Keywords array or error
     */
    public function get_page_keywords($post_id) {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT gsc_top_keywords, url
             FROM {$this->metrics_table}
             WHERE post_id = %d",
            $post_id
        ), ARRAY_A);

        if (!$row) {
            return new WP_Error(
                'no_data',
                __( 'No GSC data found for this page', 'digispot-ai' ),
                ['status' => 404]
            );
        }

        $keywords = json_decode($row['gsc_top_keywords'], true);

        return $keywords ?: [];
    }

    /**
     * Get site-wide summary metrics
     *
     * @param string $window Time window (today, 7d, or 30d)
     * @return array Summary metrics
     */
    /**
     * Map a window token to a day count. Every window is just a different
     * slice of the same daily table now — there is no per-window storage, and
     * therefore no per-window special case.
     */
    public static function window_to_days($window) {
        // No 'today': Search Console finalises data 2-3 days late and the sync
        // stops at yesterday, so a 1-day window is guaranteed to return zeros.
        // Offering it would present "0 clicks today" as a real result.
        return Digispot_Google_Window::days($window, 7);
    }

    public function get_site_summary($window = '7d') {
        global $wpdb;

        // Derived from the raw daily grain: CTR is SUM(clicks)/SUM(impressions)
        // and position is impression-weighted, so this total always matches the
        // device and country breakdowns rendered beside it. (They used to come
        // from separate per-window API calls and could contradict each other —
        // the summary read 0 clicks while the geo widget read 4.)
        require_once plugin_dir_path(__FILE__) . 'class-gsc-daily-query.php';
        $daily  = new Digispot_GSC_Daily_Query();
        $days   = self::window_to_days($window);
        $totals = $daily->site_totals($days);

        // A delta needs a FULL previous period of the same length to compare
        // against. History is only backfilled BACKFILL_DAYS (90) deep, so a 90d
        // window would need 180 days that were never fetched: the previous
        // period reads as empty and every metric reports +100% growth off a
        // phantom zero. Only compute deltas when the data actually spans both
        // periods; otherwise return null and let the UI show "—".
        $earliest = $daily->earliest_date();
        $coverage = $daily->coverage_through();
        $has_previous_period = $earliest !== null && $coverage !== null
            && $earliest <= gmdate('Y-m-d', strtotime($coverage . ' UTC') - (2 * $days - 1) * DAY_IN_SECONDS);

        $delta_clicks = null;
        $delta_impressions = null;
        $delta_ctr = null;
        $delta_position = null;

        if ($has_previous_period) {
            // site_totals($days * 2) covers BOTH periods; subtract the current
            // one to isolate the previous.
            $combined = $daily->site_totals($days * 2);
            $prev_clicks      = max(0, $combined['clicks'] - $totals['clicks']);
            $prev_impressions = max(0, $combined['impressions'] - $totals['impressions']);

            $delta_clicks      = $totals['clicks'] - $prev_clicks;
            $delta_impressions = $totals['impressions'] - $prev_impressions;

            // CTR and position are ratios, so they must be recomputed from the
            // previous period's own sums rather than differenced.
            $prev_ctr = $prev_impressions > 0 ? ($prev_clicks / $prev_impressions) * 100 : null;
            if ($prev_ctr !== null) {
                $delta_ctr = round($totals['ctr'] - $prev_ctr, 2);
            }

            $prev_position = $daily->previous_position($days);
            if ($prev_position !== null && $totals['position'] > 0) {
                // Negative = improved (moved closer to #1).
                $delta_position = round($totals['position'] - $prev_position, 2);
            }
        }

        return [
            'total_pages'       => $daily->distinct_pages($days),
            'total_clicks'      => $totals['clicks'],
            'total_impressions' => $totals['impressions'],
            'avg_ctr'           => $totals['ctr'],
            'avg_position'      => $totals['position'],
            'delta_clicks'      => $delta_clicks,
            'delta_impressions' => $delta_impressions,
            'delta_ctr'         => $delta_ctr,
            'delta_position'    => $delta_position,
            // False when history is too short to compare against; the UI must
            // render "—" rather than a fabricated 0% or +100%.
            'has_deltas'        => $has_previous_period,
            // Coverage (last day of DATA) is deliberately distinct from sync
            // time: Search Console lags 2-3 days, so a sync that ran minutes
            // ago still yields data ending a couple of days back.
            'coverage_through'  => $daily->coverage_through(),
            'synced_at'         => $daily->last_synced_at(),
        ];
    }

    /**
     * Calculate and store delta percentages for all pages
     * Called after 30d sync completes
     */
    public function calculate_all_deltas() {
        global $wpdb;

        // Get all pages with 30d data
        $pages = $wpdb->get_results(
            "SELECT id FROM {$this->metrics_table}
             WHERE synced_30d_at IS NOT NULL",
            ARRAY_A
        );

        $updated = 0;

        foreach ($pages as $page) {
            $this->calculate_page_delta($page['id']);
            $updated++;
        }

        Digispot_Logger::info( "Digispot: Calculated deltas for $updated pages" );

        return $updated;
    }

    /**
     * Calculate delta for a single page
     *
     * @param int $page_metric_id Row ID in digispot_page_metrics
     */
    public function calculate_page_delta($page_metric_id) {
        global $wpdb;

        // Get current 30d metrics
        $current = $wpdb->get_row($wpdb->prepare(
            "SELECT gsc_clicks_30d, gsc_impressions_30d, gsc_ctr_30d, gsc_position_30d
             FROM {$this->metrics_table}
             WHERE id = %d",
            $page_metric_id
        ), ARRAY_A);

        if (!$current) return;

        // Get previous 30d (days 31-60)
        $previous = $wpdb->get_row($wpdb->prepare(
            "SELECT
                SUM(clicks) as prev_clicks,
                SUM(impressions) as prev_impressions,
                AVG(position / 100) as prev_position
             FROM {$this->snapshots_table}
             WHERE page_metric_id = %d
               AND metric_date >= DATE_SUB(CURDATE(), INTERVAL 60 DAY)
               AND metric_date < DATE_SUB(CURDATE(), INTERVAL 30 DAY)",
            $page_metric_id
        ), ARRAY_A);

        $prev_clicks = (int) ($previous['prev_clicks'] ?? 0);
        $prev_impressions = (int) ($previous['prev_impressions'] ?? 0);
        $prev_position = (float) ($previous['prev_position'] ?? 0);

        // Calculate deltas
        $delta_clicks = 0;
        $delta_impressions = 0;
        $delta_ctr = 0;
        $delta_position = 0;

        if ($prev_clicks > 0) {
            $delta_clicks = round((($current['gsc_clicks_30d'] - $prev_clicks) / $prev_clicks) * 100, 2);
        }

        if ($prev_impressions > 0) {
            $delta_impressions = round((($current['gsc_impressions_30d'] - $prev_impressions) / $prev_impressions) * 100, 2);

            // Calculate CTR delta
            $prev_ctr = ($prev_clicks / $prev_impressions) * 100;
            $current_ctr = (float) $current['gsc_ctr_30d'];
            if ($prev_ctr > 0) {
                $delta_ctr = round((($current_ctr - $prev_ctr) / $prev_ctr) * 100, 2);
            }
        }

        // Position delta (negative = improved)
        if ($current['gsc_position_30d'] > 0 && $prev_position > 0) {
            $delta_position = round((($current['gsc_position_30d'] - $prev_position) / $prev_position) * 100, 2);
        }

        // Update the page_metrics row with deltas
        $wpdb->update(
            $this->metrics_table,
            [
                'delta_clicks_pct' => $delta_clicks,
                'delta_impressions_pct' => $delta_impressions,
                'delta_ctr_pct' => $delta_ctr,
                'delta_position_pct' => $delta_position
            ],
            ['id' => $page_metric_id],
            ['%f', '%f', '%f', '%f'],
            ['%d']
        );
    }

    /**
     * Get top performing pages
     *
     * @param string $window Time window (7d or 30d)
     * @param string $metric Sort metric (clicks, impressions, position)
     * @param int $limit Number of pages to return
     * @return array Top pages
     */
    public function get_top_pages($window = '7d', $metric = 'clicks', $limit = 20) {
        // Derived from the daily grain like every other window view, so this
        // list sums to the same totals shown above it. Pages Search Console
        // reports but WordPress can't match are kept (post_id null) — the
        // property is the source of truth, not our page registry.
        require_once plugin_dir_path(__FILE__) . 'class-gsc-daily-query.php';
        $daily = new Digispot_GSC_Daily_Query();

        // position isn't an additive column; order by clicks and let the caller
        // sort on the derived value if it needs position ordering.
        $order_by = in_array($metric, array('clicks', 'impressions'), true) ? $metric : 'clicks';

        $rows = array();
        foreach ($daily->top_pages(self::window_to_days($window), $limit, $order_by) as $row) {
            $resolved = $this->resolve_page($row['page_key']);

            $rows[] = array(
                'post_id'     => $resolved['post_id'],
                'url'         => $resolved['url'],
                'wp_matched'  => $resolved['wp_matched'],
                'clicks'      => $row['clicks'],
                'impressions' => $row['impressions'],
                'ctr'         => $row['ctr'],
                'position'    => $row['position'],
                'post_title'  => $resolved['post_id']
                    ? get_the_title($resolved['post_id'])
                    : $resolved['url'],
                'edit_link'   => $resolved['post_id']
                    ? get_edit_post_link($resolved['post_id'], 'raw')
                    : null,
            );
        }

        if ($metric === 'position') {
            usort($rows, function ($a, $b) {
                return $a['position'] <=> $b['position'];
            });
        }

        return $rows;
    }

    /**
     * ============================================
     * SEO INSIGHT: Get Trending Pages (Winners & Losers)
     * ============================================
     *
     * Compares current 7d vs previous 7d to find biggest changes
     */
    public function get_trending_pages($limit = 10, $window = '7d') {
        global $wpdb;

        // Both halves of the comparison come from the daily grain, so this is a
        // like-for-like window-vs-previous-window diff. Previously the current
        // half read the fixed gsc_*_7d columns while the previous half read
        // digispot_metrics_daily — a table nothing ever wrote — so every page
        // was skipped and this widget always rendered empty.
        //
        // Pages that Search Console reports but WordPress can't match are kept
        // (post_id null), because the property is the source of truth here.
        require_once plugin_dir_path(__FILE__) . 'class-gsc-daily-query.php';
        $daily = new Digispot_GSC_Daily_Query();

        $trends = [];
        foreach ($daily->trending_pages(self::window_to_days($window), 100) as $row) {
            $previous_sum = (int) $row['previous_clicks'];
            $current_sum  = (int) $row['clicks'];

            if ($previous_sum <= 0 && $current_sum <= 0) {
                continue;
            }

            $resolved = $this->resolve_page($row['page_key']);
            $change_percent = $previous_sum > 0
                ? (($current_sum - $previous_sum) / $previous_sum) * 100
                : 100.0; // new traffic where there was none

            $trends[] = [
                'post_id' => $resolved['post_id'],
                'url' => $resolved['url'],
                'title' => $resolved['post_id'] ? get_the_title($resolved['post_id']) : $resolved['url'],
                'wp_matched' => $resolved['wp_matched'],
                'current_clicks' => $current_sum,
                'previous_clicks' => $previous_sum,
                'change_percent' => round($change_percent, 1),
                'change_absolute' => $current_sum - $previous_sum,
                'current_impressions' => (int) $row['impressions'],
                'current_position' => (float) $row['position'],
                'current_ctr' => $row['impressions'] > 0
                    ? round(($current_sum / $row['impressions']) * 100, 2)
                    : 0.0,
            ];
        }

        // Sort by absolute change
        usort($trends, function($a, $b) {
            return abs($b['change_percent']) - abs($a['change_percent']);
        });

        // Separate winners and losers
        $winners = array_filter($trends, function($item) {
            return $item['change_absolute'] > 0;
        });
        $losers = array_filter($trends, function($item) {
            return $item['change_absolute'] < 0;
        });

        // Sort winners descending, losers descending by absolute value
        usort($winners, function($a, $b) {
            return $b['change_absolute'] - $a['change_absolute'];
        });
        usort($losers, function($a, $b) {
            return $a['change_absolute'] - $b['change_absolute'];
        });

        return [
            'winners' => array_slice(array_values($winners), 0, $limit),
            'losers' => array_slice(array_values($losers), 0, $limit)
        ];
    }

    /**
     * ============================================
     * SEO INSIGHT: Get Low-Hanging Fruit
     * ============================================
     *
     * Pages with high impressions but low CTR (< 3%)
     * These are easy wins - improve title/meta to boost CTR
     */
    /**
     * Resolve a daily-grain page_key to the post_id/url a widget can link to.
     *
     * IMPORTANT: this is a LEFT-JOIN in spirit — a GSC URL that doesn't map to
     * any WordPress page still comes back (with post_id null and the raw key as
     * its url) instead of being dropped. Search Console reports on the whole
     * property, which routinely includes URLs this WordPress install doesn't
     * own or hasn't matched by slug. Silently filtering those out would make
     * page lists disagree with the site-wide totals above them, and would hide
     * a genuinely wrong property connection behind plausible-looking numbers.
     * Site-wide totals are never filtered this way at all — they always come
     * straight from the daily table.
     */
    private function resolve_page($page_key) {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT post_id, url FROM {$this->metrics_table} WHERE url_hash = %s LIMIT 1",
            $page_key
        ), ARRAY_A);

        return array(
            'post_id'    => $row['post_id'] ?? null,
            'url'        => $row['url'] ?? $page_key,
            // Lets the UI mark rows that Search Console reports but WordPress
            // doesn't recognise, rather than pretending they don't exist.
            'wp_matched' => ! empty($row),
        );
    }

    /**
     * Resolve a Search Console page_key (Digispot_URL_Utils::get_slug_key) to a
     * WordPress post. Unlike resolve_page() this does not depend on the
     * page_metrics table, so query-level insights work right after a sync.
     *
     * Public so update impact and the pages report resolve keys the same way.
     *
     * @return array{post_id:?int,url:string,title:string}
     */
    public static function resolve_slug_key($page_key) {
        static $memo = array();
        if (isset($memo[$page_key])) {
            return $memo[$page_key];
        }
        return $memo[$page_key] = self::resolve_slug_key_uncached($page_key);
    }

    private static function resolve_slug_key_uncached($page_key) {
        if ('__homepage__' === $page_key) {
            $front = (int) get_option('page_on_front');
            return array(
                'post_id' => $front ?: null,
                'url'     => home_url('/'),
                'title'   => $front ? wp_specialchars_decode(get_the_title($front), ENT_QUOTES) : get_bloginfo('name'),
            );
        }
        $url = home_url('/' . ltrim((string) $page_key, '/') . '/');
        if (!class_exists('Digispot_URL_Utils')) {
            require_once plugin_dir_path(dirname(__FILE__)) . 'class-url-utils.php'; // loaded lazily by the sync services
        }
        $post_id = Digispot_URL_Utils::find_post_id($url, $page_key);
        return array(
            'post_id' => $post_id ? (int) $post_id : null,
            'url'     => $post_id ? get_permalink($post_id) : $url,
            'title'   => $post_id ? wp_specialchars_decode(get_the_title($post_id), ENT_QUOTES) : (string) $page_key,
        );
    }

    /**
     * Typical organic CTR by position (industry curve, 2025 desktop+mobile blend).
     * Used as the "what a page at that position usually gets" reference — the
     * score is a comparison, not a promise.
     */
    public static function expected_ctr($position) {
        $p = max(1, (int) ceil((float) $position));
        $curve = array(1 => 0.28, 2 => 0.15, 3 => 0.11, 4 => 0.08, 5 => 0.07, 6 => 0.05, 7 => 0.04, 8 => 0.03, 9 => 0.03, 10 => 0.025);
        if (isset($curve[$p])) {
            return $curve[$p];
        }
        return $p <= 20 ? 0.015 : 0.005;
    }

    /**
     * Monthly search volume per query from Keyword Pulse (exact rows only), when
     * a Digispot account is connected. Misses are null — never 0 — so the UI
     * can say "unknown" instead of "nobody searches this".
     *
     * @param string[] $queries
     * @return array<string,int|null> keyed by normalised query
     */
    private function keyword_volumes(array $queries, &$complete = true) {
        $complete = true;
        if (!class_exists('Digispot_Keyword_Pulse') || !class_exists('Digispot_Cloud_Client')) {
            return array();
        }
        $client = new Digispot_Cloud_Client();
        if (!$client->is_connected()) {
            return array();
        }
        $pulse  = new Digispot_Keyword_Pulse($client);
        $market = $pulse->effective_default_market();
        $out    = array();
        // This runs inside a dashboard request, so the enrichment is bounded: 3 batches
        // at most (answers are cached for a month) with a 4 s timeout each, and the
        // first failure stops it. Missing volumes stay null, never block the list.
        foreach (array_chunk(array_slice($queries, 0, 60), Digispot_Keyword_Pulse::BATCH_MAX) as $chunk) {
            $res = $pulse->batch($chunk, $market, 4);
            foreach ((array) ($res['items'] ?? array()) as $item) {
                $norm       = Digispot_Keyword_Pulse::normalize_keyword($item['keyword']);
                $out[$norm] = (!empty($item['found']) && isset($item['metrics']['searchVolume']))
                    ? (int) $item['metrics']['searchVolume']
                    : null;
            }
            if (empty($res['ok'])) {
                $complete = false;
                break; // quota or outage: stop asking, keep what we have
            }
        }
        return $out;
    }

    /**
     * ============================================
     * SEO INSIGHT: Opportunity score ("what to fix first, worth N clicks")
     * ============================================
     *
     * Query-level striking-distance rows (position 10–20, from gsc_query_daily)
     * scored by the clicks a realistic 3-position push would add, weighted by
     * dataset demand when known. Every input is returned so the UI can explain
     * the number; nothing here is a black box.
     *
     * @return array<int, array{query:string,post_id:?int,url:string,title:string,position:float,position_prev:?float,clicks:int,impressions:int,ctr:float,volume:?int,target_position:int,expected_ctr:float,potential_clicks:int,score:int,reasons:string[]}>
     */
    public function get_opportunity_score($limit = 20, $window = '30d') {
        $limit     = max(1, (int) $limit);
        $cache_key = 'digispot_gsc_opportunity_' . $window;
        $cached    = get_transient($cache_key);
        if (is_array($cached)) {
            return array_slice($cached, 0, $limit);
        }

        require_once plugin_dir_path(__FILE__) . 'class-gsc-daily-query.php';
        $daily = new Digispot_GSC_Daily_Query();
        $days  = self::window_to_days($window);
        $rows  = $daily->striking_distance($days, 20, 200);
        if (empty($rows)) {
            set_transient($cache_key, array(), 15 * MINUTE_IN_SECONDS);
            return array();
        }

        $queries  = array_column($rows, 'query');
        $previous = $daily->query_previous_positions($days, $queries);
        $complete = true;
        $volumes  = $this->keyword_volumes($queries, $complete);
        $scale    = 30 / max(1, $days); // impressions in the window → per month

        $out = array();
        foreach ($rows as $row) {
            $position        = (float) $row['position'];
            $impressions     = (int) $row['impressions'];
            $ctr_now         = (float) $row['ctr'] / 100;
            $target          = (int) max(3, floor($position) - 3);
            $expected        = self::expected_ctr($target);
            $monthly_impr    = $impressions * $scale;
            $potential       = max(0, $monthly_impr * ($expected - $ctr_now));
            $norm            = class_exists('Digispot_Keyword_Pulse') ? Digispot_Keyword_Pulse::normalize_keyword($row['query']) : strtolower(trim($row['query']));
            $volume          = array_key_exists($norm, $volumes) ? $volumes[$norm] : null;
            $demand_bonus    = ($volume !== null && $volume > 0) ? min(2.0, max(1.0, log10($volume) / 3)) : 1.0;
            $score           = (int) round($potential * $demand_bonus);
            $prev            = isset($previous[$row['query']]) ? (float) $previous[$row['query']] : null;

            $reasons = array();
            $reasons[] = $position <= 10 ? 'page 1' : ($position <= 20 ? 'page 2' : 'page 3+');
            $reasons[] = sprintf('CTR %.1f%% vs %.0f%% at #%d', $ctr_now * 100, $expected * 100, $target);
            if ($volume !== null) {
                $reasons[] = $volume >= 1000 ? sprintf('%.1fK searches/mo', $volume / 1000) : sprintf('%d searches/mo', $volume);
            }
            if ($prev !== null) {
                $delta = $position - $prev;
                if ($delta >= 1.5) {
                    $reasons[] = 'dropping';
                } elseif ($delta <= -1.5) {
                    $reasons[] = 'rising';
                }
            }

            $page  = self::resolve_slug_key($row['page_key']);
            $out[] = array(
                'query'            => $row['query'],
                'post_id'          => $page['post_id'],
                'url'              => $page['url'],
                'title'            => $page['title'],
                'position'         => round($position, 1),
                'position_prev'    => $prev !== null ? round($prev, 1) : null,
                'clicks'           => (int) $row['clicks'],
                'impressions'      => $impressions,
                'ctr'              => round($ctr_now * 100, 2),
                'volume'           => $volume,
                'target_position'  => $target,
                'expected_ctr'     => round($expected * 100, 1),
                'potential_clicks' => (int) round($potential),
                'score'            => $score,
                'reasons'          => $reasons,
            );
        }

        usort($out, function ($a, $b) {
            return $b['score'] <=> $a['score'];
        });

        // A partial enrichment (Digispot slow/quota) is retried sooner than a full one.
        set_transient($cache_key, $out, $complete ? HOUR_IN_SECONDS : 10 * MINUTE_IN_SECONDS);
        return array_slice($out, 0, $limit);
    }

    /**
     * ============================================
     * SEO INSIGHT: Keyword cannibalization
     * ============================================
     *
     * Queries where ≥2 of this site's pages each hold ≥20 % of the impressions.
     * The keeper is the page with the better position, then CTR, then clicks;
     * a pair whose loser already canonicals to the keeper is reported as
     * resolved (and excluded unless $include_resolved).
     *
     * @return array<int, array{query:string,impressions:int,severity:string,recommended_post_id:?int,pages:array<int,array{post_id:?int,url:string,title:string,share:float,position:float,clicks:int,impressions:int,ctr:float}>}>
     */
    public function get_cannibalization($limit = 50, $window = '30d', $include_resolved = false) {
        $limit     = max(1, (int) $limit);
        $cache_key = 'digispot_gsc_cannibal_' . $window;
        $cached    = get_transient($cache_key);
        if (!is_array($cached)) {
            require_once plugin_dir_path(__FILE__) . 'class-gsc-daily-query.php';
            $daily  = new Digispot_GSC_Daily_Query();
            $groups = $daily->cannibalized_queries(self::window_to_days($window), 30, 100);
            $cached = array();
            foreach ($groups as $query => $g) {
                $total = max(1, (int) $g['impressions']);
                $pages = array();
                foreach ($g['pages'] as $p) {
                    $share = $p['impressions'] / $total;
                    if ($share < 0.2) {
                        continue;
                    }
                    $resolved = self::resolve_slug_key($p['page_key']);
                    $pages[]  = $resolved + array(
                        'share'       => round($share, 3),
                        'position'    => $p['position'],
                        'clicks'      => $p['clicks'],
                        'impressions' => $p['impressions'],
                        'ctr'         => $p['impressions'] ? round($p['clicks'] / $p['impressions'] * 100, 2) : 0.0,
                    );
                }
                if (count($pages) < 2) {
                    continue;
                }
                // Keeper: best position, then CTR, then clicks.
                usort($pages, function ($a, $b) {
                    if ($a['position'] !== $b['position']) {
                        return $a['position'] <=> $b['position'];
                    }
                    if ($a['ctr'] !== $b['ctr']) {
                        return $b['ctr'] <=> $a['ctr'];
                    }
                    return $b['clicks'] <=> $a['clicks'];
                });
                $keeper   = $pages[0];
                $severity = abs($pages[0]['position'] - $pages[1]['position']) <= 5 ? 'high' : 'medium';

                // Already handled when every loser canonicals to the keeper.
                $resolved_flag = $keeper['post_id'] !== null;
                foreach (array_slice($pages, 1) as $loser) {
                    $canon = $loser['post_id'] ? (string) get_post_meta($loser['post_id'], '_digispot_canonical_url', true) : '';
                    if ('' === $canon || untrailingslashit($canon) !== untrailingslashit($keeper['url'])) {
                        $resolved_flag = false;
                    }
                }

                $cached[] = array(
                    'query'               => (string) $query,
                    'impressions'         => (int) $g['impressions'],
                    'severity'            => $severity,
                    'resolved'            => $resolved_flag,
                    'recommended_post_id' => $keeper['post_id'],
                    'pages'               => $pages,
                );
            }
            set_transient($cache_key, $cached, HOUR_IN_SECONDS);
        }
        $rows = $include_resolved ? $cached : array_values(array_filter($cached, function ($r) { return empty($r['resolved']); }));
        return array_slice($rows, 0, $limit);
    }

    /**
     * ============================================
     * SEO INSIGHT: Content decay (P3-03)
     * ============================================
     *
     * Pages that lost ≥25 % of their clicks versus the previous 28 days (with at
     * least 50 clicks before), plus the queries they lost impressions on and
     * when they were last edited, so a refresh can be targeted.
     */
    public function get_decaying_pages($limit = 20, $window = '30d') {
        $limit     = max(1, (int) $limit);
        $days      = self::window_to_days($window) >= 28 ? 28 : self::window_to_days($window);
        $cache_key = 'digispot_gsc_decay_' . $days;
        $cached    = get_transient($cache_key);
        if (!is_array($cached)) {
            require_once plugin_dir_path(__FILE__) . 'class-gsc-daily-query.php';
            $daily  = new Digispot_GSC_Daily_Query();
            $cached = array();
            foreach ($daily->decaying_pages($days, 50, 25.0, 50) as $row) {
                $page     = self::resolve_slug_key($row['page_key']);
                $cached[] = $page + $row + array(
                    'last_modified'    => $page['post_id'] ? get_post_modified_time('c', true, $page['post_id']) : null,
                    'top_lost_queries' => $daily->page_lost_queries($row['page_key'], $days, 3),
                    'days'             => $days,
                );
            }
            set_transient($cache_key, $cached, HOUR_IN_SECONDS);
        }
        return array_slice($cached, 0, $limit);
    }

    /** Cannibalization pairs in which $post_id is NOT the keeper (for the page-detail notice). */
    public function get_page_cannibalization($post_id) {
        $post_id = (int) $post_id;
        $out     = array();
        foreach ($this->get_cannibalization(100, '30d') as $row) {
            if ((int) $row['recommended_post_id'] === $post_id) {
                continue;
            }
            foreach ($row['pages'] as $p) {
                if ((int) $p['post_id'] === $post_id) {
                    $keeper = null;
                    foreach ($row['pages'] as $k) {
                        if ((int) $k['post_id'] === (int) $row['recommended_post_id']) {
                            $keeper = $k;
                        }
                    }
                    $out[] = array(
                        'query'       => $row['query'],
                        'severity'    => $row['severity'],
                        'impressions' => $row['impressions'],
                        'keeper'      => $keeper,
                    );
                    break;
                }
            }
        }
        return $out;
    }

    public function get_low_hanging_fruit($limit = 10, $window = '30d') {
        // Window-aware and derived from the daily grain: CTR is computed per
        // page over the selected window rather than read from a stored average,
        // so this list matches the summary card above it. It previously read
        // the fixed gsc_*_7d columns, which ignored the selector entirely and
        // — after the daily-grain rewrite — no longer receive data.
        require_once plugin_dir_path(__FILE__) . 'class-gsc-daily-query.php';
        $daily = new Digispot_GSC_Daily_Query();

        $opportunities = array();
        foreach ($daily->low_ctr_pages(self::window_to_days($window), 3.0, 100, $limit * 2) as $row) {
            $opportunities[] = $this->resolve_page($row['page_key']) + $row;
        }

        $formatted = [];
        foreach ($opportunities as $opp) {
            // Calculate potential clicks at 5% CTR (reasonable target)
            $current_ctr = (float) $opp['ctr'];
            $target_ctr = 5.0;
            $impressions = (int) $opp['impressions'];
            $current_clicks = (int) $opp['clicks'];
            $potential_clicks = ($impressions * $target_ctr) / 100;
            $potential_gain = $potential_clicks - $current_clicks;

            $formatted[] = [
                'post_id' => $opp['post_id'],
                'url' => $opp['url'],
                'title' => $opp['post_id'] ? get_the_title($opp['post_id']) : '',
                'clicks' => $current_clicks,
                'impressions' => $impressions,
                'ctr' => round($current_ctr, 2),
                'position' => round((float) $opp['position'], 1),
                'target_ctr' => $target_ctr,
                'potential_clicks' => (int) $potential_clicks,
                'potential_gain' => (int) $potential_gain,
                'opportunity_score' => (int) $potential_gain
            ];
        }

        // Sort by opportunity score (potential gain)
        usort($formatted, function($a, $b) {
            return $b['opportunity_score'] - $a['opportunity_score'];
        });

        return array_slice($formatted, 0, $limit);
    }

    /**
     * ============================================
     * SEO INSIGHT: Get Position Opportunities
     * ============================================
     *
     * Pages ranking 4-20 (page 1-2) - push these to top 3
     * Position 1-3 get majority of clicks
     */
    public function get_position_opportunities($limit = 10, $window = '30d') {
        global $wpdb;

        // Window-aware, impression-weighted position, and NOT restricted to
        // URLs that match a WordPress page — Search Console reports on the
        // whole property.
        require_once plugin_dir_path(__FILE__) . 'class-gsc-daily-query.php';
        $daily = new Digispot_GSC_Daily_Query();

        $opportunities = array();
        foreach ($daily->pages_in_position_band(self::window_to_days($window), 4, 20, 50, $limit) as $row) {
            $resolved = $this->resolve_page($row['page_key']);
            $keywords_json = $resolved['post_id']
                ? $wpdb->get_var($wpdb->prepare(
                    "SELECT gsc_top_keywords FROM {$this->metrics_table} WHERE post_id = %d",
                    $resolved['post_id']
                ))
                : null;

            $opportunities[] = $resolved + $row + array('gsc_top_keywords' => $keywords_json);
        }

        $formatted = [];
        foreach ($opportunities as $opp) {
            $position = (float) $opp['position'];
            $impressions = (int) $opp['impressions'];
            $current_clicks = (int) $opp['clicks'];

            // Estimate CTR improvement if moving to position 3
            // Position 3 averages ~15% CTR, position 4-10 averages ~5% CTR
            $estimated_top3_ctr = 15.0;
            $potential_clicks = ($impressions * $estimated_top3_ctr) / 100;
            $potential_gain = $potential_clicks - $current_clicks;

            // Get top keyword for this page
            $keywords = json_decode($opp['gsc_top_keywords'], true);
            $top_keyword = !empty($keywords) ? $keywords[0]['query'] : '';

            $formatted[] = [
                'post_id' => $opp['post_id'],
                'url' => $opp['url'],
                'title' => $opp['post_id'] ? get_the_title($opp['post_id']) : '',
                'clicks' => $current_clicks,
                'impressions' => $impressions,
                'ctr' => round((float) $opp['ctr'], 2),
                'position' => round($position, 1),
                'top_keyword' => $top_keyword,
                'estimated_top3_ctr' => $estimated_top3_ctr,
                'potential_clicks' => (int) $potential_clicks,
                'potential_gain' => (int) $potential_gain,
                'positions_to_gain' => max(0, $position - 3)
            ];
        }

        // Cache for 2 hours
        return $formatted;
    }

    /**
     * ============================================
     * SEO INSIGHT: Get Index Coverage Stats
     * ============================================
     *
     * Compare published WordPress pages vs pages in GSC
     * Shows coverage percentage and missing pages
     */
    public function get_index_coverage() {
        global $wpdb;

        // Get total published posts and pages
        $published_posts = wp_count_posts('post');
        $published_pages = wp_count_posts('page');
        $total_published = ($published_posts->publish ?? 0) + ($published_pages->publish ?? 0);

        // Count pages with GSC data (7d window)
        $pages_in_gsc = $wpdb->get_var(
            "SELECT COUNT(DISTINCT post_id)
             FROM {$this->metrics_table}
             WHERE post_id IS NOT NULL
               AND post_id > 0
               AND synced_7d_at IS NOT NULL"
        );

        // Calculate coverage percentage
        $coverage_percent = $total_published > 0
            ? round(($pages_in_gsc / $total_published) * 100, 1)
            : 0;

        // Find published posts/pages NOT in GSC (not indexed or no traffic)
        $missing_pages = $wpdb->get_results(
            "SELECT p.ID, p.post_title, p.post_type, p.post_date, p.post_password
             FROM {$wpdb->posts} p
             LEFT JOIN {$this->metrics_table} m ON p.ID = m.post_id
             WHERE p.post_status = 'publish'
               AND p.post_type IN ('post', 'page')
               AND (m.post_id IS NULL OR m.synced_7d_at IS NULL)
             ORDER BY p.post_date DESC
             LIMIT 20",
            ARRAY_A
        );

        // Format missing pages with diagnostic analysis
        $missing_formatted = [];
        foreach ($missing_pages as $page) {
            $post_id = (int) $page['ID'];
            $permalink = get_permalink($post_id);

            // Diagnose why this page isn't in Google
            $issues = [];

            // 1. noindex set in Digispot or in another SEO plugin's robots meta
            $digispot_robots = get_post_meta($post_id, '_digispot_meta_robots', true);
            $yoast_robots = get_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', true);
            $rankmath_robots = get_post_meta($post_id, 'rank_math_robots', true);
            $aioseo_robots = get_post_meta($post_id, '_aioseo_robots_default', true);

            $is_noindex = (
                (!empty($digispot_robots) && strpos($digispot_robots, 'noindex') !== false) ||
                ($yoast_robots === '1' || $yoast_robots === 'noindex') ||
                (is_array($rankmath_robots) && in_array('noindex', $rankmath_robots)) ||
                ($aioseo_robots === '0') // AIOSEO: 0 = noindex (exclude false check as empty meta returns false)
            );

            if ($is_noindex) {
                $issues[] = ['type' => 'noindex', 'severity' => 'critical', 'message' => __( 'Blocked by noindex meta tag', 'digispot-ai' )];
            }

            // 2. Check if password protected
            if (!empty($page['post_password'])) {
                $issues[] = ['type' => 'password', 'severity' => 'critical', 'message' => __( 'Password protected', 'digispot-ai' )];
            }

            // 3. Check age - recently published?
            $published_timestamp = strtotime($page['post_date']);
            $days_old = floor((time() - $published_timestamp) / 86400);
            if ($days_old <= 7) {
                $issues[] = ['type' => 'new', 'severity' => 'info', 'message' => sprintf( /* translators: %s: days old */ __( 'Published %s days ago (Google needs time)', 'digispot-ai' ), $days_old )];
            }

            // 4. Check internal link count (check if table exists first)
            $internal_links_table = $wpdb->prefix . 'digispot_internal_links';
            $table_exists = Digispot_Database_Helper::table_exists($internal_links_table);

            $internal_links = 0;
            if ($table_exists) {
                $internal_links = Digispot_Database_Helper::safe_get_var(
                    "SELECT COUNT(*) FROM %i WHERE target_post_id = %d",
                    $internal_links_table,
                    array($post_id)
                );
            }

            if ($table_exists && ($internal_links === null || $internal_links == 0)) {
                $issues[] = ['type' => 'orphan', 'severity' => 'high', 'message' => __( 'No internal links (orphan page)', 'digispot-ai' )];
            }

            // 5. Check if in sitemap (basic check - if published and not noindex, it should be)
            // We assume sitemap includes all published, non-noindex pages

            // Determine primary issue
            $primary_issue = 'unknown';
            $primary_severity = 'warning';

            if (!empty($issues)) {
                // Prioritize: critical > high > info
                foreach (['critical', 'high', 'info'] as $sev) {
                    foreach ($issues as $issue) {
                        if ($issue['severity'] === $sev) {
                            $primary_issue = $issue['type'];
                            $primary_severity = $sev;
                            break 2;
                        }
                    }
                }
            } elseif ($days_old > 30) {
                // Old page with no obvious issues - might be low quality or not crawled yet
                $issues[] = ['type' => 'uncrawled', 'severity' => 'warning', 'message' => __( 'Not crawled by Google yet', 'digispot-ai' )];
                $primary_issue = 'uncrawled';
                $primary_severity = 'warning';
            }

            $missing_formatted[] = [
                'id' => $post_id,
                'title' => $page['post_title'],
                'type' => $page['post_type'],
                'published_date' => $page['post_date'],
                'days_old' => $days_old,
                'edit_link' => get_edit_post_link($post_id, 'raw'),
                'permalink' => $permalink,
                'internal_links' => (int) ($internal_links ?? 0),
                'issues' => $issues,
                'primary_issue' => $primary_issue,
                'primary_severity' => $primary_severity
            ];
        }

        return [
            'total_published' => (int) $total_published,
            'pages_in_gsc' => (int) $pages_in_gsc,
            'coverage_percent' => $coverage_percent,
            'missing_count' => count($missing_pages),
            'missing_pages' => $missing_formatted,
            'breakdown' => [
                'posts' => [
                    'published' => (int) ($published_posts->publish ?? 0),
                    'in_gsc' => $wpdb->get_var(
                        "SELECT COUNT(DISTINCT post_id)
                         FROM {$this->metrics_table} m
                         JOIN {$wpdb->posts} p ON m.post_id = p.ID
                         WHERE p.post_type = 'post'
                           AND p.post_status = 'publish'
                           AND m.synced_7d_at IS NOT NULL"
                    )
                ],
                'pages' => [
                    'published' => (int) ($published_pages->publish ?? 0),
                    'in_gsc' => $wpdb->get_var(
                        "SELECT COUNT(DISTINCT post_id)
                         FROM {$this->metrics_table} m
                         JOIN {$wpdb->posts} p ON m.post_id = p.ID
                         WHERE p.post_type = 'page'
                           AND p.post_status = 'publish'
                           AND m.synced_7d_at IS NOT NULL"
                    )
                ]
            ]
        ];
    }

    /**
     * Get country statistics (top 10 + Others)
     *
     * @param string $window Time window (7d, 14d, or 30d)
     * @param int $limit Number of countries to return (default 10, max 11 with Others)
     * @return array Country stats with clicks, impressions, percentages
     */
    public function get_country_stats($window = '7d', $limit = 10) {
        global $wpdb;

        // Same rows as the summary and device split, grouped by country.
        require_once plugin_dir_path(__FILE__) . 'class-gsc-daily-query.php';
        require_once plugin_dir_path(__FILE__) . '../class-gsc-sync-service.php';

        $daily = new Digispot_GSC_Daily_Query();
        $rows  = $daily->by_country(self::window_to_days($window), $limit);
        $names = Digispot_GSC_Sync_Service::get_country_names();

        $countries = array();
        $rank = 1;
        foreach ($rows as $row) {
            $code = $row['country'];
            $countries[] = array(
                'rank'         => $rank++,
                'country_code' => $code,
                'country_name' => $names[$code] ?? $code,
                'clicks'       => $row['clicks'],
                'impressions'  => $row['impressions'],
                'ctr'          => $row['ctr'],
                'position'     => $row['position'],
                'percentage'   => $row['percentage'],
            );
        }

        return array(
            'window'           => $window,
            'countries'        => $countries,
            'total_countries'  => count($countries),
            'coverage_through' => $daily->coverage_through(),
            'synced_at'        => $daily->last_synced_at(),
        );
    }

}

/**
 * A canonical change resolves (or re-opens) a cannibalization pair, so the
 * hour-long insight caches must not keep showing the old state after the user
 * applies the fix. Cheap: only the canonical meta key triggers it.
 */
function digispot_gsc_flush_insight_caches_on_canonical($meta_id, $object_id, $meta_key) {
    if ('_digispot_canonical_url' !== $meta_key) {
        return;
    }
    foreach (Digispot_Google_Window::keys() as $window) {
        delete_transient('digispot_gsc_cannibal_' . $window);
    }
}
add_action('added_post_meta', 'digispot_gsc_flush_insight_caches_on_canonical', 10, 3);
add_action('updated_post_meta', 'digispot_gsc_flush_insight_caches_on_canonical', 10, 3);
add_action('deleted_post_meta', 'digispot_gsc_flush_insight_caches_on_canonical', 10, 3);

/** Drop every query-level insight cache (called after a Search Console sync writes new rows). */
function digispot_gsc_flush_all_insight_caches() {
    foreach (Digispot_Google_Window::keys() as $window) {
        delete_transient('digispot_gsc_opportunity_' . $window);
        delete_transient('digispot_gsc_cannibal_' . $window);
    }
    // Pages report (its class is only loaded on REST requests; the helper lives in init.php).
    if (function_exists('digispot_google_services_flush_pages_report')) {
        digispot_google_services_flush_pages_report();
    }
    // Update-impact summaries read the same daily rows.
    if (class_exists('Digispot_Google_Incidents')) {
        Digispot_Google_Incidents::flush_impact_cache();
    }
    foreach (array(7, 14, 28) as $days) {
        delete_transient('digispot_gsc_decay_' . $days);
    }
    // The Overview reads the same rows.
    delete_transient('digispot_overview_cache');
}
