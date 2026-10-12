<?php
/**
 * Referral Store — hot table + read access for the AI-referral signal.
 *
 * Mirrors the crawl store's two-tier philosophy, but for HUMAN visits arriving
 * from an AI answer engine (see Digispot_Referral_Detector) rather than bot
 * crawls:
 *   - hot table  : wp_digispot_crawl_referrals, per (platform, landing_path, day),
 *                  kept ~7 days → deep per-URL "which pages AI sends people to".
 *   - daily rollup: reuses wp_digispot_crawl_daily with traffic_type='referral'
 *                  (bot_id column holds the platform id), kept ~90 days.
 *
 * Keeping referrals in a dedicated hot table (not the crawl hot table) avoids
 * muddying the bot-shaped columns (verification/IP ranges are meaningless for a
 * referrer signal) while still sharing the single daily trend table so the
 * dashboard can show crawls and referrals on one timeline and compute the
 * crawl→referral funnel.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Referral_Store {

    /** @var string */
    private $table;

    /** Hard cap on hot rows (second bound beyond the 7-day window). */
    const MAX_HOT_ROWS = 20000;

    public function __construct() {
        global $wpdb;
        $this->table = $wpdb->prefix . 'digispot_crawl_referrals';
    }

    public function table() {
        return $this->table;
    }

    /**
     * Insert or bump the hot row for (platform, landing_path, day). Repeat visits
     * increment `hits` — one row per platform/URL/day, matching the crawl logger.
     * Silent on failure: a logging miss must never affect the response.
     */
    public function record( array $hit, $landing_path, $day ) {
        global $wpdb;

        $now = current_time( 'mysql' );
        $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$this->table}
                   (platform, landing_path, referer_host, search_query, detection_method, confidence, day, hits, first_seen, last_seen)
                 VALUES (%s, %s, %s, %s, %s, %f, %s, 1, %s, %s)
                 ON DUPLICATE KEY UPDATE
                   hits = hits + 1,
                   last_seen = %s,
                   referer_host = VALUES(referer_host),
                   search_query = VALUES(search_query),
                   detection_method = VALUES(detection_method),
                   confidence = VALUES(confidence)",
                $hit['platform'],
                substr( (string) $landing_path, 0, 500 ),
                isset( $hit['referer_host'] ) ? substr( (string) $hit['referer_host'], 0, 120 ) : null,
                isset( $hit['search_query'] ) ? substr( (string) $hit['search_query'], 0, 255 ) : null,
                $hit['detection_method'],
                (float) $hit['confidence'],
                $day,
                $now,
                $now,
                $now
            )
        );
    }

    // ---- Reads for REST -----------------------------------------------------

    /**
     * Recent per-URL referral rows (hot table). Optional platform filter.
     *
     * @return array{items: array, total: int}
     */
    public function get_recent( $page = 1, $per_page = 50, $platform = '' ) {
        global $wpdb;

        $page     = max( 1, (int) $page );
        $per_page = min( 200, max( 1, (int) $per_page ) );
        $offset   = ( $page - 1 ) * $per_page;

        $where  = array( '1=1' );
        $params = array();
        if ( '' !== $platform ) {
            $where[]  = 'platform = %s';
            $params[] = $platform;
        }
        $where_sql = implode( ' AND ', $where );

        $count_sql = "SELECT COUNT(*) FROM {$this->table} WHERE {$where_sql}";
        $total     = (int) ( $params
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
            ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) )
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
            : $wpdb->get_var( $count_sql ) );

        $list_sql    = "SELECT * FROM {$this->table} WHERE {$where_sql} ORDER BY last_seen DESC LIMIT %d OFFSET %d";
        $list_params = array_merge( $params, array( $per_page, $offset ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
        $rows        = $wpdb->get_results( $wpdb->prepare( $list_sql, $list_params ), ARRAY_A );

        return array(
            'items' => array_map( array( $this, 'format_row' ), $rows ?: array() ),
            'total' => $total,
        );
    }

    /**
     * Daily referral trend series (per platform per day). Pulls rolled-up rows
     * from the shared daily table (traffic_type='referral') and folds in today's
     * not-yet-rolled hot counts so the most recent bar isn't empty.
     *
     * @return array<int, array{platform:string, day:string, hits:int}>
     */
    public function get_trends( $days = 30 ) {
        global $wpdb;
        $days  = min( 90, max( 1, (int) $days ) );
        $since = gmdate( 'Y-m-d', time() - ( $days * DAY_IN_SECONDS ) );
        $daily = $wpdb->prefix . 'digispot_crawl_daily';

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is built from $wpdb->prefix; all values are bound via $wpdb->prepare().
        $rolled = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT bot_id AS platform, day, hits
                 FROM {$daily}
                 WHERE traffic_type = 'referral' AND day >= %s
                 ORDER BY day ASC",
                $since
            ),
            ARRAY_A
        ) ?: array();

        $live = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT platform, day, SUM(hits) AS hits
                 FROM {$this->table}
                 WHERE day >= %s
                 GROUP BY platform, day",
                $since
            ),
            ARRAY_A
        ) ?: array();

        $merged = array();
        foreach ( $rolled as $r ) {
            $merged[ $r['platform'] . '|' . $r['day'] ] = array(
                'platform' => $r['platform'],
                'day'      => $r['day'],
                'hits'     => (int) $r['hits'],
            );
        }
        foreach ( $live as $r ) {
            $key = $r['platform'] . '|' . $r['day'];
            if ( ! isset( $merged[ $key ] ) ) {
                $merged[ $key ] = array(
                    'platform' => $r['platform'],
                    'day'      => $r['day'],
                    'hits'     => (int) $r['hits'],
                );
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

    /**
     * Per-platform totals across the live hot window — powers the drill-down
     * cards and the funnel by_platform breakdown.
     *
     * @return array{total:int, by_platform: array<int, array{platform:string, label:string, color:string, hits:int}>}
     */
    public function get_summary() {
        global $wpdb;

        $rows = $wpdb->get_results(
            "SELECT platform, SUM(hits) AS hits
             FROM {$this->table}
             GROUP BY platform
             ORDER BY hits DESC",
            ARRAY_A
        ) ?: array();

        $meta  = digispot_referral_platforms();
        $total = 0;
        $by    = array();
        foreach ( $rows as $r ) {
            $hits   = (int) $r['hits'];
            $total += $hits;
            $p      = isset( $meta[ $r['platform'] ] ) ? $meta[ $r['platform'] ] : $meta['other_ai'];
            $by[]   = array(
                'platform' => $r['platform'],
                'label'    => $p['label'],
                'color'    => $p['color'],
                'hits'     => $hits,
            );
        }

        return array( 'total' => $total, 'by_platform' => $by );
    }

    private function format_row( $row ) {
        $meta = digispot_referral_platforms();
        $p    = isset( $meta[ $row['platform'] ] ) ? $meta[ $row['platform'] ] : $meta['other_ai'];
        return array(
            'id'               => (int) $row['id'],
            'platform'         => $row['platform'],
            'platform_label'   => $p['label'],
            'platform_color'   => $p['color'],
            'landing_path'     => $row['landing_path'],
            'referer_host'     => $row['referer_host'],
            'search_query'     => $row['search_query'],
            'detection_method' => $row['detection_method'],
            'confidence'       => (float) $row['confidence'],
            'day'              => $row['day'],
            'hits'             => (int) $row['hits'],
            'first_seen'       => $row['first_seen'],
            'last_seen'        => $row['last_seen'],
        );
    }

    // ---- Table creation -----------------------------------------------------

    /**
     * Create the referrals hot table. dbDelta-safe; no ALTER (project policy:
     * rewrite + reset the dev DB instead).
     */
    public function create_table() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$this->table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            platform VARCHAR(30) NOT NULL,
            landing_path VARCHAR(500) NOT NULL,
            referer_host VARCHAR(120) NULL,
            search_query VARCHAR(255) NULL,
            detection_method VARCHAR(20) NOT NULL,
            confidence FLOAT NOT NULL DEFAULT 0,
            day DATE NOT NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 1,
            first_seen DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_seen DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY platform_path_day (platform, landing_path, day),
            KEY day (day),
            KEY platform (platform),
            KEY last_seen (last_seen)
        ) {$charset_collate};";

        Digispot_Database_Helper::delta( $sql );
        $this->align_collation();
    }

    /**
     * Older installs created this table as utf8mb4_general_ci while every other
     * Digispot table uses the connection collation (usually unicode_520_ci).
     * CONVERT TO keeps existing rows; it is skipped once they already match.
     */
    public function align_collation() {
        global $wpdb;
        $charset = preg_replace( '/[^a-z0-9]/', '', (string) $wpdb->charset );
        $collate = preg_replace( '/[^a-z0-9_]/', '', (string) $wpdb->collate );
        if ( '' === $charset || '' === $collate ) {
            return;
        }
        if ( get_option( 'digispot_crawl_referrals_collation' ) === $collate ) {
            return;
        }
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $this->table ) );
        if ( $exists !== $this->table ) {
            return;
        }
        $current = (string) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s',
                DB_NAME,
                $this->table
            )
        );
        if ( $current === $collate ) {
            update_option( 'digispot_crawl_referrals_collation', $collate, false );
            return;
        }
        $before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$this->table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- charset and collate are sanitized above.
        $ok = $wpdb->query( "ALTER TABLE `{$this->table}` CONVERT TO CHARACTER SET {$charset} COLLATE {$collate}" );
        $after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$this->table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ( false === $ok || $before !== $after ) {
            if ( class_exists( 'Digispot_Logger' ) ) {
                Digispot_Logger::error( 'Crawl referrals collation was not changed', array( 'error' => $wpdb->last_error, 'before' => $before, 'after' => $after ) );
            }
            return;
        }
        update_option( 'digispot_crawl_referrals_collation', $collate, false );
    }
}
