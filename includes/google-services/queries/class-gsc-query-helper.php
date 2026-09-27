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
        $results = $wpdb->get_results(
            "SELECT gsc_top_keywords, url, post_id
             FROM {$this->metrics_table}
             WHERE gsc_top_keywords IS NOT NULL
               AND synced_7d_at IS NOT NULL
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
                $keywords_map[$query]['ctr'] += $kw['ctr'];
                $keywords_map[$query]['position'] += $kw['position'];
                $keywords_map[$query]['count']++;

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
            $kw['ctr'] = round($kw['ctr'] / $kw['count'], 2);
            $kw['position'] = round($kw['position'] / $kw['count'], 1);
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
                'No GSC data found for this page',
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
        $map = array('7d' => 7, '14d' => 14, '30d' => 30, '90d' => 90);
        return isset($map[$window]) ? $map[$window] : 7;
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
        $has_previous_period = $earliest !== null
            && $earliest <= gmdate('Y-m-d', strtotime('-' . ($days * 2) . ' days'));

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

            // 1. Check if noindex meta tag is set (check Digispot AI, Yoast, RankMath, AIOSEO)
            $digispot_robots = get_post_meta($post_id, 'digispot_meta_robots', true);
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
                $issues[] = ['type' => 'noindex', 'severity' => 'critical', 'message' => 'Blocked by noindex meta tag'];
            }

            // 2. Check if password protected
            if (!empty($page['post_password'])) {
                $issues[] = ['type' => 'password', 'severity' => 'critical', 'message' => 'Password protected'];
            }

            // 3. Check age - recently published?
            $published_timestamp = strtotime($page['post_date']);
            $days_old = floor((time() - $published_timestamp) / 86400);
            if ($days_old <= 7) {
                $issues[] = ['type' => 'new', 'severity' => 'info', 'message' => "Published {$days_old} days ago (Google needs time)"];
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
                $issues[] = ['type' => 'orphan', 'severity' => 'high', 'message' => 'No internal links (orphan page)'];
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
                $issues[] = ['type' => 'uncrawled', 'severity' => 'warning', 'message' => 'Not crawled by Google yet'];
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
