<?php
/**
 * Crawl Logger — the request-path component.
 *
 * Records verified-crawler traffic hitting WordPress. The overriding constraint
 * is ZERO perceptible request delay, so the hot path does the absolute minimum
 * and NOTHING slow:
 *
 *   1. Logs on `shutdown` — AFTER the response is already sent to the client, so
 *      none of this sits between the request and the rendered page.
 *   2. Cheapest gate first: if the User-Agent doesn't match a known crawler we
 *      return immediately. Human traffic (the overwhelming majority) pays one
 *      substring scan and exits — no DB touch.
 *   3. For a matched crawler: a SINGLE indexed upsert into the "hot" table
 *      (INSERT ... ON DUPLICATE KEY UPDATE). Never one row per request — rows
 *      are keyed by (bot, path, day) and hit-counted.
 *
 * Explicitly NOT done on the request path (all deferred to cron — see
 * Digispot_Crawl_Cron): reverse/forward DNS, fetching IP-range JSON, IP-range
 * verification, pruning, and roll-up. The row is written `verification = pending`
 * and resolved later in the background.
 *
 * Two-tier retention keeps the DB small:
 *   - hot  table: per (bot, path, day), kept ~7 days  → deep per-URL insight
 *   - daily table: per (bot, day) counts, kept ~90 days → trend, then deleted
 * Nothing is stored beyond the daily window. (See Digispot_Crawl_Cron.)
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Crawl_Logger {

    /** @var string hot (detailed, short-lived) table */
    private $hot_table;

    public function __construct() {
        global $wpdb;
        $this->hot_table = $wpdb->prefix . 'digispot_crawl_hot';
    }

    public function init() {
        // Log on shutdown: the response is already flushed to the client, so the
        // single DB write here is invisible to the crawler's request latency.
        add_action( 'shutdown', array( $this, 'maybe_log' ), 99 );
    }

    /**
     * Record the current request iff it is a recognized crawler.
     *
     * Fast-exit ordering is deliberate — cheapest checks first, DB touched last.
     */
    public function maybe_log() {
        // (1) Cheapest possible gate: is there a UA at all?
        $ua = isset( $_SERVER['HTTP_USER_AGENT'] )
            ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) )
            : '';
        if ( '' === $ua ) {
            return;
        }

        // (2) Match against the crawler dictionary (substring, no allocations).
        $bot = $this->match_crawler( $ua );
        if ( null === $bot ) {
            // Not a crawler → it may be a HUMAN arriving from an AI answer
            // engine. This is the parallel referral branch; it does its own
            // cheap header-only detection and at most a single upsert. Plain
            // humans (no AI signal) still exit here with zero DB work.
            $this->maybe_log_referral();
            return;
        }

        // (3) Resolve request path + client IP (cheap, no network).
        $uri = isset( $_SERVER['REQUEST_URI'] )
            ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) )
            : '';
        $path = $this->normalize_path( $uri );
        if ( '' === $path || $this->is_ignorable( $path ) ) {
            return;
        }

        $ip  = $this->client_ip();
        $day = gmdate( 'Y-m-d' );
        $ua  = substr( $ua, 0, 255 );

        // (4) Single indexed upsert. verification = 'pending' — the verifier
        //     resolves it later in cron (never on this request).
        $this->record( $bot['id'], $bot['category'], $path, $ip, $ua, $day );

        // (5) Raw per-request row (tier 0), reusing everything already computed
        //     above — no extra parsing, one INSERT. Bots only: we are past the
        //     crawler gate, so human page views never reach this table.
        //     Bounded by a hard row cap + short window; see Digispot_Crawl_Events.
        $this->record_event( $bot['id'], $bot['category'], $path, $ip, $ua );
    }

    /**
     * Append the raw per-request row. Kept separate from record() so the
     * aggregate upsert stays exactly as it was.
     */
    private function record_event( $bot_id, $category, $path, $ip, $ua ) {
        require_once __DIR__ . '/class-crawl-events.php';

        $status = function_exists( 'http_response_code' ) ? (int) http_response_code() : 0;

        ( new Digispot_Crawl_Events() )->record(
            $bot_id,
            $category,
            $path,
            $ip,
            $ua,
            $status > 0 ? $status : 200,
            current_time( 'mysql' )
        );
    }

    /**
     * Case-insensitive substring match of the UA against the dictionary.
     *
     * @return array|null matched crawler entry, or null.
     */
    public function match_crawler( $ua ) {
        return digispot_match_crawler( (string) $ua );
    }

    /**
     * Insert or bump the hot row for (bot, path, day).
     *
     * One row per crawler/URL/day — repeat hits increment `hits`, they do NOT
     * append. This is what keeps the table bounded by distinct activity rather
     * than by raw traffic volume.
     */
    public function record( $bot_id, $category, $path, $ip, $ua, $day ) {
        global $wpdb;

        $now = current_time( 'mysql' );
        $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$this->hot_table}
                   (bot_id, category, path, ip, user_agent, day, hits, verification, first_seen, last_seen)
                 VALUES (%s, %s, %s, %s, %s, %s, 1, 'pending', %s, %s)
                 ON DUPLICATE KEY UPDATE
                   hits = hits + 1,
                   last_seen = %s,
                   verification = IF(ip = VALUES(ip), verification, 'pending'),
                   ip = VALUES(ip),
                   user_agent = VALUES(user_agent)",
                $bot_id,
                $category,
                $path,
                $ip,
                $ua,
                $day,
                $now,
                $now,
                $now
            )
        );
        // NOTE: no prune here. Pruning + roll-up + verification are cron's job
        // so the request path stays a single write.
    }

    /**
     * AI-referral branch: a human (non-crawler UA) may have arrived from an AI
     * answer engine. Runs the pure, header-only detector and, on a match, does a
     * single upsert into the referrals hot table — same zero-delay contract as
     * the crawl path (no DNS, no HTTP). Only GET page views are considered; POST
     * / admin / REST / asset requests are never referral landings.
     */
    private function maybe_log_referral() {
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
        if ( 'GET' !== $method || is_admin() ) {
            return;
        }

        $uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
        $path = $this->normalize_path( $uri );
        if ( '' === $path || $this->is_ignorable( $path ) ) {
            return;
        }

        // wp() has already run by shutdown, so the query context is reliable.
        $is_singular = function_exists( 'is_singular' ) ? ( is_singular() || is_front_page() || is_home() ) : true;

        $detector = new Digispot_Referral_Detector();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only referrer detection on a public page view; no state change from user input.
        $hit      = $detector->detect( $_SERVER, $_GET, $is_singular );
        if ( null === $hit ) {
            return;
        }

        ( new Digispot_Referral_Store() )->record( $hit, $path, gmdate( 'Y-m-d' ) );
    }

    /**
     * Best-effort client IP. Default: REMOTE_ADDR only (forwarded headers are
     * spoofable). When the admin has explicitly opted in (they know their proxy
     * is trustworthy), honor the address that proxy reports.
     */
    public function client_ip() {
        $remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

        if ( get_option( 'digispot_crawl_trust_proxy', false ) ) {
            // Proxies named in AI Agent → Guardrails: only their forwarded headers count (not spoofable).
            $guard = class_exists( 'Digispot_Agent_Guard' ) ? Digispot_Agent_Guard::settings() : array();
            if ( ! empty( $guard['cloudflare'] ) || ! empty( $guard['trusted_proxies'] ) ) {
                return Digispot_Client_Ip::resolve( (array) ( $guard['trusted_proxies'] ?? array() ), ! empty( $guard['cloudflare'] ) );
            }
            // No proxies named. CF-Connecting-IP counts only from a Cloudflare edge,
            // and X-Forwarded-For only by its last hop (the one the site's own
            // proxy appended). The first hop is whatever the client sent, so a
            // fake "Googlebot" sending a Google IP there would read as verified.
            $cf = Digispot_Client_Ip::resolve( array(), true );
            if ( '' !== $cf && $cf !== $remote ) {
                return $cf;
            }
            if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
                $parts = explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) );
                $last  = trim( (string) end( $parts ) );
                if ( $this->is_ip( $last ) ) {
                    return $last;
                }
            }
        }

        return $this->is_ip( $remote ) ? $remote : '';
    }

    private function is_ip( $ip ) {
        return false !== filter_var( $ip, FILTER_VALIDATE_IP );
    }

    /**
     * Normalize a request path: strip query, decode, collapse trailing slash,
     * cap length. Keeps the leading slash. (Mirrors the 404 monitor.)
     */
    private function normalize_path( $uri ) {
        $path = wp_parse_url( $uri, PHP_URL_PATH );
        if ( ! is_string( $path ) || '' === $path ) {
            return '';
        }
        $path = '/' . trim( $path, '/' );
        return substr( $path, 0, 500 );
    }

    /**
     * Skip static assets and wp-internal paths — crawler hits on those are noise
     * for a crawl-insight view (we care about content URLs).
     */
    private function is_ignorable( $path ) {
        if ( preg_match( '#^/(wp-admin|wp-includes|wp-content|wp-json)#i', $path ) ) {
            return true;
        }
        // Static assets are noise for crawl-insight. PDFs are deliberately NOT
        // in this list: they are indexable documents that rank in search, so a
        // crawler fetching one is real SEO signal, not noise.
        if ( preg_match( '#\.(?:png|jpe?g|gif|webp|svg|ico|css|js|map|woff2?|ttf|eot|mp4|webm)$#i', $path ) ) {
            return true;
        }
        return false;
    }

    // ---- Table creation -----------------------------------------------------

    /**
     * Create the hot table. dbDelta-safe; no ALTER migrations (project policy:
     * rewrite + reset the dev DB instead).
     */
    public function create_table() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$this->hot_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            bot_id VARCHAR(40) NOT NULL,
            category VARCHAR(20) NOT NULL,
            path VARCHAR(500) NOT NULL,
            ip VARCHAR(45) NULL,
            user_agent VARCHAR(255) NULL,
            day DATE NOT NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 1,
            verification VARCHAR(20) NOT NULL DEFAULT 'pending',
            first_seen DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_seen DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY bot_path_day (bot_id, path, day),
            KEY day (day),
            KEY bot_id (bot_id),
            KEY bot_ip (bot_id, ip),
            KEY verification (verification),
            KEY last_seen (last_seen)
        ) {$charset_collate};";

        Digispot_Database_Helper::delta( $sql );
    }

    public function hot_table() {
        return $this->hot_table;
    }
}
