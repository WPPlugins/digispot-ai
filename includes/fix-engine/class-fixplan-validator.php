<?php
/**
 * FixPlan validator.
 *
 * Validates a raw decoded FixPlan payload against structure, expiry, site
 * identity, HMAC signature, and the operation whitelist. Validation is atomic:
 * if ANY fix is invalid, the WHOLE plan is rejected.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

require_once __DIR__ . '/operations.php';

class Digispot_FixPlan_Validator {

    const PROTOCOL_VERSION = 1;

    /**
     * @return true|WP_Error
     */
    public static function validate( array $payload ) {
        // Protocol version.
        $version = isset( $payload['protocol_version'] ) ? (int) $payload['protocol_version'] : 0;
        if ( $version !== self::PROTOCOL_VERSION ) {
            return new WP_Error( 'bad_protocol', 'Unsupported FixPlan protocol version.' );
        }

        // Required top-level fields.
        foreach ( array( 'fix_plan_id', 'site_id', 'issued_at', 'expires_at', 'signature', 'fixes' ) as $field ) {
            if ( ! isset( $payload[ $field ] ) ) {
                return new WP_Error( 'missing_field', "Missing FixPlan field: {$field}" );
            }
        }
        if ( ! is_array( $payload['fixes'] ) ) {
            return new WP_Error( 'bad_fixes', 'fixes must be an array.' );
        }

        // Expiry.
        $expires = strtotime( $payload['expires_at'] );
        if ( false === $expires || $expires < time() ) {
            return new WP_Error( 'expired', 'FixPlan has expired.' );
        }

        // Site identity. Fail closed: the old guard was `if ( $site_id && ... )`
        // against an option that was never provisioned outside tests, so in
        // production get_option() returned '' and the whole check was skipped —
        // a plan minted for a different install validated here. ensure_site_id()
        // provisions on first use so there is always something to compare.
        $site_id = self::ensure_site_id();
        if ( ! hash_equals( $site_id, (string) $payload['site_id'] ) ) {
            return new WP_Error( 'site_mismatch', 'FixPlan site_id does not match this site.' );
        }

        // Signature.
        $sig_check = self::verify_signature( $payload );
        if ( is_wp_error( $sig_check ) ) {
            return $sig_check;
        }

        // Per-fix validation.
        $ops = digispot_fix_operations();
        foreach ( $payload['fixes'] as $i => $fix ) {
            $err = self::validate_fix( $fix, $ops, $i );
            if ( is_wp_error( $err ) ) {
                return $err;
            }
        }

        return true;
    }

    /**
     * @return true|WP_Error
     */
    private static function validate_fix( $fix, array $ops, int $i ) {
        if ( ! is_array( $fix ) ) {
            return new WP_Error( 'bad_fix', "Fix #{$i} is not an object." );
        }
        foreach ( array( 'fix_id', 'operation', 'params', 'risk' ) as $field ) {
            if ( ! isset( $fix[ $field ] ) ) {
                return new WP_Error( 'fix_missing_field', "Fix #{$i} missing: {$field}" );
            }
        }

        $op = $fix['operation'];
        if ( ! isset( $ops[ $op ] ) ) {
            return new WP_Error( 'unknown_operation', "Fix #{$i} uses non-whitelisted operation: {$op}" );
        }

        // Risk must be valid and >= the operation's risk floor.
        if ( ! in_array( $fix['risk'], array( 'low', 'medium', 'high' ), true ) ) {
            return new WP_Error( 'bad_risk', "Fix #{$i} has invalid risk." );
        }
        if ( digispot_fix_risk_rank( $fix['risk'] ) < digispot_fix_risk_rank( $ops[ $op ]['risk_floor'] ) ) {
            return new WP_Error( 'risk_below_floor', "Fix #{$i} risk below operation floor." );
        }

        // Required params present.
        $params = is_array( $fix['params'] ) ? $fix['params'] : array();
        foreach ( $ops[ $op ]['required_params'] as $req ) {
            if ( ! array_key_exists( $req, $params ) ) {
                return new WP_Error( 'missing_param', "Fix #{$i} ({$op}) missing param: {$req}" );
            }
        }

        // meta_key must be a digispot key.
        if ( isset( $params['meta_key'] ) && ! preg_match( '/^_digispot_[a-z_]+$/', (string) $params['meta_key'] ) ) {
            return new WP_Error( 'bad_meta_key', "Fix #{$i} meta_key not permitted: {$params['meta_key']}" );
        }

        return true;
    }

    /**
     * Recompute and compare the HMAC-SHA256 signature.
     *
     * @return true|WP_Error
     */
    private static function verify_signature( array $payload ) {
        $key = self::signing_key();
        if ( '' === $key ) {
            return new WP_Error( 'no_signing_key', 'No FixPlan signing key configured.' );
        }

        $provided  = (string) $payload['signature'];
        $canonical = self::canonical_payload( $payload );
        $expected  = base64_encode( hash_hmac( 'sha256', $canonical, $key, true ) );

        if ( ! hash_equals( $expected, $provided ) ) {
            return new WP_Error( 'bad_signature', 'FixPlan signature verification failed.' );
        }
        return true;
    }

    /**
     * Canonical JSON for signing: drop `signature`, sort keys recursively,
     * encode with unescaped slashes/unicode. MUST match the Cloud side.
     */
    public static function canonical_payload( array $payload ): string {
        unset( $payload['signature'] );
        $sorted = self::ksort_recursive( $payload );
        return wp_json_encode( $sorted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    }

    private static function ksort_recursive( $data ) {
        if ( is_array( $data ) ) {
            // Only sort associative arrays; preserve list order.
            $is_list = array_keys( $data ) === range( 0, count( $data ) - 1 );
            $data    = array_map( array( __CLASS__, 'ksort_recursive' ), $data );
            if ( ! $is_list ) {
                ksort( $data );
            }
        }
        return $data;
    }

    /**
     * This install's stable site identity, provisioned on first use.
     *
     * A FixPlan is bound to the site it was minted for. Two properties matter:
     *
     *  - The identity is an opaque UUID, NOT the domain. A WordPress install
     *    does not reliably know its own public URL (reverse proxies, staging
     *    hostnames, http→https and domain migrations all change it), so keying
     *    identity on the domain would invalidate every plan on an HTTPS switch.
     *
     *  - The host is still recorded as a CLONE TRIPWIRE. A staging copy or a
     *    migrated DB inherits both this option and digispot_fix_signing_key,
     *    which would make two distinct sites cryptographically indistinguishable
     *    to the fix engine. When home_url()'s host no longer matches the one the
     *    id was issued under, the id is re-minted so a plan minted on production
     *    cannot be applied on its staging clone.
     *
     * Host comes from home_url() (WordPress' configured URL), never from
     * $_SERVER — request headers are absent under WP-CLI/cron and are
     * attacker-controlled.
     *
     * Note: a genuine domain migration re-mints the id, which correctly
     * invalidates in-flight plans issued for the old site. Consumers minting
     * plans remotely must re-read the id after a domain change.
     */
    public static function ensure_site_id(): string {
        $stored = get_option( 'digispot_site_id', '' );
        $host   = self::site_host();

        // Legacy installs (and the older self-tests) stored a bare string with
        // no host. Keep the id — re-minting would needlessly break live plans —
        // and upgrade it in place to the {id, host} shape.
        if ( is_string( $stored ) && '' !== $stored ) {
            $stored = array( 'id' => $stored, 'host' => '' );
        }

        $needs_mint = ! is_array( $stored )
            || empty( $stored['id'] )
            || ( '' !== ( $stored['host'] ?? '' ) && $stored['host'] !== $host );

        if ( $needs_mint ) {
            $stored = array( 'id' => 'site_' . wp_generate_uuid4(), 'host' => $host );
            update_option( 'digispot_site_id', $stored, false );
        } elseif ( ( $stored['host'] ?? '' ) !== $host ) {
            // Same id, first time we are recording a host for it (legacy upgrade).
            $stored['host'] = $host;
            update_option( 'digispot_site_id', $stored, false );
        }

        return (string) $stored['id'];
    }

    /**
     * The clone-tripwire host: home_url()'s host, lowercased with a leading
     * `www.` stripped — matching how the canonical checker normalizes hosts.
     *
     * The `www.` strip matters because the tripwire must fire on a genuine
     * clone, not on a cosmetic setting change. Flipping Settings → General
     * between `example.com` and `www.example.com` is the same site, and
     * without this it re-minted the id and invalidated every in-flight plan.
     * wp_parse_url() already drops the port, so `:8000` → `:8080` is likewise
     * not a re-mint.
     */
    private static function site_host(): string {
        $host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
        return preg_replace( '/^www\./', '', $host );
    }

    private static function signing_key(): string {
        if ( defined( 'DIGISPOT_FIX_SIGNING_KEY' ) && DIGISPOT_FIX_SIGNING_KEY ) {
            return (string) DIGISPOT_FIX_SIGNING_KEY;
        }
        return (string) get_option( 'digispot_fix_signing_key', '' );
    }
}
