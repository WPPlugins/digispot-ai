<?php
/**
 * GA4 Daily Query — window slicing over the raw daily grain.
 *
 * Mirrors Digispot_GSC_Daily_Query: every window and breakdown derives from
 * wp_digispot_ga4_daily, so the KPI cards, device split, geo split and trend
 * line all sum the same rows and cannot contradict each other.
 *
 * RATIOS ARE DERIVED, NEVER STORED. Bounce rate comes from
 * 1 - SUM(engaged_sessions)/SUM(sessions), and average engagement time from
 * SUM(engagement_time_sum)/SUM(sessions). Storing them pre-averaged — as the
 * old schema did — means averaging averages across pages and days, which
 * weights a 1-session page the same as a 10,000-session one and cannot be
 * re-aggregated into a different window at all.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services/queries
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_GA4_Daily_Query {

    private $table;

    public function __construct() {
        global $wpdb;
        $this->table = $wpdb->prefix . 'digispot_ga4_daily';
    }

    private function metric_select() {
        // NOTE: `users` is deliberately exposed as daily_users_sum, NOT as a
        // unique-user count. GA4 de-duplicates activeUsers WITHIN the range it
        // is asked for, so a visitor returning on 5 days counts once in GA4's
        // own 30-day report but 5 times in SUM(users) here. A unique count over
        // an arbitrary window simply cannot be reconstructed from daily rows —
        // it needs its own unduplicated request per window. Sessions,
        // pageviews, conversions and engaged_sessions ARE additive and safe.
        return "SUM(users) AS daily_users_sum,
                SUM(sessions) AS sessions,
                SUM(pageviews) AS pageviews,
                SUM(conversions) AS conversions,
                (1 - SUM(engaged_sessions) / NULLIF(SUM(sessions), 0)) * 100 AS bounce_rate,
                SUM(engagement_time_sum) / NULLIF(SUM(sessions), 0) AS avg_engagement_time";
    }

    private function shape($row) {
        return array(
            'daily_users_sum'     => (int) ($row['daily_users_sum'] ?? 0),
            'sessions'            => (int) ($row['sessions'] ?? 0),
            'pageviews'           => (int) ($row['pageviews'] ?? 0),
            'conversions'         => (int) ($row['conversions'] ?? 0),
            'bounce_rate'         => round((float) ($row['bounce_rate'] ?? 0), 2),
            'avg_engagement_time' => round((float) ($row['avg_engagement_time'] ?? 0), 2),
        );
    }

    /**
     * Per-page GA4 totals for a window, limited to the given page keys (the
     * pages report joins these onto Search Console rows).
     *
     * @return array<string, array>
     */
    public function pages_by_keys($days, array $keys) {
        global $wpdb;
        $keys = array_values(array_unique(array_map('strval', $keys)));
        if (!$keys) {
            return array();
        }
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT page_key, {$this->metric_select()}
                 FROM {$this->table}
                 WHERE metric_date >= %s AND page_key IN (" . implode(',', array_fill(0, count($keys), '%s')) . ")
                 GROUP BY page_key",
                array_merge(array($this->since($days)), $keys)
            ),
            ARRAY_A
        );
        $out = array();
        foreach ($rows ?: array() as $row) {
            $out[$row['page_key']] = $this->shape($row);
        }
        return $out;
    }

    /** Last `$days` dates of data, ending on the newest GA4 date held (see the GSC query). */
    private function since($days) {
        if (null === $this->anchor) {
            $this->anchor = (string) ($this->coverage_through() ?: '');
        }
        $days = max(1, (int) $days);
        if ('' !== $this->anchor) {
            return gmdate('Y-m-d', strtotime($this->anchor . ' UTC') - ($days - 1) * DAY_IN_SECONDS);
        }
        return gmdate('Y-m-d', strtotime('-' . $days . ' days'));
    }

    /** @var string|null Newest metric_date (memo for since()). */
    private $anchor = null;

    /**
     * How many distinct pages have data in the window.
     *
     * A COUNT in the database, not count() over a fetched page list — the
     * caller only wants the number, and materializing thousands of aggregated
     * rows in PHP to call count() on them is pure waste.
     */
    public function distinct_pages($days = 7) {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT page_key) FROM {$this->table} WHERE metric_date >= %s",
                $this->since($days)
            )
        );
    }

    public function site_totals($days = 7) {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT {$this->metric_select()} FROM {$this->table} WHERE metric_date >= %s",
                $this->since($days)
            ),
            ARRAY_A
        );

        return $this->shape($row ?: array());
    }

    public function top_pages($days = 7, $limit = 20, $order_by = 'sessions') {
        global $wpdb;

        $allowed  = array('sessions', 'users', 'pageviews', 'conversions');
        $order_by = in_array($order_by, $allowed, true) ? $order_by : 'sessions';

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT page_key, {$this->metric_select()}
                 FROM {$this->table}
                 WHERE metric_date >= %s
                 GROUP BY page_key
                 ORDER BY SUM({$order_by}) DESC
                 LIMIT %d",
                $this->since($days),
                max(1, (int) $limit)
            ),
            ARRAY_A
        );

        return array_map(function ($row) {
            return array('page_key' => $row['page_key']) + $this->shape($row);
        }, $rows ?: array());
    }

    public function by_device($days = 7) {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT device, {$this->metric_select()}
                 FROM {$this->table}
                 WHERE metric_date >= %s AND device <> ''
                 GROUP BY device
                 ORDER BY SUM(sessions) DESC",
                $this->since($days)
            ),
            ARRAY_A
        );

        return $this->with_share($rows ?: array(), 'device');
    }

    public function by_country($days = 7, $limit = 10) {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT country, {$this->metric_select()}
                 FROM {$this->table}
                 WHERE metric_date >= %s AND country <> ''
                 GROUP BY country
                 ORDER BY SUM(sessions) DESC
                 LIMIT %d",
                $this->since($days),
                max(1, (int) $limit)
            ),
            ARRAY_A
        );

        return $this->with_share($rows ?: array(), 'country');
    }

    private function with_share($rows, $key) {
        $total = 0;
        foreach ($rows as $row) {
            $total += (int) $row['sessions'];
        }

        $out = array();
        foreach ($rows as $row) {
            $shaped = $this->shape($row);
            $out[]  = array($key => $row[$key])
                + $shaped
                + array('percentage' => $total > 0 ? round(($shaped['sessions'] / $total) * 100, 2) : 0.0);
        }

        return $out;
    }

    public function daily_series($days = 30) {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT metric_date, {$this->metric_select()}
                 FROM {$this->table}
                 WHERE metric_date >= %s
                 GROUP BY metric_date
                 ORDER BY metric_date ASC",
                $this->since($days)
            ),
            ARRAY_A
        );

        return array_map(function ($row) {
            return array('metric_date' => $row['metric_date']) + $this->shape($row);
        }, $rows ?: array());
    }

    /**
     * Last day we hold GA4 data for. GA4's lag is much shorter than Search
     * Console's, but it is still not "now" — report coverage, don't imply it.
     */
    public function coverage_through() {
        global $wpdb;
        return $wpdb->get_var("SELECT MAX(metric_date) FROM {$this->table}") ?: null;
    }

    /** Totals over an explicit inclusive range, plus the engaged-session count. */
    private function totals_between($from, $to) {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT {$this->metric_select()}, SUM(engaged_sessions) AS engaged_sessions, COUNT(DISTINCT metric_date) AS days
                 FROM {$this->table}
                 WHERE metric_date BETWEEN %s AND %s",
                $from,
                $to
            ),
            ARRAY_A
        );
        $row = $row ?: array();
        return $this->shape($row) + array(
            'engaged_sessions' => (int) ($row['engaged_sessions'] ?? 0),
            'days'             => (int) ($row['days'] ?? 0),
        );
    }

    /**
     * Current vs the previous equal window, both ending on the newest GA4 date.
     *
     * @return array{cur:array,prior:array|null,through:string|null}
     */
    public function compare($days = 28) {
        $end = $this->coverage_through();
        if (!$end) {
            return array('cur' => $this->totals_between('1970-01-01', '1970-01-01'), 'prior' => null, 'through' => null);
        }
        $days      = max(1, (int) $days);
        $end_ts    = strtotime($end . ' UTC');
        $now_since = gmdate('Y-m-d', $end_ts - ($days - 1) * DAY_IN_SECONDS);
        $prev_from = gmdate('Y-m-d', $end_ts - (2 * $days - 1) * DAY_IN_SECONDS);
        $prev_end  = gmdate('Y-m-d', $end_ts - $days * DAY_IN_SECONDS);
        $prior     = $this->totals_between($prev_from, $prev_end);
        return array(
            'cur'     => $this->totals_between($now_since, $end),
            'prior'   => $prior['days'] > 0 && $prior['sessions'] > 0 ? $prior : null,
            'through' => $end,
        );
    }

    /**
     * Pages with the lowest engagement rate among those with real traffic.
     *
     * @return array<int, array{page_key:string,sessions:int,rate:float}>
     */
    public function least_engaged($days = 28, $min_sessions = 50, $limit = 3) {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT page_key, SUM(sessions) AS sessions,
                        SUM(engaged_sessions) / NULLIF(SUM(sessions), 0) AS rate
                 FROM {$this->table}
                 WHERE metric_date >= %s
                 GROUP BY page_key
                 HAVING sessions >= %d
                 ORDER BY rate ASC, sessions DESC
                 LIMIT %d",
                $this->since($days),
                max(1, (int) $min_sessions),
                max(1, (int) $limit)
            ),
            ARRAY_A
        );
        $out = array();
        foreach ($rows ?: array() as $row) {
            $out[] = array(
                'page_key' => (string) $row['page_key'],
                'sessions' => (int) $row['sessions'],
                'rate'     => round((float) $row['rate'], 3),
            );
        }
        return $out;
    }

    /** @return string Prefixed name of the channel and city grain table. */
    private function dims_table() {
        global $wpdb;
        return $wpdb->prefix . 'digispot_ga4_dims_daily';
    }

    /**
     * Sessions by default channel group for the window, biggest first.
     *
     * @return array<int, array{channel:string,sessions:int,conversions:int}>
     */
    public function channels($days = 28) {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT dim_value AS channel, SUM(sessions) AS sessions, SUM(conversions) AS conversions
                 FROM %i
                 WHERE dim = 'channel' AND metric_date >= %s
                 GROUP BY dim_value
                 ORDER BY SUM(sessions) DESC",
                $this->dims_table(),
                $this->since($days)
            ),
            ARRAY_A
        );
        return array_map(static function ($r) {
            return array('channel' => (string) $r['channel'], 'sessions' => (int) $r['sessions'], 'conversions' => (int) $r['conversions']);
        }, $rows ?: array());
    }

    /**
     * Sessions per day per channel, oldest first.
     *
     * @return array<int, array{metric_date:string,channel:string,sessions:int}>
     */
    public function channel_series($days = 90) {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT metric_date, dim_value AS channel, SUM(sessions) AS sessions
                 FROM %i
                 WHERE dim = 'channel' AND metric_date >= %s
                 GROUP BY metric_date, dim_value
                 ORDER BY metric_date ASC",
                $this->dims_table(),
                $this->since($days)
            ),
            ARRAY_A
        );
        return array_map(static function ($r) {
            return array('metric_date' => (string) $r['metric_date'], 'channel' => (string) $r['channel'], 'sessions' => (int) $r['sessions']);
        }, $rows ?: array());
    }

    /**
     * Top cities by sessions for the window.
     *
     * @return array<int, array{city:string,country:string,sessions:int}>
     */
    public function cities($days = 28, $limit = 5) {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT dim_value AS city, country, SUM(sessions) AS sessions
                 FROM %i
                 WHERE dim = 'city' AND metric_date >= %s
                 GROUP BY dim_value, country
                 ORDER BY SUM(sessions) DESC
                 LIMIT %d",
                $this->dims_table(),
                $this->since($days),
                max(1, (int) $limit)
            ),
            ARRAY_A
        );
        return array_map(static function ($r) {
            return array('city' => (string) $r['city'], 'country' => (string) $r['country'], 'sessions' => (int) $r['sessions']);
        }, $rows ?: array());
    }

    public function last_synced_at() {
        global $wpdb;
        return $wpdb->get_var("SELECT MAX(synced_at) FROM {$this->table}") ?: null;
    }
}
