<?php
/**
 * Keyword research — paid, exact keyword data from Digispot Cloud (premium tier).
 *
 * Keyword Pulse (keyword-pulse.php) is the free, estimated layer: snapshot volumes
 * and CPC for any keyword. This file is the paid layer the desktop Spider also
 * uses (lib/cloud/digispot-cloud-client.ts): live keyword metrics — difficulty,
 * CPC range, 12-month trend, SERP features, intent — and related keywords, from
 * POST /api/v1/keywords/related on the app host (Digispot_Cloud_Client::data_base_url()).
 *
 * Money rules:
 *   - every call that spends credits is an explicit user action, never automatic;
 *   - the server charges on every call (chargeAlwaysAndUnlock), so every answer is
 *     kept on this site for 30 days and viewing it again is free — "Refresh" is the
 *     only way to pay for the same keyword twice;
 *   - only users who may spend the account's credits (manage_options by default,
 *     filter `digispot_cloud_keywords_spend_capability`) can run paid calls; editors
 *     see what was already bought.
 * Costs (server defaults, keywords.billing.*): research = 1 + 1 per related keyword
 * (≤10), exact data for one keyword = 1. Free plans get the seed only on research.
 *
 * Routes (namespace digispot-ai/v1):
 *   GET  /cloud/keywords/credits    edit_posts → { connected, plan, data_credits, can_spend, costs }
 *   GET  /cloud/keywords/research   edit_posts → stored research for { keyword, market? } (never spends)
 *   POST /cloud/keywords/research   spend      → { keyword, market?, refresh? } seed + related
 *   GET  /cloud/keywords/exact      edit_posts → stored exact metrics for keywords=a,b,… (never spends)
 *   POST /cloud/keywords/exact      spend      → { keyword, market? } exact metrics for one keyword
 *   GET  /cloud/keywords/trend/{id} edit_posts → 12-month volumes (free on the server; cached)
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Cloud_Keywords {

    const PATH_RELATED = '/api/v1/keywords/related';
    const PATH_TREND   = '/api/v1/keywords/%s/monthly-volumes';

    /** DataForSEO location codes for the Keyword Pulse markets (language: English). */
    const LOCATION_CODES = array(
        'AU' => 2036,
        'CA' => 2124,
        'GB' => 2826,
        'IE' => 2372,
        'IN' => 2356,
        'NZ' => 2554,
        'SG' => 2702,
        'US' => 2840,
    );
    const LANGUAGE = 'en';

    const RELATED_LIMIT = 10;
    /** Server defaults (keywords.billing.related-search-seed-credits / related-item-credits). */
    const COST_SEED    = 1;
    const COST_PER_ROW = 1;

    const TYPE_RESEARCH = 'cloud_keyword_research';
    const TYPE_EXACT    = 'cloud_keyword_exact';
    const TYPE_TREND    = 'cloud_keyword_trend';
    const TTL           = 30 * DAY_IN_SECONDS;

    /** @var Digispot_Cloud_Client */
    private $client;

    public function __construct( ?Digispot_Cloud_Client $client = null ) {
        $this->client = $client ? $client : new Digispot_Cloud_Client();
    }

    public static function costs() {
        return array(
            'research' => self::COST_SEED + self::COST_PER_ROW * self::RELATED_LIMIT,
            'exact'    => self::COST_SEED,
        );
    }

    public static function can_spend() {
        return current_user_can( apply_filters( 'digispot_cloud_keywords_spend_capability', 'manage_options' ) );
    }

    /** Covered market for paid data, or '' when the market has no location code. */
    public static function market( $market ) {
        $m = Digispot_Keyword_Pulse::normalize_market( (string) $market );
        return isset( self::LOCATION_CODES[ $m ] ) ? $m : '';
    }

    // ---- Credits --------------------------------------------------------------

    /** { used, limit, remaining } of the data credit pool, or null when the server does not report it. */
    public function credits( $refresh = false ) {
        $u = digispot_cloud_usage( $this->client, $refresh );
        if ( ! is_array( $u ) || ! isset( $u['dataCreditsLimit'] ) ) {
            return null;
        }
        return array(
            'used'      => (int) ( $u['dataCreditsUsed'] ?? 0 ),
            'limit'     => (int) $u['dataCreditsLimit'],
            'remaining' => (int) ( $u['dataCreditsRemaining'] ?? 0 ),
        );
    }

    public function plan() {
        $u = digispot_cloud_usage( $this->client );
        return is_array( $u ) && ! empty( $u['planCode'] ) ? (string) $u['planCode'] : null;
    }

    // ---- Stored answers (free) ----------------------------------------------------

    private static function key( $market, $kw ) {
        return Digispot_Lookup_Cache::key( 'cloud', $market, $kw );
    }

    public function stored_research( $keyword, $market ) {
        $kw = Digispot_Keyword_Pulse::normalize_keyword( $keyword );
        $m  = self::market( $market );
        if ( '' === $kw || '' === $m ) {
            return null;
        }
        $hit = Digispot_Lookup_Cache::get( self::TYPE_RESEARCH, self::key( $m, $kw ) );
        return is_array( $hit ) ? $hit : null;
    }

    /** Stored exact metrics keyed by normalised keyword (only keywords that have them). */
    public function stored_exact( array $keywords, $market ) {
        $m   = self::market( $market );
        $out = array();
        if ( '' === $m ) {
            return $out;
        }
        foreach ( array_slice( $keywords, 0, 100 ) as $raw ) {
            $kw = Digispot_Keyword_Pulse::normalize_keyword( $raw );
            if ( '' === $kw || isset( $out[ $kw ] ) ) {
                continue;
            }
            $hit = Digispot_Lookup_Cache::get( self::TYPE_EXACT, self::key( $m, $kw ) );
            if ( is_array( $hit ) && isset( $hit['metrics'] ) ) {
                $out[ $kw ] = $hit['metrics'] + array( 'fetched_at' => $hit['fetched_at'] ?? null );
            }
        }
        return $out;
    }

    // ---- Paid calls ----------------------------------------------------------------

    /**
     * Seed metrics + related keywords for one keyword. $related = false asks for the
     * seed only (1 credit). Returns { ok, data|error, message, cached }.
     */
    public function research( $keyword, $market, $related = true, $refresh = false ) {
        $kw = Digispot_Keyword_Pulse::normalize_keyword( $keyword );
        $m  = self::market( $market );
        if ( '' === $kw ) {
            return self::error( 'BAD_REQUEST', 'Enter a keyword between 3 and 100 characters.' );
        }
        if ( '' === $m ) {
            return self::error( 'UNSUPPORTED_MARKET', 'Keyword research is not available for this market yet.' );
        }
        if ( ! $refresh ) {
            $stored = $related ? $this->stored_research( $kw, $m ) : null;
            if ( $stored ) {
                return $stored;
            }
            if ( ! $related ) {
                $exact = $this->stored_exact( array( $kw ), $m );
                if ( isset( $exact[ $kw ] ) ) {
                    return array( 'ok' => true, 'cached' => true, 'data' => array( 'seed' => $exact[ $kw ], 'related' => array(), 'market' => $m ) );
                }
            }
        }

        $res = $this->client->post(
            self::PATH_RELATED,
            array(
                'keyword'       => $kw,
                'locationCode'  => self::LOCATION_CODES[ $m ],
                'languageCode'  => self::LANGUAGE,
                'fetchRelated'  => (bool) $related,
                'relatedLimit'  => self::RELATED_LIMIT,
                'forceRefresh'  => (bool) $refresh,
            ),
            array( 'host' => 'data', 'timeout' => 45 )
        );
        // Any answer from the server may have moved the balance.
        delete_transient( 'digispot_cloud_usage' );

        if ( empty( $res['ok'] ) ) {
            $err = self::map_failure( $res );
            Digispot_Logger::warning( 'Keyword research failed', array( 'keyword' => $kw, 'market' => $m, 'status' => $res['status'], 'error' => $err['error'] ) );
            return $err;
        }
        $body = is_array( $res['data'] ) ? $res['data'] : array();
        $seed = isset( $body['seed'] ) && is_array( $body['seed'] ) ? self::metrics( $body['seed'] ) : null;
        if ( ! $seed ) {
            return self::error( 'NOT_FOUND', 'No keyword data came back for this keyword.' );
        }
        $rows = array();
        foreach ( (array) ( $body['relatedKeywords'] ?? array() ) as $item ) {
            if ( is_array( $item ) ) {
                $row = self::metrics( $item );
                if ( $row && $row['keyword'] !== $seed['keyword'] ) {
                    $rows[] = $row;
                }
            }
        }
        usort(
            $rows,
            function ( $a, $b ) {
                return ( $b['volume'] ?? -1 ) <=> ( $a['volume'] ?? -1 );
            }
        );
        $out = array(
            'ok'     => true,
            'cached' => false,
            'data'   => array(
                'seed'        => $seed,
                'related'     => $rows,
                'market'      => $m,
                'served_from' => (string) ( $body['servedFrom'] ?? '' ),
                // Free plans get the seed only even when related rows were asked for.
                'seed_only'   => $related && empty( $rows ),
            ),
        );

        if ( $related ) {
            Digispot_Lookup_Cache::set( self::TYPE_RESEARCH, self::key( $m, $kw ), $out, self::TTL, array( 'subject' => $kw, 'market' => $m ) );
        }
        // Every keyword that came back with metrics is exact data this site now owns.
        foreach ( array_merge( array( $seed ), $rows ) as $row ) {
            if ( null !== $row['volume'] ) {
                Digispot_Lookup_Cache::set( self::TYPE_EXACT, self::key( $m, $row['keyword'] ), array( 'metrics' => $row ), self::TTL, array( 'subject' => $row['keyword'], 'market' => $m ) );
            }
        }
        return $out;
    }

    /** 12-month search volumes for a server keyword id (free on the server; cached). */
    public function trend( $cloud_id ) {
        if ( ! preg_match( '/^[0-9a-f-]{36}$/i', (string) $cloud_id ) ) {
            return self::error( 'BAD_REQUEST', 'Unknown keyword.' );
        }
        $hit = Digispot_Lookup_Cache::get( self::TYPE_TREND, $cloud_id );
        if ( is_array( $hit ) ) {
            return $hit;
        }
        $res = $this->client->get( sprintf( self::PATH_TREND, rawurlencode( $cloud_id ) ), array(), array( 'host' => 'data', 'timeout' => 20 ) );
        if ( empty( $res['ok'] ) ) {
            return self::map_failure( $res );
        }
        $months = array();
        foreach ( (array) ( $res['data']['monthlyVolumes'] ?? array() ) as $mv ) {
            if ( isset( $mv['year'], $mv['month'] ) ) {
                $months[] = array(
                    'month'  => sprintf( '%04d-%02d', (int) $mv['year'], (int) $mv['month'] ),
                    'volume' => isset( $mv['searchVolume'] ) ? (int) $mv['searchVolume'] : null,
                );
            }
        }
        usort(
            $months,
            function ( $a, $b ) {
                return strcmp( $a['month'], $b['month'] );
            }
        );
        $out = array( 'ok' => true, 'data' => array( 'months' => array_slice( $months, -12 ) ) );
        Digispot_Lookup_Cache::set( self::TYPE_TREND, $cloud_id, $out, self::TTL );
        return $out;
    }

    // ---- Mapping --------------------------------------------------------------------

    private static function num( $v ) {
        return ( null !== $v && is_numeric( $v ) ) ? $v + 0 : null;
    }

    /**
     * One server keyword doc (seed or related item) → the plugin's shape. A related row the
     * cloud has not enriched comes back as volume 0 with no competition: that is unknown,
     * not a measured zero (the Spider's empty-is-not-zero rule).
     */
    public static function metrics( array $r ) {
        $kw = Digispot_Keyword_Demand::normalize( $r['keyword'] ?? '' );
        if ( '' === $kw ) {
            return null;
        }
        $volume = self::num( $r['searchVolume'] ?? null );
        if ( 0 === $volume && empty( $r['competitionLevel'] ) ) {
            $volume = null;
        }
        $strs = function ( $v ) {
            return is_array( $v ) ? array_values( array_filter( array_map( 'strval', $v ) ) ) : array();
        };
        return array(
            'keyword'           => $kw,
            'id'                => isset( $r['id'] ) && is_string( $r['id'] ) ? $r['id'] : null,
            'volume'            => null === $volume ? null : (int) $volume,
            'difficulty'        => self::num( $r['keywordDifficulty'] ?? null ),
            'cpc'               => self::num( $r['cpc'] ?? null ),
            'cpc_low'           => self::num( $r['lowTopOfPageBid'] ?? null ),
            'cpc_high'          => self::num( $r['highTopOfPageBid'] ?? null ),
            'competition_level' => isset( $r['competitionLevel'] ) ? (string) $r['competitionLevel'] : null,
            'competition_index' => self::num( $r['competitionIndex'] ?? null ),
            'intent'            => isset( $r['searchIntentMain'] ) ? strtolower( (string) $r['searchIntentMain'] ) : null,
            'serp_features'     => $strs( $r['serpItemTypes'] ?? null ),
            'trend_monthly'     => self::num( $r['svTrendMonthly'] ?? null ),
            'trend_quarterly'   => self::num( $r['svTrendQuarterly'] ?? null ),
            'trend_yearly'      => self::num( $r['svTrendYearly'] ?? null ),
            'stale'             => ! empty( $r['isStale'] ),
        );
    }

    private static function error( $code, $message, $status = 0 ) {
        return array( 'ok' => false, 'error' => $code, 'message' => $message, 'status' => $status );
    }

    /** Server/transport failure → one vocabulary: CREDITS, PLAN, NOT_CONNECTED, UNAUTHORIZED, PROVIDER, NETWORK, SERVICE_UNAVAILABLE. */
    public static function map_failure( array $res ) {
        $status = (int) ( $res['status'] ?? 0 );
        $code   = is_array( $res['data'] ?? null ) ? (string) ( $res['data']['code'] ?? '' ) : '';
        if ( 'not_connected' === ( $res['code'] ?? '' ) ) {
            return self::error( 'NOT_CONNECTED', 'Connect your Digispot account to use keyword research.', 0 );
        }
        if ( 'needs_credits' === Digispot_Access::classify( $res ) || 'KEYWORD_CREDIT_LIMIT' === $code ) {
            return self::error( 'CREDITS', 'Your Digispot data credits for this month are used up. Top up or upgrade to keep researching.', 402 );
        }
        if ( 'KEYWORD_PLAN_REQUIRED' === $code ) {
            return self::error( 'PLAN', 'Keyword research needs a Starter plan or higher.', 403 );
        }
        if ( 401 === $status || 403 === $status ) {
            return self::error( 'UNAUTHORIZED', 'Your Digispot key was rejected. Reconnect in Settings → Connections.', $status );
        }
        if ( 502 === $status || 'KEYWORD_PROVIDER_ERROR' === $code ) {
            return self::error( 'PROVIDER', 'The keyword data provider is busy. Nothing was charged — try again in a minute.', 502 );
        }
        if ( 'transport_error' === ( $res['code'] ?? '' ) ) {
            return self::error( 'NETWORK', 'Could not reach Digispot AI. Check the site\'s outbound connection and retry.', 0 );
        }
        return self::error( 'SERVICE_UNAVAILABLE', 'Keyword research is unavailable right now. Try again shortly.', $status );
    }
}

// ---- REST ------------------------------------------------------------------------------

function digispot_cloud_keywords_spend_permission() {
    return Digispot_Cloud_Keywords::can_spend();
}

/**
 * GET /access carries who may run paid keyword research and what it costs, so the keyword
 * views read connection, plan, balance and spend rights from one shared answer.
 */
add_filter(
    'digispot_access_summary',
    function ( $summary ) {
        $summary['keyword_research'] = array(
            'can_spend' => Digispot_Cloud_Keywords::can_spend(),
            'costs'     => Digispot_Cloud_Keywords::costs(),
            // 1.0.3: markets paid data covers, so Discover can say so before Research.
            'markets'   => array_keys( Digispot_Cloud_Keywords::LOCATION_CODES ),
        );
        return $summary;
    }
);

/** Market for a request: explicit, else the site's Keyword Pulse market. */
function digispot_cloud_keywords_market_from( WP_REST_Request $request ) {
    $explicit = Digispot_Keyword_Pulse::normalize_market( (string) $request->get_param( 'market' ) );
    if ( '' !== $explicit ) {
        return $explicit;
    }
    return ( new Digispot_Keyword_Pulse() )->effective_default_market();
}

function digispot_cloud_keywords_guard() {
    $client = new Digispot_Cloud_Client();
    if ( ! $client->is_connected() ) {
        return array( 'connected' => false, 'ok' => false, 'error' => 'NOT_CONNECTED', 'message' => __( 'Connect your Digispot account to use keyword research.', 'digispot-ai' ) );
    }
    return null;
}

add_action(
    'rest_api_init',
    function () {
        $kw_arg     = array( 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' );
        $market_arg = array( 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' );

        register_rest_route(
            'digispot-ai/v1',
            '/cloud/keywords/credits',
            array(
                'methods'             => 'GET',
                'permission_callback' => 'digispot_keyword_pulse_editor_permission',
                'args'                => array( 'refresh' => array( 'required' => false, 'type' => 'boolean', 'default' => false ) ),
                'callback'            => function ( WP_REST_Request $request ) {
                    $guard = digispot_cloud_keywords_guard();
                    if ( $guard ) {
                        return rest_ensure_response( $guard + array( 'can_spend' => false, 'costs' => Digispot_Cloud_Keywords::costs() ) );
                    }
                    $ck = new Digispot_Cloud_Keywords();
                    return rest_ensure_response(
                        array(
                            'connected'    => true,
                            'plan'         => $ck->plan(),
                            'data_credits' => $ck->credits( (bool) $request->get_param( 'refresh' ) ),
                            'can_spend'    => Digispot_Cloud_Keywords::can_spend(),
                            'costs'        => Digispot_Cloud_Keywords::costs(),
                        )
                    );
                },
            )
        );

        register_rest_route(
            'digispot-ai/v1',
            '/cloud/keywords/research',
            array(
                array(
                    'methods'             => 'GET',
                    'permission_callback' => 'digispot_keyword_pulse_editor_permission',
                    'args'                => array( 'keyword' => $kw_arg, 'market' => $market_arg ),
                    'callback'            => function ( WP_REST_Request $request ) {
                        $guard = digispot_cloud_keywords_guard();
                        if ( $guard ) {
                            return rest_ensure_response( $guard );
                        }
                        $market = digispot_cloud_keywords_market_from( $request );
                        $stored = ( new Digispot_Cloud_Keywords() )->stored_research( (string) $request->get_param( 'keyword' ), $market );
                        return rest_ensure_response( array( 'connected' => true, 'market' => $market ) + ( $stored ? $stored : array( 'ok' => false, 'error' => 'NOT_STORED' ) ) );
                    },
                ),
                array(
                    'methods'             => 'POST',
                    'permission_callback' => 'digispot_cloud_keywords_spend_permission',
                    'args'                => array(
                        'keyword' => $kw_arg,
                        'market'  => $market_arg,
                        'refresh' => array( 'required' => false, 'type' => 'boolean', 'default' => false ),
                    ),
                    'callback'            => function ( WP_REST_Request $request ) {
                        $guard = digispot_cloud_keywords_guard();
                        if ( $guard ) {
                            return rest_ensure_response( $guard );
                        }
                        $market = digispot_cloud_keywords_market_from( $request );
                        $out    = ( new Digispot_Cloud_Keywords() )->research( (string) $request->get_param( 'keyword' ), $market, true, (bool) $request->get_param( 'refresh' ) );
                        return rest_ensure_response( array( 'connected' => true, 'market' => $market ) + $out );
                    },
                ),
            )
        );

        register_rest_route(
            'digispot-ai/v1',
            '/cloud/keywords/exact',
            array(
                array(
                    'methods'             => 'GET',
                    'permission_callback' => 'digispot_keyword_pulse_editor_permission',
                    'args'                => array(
                        'keywords' => array( 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
                        'market'   => $market_arg,
                    ),
                    'callback'            => function ( WP_REST_Request $request ) {
                        $guard = digispot_cloud_keywords_guard();
                        if ( $guard ) {
                            return rest_ensure_response( $guard + array( 'items' => new stdClass() ) );
                        }
                        $market = digispot_cloud_keywords_market_from( $request );
                        $list   = array_filter( array_map( 'trim', explode( ',', (string) $request->get_param( 'keywords' ) ) ) );
                        $items  = ( new Digispot_Cloud_Keywords() )->stored_exact( $list, $market );
                        return rest_ensure_response(
                            array(
                                'connected' => true,
                                'market'    => $market,
                                // An empty PHP array would serialise as [] — keep it an object for the UI's map.
                                'items'     => empty( $items ) ? new stdClass() : $items,
                            )
                        );
                    },
                ),
                array(
                    'methods'             => 'POST',
                    'permission_callback' => 'digispot_cloud_keywords_spend_permission',
                    'args'                => array( 'keyword' => $kw_arg, 'market' => $market_arg ),
                    'callback'            => function ( WP_REST_Request $request ) {
                        $guard = digispot_cloud_keywords_guard();
                        if ( $guard ) {
                            return rest_ensure_response( $guard );
                        }
                        $market = digispot_cloud_keywords_market_from( $request );
                        $out    = ( new Digispot_Cloud_Keywords() )->research( (string) $request->get_param( 'keyword' ), $market, false );
                        return rest_ensure_response( array( 'connected' => true, 'market' => $market ) + $out );
                    },
                ),
            )
        );

        register_rest_route(
            'digispot-ai/v1',
            '/cloud/keywords/trend/(?P<id>[0-9a-fA-F-]{36})',
            array(
                'methods'             => 'GET',
                'permission_callback' => 'digispot_keyword_pulse_editor_permission',
                'callback'            => function ( WP_REST_Request $request ) {
                    $guard = digispot_cloud_keywords_guard();
                    if ( $guard ) {
                        return rest_ensure_response( $guard );
                    }
                    return rest_ensure_response( ( new Digispot_Cloud_Keywords() )->trend( (string) $request['id'] ) );
                },
            )
        );
    }
);
