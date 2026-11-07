<?php
/**
 * GSC Daily Query — window slicing over the raw daily grain.
 *
 * Every duration window (7/14/30/90d, or any custom N) and every breakdown
 * (device, country, trend, top pages) is derived from wp_digispot_gsc_daily.
 * Because all of them slice the SAME rows, their totals reconcile by
 * construction. The previous design synced each window as its own
 * pre-aggregated API call with a different dimension set, and Google's
 * per-query anonymization pruned different rows from each — which is why the
 * summary card could report 0 clicks while the geographic widget reported 4
 * for the same window on the same screen.
 *
 * RATIOS ARE NEVER STORED, ONLY DERIVED. CTR is SUM(clicks)/SUM(impressions),
 * not the mean of per-page CTRs — a page with 1 impression and 1 click must not
 * count as much as a homepage with 10,000 impressions. Average position is
 * SUM(position * impressions)/SUM(impressions) for the same reason. This is how
 * Search Console itself reports both.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services/queries
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_GSC_Daily_Query {

    /** Rows with fewer impressions than this are statistical noise, not opportunities. */
    const DEFAULT_MIN_IMPRESSIONS = 10;

    private $table;
    private $query_table;

    public function __construct() {
        global $wpdb;
        $this->table       = $wpdb->prefix . 'digispot_gsc_daily';
        $this->query_table = $wpdb->prefix . 'digispot_gsc_query_daily';
    }

    /**
     * The additive columns every aggregate is built from, plus the two derived
     * ratios. Kept in one place so a breakdown can never drift from the summary.
     */
    private function metric_select() {
        return "SUM(clicks) AS clicks,
                SUM(impressions) AS impressions,
                SUM(clicks) / NULLIF(SUM(impressions), 0) * 100 AS ctr,
                SUM(position_sum) / NULLIF(SUM(impressions), 0) AS position";
    }

    /** Normalize an aggregate row into typed values with no NULLs or NaNs. */
    private function shape($row) {
        return array(
            'clicks'      => (int) ($row['clicks'] ?? 0),
            'impressions' => (int) ($row['impressions'] ?? 0),
            'ctr'         => round((float) ($row['ctr'] ?? 0), 2),
            'position'    => round((float) ($row['position'] ?? 0), 2),
        );
    }

    /**
     * Inclusive lower bound for a window: the last `$days` dates of DATA,
     * ending on the newest metric_date we hold. Search Console runs 2-3 days
     * behind, so counting back from today gave the current window a few days
     * fewer than the previous one, and every "vs previous" read as a drop.
     * Falls back to today when there is no data yet.
     */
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
     * Site-wide totals for a window.
     *
     * @return array{clicks:int,impressions:int,ctr:float,position:float}
     */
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

    /**
     * Per-page totals for a window, ordered by a whitelisted additive column.
     */
    public function top_pages($days = 7, $limit = 20, $order_by = 'clicks') {
        global $wpdb;

        $allowed  = array('clicks', 'impressions');
        $order_by = in_array($order_by, $allowed, true) ? $order_by : 'clicks';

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

    /**
     * Device split for a window. Percentages are of window clicks, computed
     * here rather than stored, so they always match site_totals().
     */
    public function by_device($days = 7) {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT device, {$this->metric_select()}
                 FROM {$this->table}
                 WHERE metric_date >= %s AND device <> ''
                 GROUP BY device
                 ORDER BY SUM(clicks) DESC",
                $this->since($days)
            ),
            ARRAY_A
        );

        return $this->with_share($rows ?: array(), 'device');
    }

    /**
     * Country split for a window.
     */
    public function by_country($days = 7, $limit = 10) {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT country, {$this->metric_select()}
                 FROM {$this->table}
                 WHERE metric_date >= %s AND country <> ''
                 GROUP BY country
                 ORDER BY SUM(clicks) DESC, SUM(impressions) DESC
                 LIMIT %d",
                $this->since($days),
                max(1, (int) $limit)
            ),
            ARRAY_A
        );

        return $this->with_share($rows ?: array(), 'country');
    }

    /** Attach each row's share of total clicks in the same result set. */
    private function with_share($rows, $key) {
        $total = 0;
        foreach ($rows as $row) {
            $total += (int) $row['clicks'];
        }

        $out = array();
        foreach ($rows as $row) {
            $shaped = $this->shape($row);
            $out[]  = array($key => $row[$key])
                + $shaped
                + array('percentage' => $total > 0 ? round(($shaped['clicks'] / $total) * 100, 2) : 0.0);
        }

        return $out;
    }

    /**
     * One row per day for the trend chart. Dimensions collapse, so a day with
     * mobile + desktop rows returns a single summed point.
     */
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
     * Striking distance — queries ranking just off page one.
     *
     * Deliberately QUERY-grained. A page has no single position; it ranks
     * differently for every query it appears for. Averaging those into a
     * page-level position and filtering 11-20 (as the old implementation did)
     * reports a page whose queries sit at #4 and #40 as "near page one" when
     * neither query is. The impressions floor keeps one-off noise from being
     * presented as opportunity.
     */
    public function striking_distance($days = 30, $min_impressions = self::DEFAULT_MIN_IMPRESSIONS, $limit = 50) {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT query,
                        SUBSTRING_INDEX(GROUP_CONCAT(page_key ORDER BY impressions DESC), ',', 1) AS page_key,
                        {$this->metric_select()}
                 FROM {$this->query_table}
                 WHERE metric_date >= %s
                 GROUP BY query
                 HAVING impressions >= %d
                    AND position > 10
                    AND position <= 20
                 ORDER BY impressions DESC
                 LIMIT %d",
                $this->since($days),
                max(0, (int) $min_impressions),
                max(1, (int) $limit)
            ),
            ARRAY_A
        );

        return array_map(function ($row) {
            return array(
                'query'    => $row['query'],
                'page_key' => $row['page_key'],
            ) + $this->shape($row);
        }, $rows ?: array());
    }

    /**
     * Pages with volume but a weak click-through rate — "low-hanging fruit".
     *
     * Window-aware, and CTR is computed per page as SUM(clicks)/SUM(impressions)
     * over the selected window rather than read from a stored per-page average.
     * Thresholds are applied in HAVING against those derived values, so a page
     * qualifies on its actual behaviour in the window the user is looking at.
     *
     * @param int   $days
     * @param float $max_ctr          CTR ceiling, in percent.
     * @param int   $min_impressions  Volume floor, so noise isn't sold as opportunity.
     */
    public function low_ctr_pages($days = 30, $max_ctr = 3.0, $min_impressions = 100, $limit = 10) {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT page_key, {$this->metric_select()}
                 FROM {$this->table}
                 WHERE metric_date >= %s
                 GROUP BY page_key
                 HAVING impressions >= %d AND ctr < %f
                 ORDER BY impressions DESC
                 LIMIT %d",
                $this->since($days),
                max(0, (int) $min_impressions),
                (float) $max_ctr,
                max(1, (int) $limit)
            ),
            ARRAY_A
        );

        return array_map(function ($row) {
            return array('page_key' => $row['page_key']) + $this->shape($row);
        }, $rows ?: array());
    }

    /**
     * Pages ranking in a position band, for "position opportunities".
     *
     * Position is impression-weighted across the window. Note this is a PAGE
     * level view and is intentionally a coarser signal than
     * striking_distance(), which works per query — use that one for
     * "almost page one" claims.
     */
    public function pages_in_position_band($days = 30, $min_position = 4, $max_position = 20, $min_impressions = 50, $limit = 10) {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT page_key, {$this->metric_select()}
                 FROM {$this->table}
                 WHERE metric_date >= %s
                 GROUP BY page_key
                 HAVING impressions >= %d AND position >= %f AND position <= %f
                 ORDER BY position ASC, impressions DESC
                 LIMIT %d",
                $this->since($days),
                max(0, (int) $min_impressions),
                (float) $min_position,
                (float) $max_position,
                max(1, (int) $limit)
            ),
            ARRAY_A
        );

        return array_map(function ($row) {
            return array('page_key' => $row['page_key']) + $this->shape($row);
        }, $rows ?: array());
    }

    /**
     * Per-page movement between the selected window and the equally-long window
     * immediately before it. Both halves come from the same table, so a
     * "trending" claim is a like-for-like comparison rather than a diff against
     * a differently-sourced snapshot.
     *
     * @return array Each row: page_key, clicks, previous_clicks, delta, plus current metrics.
     */
    public function trending_pages($days = 7, $limit = 10) {
        global $wpdb;

        $current_since  = $this->since($days);
        $previous_since = $this->since($days * 2);

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT page_key,
                        SUM(CASE WHEN metric_date >= %s THEN clicks ELSE 0 END) AS clicks,
                        SUM(CASE WHEN metric_date <  %s THEN clicks ELSE 0 END) AS previous_clicks,
                        SUM(CASE WHEN metric_date >= %s THEN impressions ELSE 0 END) AS impressions,
                        SUM(CASE WHEN metric_date >= %s THEN position_sum ELSE 0 END)
                            / NULLIF(SUM(CASE WHEN metric_date >= %s THEN impressions ELSE 0 END), 0) AS position
                 FROM {$this->table}
                 WHERE metric_date >= %s
                 GROUP BY page_key
                 HAVING clicks > 0 OR previous_clicks > 0
                 ORDER BY (clicks - previous_clicks) DESC
                 LIMIT %d",
                $current_since,
                $current_since,
                $current_since,
                $current_since,
                $current_since,
                $previous_since,
                max(1, (int) $limit)
            ),
            ARRAY_A
        );

        $out = array();
        foreach ($rows ?: array() as $row) {
            $clicks   = (int) $row['clicks'];
            $previous = (int) $row['previous_clicks'];
            $out[] = array(
                'page_key'        => $row['page_key'],
                'clicks'          => $clicks,
                'previous_clicks' => $previous,
                'delta'           => $clicks - $previous,
                'impressions'     => (int) $row['impressions'],
                'position'        => round((float) $row['position'], 2),
            );
        }

        return $out;
    }

    /**
     * The last date we actually hold data for.
     *
     * This is the honest statement of coverage and is NOT the same as "when did
     * we last sync" — Search Console runs 2-3 days behind, so a sync that ran
     * minutes ago still yields data that stops a couple of days back. Surfacing
     * this is what lets the UI say "Data through Aug 16" instead of implying
     * today's numbers are present.
     *
     * @return string|null Y-m-d, or null when there is no data at all.
     */
    public function coverage_through() {
        global $wpdb;
        return $wpdb->get_var("SELECT MAX(metric_date) FROM {$this->table}") ?: null;
    }

    /**
     * Totals over an explicit inclusive date range, plus how many distinct days
     * in it actually hold rows. Used by update impact, which compares fixed
     * before/after ranges rather than "last N days".
     *
     * @return array{clicks:int,impressions:int,ctr:float,position:float,days:int}
     */
    public function totals_between($from, $to) {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT {$this->metric_select()}, COUNT(DISTINCT metric_date) AS days
                 FROM {$this->table}
                 WHERE metric_date BETWEEN %s AND %s",
                $from,
                $to
            ),
            ARRAY_A
        );

        return $this->shape($row ?: array()) + array('days' => (int) ($row['days'] ?? 0));
    }

    /**
     * Per-page additive totals over an explicit inclusive date range, keyed by
     * page_key, biggest pages first.
     *
     * @return array<string, array{clicks:int,impressions:int,position_sum:float}>
     */
    public function pages_between($from, $to, $limit = 500) {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT page_key, SUM(clicks) AS clicks, SUM(impressions) AS impressions, SUM(position_sum) AS position_sum
                 FROM {$this->table}
                 WHERE metric_date BETWEEN %s AND %s
                 GROUP BY page_key
                 ORDER BY SUM(impressions) DESC
                 LIMIT %d",
                $from,
                $to,
                max(1, (int) $limit)
            ),
            ARRAY_A
        );

        $out = array();
        foreach ($rows ?: array() as $row) {
            $out[$row['page_key']] = array(
                'clicks'       => (int) $row['clicks'],
                'impressions'  => (int) $row['impressions'],
                'position_sum' => (float) $row['position_sum'],
            );
        }
        return $out;
    }

    /**
     * Oldest day held. Used to decide whether a window has enough history
     * behind it to support a previous-period comparison.
     *
     * @return string|null Y-m-d, or null when there is no data at all.
     */
    public function earliest_date() {
        global $wpdb;
        return $wpdb->get_var("SELECT MIN(metric_date) FROM {$this->table}") ?: null;
    }

    /**
     * Impression-weighted average position over the period IMMEDIATELY BEFORE
     * the current window (days -2N..-N).
     *
     * Needs its own query because position is a ratio: it cannot be recovered
     * by subtracting the current window's average from a 2N-day average. The
     * weighted numerator and denominator both have to be summed over exactly
     * the previous period's rows.
     *
     * @return float|null null when the previous period has no impressions.
     */
    public function previous_position($days) {
        global $wpdb;

        $days = max(1, (int) $days);

        $value = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT SUM(position_sum) / NULLIF(SUM(impressions), 0)
                 FROM {$this->table}
                 WHERE metric_date >= %s AND metric_date < %s",
                $this->since($days * 2),
                $this->since($days)
            )
        );

        return $value === null ? null : (float) $value;
    }

    /**
     * Impression-weighted position per query for the period BEFORE the window
     * (days 2N..N ago), keyed by query. Feeds the "rising / dropping" reason on
     * opportunity rows. Queries with no earlier impressions are absent.
     *
     * @param int      $days    Window length; the previous period is the same length.
     * @param string[] $queries Queries to look up (≤ 500).
     * @return array<string,float>
     */
    public function query_previous_positions($days, array $queries) {
        global $wpdb;
        $queries = array_values(array_unique(array_filter(array_map('strval', $queries))));
        if (empty($queries)) {
            return array();
        }
        $queries      = array_slice($queries, 0, 500);
        $placeholders = implode(',', array_fill(0, count($queries), '%s'));
        $days         = max(1, (int) $days);
        $params       = array_merge(array($this->since($days * 2), $this->since($days)), $queries);
        $rows         = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT query, SUM(position_sum) / NULLIF(SUM(impressions), 0) AS position
                 FROM {$this->query_table}
                 WHERE metric_date >= %s AND metric_date < %s AND query IN ($placeholders)
                 GROUP BY query",
                ...$params
            ),
            ARRAY_A
        );
        $out = array();
        foreach ((array) $rows as $row) {
            if ($row['position'] !== null) {
                $out[$row['query']] = round((float) $row['position'], 2);
            }
        }
        return $out;
    }

    /**
     * Queries where two or more of the site's own pages receive impressions —
     * the raw material for cannibalization detection. Only the top $limit
     * queries by impressions (with ≥2 pages and ≥ $min_impressions) are
     * expanded; the per-page split and the share maths happen in PHP.
     *
     * @return array<string, array{impressions:int, pages: array<int, array{page_key:string,clicks:int,impressions:int,position:float}>}>
     */
    public function cannibalized_queries($days = 28, $min_impressions = 30, $limit = 50) {
        global $wpdb;
        $since = $this->since($days);
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT q.query, q.page_key,
                        SUM(q.clicks) AS clicks,
                        SUM(q.impressions) AS impressions,
                        SUM(q.position_sum) / NULLIF(SUM(q.impressions), 0) AS position
                 FROM {$this->query_table} q
                 INNER JOIN (
                     SELECT query
                     FROM {$this->query_table}
                     WHERE metric_date >= %s
                     GROUP BY query
                     HAVING SUM(impressions) >= %d AND COUNT(DISTINCT page_key) >= 2
                     ORDER BY SUM(impressions) DESC
                     LIMIT %d
                 ) c ON c.query = q.query
                 WHERE q.metric_date >= %s
                 GROUP BY q.query, q.page_key
                 ORDER BY q.query, impressions DESC",
                $since,
                max(0, (int) $min_impressions),
                max(1, (int) $limit),
                $since
            ),
            ARRAY_A
        );
        $out = array();
        foreach ((array) $rows as $row) {
            $q = $row['query'];
            if (!isset($out[$q])) {
                $out[$q] = array('impressions' => 0, 'pages' => array());
            }
            $impr = (int) $row['impressions'];
            $out[$q]['impressions'] += $impr;
            $out[$q]['pages'][]      = array(
                'page_key'    => $row['page_key'],
                'clicks'      => (int) $row['clicks'],
                'impressions' => $impr,
                'position'    => round((float) ($row['position'] ?? 0), 2),
            );
        }
        return $out;
    }

    /**
     * Two equal, back-to-back periods ending on the newest metric_date in $table.
     *
     * @return array{0:string,1:string,2:string}|null [current_since, previous_since, end] or null when empty.
     */
    private function anchored_periods($table, $days) {
        global $wpdb;
        $end = $wpdb->get_var("SELECT MAX(metric_date) FROM {$table}"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table.
        if (!$end) {
            return null;
        }
        $days     = max(1, (int) $days);
        $end_ts   = strtotime($end . ' UTC');
        $now_from = gmdate('Y-m-d', $end_ts - ($days - 1) * DAY_IN_SECONDS);
        $prev_from = gmdate('Y-m-d', $end_ts - (2 * $days - 1) * DAY_IN_SECONDS);
        return array($now_from, $prev_from, $end);
    }

    /**
     * Pages whose clicks fell by at least $min_drop_pct between the previous
     * $days-long period and the latest one (content decay). The earlier period
     * must carry $min_prev_clicks so noise on tiny pages is ignored.
     *
     * @return array<int, array{page_key:string,clicks_prev:int,clicks_now:int,impressions_prev:int,impressions_now:int,position_prev:?float,position_now:?float,drop_pct:float}>
     */
    public function decaying_pages($days = 28, $min_prev_clicks = 50, $min_drop_pct = 25.0, $limit = 20) {
        global $wpdb;
        // Anchor both periods to the newest date we actually hold: Search Console runs
        // 2-3 days behind, so "N days back from today" would give the recent period
        // fewer days of data than the previous one and flag every page as decaying.
        $bounds = $this->anchored_periods($this->table, $days);
        if (null === $bounds) {
            return array();
        }
        list($now_since, $prev_since, $end) = $bounds;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT page_key,
                        SUM(CASE WHEN metric_date >= %s THEN clicks ELSE 0 END) AS clicks_now,
                        SUM(CASE WHEN metric_date <  %s THEN clicks ELSE 0 END) AS clicks_prev,
                        SUM(CASE WHEN metric_date >= %s THEN impressions ELSE 0 END) AS impressions_now,
                        SUM(CASE WHEN metric_date <  %s THEN impressions ELSE 0 END) AS impressions_prev,
                        SUM(CASE WHEN metric_date >= %s THEN position_sum ELSE 0 END)
                            / NULLIF(SUM(CASE WHEN metric_date >= %s THEN impressions ELSE 0 END), 0) AS position_now,
                        SUM(CASE WHEN metric_date <  %s THEN position_sum ELSE 0 END)
                            / NULLIF(SUM(CASE WHEN metric_date <  %s THEN impressions ELSE 0 END), 0) AS position_prev
                 FROM {$this->table}
                 WHERE metric_date >= %s AND metric_date <= %s
                 GROUP BY page_key
                 HAVING clicks_prev >= %d
                    AND clicks_now <= clicks_prev * (1 - %f / 100)
                 ORDER BY (clicks_prev - clicks_now) DESC
                 LIMIT %d",
                $now_since, $now_since, $now_since, $now_since, $now_since, $now_since, $now_since, $now_since,
                $prev_since,
                $end,
                max(0, (int) $min_prev_clicks),
                (float) $min_drop_pct,
                max(1, (int) $limit)
            ),
            ARRAY_A
        );
        $out = array();
        foreach ((array) $rows as $row) {
            $prev  = (int) $row['clicks_prev'];
            $now   = (int) $row['clicks_now'];
            $out[] = array(
                'page_key'         => $row['page_key'],
                'clicks_prev'      => $prev,
                'clicks_now'       => $now,
                'impressions_prev' => (int) $row['impressions_prev'],
                'impressions_now'  => (int) $row['impressions_now'],
                'position_prev'    => $row['position_prev'] !== null ? round((float) $row['position_prev'], 1) : null,
                'position_now'     => $row['position_now'] !== null ? round((float) $row['position_now'], 1) : null,
                'drop_pct'         => $prev > 0 ? round(($prev - $now) / $prev * 100, 1) : 0.0,
            );
        }
        return $out;
    }

    /**
     * For one page, the queries that lost the most impressions between the two
     * periods (what the page stopped being found for).
     *
     * @return array<int, array{query:string,impressions_prev:int,impressions_now:int,position_prev:?float,position_now:?float}>
     */
    public function page_lost_queries($page_key, $days = 28, $limit = 3) {
        global $wpdb;
        $bounds = $this->anchored_periods($this->query_table, $days);
        if (null === $bounds) {
            return array();
        }
        list($now_since, $prev_since, $end) = $bounds;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT query,
                        SUM(CASE WHEN metric_date <  %s THEN impressions ELSE 0 END) AS impressions_prev,
                        SUM(CASE WHEN metric_date >= %s THEN impressions ELSE 0 END) AS impressions_now,
                        SUM(CASE WHEN metric_date <  %s THEN position_sum ELSE 0 END)
                            / NULLIF(SUM(CASE WHEN metric_date < %s THEN impressions ELSE 0 END), 0) AS position_prev,
                        SUM(CASE WHEN metric_date >= %s THEN position_sum ELSE 0 END)
                            / NULLIF(SUM(CASE WHEN metric_date >= %s THEN impressions ELSE 0 END), 0) AS position_now
                 FROM {$this->query_table}
                 WHERE page_key = %s AND metric_date >= %s AND metric_date <= %s
                 GROUP BY query
                 HAVING impressions_prev > impressions_now
                 ORDER BY (impressions_prev - impressions_now) DESC
                 LIMIT %d",
                $now_since, $now_since, $now_since, $now_since, $now_since, $now_since,
                (string) $page_key,
                $prev_since,
                $end,
                max(1, (int) $limit)
            ),
            ARRAY_A
        );
        $out = array();
        foreach ((array) $rows as $row) {
            $out[] = array(
                'query'            => $row['query'],
                'impressions_prev' => (int) $row['impressions_prev'],
                'impressions_now'  => (int) $row['impressions_now'],
                'position_prev'    => $row['position_prev'] !== null ? round((float) $row['position_prev'], 1) : null,
                'position_now'     => $row['position_now'] !== null ? round((float) $row['position_now'], 1) : null,
            );
        }
        return $out;
    }

    /**
     * Current vs the previous equal window, both ending on the newest date
     * held (so Search Console's lag never reads as a drop).
     *
     * @return array{cur:array,prior:array|null,through:string|null}
     */
    public function compare($days = 28) {
        $bounds = $this->anchored_periods($this->table, $days);
        if (null === $bounds) {
            return array('cur' => $this->shape(array()) + array('days' => 0), 'prior' => null, 'through' => null);
        }
        list($now_since, $prev_since, $end) = $bounds;
        $prev_end = gmdate('Y-m-d', strtotime($now_since . ' UTC') - DAY_IN_SECONDS);
        $prior    = $this->totals_between($prev_since, $prev_end);
        return array(
            'cur'     => $this->totals_between($now_since, $end),
            'prior'   => $prior['days'] > 0 ? $prior : null,
            'through' => $end,
        );
    }

    /** Pages with at least one click in the window. */
    public function pages_with_clicks($days = 28) {
        global $wpdb;
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM (
                    SELECT page_key FROM {$this->table}
                    WHERE metric_date >= %s
                    GROUP BY page_key
                    HAVING SUM(clicks) > 0
                 ) t",
                $this->since($days)
            )
        );
    }

    /**
     * Query counts and rounded-position buckets in one pass over a per-query
     * derived table. `all` buckets every query (no impressions = p21);
     * `seen` buckets only queries with $min impressions or more, so its
     * buckets sum to `meaningful`.
     *
     * @return array{total:int,meaningful:int,all:array,seen:array}
     */
    public function query_stats($days = 28, $min = self::DEFAULT_MIN_IMPRESSIONS) {
        global $wpdb;
        $min = max(0, (int) $min);
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT COUNT(*) AS total,
                        SUM(impressions >= %d) AS meaningful,
                        SUM(rp <= 3) AS a_top3,
                        SUM(rp BETWEEN 4 AND 10) AS a_p4_10,
                        SUM(rp BETWEEN 11 AND 20) AS a_p11_20,
                        SUM(rp > 20) AS a_p21,
                        SUM(impressions >= %d AND rp <= 3) AS s_top3,
                        SUM(impressions >= %d AND rp BETWEEN 4 AND 10) AS s_p4_10,
                        SUM(impressions >= %d AND rp BETWEEN 11 AND 20) AS s_p11_20,
                        SUM(impressions >= %d AND rp > 20) AS s_p21
                 FROM (
                    SELECT query, SUM(impressions) AS impressions,
                           COALESCE(ROUND(SUM(position_sum) / NULLIF(SUM(impressions), 0)), 999) AS rp
                    FROM {$this->query_table}
                    WHERE metric_date >= %s
                    GROUP BY query
                 ) q",
                $min, $min, $min, $min, $min,
                $this->since($days)
            ),
            ARRAY_A
        );
        $row    = $row ?: array();
        $bucket = static function ($p) use ($row) {
            return array(
                'top3'   => (int) ($row[$p . 'top3'] ?? 0),
                'p4_10'  => (int) ($row[$p . 'p4_10'] ?? 0),
                'p11_20' => (int) ($row[$p . 'p11_20'] ?? 0),
                'p21'    => (int) ($row[$p . 'p21'] ?? 0),
            );
        };
        return array(
            'total'      => (int) ($row['total'] ?? 0),
            'meaningful' => (int) ($row['meaningful'] ?? 0),
            'all'        => $bucket('a_'),
            'seen'       => $bucket('s_'),
        );
    }

    /**
     * Per-query totals for the window, most clicks first, capped. Feeds the
     * brand split, quick wins and local-area searches from one read.
     *
     * @return array<int, array{query:string,page_key:string,clicks:int,impressions:int,position:float}>
     */
    public function query_rows($days = 28, $limit = 5000) {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT query,
                        SUBSTRING_INDEX(GROUP_CONCAT(page_key ORDER BY impressions DESC), ',', 1) AS page_key,
                        SUM(clicks) AS clicks,
                        SUM(impressions) AS impressions,
                        SUM(position_sum) / NULLIF(SUM(impressions), 0) AS position
                 FROM {$this->query_table}
                 WHERE metric_date >= %s
                 GROUP BY query
                 ORDER BY SUM(clicks) DESC, SUM(impressions) DESC
                 LIMIT %d",
                $this->since($days),
                max(1, min(5000, (int) $limit))
            ),
            ARRAY_A
        );
        $out = array();
        foreach ($rows ?: array() as $row) {
            $out[] = array(
                'query'       => (string) $row['query'],
                'page_key'    => (string) $row['page_key'],
                'clicks'      => (int) $row['clicks'],
                'impressions' => (int) $row['impressions'],
                'position'    => round((float) $row['position'], 1),
            );
        }
        return $out;
    }

    /** When the most recent successful sync wrote rows. */
    public function last_synced_at() {
        global $wpdb;
        return $wpdb->get_var("SELECT MAX(synced_at) FROM {$this->table}") ?: null;
    }
}
