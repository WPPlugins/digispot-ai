<?php
/**
 * Google Analytics 4 Query Helper
 *
 * Encapsulates site-wide GA4 aggregation queries (top pages, channels,
 * countries, devices, trend) sourced from already-synced tables — no live
 * Analytics Data API calls on page load.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services/queries
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-database-helper.php';

class Digispot_GA4_Query_Helper {

    private $metrics_table;
    private $country_table;
    private $device_table;
    private $trends_table;

    public function __construct() {
        global $wpdb;
        $this->metrics_table = $wpdb->prefix . 'digispot_page_metrics';
        $this->country_table = $wpdb->prefix . 'digispot_ga4_country_stats';
        $this->device_table = $wpdb->prefix . 'digispot_ga4_device_stats';
        $this->trends_table = $wpdb->prefix . 'digispot_ga4_daily_trends';
    }

    /**
     * Site-wide KPI totals for a window (users, sessions, pageviews, bounce,
     * avg session duration, conversions).
     *
     * @param string $window today|7d|14d|30d
     * @return array
     */
    /** Every window is a slice of the same daily table — no special cases. */
    public static function window_to_days($window) {
        $map = array('today' => 1, '7d' => 7, '14d' => 14, '30d' => 30, '90d' => 90);
        return isset($map[$window]) ? $map[$window] : 7;
    }

    public function get_summary($window = '7d') {
        // Derived from the raw daily grain. Bounce rate and average engagement
        // time are computed from summed counts (engaged_sessions / sessions and
        // engagement_time_sum / sessions), never by averaging Google's
        // already-averaged rates — that would weight a 1-session page the same
        // as a 10,000-session one, and cannot be re-aggregated per window.
        require_once plugin_dir_path(__FILE__) . 'class-ga4-daily-query.php';
        $daily  = new Digispot_GA4_Daily_Query();
        $days   = self::window_to_days($window);
        $totals = $daily->site_totals($days);

        return array(
            'pages_with_data'      => $daily->distinct_pages($days),
            // Sum of per-day active users, NOT unique users over the window:
            // GA4 de-duplicates within whichever range it is asked for, so this
            // runs higher than GA4's own figure for any window past one day.
            // Named explicitly so the UI cannot present it as "Users".
            'daily_users_sum'      => $totals['daily_users_sum'],
            'total_sessions'       => $totals['sessions'],
            'total_pageviews'      => $totals['pageviews'],
            'avg_bounce_rate'      => round($totals['bounce_rate'], 1),
            'avg_session_duration' => $totals['sessions'] > 0 ? $totals['avg_engagement_time'] : null,
            'total_conversions'    => $totals['conversions'],
            'coverage_through'     => $daily->coverage_through(),
            'synced_at'            => $daily->last_synced_at(),
        );
    }




    /**
     * Top pages by sessions for the window.
     *
     * @param string $window 7d|14d|30d
     * @param int $limit
     * @return array
     */
    public function get_top_pages($window = '7d', $limit = 10) {
        global $wpdb;

        // Same daily grain as the KPI cards, so this list reconciles with them.
        require_once plugin_dir_path(__FILE__) . 'class-ga4-daily-query.php';
        $daily = new Digispot_GA4_Daily_Query();
        $metrics_table = $wpdb->prefix . 'digispot_page_metrics';

        $rows = array();
        foreach ($daily->top_pages(self::window_to_days($window), $limit, 'sessions') as $row) {
            // LEFT-JOIN style: GA4 paths with no matching WordPress page are
            // kept rather than dropped, so totals above still add up.
            $page = $wpdb->get_row($wpdb->prepare(
                "SELECT post_id, url FROM {$metrics_table} WHERE url_hash = %s LIMIT 1",
                $row['page_key']
            ), ARRAY_A) ?: array();

            $post_id = ! empty($page['post_id']) ? $page['post_id'] : null;
            $url     = ! empty($page['url']) ? $page['url'] : $row['page_key'];

            $rows[] = array(
                'post_id'     => $post_id,
                'url'         => $url,
                'wp_matched'  => ! empty($page),
                'daily_users_sum' => $row['daily_users_sum'],
                'sessions'    => $row['sessions'],
                'pageviews'   => $row['pageviews'],
                'bounce_rate' => $row['bounce_rate'],
                'conversions' => $row['conversions'],
                'title'       => $post_id ? get_the_title($post_id) : $url,
                'edit_link'   => $post_id ? get_edit_post_link($post_id, 'raw') : null,
            );
        }

        return $rows;
    }

    /**
     * Aggregate traffic-source/channel breakdown across all pages'
     * ga4_top_sources JSON for the window.
     *
     * @param string $window 7d|14d|30d (only 7d currently stores sources)
     * @param int $limit
     * @return array
     */
    public function get_traffic_channels($window = '7d', $limit = 8) {
        // ga4_top_sources is only populated by the 7d sync today.
        $rows = Digispot_Database_Helper::safe_get_results(
            "SELECT ga4_top_sources
             FROM %i
             WHERE ga4_top_sources IS NOT NULL
               AND synced_7d_at IS NOT NULL
             LIMIT 2000",
            $this->metrics_table,
            array(),
            ARRAY_A
        );

        if (! is_array($rows)) {
            return array('total_sessions' => 0, 'channels' => array());
        }

        $channels = array();
        $total_sessions = 0;

        foreach ($rows as $row) {
            $sources = json_decode($row['ga4_top_sources'], true);
            if (!$sources) {
                continue;
            }
            foreach ($sources as $source) {
                $name = $source['source'] ?? 'Unknown';
                if (!isset($channels[$name])) {
                    $channels[$name] = array('channel' => $name, 'sessions' => 0, 'users' => 0);
                }
                $channels[$name]['sessions'] += (int) ($source['sessions'] ?? 0);
                $channels[$name]['users'] += (int) ($source['users'] ?? 0);
                $total_sessions += (int) ($source['sessions'] ?? 0);
            }
        }

        $channels = array_values($channels);
        usort($channels, function ($a, $b) {
            return $b['sessions'] - $a['sessions'];
        });

        foreach ($channels as &$channel) {
            $channel['percentage'] = $total_sessions > 0
                ? round(($channel['sessions'] / $total_sessions) * 100, 1)
                : 0;
        }

        return array(
            'total_sessions' => $total_sessions,
            'channels' => array_slice($channels, 0, $limit),
        );
    }

    /**
     * Top countries by sessions from the synced country-stats table.
     *
     * @param string $window 7d|14d|30d
     * @param int $limit
     * @return array
     */
    public function get_country_stats($window = '7d', $limit = 10) {
        require_once plugin_dir_path(__FILE__) . 'class-ga4-daily-query.php';
        $daily = new Digispot_GA4_Daily_Query();
        $rows  = $daily->by_country(self::window_to_days($window), $limit);

        $out  = array();
        $rank = 1;
        foreach ($rows as $row) {
            $out[] = array(
                'country_rank' => $rank++,
                'country_name' => $row['country'],
                'users'        => (int) $row['daily_users_sum'],
                'sessions'     => (int) $row['sessions'],
                'pageviews'    => (int) $row['pageviews'],
                'bounce_rate'  => (float) $row['bounce_rate'],
                'percentage'   => (float) $row['percentage'],
            );
        }

        return $out;
    }

    /**
     * Device-category breakdown (mobile/desktop/tablet) from the synced
     * device-stats table.
     *
     * @param string $window 7d|14d|30d
     * @return array
     */
    public function get_device_breakdown($window = '7d') {
        require_once plugin_dir_path(__FILE__) . 'class-ga4-daily-query.php';
        $daily = new Digispot_GA4_Daily_Query();
        $rows  = $daily->by_device(self::window_to_days($window));

        $devices = array();
        $total   = 0;
        foreach ($rows as $row) {
            $sessions = (int) $row['sessions'];
            $total   += $sessions;
            $devices[] = array(
                'device_category' => $row['device'],
                'users'           => (int) $row['daily_users_sum'],
                'sessions'        => $sessions,
                'pageviews'       => (int) $row['pageviews'],
                'bounce_rate'     => (float) $row['bounce_rate'],
                'percentage'      => (float) $row['percentage'],
            );
        }

        return array('total_sessions' => $total, 'devices' => $devices);
    }

    /**
     * Daily users/sessions/pageviews trend for the requested number of days.
     *
     * @param int $days
     * @return array
     */
    public function get_trend($days = 30) {
        require_once plugin_dir_path(__FILE__) . 'class-ga4-daily-query.php';
        $daily = new Digispot_GA4_Daily_Query();
        $out   = array();
        foreach ($daily->daily_series($days) as $row) {
            $out[] = array(
                'metric_date' => $row['metric_date'],
                'users'       => (int) $row['daily_users_sum'],
                'sessions'    => (int) $row['sessions'],
                'pageviews'   => (int) $row['pageviews'],
            );
        }

        return $out;
    }
}
