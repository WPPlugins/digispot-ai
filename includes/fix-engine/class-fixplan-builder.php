<?php
/**
 * Local FixPlan builder + signer.
 *
 * Mints signed FixPlans on this install for the "Trust & Fix All" bulk mode.
 * Until now only Digispot Cloud was expected to produce signed plans, which
 * left the whole fix-engine (validator + executor + operation whitelist)
 * unreachable from the product. Locally-built plans go through the exact same
 * pipeline: HMAC-SHA256 signature over the canonical payload, validated by
 * Digispot_FixPlan_Validator before Digispot_Fix_Executor applies anything.
 *
 * The signing key is DIGISPOT_FIX_SIGNING_KEY when defined; otherwise a
 * per-install random key is generated once into the digispot_fix_signing_key
 * option (the same sources the validator already reads).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

require_once __DIR__ . '/class-fixplan-validator.php';

class Digispot_FixPlan_Builder {

    /** Plans built for immediate application only need a short validity. */
    const TTL_SECONDS = 600;

    /**
     * The signing key, creating a per-install random one on first use.
     */
    public static function ensure_signing_key(): string {
        if ( defined( 'DIGISPOT_FIX_SIGNING_KEY' ) && DIGISPOT_FIX_SIGNING_KEY ) {
            return (string) DIGISPOT_FIX_SIGNING_KEY;
        }
        $key = (string) get_option( 'digispot_fix_signing_key', '' );
        if ( '' === $key ) {
            $key = wp_generate_password( 64, true, true );
            update_option( 'digispot_fix_signing_key', $key, false );
        }
        return $key;
    }

    /**
     * Build and sign a FixPlan from prepared fix entries.
     *
     * @param array $fixes Whitelist-shaped fixes ({fix_id, operation, post_id, params, risk, ...}).
     * @return array Signed payload ready for Digispot_FixPlan::from_array().
     */
    public static function build_and_sign( array $fixes ): array {
        $payload = array(
            'protocol_version' => Digispot_FixPlan_Validator::PROTOCOL_VERSION,
            'fix_plan_id'      => 'local_' . wp_generate_uuid4(),
            // Provisioned + clone-checked by the validator, which is also what
            // verifies it — one code path, so a locally-minted plan can never
            // disagree with the check it must pass.
            'site_id'          => Digispot_FixPlan_Validator::ensure_site_id(),
            'issued_at'        => gmdate( 'c' ),
            'expires_at'       => gmdate( 'c', time() + self::TTL_SECONDS ),
            'fixes'            => array_values( $fixes ),
        );

        $canonical            = Digispot_FixPlan_Validator::canonical_payload( $payload );
        $payload['signature'] = base64_encode( hash_hmac( 'sha256', $canonical, self::ensure_signing_key(), true ) );

        return $payload;
    }

    /**
     * Map a UI field/value pair onto a whitelisted operation.
     *
     * @return array|null Fix entry, or null for unsupported fields.
     */
    public static function fix_for_field( int $post_id, string $field, string $value ) {
        $meta_fields = array(
            'meta_title'       => '_digispot_meta_title',
            'meta_description' => '_digispot_meta_description',
            'focus_keyword'    => '_digispot_focus_keyword',
        );

        if ( isset( $meta_fields[ $field ] ) ) {
            return array(
                'fix_id'    => 'fx_' . $field . '_' . $post_id,
                'operation' => 'set_post_meta',
                'post_id'   => $post_id,
                'risk'      => 'low',
                'issue'     => $field,
                'params'    => array(
                    'post_id'  => $post_id,
                    'meta_key' => $meta_fields[ $field ],
                    'value'    => $value,
                ),
            );
        }

        if ( 'robots' === $field ) {
            return array(
                'fix_id'    => 'fx_robots_' . $post_id,
                'operation' => 'set_robots',
                'post_id'   => $post_id,
                'risk'      => 'high',
                'issue'     => 'robots',
                'params'    => array(
                    'post_id'    => $post_id,
                    'directives' => $value,
                ),
            );
        }

        if ( 'h1' === $field ) {
            return array(
                'fix_id'    => 'fx_h1_' . $post_id,
                'operation' => 'set_h1',
                'post_id'   => $post_id,
                'risk'      => 'medium',
                'issue'     => 'h1_tag',
                'params'    => array(
                    'post_id' => $post_id,
                    'text'    => $value,
                ),
            );
        }

        if ( 'canonical' === $field ) {
            return array(
                'fix_id'    => 'fx_canonical_' . $post_id,
                'operation' => 'set_canonical',
                'post_id'   => $post_id,
                'risk'      => 'medium',
                'issue'     => 'canonical_url',
                'params'    => array(
                    'post_id' => $post_id,
                    'url'     => $value,
                ),
            );
        }

        return null;
    }

    /**
     * A single locally-signed fix entry for a site-scope operation (post_id
     * null) -- used by the site-health "Fix" button
     * (Digispot_Audit_Packs_Endpoint::fix_site_finding()).
     *
     * @param string $op     A whitelisted operations.php key.
     * @param array  $params The op's required params.
     * @return array Fix entry ready for build_and_sign().
     */
    public static function fix_for_site_op( string $op, array $params ): array {
        $ops    = digispot_fix_operations();
        $floor  = isset( $ops[ $op ]['risk_floor'] ) ? $ops[ $op ]['risk_floor'] : 'medium';
        return array(
            'fix_id'    => 'fx_site_' . $op,
            'operation' => $op,
            'post_id'   => null,
            'risk'      => $floor,
            'issue'     => $op,
            'params'    => $params,
        );
    }
}
