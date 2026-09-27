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
     * Inclusive lower bound for a window. `$days` back from today, so a 7-day
     * window covers 7 distinct dates.
     */
    private function since($days) {
        return gmdate('Y-m-d', strtotime('-' . max(1, (int) $days) . ' days'));
    }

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

    /** When the most recent successful sync wrote rows. */
    public function last_synced_at() {
        global $wpdb;
        return $wpdb->get_var("SELECT MAX(synced_at) FROM {$this->table}") ?: null;
    }
}
