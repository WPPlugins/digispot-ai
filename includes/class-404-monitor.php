<?php
/**
 * 404 Monitor.
 *
 * Logs requests that resolve to a 404 so site owners can spot broken inbound
 * links and convert them into redirects in one click. Pairs with
 * Digispot_Redirects_Manager (a logged 404 becomes a redirect via create_redirect).
 *
 * Design notes:
 *  - Logging hooks `template_redirect` at a LOW priority (after
 *    Digispot_Redirects_Manager's priority-1 execute_redirect, which exits on a match),
 *    so a URL that already has an active redirect is never logged as a 404.
 *  - One row per normalized URL; repeat hits bump a counter + last_seen rather
 *    than inserting duplicates (keeps the table small on bot-hammered sites).
 *  - Bot/asset noise (favicon, robots.txt, wp-admin, static assets) is skipped.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_404_Monitor {

    /** @var string */
    private $table_name;

    /** Max distinct URLs to keep; oldest-by-last-seen pruned beyond this. */
    const MAX_ROWS = 5000;

    /** New URLs per cap check (the table may run this many rows over MAX_ROWS, briefly). */
    const PRUNE_EVERY = 25;

    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'digispot_404_log';
    }

    public function init() {
        // Run after Digispot_Redirects_Manager::execute_redirect (priority 1) so a URL
        // that has a redirect is handled there and never logged here.
        add_action( 'template_redirect', array( $this, 'maybe_log_404' ), 999 );
    }

    /**
     * Create the 404 log table. dbDelta-safe; no ALTER migrations (per project policy).
     */
    public function create_table() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$this->table_name} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            url VARCHAR(500) NOT NULL,
            referrer VARCHAR(500) NULL,
            user_agent VARCHAR(255) NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 1,
            redirected TINYINT(1) NOT NULL DEFAULT 0,
            first_seen DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_seen DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY url (url),
            KEY redirected (redirected),
            KEY last_seen (last_seen),
            KEY hits (hits)
        ) {$charset_collate};";

        Digispot_Database_Helper::delta( $sql );
    }

    /**
     * Log the current request if it is a genuine, loggable 404.
     */
    public function maybe_log_404() {
        if ( ! is_404() ) {
            return;
        }

        $uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned in normalize_path().

        $path = $this->normalize_path( $uri );
        if ( '' === $path || $this->is_ignorable( $path ) ) {
            return;
        }

        $referrer   = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
        $user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '';

        // Written after the response is built, not before it.
        add_action(
            'shutdown',
            function () use ( $path, $referrer, $user_agent ) {
                $this->record( $path, $referrer, $user_agent );
            }
        );
    }

    /**
     * Insert a new 404 row or bump the counter on an existing one.
     */
    public function record( $path, $referrer = '', $user_agent = '' ) {
        global $wpdb;

        // Upsert on the unique url key: increment hits + refresh last_seen.
        $now      = current_time( 'mysql' );
        $affected = $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$this->table_name} (url, referrer, user_agent, hits, first_seen, last_seen)
                 VALUES (%s, %s, %s, 1, %s, %s)
                 ON DUPLICATE KEY UPDATE hits = hits + 1, last_seen = %s,
                   referrer = VALUES(referrer), user_agent = VALUES(user_agent)",
                $path,
                $referrer,
                $user_agent,
                $now,
                $now,
                $now
            )
        );

        // Only a new URL (1 row affected; a repeat hit reports 2) can grow the
        // table, and the cap is checked on about one in PRUNE_EVERY of those.
        if ( 1 === (int) $affected && 1 === wp_rand( 1, self::PRUNE_EVERY ) ) {
            $this->maybe_prune();
        }
    }

    /**
     * Normalize a request path for de-duplication: strip query string, decode,
     * collapse trailing slash. Keeps the leading slash.
     */
    private function normalize_path( $uri ) {
        $path = wp_parse_url( $uri, PHP_URL_PATH );
        if ( ! is_string( $path ) || '' === $path ) {
            return '';
        }
        // Decoded and sanitized the same way redirects store paths, so a
        // logged non-English address can become a working redirect.
        $path = Digispot_Redirects_Manager::clean_path( $path );
        $path = '/' . trim( $path, '/' );
        return '/' === $path ? '' : $path;
    }

    /**
     * Skip noise: static assets, well-known bot probes, and wp-internal paths
     * that 404 for reasons unrelated to broken content.
     */
    private function is_ignorable( $path ) {
        $ignore_exact = array( '/favicon.ico', '/robots.txt', '/apple-touch-icon.png', '/apple-touch-icon-precomposed.png', '/sitemap.xml' );
        if ( in_array( $path, $ignore_exact, true ) ) {
            return true;
        }
        if ( preg_match( '#^/(wp-admin|wp-includes|wp-content|wp-json)#i', $path ) ) {
            return true;
        }
        // Static asset extensions.
        if ( preg_match( '#\.(?:png|jpe?g|gif|webp|svg|ico|css|js|map|woff2?|ttf|eot|mp4|webm|pdf)$#i', $path ) ) {
            return true;
        }
        return false;
    }

    /**
     * Keep the table bounded: drop the least-recently-seen rows beyond MAX_ROWS.
     */
    private function maybe_prune() {
        global $wpdb;
        $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table_name}" );
        if ( $count <= self::MAX_ROWS ) {
            return;
        }
        $overflow = $count - self::MAX_ROWS;

        // Prefer dropping unresolved (redirected = 0) least-recently-seen rows.
        $deleted = (int) $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$this->table_name} WHERE redirected = 0 ORDER BY last_seen ASC LIMIT %d",
                $overflow
            )
        );

        // If unresolved rows didn't cover the overflow (a table dominated by
        // resolved rows), drop the oldest resolved rows too so the cap holds.
        if ( $deleted < $overflow ) {
            $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$this->table_name} WHERE redirected = 1 ORDER BY last_seen ASC LIMIT %d",
                    $overflow - $deleted
                )
            );
        }
    }

    // ---- Data access used by REST handlers -------------------------------

    /**
     * Classify a 404 URL into Content (Needs Review), Bot Scanner Probe, or Protocol Standard.
     *
     * @param string $path
     * @param string $referrer
     * @param string $user_agent
     * @return array{category: string, badge_label: string, is_bot: bool, recommendation: string}
     */
    public function classify_url( $path, $referrer = '', $user_agent = '' ) {
        $path_lower = strtolower( $path );

        // 1. Check Protocol / Spec Standards (browsers, ad verification, etc.)
        if (
            0 === strpos( $path_lower, '/.well-known/' ) ||
            in_array( $path_lower, array( '/ads.txt', '/app-ads.txt', '/sellers.json', '/security.txt' ), true )
        ) {
            return array(
                'category'       => 'protocol',
                'badge_label'    => 'Protocol Probe',
                'is_bot'         => true,
                'recommendation' => 'Keep 404 (Safe to ignore)',
            );
        }

        // 2. Check Malicious / Vulnerability Scanners / Exploit Probes
        // Exploit extensions
        $exploit_exts = '#\.(log|env|ini|conf|config|bak|old|backup|sql|tar|gz|zip|tgz|swp|git|svn|asp|aspx|jsp|cgi|action|do)$#i';
        if ( preg_match( $exploit_exts, $path_lower ) ) {
            return array(
                'category'       => 'bot_probe',
                'badge_label'    => 'Exploit Scan',
                'is_bot'         => true,
                'recommendation' => 'Keep 404 (Google Recommended)',
            );
        }

        // Exploit & scanner keywords, as a whole path segment ("/vendor/…",
        // "/phpinfo.php"), so real pages such as "/remote-work-tips" or
        // "/vendor-list" stay "Needs review" and are never bulk-dismissed.
        $exploit_keywords = '#/(laravel|_ignition|actuator|swagger|phpinfo|phpmyadmin|pma|shell|probe|cgi-bin|solr|axis|autodiscover|vendor|composer|node_modules|webdav|invoker|struts|boaform|remote|api-docs|metrics|telescope|telescope-api|debug)(?:/|\.|$)#i';
        if ( preg_match( $exploit_keywords, $path_lower ) ) {
            return array(
                'category'       => 'bot_probe',
                'badge_label'    => 'Bot Scanner',
                'is_bot'         => true,
                'recommendation' => 'Keep 404 (Google Recommended)',
            );
        }

        // Common subdirectory & brute-force CMS probes
        $subfolder_probes = array(
            '/wp', '/wordpress', '/old', '/backup', '/new', '/test', '/temp', '/tmp',
            '/root', '/admin1', '/ip', '/crusader-404-probe', '/beta', '/site', '/demo',
            '/home', '/staging', '/portal', '/v1', '/v2', '/console', '/login', '/admin',
            '/cms', '/dev', '/backup.zip', '/database.sql', '/db.sql'
        );
        if ( in_array( $path_lower, $subfolder_probes, true ) ) {
            return array(
                'category'       => 'bot_probe',
                'badge_label'    => 'Bot Scanner',
                'is_bot'         => true,
                'recommendation' => 'Keep 404 (Google Recommended)',
            );
        }

        // Check user agent for known vulnerability/audit scanners
        if ( ! empty( $user_agent ) && preg_match( '#(sqlmap|nikto|nmap|zgrab|masscan|curl|wget|python|censys|shodan|project-discovery)#i', $user_agent ) ) {
            return array(
                'category'       => 'bot_probe',
                'badge_label'    => 'Scanner Bot',
                'is_bot'         => true,
                'recommendation' => 'Keep 404 (Google Recommended)',
            );
        }

        // 3. Otherwise, it is treated as a Potential Content URL (Needs Review)
        return array(
            'category'       => 'content',
            'badge_label'    => 'Needs Review',
            'is_bot'         => false,
            'recommendation' => 'Suggest 301 Redirect',
        );
    }

    /**
     * @param int $page
     * @param int $per_page
     * @param bool $include_redirected
     * @param string $filter 'all' | 'needs_review' | 'bots'
     * @return array{items: array, total: int}
     */
    public function get_logs( $page = 1, $per_page = 50, $include_redirected = false, $filter = 'all' ) {
        global $wpdb;

        $page     = max( 1, (int) $page );
        $per_page = min( 200, max( 1, (int) $per_page ) );
        $offset   = ( $page - 1 ) * $per_page;

        $where = $include_redirected ? '1=1' : 'redirected = 0';

        if ( 'all' === $filter ) {
            $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table_name} WHERE {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $rows  = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$this->table_name} WHERE {$where} ORDER BY last_seen DESC LIMIT %d OFFSET %d",
                    $per_page,
                    $offset
                ),
                ARRAY_A
            );

            return array(
                'items' => array_map( array( $this, 'format_row' ), $rows ?: array() ),
                'total' => $total,
            );
        }

        // For category filters, fetch active candidate rows and classify in PHP.
        $all_rows = $wpdb->get_results(
            "SELECT * FROM {$this->table_name} WHERE {$where} ORDER BY last_seen DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            ARRAY_A
        );

        $filtered = array();
        if ( ! empty( $all_rows ) ) {
            foreach ( $all_rows as $row ) {
                $classification = $this->classify_url( $row['url'], $row['referrer'] ?? '', $row['user_agent'] ?? '' );
                $is_bot = $classification['is_bot'];

                if ( 'needs_review' === $filter && ! $is_bot ) {
                    $filtered[] = $this->format_row( $row, $classification );
                } elseif ( 'bots' === $filter && $is_bot ) {
                    $filtered[] = $this->format_row( $row, $classification );
                }
            }
        }

        $total_filtered = count( $filtered );
        $paged_items    = array_slice( $filtered, $offset, $per_page );

        return array(
            'items' => $paged_items,
            'total' => $total_filtered,
        );
    }

    public function delete_log( $id ) {
        global $wpdb;
        return false !== $wpdb->delete( $this->table_name, array( 'id' => (int) $id ), array( '%d' ) );
    }

    /**
     * Delete all un-redirected bot scanner and protocol probe records.
     *
     * @return int Number of rows deleted.
     */
    public function clear_bot_logs() {
        global $wpdb;
        $rows = $wpdb->get_results( "SELECT id, url, referrer, user_agent FROM {$this->table_name} WHERE redirected = 0", ARRAY_A );
        $deleted = 0;

        if ( ! empty( $rows ) ) {
            $ids_to_delete = array();
            foreach ( $rows as $row ) {
                $c = $this->classify_url( $row['url'], $row['referrer'] ?? '', $row['user_agent'] ?? '' );
                if ( $c['is_bot'] ) {
                    $ids_to_delete[] = (int) $row['id'];
                }
            }

            if ( ! empty( $ids_to_delete ) ) {
                $chunks = array_chunk( $ids_to_delete, 500 );
                foreach ( $chunks as $chunk ) {
                    $placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
                    $sql = "DELETE FROM {$this->table_name} WHERE id IN ($placeholders)";
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                    $deleted += (int) $wpdb->query( $wpdb->prepare( $sql, ...$chunk ) );
                }
            }
        }

        return $deleted;
    }

    public function mark_redirected( $id ) {
        global $wpdb;
        return false !== $wpdb->update(
            $this->table_name,
            array( 'redirected' => 1 ),
            array( 'id' => (int) $id ),
            array( '%d' ),
            array( '%d' )
        );
    }

    public function get_url( $id ) {
        global $wpdb;
        return $wpdb->get_var( $wpdb->prepare( "SELECT url FROM {$this->table_name} WHERE id = %d", (int) $id ) );
    }

    public function stats() {
        global $wpdb;
        $total_urls = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table_name} WHERE redirected = 0" );
        $total_hits = (int) $wpdb->get_var( "SELECT COALESCE(SUM(hits),0) FROM {$this->table_name} WHERE redirected = 0" );
        $redirected = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table_name} WHERE redirected = 1" );

        $rows = $wpdb->get_results( "SELECT url, referrer, user_agent FROM {$this->table_name} WHERE redirected = 0", ARRAY_A );
        $needs_review = 0;
        $bot_probes   = 0;

        if ( ! empty( $rows ) ) {
            foreach ( $rows as $row ) {
                $c = $this->classify_url( $row['url'], $row['referrer'] ?? '', $row['user_agent'] ?? '' );
                if ( $c['is_bot'] ) {
                    $bot_probes++;
                } else {
                    $needs_review++;
                }
            }
        }

        return array(
            'total_urls'   => $total_urls,
            'total_hits'   => $total_hits,
            'redirected'   => $redirected,
            'needs_review' => $needs_review,
            'bot_probes'   => $bot_probes,
        );
    }

    private function format_row( $row, $classification = null ) {
        if ( null === $classification ) {
            $classification = $this->classify_url( $row['url'], $row['referrer'] ?? '', $row['user_agent'] ?? '' );
        }

        return array(
            'id'             => (int) $row['id'],
            'url'            => $row['url'],
            'referrer'       => $row['referrer'],
            'user_agent'     => $row['user_agent'],
            'hits'           => (int) $row['hits'],
            'redirected'     => (bool) $row['redirected'],
            'first_seen'     => $row['first_seen'],
            'last_seen'      => $row['last_seen'],
            'category'       => $classification['category'],
            'badge_label'    => $classification['badge_label'],
            'recommendation' => $classification['recommendation'],
            'is_bot'         => (bool) $classification['is_bot'],
        );
    }
}
