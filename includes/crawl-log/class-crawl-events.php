<?php
/**
 * Crawl Events — tier 0, the raw per-request log.
 *
 * The other two tiers answer "how much and what trend"; this one answers "show
 * me exactly what happened, newest first" — one row per request with timestamp,
 * user-agent, IP, path and HTTP status.
 *
 * THE BLOAT PROBLEM AND WHY THIS TIER IS BOUNDED DIFFERENTLY
 * ---------------------------------------------------------
 * The hot/daily tables are keyed by (bot, path, day) / (bot, day), so their size
 * tracks *distinct activity* — they cannot run away. A raw log has no such key:
 * its size tracks *raw traffic*, and a single misbehaving crawler can write
 * hundreds of thousands of rows in a day. So this tier inverts the bound:
 *
 *   - PRIMARY bound: a hard row cap (MAX_ROWS), enforced ON WRITE.
 *   - SECONDARY bound: a short time window (RAW_HOURS), enforced in cron.
 *
 * Enforcing the cap on write matters. A cron-only cap leaves the table
 * unbounded between runs, which is exactly when a storm happens. We trim
 * probabilistically (TRIM_ODDS) so the ceiling holds continuously while the
 * average request pays nothing for it.
 *
 * Sizing (the design target: a mid-size site, ~10k visits/day):
 *   bot traffic on such a site runs ~3-5k requests/day, so the 48h window holds
 *   ~6-10k rows — well under the 50k cap. At ~400 bytes/row that is ~4 MB. The
 *   cap only engages during an abnormal storm, which is precisely when a site
 *   owner would otherwise notice the plugin bloating their database.
 *
 * Bots only. Human page views never reach this table: it keeps the volume
 * predictable and avoids logging visitor IPs (a privacy surface a site owner
 * did not ask us to take on). See Digispot_Crawl_Logger::maybe_log().
 *
 * Same zero-delay contract as the rest of the request path: one INSERT, no DNS,
 * no HTTP, and it runs on `shutdown` after the response is already sent.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Crawl_Events {

    /** Raw per-request detail retained this many hours. */
    const RAW_HOURS = 48;

    /** Hard ceiling on raw rows — the primary bound for this tier. */
    const MAX_ROWS = 50000;

    /**
     * Trim on roughly 1 in N writes. Keeps the cap continuously enforced without
     * making the average request pay for a COUNT(*).
     */
    const TRIM_ODDS = 100;

    /** @var string */
    private $table;

    public function __construct() {
        global $wpdb;
        $this->table = $wpdb->prefix . 'digispot_crawl_events';
    }

    public function table() {
        return $this->table;
    }

    /**
     * Append one request. Single INSERT — no reads, no aggregation.
     *
     * @param string $bot_id      dictionary id
     * @param string $category    search|social|ai|seo|archive
     * @param string $path        normalized request path
     * @param string $ip          client IP
     * @param string $ua          user-agent (already length-capped by caller)
     * @param int    $status_code HTTP response status
     * @param string $now         current_time('mysql') — site time; every window and prune
     *                            below compares in site time too (wp_date()).
     */
    public function record( $bot_id, $category, $path, $ip, $ua, $status_code, $now ) {
        global $wpdb;

        $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$this->table}
                   (bot_id, category, path, ip, user_agent, status_code, day, created_at)
                 VALUES (%s, %s, %s, %s, %s, %d, %s, %s)",
                $bot_id,
                $category,
                $path,
                $ip,
                $ua,
                (int) $status_code,
                substr( $now, 0, 10 ),
                $now
            )
        );

        // Probabilistic cap enforcement — see the class docblock. Most writes do
        // nothing here; the ~1% that trim keep the ceiling honest between cron runs.
        if ( 1 === wp_rand( 1, self::TRIM_ODDS ) ) {
            $this->trim_to_cap( self::MAX_ROWS, true );
        }
    }

    /**
     * Enforce the hard row ceiling by dropping the OLDEST rows. Recent detail is
     * what this tier exists for, so newest always wins.
     *
     * @param int  $cap      maximum rows to keep.
     * @param bool $one_pass on the request path: one 5,000-row statement at most.
     */
    public function trim_to_cap( $cap, $one_pass = false ) {
        global $wpdb;

        // The id at the cap offset (newest first) is the newest row to drop:
        // one primary-key walk, no COUNT(*) over the table.
        $cap       = max( 1, (int) $cap );
        $cutoff_id = (int) $wpdb->get_var(
            $wpdb->prepare( "SELECT id FROM {$this->table} ORDER BY id DESC LIMIT 1 OFFSET %d", $cap )
        );
        if ( $cutoff_id > 0 ) {
            $this->delete_chunked( 'id <= %d', $cutoff_id, $one_pass );
        }
    }

    /**
     * Retention: drop rows past the raw window, then re-assert the row cap.
     * Called from the crawl-log cron alongside the hot/daily decay.
     */
    public function prune() {
        $cutoff = wp_date( 'Y-m-d H:i:s', time() - ( self::RAW_HOURS * HOUR_IN_SECONDS ) );
        $this->delete_chunked( 'created_at < %s', $cutoff );

        $this->trim_to_cap( self::MAX_ROWS );
    }

    /**
     * DELETE in 5,000-row statements (short locks, small undo log), for at
     * most 20 seconds; anything left goes on the next run.
     *
     * @param string     $where WHERE clause with one placeholder.
     * @param int|string $value    Its value.
     * @param bool       $one_pass Stop after the first statement.
     */
    private function delete_chunked( $where, $value, $one_pass = false ) {
        global $wpdb;
        $deadline = $one_pass ? 0 : microtime( true ) + 20;
        do {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; $where is a literal from this class.
            $n = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$this->table} WHERE {$where} LIMIT 5000", $value ) );
        } while ( 5000 === $n && microtime( true ) < $deadline );
    }

    /**
     * Paginated newest-first read for the REST list.
     *
     * @return array{items: array, total: int, window_hours: int}
     */
    public function get_recent( $page = 1, $per_page = 50, $bot_id = '', $status = 0, $search = '', $hours = 0 ) {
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
        if ( (int) $status > 0 ) {
            // 4xx/5xx families: `status=400` means "all 4xx" so an SEO can see
            // every error a crawler hit without knowing the exact codes.
            if ( in_array( (int) $status, array( 300, 400, 500 ), true ) ) {
                $where[]  = 'status_code >= %d AND status_code < %d';
                $params[] = (int) $status;
                $params[] = (int) $status + 100;
            } else {
                $where[]  = 'status_code = %d';
                $params[] = (int) $status;
            }
        }
        if ( '' !== $search ) {
            // One box over both URL and user-agent — the two things an SEO
            // actually greps a server log for.
            $like     = '%' . $wpdb->esc_like( $search ) . '%';
            $where[]  = '(path LIKE %s OR user_agent LIKE %s)';
            $params[] = $like;
            $params[] = $like;
        }
        if ( (int) $hours > 0 ) {
            $where[]  = 'created_at >= %s';
            $params[] = wp_date( 'Y-m-d H:i:s', time() - ( (int) $hours * HOUR_IN_SECONDS ) );
        }
        $where_sql = implode( ' AND ', $where );

        $count_sql = "SELECT COUNT(*) FROM {$this->table} WHERE {$where_sql}";
        $total     = (int) ( $params
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
            ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) )
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
            : $wpdb->get_var( $count_sql ) );

        // id DESC is the same order as created_at DESC (append-only) and rides
        // the primary key instead of a filesort.
        $list_sql    = "SELECT * FROM {$this->table} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d";
        $list_params = array_merge( $params, array( $per_page, $offset ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
        $rows        = $wpdb->get_results( $wpdb->prepare( $list_sql, $list_params ), ARRAY_A ) ?: array();

        $items = array();
        foreach ( $rows as $r ) {
            $items[] = array(
                'id'          => (int) $r['id'],
                'bot_id'      => $r['bot_id'],
                'category'    => $r['category'],
                'path'        => $r['path'],
                'ip'          => $r['ip'],
                'user_agent'  => $r['user_agent'],
                'status_code' => (int) $r['status_code'],
                'created_at'  => $r['created_at'],
            );
        }

        return array(
            'items'        => $items,
            'total'        => $total,
            'window_hours' => self::RAW_HOURS,
        );
    }

    /**
     * Distinct bots present in the window, with counts — drives the bot filter
     * so it only offers crawlers that actually visited (never a dead dropdown).
     *
     * @return array<int, array{bot_id:string, hits:int}>
     */
    public function get_bot_facets( $hours = 0 ) {
        global $wpdb;

        $hours = (int) $hours > 0 ? (int) $hours : self::RAW_HOURS;
        $since = wp_date( 'Y-m-d H:i:s', time() - ( $hours * HOUR_IN_SECONDS ) );

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT bot_id, COUNT(*) AS hits FROM {$this->table}
                 WHERE created_at >= %s GROUP BY bot_id ORDER BY hits DESC",
                $since
            ),
            ARRAY_A
        ) ?: array();

        return array_map(
            function ( $r ) {
                return array(
                    'bot_id' => $r['bot_id'],
                    'hits'   => (int) $r['hits'],
                );
            },
            $rows
        );
    }

    /**
     * Crawl-budget summary over the raw window — the "so what" an SEO acts on.
     *
     * Answers, for the live window: how many requests, how many distinct URLs,
     * how much of the crawl is being spent on errors, and which broken URLs are
     * being hit most. Wasted crawl budget on 404s is the classic finding a log
     * analyser exists to surface.
     *
     * @return array
     */
    public function get_summary( $hours = 0 ) {
        global $wpdb;

        $hours  = (int) $hours > 0 ? (int) $hours : self::RAW_HOURS;
        $since  = wp_date( 'Y-m-d H:i:s', time() - ( $hours * HOUR_IN_SECONDS ) );

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT COUNT(*) AS total,
                        COUNT(DISTINCT path) AS unique_paths,
                        SUM(CASE WHEN status_code >= 400 AND status_code < 500 THEN 1 ELSE 0 END) AS errors_4xx,
                        SUM(CASE WHEN status_code >= 500 THEN 1 ELSE 0 END) AS errors_5xx,
                        SUM(CASE WHEN status_code >= 300 AND status_code < 400 THEN 1 ELSE 0 END) AS redirects
                 FROM {$this->table} WHERE created_at >= %s",
                $since
            ),
            ARRAY_A
        ) ?: array();

        // Where the wasted budget actually goes — top broken URLs by hit count.
        $wasted = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT path, status_code, COUNT(*) AS hits
                 FROM {$this->table}
                 WHERE created_at >= %s AND status_code >= 400
                 GROUP BY path, status_code
                 ORDER BY hits DESC
                 LIMIT 5",
                $since
            ),
            ARRAY_A
        ) ?: array();

        $total  = (int) ( $row['total'] ?? 0 );
        $errors = (int) ( $row['errors_4xx'] ?? 0 ) + (int) ( $row['errors_5xx'] ?? 0 );

        return array(
            'window_hours'  => $hours,
            'total'         => $total,
            'unique_paths'  => (int) ( $row['unique_paths'] ?? 0 ),
            'errors_4xx'    => (int) ( $row['errors_4xx'] ?? 0 ),
            'errors_5xx'    => (int) ( $row['errors_5xx'] ?? 0 ),
            'redirects'     => (int) ( $row['redirects'] ?? 0 ),
            // Share of crawl spent on errors — the headline number.
            'error_rate'    => $total > 0 ? round( ( $errors / $total ) * 100, 1 ) : 0.0,
            'wasted_budget' => array_map(
                function ( $r ) {
                    return array(
                        'path'        => $r['path'],
                        'status_code' => (int) $r['status_code'],
                        'hits'        => (int) $r['hits'],
                    );
                },
                $wasted
            ),
        );
    }

    /**
     * Create the raw events table. dbDelta-safe; no ALTER (project policy:
     * rewrite the CREATE + reset the dev DB).
     */
    public function create_table() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$this->table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            bot_id VARCHAR(40) NOT NULL,
            category VARCHAR(20) NOT NULL,
            path VARCHAR(500) NOT NULL,
            ip VARCHAR(45) NULL,
            user_agent VARCHAR(255) NULL,
            status_code SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            day DATE NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY created_at (created_at),
            KEY bot_id (bot_id),
            KEY day (day)
        ) {$charset_collate};";

        dbDelta( $sql );
    }
}
