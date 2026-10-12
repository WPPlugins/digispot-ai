<?php
/**
 * Digispot Access — one vocabulary for what a feature needs from Digispot AI Cloud.
 *
 * Three tiers, used the same way by modules, REST endpoints and the admin UI:
 *
 *   ''             Free. Works with no account, forever.
 *   'account'      Needs a Digispot AI Cloud account (a free plan is enough).
 *   'credits:POOL' Spends credits from one Digispot AI Cloud pool. Any plan, free or paid.
 *
 * Digispot AI Cloud meters each capability from its own pool:
 *
 *   ai    managed AI actions
 *   data  SEO data credits (keyword research, SERP data)
 *   pulse Keyword Pulse lookups (daily)
 *
 * Trust model: the cloud is the only authority on spend. Nothing stored in WordPress (options,
 * transients) ever allows or blocks an action — a site owner can edit those. Credit features
 * always send the operation and let the cloud refuse it; classify() turns that refusal into
 * the shared codes below. Balances from usage() are for display only. The local account check
 * is a UX hint (grey out, show Connect); the cloud still rejects a missing or invalid token.
 *
 * Shared failure codes: 'needs_account' (connect or reconnect) · 'needs_credits' (pool used up).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Access {

    const ACCOUNT        = 'account';
    const CREDITS_PREFIX = 'credits:';

    /** Pool id → field prefix in GET /api/v1/extension/usage. */
    const POOLS = array(
        'ai'    => 'aiActions',
        'data'  => 'dataCredits',
        'pulse' => 'keywordPulse',
    );

    /** SPA route where the account is connected (the connect form; Settings → Connections links here). */
    const CONNECT_PATH = '/settings/cloud';
    const BILLING_URL  = 'https://app.digispot.ai/settings/billing?utm_source=wp_plugin&utm_medium=credits';

    /** @var bool|null per-request cache */
    private static $account = null;

    /** Whether a Digispot AI Cloud token is present. A UX hint only; the cloud validates it. */
    public static function has_account(): bool {
        if ( null === self::$account ) {
            require_once dirname( __DIR__ ) . '/cloud/class-digispot-cloud-client.php';
            self::$account = ( new Digispot_Cloud_Client() )->is_connected();
        }
        return self::$account;
    }

    /** Whether a requirement can even be attempted: free always, anything else once an account is present. */
    public static function available( string $requirement ): bool {
        return '' === $requirement || self::has_account();
    }

    /** Pool id named by a requirement ('credits:data' → 'data'), or ''. */
    public static function pool_of( string $requirement ): string {
        if ( 0 !== strpos( $requirement, self::CREDITS_PREFIX ) ) {
            return '';
        }
        $pool = substr( $requirement, strlen( self::CREDITS_PREFIX ) );
        return isset( self::POOLS[ $pool ] ) ? $pool : '';
    }

    public static function pool_label( string $pool ): string {
        $labels = array(
            'ai'    => __( 'AI credits', 'digispot-ai' ),
            'data'  => __( 'data credits', 'digispot-ai' ),
            'pulse' => __( 'Keyword Pulse lookups', 'digispot-ai' ),
        );
        return $labels[ $pool ] ?? __( 'credits', 'digispot-ai' );
    }

    /**
     * Shared tier of a failed Digispot_Cloud_Client response: 'needs_account', 'needs_credits',
     * or '' when the failure is feature-specific (plan, provider, network…) and the caller maps it.
     */
    public static function classify( array $res ): string {
        $status = (int) ( $res['status'] ?? 0 );
        if ( 'not_connected' === ( $res['code'] ?? '' ) || 401 === $status ) {
            return 'needs_account';
        }
        if ( 402 === $status ) {
            return 'needs_credits';
        }
        return '';
    }

    /** WP_Error for a shared tier failure, with what the UI needs to show the right call to action. */
    public static function error( string $tier, string $pool = '' ) {
        if ( 'needs_credits' === $tier ) {
            return new WP_Error(
                'needs_credits',
                sprintf( /* translators: %s: pool */ __( 'Your Digispot AI %s are used up. Top up or upgrade to continue.', 'digispot-ai' ), self::pool_label( $pool ) ),
                array( 'status' => 402, 'pool' => $pool, 'billing_url' => self::BILLING_URL )
            );
        }
        return new WP_Error(
            'needs_account',
            __( 'Connect a free Digispot account to use this.', 'digispot-ai' ),
            array( 'status' => 403, 'connect_path' => self::CONNECT_PATH )
        );
    }

    /**
     * Live balances per pool for display: [ pool => { used, limit, remaining } | null ].
     * Fetched from the cloud (short cache); never used to allow or block an action.
     */
    public static function usage( bool $refresh = false ): array {
        $pools = array_fill_keys( array_keys( self::POOLS ), null );
        $plan  = null;
        if ( self::has_account() ) {
            $u = digispot_cloud_usage( new Digispot_Cloud_Client(), $refresh );
            if ( is_array( $u ) ) {
                $plan = ! empty( $u['planCode'] ) ? (string) $u['planCode'] : null;
                foreach ( self::POOLS as $pool => $prefix ) {
                    if ( ! isset( $u[ $prefix . 'Limit' ] ) ) {
                        continue;
                    }
                    $limit          = (int) $u[ $prefix . 'Limit' ];
                    $used           = (int) ( $u[ $prefix . 'Used' ] ?? 0 );
                    $pools[ $pool ] = array(
                        'used'      => $used,
                        'limit'     => $limit,
                        'remaining' => isset( $u[ $prefix . 'Remaining' ] ) ? (int) $u[ $prefix . 'Remaining' ] : max( 0, $limit - $used ),
                    );
                }
            }
        }
        return array( 'plan' => $plan, 'pools' => $pools );
    }

    /** UI payload for GET /access. */
    public static function summary( bool $refresh = false ): array {
        if ( $refresh ) {
            self::$account = null;
        }
        $summary = array(
            'account'      => self::has_account(),
            'connect_path' => self::CONNECT_PATH,
            'billing_url'  => self::BILLING_URL,
        ) + self::usage( $refresh );

        /**
         * Filters the GET /access payload. Feature modules add optional, display-only
         * keys (e.g. `keyword_research` → { can_spend, costs }); nothing here allows a spend.
         *
         * @param array $summary Access summary.
         * @param bool  $refresh Whether balances were refetched.
         */
        return (array) apply_filters( 'digispot_access_summary', $summary, $refresh );
    }
}

add_action(
    'rest_api_init',
    function () {
        register_rest_route(
            'digispot-ai/v1',
            '/access',
            array(
                'methods'             => 'GET',
                'permission_callback' => function () {
                    return current_user_can( 'edit_posts' );
                },
                'args'                => array(
                    'refresh' => array( 'required' => false, 'type' => 'boolean', 'default' => false ),
                ),
                'callback'            => function ( WP_REST_Request $request ) {
                    return rest_ensure_response( Digispot_Access::summary( (bool) $request->get_param( 'refresh' ) ) );
                },
            )
        );
    }
);
