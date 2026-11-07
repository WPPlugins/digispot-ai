<?php
/**
 * Local cache for Digispot Cloud lookups (keyword demand, domain age, CrUX field
 * data, PageSpeed lab runs).
 *
 * These answers change slowly — a domain's registration date never does, a
 * keyword dataset ships a new version every few weeks, CrUX rolls daily — so
 * they live in their own table instead of transients: they survive object-cache
 * flushes, they can be listed and purged per type, and a dataset-version bump
 * can invalidate one market without touching the rest. Every read that misses
 * here costs a server call against the account's free lookup quota, so the
 * TTLs below are deliberately long and the cleanup cron only removes expired rows.
 *
 * Table: {prefix}digispot_lookup_cache — created on activation and lazily on
 * first use (existing installs upgrade without an ALTER).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Lookup_Cache {

    const TABLE_SUFFIX = 'digispot_lookup_cache';

    /** Lookup types (the `lookup_type` column). */
    const TYPE_KEYWORD        = 'keyword_pulse';        // one keyword: match + similar + cluster
    const TYPE_KEYWORD_METRIC = 'keyword_pulse_metric'; // one keyword: metrics only (batch rows)
    const TYPE_KEYWORD_MARKET = 'keyword_pulse_markets';
    const TYPE_SITE_AGE       = 'site_age';
    const TYPE_CRUX           = 'crux';
    const TYPE_PAGESPEED      = 'pagespeed';

    /** TTLs: how long a cached answer is trusted before the server is asked again. */
    const TTL_KEYWORD   = 30 * DAY_IN_SECONDS;  // also invalidated when the dataset version changes
    const TTL_MARKETS   = DAY_IN_SECONDS;
    const TTL_SITE_AGE  = 90 * DAY_IN_SECONDS;  // registration date does not change
    const TTL_NOT_FOUND = DAY_IN_SECONDS;       // a miss is re-checked daily (new domain, new dataset row)
    const TTL_CRUX      = DAY_IN_SECONDS;       // 28-day rolling window, refreshed daily upstream
    const TTL_PAGESPEED = DAY_IN_SECONDS;       // server caches lab runs for 24h too

    /** @var bool Per-request guard so the CREATE check runs once. */
    private static $ensured = false;

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE_SUFFIX;
    }

    /**
     * Create the table (dbDelta; idempotent). Called on activation and lazily
     * before the first read/write so upgraded installs get it without an ALTER.
     */
    public static function create_table() {
        global $wpdb;
        $table           = self::table();
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            lookup_type varchar(32) NOT NULL,
            cache_key varchar(64) NOT NULL,
            subject varchar(255) NOT NULL DEFAULT '',
            market varchar(8) NOT NULL DEFAULT '',
            dataset_version varchar(32) NOT NULL DEFAULT '',
            payload longtext NOT NULL,
            fetched_at datetime NOT NULL,
            expires_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY type_key (lookup_type, cache_key),
            KEY expires_at (expires_at),
            KEY type_market (lookup_type, market)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
        self::$ensured = true;
    }

    private static function ensure_table() {
        if ( self::$ensured ) {
            return;
        }
        if ( class_exists( 'Digispot_Database_Helper' ) && Digispot_Database_Helper::table_exists( self::table() ) ) {
            self::$ensured = true;
            return;
        }
        self::create_table();
    }

    /** Stable key for a set of request parameters. */
    public static function key( ...$parts ) {
        return md5( implode( '|', array_map( 'strval', $parts ) ) );
    }

    /**
     * Cached payload for (type, key) or null when absent/expired.
     * Adds 'cached' => true and 'fetched_at' to array payloads.
     */
    public static function get( $type, $key ) {
        self::ensure_table();
        // Digispot_Database_Helper substitutes the validated table for %i itself (WP 6.0-safe;
        // core's own %i placeholder needs 6.2) and binds the values via $wpdb->prepare().
        $row = Digispot_Database_Helper::safe_get_row(
            'SELECT payload, fetched_at, dataset_version FROM %i WHERE lookup_type = %s AND cache_key = %s AND expires_at > %s',
            self::table(),
            array( $type, $key, current_time( 'mysql', true ) ),
            ARRAY_A
        );
        if ( ! $row || is_wp_error( $row ) ) {
            return null;
        }
        $payload = json_decode( (string) $row['payload'], true );
        if ( ! is_array( $payload ) ) {
            return null;
        }
        $payload['cached'] = true;
        // Same ISO 8601 shape as a fresh answer (gmdate('c')), so `new Date()` parses it everywhere.
        $payload['fetched_at'] = gmdate( 'c', (int) strtotime( $row['fetched_at'] . ' UTC' ) );
        return $payload;
    }

    /**
     * Cached payloads for many keys of one type in one query (read only; misses and expired
     * rows are left out). Keyed by cache key.
     *
     * @param string   $type Lookup type.
     * @param string[] $keys Cache keys.
     * @return array<string, array>
     */
    public static function get_many( $type, array $keys ) {
        $keys = array_values( array_unique( array_filter( array_map( 'strval', $keys ) ) ) );
        if ( empty( $keys ) ) {
            return array();
        }
        self::ensure_table();
        $out = array();
        foreach ( array_chunk( $keys, 200 ) as $chunk ) {
            $rows = Digispot_Database_Helper::safe_get_results(
                'SELECT cache_key, payload FROM %i WHERE lookup_type = %s AND expires_at > %s AND cache_key IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')',
                self::table(),
                array_merge( array( $type, current_time( 'mysql', true ) ), $chunk ),
                ARRAY_A
            );
            if ( ! is_array( $rows ) ) {
                continue;
            }
            foreach ( $rows as $row ) {
                $payload = json_decode( (string) $row['payload'], true );
                if ( is_array( $payload ) ) {
                    $out[ (string) $row['cache_key'] ] = $payload;
                }
            }
        }
        return $out;
    }

    /**
     * Store a payload for (type, key). $meta: 'subject' (human-readable input),
     * 'market', 'dataset_version'.
     */
    public static function set( $type, $key, array $payload, $ttl, array $meta = array() ) {
        global $wpdb;
        self::ensure_table();
        unset( $payload['cached'], $payload['fetched_at'] );
        $now = time();
        $wpdb->replace(
            self::table(),
            array(
                'lookup_type'     => $type,
                'cache_key'       => $key,
                'subject'         => mb_substr( (string) ( $meta['subject'] ?? '' ), 0, 255 ),
                'market'          => (string) ( $meta['market'] ?? '' ),
                'dataset_version' => (string) ( $meta['dataset_version'] ?? '' ),
                'payload'         => wp_json_encode( $payload ),
                'fetched_at'      => gmdate( 'Y-m-d H:i:s', $now ),
                'expires_at'      => gmdate( 'Y-m-d H:i:s', $now + max( 60, (int) $ttl ) ),
            ),
            array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
        );
    }

    /** Drop one cached entry (an add-on after a live refresh of the same data). */
    public static function delete( $type, $key ) {
        self::ensure_table();
        $n = Digispot_Database_Helper::safe_query(
            'DELETE FROM %i WHERE lookup_type = %s AND cache_key = %s',
            self::table(),
            array( $type, $key )
        );
        return is_wp_error( $n ) ? 0 : (int) $n;
    }

    /** Drop every row of a type (optionally one market) whose dataset version is not $version. */
    public static function invalidate_stale_version( $type, $market, $version ) {
        self::ensure_table();
        $n = Digispot_Database_Helper::safe_query(
            'DELETE FROM %i WHERE lookup_type = %s AND market = %s AND dataset_version <> %s',
            self::table(),
            array( $type, $market, $version )
        );
        return is_wp_error( $n ) ? 0 : (int) $n;
    }

    /** Remove expired rows. Wired into Digispot_Database_Manager::cleanup_caches(). */
    public static function purge_expired() {
        if ( ! class_exists( 'Digispot_Database_Helper' ) || ! Digispot_Database_Helper::table_exists( self::table() ) ) {
            return 0;
        }
        $n = Digispot_Database_Helper::safe_query(
            'DELETE FROM %i WHERE expires_at < %s',
            self::table(),
            array( current_time( 'mysql', true ) )
        );
        return is_wp_error( $n ) ? 0 : (int) $n;
    }

    /** Row counts per type — for the Cloud settings page. */
    public static function stats() {
        if ( ! class_exists( 'Digispot_Database_Helper' ) || ! Digispot_Database_Helper::table_exists( self::table() ) ) {
            return array();
        }
        $rows = Digispot_Database_Helper::safe_get_results(
            'SELECT lookup_type, COUNT(*) AS n FROM %i WHERE expires_at > %s GROUP BY lookup_type',
            self::table(),
            array( current_time( 'mysql', true ) ),
            ARRAY_A
        );
        $out = array();
        if ( is_wp_error( $rows ) ) {
            return $out;
        }
        foreach ( (array) $rows as $r ) {
            $out[ $r['lookup_type'] ] = (int) $r['n'];
        }
        return $out;
    }
}
