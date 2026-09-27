<?php
/**
 * Crawl Cron — owns every slow / bounded-maintenance operation, kept entirely
 * OFF the request path.
 *
 * Three responsibilities:
 *   1. verify_pending() — batch-resolve hot rows still `verification = 'pending'`
 *      using Digispot_Crawl_Verifier (IP ranges + reverse DNS). This is why the
 *      logger can write instantly: the slow DNS/range work happens here.
 *   2. refresh_ranges() — fetch Google & Bing published IP-range JSON into the
 *      cached option the verifier reads. Network I/O, never during a request.
 *   3. decay() — the retention engine. Roll hot rows older than HOT_DAYS into the
 *      daily table (sum per bot/day), delete those hot rows, then delete daily
 *      rows older than DAILY_DAYS. Also enforces the hot-row hard cap. This is
 *      what guarantees nothing is stored for eternity.
 *
 * Schedules (registered in init.php):
 *   - digispot_crawl_verify   : every_minute  (keeps `pending` backlog small)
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
    /** Hard cap on hot rows (second bound beyond the time window). */
    const MAX_HOT_ROWS = 20000;
    /** Rows verified per cron tick (bounds DNS work per run). */
    const VERIFY_BATCH = 100;

    /** Google's published crawler-range JSON endpoints. */
    private $google_range_urls = array(
        'https://developers.google.com/static/search/apis/ipranges/googlebot.json',
        'https://developers.google.com/static/search/apis/ipranges/special-crawlers.json',
    );
    /** Bing's published crawler-range JSON. */
    private $bing_range_url = 'https://www.bing.com/toolbox/bingbot.json';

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
     */
    public function verify_pending() {
        global $wpdb;

        require_once __DIR__ . '/crawler-dictionary.php';
        require_once __DIR__ . '/class-crawl-verifier.php';

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is a class property from $wpdb->prefix; values bound via prepare(); the LIKE pattern is a fixed literal, not user input.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT DISTINCT bot_id, ip FROM {$this->hot_table}
                 WHERE verification = 'pending' AND ip IS NOT NULL AND ip <> ''
                 LIMIT %d",
                self::VERIFY_BATCH
            ),
            ARRAY_A
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
        if ( empty( $rows ) ) {
            // Also clear rows with no IP (can't verify) so they don't linger pending.
            $wpdb->query( "UPDATE {$this->hot_table} SET verification = 'claimed' WHERE verification = 'pending' AND (ip IS NULL OR ip = '')" );
            return;
        }

        // Build a bot_id → verify-hint map once.
        $hints = array();
        foreach ( digispot_crawler_dictionary() as $c ) {
            $hints[ $c['id'] ] = $c['verify'];
        }

        $verifier = new Digispot_Crawl_Verifier();
        foreach ( $rows as $r ) {
            $hint    = isset( $hints[ $r['bot_id'] ] ) ? $hints[ $r['bot_id'] ] : 'none';
            $verdict = $verifier->verify( $r['bot_id'], $hint, $r['ip'] );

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
    }

    // ---- 2. IP-range refresh -----------------------------------------------

    /**
     * Fetch & cache Google/Bing published CIDR ranges. Best-effort: a failed
     * fetch leaves the previous cache intact (never wipes good data).
     */
    public function refresh_ranges() {
        $current = get_option( Digispot_Crawl_Verifier::OPT_RANGES, array() );
        if ( ! is_array( $current ) ) {
            $current = array();
        }

        $google = $this->fetch_google_ranges();
        if ( ! empty( $google ) ) {
            $current['google'] = $google;
        }
        $bing = $this->fetch_cidr_list( $this->bing_range_url );
        if ( ! empty( $bing ) ) {
            $current['bing'] = $bing;
        }
        $current['fetched_at'] = current_time( 'mysql' );

        update_option( Digispot_Crawl_Verifier::OPT_RANGES, $current, false );
    }

    private function fetch_google_ranges() {
        $all = array();
        foreach ( $this->google_range_urls as $url ) {
            $all = array_merge( $all, $this->fetch_cidr_list( $url ) );
        }
        return array_values( array_unique( $all ) );
    }

    /**
     * Fetch a Google/Bing-style {prefixes:[{ipv4Prefix|ipv6Prefix}]} JSON doc
     * and return a flat CIDR list.
     */
    private function fetch_cidr_list( $url ) {
        $resp = wp_remote_get( $url, array( 'timeout' => 10 ) );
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

        $cutoff = gmdate( 'Y-m-d', time() - ( self::HOT_DAYS * DAY_IN_SECONDS ) );

        // Aggregate the soon-to-expire hot rows per (bot, day) and upsert into daily.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is a class property from $wpdb->prefix; values bound via prepare(); the LIKE pattern is a fixed literal, not user input.
        $agg = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT bot_id, category, day,
                        SUM(hits) AS hits,
                        SUM(CASE WHEN verification LIKE 'verified_%' THEN hits ELSE 0 END) AS verified_hits,
                        SUM(CASE WHEN verification = 'spoofed' THEN hits ELSE 0 END) AS spoofed_hits,
                        COUNT(*) AS unique_paths
                 FROM {$this->hot_table} WHERE day < %s
                 GROUP BY bot_id, category, day",
                $cutoff
            ),
            ARRAY_A
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery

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

        // Delete the rolled-up hot rows.
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$this->hot_table} WHERE day < %s", $cutoff ) );

        // Same roll-up for AI-referral hot rows → daily (traffic_type='referral',
        // bot_id holds the platform id, category 'referral').
        $this->decay_referrals( $cutoff );

        // Expire daily rows beyond the retention window — nothing kept past this.
        $daily_cutoff = gmdate( 'Y-m-d', time() - ( self::DAILY_DAYS * DAY_IN_SECONDS ) );
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$this->daily_table} WHERE day < %s", $daily_cutoff ) );

        $this->enforce_hot_cap();
        $this->enforce_referral_cap();

        // Tier 0: drop raw rows past the short window + re-assert the row cap.
        // (The cap is also enforced on write, so this is the backstop, not the
        // only defense — a storm between runs cannot bloat the table.)
        ( new Digispot_Crawl_Events() )->prune();
    }

    /**
     * Roll referral hot rows older than HOT_DAYS into the shared daily table as
     * traffic_type='referral' (per platform/day counts), then delete them. Same
     * retention guarantee as crawls: detail decays into counts, counts expire.
     */
    private function decay_referrals( $cutoff ) {
        global $wpdb;

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is a class property from $wpdb->prefix; values bound via prepare(); the LIKE pattern is a fixed literal, not user input.
        $agg = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT platform, day, SUM(hits) AS hits, COUNT(*) AS unique_paths
                 FROM {$this->referral_table} WHERE day < %s
                 GROUP BY platform, day",
                $cutoff
            ),
            ARRAY_A
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery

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

        $wpdb->query( $wpdb->prepare( "DELETE FROM {$this->referral_table} WHERE day < %s", $cutoff ) );
    }

    /** Second bound on the referrals hot table (mirrors enforce_hot_cap). */
    private function enforce_referral_cap() {
        global $wpdb;
        $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->referral_table}" );
        if ( $count <= self::MAX_HOT_ROWS ) {
            return;
        }
        $overflow = $count - self::MAX_HOT_ROWS;
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$this->referral_table} ORDER BY last_seen ASC LIMIT %d",
                $overflow
            )
        );
    }

    /**
     * Second bound on the hot table: if it somehow exceeds the cap (e.g. a huge
     * bot storm within the 7-day window), drop the least-recently-seen rows.
     */
    private function enforce_hot_cap() {
        global $wpdb;
        $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->hot_table}" );
        if ( $count <= self::MAX_HOT_ROWS ) {
            return;
        }
        $overflow = $count - self::MAX_HOT_ROWS;
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$this->hot_table} ORDER BY last_seen ASC LIMIT %d",
                $overflow
            )
        );
    }
}
