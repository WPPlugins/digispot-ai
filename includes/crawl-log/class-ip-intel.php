<?php
/**
 * IP Intel — "where did this crawler request really come from?"
 *
 * Resolves a crawler IP into an origin record an SEO can act on, from open data
 * only (no API key, no licence, nothing shipped in the plugin):
 *
 *   1. Published crawler ranges (local, no network): is the IP inside one of the
 *      vendor lists in digispot_ip_range_sources()? → "Googlebot range", "GPTBot
 *      range"… Read from the option Digispot_Crawl_Cron::refresh_ranges() fills.
 *   2. Network owner via Team Cymru's public IP-to-ASN DNS service
 *      (origin.asn.cymru.com / origin6 + AS<n>.asn.cymru.com TXT records): ASN,
 *      announced prefix, registry country and AS name. Free, keyless, built on
 *      the RIR allocation data. Falls back to RDAP (the IETF-standard registry
 *      protocol, via the rdap.org bootstrap) when the host has no DNS TXT support.
 *   3. Reverse DNS, forward-confirmed (cron / explicit lookups only).
 *
 * The ASN is then classed: published crawler range → `crawler`; a well-known
 * cloud/hosting network (digispot_hosting_asns()) → `cloud`; anything else →
 * `isp`. "Claims Googlebot, comes from AS14061 DigitalOcean" is the finding.
 *
 * Same contract as the rest of the module: NEVER on the visitor request path.
 * Rows resolve in the every-minute cron (resolve_pending) or on an explicit
 * admin lookup; reads (annotate) only touch the cache table. Only crawler IPs
 * are resolved — human visitor IPs never reach the crawl tables.
 *
 * Cache: wp_digispot_ip_intel, one row per IP, re-resolved after CACHE_DAYS and
 * hard-capped at MAX_ROWS.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Ip_Intel {

    /** Resolved rows older than this are dropped, so a seen-again IP re-resolves. */
    const CACHE_DAYS = 14;
    /** Hard cap on cached IPs. */
    const MAX_ROWS = 20000;
    /** IPs resolved per cron tick. */
    const BATCH = 25;
    /** Wall-clock budget per cron tick, seconds (DNS can stall). */
    const TICK_BUDGET = 10;

    /** @var string */
    private $table;

    public function __construct() {
        global $wpdb;
        $this->table = $wpdb->prefix . 'digispot_ip_intel';
    }

    public function table() {
        return $this->table;
    }

    // ---- Public API --------------------------------------------------------

    /**
     * Origin for one IP: cached row, or resolve now and cache it.
     *
     * @param string $ip      IPv4/IPv6 address.
     * @param bool   $refresh Ignore the cache.
     * @return array|null Origin record, or null for an invalid IP.
     */
    public function lookup( $ip, $refresh = false ) {
        $ip = $this->valid( $ip );
        if ( '' === $ip ) {
            return null;
        }
        if ( ! $refresh ) {
            $rows = $this->get_many( array( $ip ) );
            if ( isset( $rows[ $ip ] ) ) {
                return $rows[ $ip ];
            }
        }
        $row = $this->resolve( $ip, true );
        $this->save( $row );
        return $this->present( $row );
    }

    /**
     * Cron: resolve crawler IPs seen in the events/hot tables that have no
     * cached origin yet. Bounded by BATCH and TICK_BUDGET.
     *
     * @return int IPs resolved.
     */
    public function resolve_pending( $limit = self::BATCH ) {
        global $wpdb;
        $events = $wpdb->prefix . 'digispot_crawl_events';
        $hot    = $wpdb->prefix . 'digispot_crawl_hot';
        $limit  = max( 1, (int) $limit );

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are built from $wpdb->prefix; values bound via prepare().
        $ips = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT ip FROM (
                    SELECT DISTINCT e.ip FROM {$events} e LEFT JOIN {$this->table} i ON i.ip = e.ip
                    WHERE i.ip IS NULL AND e.ip IS NOT NULL AND e.ip <> ''
                    UNION
                    SELECT DISTINCT h.ip FROM {$hot} h LEFT JOIN {$this->table} i ON i.ip = h.ip
                    WHERE i.ip IS NULL AND h.ip IS NOT NULL AND h.ip <> ''
                 ) todo LIMIT %d",
                $limit
            )
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        $start = microtime( true );
        $done  = 0;
        foreach ( (array) $ips as $ip ) {
            if ( microtime( true ) - $start > self::TICK_BUDGET ) {
                break;
            }
            if ( '' === $this->valid( $ip ) ) {
                continue;
            }
            $this->save( $this->resolve( $ip, true ) );
            ++$done;
        }
        return $done;
    }

    /**
     * Attach `origin` (or null while unresolved) to each item, from the cache
     * only — no network, safe inside any REST read.
     *
     * @param array  $items Rows carrying an IP.
     * @param string $key   Field holding the IP.
     * @return array
     */
    public function annotate( array $items, $key = 'ip' ) {
        $ips = array();
        foreach ( $items as $it ) {
            if ( ! empty( $it[ $key ] ) ) {
                $ips[] = (string) $it[ $key ];
            }
        }
        $map = $this->get_many( $ips );
        foreach ( $items as &$it ) {
            $ip           = isset( $it[ $key ] ) ? (string) $it[ $key ] : '';
            $it['origin'] = isset( $map[ $ip ] ) ? $map[ $ip ] : null;
        }
        unset( $it );
        return $items;
    }

    /**
     * Cached origins for a set of IPs.
     *
     * @param string[] $ips
     * @return array<string, array> keyed by IP.
     */
    public function get_many( array $ips ) {
        global $wpdb;
        $ips = array_values( array_unique( array_filter( array_map( 'strval', $ips ) ) ) );
        if ( empty( $ips ) ) {
            return array();
        }
        $ph = implode( ',', array_fill( 0, count( $ips ), '%s' ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name from $wpdb->prefix; the placeholder list is built from a count, values bound via prepare().
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->table} WHERE ip IN ({$ph})", $ips ), ARRAY_A ) ?: array();
        $out  = array();
        foreach ( $rows as $r ) {
            $out[ $r['ip'] ] = $this->present( $r );
        }
        return $out;
    }

    /**
     * Which published crawler list contains this IP? Local, no network.
     *
     * @return array{id:string,label:string,operator:string,set:string}|null
     */
    public function match_published( $ip ) {
        $ranges  = get_option( Digispot_Crawl_Verifier::OPT_RANGES, array() );
        $lists   = isset( $ranges['lists'] ) && is_array( $ranges['lists'] ) ? $ranges['lists'] : array();
        $sources = digispot_ip_range_sources();
        foreach ( $lists as $id => $cidrs ) {
            if ( ! isset( $sources[ $id ] ) || ! is_array( $cidrs ) ) {
                continue;
            }
            foreach ( $cidrs as $cidr ) {
                if ( Digispot_Client_Ip::in_cidr( $ip, (string) $cidr ) ) {
                    return array(
                        'id'       => $id,
                        'label'    => $sources[ $id ]['label'],
                        'operator' => $sources[ $id ]['operator'],
                        'set'      => $sources[ $id ]['set'],
                    );
                }
            }
        }
        return null;
    }

    /** Drop stale rows and enforce the cap. Called from daily maintenance. */
    public function prune() {
        global $wpdb;
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - ( self::CACHE_DAYS * DAY_IN_SECONDS ) );
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from $wpdb->prefix; values bound via prepare().
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$this->table} WHERE resolved_at < %s", $cutoff ) );
        $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table}" );
        if ( $count > self::MAX_ROWS ) {
            $wpdb->query( $wpdb->prepare( "DELETE FROM {$this->table} ORDER BY resolved_at ASC LIMIT %d", $count - self::MAX_ROWS ) );
        }
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    // ---- Resolution --------------------------------------------------------

    /**
     * Resolve one IP into a storable row. Slow (DNS/HTTP) — cron or explicit
     * admin lookups only.
     *
     * @param string $ip
     * @param bool   $with_rdns Also run the reverse + forward DNS check.
     * @return array Row matching the table columns.
     */
    public function resolve( $ip, $with_rdns = true ) {
        $row = array(
            'ip'           => $ip,
            'asn'          => null,
            'as_name'      => '',
            'country'      => '',
            'network'      => '',
            'rdns'         => '',
            'range_id'     => '',
            'network_type' => 'unknown',
            'source'       => 'none',
            'resolved_at'  => current_time( 'mysql', true ),
        );

        // Private / reserved space (proxies, local tests) has no public owner.
        if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
            $row['network_type'] = 'private';
            return $row;
        }

        $published = $this->match_published( $ip );
        if ( $published ) {
            $row['range_id'] = $published['id'];
        }

        $origin = $this->cymru_origin( $ip );
        if ( $origin ) {
            $row['source'] = 'dns';
        } else {
            $origin = $this->rdap( $ip );
            if ( $origin ) {
                $row['source'] = 'rdap';
            }
        }
        if ( $origin ) {
            $row['asn']     = $origin['asn'];
            $row['network'] = substr( (string) $origin['network'], 0, 49 );
            $row['country'] = strtoupper( substr( (string) $origin['country'], 0, 2 ) );
            $row['as_name'] = substr( (string) ( $origin['as_name'] ?? '' ), 0, 120 );
            if ( '' === $row['as_name'] && $row['asn'] ) {
                $row['as_name'] = substr( $this->cymru_as_name( (int) $row['asn'] ), 0, 120 );
            }
        }

        if ( $with_rdns ) {
            $row['rdns'] = substr( $this->confirmed_rdns( $ip ), 0, 255 );
        }

        $hosting = digispot_hosting_asns();
        if ( $published ) {
            $row['network_type'] = 'crawler';
        } elseif ( $row['asn'] && isset( $hosting[ (int) $row['asn'] ] ) ) {
            $row['network_type'] = 'cloud';
        } elseif ( $row['asn'] ) {
            $row['network_type'] = 'isp';
        }

        return $row;
    }

    /**
     * Team Cymru IP→ASN over DNS. TXT answer:
     *   "15169 | 66.249.64.0/19 | US | arin | 2004-03-05"
     *
     * @return array{asn:int,network:string,country:string}|null
     */
    private function cymru_origin( $ip ) {
        if ( ! function_exists( 'dns_get_record' ) ) {
            return null;
        }
        $bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        if ( false === $bin ) {
            return null;
        }
        if ( 4 === strlen( $bin ) ) {
            $name = implode( '.', array_reverse( explode( '.', $ip ) ) ) . '.origin.asn.cymru.com';
        } else {
            $name = implode( '.', array_reverse( str_split( bin2hex( $bin ) ) ) ) . '.origin6.asn.cymru.com';
        }
        $txt = $this->txt( $name );
        if ( '' === $txt ) {
            return null;
        }
        $parts = array_map( 'trim', explode( '|', $txt ) );
        if ( count( $parts ) < 3 ) {
            return null;
        }
        // Multi-origin prefixes list several ASNs space-separated; the first is fine.
        $asn = (int) strtok( $parts[0], ' ' );
        if ( $asn <= 0 ) {
            return null;
        }
        return array(
            'asn'     => $asn,
            'network' => $parts[1],
            'country' => $parts[2],
        );
    }

    /**
     * AS name from Team Cymru: "15169 | US | arin | 2000-03-30 | GOOGLE - Google LLC, US".
     * Cached per ASN (names change rarely, and many IPs share one ASN).
     */
    private function cymru_as_name( $asn ) {
        $key    = 'digispot_asn_' . (int) $asn;
        $cached = get_transient( $key );
        if ( false !== $cached ) {
            return (string) $cached;
        }
        $txt   = $this->txt( 'AS' . (int) $asn . '.asn.cymru.com' );
        $parts = array_map( 'trim', explode( '|', $txt ) );
        $name  = isset( $parts[4] ) ? $parts[4] : '';
        set_transient( $key, $name, 30 * DAY_IN_SECONDS );
        return $name;
    }

    /** First TXT string for a name, or ''. */
    private function txt( $name ) {
        $recs = @dns_get_record( $name, DNS_TXT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        if ( ! is_array( $recs ) ) {
            return '';
        }
        foreach ( $recs as $r ) {
            if ( ! empty( $r['txt'] ) ) {
                return (string) $r['txt'];
            }
        }
        return '';
    }

    /**
     * RDAP fallback (IETF RFC 9083) through the rdap.org bootstrap redirector.
     * Gives the registered network, country and holder name; ASN only where the
     * registry includes it (ARIN's originautnums extension).
     *
     * @return array{asn:int|null,network:string,country:string,as_name:string}|null
     */
    private function rdap( $ip ) {
        $resp = wp_remote_get(
            'https://rdap.org/ip/' . rawurlencode( $ip ),
            array(
                'timeout'     => 8,
                'redirection' => 3,
                'headers'     => array( 'Accept' => 'application/rdap+json' ),
            )
        );
        if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
            return null;
        }
        $d = json_decode( wp_remote_retrieve_body( $resp ), true );
        if ( ! is_array( $d ) ) {
            return null;
        }
        $network = '';
        if ( ! empty( $d['cidr0_cidrs'][0] ) ) {
            $c       = $d['cidr0_cidrs'][0];
            $prefix  = $c['v4prefix'] ?? ( $c['v6prefix'] ?? '' );
            $network = '' !== $prefix ? $prefix . '/' . (int) ( $c['length'] ?? 0 ) : '';
        } elseif ( ! empty( $d['startAddress'] ) ) {
            $network = $d['startAddress'] . ' - ' . ( $d['endAddress'] ?? '' );
        }
        $asn = null;
        if ( ! empty( $d['arin_originas0_originautnums'][0] ) ) {
            $asn = (int) $d['arin_originas0_originautnums'][0];
        }
        return array(
            'asn'     => $asn,
            'network' => $network,
            'country' => (string) ( $d['country'] ?? '' ),
            'as_name' => (string) ( $d['name'] ?? '' ),
        );
    }

    /** Reverse DNS that forward-resolves back to the same IP, else ''. */
    private function confirmed_rdns( $ip ) {
        $host = @gethostbyaddr( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        if ( ! $host || $host === $ip ) {
            return '';
        }
        $host = strtolower( rtrim( $host, '.' ) );
        if ( false !== strpos( $ip, ':' ) ) {
            $recs = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            foreach ( (array) $recs as $r ) {
                if ( ! empty( $r['ipv6'] ) && inet_pton( $r['ipv6'] ) === inet_pton( $ip ) ) {
                    return $host;
                }
            }
            return '';
        }
        $forward = @gethostbynamel( $host ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        return is_array( $forward ) && in_array( $ip, $forward, true ) ? $host : '';
    }

    // ---- Storage -----------------------------------------------------------

    private function save( array $row ) {
        global $wpdb;
        // A null asn is written as SQL NULL by wpdb.
        $wpdb->replace( $this->table, $row, array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ) );
    }

    /**
     * Row → API shape. Adds the human bits the UI needs: owning organisation,
     * hosting provider name and the published list the IP sits in.
     */
    private function present( array $r ) {
        $sources = digispot_ip_range_sources();
        $hosting = digispot_hosting_asns();
        $asn     = isset( $r['asn'] ) && '' !== (string) $r['asn'] ? (int) $r['asn'] : null;
        $range   = null;
        if ( ! empty( $r['range_id'] ) && isset( $sources[ $r['range_id'] ] ) ) {
            $src   = $sources[ $r['range_id'] ];
            $range = array(
                'id'       => $r['range_id'],
                'label'    => $src['label'],
                'operator' => $src['operator'],
            );
        }
        return array(
            'ip'              => $r['ip'],
            'asn'             => $asn,
            'as_name'         => (string) $r['as_name'],
            'org'             => self::org_from_as_name( (string) $r['as_name'] ),
            'country'         => (string) $r['country'],
            'network'         => (string) $r['network'],
            'rdns'            => (string) $r['rdns'],
            'published_range' => $range,
            'network_type'    => (string) $r['network_type'],
            'hosting'         => $asn && isset( $hosting[ $asn ] ) ? $hosting[ $asn ] : null,
            'source'          => (string) $r['source'],
            'resolved_at'     => (string) $r['resolved_at'],
        );
    }

    /** "GOOGLE - Google LLC, US" → "Google LLC". */
    public static function org_from_as_name( $name ) {
        $name = trim( (string) $name );
        $pos  = strpos( $name, ' - ' );
        if ( false !== $pos ) {
            $name = substr( $name, $pos + 3 );
        }
        return trim( preg_replace( '/,\s*[A-Z]{2}$/', '', $name ) );
    }

    private function valid( $ip ) {
        $ip = trim( (string) $ip );
        return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
    }

    /**
     * Create the cache table. dbDelta-safe; no ALTER (project policy).
     */
    public function create_table() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$this->table} (
            ip VARCHAR(45) NOT NULL,
            asn INT UNSIGNED NULL,
            as_name VARCHAR(120) NOT NULL DEFAULT '',
            country CHAR(2) NOT NULL DEFAULT '',
            network VARCHAR(49) NOT NULL DEFAULT '',
            rdns VARCHAR(255) NOT NULL DEFAULT '',
            range_id VARCHAR(40) NOT NULL DEFAULT '',
            network_type VARCHAR(12) NOT NULL DEFAULT 'unknown',
            source VARCHAR(8) NOT NULL DEFAULT 'none',
            resolved_at DATETIME NOT NULL,
            PRIMARY KEY  (ip),
            KEY asn (asn),
            KEY resolved_at (resolved_at)
        ) {$charset_collate};";

        dbDelta( $sql );
    }
}
