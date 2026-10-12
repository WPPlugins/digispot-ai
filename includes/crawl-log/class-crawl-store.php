<?php
/**
 * Crawl Store — the daily rollup table + read access for REST.
 *
 * Tier 2 of the two-tier retention model. While the hot table holds per-URL
 * detail for a short window, this `digispot_crawl_daily` table holds compact
 * per-(bot, day) COUNTS for a longer window — no paths, no IPs. It is bounded by
 * construction: at most (#bots × #days) rows. ~25 bots × 90 days ≈ 2,250 rows,
 * ever. That is the whole anti-bloat strategy: detail decays into counts, counts
 * expire, nothing is eternal.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Crawl_Store {

    /** @var string */
    private $hot_table;
    /** @var string */
    private $daily_table;

    public function __construct() {
        global $wpdb;
        $this->hot_table   = $wpdb->prefix . 'digispot_crawl_hot';
        $this->daily_table = $wpdb->prefix . 'digispot_crawl_daily';
    }

    /**
     * Create the daily rollup table. dbDelta-safe; no ALTER (project policy).
     */
    public function create_table() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        // `traffic_type` distinguishes bot crawls ('crawl') from AI-referral
        // rollups ('referral', where bot_id holds the platform id). One trend
        // table for both signals — the unique key includes traffic_type so a
        // platform and a same-named bot never collide. (No ALTER: project policy
        // is rewrite the CREATE + reset the dev DB.)
        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$this->daily_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            bot_id VARCHAR(40) NOT NULL,
            category VARCHAR(20) NOT NULL,
            traffic_type VARCHAR(12) NOT NULL DEFAULT 'crawl',
            day DATE NOT NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 0,
            verified_hits INT UNSIGNED NOT NULL DEFAULT 0,
            spoofed_hits INT UNSIGNED NOT NULL DEFAULT 0,
            unique_paths INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY type_bot_day (traffic_type, bot_id, day),
            KEY day (day),
            KEY category (category)
        ) {$charset_collate};";

        dbDelta( $sql );
    }

    // ---- Reads for REST -----------------------------------------------------

    /**
     * Recent detailed (per-URL) rows from the hot table — the "deep insight,
     * short period" view.
     *
     * @return array{items: array, total: int}
     */
    public function get_recent( $page = 1, $per_page = 50, $bot_id = '', $verification = '' ) {
        global $wpdb;

        $page     = max( 1, (int) $page );
        $per_page = min( 200, max( 1, (int) $per_page ) );
        $offset   = ( $page - 1 ) * $per_page;

        $where  = array( '1=1' );
        $params = array();
        if ( '' !== $bot_id ) {
            $where[]  = 'bot_id = %s';
            $params[] = $bot_id;
        }
        if ( 'verified' === $verification ) {
            // Every verified_* verdict (ranges, ASN, DNS) — one filter for "genuine".
            $where[]  = 'verification LIKE %s';
            $params[] = $wpdb->esc_like( 'verified_' ) . '%';
        } elseif ( '' !== $verification ) {
            $where[]  = 'verification = %s';
            $params[] = $verification;
        }
        $where_sql = implode( ' AND ', $where );

        $count_sql = "SELECT COUNT(*) FROM {$this->hot_table} WHERE {$where_sql}";
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is a class property from $wpdb->prefix; WHERE fragments are literals with placeholders and all values are bound via $wpdb->prepare().
        $total     = (int) ( $params
            ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) )
            : $wpdb->get_var( $count_sql ) );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        $list_sql    = "SELECT * FROM {$this->hot_table} WHERE {$where_sql} ORDER BY last_seen DESC LIMIT %d OFFSET %d";
        $list_params = array_merge( $params, array( $per_page, $offset ) );
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is a class property from $wpdb->prefix; WHERE fragments are literals with placeholders and all values are bound via $wpdb->prepare().
        $rows        = $wpdb->get_results( $wpdb->prepare( $list_sql, $list_params ), ARRAY_A );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return array(
            'items' => array_map( array( $this, 'format_hot_row' ), $rows ?: array() ),
            'total' => $total,
        );
    }

    /**
     * Daily trend series (per bot per day) — the "bucketized over a period" view.
     * Pulls from the daily table for older days and folds in today's live hot
     * counts so the most recent bar isn't empty until the roll-up runs.
     *
     * @return array<int, array{bot_id:string, category:string, day:string, hits:int, verified_hits:int, spoofed_hits:int}>
     */
    public function get_trends( $days = 30 ) {
        global $wpdb;
        $days  = min( 90, max( 1, (int) $days ) );
        $since = gmdate( 'Y-m-d', time() - ( $days * DAY_IN_SECONDS ) );

        $daily = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT bot_id, category, day, hits, verified_hits, spoofed_hits
                 FROM {$this->daily_table}
                 WHERE traffic_type = 'crawl' AND day >= %s ORDER BY day ASC",
                $since
            ),
            ARRAY_A
        ) ?: array();

        // Fold in not-yet-rolled-up hot rows (recent days) as live aggregates.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is a class property from $wpdb->prefix; values bound via prepare(); the LIKE pattern is a fixed literal, not user input.
        $live = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT bot_id, category, day,
                        SUM(hits) AS hits,
                        SUM(CASE WHEN verification LIKE 'verified_%' THEN hits ELSE 0 END) AS verified_hits,
                        SUM(CASE WHEN verification = 'spoofed' THEN hits ELSE 0 END) AS spoofed_hits
                 FROM {$this->hot_table} WHERE day >= %s
                 GROUP BY bot_id, category, day",
                $since
            ),
            ARRAY_A
        ) ?: array();
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery

        // Merge: daily wins for rolled-up days; live fills the rest. Key by bot|day.
        $merged = array();
        foreach ( $daily as $r ) {
            $merged[ $r['bot_id'] . '|' . $r['day'] ] = $this->format_daily_row( $r );
        }
        foreach ( $live as $r ) {
            $key = $r['bot_id'] . '|' . $r['day'];
            if ( ! isset( $merged[ $key ] ) ) {
                $merged[ $key ] = $this->format_daily_row( $r );
            }
        }

        $out = array_values( $merged );
        usort(
            $out,
            function ( $a, $b ) {
                return strcmp( $a['day'], $b['day'] );
            }
        );
        return $out;
    }

    private function format_hot_row( $row ) {
        return array(
            'id'           => (int) $row['id'],
            'bot_id'       => $row['bot_id'],
            'category'     => $row['category'],
            'path'         => $row['path'],
            'ip'           => $row['ip'],
            'user_agent'   => $row['user_agent'],
            'day'          => $row['day'],
            'hits'         => (int) $row['hits'],
            'verification' => $row['verification'],
            'first_seen'   => $row['first_seen'],
            'last_seen'    => $row['last_seen'],
        );
    }

    private function format_daily_row( $row ) {
        return array(
            'bot_id'        => $row['bot_id'],
            'category'      => $row['category'],
            'day'           => $row['day'],
            'hits'          => (int) $row['hits'],
            'verified_hits' => (int) $row['verified_hits'],
            'spoofed_hits'  => (int) $row['spoofed_hits'],
        );
    }
}
