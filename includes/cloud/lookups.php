<?php
/**
 * Free Digispot lookups beyond keywords: domain age (WHOIS/RDAP), Chrome UX
 * Report field data, and PageSpeed lab runs through the server's own Google key.
 *
 * All three are free with any Digispot account (no credits), answer from the
 * server's caches, and are cached again here in Digispot_Lookup_Cache because
 * they barely change: a registration date never, CrUX daily, PageSpeed daily.
 *
 * Routes (namespace digispot-ai/v1, edit_posts):
 *   GET  /cloud/site-age               → { connected, ok, data: { domain, birth_at, age_days, registrar?, expiry_date? }, cached }
 *   POST /cloud/web-vitals             → { url?, origin?, form_factor? } CrUX p75s + histograms for this site (defaults to the origin)
 *
 * PageSpeed has no route of its own: Digispot_PageSpeed_Insights::analyze() calls
 * Digispot_Cloud_Lookups::pagespeed() when no Google API key is configured, so
 * the existing Performance → PageSpeed tab and the Core Web Vitals audit checker
 * work out of the box for connected sites.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Cloud_Lookups {

    const PATH_SITE_AGE  = '/api/v1/lookups/site-age';
    const PATH_CRUX      = '/api/v1/lookups/crux/query';
    const PATH_PAGESPEED = '/api/v1/lookups/pagespeed';

    const CRUX_FORM_FACTORS = array( 'PHONE', 'DESKTOP', 'TABLET' );

    /** @var Digispot_Cloud_Client */
    private $client;

    public function __construct( ?Digispot_Cloud_Client $client = null ) {
        $this->client = $client ? $client : new Digispot_Cloud_Client();
    }

    // ---- Domain age -------------------------------------------------------

    /** Registration data for this site's domain. */
    public function site_age( $domain = '' ) {
        $domain = '' !== $domain ? strtolower( $domain ) : $this->client->site_domain();
        $key    = Digispot_Lookup_Cache::key( $domain );
        $hit    = Digispot_Lookup_Cache::get( Digispot_Lookup_Cache::TYPE_SITE_AGE, $key );
        if ( is_array( $hit ) ) {
            return $hit;
        }
        $res = $this->client->post( self::PATH_SITE_AGE, array( 'url' => $domain ) );
        $out = self::envelope_to_payload( $res );
        if ( $out['ok'] ) {
            Digispot_Lookup_Cache::set( Digispot_Lookup_Cache::TYPE_SITE_AGE, $key, $out, Digispot_Lookup_Cache::TTL_SITE_AGE, array( 'subject' => $domain ) );
        } elseif ( in_array( $out['error'], array( 'NOT_FOUND', 'BAD_REQUEST' ), true ) ) {
            // Both are definite answers for this domain (e.g. "localhost" or an IP is
            // rejected); asking again on every dashboard load only adds a remote round trip.
            Digispot_Lookup_Cache::set( Digispot_Lookup_Cache::TYPE_SITE_AGE, $key, $out, Digispot_Lookup_Cache::TTL_NOT_FOUND, array( 'subject' => $domain ) );
        }
        return $out;
    }

    // ---- CrUX field data --------------------------------------------------

    /**
     * Chrome UX Report record for a URL or origin (28-day rolling p75s).
     * Pass either 'url' or 'origin'; $form_factor in PHONE|DESKTOP|TABLET or '' for all.
     */
    public function crux( $url, $origin, $form_factor = '' ) {
        $form_factor = strtoupper( (string) $form_factor );
        if ( ! in_array( $form_factor, self::CRUX_FORM_FACTORS, true ) ) {
            $form_factor = '';
        }
        $subject = '' !== $url ? $url : $origin;
        $key     = Digispot_Lookup_Cache::key( '' !== $url ? 'u:' . $url : 'o:' . $origin, $form_factor );
        $hit     = Digispot_Lookup_Cache::get( Digispot_Lookup_Cache::TYPE_CRUX, $key );
        if ( is_array( $hit ) ) {
            return $hit;
        }
        $body = '' !== $url ? array( 'url' => $url ) : array( 'origin' => $origin );
        if ( '' !== $form_factor ) {
            $body['formFactor'] = $form_factor;
        }
        $res = $this->client->post( self::PATH_CRUX, $body );
        $out = self::envelope_to_payload( $res );
        if ( $out['ok'] ) {
            $out['data'] = self::slim_crux( $out['data'] );
            Digispot_Lookup_Cache::set( Digispot_Lookup_Cache::TYPE_CRUX, $key, $out, Digispot_Lookup_Cache::TTL_CRUX, array( 'subject' => $subject ) );
        } elseif ( 'NOT_FOUND' === $out['error'] ) {
            Digispot_Lookup_Cache::set( Digispot_Lookup_Cache::TYPE_CRUX, $key, $out, Digispot_Lookup_Cache::TTL_NOT_FOUND, array( 'subject' => $subject ) );
        }
        return $out;
    }

    /**
     * Reduce the raw CrUX record to what the UI renders: per metric the p75 and the
     * good / needs-improvement / poor shares, plus the collection window.
     */
    public static function slim_crux( $raw ) {
        $record  = is_array( $raw ) && isset( $raw['record'] ) ? $raw['record'] : array();
        $metrics = array();
        foreach ( (array) ( $record['metrics'] ?? array() ) as $name => $m ) {
            if ( ! is_array( $m ) ) {
                continue;
            }
            $p75 = $m['percentiles']['p75'] ?? null;
            $hist = array();
            foreach ( (array) ( $m['histogram'] ?? array() ) as $bin ) {
                $hist[] = isset( $bin['density'] ) ? (float) $bin['density'] : 0.0;
            }
            $metrics[ $name ] = array(
                'p75'       => is_numeric( $p75 ) ? (float) $p75 : null,
                'histogram' => $hist,   // [good, needs improvement, poor]
            );
        }
        return array(
            'key'               => $record['key'] ?? array(),
            'collection_period' => $record['collectionPeriod'] ?? null,
            'metrics'           => $metrics,
        );
    }

    // ---- PageSpeed (server-side Google key) -------------------------------

    /**
     * Lighthouse lab run + CrUX overlay through the server. Returns the same
     * shape as Digispot_PageSpeed_Insights::parse_response() so every existing
     * consumer (Performance tab, CWV checker) is unaware of the source.
     *
     * @return array{status:string,cached?:bool,fetched_at?:string,message?:string,data?:array}
     */
    public function pagespeed( $url, $strategy = 'mobile', $force = false, $timeout = 60 ) {
        $strategy = 'desktop' === $strategy ? 'desktop' : 'mobile';
        $key      = Digispot_Lookup_Cache::key( $url, $strategy );
        if ( ! $force ) {
            $hit = Digispot_Lookup_Cache::get( Digispot_Lookup_Cache::TYPE_PAGESPEED, $key );
            if ( is_array( $hit ) ) {
                return $hit;
            }
        }
        $res = $this->client->post( self::PATH_PAGESPEED, array( 'url' => $url, 'strategy' => $strategy ), array( 'timeout' => $timeout ) );
        $env = self::envelope_to_payload( $res );
        if ( ! $env['ok'] ) {
            return array( 'status' => 'error', 'message' => $env['message'], 'error' => $env['error'] );
        }
        $out = array(
            'status'     => 'ok',
            'cached'     => false,
            'source'     => 'digispot',
            'fetched_at' => gmdate( 'c' ),
            'data'       => self::pagespeed_to_parsed( $env['data'], $url, $strategy ),
        );
        Digispot_Lookup_Cache::set( Digispot_Lookup_Cache::TYPE_PAGESPEED, $key, $out, Digispot_Lookup_Cache::TTL_PAGESPEED, array( 'subject' => $url ) );
        return $out;
    }

    /** Map the server's PageSpeedSummary onto the plugin's parsed PSI shape. */
    public static function pagespeed_to_parsed( $summary, $url, $strategy ) {
        $metrics = is_array( $summary['metrics'] ?? null ) ? $summary['metrics'] : array();
        $num     = static function ( $name, $divisor = 1 ) use ( $metrics ) {
            if ( ! isset( $metrics[ $name ]['value'] ) || ! is_numeric( $metrics[ $name ]['value'] ) ) {
                return null;
            }
            return $metrics[ $name ]['value'] / $divisor;
        };
        $ops = array();
        foreach ( (array) ( $summary['opportunities'] ?? array() ) as $a ) {
            if ( ! is_array( $a ) ) {
                continue;
            }
            $ops[] = array(
                'id'         => (string) ( $a['id'] ?? '' ),
                'title'      => (string) ( $a['title'] ?? ( $a['id'] ?? '' ) ),
                'display'    => (string) ( $a['displayValue'] ?? '' ),
                'savings_ms' => isset( $a['savingsMs'] ) && is_numeric( $a['savingsMs'] ) ? (float) $a['savingsMs'] : null,
            );
        }
        // Field INP (CrUX overlay) when the lab run has none — same precedence as Google's UI.
        $field = is_array( $summary['fieldData']['metrics'] ?? null ) ? $summary['fieldData']['metrics'] : array();
        $inp   = isset( $field['INTERACTION_TO_NEXT_PAINT']['p75'] ) && is_numeric( $field['INTERACTION_TO_NEXT_PAINT']['p75'] )
            ? (float) $field['INTERACTION_TO_NEXT_PAINT']['p75']
            : null;
        return array(
            'url'               => $url,
            'strategy'          => $strategy,
            'performance_score' => isset( $summary['scores']['performance'] ) ? (int) $summary['scores']['performance'] : null,
            'lcp'               => $num( 'largestContentfulPaint', 1000 ),
            'inp'               => $inp,
            'fid'               => null,
            'cls'               => $num( 'cumulativeLayoutShift' ),
            'fcp'               => $num( 'firstContentfulPaint', 1000 ),
            'tbt'               => $num( 'totalBlockingTime' ),
            'si'                => $num( 'speedIndex', 1000 ),
            'tti'               => $num( 'interactive', 1000 ),
            'ttfb'              => $num( 'timeToFirstByte' ),
            'opportunities'     => array_slice( $ops, 0, 5 ),
            // Filled once the server passes Lighthouse's LCP element through; null until then.
            'lcp_element'       => is_array( $summary['lcpElement'] ?? null ) ? Digispot_PageSpeed_Insights::lcp_element_from_summary( $summary['lcpElement'] ) : null,
            'field_data'        => $summary['fieldData'] ?? null,
            'scores'            => $summary['scores'] ?? null,
        );
    }

    // ---- Shared -----------------------------------------------------------

    /** Collapse the cloud client's result + the server's LookupResponseEnvelope into one flat payload. */
    public static function envelope_to_payload( $res ) {
        $body = isset( $res['data'] ) && is_array( $res['data'] ) ? $res['data'] : array();
        if ( ! empty( $res['ok'] ) && ! empty( $body['ok'] ) ) {
            return array( 'ok' => true, 'cached' => false, 'data' => $body['data'] ?? null, 'status' => 200 );
        }
        $error   = isset( $body['error'] ) && is_string( $body['error'] ) ? $body['error'] : '';
        $message = isset( $body['message'] ) && is_string( $body['message'] ) ? $body['message'] : '';
        if ( '' === $error ) {
            $code  = isset( $res['code'] ) ? $res['code'] : 'server_error';
            $error = 'unauthorized' === $code ? 'UNAUTHORIZED' : ( 'not_connected' === $code ? 'NOT_CONNECTED' : ( 'rate_limited' === $code ? 'QUOTA_EXCEEDED' : 'SERVICE_UNAVAILABLE' ) );
        }
        if ( '' === $message ) {
            $message = ! empty( $res['error'] ) ? (string) $res['error'] : __( 'Digispot lookup is unavailable right now. Try again in a minute.', 'digispot-ai' );
        }
        return array(
            'ok'      => false,
            'cached'  => false,
            'error'   => $error,
            'message' => $message,
            'status'  => isset( $res['status'] ) ? (int) $res['status'] : 0,
        );
    }
}

// ---- REST -------------------------------------------------------------------

add_action(
    'rest_api_init',
    function () {
        register_rest_route(
            'digispot-ai/v1',
            '/cloud/site-age',
            array(
                'methods'             => 'GET',
                'permission_callback' => 'digispot_keyword_pulse_editor_permission',
                'callback'            => function () {
                    $client = new Digispot_Cloud_Client();
                    if ( ! $client->is_connected() ) {
                        return rest_ensure_response( array( 'connected' => false, 'ok' => false, 'error' => 'NOT_CONNECTED', 'domain' => $client->site_domain() ) );
                    }
                    $out              = ( new Digispot_Cloud_Lookups( $client ) )->site_age();
                    $out['connected'] = true;
                    $out['domain']    = $client->site_domain();
                    return rest_ensure_response( $out );
                },
            )
        );

        register_rest_route(
            'digispot-ai/v1',
            '/cloud/web-vitals',
            array(
                'methods'             => 'POST',
                'permission_callback' => 'digispot_keyword_pulse_editor_permission',
                'args'                => array(
                    'url'         => array( 'required' => false, 'type' => 'string', 'sanitize_callback' => 'esc_url_raw' ),
                    'form_factor' => array( 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
                ),
                'callback'            => function ( WP_REST_Request $request ) {
                    $client = new Digispot_Cloud_Client();
                    if ( ! $client->is_connected() ) {
                        return rest_ensure_response( array( 'connected' => false, 'ok' => false, 'error' => 'NOT_CONNECTED' ) );
                    }
                    $url = (string) $request->get_param( 'url' );
                    // Only this site's own pages: anything else is a different site's data and a quota drain.
                    $site_host = wp_parse_url( home_url(), PHP_URL_HOST );
                    if ( '' !== $url && strcasecmp( (string) wp_parse_url( $url, PHP_URL_HOST ), (string) $site_host ) !== 0 ) {
                        return new WP_Error( 'foreign_url', __( 'Web vitals can only be looked up for pages on this site.', 'digispot-ai' ), array( 'status' => 400 ) );
                    }
                    // A CrUX origin is scheme + host (+ port) only — never a subdirectory install path.
                    $origin = '';
                    if ( '' === $url ) {
                        $parts  = wp_parse_url( home_url() );
                        $origin = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
                    }
                    $out    = ( new Digispot_Cloud_Lookups( $client ) )->crux( $url, $origin, (string) $request->get_param( 'form_factor' ) );
                    $out['connected'] = true;
                    $out['subject']   = '' !== $url ? $url : $origin;
                    return rest_ensure_response( $out );
                },
            )
        );
    }
);
