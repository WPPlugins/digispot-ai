<?php
/**
 * Keyword Pulse — free keyword demand lookups through the Digispot Cloud bridge.
 *
 * The server keeps a snapshot keyword dataset (search volume, CPC, competition,
 * intent, topic clusters) behind `POST /api/v1/lookups/keyword-pulse`. Lookups
 * cost no credits but are throttled per plan (Free: 300/day), so every answer is
 * cached locally (Digispot_Lookup_Cache, 30 days, dropped early when the server
 * reports a newer dataset version) and the batch route only asks the server for
 * keywords it has not seen. Any Digispot account (the Cloud token or the
 * managed-AI key) unlocks it.
 *
 * Routes (namespace digispot-ai/v1):
 *   GET  /cloud/keywords/markets  edit_posts     → { connected, market, markets[] }
 *   POST /cloud/keywords/market   manage_options → { market } saves the site default
 *   POST /cloud/keywords/lookup   edit_posts     → { keyword, market? } one keyword + similar + cluster
 *   POST /cloud/keywords/batch    edit_posts     → { keywords[≤20], market? } metrics per keyword
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Keyword_Pulse {

    const OPT_MARKET      = 'digispot_keyword_pulse_market';
    const FALLBACK_MARKET = 'US';
    const BATCH_MAX       = 20;
    const MIN_LEN         = 3;
    const MAX_LEN         = 100;

    const PATH_LOOKUP  = '/api/v1/lookups/keyword-pulse';
    const PATH_BATCH   = '/api/v1/lookups/keyword-pulse/batch';
    const PATH_MARKETS = '/api/v1/lookups/keyword-pulse/markets';

    const COOLDOWN_TRANSIENT = 'digispot_kp_cooldown';
    const MARKETS_FAIL_TRANSIENT = 'digispot_kp_markets_fail';

    /** @var Digispot_Cloud_Client */
    private $client;

    public function __construct( ?Digispot_Cloud_Client $client = null ) {
        $this->client = $client ? $client : new Digispot_Cloud_Client();
    }

    // ---- Normalisation ----------------------------------------------------

    /**
     * The extension's normaliser (Digispot_Keyword_Demand::normalize — punctuation
     * and quotes dropped); '' when the result cannot be looked up.
     */
    public static function normalize_keyword( $keyword ) {
        $kw  = Digispot_Keyword_Demand::normalize( $keyword );
        $len = Digispot_Keyword_Demand::length( $kw );
        if ( $len < self::MIN_LEN || $len > self::MAX_LEN ) {
            return '';
        }
        return $kw;
    }

    /**
     * The 1.0.0 normaliser (whitespace + case only). Cache rows written before the
     * shared normaliser landed are keyed by it, so reads fall back to it instead of
     * spending the account's lookups on keywords this site already paid for.
     */
    private static function legacy_normalize_keyword( $keyword ) {
        $kw = is_string( $keyword ) ? $keyword : '';
        $kw = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $kw ) ) );
        return function_exists( 'mb_strtolower' ) ? mb_strtolower( $kw, 'UTF-8' ) : strtolower( $kw );
    }

    /** Cached row for (type, market, keyword), trying the 1.0.0 key when the new one misses. */
    private static function cache_get( $type, $market, $norm, $raw ) {
        $hit = Digispot_Lookup_Cache::get( $type, Digispot_Lookup_Cache::key( $market, $norm ) );
        if ( is_array( $hit ) ) {
            return $hit;
        }
        $legacy = self::legacy_normalize_keyword( $raw );
        if ( '' !== $legacy && $legacy !== $norm ) {
            $hit = Digispot_Lookup_Cache::get( $type, Digispot_Lookup_Cache::key( $market, $legacy ) );
            if ( is_array( $hit ) ) {
                return $hit;
            }
        }
        return null;
    }

    /**
     * Monthly searches already cached on this site for these keywords, in the site's market.
     * Never calls the server: keywords nobody looked up yet are simply missing (unknown, not 0).
     *
     * @param string[] $keywords
     * @return array<string, int> keyed by Digispot_Keyword_Pulse::normalize_keyword()
     */
    public static function cached_volumes( array $keywords ) {
        $out = array();
        foreach ( self::cached_metrics( $keywords ) as $norm => $m ) {
            if ( null !== $m['volume'] ) {
                $out[ $norm ] = $m['volume'];
            }
        }
        return $out;
    }

    /**
     * Search demand already cached on this site (Keyword Pulse answers, batch rows first), read in
     * one query per lookup type. Never calls the server; keywords with no cached answer, or an
     * answer with no data, are missing (unknown, not 0). Add-ons read estimates through this.
     *
     * @param string[] $keywords
     * @param string   $market ISO-3166 alpha-2; '' = the site's default market.
     * @return array<string, array{volume:?int,under_100:bool,intent:string}> keyed by normalize_keyword(); volume null when under 100.
     */
    public static function cached_metrics( array $keywords, $market = '' ) {
        $market = self::normalize_market( $market );
        if ( '' === $market ) {
            $cached_markets = Digispot_Lookup_Cache::get( Digispot_Lookup_Cache::TYPE_KEYWORD_MARKET, 'all' );
            $available      = is_array( $cached_markets ) && isset( $cached_markets['markets'] ) ? wp_list_pluck( (array) $cached_markets['markets'], 'market' ) : array();
            $market         = self::default_market( $available );
        }

        $keys = array();
        foreach ( $keywords as $kw ) {
            $norm = self::normalize_keyword( $kw );
            if ( '' === $norm ) {
                continue;
            }
            $keys[ Digispot_Lookup_Cache::key( $market, $norm ) ] = $norm;
            $legacy = self::legacy_normalize_keyword( $kw );
            if ( '' !== $legacy && $legacy !== $norm ) {
                $keys[ Digispot_Lookup_Cache::key( $market, $legacy ) ] = $norm;
            }
        }
        $out = array();
        // Batch rows first, then single lookups (an exact match.metrics) for anything still missing.
        foreach ( array( Digispot_Lookup_Cache::TYPE_KEYWORD_METRIC, Digispot_Lookup_Cache::TYPE_KEYWORD ) as $type ) {
            foreach ( Digispot_Lookup_Cache::get_many( $type, array_keys( $keys ) ) as $key => $payload ) {
                $norm = $keys[ $key ];
                if ( isset( $out[ $norm ] ) ) {
                    continue;
                }
                $metrics = Digispot_Lookup_Cache::TYPE_KEYWORD === $type
                    ? ( ( $payload['data']['match']['type'] ?? '' ) === 'exact' ? ( $payload['data']['match']['metrics'] ?? null ) : null )
                    : ( ! empty( $payload['found'] ) ? ( $payload['metrics'] ?? null ) : null );
                if ( ! is_array( $metrics ) ) {
                    continue;
                }
                $under  = 'UNDER_100' === ( $metrics['volumeStatus'] ?? '' );
                $volume = isset( $metrics['searchVolume'] ) && is_numeric( $metrics['searchVolume'] ) ? (int) $metrics['searchVolume'] : 0;
                if ( ! $under && $volume <= 0 ) {
                    continue;
                }
                $out[ $norm ] = array(
                    'volume'    => $under ? null : $volume,
                    'under_100' => $under,
                    'intent'    => is_string( $metrics['intent'] ?? null ) ? sanitize_key( $metrics['intent'] ) : '',
                );
            }
        }
        return $out;
    }

    /** Upper-case ISO-3166 alpha-2 market or '' when malformed. */
    public static function normalize_market( $market ) {
        $m = is_string( $market ) ? strtoupper( trim( $market ) ) : '';
        return preg_match( '/^[A-Z]{2}$/', $m ) ? $m : '';
    }

    /** Country part of a WordPress locale ("en_GB" → "GB"); '' when the locale has none. */
    public static function locale_market( $locale ) {
        if ( ! is_string( $locale ) || ! preg_match( '/^[a-z]{2,3}[_-]([A-Za-z]{2})$/', $locale, $m ) ) {
            return '';
        }
        return strtoupper( $m[1] );
    }

    /**
     * The market a lookup should use — the extension's ladder with site settings
     * standing in for page markup: saved choice → Local SEO country → locale region
     * → home-URL ccTLD → Local SEO phone → site title/tagline → US.
     *
     * @param string[] $available Markets the server reports; empty = the built-in eight.
     */
    public static function default_market( $available = array() ) {
        return self::resolve_site_market( $available )['market'];
    }

    /** Full resolution (market, source, guessed, unsupported) for the UI's switcher. */
    public static function resolve_site_market( $available = array() ) {
        return Digispot_Keyword_Demand::resolve_market( self::site_signals(), array_values( (array) $available ) );
    }

    /** What the site says about its country: saved choice, Local SEO profile, locale, URL, name. */
    public static function site_signals() {
        $signals = array(
            'override'  => self::normalize_market( get_option( self::OPT_MARKET, '' ) ),
            'locale'    => get_locale(),
            'home_url'  => home_url( '/' ),
            'site_text' => get_bloginfo( 'name' ) . ' ' . get_bloginfo( 'description' ),
        );
        $profile = self::local_seo_profile();
        if ( $profile ) {
            $signals['schema_country'] = (string) ( $profile['country'] ?? '' );
            $phones                    = json_decode( (string) ( $profile['phone_numbers'] ?? '' ), true );
            $first                     = is_array( $phones ) ? reset( $phones ) : '';
            $signals['phone']          = is_array( $first ) ? (string) ( $first['number'] ?? ( $first['phone'] ?? '' ) ) : (string) $first;
        }
        return $signals;
    }

    /** The Local SEO profile the site schema uses, else the newest one; null when none exists. */
    private static function local_seo_profile() {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_local_seo_data';
        if ( ! class_exists( 'Digispot_Database_Helper' ) || ! Digispot_Database_Helper::table_exists( $table ) ) {
            return null;
        }
        $id = function_exists( 'digispot_local_seo_primary_id' ) ? digispot_local_seo_primary_id() : (int) get_option( '_digispot_site_schema_record_id', 0 );
        $row = null;
        if ( $id > 0 ) {
            $row = Digispot_Database_Helper::safe_get_row( 'SELECT country, phone_numbers FROM %i WHERE id = %d', $table, array( $id ), ARRAY_A );
        }
        if ( ! $row || is_wp_error( $row ) ) {
            $row = Digispot_Database_Helper::safe_get_row( 'SELECT country, phone_numbers FROM %i ORDER BY id DESC LIMIT 1', $table, array(), ARRAY_A );
        }
        return ( $row && ! is_wp_error( $row ) ) ? $row : null;
    }

    // ---- Quota --------------------------------------------------------------

    /** True for an hour after the server said the daily lookups are used up. */
    public static function cooling_down() {
        return (bool) get_transient( self::COOLDOWN_TRANSIENT );
    }

    private static function note_failure( $error ) {
        if ( in_array( $error, array( 'QUOTA_EXCEEDED', 'RATE_LIMITED' ), true ) ) {
            set_transient( self::COOLDOWN_TRANSIENT, 1, HOUR_IN_SECONDS );
            delete_transient( 'digispot_cloud_usage' );
        }
    }

    /**
     * The account's daily keyword lookups (shared with the Chrome extension):
     * { used, limit, remaining } from GET /extension/usage (free, no credits),
     * cached 10 minutes. Null when the server does not report it.
     */
    public function quota( $refresh = false ) {
        // One cached usage call feeds this and the data-credit balance (cloud-keywords.php).
        $d = digispot_cloud_usage( $this->client, $refresh );
        if ( ! is_array( $d ) || ! isset( $d['keywordPulseLimit'] ) ) {
            return null;
        }
        return array(
            'used'      => (int) ( $d['keywordPulseUsed'] ?? 0 ),
            'limit'     => (int) $d['keywordPulseLimit'],
            'remaining' => (int) ( $d['keywordPulseRemaining'] ?? max( 0, (int) $d['keywordPulseLimit'] - (int) ( $d['keywordPulseUsed'] ?? 0 ) ) ),
        );
    }

    /** The error payload a call returns while cooling down, without asking the server. */
    private static function cooldown_error() {
        return array(
            'error'   => 'QUOTA_EXCEEDED',
            'message' => __( 'Daily keyword lookups are used up — they reset at 00:00 UTC. Higher Digispot plans get more.', 'digispot-ai' ),
        );
    }

    // ---- Server calls -----------------------------------------------------

    /**
     * Market coverage from the server, cached for a day. Empty array when unavailable.
     * A refresh also drops cached keyword rows whose dataset version the server has
     * since replaced, so users never read a retired snapshot for a month.
     */
    public function markets() {
        $cached = Digispot_Lookup_Cache::get( Digispot_Lookup_Cache::TYPE_KEYWORD_MARKET, 'all' );
        if ( is_array( $cached ) && isset( $cached['markets'] ) ) {
            return $cached['markets'];
        }
        if ( get_transient( self::MARKETS_FAIL_TRANSIENT ) ) {
            return array(); // failed recently: callers fall back to the built-in markets
        }
        $res = $this->client->get( self::PATH_MARKETS );
        if ( empty( $res['ok'] ) || empty( $res['data']['ok'] ) || empty( $res['data']['data']['markets'] ) ) {
            // Every page view asks for coverage; one failure must not become one server call per request.
            set_transient( self::MARKETS_FAIL_TRANSIENT, 1, 15 * MINUTE_IN_SECONDS );
            return array();
        }
        $out = array();
        foreach ( (array) $res['data']['data']['markets'] as $m ) {
            $code = self::normalize_market( $m['market'] ?? '' );
            if ( '' === $code ) {
                continue;
            }
            $out[] = array(
                'market'          => $code,
                'keywords'        => (int) ( $m['keywords'] ?? 0 ),
                'dataset_version' => (string) ( $m['datasetVersion'] ?? '' ),
                'as_of'           => (string) ( $m['asOf'] ?? '' ),
                'cpc_currency'    => (string) ( $m['cpcCurrency'] ?? 'USD' ),
            );
        }
        if ( ! empty( $out ) ) {
            Digispot_Lookup_Cache::set( Digispot_Lookup_Cache::TYPE_KEYWORD_MARKET, 'all', array( 'markets' => $out ), Digispot_Lookup_Cache::TTL_MARKETS );
            foreach ( $out as $m ) {
                if ( '' !== $m['dataset_version'] ) {
                    Digispot_Lookup_Cache::invalidate_stale_version( Digispot_Lookup_Cache::TYPE_KEYWORD, $m['market'], $m['dataset_version'] );
                    Digispot_Lookup_Cache::invalidate_stale_version( Digispot_Lookup_Cache::TYPE_KEYWORD_METRIC, $m['market'], $m['dataset_version'] );
                }
            }
        }
        return $out;
    }

    /**
     * One keyword with similar keywords + cluster stats. Returns the UI payload:
     * { ok, cached, data|error, message, status }.
     */
    public function lookup( $keyword, $market ) {
        $norm = self::normalize_keyword( $keyword );
        if ( '' === $norm ) {
            return array(
                'ok'      => false,
                'cached'  => false,
                'error'   => 'BAD_REQUEST',
                'message' => sprintf( 'Enter a keyword between %d and %d characters.', self::MIN_LEN, self::MAX_LEN ),
                'status'  => 400,
            );
        }
        $key = Digispot_Lookup_Cache::key( $market, $norm );
        $hit = self::cache_get( Digispot_Lookup_Cache::TYPE_KEYWORD, $market, $norm, $keyword );
        if ( is_array( $hit ) ) {
            return $hit;
        }
        if ( self::cooling_down() ) {
            return array_merge( array( 'ok' => false, 'cached' => false, 'status' => 429 ), self::cooldown_error() );
        }

        $res = $this->client->post( self::PATH_LOOKUP, array( 'keyword' => $norm, 'market' => $market ) );
        $out = $this->envelope_to_payload( $res );
        if ( ! $out['ok'] ) {
            self::note_failure( $out['error'] );
        }
        // Only definitive answers are worth caching: hits for a month, confirmed misses for a day.
        if ( $out['ok'] ) {
            $version = isset( $out['data']['datasetVersion'] ) ? (string) $out['data']['datasetVersion'] : '';
            Digispot_Lookup_Cache::set(
                Digispot_Lookup_Cache::TYPE_KEYWORD,
                $key,
                $out,
                Digispot_Lookup_Cache::TTL_KEYWORD,
                array( 'subject' => $norm, 'market' => $market, 'dataset_version' => $version )
            );
        } elseif ( 'NOT_FOUND' === $out['error'] ) {
            Digispot_Lookup_Cache::set( Digispot_Lookup_Cache::TYPE_KEYWORD, $key, $out, Digispot_Lookup_Cache::TTL_NOT_FOUND, array( 'subject' => $norm, 'market' => $market ) );
        }
        return $out;
    }

    /**
     * Metrics for up to 20 keywords. Cached keywords never reach the server; a
     * server failure leaves the un-cached ones as found=false with the error attached.
     */
    /** How many of these keywords a batch would send to the server (not cached for this market). */
    public function uncached_count( array $keywords, $market ) {
        $n    = 0;
        $seen = array();
        foreach ( $keywords as $kw ) {
            $norm = self::normalize_keyword( $kw );
            if ( '' === $norm || isset( $seen[ $norm ] ) ) {
                continue;
            }
            $seen[ $norm ] = true;
            if ( ! is_array( self::cache_get( Digispot_Lookup_Cache::TYPE_KEYWORD_METRIC, $market, $norm, $kw ) ) ) {
                $n++;
            }
        }
        return min( $n, self::BATCH_MAX );
    }

    /**
     * The market server-side callers should use: the saved default, else the
     * locale's country only when the dataset covers it, else US — the same answer
     * the markets endpoint gives the UI. Uses the day-cached coverage list.
     */
    public function effective_default_market() {
        return self::default_market( wp_list_pluck( $this->markets(), 'market' ) );
    }

    public function batch( $keywords, $market, $timeout = 0 ) {
        $order = array();
        foreach ( (array) $keywords as $kw ) {
            $norm = self::normalize_keyword( $kw );
            if ( '' !== $norm && ! isset( $order[ $norm ] ) ) {
                $order[ $norm ] = (string) $kw;
            }
            if ( count( $order ) >= self::BATCH_MAX ) {
                break;
            }
        }

        $items   = array();
        $missing = array();
        foreach ( $order as $norm => $original ) {
            $hit = self::cache_get( Digispot_Lookup_Cache::TYPE_KEYWORD_METRIC, $market, $norm, $original );
            if ( is_array( $hit ) ) {
                unset( $hit['cached'], $hit['fetched_at'] );
                $items[ $norm ] = $hit;
            } else {
                $missing[] = $norm;
            }
        }

        $error   = null;
        $message = '';
        $charged = 0;
        if ( ! empty( $missing ) && self::cooling_down() ) {
            $cool    = self::cooldown_error();
            $error   = $cool['error'];
            $message = $cool['message'];
        } elseif ( ! empty( $missing ) ) {
            $opts = $timeout > 0 ? array( 'timeout' => (int) $timeout ) : array();
            $res  = $this->client->post( self::PATH_BATCH, array( 'keywords' => array_values( $missing ), 'market' => $market ), $opts );
            $env = $this->envelope_to_payload( $res );
            if ( $env['ok'] ) {
                // The server charges one lookup per keyword sent (KeywordPulseRateLimiter).
                $charged = count( $missing );
            }
            if ( $env['ok'] && ! empty( $env['data']['items'] ) ) {
                $version = isset( $env['data']['datasetVersion'] ) ? (string) $env['data']['datasetVersion'] : '';
                foreach ( (array) $env['data']['items'] as $item ) {
                    $norm = self::normalize_keyword( $item['keyword'] ?? '' );
                    if ( '' === $norm ) {
                        continue;
                    }
                    $row = array(
                        'keyword' => $norm,
                        'found'   => ! empty( $item['found'] ),
                        'metrics' => ! empty( $item['found'] ) && isset( $item['metrics'] ) ? $item['metrics'] : null,
                        // A miss carries its closest measured stand-in (server BATCH_CLOSEST_MAX per call).
                        'closest' => empty( $item['found'] ) && ! empty( $item['closest'] ) ? $item['closest'] : null,
                    );
                    $items[ $norm ] = $row;
                    Digispot_Lookup_Cache::set(
                        Digispot_Lookup_Cache::TYPE_KEYWORD_METRIC,
                        Digispot_Lookup_Cache::key( $market, $norm ),
                        $row,
                        $row['found'] ? Digispot_Lookup_Cache::TTL_KEYWORD : Digispot_Lookup_Cache::TTL_NOT_FOUND,
                        array( 'subject' => $norm, 'market' => $market, 'dataset_version' => $version )
                    );
                }
            } elseif ( ! $env['ok'] ) {
                $error   = $env['error'];
                $message = $env['message'];
                self::note_failure( $error );
            }
        }

        $ordered = array();
        foreach ( $order as $norm => $original ) {
            $row            = isset( $items[ $norm ] ) ? $items[ $norm ] : array( 'keyword' => $norm, 'found' => false, 'metrics' => null, 'closest' => null );
            $row['keyword'] = $original;
            if ( ! array_key_exists( 'closest', $row ) ) {
                $row['closest'] = null; // rows cached by 1.0.0 predate the field
            }
            $ordered[]      = $row;
        }

        $out = array( 'ok' => null === $error, 'items' => $ordered, 'charged' => $charged );
        if ( null !== $error ) {
            $out['error']   = $error;
            $out['message'] = $message;
        }
        return $out;
    }

    /** Shared with the other lookups — one error vocabulary for the UI. */
    private function envelope_to_payload( $res ) {
        return Digispot_Cloud_Lookups::envelope_to_payload( $res );
    }
}

// ---- REST -------------------------------------------------------------------

/** Editors research keywords; changing the site default market is an admin call. */
function digispot_keyword_pulse_editor_permission() {
    return current_user_can( 'edit_posts' );
}

/** Batch input: strings only, each sanitised, capped at the batch size. */
function digispot_keyword_pulse_sanitize_list( $value ) {
    $out = array();
    foreach ( (array) $value as $item ) {
        if ( is_scalar( $item ) ) {
            $out[] = sanitize_text_field( (string) $item );
        }
        if ( count( $out ) >= Digispot_Keyword_Pulse::BATCH_MAX ) {
            break;
        }
    }
    return $out;
}

/** Resolve the market for a request: explicit param, else the covered site default (same as the UI shows). */
function digispot_keyword_pulse_market_from( WP_REST_Request $request, Digispot_Keyword_Pulse $pulse ) {
    $explicit = Digispot_Keyword_Pulse::normalize_market( (string) $request->get_param( 'market' ) );
    return '' !== $explicit ? $explicit : $pulse->effective_default_market();
}

function digispot_keyword_pulse_markets_payload( Digispot_Keyword_Pulse $pulse, Digispot_Cloud_Client $client ) {
    $markets    = $client->is_connected() ? $pulse->markets() : array();
    $resolution = Digispot_Keyword_Pulse::resolve_site_market( wp_list_pluck( $markets, 'market' ) );
    return array(
        'connected'    => $client->is_connected(),
        'market'       => $resolution['market'],
        'markets'      => $markets,
        // Additive since 1.0.1: why this market, whether it is a guess, and the daily lookups left.
        'source'       => $resolution['source'],
        'guessed'      => $resolution['guessed'],
        'unsupported'  => $resolution['unsupported'],
        'market_label' => Digispot_Keyword_Demand::market_label( $resolution['market'] ),
        'quota'        => $client->is_connected() ? $pulse->quota() : null,
        'cooling_down' => Digispot_Keyword_Pulse::cooling_down(),
    );
}

function digispot_keyword_pulse_not_connected() {
    return array(
        'connected' => false,
        'ok'        => false,
        'error'     => 'NOT_CONNECTED',
        'message'   => __( 'Connect your Digispot account to look up keyword demand. It is free.', 'digispot-ai' ),
    );
}

add_action(
    'rest_api_init',
    function () {
        register_rest_route(
            'digispot-ai/v1',
            '/cloud/keywords/markets',
            array(
                'methods'             => 'GET',
                'permission_callback' => 'digispot_keyword_pulse_editor_permission',
                'callback'            => function () {
                    $client = new Digispot_Cloud_Client();
                    return rest_ensure_response( digispot_keyword_pulse_markets_payload( new Digispot_Keyword_Pulse( $client ), $client ) );
                },
            )
        );

        register_rest_route(
            'digispot-ai/v1',
            '/cloud/keywords/market',
            array(
                'methods'             => 'POST',
                'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
                'args'                => array(
                    'market' => array( 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
                ),
                'callback'            => function ( WP_REST_Request $request ) {
                    $market = Digispot_Keyword_Pulse::normalize_market( (string) $request->get_param( 'market' ) );
                    if ( '' === $market ) {
                        return new WP_Error( 'bad_market', __( 'Market must be a two-letter country code.', 'digispot-ai' ), array( 'status' => 400 ) );
                    }
                    update_option( Digispot_Keyword_Pulse::OPT_MARKET, $market, false );
                    $client = new Digispot_Cloud_Client();
                    return rest_ensure_response( digispot_keyword_pulse_markets_payload( new Digispot_Keyword_Pulse( $client ), $client ) );
                },
            )
        );

        register_rest_route(
            'digispot-ai/v1',
            '/cloud/keywords/lookup',
            array(
                'methods'             => 'POST',
                'permission_callback' => 'digispot_keyword_pulse_editor_permission',
                'args'                => array(
                    'keyword' => array( 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
                    'market'  => array( 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
                ),
                'callback'            => function ( WP_REST_Request $request ) {
                    $client = new Digispot_Cloud_Client();
                    if ( ! $client->is_connected() ) {
                        return rest_ensure_response( digispot_keyword_pulse_not_connected() );
                    }
                    $pulse  = new Digispot_Keyword_Pulse( $client );
                    $market = digispot_keyword_pulse_market_from( $request, $pulse );
                    $out    = $pulse->lookup( (string) $request->get_param( 'keyword' ), $market );
                    $out['connected'] = true;
                    $out['market']    = $market;
                    return rest_ensure_response( $out );
                },
            )
        );

        register_rest_route(
            'digispot-ai/v1',
            '/cloud/keywords/batch',
            array(
                'methods'             => 'POST',
                'permission_callback' => 'digispot_keyword_pulse_editor_permission',
                'args'                => array(
                    'keywords' => array(
                        'required'          => true,
                        'type'              => 'array',
                        'items'             => array( 'type' => 'string' ),
                        'sanitize_callback' => 'digispot_keyword_pulse_sanitize_list',
                    ),
                    'market'   => array( 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
                ),
                'callback'            => function ( WP_REST_Request $request ) {
                    $client = new Digispot_Cloud_Client();
                    if ( ! $client->is_connected() ) {
                        $out          = digispot_keyword_pulse_not_connected();
                        $out['items'] = array();
                        return rest_ensure_response( $out );
                    }
                    $pulse  = new Digispot_Keyword_Pulse( $client );
                    $market = digispot_keyword_pulse_market_from( $request, $pulse );
                    $out    = $pulse->batch( (array) $request->get_param( 'keywords' ), $market );
                    $out['connected'] = true;
                    $out['market']    = $market;
                    return rest_ensure_response( $out );
                },
            )
        );
    }
);
