<?php
/**
 * Digispot Cloud client — the ONE HTTP path from this plugin to api.digispot.ai.
 *
 * The WordPress plugin is the thin execution layer; digispot-server is the brain
 * (rank tracking, keyword demand, backlinks, crawl audits, managed AI). Every
 * feature that talks to the platform goes through this client so that auth,
 * client identification, TLS policy, timeouts and error mapping stay in one place:
 *
 *   - Auth: an extension token (`ext_…`) from app.digispot.ai as `Authorization:
 *     Bearer`. Resolution order: DIGISPOT_CLOUD_TOKEN constant → the token stored
 *     by Settings → Cloud (AES-256-CBC at rest, keyed from wp-config salts, same
 *     scheme as Digispot_AI_Key_Store) → DIGISPOT_EXT_KEY constant → the managed-AI
 *     key saved by Settings → AI Provider. One Digispot account connection is enough.
 *   - `X-Digispot-Client: wordpress`: the token scheme is shared with the Chrome
 *     extension, so the server needs the header to bill and rate-limit us as the
 *     WordPress surface (server-side clients are exempt from per-IP throttles).
 *   - `X-Digispot-Site` (the site's host, e.g. `example.com`) and `X-Digispot-Site-Name`
 *     (the site title WordPress reports, percent-encoded because headers are ASCII): which
 *     WordPress site an account call comes from. Sent only on calls a connected account makes;
 *     disclosed in readme.txt under the Digispot AI API.
 *   - TLS verification follows digispot_ai_sslverify() (always on in production).
 *   - Uses the WordPress HTTP API only (wp_remote_request); never curl.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Cloud_Client {

    /** Encrypted token blob + cached connection metadata. */
    const OPT_TOKEN   = 'digispot_cloud_token';
    const OPT_META    = 'digispot_cloud_meta';   // { connected_at, plan, project_domain }
    const CONST_TOKEN = 'DIGISPOT_CLOUD_TOKEN';
    const CONST_BASE  = 'DIGISPOT_CLOUD_BASE_URL';
    const CIPHER      = 'aes-256-cbc';

    /** The managed-AI account key saved by Settings → AI Provider (same ext_ scheme). */
    const OPT_AI_KEY   = 'digispot_ext_key';
    const CONST_AI_KEY = 'DIGISPOT_EXT_KEY';

    /** Default server base; override with DIGISPOT_CLOUD_BASE_URL for dev/staging. */
    const DEFAULT_BASE_URL = 'https://api.digispot.ai';
    /**
     * Paid SEO data (/api/v1/keywords/*) is served on the app host — the same one the desktop
     * Spider uses. api.digispot.ai's edge only admits /extension, /lookups and /wordpress/track.
     */
    const DEFAULT_DATA_BASE_URL = 'https://app.digispot.ai';
    const CONST_DATA_BASE       = 'DIGISPOT_CLOUD_DATA_BASE_URL';

    const CLIENT_HEADER  = 'X-Digispot-Client';
    const CLIENT_NAME    = 'wordpress';
    const SITE_HEADER      = 'X-Digispot-Site';
    const SITE_NAME_HEADER = 'X-Digispot-Site-Name';
    const DEFAULT_TIMEOUT = 15;

    /** Bytes read from a response. Generous: keyword and backlink lists can be large. */
    const MAX_RESPONSE_BYTES = 10485760;

    /**
     * Base URL of the digispot-server API (no trailing slash).
     */
    public function base_url() {
        if ( defined( self::CONST_BASE ) && constant( self::CONST_BASE ) ) {
            return untrailingslashit( (string) constant( self::CONST_BASE ) );
        }
        $opt = get_option( 'digispot_cloud_base_url' );
        return untrailingslashit( $opt ? (string) $opt : self::DEFAULT_BASE_URL );
    }

    /**
     * Base URL for the paid SEO-data endpoints. A developer pointing the main base at a local
     * server gets the same server for data too, so one override covers a local stack.
     */
    public function data_base_url() {
        if ( defined( self::CONST_DATA_BASE ) && constant( self::CONST_DATA_BASE ) ) {
            return untrailingslashit( (string) constant( self::CONST_DATA_BASE ) );
        }
        $base = $this->base_url();
        return untrailingslashit( self::DEFAULT_BASE_URL ) === $base ? self::DEFAULT_DATA_BASE_URL : $base;
    }

    /**
     * The domain this install maps to a server project (normalized, no scheme/www).
     */
    public function site_domain() {
        $host = wp_parse_url( home_url(), PHP_URL_HOST );
        $host = is_string( $host ) ? strtolower( $host ) : '';
        return preg_replace( '/^www\./', '', $host );
    }

    // ---- Token storage ----------------------------------------------------

    /** True when any Digispot account token is available (constant, Cloud, or managed-AI key). */
    public function is_connected() {
        return '' !== $this->get_token();
    }

    /** Raw token in resolution order (see file header). Empty string when absent. */
    public function get_token() {
        if ( defined( self::CONST_TOKEN ) && constant( self::CONST_TOKEN ) ) {
            return (string) constant( self::CONST_TOKEN );
        }
        $blob = get_option( self::OPT_TOKEN, '' );
        if ( $blob ) {
            $plain = $this->decrypt( (string) $blob );
            if ( '' !== $plain ) {
                return $plain;
            }
        }
        return $this->ai_key();
    }

    /**
     * Where the active token comes from: 'constant' | 'cloud' | 'ai' | '' (none).
     * Lets the UI say "using your Digispot AI key" instead of showing a phantom connection.
     */
    public function token_source() {
        if ( defined( self::CONST_TOKEN ) && constant( self::CONST_TOKEN ) ) {
            return 'constant';
        }
        $blob = get_option( self::OPT_TOKEN, '' );
        if ( $blob && '' !== $this->decrypt( (string) $blob ) ) {
            return 'cloud';
        }
        return '' !== $this->ai_key() ? 'ai' : '';
    }

    /** The managed-AI key (constant wins over the option). Empty string when absent. */
    private function ai_key() {
        if ( class_exists( 'Digispot_AI_Key_Store' ) ) {
            return Digispot_AI_Key_Store::get_managed(); // handles the constant + encrypted/legacy option
        }
        if ( defined( self::CONST_AI_KEY ) && constant( self::CONST_AI_KEY ) ) {
            return (string) constant( self::CONST_AI_KEY );
        }
        return (string) get_option( self::OPT_AI_KEY, '' );
    }

    /** Store (encrypted) or, with an empty string, clear the Cloud token + metadata. */
    public function set_token( $token ) {
        $token = is_string( $token ) ? trim( $token ) : '';
        if ( '' === $token ) {
            delete_option( self::OPT_TOKEN );
            delete_option( self::OPT_META );
            return;
        }
        update_option( self::OPT_TOKEN, $this->encrypt( $token ), false );
    }

    /** Masked token for the UI: ext_…last4. Empty when not set. */
    public function masked_token() {
        $t = $this->get_token();
        if ( '' === $t ) {
            return '';
        }
        return 'ext_' . str_repeat( '•', 8 ) . substr( $t, -4 );
    }

    /** Cached connection metadata (plan, connected_at, project_domain). */
    public function meta() {
        $m = get_option( self::OPT_META, array() );
        return is_array( $m ) ? $m : array();
    }

    // ---- HTTP -------------------------------------------------------------

    /**
     * Authenticated GET against the server. Returns:
     *   [ 'ok' => bool, 'status' => int, 'data' => mixed, 'error' => string, 'code' => string ]
     * `data` is the decoded JSON body on success AND on server-side failures (so
     * callers can read the server's own error envelope); `code` is one of
     * not_connected | transport_error | unauthorized | rate_limited | server_error.
     * Never throws; callers branch on 'ok'.
     *
     * @param string $path  Server path beginning with '/'.
     * @param array  $query Optional query args.
     * @param array  $opts  Optional: 'token' (override the stored token), 'timeout' (seconds),
     *                      'host' => 'data' for the paid SEO-data endpoints (see data_base_url()).
     */
    public function get( $path, $query = array(), $opts = array() ) {
        return $this->request( 'GET', $path, $query, null, $opts );
    }

    /** Authenticated POST (JSON body). Same return shape and options as get(). */
    public function post( $path, $body = array(), $opts = array() ) {
        return $this->request( 'POST', $path, array(), $body, $opts );
    }

    /**
     * Authenticated request with any verb (PUT, PATCH, DELETE for add-ons). Same return shape
     * and options as get(); $body null sends no body.
     */
    public function send( $method, $path, $body = null, $query = array(), $opts = array() ) {
        $method = strtoupper( (string) $method );
        if ( ! in_array( $method, array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
            return $this->fail( 0, 'transport_error', 'Unsupported HTTP method.' );
        }
        return $this->request( $method, $path, (array) $query, $body, (array) $opts );
    }

    private function request( $method, $path, $query, $body, $opts ) {
        $token = isset( $opts['token'] ) && is_string( $opts['token'] ) && '' !== trim( $opts['token'] )
            ? trim( $opts['token'] )
            : $this->get_token();
        if ( '' === $token ) {
            return $this->fail( 0, 'not_connected', 'No Digispot account token configured.' );
        }

        $base = ( isset( $opts['host'] ) && 'data' === $opts['host'] ) ? $this->data_base_url() : $this->base_url();
        $url  = $base . $path;
        if ( ! empty( $query ) ) {
            $url = add_query_arg( array_map( 'rawurlencode', $query ), $url );
        }

        $args = array(
            'method'     => $method,
            'timeout'    => isset( $opts['timeout'] ) ? max( 1, (int) $opts['timeout'] ) : self::DEFAULT_TIMEOUT,
            'sslverify'  => $this->sslverify( $base ),
            'user-agent' => $this->user_agent(),
            'limit_response_size' => self::MAX_RESPONSE_BYTES,
            'headers'    => array(
                'Authorization'     => 'Bearer ' . $token,
                'Accept'            => 'application/json',
                self::CLIENT_HEADER => self::CLIENT_NAME,
            ) + self::site_headers(),
        );
        if ( null !== $body ) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body']                    = wp_json_encode( $body );
        }

        $resp = wp_remote_request( $url, $args );
        if ( is_wp_error( $resp ) ) {
            return $this->fail( 0, 'transport_error', $resp->get_error_message() );
        }

        $status = (int) wp_remote_retrieve_response_code( $resp );
        $raw    = wp_remote_retrieve_body( $resp );
        $data   = json_decode( $raw, true );

        if ( $status >= 200 && $status < 300 && null === $data && strlen( (string) $raw ) >= self::MAX_RESPONSE_BYTES ) {
            return $this->fail( $status, 'response_too_large', 'Digispot returned more data than this site reads at once (10 MB).' );
        }
        if ( $status >= 200 && $status < 300 ) {
            $out = array( 'ok' => true, 'status' => $status, 'data' => $data, 'error' => '', 'code' => '' );
            // What a billable data call actually charged, when the server says (X-*-Credits-Used).
            foreach ( array( 'x-backlink-credits-used', 'x-domain-credits-used', 'x-credits-used' ) as $header ) {
                $value = wp_remote_retrieve_header( $resp, $header );
                if ( '' !== $value && is_numeric( $value ) ) {
                    $out['credits_used'] = (int) $value;
                    break;
                }
            }
            return $out;
        }
        if ( 401 === $status || 403 === $status ) {
            $out = $this->fail( $status, 'unauthorized', 'Digispot token rejected (401/403). Reconnect with a valid token.', $data );
            // An HTML page is an edge or firewall block, not the API's own answer (the API answers JSON or nothing).
            $out['edge_block'] = false !== stripos( (string) wp_remote_retrieve_header( $resp, 'content-type' ), 'text/html' );
            return $out;
        }
        $msg = is_array( $data ) && ! empty( $data['message'] ) && is_string( $data['message'] )
            ? $data['message']
            : ( is_array( $data ) && ! empty( $data['error'] ) && is_string( $data['error'] ) ? $data['error'] : 'Server returned HTTP ' . $status );
        if ( 429 === $status ) {
            return $this->fail( $status, 'rate_limited', $msg, $data );
        }
        return $this->fail( $status, 'server_error', $msg, $data );
    }

    private function fail( $status, $code, $message, $data = null ) {
        return array( 'ok' => false, 'status' => (int) $status, 'data' => $data, 'error' => $message, 'code' => $code );
    }

    /**
     * The account token travels on every call, so TLS is always verified against the
     * real API — on staging too. Only a developer pointing DIGISPOT_CLOUD_BASE_URL (or
     * the base-url option) at a self-signed local server on a local/development site
     * may skip verification.
     */
    private function sslverify( $base ) {
        $custom_base = ! in_array( $base, array( self::DEFAULT_BASE_URL, self::DEFAULT_DATA_BASE_URL ), true );
        $dev_site    = in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
        return ! ( $custom_base && $dev_site );
    }

    /** Identifies this install to the server the way the audit fetchers do to sites. */
    /**
     * The site's host and name for X-Digispot-Site / X-Digispot-Site-Name. The name is the
     * site title as WordPress reports it (the Site & Branding title when one is set). Empty
     * values are left out.
     *
     * @return array<string,string>
     */
    public static function site_headers() {
        $out  = array();
        $host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
        if ( '' !== $host ) {
            $out[ self::SITE_HEADER ] = $host;
        }
        $name = self::encode_site_name( (string) get_option( 'blogname', '' ) );
        if ( '' !== $name ) {
            $out[ self::SITE_NAME_HEADER ] = $name;
        }
        return $out;
    }

    /** A site title as a header value: entities decoded, one line, at most 200 characters, percent-encoded (headers are ASCII). */
    public static function encode_site_name( $name ) {
        $name = trim( (string) preg_replace( '/\s+/u', ' ', wp_specialchars_decode( (string) $name, ENT_QUOTES ) ) );
        if ( '' === $name ) {
            return '';
        }
        return rawurlencode( function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 200 ) : substr( $name, 0, 200 ) );
    }

    private function user_agent() {
        $ver = defined( 'DIGISPOT_AI_VERSION' ) ? DIGISPOT_AI_VERSION : '0';
        return 'DigispotSEO/' . $ver . ' (WordPress/' . get_bloginfo( 'version' ) . '; +' . home_url( '/' ) . ')';
    }

    // ---- Crypto (mirrors Digispot_AI_Key_Store) ---------------------------

    private function secret() {
        $material = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'AUTH_SALT' ) ? AUTH_SALT : '' );
        if ( '' === $material ) {
            $material = (string) get_option( 'digispot_cloud_kdf_fallback' );
            if ( '' === $material ) {
                $material = wp_generate_password( 64, true, true );
                update_option( 'digispot_cloud_kdf_fallback', $material, false );
            }
        }
        return hash( 'sha256', 'digispot-cloud|' . $material, true );
    }

    private function encrypt( $plaintext ) {
        $iv     = openssl_random_pseudo_bytes( openssl_cipher_iv_length( self::CIPHER ) );
        $cipher = openssl_encrypt( $plaintext, self::CIPHER, $this->secret(), OPENSSL_RAW_DATA, $iv );
        return base64_encode( $iv . $cipher );
    }

    private function decrypt( $blob ) {
        $raw = base64_decode( $blob, true );
        if ( false === $raw ) {
            return '';
        }
        $ivlen  = openssl_cipher_iv_length( self::CIPHER );
        $iv     = substr( $raw, 0, $ivlen );
        $cipher = substr( $raw, $ivlen );
        $plain  = openssl_decrypt( $cipher, self::CIPHER, $this->secret(), OPENSSL_RAW_DATA, $iv );
        return false === $plain ? '' : $plain;
    }
}

/**
 * GET /api/v1/extension/usage, shared by Keyword Pulse (daily lookups), keyword
 * research (data credits) and Digispot_Access::usage(). Free on the server;
 * cached 10 minutes in the `digispot_cloud_usage` transient. Null when unavailable.
 */
function digispot_cloud_usage( Digispot_Cloud_Client $client, $refresh = false ) {
    $cached = $refresh ? false : get_transient( 'digispot_cloud_usage' );
    if ( is_array( $cached ) ) {
        return $cached;
    }
    $res = $client->get( '/api/v1/extension/usage' );
    if ( empty( $res['ok'] ) || ! is_array( $res['data'] ) ) {
        Digispot_Logger::debug( 'Digispot Cloud usage unavailable', array( 'error' => $res['error'] ?? '' ) );
        return null;
    }
    set_transient( 'digispot_cloud_usage', $res['data'], 10 * MINUTE_IN_SECONDS );
    return $res['data'];
}
