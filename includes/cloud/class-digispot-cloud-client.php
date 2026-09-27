<?php
/**
 * Digispot Cloud client — the bridge to the digispot-server platform.
 *
 * The WordPress plugin is the thin execution layer; digispot-server is the brain
 * (rank tracking, backlinks, crawl audits, AI content). This client holds the
 * extension token, maps this install to a server "project" by domain, and makes
 * authenticated requests so plugin-side panels can surface server-held SEO data.
 *
 * Auth: an extension token (`ext_…`) issued at app.digispot.ai, sent as
 * `Authorization: Bearer ext_…`. Stored encrypted at rest (AES-256-CBC keyed
 * from wp-config salts — same scheme as Digispot_AI_Key_Store), so a DB dump
 * alone never exposes it. A wp-config constant (DIGISPOT_CLOUD_TOKEN) overrides.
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

    /** Default server base; override with DIGISPOT_CLOUD_BASE_URL for dev/staging. */
    const DEFAULT_BASE_URL = 'https://api.digispot.ai';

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
     * The domain this install maps to a server project (normalized, no scheme/www).
     */
    public function site_domain() {
        $host = wp_parse_url( home_url(), PHP_URL_HOST );
        $host = is_string( $host ) ? strtolower( $host ) : '';
        return preg_replace( '/^www\./', '', $host );
    }

    // ---- Token storage ----------------------------------------------------

    /** True when a token is configured (constant or stored). */
    public function is_connected() {
        return '' !== $this->get_token();
    }

    /** Raw token (constant wins over stored). Empty string when absent. */
    public function get_token() {
        if ( defined( self::CONST_TOKEN ) && constant( self::CONST_TOKEN ) ) {
            return (string) constant( self::CONST_TOKEN );
        }
        $blob = get_option( self::OPT_TOKEN, '' );
        return $blob ? $this->decrypt( (string) $blob ) : '';
    }

    /** Store (encrypted) or, with an empty string, clear the token + metadata. */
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
     *   [ 'ok' => bool, 'status' => int, 'data' => mixed, 'error' => string ]
     * Never throws; callers branch on 'ok'.
     *
     * @param string $path  Server path beginning with '/'.
     * @param array  $query Optional query args.
     */
    public function get( $path, $query = array() ) {
        return $this->request( 'GET', $path, $query, null );
    }

    /** Authenticated POST (JSON body). Same return shape as get(). */
    public function post( $path, $body = array() ) {
        return $this->request( 'POST', $path, array(), $body );
    }

    private function request( $method, $path, $query, $body ) {
        $token = $this->get_token();
        if ( '' === $token ) {
            return $this->fail( 0, 'not_connected', 'No Digispot Cloud token configured.' );
        }

        $url = $this->base_url() . $path;
        if ( ! empty( $query ) ) {
            $url = add_query_arg( array_map( 'rawurlencode', $query ), $url );
        }

        $args = array(
            'method'  => $method,
            'timeout' => 15,
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Accept'        => 'application/json',
            ),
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

        if ( $status >= 200 && $status < 300 ) {
            return array( 'ok' => true, 'status' => $status, 'data' => $data, 'error' => '' );
        }
        if ( 401 === $status || 403 === $status ) {
            return $this->fail( $status, 'unauthorized', 'Cloud token rejected (401/403). Reconnect with a valid token.' );
        }
        $msg = is_array( $data ) && ! empty( $data['message'] ) ? $data['message'] : 'Server returned HTTP ' . $status;
        return $this->fail( $status, 'server_error', $msg );
    }

    private function fail( $status, $code, $message ) {
        return array( 'ok' => false, 'status' => (int) $status, 'data' => null, 'error' => $message, 'code' => $code );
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
