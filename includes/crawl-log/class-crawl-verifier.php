<?php
/**
 * Crawl Verifier — runs OFF the request path (cron only).
 *
 * Decides whether a logged crawler request genuinely came from the vendor it
 * claims, vs. a spoofed User-Agent. This is the module's core differentiator
 * over reading a raw access log.
 *
 * Three methods, picked by the dictionary `verify` hint:
 *   1. Range set (google, bing, openai_gptbot, applebot…): IP must sit inside the
 *      vendor's published CIDR lists (digispot_ip_range_sources()), cached locally
 *      and refreshed by cron (Digispot_Crawl_Cron). Cheap, no per-request network.
 *   2. `asn:<n>`: the IP must be announced by that network — for vendors such as
 *      Meta that document ASN verification instead of publishing ranges. The ASN
 *      comes from Digispot_Ip_Intel (cached).
 *   3. `dns`: reverse-DNS for bots without published ranges (Yandex): PTR lookup
 *      of the IP must resolve to the vendor's domain, then forward-confirm that
 *      hostname back to the same IP (Google's own recommended recipe).
 *
 * EXPENSIVE — DNS + range matching — so it NEVER runs during a visitor request.
 * It is invoked only by the cron worker, which batch-resolves rows still marked
 * `pending`. Per-IP verdicts are cached (transient) so the same crawler IP is
 * resolved at most once per cache window.
 *
 * Verdicts: verified_google | verified_bing | verified_ip | verified_asn |
 *           verified_dns | spoofed | claimed
 *   - verified_*  : ranges/ASN/DNS confirm the claimed vendor (google/bing keep
 *                   their own verdicts; every other published list is verified_ip)
 *   - spoofed     : claims a verifiable vendor but the IP does NOT confirm
 *   - claimed     : no verification method, or the evidence is not available yet
 *                   (ranges not fetched, ASN lookup failed) — never a false spoofed
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Crawl_Verifier {

    const OPT_RANGES = 'digispot_crawl_ip_ranges'; // { lists: { <source id>: [cidr...] }, fetched_at }
    const CACHE_TTL  = 21600; // 6h per-IP verdict cache

    /** Reverse-DNS host suffixes that confirm a given verify hint. */
    private $dns_suffixes = array(
        'googlebot'    => array( '.googlebot.com', '.google.com' ),
        'google'       => array( '.googlebot.com', '.google.com' ),
        'bing'         => array( '.search.msn.com' ),
        'yandexbot'    => array( '.yandex.ru', '.yandex.net', '.yandex.com' ),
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

        // Object cache, not transients: crawlers rotate through thousands of IPs,
        // and a transient per IP would fill wp_options on sites without Redis.
        // (The cron also reuses verdicts already stored on other hot rows.)
        $cache_key = md5( $verify . '|' . $bot_id . '|' . $ip );
        $cached    = wp_cache_get( $cache_key, 'digispot_crawl_verdict' );
        if ( false !== $cached ) {
            return $cached;
        }

        $verdict = $this->compute( $bot_id, $verify, $ip );
        wp_cache_set( $cache_key, $verdict, 'digispot_crawl_verdict', self::CACHE_TTL );
        return $verdict;
    }

    private function compute( $bot_id, $verify, $ip ) {
        if ( 'dns' === $verify ) {
            return $this->reverse_dns_confirms( $bot_id, $ip ) ? 'verified_dns' : 'spoofed';
        }
        if ( 0 === strpos( $verify, 'asn:' ) ) {
            $origin = ( new Digispot_Ip_Intel() )->lookup( $ip );
            if ( empty( $origin['asn'] ) ) {
                return 'claimed'; // owner lookup failed — can't confirm either way
            }
            return (int) substr( $verify, 4 ) === (int) $origin['asn'] ? 'verified_asn' : 'spoofed';
        }
        $res = $this->in_published_ranges( $verify, $ip );
        if ( 'unknown' === $res ) {
            return 'claimed'; // ranges not fetched yet (or unknown set) — don't falsely flag spoofed
        }
        if ( ! $res ) {
            return 'spoofed';
        }
        if ( 'google' === $verify || 'bing' === $verify ) {
            return 'verified_' . $verify;
        }
        return 'verified_ip';
    }

    /**
     * Is $ip inside one of the published CIDR lists of range set $set?
     *
     * @return bool|string true/false, or 'unknown' when no list of the set is cached.
     */
    public function in_published_ranges( $set, $ip ) {
        $ranges = get_option( self::OPT_RANGES, array() );
        $lists  = isset( $ranges['lists'] ) && is_array( $ranges['lists'] ) ? $ranges['lists'] : array();
        $known  = false;
        foreach ( digispot_ip_range_sources() as $id => $src ) {
            if ( $src['set'] !== $set || empty( $lists[ $id ] ) || ! is_array( $lists[ $id ] ) ) {
                continue;
            }
            $known = true;
            foreach ( $lists[ $id ] as $cidr ) {
                if ( $this->ip_in_cidr( $ip, $cidr ) ) {
                    return true;
                }
            }
        }
        // Ranges not fetched yet — cannot confirm. Treat as unverifiable
        // (claimed) rather than falsely flagging spoofed.
        return $known ? false : 'unknown';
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

        // Forward-confirm: one of the host's addresses must be the same IP. Every
        // A record counts (crawler hosts have several), and IPv6 needs AAAA —
        // gethostbyname() returns only the first IPv4, which flagged genuine
        // crawlers as spoofed.
        if ( false !== strpos( $ip, ':' ) ) {
            if ( ! function_exists( 'dns_get_record' ) ) {
                return false;
            }
            $want = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            foreach ( (array) @dns_get_record( $host, DNS_AAAA ) as $rec ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                if ( false !== $want && ! empty( $rec['ipv6'] ) && @inet_pton( $rec['ipv6'] ) === $want ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                    return true;
                }
            }
            return false;
        }
        $forward = @gethostbynamel( $host ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        return is_array( $forward ) && in_array( $ip, $forward, true );
    }

    /**
     * IPv4/IPv6 CIDR membership test.
     */
    public function ip_in_cidr( $ip, $cidr ) {
        return Digispot_Client_Ip::in_cidr( (string) $ip, (string) $cidr );
    }
}
