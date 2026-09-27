<?php
/**
 * Crawl Verifier — runs OFF the request path (cron only).
 *
 * Decides whether a logged crawler request genuinely came from the vendor it
 * claims, vs. a spoofed User-Agent. This is the module's core differentiator
 * over reading a raw access log.
 *
 * Two methods, in order:
 *   1. IP-range match against the vendor's published CIDR ranges (Google, Bing),
 *      cached locally and refreshed by cron (Digispot_Crawl_Cron). Cheap, no
 *      per-request network.
 *   2. Reverse-DNS fallback for bots without published ranges (Apple, Yandex,
 *      DuckDuckGo): PTR lookup of the IP must resolve to the vendor's domain,
 *      then forward-confirm that hostname back to the same IP (Google's own
 *      recommended verification recipe).
 *
 * EXPENSIVE — DNS + range matching — so it NEVER runs during a visitor request.
 * It is invoked only by the cron worker, which batch-resolves rows still marked
 * `pending`. Per-IP verdicts are cached (transient) so the same crawler IP is
 * resolved at most once per cache window.
 *
 * Verdicts: verified_google | verified_bing | verified_dns | spoofed | claimed
 *   - verified_*  : IP/DNS confirms the claimed vendor
 *   - spoofed     : claims a verifiable vendor (Google/Bing/DNS) but IP/DNS does NOT confirm
 *   - claimed     : bot has no verification method (verify=none) — UA accepted as-is
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Crawl_Verifier {

    const OPT_RANGES = 'digispot_crawl_ip_ranges'; // { google: [cidr...], bing: [cidr...], fetched_at }
    const CACHE_TTL  = 21600; // 6h per-IP verdict cache

    /** Reverse-DNS host suffixes that confirm a given verify hint. */
    private $dns_suffixes = array(
        'googlebot'    => array( '.googlebot.com', '.google.com' ),
        'google'       => array( '.googlebot.com', '.google.com' ),
        'bing'         => array( '.search.msn.com' ),
        'applebot'     => array( '.applebot.apple.com' ),
        'yandexbot'    => array( '.yandex.ru', '.yandex.net', '.yandex.com' ),
        'duckduckbot'  => array( '.duckduckgo.com' ),
    );

    /**
     * Verify a single (bot_id, verify-hint, ip). Cached per (verify-key, ip).
     *
     * @param string $bot_id  dictionary id (used to pick DNS suffix set)
     * @param string $verify  hint from the dictionary: google|bing|dns|none
     * @param string $ip      client IP
     * @return string verdict
     */
    public function verify( $bot_id, $verify, $ip ) {
        if ( 'none' === $verify || '' === $ip ) {
            return 'claimed';
        }

        $cache_key = 'dgcrawl_' . md5( $verify . '|' . $bot_id . '|' . $ip );
        $cached    = get_transient( $cache_key );
        if ( false !== $cached ) {
            return $cached;
        }

        $verdict = $this->compute( $bot_id, $verify, $ip );
        set_transient( $cache_key, $verdict, self::CACHE_TTL );
        return $verdict;
    }

    private function compute( $bot_id, $verify, $ip ) {
        if ( 'google' === $verify || 'bing' === $verify ) {
            $res = $this->in_published_ranges( $verify, $ip );
            if ( 'unknown' === $res ) {
                return 'claimed'; // ranges not fetched yet — don't falsely flag spoofed
            }
            return $res ? ( 'google' === $verify ? 'verified_google' : 'verified_bing' ) : 'spoofed';
        }
        if ( 'dns' === $verify ) {
            return $this->reverse_dns_confirms( $bot_id, $ip ) ? 'verified_dns' : 'spoofed';
        }
        return 'claimed';
    }

    /**
     * Is $ip inside one of the vendor's published CIDR ranges?
     */
    public function in_published_ranges( $vendor, $ip ) {
        $ranges = get_option( self::OPT_RANGES, array() );
        if ( empty( $ranges[ $vendor ] ) || ! is_array( $ranges[ $vendor ] ) ) {
            // Ranges not fetched yet — cannot confirm. Treat as unverifiable
            // (claimed) rather than falsely flagging spoofed.
            return 'unknown';
        }
        foreach ( $ranges[ $vendor ] as $cidr ) {
            if ( $this->ip_in_cidr( $ip, $cidr ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Reverse + forward DNS confirmation (Google's recommended recipe).
     */
    public function reverse_dns_confirms( $bot_id, $ip ) {
        $suffixes = isset( $this->dns_suffixes[ $bot_id ] ) ? $this->dns_suffixes[ $bot_id ] : array();
        if ( empty( $suffixes ) ) {
            return false;
        }

        $host = @gethostbyaddr( $ip );
        if ( ! $host || $host === $ip ) {
            return false;
        }
        $host = strtolower( rtrim( $host, '.' ) );

        $suffix_ok = false;
        foreach ( $suffixes as $suffix ) {
            if ( substr( $host, -strlen( $suffix ) ) === $suffix ) {
                $suffix_ok = true;
                break;
            }
        }
        if ( ! $suffix_ok ) {
            return false;
        }

        // Forward-confirm: the host must resolve back to the same IP.
        $forward = @gethostbyname( $host );
        return $forward === $ip;
    }

    /**
     * IPv4/IPv6 CIDR membership test.
     */
    public function ip_in_cidr( $ip, $cidr ) {
        if ( false === strpos( $cidr, '/' ) ) {
            return $ip === $cidr;
        }
        list( $subnet, $bits ) = explode( '/', $cidr, 2 );
        $bits = (int) $bits;

        $ip_bin     = @inet_pton( $ip );
        $subnet_bin = @inet_pton( $subnet );
        if ( false === $ip_bin || false === $subnet_bin ) {
            return false;
        }
        if ( strlen( $ip_bin ) !== strlen( $subnet_bin ) ) {
            return false; // mismatched IPv4 vs IPv6
        }

        $bytes = intdiv( $bits, 8 );
        $rem   = $bits % 8;

        if ( $bytes > 0 && 0 !== substr_compare( $ip_bin, $subnet_bin, 0, $bytes ) ) {
            return false;
        }
        if ( 0 === $rem ) {
            return true;
        }
        $mask = ~( ( 1 << ( 8 - $rem ) ) - 1 ) & 0xFF;
        return ( ord( $ip_bin[ $bytes ] ) & $mask ) === ( ord( $subnet_bin[ $bytes ] ) & $mask );
    }
}
