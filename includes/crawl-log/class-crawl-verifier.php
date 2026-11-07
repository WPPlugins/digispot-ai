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
 *   3. `dns`: reverse-DNS for bots without published ranges (Yandex, Baidu,
 *      Amazonbot): PTR lookup of the IP must resolve to the vendor's domain,
 *      then forward-confirm that hostname back to the same IP (Google's own
 *      recommended recipe). Google, Bing and Apple also fall back to it while
 *      their list is not fetched yet.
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

    /**
     * Reverse-DNS host suffixes that confirm a crawler, keyed by bot id (bots
     * verified by DNS only) or by range set (the fallback while that set's
     * list is not fetched yet).
     */
    private $dns_suffixes = array(
        'yandexbot'   => array( '.yandex.ru', '.yandex.net', '.yandex.com' ),
        'baiduspider' => array( '.baidu.com', '.baidu.jp' ),
        'amazonbot'   => array( '.crawl.amazonbot.amazon' ),
        'google'      => array( '.googlebot.com', '.google.com' ),
        'bing'        => array( '.search.msn.com' ),
        'applebot'    => array( '.applebot.apple.com' ),
    );

    /**
     * Verify a single (bot_id, verify-hint, ip). Cached per (verify-key, ip).
     *
     * @param string $bot_id        dictionary id (used to pick DNS suffix set)
     * @param string $verify        hint from the dictionary: a range set, asn:<n>, dns or none
     * @param string $ip            client IP
     * @param bool   $allow_network DNS / owner lookups allowed. False on the request
     *                              path (fake-crawler blocking) and in the local-only
     *                              pass: only the cached lists are read there.
     * @return string verdict
     */
    public function verify( $bot_id, $verify, $ip, $allow_network = true ) {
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

        $verdict = $this->compute( $bot_id, $verify, $ip, $allow_network );
        // "claimed" means the evidence was missing (list not fetched, lookup
        // failed): not cached, so the next check can still decide.
        if ( 'claimed' !== $verdict ) {
            wp_cache_set( $cache_key, $verdict, 'digispot_crawl_verdict', self::CACHE_TTL );
        }
        return $verdict;
    }

    private function compute( $bot_id, $verify, $ip, $allow_network ) {
        if ( 'dns' === $verify ) {
            if ( ! $allow_network ) {
                return 'claimed';
            }
            return $this->reverse_dns_confirms( $bot_id, $ip ) ? 'verified_dns' : 'spoofed';
        }
        if ( 0 === strpos( $verify, 'asn:' ) ) {
            if ( ! $allow_network ) {
                return 'claimed';
            }
            $origin = ( new Digispot_Ip_Intel() )->lookup( $ip );
            if ( empty( $origin['asn'] ) ) {
                return 'claimed'; // owner lookup failed — can't confirm either way
            }
            return (int) substr( $verify, 4 ) === (int) $origin['asn'] ? 'verified_asn' : 'spoofed';
        }
        $res = $this->in_published_ranges( $verify, $ip );
        if ( 'unknown' === $res ) {
            // List not fetched yet: the vendor's documented DNS check can still
            // confirm. A failed lookup stays "claimed", never a false spoofed.
            if ( $allow_network && isset( $this->dns_suffixes[ $verify ] ) && $this->reverse_dns_confirms( $verify, $ip ) ) {
                return 'verified_dns';
            }
            return 'claimed';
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
     *
     * @param string $key Bot id or range set naming the suffixes to accept.
     */
    public function reverse_dns_confirms( $key, $ip ) {
        $suffixes = isset( $this->dns_suffixes[ $key ] ) ? $this->dns_suffixes[ $key ] : array();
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
