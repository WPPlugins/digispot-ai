<?php
/**
 * Crawl Cron — owns every slow / bounded-maintenance operation, kept entirely
 * OFF the request path.
 *
 * Four responsibilities:
 *   1. verify_pending() — batch-resolve hot rows still `verification = 'pending'`
 *      using Digispot_Crawl_Verifier (IP ranges, ASN, reverse DNS). This is why
 *      the logger can write instantly: the slow DNS/range work happens here.
 *   1b. resolve_origins() — fill the IP-origin cache (Digispot_Ip_Intel: ASN,
 *      owner, country, published range) for crawler IPs seen in the log.
 *   2. refresh_ranges() — fetch every published crawler IP-range JSON listed in
 *      digispot_ip_range_sources() into the cached option the verifier reads.
 *      Network I/O, never during a request.
 *   3. decay() — the retention engine. Roll hot rows older than HOT_DAYS into the
 *      daily table (sum per bot/day), delete those hot rows, then delete daily
 *      rows older than DAILY_DAYS. Also enforces the hot-row hard cap. This is
 *      what guarantees nothing is stored for eternity.
 *
 * Schedules (registered in init.php):
 *   - digispot_crawl_verify      : every 15 minutes (pending backlog + IP origins)
 *   - digispot_crawl_verify_soon : one-off, a minute after new rows arrive
 *   - digispot_crawl_maintain : daily         (refresh ranges + decay)
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Crawl_Cron {

    /** Per-URL detail retained this many days, then rolled into daily counts. */
    const HOT_DAYS = 7;
    /** Daily counts retained this many days, then deleted. Nothing kept beyond. */
    const DAILY_DAYS = 90;
    /**
     * Hard cap on hot rows (second bound beyond the time window), enforced every
     * minute. ~50k rows is roughly 25-30 MB with indexes; filter
     * `digispot_crawl_hot_max_rows` to change it.
     */
    const MAX_HOT_ROWS = 50000;
    /** Rows verified per cron tick (bounds DNS work per run). */
    const VERIFY_BATCH = 100;
    /** Seconds one verify tick may spend on DNS / range checks. */
    const VERIFY_BUDGET = 15;
    /** Rows rolled up and deleted per statement: short locks, small undo log. */
    const CHUNK = 5000;
    /** Seconds one maintenance pass may spend deleting; the rest waits for the next run. */
    const DELETE_BUDGET = 20;

    /** The hot-row cap in force (filterable, never below 1,000). */
    public static function max_hot_rows() {
        return max( 1000, (int) apply_filters( 'digispot_crawl_hot_max_rows', self::MAX_HOT_ROWS ) );
    }

    /** @var string */
    private $hot_table;
    /** @var string */
    private $daily_table;
    /** @var string */
    private $referral_table;

    public function __construct() {
        global $wpdb;
        $this->hot_table      = $wpdb->prefix . 'digispot_crawl_hot';
        $this->daily_table    = $wpdb->prefix . 'digispot_crawl_daily';
        $this->referral_table = $wpdb->prefix . 'digispot_crawl_referrals';
    }

    public function init() {
        require_once __DIR__ . '/class-crawl-events.php';
        add_action( 'digispot_crawl_verify', array( $this, 'verify_pending' ) );
        add_action( 'digispot_crawl_verify', array( $this, 'resolve_origins' ), 20 );
        add_action( 'digispot_crawl_verify_soon', array( $this, 'verify_pending' ) );
        add_action( 'digispot_crawl_verify_soon', array( $this, 'resolve_origins' ), 20 );
        add_action( 'digispot_crawl_maintain', array( $this, 'maintain' ) );
        // One-shot after the module is enabled, so verification works on day one.
        add_action( 'digispot_crawl_bootstrap_ranges', array( $this, 'refresh_ranges' ) );
    }

    /** Daily maintenance: refresh ranges, then decay. */
    public function maintain() {
        $this->refresh_ranges();
        $this->decay();
    }

    // ---- 1. Deferred verification ------------------------------------------

    /**
     * Resolve a batch of pending hot rows. Groups by (bot_id, ip) so each IP is
     * verified once even if it hit many URLs.
     *
     * @param int  $limit      Rows to resolve (0 = VERIFY_BATCH).
     * @param bool $local_only Inside a request (the admin list): only published-range
     *                         checks, no DNS / ASN lookups and no table maintenance;
     *                         the verify cron does the rest.
     */
    public function verify_pending( $limit = 0, $local_only = false ) {
        global $wpdb;
        $limit = $limit > 0 ? (int) $limit : self::VERIFY_BATCH;

        require_once __DIR__ . '/crawler-dictionary.php';
        require_once __DIR__ . '/class-crawl-verifier.php';

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is a class property from $wpdb->prefix; values bound via prepare(); the LIKE pattern is a fixed literal, not user input.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT DISTINCT bot_id, ip FROM {$this->hot_table}
                 WHERE verification = 'pending' AND ip IS NOT NULL AND ip <> ''
                 LIMIT %d",
                $limit
            ),
            ARRAY_A
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
        if ( empty( $rows ) ) {
            if ( $local_only ) {
                return;
            }
            // Also clear rows with no IP (can't verify) so they don't linger pending.
            $wpdb->query( "UPDATE {$this->hot_table} SET verification = 'claimed' WHERE verification = 'pending' AND (ip IS NULL OR ip = '')" );
            $this->keep_bounded();
            return;
        }

        // Build a bot_id → verify-hint map once.
        $hints = array();
        foreach ( digispot_crawler_dictionary() as $c ) {
            $hints[ $c['id'] ] = $c['verify'];
        }

        $verifier = new Digispot_Crawl_Verifier();
        $started  = microtime( true );
        foreach ( $rows as $r ) {
            // Slow DNS can't hold a PHP worker for minutes: the rest waits a tick.
            if ( microtime( true ) - $started > self::VERIFY_BUDGET ) {
                break;
            }
            // Same crawler IP already judged on another row (bot_ip index): reuse it.
            $verdict = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT verification FROM {$this->hot_table} WHERE bot_id = %s AND ip = %s AND verification NOT IN ('pending', 'claimed') LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $r['bot_id'],
                    $r['ip']
                )
            );
            if ( ! $verdict ) {
                $hint = isset( $hints[ $r['bot_id'] ] ) ? $hints[ $r['bot_id'] ] : 'none';
                if ( $local_only && ( 'dns' === $hint || 0 === strpos( $hint, 'asn:' ) ) ) {
                    continue; // Network lookup: left for the cron.
                }
                $verdict = $verifier->verify( $r['bot_id'], $hint, $r['ip'], ! $local_only );
            }

            $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$this->hot_table} SET verification = %s
                     WHERE bot_id = %s AND ip = %s AND verification = 'pending'",
                    $verdict,
                    $r['bot_id'],
                    $r['ip']
                )
            );
        }

        // Keep the hot table inside its window and cap all day, not only at the daily run.
        if ( ! $local_only ) {
            $this->keep_bounded();
            // A full batch may mean more are waiting: run again in a minute.
            if ( count( $rows ) >= $limit && function_exists( 'digispot_crawl_log_queue_verify' ) ) {
                digispot_crawl_log_queue_verify();
            }
        }
    }

    /**
     * Frequent bound on the hot tables (each verify run): roll rows past the detail window
     * into daily counts, then enforce the row caps. One index probe each when
     * there is nothing to do; at most 10 s of chunked work when there is.
     * The referrals table is included: any visitor can add rows to it with a
     * crafted utm_source, so a daily-only cap would leave it open for a day.
     */
    public function keep_bounded() {
        $deadline = microtime( true ) + 10;
        $this->drain_hot( 'day < %s', array( gmdate( 'Y-m-d', time() - ( self::HOT_DAYS * DAY_IN_SECONDS ) ) ), $deadline );
        $this->evict_hot_overflow( $deadline );
        $this->evict_referral_overflow( $deadline );
    }

    /** Resolve the origin (ASN, owner, country, published range) of new crawler IPs. */
    public function resolve_origins() {
        require_once __DIR__ . '/class-ip-intel.php';
        ( new Digispot_Ip_Intel() )->resolve_pending();
    }

    // ---- 2. IP-range refresh -----------------------------------------------

    /**
     * Fetch & cache every published crawler CIDR list. Best-effort per list: a
     * failed fetch keeps that list's previous cache (never wipes good data).
     */
    public function refresh_ranges() {
        $current = get_option( Digispot_Crawl_Verifier::OPT_RANGES, array() );
        $lists   = isset( $current['lists'] ) && is_array( $current['lists'] ) ? $current['lists'] : array();
        $sources = digispot_ip_range_sources();

        foreach ( $sources as $id => $src ) {
            $cidrs = $this->fetch_cidr_list( $src['url'] );
            if ( ! empty( $cidrs ) ) {
                $lists[ $id ] = array_values( array_unique( $cidrs ) );
            }
        }
        // Lists dropped from the registry go too.
        $lists = array_intersect_key( $lists, $sources );

        update_option(
            Digispot_Crawl_Verifier::OPT_RANGES,
            array(
                'lists'      => $lists,
                'fetched_at' => current_time( 'mysql' ),
            ),
            false
        );
        if ( $lists ) {
            // Small autoloaded flag, so requests never load the large list to check it.
            update_option( 'digispot_crawl_ranges_at', time(), true );
            $this->recheck_claimed( $lists );
        }
    }

    /**
     * Rows judged "claimed" because the evidence was missing (list not fetched,
     * owner lookup failed) go back to pending, so a list that arrived later or
     * a lookup that works now can still verify or flag them.
     *
     * @param array $lists Cached lists by source id.
     */
    private function recheck_claimed( array $lists ) {
        global $wpdb;
        $sets = array();
        foreach ( digispot_ip_range_sources() as $id => $src ) {
            if ( ! empty( $lists[ $id ] ) ) {
                $sets[ $src['set'] ] = true;
            }
        }
        $bots = array();
        foreach ( digispot_crawler_dictionary() as $c ) {
            if ( isset( $sets[ $c['verify'] ] ) || 0 === strpos( $c['verify'], 'asn:' ) || 'dns' === $c['verify'] ) {
                $bots[] = $c['id'];
            }
        }
        if ( ! $bots ) {
            return;
        }
        $in = implode( ',', array_fill( 0, count( $bots ), '%s' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name from $wpdb->prefix; values bound via prepare().
        $n = $wpdb->query( $wpdb->prepare( "UPDATE {$this->hot_table} SET verification = 'pending' WHERE verification = 'claimed' AND ip IS NOT NULL AND ip <> '' AND bot_id IN ({$in})", $bots ) );
        if ( $n && function_exists( 'digispot_crawl_log_queue_verify' ) ) {
            digispot_crawl_log_queue_verify();
        }
    }

    /**
     * Fetch a {prefixes:[{ipv4Prefix|ipv6Prefix}]} JSON doc (the shape every
     * vendor in the registry uses) and return a flat CIDR list.
     */
    private function fetch_cidr_list( $url ) {
        // Published lists are tens of KB; cap the download well above that.
        $resp = wp_remote_get( $url, array( 'timeout' => 10, 'limit_response_size' => 2 * MB_IN_BYTES ) );
        if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
            return array();
        }
        $data = json_decode( wp_remote_retrieve_body( $resp ), true );
        if ( ! is_array( $data ) || empty( $data['prefixes'] ) ) {
            return array();
        }
        $out = array();
        foreach ( $data['prefixes'] as $p ) {
            if ( ! empty( $p['ipv4Prefix'] ) ) {
                $out[] = $p['ipv4Prefix'];
            } elseif ( ! empty( $p['ipv6Prefix'] ) ) {
                $out[] = $p['ipv6Prefix'];
            }
        }
        return $out;
    }

    // ---- 3. Decay (retention engine) ---------------------------------------

    /**
     * Roll hot → daily for days older than HOT_DAYS, delete those hot rows, then
     * expire daily rows older than DAILY_DAYS. Finally enforce the hot row cap.
     */
    public function decay() {
        global $wpdb;
        require_once __DIR__ . '/class-crawl-events.php';

        $cutoff   = gmdate( 'Y-m-d', time() - ( self::HOT_DAYS * DAY_IN_SECONDS ) );
        $deadline = microtime( true ) + self::DELETE_BUDGET;

        // Hot rows past the detail window → per (bot, day) counts, in chunks.
        $this->drain_hot( 'day < %s', array( $cutoff ), $deadline );

        // Same roll-up for AI-referral hot rows → daily (traffic_type='referral',
        // bot_id holds the platform id, category 'referral').
        $this->drain_referrals( 'day < %s', array( $cutoff ), $deadline );

        // Expire daily rows beyond the retention window — nothing kept past this.
        $daily_cutoff = gmdate( 'Y-m-d', time() - ( self::DAILY_DAYS * DAY_IN_SECONDS ) );
        do {
            $n = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$this->daily_table} WHERE day < %s LIMIT %d", $daily_cutoff, self::CHUNK ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        } while ( self::CHUNK === $n && microtime( true ) < $deadline );

        $this->evict_hot_overflow();
        $this->evict_referral_overflow();

        require_once __DIR__ . '/class-ip-intel.php';
        ( new Digispot_Ip_Intel() )->prune();

        // Tier 0: drop raw rows past the short window + re-assert the row cap.
        // (The cap is also enforced on write, so this is the backstop, not the
        // only defense — a storm between runs cannot bloat the table.)
        ( new Digispot_Crawl_Events() )->prune();
    }

    /**
     * Roll matching hot rows into per (bot, day) counts and delete them, CHUNK
     * rows per statement until done or past $deadline. Each chunk is rolled up
     * and deleted by id, so a pass cut short never counts a row twice.
     *
     * @param string $where    WHERE clause with placeholders.
     * @param array  $params   Placeholder values.
     * @param float  $deadline microtime() to stop at.
     */
    private function drain_hot( $where, array $params, $deadline ) {
        global $wpdb;
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is a class property from $wpdb->prefix; $where is a literal from this class; values bound via prepare(); the LIKE pattern is a fixed literal.
        do {
            $ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$this->hot_table} WHERE {$where} ORDER BY id LIMIT %d", array_merge( $params, array( self::CHUNK ) ) ) ) );
            if ( ! $ids ) {
                break;
            }
            $in  = implode( ',', $ids );
            $agg = $wpdb->get_results(
                "SELECT bot_id, category, day,
                        SUM(hits) AS hits,
                        SUM(CASE WHEN verification LIKE 'verified_%' THEN hits ELSE 0 END) AS verified_hits,
                        SUM(CASE WHEN verification = 'spoofed' THEN hits ELSE 0 END) AS spoofed_hits,
                        COUNT(*) AS unique_paths
                 FROM {$this->hot_table} WHERE id IN ({$in})
                 GROUP BY bot_id, category, day",
                ARRAY_A
            );
            foreach ( (array) $agg as $r ) {
                $wpdb->query(
                    $wpdb->prepare(
                        "INSERT INTO {$this->daily_table}
                           (bot_id, category, traffic_type, day, hits, verified_hits, spoofed_hits, unique_paths)
                         VALUES (%s, %s, 'crawl', %s, %d, %d, %d, %d)
                         ON DUPLICATE KEY UPDATE
                           hits = hits + VALUES(hits),
                           verified_hits = verified_hits + VALUES(verified_hits),
                           spoofed_hits = spoofed_hits + VALUES(spoofed_hits),
                           unique_paths = unique_paths + VALUES(unique_paths)",
                        $r['bot_id'],
                        $r['category'],
                        $r['day'],
                        (int) $r['hits'],
                        (int) $r['verified_hits'],
                        (int) $r['spoofed_hits'],
                        (int) $r['unique_paths']
                    )
                );
            }
            $wpdb->query( "DELETE FROM {$this->hot_table} WHERE id IN ({$in})" );
        } while ( self::CHUNK === count( $ids ) && microtime( true ) < $deadline );
        // phpcs:enable
    }

    /** drain_hot() for the AI-referral hot table (per platform/day counts). */
    private function drain_referrals( $where, array $params, $deadline ) {
        global $wpdb;
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is a class property from $wpdb->prefix; $where is a literal from this class; values bound via prepare().
        do {
            $ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$this->referral_table} WHERE {$where} ORDER BY id LIMIT %d", array_merge( $params, array( self::CHUNK ) ) ) ) );
            if ( ! $ids ) {
                break;
            }
            $in  = implode( ',', $ids );
            $agg = $wpdb->get_results( "SELECT platform, day, SUM(hits) AS hits, COUNT(*) AS unique_paths FROM {$this->referral_table} WHERE id IN ({$in}) GROUP BY platform, day", ARRAY_A );
            foreach ( (array) $agg as $r ) {
                $wpdb->query(
                    $wpdb->prepare(
                        "INSERT INTO {$this->daily_table}
                           (bot_id, category, traffic_type, day, hits, verified_hits, spoofed_hits, unique_paths)
                         VALUES (%s, 'referral', 'referral', %s, %d, 0, 0, %d)
                         ON DUPLICATE KEY UPDATE
                           hits = hits + VALUES(hits),
                           unique_paths = unique_paths + VALUES(unique_paths)",
                        $r['platform'],
                        $r['day'],
                        (int) $r['hits'],
                        (int) $r['unique_paths']
                    )
                );
            }
            $wpdb->query( "DELETE FROM {$this->referral_table} WHERE id IN ({$in})" );
        } while ( self::CHUNK === count( $ids ) && microtime( true ) < $deadline );
        // phpcs:enable
    }

    /**
     * Second bound on the hot table: past the cap, the least-recently-seen rows
     * are rolled into the daily counts (trends stay complete) and removed.
     * Cheap when under the cap: one index probe at the cap offset.
     */
    public function evict_hot_overflow( $deadline = 0.0 ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
        $edge = $wpdb->get_var( $wpdb->prepare( "SELECT last_seen FROM {$this->hot_table} ORDER BY last_seen DESC LIMIT 1 OFFSET %d", self::max_hot_rows() ) );
        if ( null !== $edge ) {
            $this->drain_hot( 'last_seen <= %s', array( $edge ), $deadline > 0 ? $deadline : microtime( true ) + self::DELETE_BUDGET );
        }
    }

    /** Same bound for the referrals hot table. */
    private function evict_referral_overflow( $deadline = 0.0 ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
        $edge = $wpdb->get_var( $wpdb->prepare( "SELECT last_seen FROM {$this->referral_table} ORDER BY last_seen DESC LIMIT 1 OFFSET %d", self::max_hot_rows() ) );
        if ( null !== $edge ) {
            $this->drain_referrals( 'last_seen <= %s', array( $edge ), $deadline > 0 ? $deadline : microtime( true ) + self::DELETE_BUDGET );
        }
    }
}
