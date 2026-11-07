<?php
/**
 * Google OAuth Integration via OAuth Proxy
 * Lightweight WordPress client that uses OAuth proxy for token management
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Google_OAuth {

    private $table_name;
    private $oauth_proxy_url;

    /** Prefix marking an encrypted token value at rest. */
    const ENC_PREFIX = 'dgenc:v1:';

    /** Production Digispot OAuth proxy (Cloud Run custom domain). */
    const PRODUCTION_PROXY_URL = 'https://wordpress.digispot.ai';

    /** Bump when create_table()'s schema changes; drives the dbDelta upgrade check below. */
    const DB_VERSION = '1.1.0'; // Added needs_reconnect + last_error columns

    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'digispot_google_connections';

        // Public OAuth proxy URL — used in Google redirect_uri (browser-facing).
        // Default production proxy; local-oauth-config / wp-config may override on local sites only.
        $this->oauth_proxy_url = $this->resolve_public_proxy_url();
    }

    /**
     * Resolve the public proxy URL, refusing localhost/dev gateways on live sites.
     */
    private function resolve_public_proxy_url() {
        $configured = defined('DIGISPOT_OAUTH_PROXY_URL')
            ? (string) DIGISPOT_OAUTH_PROXY_URL
            : (string) get_option('digispot_oauth_proxy_url', self::PRODUCTION_PROXY_URL);

        if ('' === $configured) {
            $configured = self::PRODUCTION_PROXY_URL;
        }

        // Accidental deploy of local-oauth-config.php (or a saved localhost option)
        // must not pin a live site to a Docker host gateway.
        if ($this->is_dev_proxy_url($configured) && ! $this->is_local_wordpress()) {
            return self::PRODUCTION_PROXY_URL;
        }

        return $configured;
    }

    /** True when $url targets a local/dev OAuth proxy. */
    private function is_dev_proxy_url($url) {
        return (bool) preg_match(
            '#^https?://(localhost|127\.0\.0\.1|host\.docker\.internal|host\.containers\.internal|oauth-proxy)(:\d+)?(/|$)#i',
            (string) $url
        );
    }

    /** Prefer shared helper from digispot-ai.php when available. */
    private function is_local_wordpress() {
        if (function_exists('digispot_ai_is_local_site')) {
            return digispot_ai_is_local_site();
        }
        return false;
    }

    /**
     * Public proxy base URL (no trailing slash). Used in Google OAuth redirect_uri
     * and must match the URI registered in Google Cloud Console.
     */
    private function get_public_proxy_url() {
        return rtrim((string) $this->oauth_proxy_url, '/');
    }

    /**
     * Detect an OAuth client mismatch coming from the shared proxy.
     * We use this to auto-clear any stale saved Client ID on the WordPress side.
     */
    private function is_unauthorized_client_response($body) {
        if (! is_array($body)) {
            return false;
        }
        $detail = '';
        if (! empty($body['message'])) {
            $detail = (string) $body['message'];
        } elseif (! empty($body['error'])) {
            $detail = (string) $body['error'];
        }

        return ('' !== $detail) && (false !== stripos($detail, 'unauthorized_client'));
    }

    /** Clear any stored custom Google OAuth Client ID so we fall back to Digispot shared. */
    private function clear_saved_google_client_id() {
        if (function_exists('digispot_ai_clear_proxy_client_id_cache')) {
            digispot_ai_clear_proxy_client_id_cache();
            return;
        }
        if (function_exists('delete_option')) {
            delete_option('digispot_google_client_id');
            return;
        }
        update_option('digispot_google_client_id', '');
    }

    /**
     * Proxy base URL for server-side calls from WordPress (exchange / refresh).
     *
     * When WordPress runs inside Docker/Podman, "localhost" in the public URL
     * points at the container — not the host machine where the dev OAuth proxy
     * listens. The browser still uses localhost; PHP must use the host gateway.
     */
    private function get_internal_proxy_url() {
        // INTERNAL_URL is only valid for local/dev WordPress (container → host proxy).
        if (defined('DIGISPOT_OAUTH_PROXY_INTERNAL_URL') && $this->is_local_wordpress()) {
            return rtrim((string) DIGISPOT_OAUTH_PROXY_INTERNAL_URL, '/');
        }

        $public = $this->get_public_proxy_url();

        if (! $this->is_local_wordpress()
            || ! $this->is_containerized()
            || ! preg_match('#^https?://(localhost|127\.0\.0\.1)(:\d+)?#i', $public)
        ) {
            return $public;
        }

        foreach (array('oauth-proxy', 'host.docker.internal', 'host.containers.internal') as $host) {
            if ($this->host_resolves($host)) {
                return preg_replace('#^https?://(localhost|127\.0\.0\.1)#i', 'http://' . $host, $public);
            }
        }

        return $public;
    }

    /** True when WordPress appears to run inside a container. */
    private function is_containerized() {
        if (file_exists('/.dockerenv')) {
            return true;
        }
        $cg = @file_get_contents('/proc/1/cgroup');
        return is_string($cg) && (false !== strpos($cg, 'docker') || false !== strpos($cg, 'containerd') || false !== strpos($cg, 'podman'));
    }

    /** Cheap DNS check — avoids hard-coding the wrong gateway per runtime. */
    private function host_resolves($host) {
        $ip = @gethostbyname($host);
        return is_string($ip) && $ip !== $host;
    }

    /** OAuth redirect_uri registered with Google (always the public URL). */
    private function get_oauth_redirect_uri() {
        return $this->get_public_proxy_url() . '/oauth/callback';
    }

    /** POST to the OAuth proxy from WordPress PHP with clearer errors. */
    private function proxy_post($path, $body) {
        $url = $this->get_internal_proxy_url() . $path;

        $response = wp_remote_post($url, array(
            'body'    => wp_json_encode($body),
            'headers' => array('Content-Type' => 'application/json'),
            'timeout' => 15,
        ));

        if (is_wp_error($response)) {
            $public = $this->get_public_proxy_url();
            $internal = $this->get_internal_proxy_url();
            $hint = ($internal !== $public)
                ? ' WordPress is in a container — set DIGISPOT_OAUTH_PROXY_INTERNAL_URL in wp-config.php (e.g. http://host.docker.internal:8080) and ensure the OAuth proxy is running on your host.'
                : ' Ensure the OAuth proxy is running and reachable at ' . $public . '.';
            return new WP_Error(
                'proxy_unreachable',
                sprintf( /* translators: 1: url, 2: hint */ __( 'Could not reach the OAuth proxy at %1$s.%2$s', 'digispot-ai' ), $url, $hint ),
                array('proxy_url' => $url, 'original' => $response->get_error_message())
            );
        }

        return $response;
    }

    /**
     * Raw error code from a proxy JSON error body (e.g. 'invalid_grant',
     * 'unauthorized_client'), or '' when the body has none. Used to decide
     * whether a refresh failure means the connection needs a fresh consent
     * (the refresh_token itself is dead) vs. a transient hiccup.
     */
    private function proxy_error_code($body) {
        if (! is_array($body)) {
            return '';
        }
        if (! empty($body['error'])) {
            return (string) $body['error'];
        }
        return '';
    }

    /**
     * Whether a proxy error means Google has permanently invalidated this
     * connection (user revoked access, or the refresh_token expired from
     * 6 months of disuse) — the only cases where re-consent is required.
     *
     * Also includes our proxy's "refresh_token is required" — that means the
     * WP side sent an empty refresh token (wiped/never stored/undecryptable),
     * which is equally unrecoverable without a fresh consent.
     */
    private function is_reconnect_required_error($body) {
        $code = $this->proxy_error_code($body);
        return in_array($code, array(
            'invalid_grant',
            'unauthorized_client',
            'refresh_token is required',
        ), true);
    }

    /**
     * Normalize proxy JSON error bodies into a user-facing message. Kept free
     * of internal plumbing (Worker secrets, wrangler, Client ID resets) —
     * this string reaches end users via REST error responses in the admin UI.
     */
    private function proxy_error_message($body, $http_code) {
        if (! is_array($body)) {
            return 'Could not complete the Google sign-in (HTTP ' . $http_code . '). Please try again.';
        }
        $detail = '';
        if (! empty($body['message'])) {
            $detail = (string) $body['message'];
        } elseif (! empty($body['error'])) {
            $detail = (string) $body['error'];
        }
        if ($this->is_reconnect_required_error($body)) {
            return 'Your Google connection is no longer valid. Click Reconnect to sign in again.';
        }
        if ('redirect_uri_mismatch' === $detail) {
            return 'Google sign-in configuration issue. Please contact support.';
        }
        if ($detail) {
            return sanitize_text_field($detail);
        }
        return 'Could not complete the Google sign-in (HTTP ' . $http_code . '). Please try again.';
    }

    /**
     * Create database table
     */
    public function create_table() {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$this->table_name} (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            service_type varchar(50) NOT NULL,
            access_token text NOT NULL,
            refresh_token text NOT NULL,
            token_expires_at datetime NOT NULL,
            selected_property text,
            user_email varchar(255),
            needs_reconnect tinyint(1) NOT NULL DEFAULT 0,
            last_error text,
            connected_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY service_type (service_type)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    }

    /**
     * Get OAuth authorization URL (uses OAuth proxy as redirect handler)
     */
    public function get_auth_url($service) {
        if (empty($this->oauth_proxy_url)) {
            return new WP_Error('no_oauth_proxy', __( 'OAuth Proxy URL not configured', 'digispot-ai' ));
        }

        $client_id = function_exists('digispot_ai_get_google_client_id')
            ? digispot_ai_get_google_client_id()
            : (defined('DIGISPOT_GOOGLE_CLIENT_ID')
                ? DIGISPOT_GOOGLE_CLIENT_ID
                : get_option('digispot_google_client_id', defined('DIGISPOT_GOOGLE_CLIENT_ID_DEFAULT') ? DIGISPOT_GOOGLE_CLIENT_ID_DEFAULT : ''));

        if (empty($client_id)) {
            return new WP_Error('missing_client_id', __( 'Google Client ID not configured', 'digispot-ai' ));
        }

        if (! in_array($service, array('gsc', 'analytics', 'gbp'), true)) {
            return new WP_Error('invalid_service', __( 'Unknown Google service', 'digispot-ai' ));
        }

        // openid+email on every service: lets the proxy read the connecting
        // Google account's email from the id_token (account identification /
        // marketing tracking), regardless of which service the user connects
        // first. Does not change what GSC/GA4/GBP data access is granted.
        $identity_scopes = 'openid email';

        $scopes = [
            'gsc' => $identity_scopes . ' https://www.googleapis.com/auth/webmasters.readonly',
            'analytics' => $identity_scopes . ' ' . implode(' ', [
                'https://www.googleapis.com/auth/analytics.readonly',
                'https://www.googleapis.com/auth/analytics.manage.users.readonly'
            ]),
            // businessprofileperformance is NOT in this app's OAuth consent
            // screen scope list (Google rejects it with invalid_scope before
            // the user ever sees a consent prompt), so GBP metrics sync is
            // disabled in class-gbp-sync-service.php until that scope is
            // added and the app passes Google's sensitive-scope verification.
            'gbp' => $identity_scopes . ' https://www.googleapis.com/auth/business.manage'
        ];

        // WordPress callback URL (where OAuth proxy will redirect back to).
        // Must use the exact parent slug "digispot-ai" — the Cloud Run OAuth
        // proxy validates page === 'digispot-ai' before redirecting back, so a
        // service-specific slug (e.g. -google-services) is rejected as
        // "Invalid State". The SPA detects the ?code=/?state= on this landing
        // and routes to the Performance section to finish the exchange.
        $wordpress_callback = admin_url('admin.php?page=digispot-ai');

        // Generate nonce for security
        $nonce = wp_create_nonce('digispot_google_oauth_' . $service);

        // State format: base64(callback_url|nonce|service)
        // OAuth proxy will decode this to redirect back to WordPress
        $state_data = $wordpress_callback . '|' . $nonce . '|' . $service;
        $state = base64_encode($state_data);

        // Force Google's full consent screen when:
        // - this service has never been connected,
        // - the token was marked bad (needs_reconnect), or
        // - we have no usable refresh_token (Google omits it on re-auth without
        //   consent; without one, property/metrics calls die after ~1h).
        // A healthy existing connection just needs account selection.
        $existing = $this->get_connection_status($service);
        $force_consent = empty($existing)
            || ! empty($existing['needs_reconnect'])
            || ! $this->has_usable_refresh_token($service);

        $params = [
            'client_id' => $client_id,
            'redirect_uri' => $this->get_oauth_redirect_uri(),
            'response_type' => 'code',
            'scope' => $scopes[$service],
            'access_type' => 'offline',
            'prompt' => $force_consent ? 'consent' : 'select_account',
            'state' => $state
        ];

        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);
    }

    /**
     * Exchange authorization code for tokens via OAuth Proxy
     */
    public function handle_callback($service, $code, $state) {
        if (! in_array($service, array('gsc', 'analytics', 'gbp'), true)) {
            return new WP_Error('invalid_service', __( 'Unknown Google service', 'digispot-ai' ));
        }

        // Decode and verify state
        try {
            $decoded = base64_decode($state);
            $parts = explode('|', $decoded);

            if (count($parts) !== 3) {
                return new WP_Error('invalid_state', __( 'Invalid OAuth state format', 'digispot-ai' ));
            }

            list($callback_url, $nonce, $state_service) = $parts;

            // Verify service matches (timing-safe comparison)
            if (!hash_equals($state_service, $service)) {
                return new WP_Error('invalid_state', __( 'Service mismatch in OAuth state', 'digispot-ai' ));
            }

            // Verify nonce against current user's session
            if (!wp_verify_nonce($nonce, 'digispot_google_oauth_' . $service)) {
                return new WP_Error('invalid_state', __( 'Invalid or expired OAuth nonce', 'digispot-ai' ));
            }

        } catch (Exception $e) {
            return new WP_Error('invalid_state', __( 'Failed to decode OAuth state', 'digispot-ai' ));
        }

        // Call OAuth proxy to exchange code (multi-tenant shared proxy).
        // redirect_uri must match the public URL sent to Google during auth.
        $redirect_uri = $this->get_oauth_redirect_uri();

        $response = $this->proxy_post('/oauth/exchange', array(
            'code'         => $code,
            'redirect_uri' => $redirect_uri,
        ));

        if (is_wp_error($response)) {
            return $response;
        }

        // Validate HTTP status + JSON before trusting the body. A 502 HTML
        // error page or timeout would otherwise decode to null and we'd write
        // an empty access_token over any existing valid one. (Use $http_code,
        // not $code — $code is the OAuth authorization code parameter.)
        $http_code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (200 !== $http_code || ! is_array($body)) {
            if ($this->is_unauthorized_client_response($body)) {
                $this->clear_saved_google_client_id();
            }
            return new WP_Error('exchange_failed', $this->proxy_error_message($body, $http_code));
        }
        if (isset($body['error']) || empty($body['access_token'])) {
            if ($this->is_unauthorized_client_response($body)) {
                $this->clear_saved_google_client_id();
            }
            return new WP_Error('exchange_failed', $this->proxy_error_message($body, $http_code));
        }

        $saved = $this->save_tokens($service, $body);
        if (is_wp_error($saved)) {
            return $saved;
        }

        return $body;
    }

    /**
     * Encryption key derived from the site's wp-config salts. Falls back to a
     * persisted random key only if salts are unavailable (never a constant).
     */
    private function encryption_key() {
        $material = '';
        if (defined('AUTH_KEY') && AUTH_KEY) {
            $material .= AUTH_KEY;
        }
        if (defined('AUTH_SALT') && AUTH_SALT) {
            $material .= AUTH_SALT;
        }
        if ('' === $material) {
            // No salts configured — use (and persist) a random key so we never
            // derive a constant key shared across installs.
            $material = get_option('digispot_token_enc_key', '');
            if ('' === $material) {
                $material = wp_generate_password(64, true, true);
                update_option('digispot_token_enc_key', $material, false);
            }
        }
        return hash('sha256', 'digispot-token|' . $material, true); // 32-byte key
    }

    /**
     * Encrypt a token for storage (AES-256-GCM, authenticated). Returns the
     * value prefixed with ENC_PREFIX. Empty input passes through unchanged.
     */
    private function encrypt_token($plaintext) {
        $plaintext = (string) $plaintext;
        if ('' === $plaintext || ! function_exists('openssl_encrypt')) {
            return $plaintext;
        }
        $iv  = openssl_random_pseudo_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $this->encryption_key(), OPENSSL_RAW_DATA, $iv, $tag);
        if (false === $cipher) {
            return $plaintext; // fail open to storage rather than lose the token
        }
        return self::ENC_PREFIX . base64_encode($iv . $tag . $cipher);
    }

    /**
     * Decrypt a stored token. Values without ENC_PREFIX are treated as legacy
     * plaintext and returned as-is (backward compatible — no migration needed).
     */
    private function decrypt_token($stored) {
        $stored = (string) $stored;
        if ('' === $stored || 0 !== strpos($stored, self::ENC_PREFIX)) {
            return $stored; // legacy plaintext or empty
        }
        if (! function_exists('openssl_decrypt')) {
            return '';
        }
        $raw = base64_decode(substr($stored, strlen(self::ENC_PREFIX)), true);
        if (false === $raw || strlen($raw) < 28) {
            return '';
        }
        $iv     = substr($raw, 0, 12);
        $tag    = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $plain  = openssl_decrypt($cipher, 'aes-256-gcm', $this->encryption_key(), OPENSSL_RAW_DATA, $iv, $tag);
        return false === $plain ? '' : $plain;
    }

    /**
     * True when the DB row for $service has a refresh_token that decrypts to
     * a non-empty string. Used to decide consent vs account-picker and to
     * avoid calling the proxy with an empty body.
     */
    private function has_usable_refresh_token($service) {
        global $wpdb;

        $stored = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT refresh_token FROM {$this->table_name} WHERE service_type = %s",
                $service
            )
        );

        if (! is_string($stored) || '' === $stored) {
            return false;
        }

        return '' !== $this->decrypt_token($stored);
    }

    /**
     * Save tokens to database (encrypted at rest).
     *
     * Google only returns refresh_token on first consent (or when prompt=consent).
     * Re-auth with select_account often returns access_token only. Never overwrite
     * a good stored refresh_token with empty in that case — that caused the
     * "refresh_token is required" / dead GSC+GA4 connection bug.
     *
     * @return true|WP_Error
     */
    private function save_tokens($service, $token_data) {
        global $wpdb;

        $expires_at  = gmdate('Y-m-d H:i:s', time() + ($token_data['expires_in'] ?? 3600));
        $new_refresh = isset($token_data['refresh_token']) ? (string) $token_data['refresh_token'] : '';

        $existing_id = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$this->table_name} WHERE service_type = %s",
                $service
            )
        );

        $fields = array(
            'access_token'     => $this->encrypt_token($token_data['access_token']),
            'token_expires_at' => $expires_at,
            'user_email'       => wp_get_current_user()->user_email,
            'last_error'       => '',
        );
        $formats = array('%s', '%s', '%s', '%s');

        if ('' !== $new_refresh) {
            // Fresh refresh token from Google — store it and clear reconnect.
            $fields['refresh_token']   = $this->encrypt_token($new_refresh);
            $formats[]                 = '%s';
            $fields['needs_reconnect'] = 0;
            $formats[]                 = '%d';
        } elseif (! $existing_id) {
            // First connect without a refresh_token — rare with prompt=consent,
            // but if it happens we must not pretend the connection is healthy.
            $fields['refresh_token']   = '';
            $formats[]                 = '%s';
            $fields['needs_reconnect'] = 1;
            $formats[]                 = '%d';
        } else {
            // Update with no new refresh_token: leave the column alone.
            // Flag reconnect only if what we already have is also unusable.
            $fields['needs_reconnect'] = $this->has_usable_refresh_token($service) ? 0 : 1;
            $formats[]                 = '%d';
        }

        // Upsert by service_type. REPLACE INTO without the unique key (older
        // tables) would insert a second row and leave status looking empty.
        if ($existing_id) {
            $ok = $wpdb->update(
                $this->table_name,
                $fields,
                array('service_type' => $service),
                $formats,
                array('%s')
            );
        } else {
            $ok = $wpdb->insert(
                $this->table_name,
                array_merge(array('service_type' => $service), $fields),
                array_merge(array('%s'), $formats)
            );
        }

        if (false === $ok) {
            return new WP_Error(
                'save_failed',
                __( 'Google sign-in succeeded but the connection could not be saved. Refresh and try again.', 'digispot-ai' )
            );
        }

        $stored = $this->get_connection_status($service);
        if (empty($stored)) {
            return new WP_Error(
                'save_failed',
                __( 'Google sign-in succeeded but the connection could not be saved. Refresh and try again.', 'digispot-ai' )
            );
        }

        return true;
    }

    /**
     * Get access token (auto-refresh via Cloud Run if expired)
     */
    public function get_access_token($service) {
        global $wpdb;

        $connection = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table_name} WHERE service_type = %s", $service),
            ARRAY_A
        );

        if (!$connection) {
            return new WP_Error('not_connected', __( 'Service not connected', 'digispot-ai' ));
        }

        // Check if expired
        if (strtotime($connection['token_expires_at']) <= time() + 300) {
            $refresh_plain = $this->decrypt_token($connection['refresh_token']);
            // Never call the proxy with an empty refresh_token — it returns
            // "refresh_token is required" and the UI looks "connected" but dead.
            if ('' === $refresh_plain) {
                global $wpdb;
                $wpdb->update(
                    $this->table_name,
                    array(
                        'needs_reconnect' => 1,
                        'last_error'      => 'Your Google connection is no longer valid. Click Reconnect to sign in again.',
                    ),
                    array('service_type' => $service),
                    array('%d', '%s'),
                    array('%s')
                );
                return new WP_Error(
                    'refresh_failed',
                    __( 'Your Google connection is no longer valid. Click Reconnect to sign in again.', 'digispot-ai' )
                );
            }

            $refreshed = $this->refresh_token($service, $refresh_plain);

            if (is_wp_error($refreshed)) {
                return $refreshed;
            }

            return $refreshed['access_token'];
        }

        return $this->decrypt_token($connection['access_token']);
    }

    /**
     * Refresh token via OAuth Proxy (multi-tenant shared proxy)
     */
    private function refresh_token($service, $refresh_token) {
        $response = $this->proxy_post('/oauth/refresh', array(
            'refresh_token' => $refresh_token,
        ));

        if (is_wp_error($response)) {
            return $response;
        }

        // Validate HTTP status + JSON + token presence BEFORE writing. Without
        // this, a transient proxy hiccup (502/timeout → null body) would write
        // an empty access_token over the valid one, silently breaking the
        // connection until a manual reconnect.
        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (200 !== $code || ! is_array($body) || isset($body['error']) || empty($body['access_token'])) {
            $message = $this->proxy_error_message($body, $code);

            // Only a genuine auth failure (revoked/expired refresh_token)
            // means re-consent is required — a transient proxy/network
            // hiccup must NOT surface a "Reconnect" prompt to the user.
            if ($this->is_reconnect_required_error($body)) {
                global $wpdb;
                $wpdb->update(
                    $this->table_name,
                    [
                        'needs_reconnect' => 1,
                        'last_error' => $message
                    ],
                    ['service_type' => $service],
                    ['%d', '%s'],
                    ['%s']
                );
            }

            return new WP_Error('refresh_failed', $message);
        }

        // Update access token (encrypted; only now that we have a valid one)
        // and clear any prior needs_reconnect flag — a successful refresh
        // proves the connection is healthy again.
        global $wpdb;
        $wpdb->update(
            $this->table_name,
            [
                'access_token' => $this->encrypt_token($body['access_token']),
                'token_expires_at' => gmdate('Y-m-d H:i:s', time() + ($body['expires_in'] ?? 3600)),
                'needs_reconnect' => 0,
                'last_error' => null
            ],
            ['service_type' => $service],
            ['%s', '%s', '%d', '%s'],
            ['%s']
        );

        return $body;
    }

    /**
     * Hostnames for this WordPress site (with and without www).
     *
     * @return string[]
     */
    public static function wordpress_site_hosts() {
        $hosts = array();
        foreach (array(home_url(), site_url()) as $url) {
            $host = wp_parse_url($url, PHP_URL_HOST);
            if (! is_string($host) || '' === $host) {
                continue;
            }
            $host = strtolower($host);
            $hosts[$host] = true;
            if (0 === strpos($host, 'www.')) {
                $hosts[substr($host, 4)] = true;
            } else {
                $hosts['www.' . $host] = true;
            }
        }
        return array_keys($hosts);
    }

    /**
     * Primary hostname for UI copy (no www).
     */
    public static function wordpress_site_host_label() {
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        $host = is_string($host) ? strtolower($host) : '';
        if (0 === strpos($host, 'www.')) {
            $host = substr($host, 4);
        }
        return $host;
    }

    /**
     * Whether a GSC property (URL-prefix or sc-domain:) belongs to this WP site.
     */
    public function gsc_property_matches_this_site($site_url) {
        $site_url = (string) $site_url;
        $hosts    = self::wordpress_site_hosts();
        if (empty($hosts)) {
            return false;
        }

        if (0 === strpos($site_url, 'sc-domain:')) {
            $domain = strtolower(rtrim(substr($site_url, strlen('sc-domain:')), '/'));
            foreach ($hosts as $host) {
                if ($host === $domain || $host === 'www.' . $domain) {
                    return true;
                }
                if ($domain !== '' && substr($host, -strlen('.' . $domain)) === '.' . $domain) {
                    return true;
                }
            }
            return false;
        }

        $prop_host = wp_parse_url($site_url, PHP_URL_HOST);
        if (! is_string($prop_host) || '' === $prop_host) {
            return false;
        }
        return in_array(strtolower($prop_host), $hosts, true);
    }

    /**
     * Whether a web stream default URI belongs to this WordPress site.
     */
    public function url_matches_this_site($url) {
        $host = wp_parse_url((string) $url, PHP_URL_HOST);
        if (! is_string($host) || '' === $host) {
            return false;
        }
        return in_array(strtolower($host), self::wordpress_site_hosts(), true);
    }

    /**
     * Keep only GSC properties for this WordPress site. Drop a stored
     * selection that points at a different domain.
     *
     * @return array{properties: array, unmatched_count: int, site_host: string, selected_property: string}|WP_Error
     */
    public function get_gsc_properties_for_this_site() {
        $all = $this->get_gsc_properties();
        if (is_wp_error($all)) {
            return $all;
        }

        $matched    = array();
        $unverified = array();
        $unmatched  = 0;
        foreach ((array) $all as $entry) {
            $url = isset($entry['siteUrl']) ? (string) $entry['siteUrl'] : '';
            if (! $this->gsc_property_matches_this_site($url)) {
                $unmatched++;
            } elseif ('siteUnverifiedUser' === ($entry['permissionLevel'] ?? '')) {
                // Added in Search Console but never verified: every data call answers 403.
                $unverified[] = $url;
            } else {
                $matched[] = $entry;
            }
        }

        $status   = $this->get_connection_status('gsc');
        $selected = is_array($status) ? (string) ($status['selected_property'] ?? '') : '';
        if ('' !== $selected && ! $this->gsc_property_matches_this_site($selected)) {
            $this->save_selected_property('gsc', '');
            $this->purge_synced_data('gsc');
            $selected = '';
        } elseif ('' !== $selected && in_array($selected, $unverified, true)) {
            // Same site, so synced data stays; picking it again after verifying resumes it.
            $this->save_selected_property('gsc', '');
            $selected = '';
        }

        if ('' === $selected && 1 === count($matched)) {
            $selected = (string) $matched[0]['siteUrl'];
            $this->save_selected_property('gsc', $selected);
            if (function_exists('wp_next_scheduled') && ! wp_next_scheduled('digispot_full_sync_gsc')) {
                wp_schedule_single_event(time(), 'digispot_full_sync_gsc');
            }
        }

        return array(
            'properties'        => $matched,
            'unmatched_count'   => $unmatched,
            'unverified'        => $unverified,
            'site_host'         => self::wordpress_site_host_label(),
            'selected_property' => $selected,
        );
    }

    /**
     * Whether a GA4 property has a web data stream on this WordPress site.
     */
    public function ga4_property_matches_this_site($property_name, $access_token = null) {
        $property_name = (string) $property_name;
        if ('' === $property_name) {
            return false;
        }
        if (0 !== strpos($property_name, 'properties/')) {
            $property_name = 'properties/' . preg_replace('/\D+/', '', $property_name);
        }

        // Cache stream matching result per property to prevent 20+ sequential remote HTTP calls
        $cache_key = 'digispot_ga4_match_' . md5($property_name . '_' . home_url());
        $cached    = get_transient($cache_key);
        if ($cached === 'yes') {
            return true;
        } elseif ($cached === 'no') {
            return false;
        }

        if (! $access_token) {
            $access_token = $this->get_access_token('analytics');
            if (is_wp_error($access_token)) {
                return false;
            }
        }

        $response = wp_remote_get(
            'https://analyticsadmin.googleapis.com/v1beta/' . $property_name . '/dataStreams',
            array(
                'headers' => array('Authorization' => 'Bearer ' . $access_token),
                'timeout' => 8,
            )
        );
        if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
            set_transient($cache_key, 'no', HOUR_IN_SECONDS);
            return false;
        }

        $body    = json_decode(wp_remote_retrieve_body($response), true);
        $streams = isset($body['dataStreams']) && is_array($body['dataStreams']) ? $body['dataStreams'] : array();
        foreach ($streams as $stream) {
            $uri = isset($stream['webStreamData']['defaultUri']) ? (string) $stream['webStreamData']['defaultUri'] : '';
            if ('' !== $uri && $this->url_matches_this_site($uri)) {
                set_transient($cache_key, 'yes', DAY_IN_SECONDS);
                return true;
            }
        }

        set_transient($cache_key, 'no', DAY_IN_SECONDS);
        return false;
    }

    /**
     * Keep only GA4 properties whose web stream is this WordPress site.
     *
     * @return array{properties: array, unmatched_count: int, site_host: string, selected_property: string}|WP_Error
     */
    public function get_analytics_properties_for_this_site() {
        // Fast-path: Check transient cache so subsequent page loads respond in milliseconds
        $cache_key = 'digispot_ga4_site_properties_' . md5(home_url());
        $cached    = get_transient($cache_key);
        if (is_array($cached) && ! empty($cached['properties'])) {
            return $cached;
        }

        $raw = $this->get_analytics_properties();
        if (is_wp_error($raw)) {
            return $raw;
        }

        $access_token = $this->get_access_token('analytics');
        if (is_wp_error($access_token)) {
            return $access_token;
        }

        $accounts  = isset($raw['accountSummaries']) && is_array($raw['accountSummaries']) ? $raw['accountSummaries'] : array();
        $checked   = 0;
        $unmatched = 0;
        $filtered  = array();
        $flat      = array();

        foreach ($accounts as $account) {
            $summaries = isset($account['propertySummaries']) && is_array($account['propertySummaries'])
                ? $account['propertySummaries']
                : array();
            $kept = array();
            foreach ($summaries as $summary) {
                $checked++;
                if ($checked > 25) {
                    $unmatched++;
                    continue;
                }
                $name = isset($summary['property']) ? (string) $summary['property'] : '';
                if ($this->ga4_property_matches_this_site($name, $access_token)) {
                    $kept[] = $summary;
                    $flat[] = $name;
                } else {
                    $unmatched++;
                }
            }
            if (! empty($kept)) {
                $account['propertySummaries'] = $kept;
                $filtered[] = $account;
            }
        }

        $status   = $this->get_connection_status('analytics');
        $selected = is_array($status) ? (string) ($status['selected_property'] ?? '') : '';
        $selected_ok = false;
        foreach ($flat as $name) {
            $id = preg_replace('/\D+/', '', $name);
            if ($name === $selected || $selected === $id || $selected === 'properties/' . $id) {
                $selected_ok = true;
                $selected    = $name;
                break;
            }
        }
        if ('' !== $selected && ! $selected_ok) {
            $this->save_selected_property('analytics', '');
            $this->purge_synced_data('analytics');
            $selected = '';
        }

        if ('' === $selected && 1 === count($flat)) {
            $selected = $flat[0];
            $this->save_selected_property('analytics', $selected);
            if (function_exists('wp_next_scheduled') && ! wp_next_scheduled('digispot_full_sync_ga4')) {
                wp_schedule_single_event(time(), 'digispot_full_sync_ga4');
            }
        }

        $payload = array(
            'properties'        => array('accountSummaries' => $filtered),
            'unmatched_count'   => $unmatched,
            'site_host'         => self::wordpress_site_host_label(),
            'selected_property' => $selected,
        );

        set_transient($cache_key, $payload, HOUR_IN_SECONDS);
        return $payload;
    }

    /**
     * Get Search Console properties (calls Google API directly)
     */
    public function get_gsc_properties() {
        $access_token = $this->get_access_token('gsc');

        if (is_wp_error($access_token)) {
            return $access_token;
        }

        // Call Google API directly (no proxy needed)
        $response = wp_remote_get('https://www.googleapis.com/webmasters/v3/sites', [
            'headers' => [
                'Authorization' => 'Bearer ' . $access_token
            ],
            'timeout' => 15
        ]);

        if (is_wp_error($response)) {
            return $response;
        }

        $http_code = (int) wp_remote_retrieve_response_code($response);
        $body      = json_decode(wp_remote_retrieve_body($response), true);

        if (200 !== $http_code) {
            $message = is_array($body) && ! empty($body['error']['message'])
                ? $body['error']['message']
                : sprintf( /* translators: %s: http code */ __( 'Google Search Console API request failed (HTTP %s).', 'digispot-ai' ), $http_code );
            return new WP_Error('gsc_api_failed', $message);
        }

        return isset($body['siteEntry']) ? $body['siteEntry'] : [];
    }

    /**
     * Get Search Console data (calls Google API directly)
     */
    public function get_search_console_data($start_date = null, $end_date = null, $dimensions = ['page']) {
        $access_token = $this->get_access_token('gsc');

        if (is_wp_error($access_token)) {
            return $access_token;
        }

        $connection = $this->get_connection_status('gsc');
        $site_url = $connection['selected_property'] ?? get_site_url();

        // Default dates if not provided
        if (!$start_date) {
            $start_date = gmdate('Y-m-d', strtotime('-30 days'));
        }
        if (!$end_date) {
            $end_date = gmdate('Y-m-d', strtotime('-1 day'));
        }

        // Call Google API directly
        $response = wp_remote_post(
            'https://www.googleapis.com/webmasters/v3/sites/' . urlencode($site_url) . '/searchAnalytics/query',
            [
                'body' => json_encode([
                    'startDate' => $start_date,
                    'endDate' => $end_date,
                    'dimensions' => $dimensions,
                    'rowLimit' => 1000
                ]),
                'headers' => [
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ],
                'timeout' => 15
            ]
        );

        if (is_wp_error($response)) {
            return $response;
        }

        return json_decode(wp_remote_retrieve_body($response), true);
    }

    /**
     * Save selected property
     */
    public function save_selected_property($service, $property_url) {
        global $wpdb;

        $wpdb->update(
            $this->table_name,
            ['selected_property' => $property_url],
            ['service_type' => $service],
            ['%s'],
            ['%s']
        );
    }

    /**
     * Get connection status
     */
    public function get_connection_status($service) {
        global $wpdb;

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT service_type, selected_property, user_email, connected_at, needs_reconnect, last_error FROM {$this->table_name} WHERE service_type = %s",
                $service
            ),
            ARRAY_A
        );
    }

    /**
     * Disconnect service: drop tokens and wipe that service's synced metrics
     * so a later Connect cannot show the previous account's properties/data.
     */
    public function disconnect($service) {
        global $wpdb;

        // Drop the OAuth row first so status reads as disconnected even if
        // the metrics wipe is slow or fails (large tables / locked sync jobs).
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$this->table_name} WHERE service_type = %s",
                $service
            )
        );

        try {
            $this->purge_synced_data($service);
        } catch (\Throwable $e) {
            if (class_exists('Digispot_Logger')) {
                Digispot_Logger::error(
                    'Google disconnect purge failed after tokens were removed',
                    array(
                        'service' => $service,
                        'error'   => $e->getMessage(),
                    )
                );
            }
        }
    }

    /**
     * Remove cached/synced rows for a disconnected Google service.
     */
    private function purge_synced_data($service) {
        if ('gsc' === $service) {
            $this->empty_plugin_tables(array(
                'digispot_gsc_daily',
                'digispot_gsc_query_daily',
                // Tracked keyword history belongs to the property; the keyword list itself is kept.
                'digispot_tracked_keyword_daily',
                'digispot_summary_cache',
                'digispot_top_pages_cache',
                'digispot_gsc_country_stats',
                'digispot_gsc_device_stats_90d',
            ));
            if (function_exists('wp_clear_scheduled_hook')) {
                wp_clear_scheduled_hook('digispot_full_sync_gsc');
            }
            $this->delete_sync_jobs(array('gsc'));
            $this->purge_page_metrics_if_orphan('gsc');
            // Analytics may still be connected: drop the Search Console part of
            // the shared page metrics, so Top Keywords doesn't keep showing it.
            global $wpdb;
            $pm = $wpdb->prefix . 'digispot_page_metrics';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $pm)) === $pm) {
                $wpdb->query("UPDATE {$pm} SET gsc_top_keywords = NULL, synced_7d_at = NULL"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- prefixed plugin table.
            }
            // Index inspections and query-level insight caches belong to the property too.
            if (class_exists('Digispot_GSC_Index_Inspector')) {
                Digispot_GSC_Index_Inspector::purge();
            }
            if (function_exists('digispot_gsc_flush_all_insight_caches')) {
                digispot_gsc_flush_all_insight_caches();
            }
            return;
        }

        if ('analytics' === $service) {
            $this->empty_plugin_tables(array(
                'digispot_ga4_daily',
                'digispot_ga4_dims_daily',
                'digispot_ga4_country_stats',
                'digispot_ga4_device_stats',
                'digispot_ga4_daily_trends',
            ));
            if (function_exists('wp_clear_scheduled_hook')) {
                wp_clear_scheduled_hook('digispot_full_sync_ga4');
            }
            $this->delete_sync_jobs(array('ga4'));
            $this->purge_page_metrics_if_orphan('analytics');
            if (function_exists('digispot_overview_flush_cache')) {
                digispot_overview_flush_cache();
            }
            return;
        }

        if ('gbp' === $service) {
            $this->empty_plugin_tables(array('digispot_business_metrics'));
            $this->delete_sync_jobs(array('gbp'));
        }
    }

    /**
     * Wipe shared page_metrics when the other Google service is not connected.
     */
    private function purge_page_metrics_if_orphan($disconnected_service) {
        $other = ('gsc' === $disconnected_service) ? 'analytics' : 'gsc';
        $remaining = $this->get_connection_status($other);
        if (!empty($remaining)) {
            return;
        }
        $this->empty_plugin_tables(array('digispot_page_metrics'));
    }

    /**
     * @param string[] $suffixes Table names without $wpdb->prefix
     */
    private function empty_plugin_tables(array $suffixes) {
        global $wpdb;

        foreach ($suffixes as $suffix) {
            if (! is_string($suffix) || ! preg_match('/^[a-z0-9_]+$/', $suffix)) {
                continue;
            }
            $table = $wpdb->prefix . $suffix;
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
            if ($exists !== $table) {
                continue;
            }
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is prefix + allowlisted suffix
            $truncated = $wpdb->query("TRUNCATE TABLE `{$table}`");
            if (false === $truncated) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $wpdb->query("DELETE FROM `{$table}`");
            }
        }
    }

    /**
     * @param string[] $job_types Values stored in digispot_sync_jobs.job_type
     */
    private function delete_sync_jobs(array $job_types) {
        global $wpdb;

        $table = $wpdb->prefix . 'digispot_sync_jobs';
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if ($exists !== $table || empty($job_types)) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($job_types), '%s'));
        $wpdb->query(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built from count
                "DELETE FROM `{$table}` WHERE job_type IN ({$placeholders})",
                $job_types
            )
        );
    }

    /**
     * Get Google Analytics properties (calls Google API directly)
     */
    public function get_analytics_properties() {
        $access_token = $this->get_access_token('analytics');

        if (is_wp_error($access_token)) {
            return $access_token;
        }

        // Call Google API directly
        $response = wp_remote_get('https://analyticsadmin.googleapis.com/v1beta/accountSummaries', [
            'headers' => [
                'Authorization' => 'Bearer ' . $access_token
            ],
            'timeout' => 15
        ]);

        if (is_wp_error($response)) {
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if ($status_code !== 200) {
            require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/google-services/class-google-api-client.php';
            $message = Digispot_Google_API_Client::parse_error_message(
                $body,
                "Google Analytics Admin API returned status $status_code"
            );
            return new WP_Error('analytics_api_error', $message, ['status' => 400, 'body' => $body]);
        }

        return json_decode($body, true);
    }

    /**
     * Get Google Analytics data (calls Google API directly)
     */
    public function get_analytics_data($property_id, $metrics = null, $dimensions = null, $start_date = null, $end_date = null) {
        $access_token = $this->get_access_token('analytics');

        if (is_wp_error($access_token)) {
            return $access_token;
        }

        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/google-services/class-google-api-client.php';
        $property_id = Digispot_Google_API_Client::normalize_ga4_property_id($property_id);
        if (!$property_id) {
            return new WP_Error('no_property', __( 'No GA4 property ID provided', 'digispot-ai' ));
        }

        // Default metrics if not provided
        if (!$metrics) {
            $metrics = [['name' => 'activeUsers'], ['name' => 'sessions'], ['name' => 'bounceRate'], ['name' => 'conversions']];
        }

        $request_body = [
            'dateRanges' => [[
                'startDate' => $start_date ?: '7daysAgo',
                'endDate' => $end_date ?: 'yesterday'
            ]],
            'metrics' => $metrics,
            'dimensions' => $dimensions ?: []
        ];

        return Digispot_Google_API_Client::ga4_run_report($property_id, $request_body, $access_token, 30);
    }

    /**
     * Get Google Business Profile accounts (calls Google API directly)
     */
    public function get_gbp_accounts() {
        $access_token = $this->get_access_token('gbp');

        if (is_wp_error($access_token)) {
            return $access_token;
        }

        // Call Google API directly
        $response = wp_remote_get('https://mybusinessaccountmanagement.googleapis.com/v1/accounts', [
            'headers' => [
                'Authorization' => 'Bearer ' . $access_token
            ],
            'timeout' => 15
        ]);

        if (is_wp_error($response)) {
            return $response;
        }

        return json_decode(wp_remote_retrieve_body($response), true);
    }

    /**
     * Get Google Business Profile locations (calls Google API directly)
     */
    public function get_gbp_locations($account_name) {
        $access_token = $this->get_access_token('gbp');

        if (is_wp_error($access_token)) {
            return $access_token;
        }

        // Call Google API directly
        $response = wp_remote_get(
            "https://mybusinessbusinessinformation.googleapis.com/v1/{$account_name}/locations",
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $access_token
                ],
                'timeout' => 15
            ]
        );

        if (is_wp_error($response)) {
            return $response;
        }

        return json_decode(wp_remote_retrieve_body($response), true);
    }

    /**
     * Get Google Business Profile insights (calls Google API directly)
     */
    public function get_gbp_insights($location_name, $metrics = null, $start_date = null, $end_date = null) {
        $access_token = $this->get_access_token('gbp');

        if (is_wp_error($access_token)) {
            return $access_token;
        }

        // Default dates if not provided
        if (!$start_date) {
            $start_date = gmdate('Y-m-d', strtotime('-30 days'));
        }
        if (!$end_date) {
            $end_date = gmdate('Y-m-d', strtotime('-1 day'));
        }

        // Parse dates for Google API format
        $start_parts = explode('-', $start_date);
        $end_parts = explode('-', $end_date);

        // Call Google API directly
        $response = wp_remote_post(
            "https://businessprofileperformance.googleapis.com/v1/{$location_name}:fetchMultiDailyMetricsTimeSeries",
            [
                'body' => json_encode([
                    'dailyMetrics' => $metrics ?: [
                        'BUSINESS_IMPRESSIONS_DESKTOP_MAPS',
                        'BUSINESS_IMPRESSIONS_MOBILE_MAPS',
                        'BUSINESS_CONVERSATIONS',
                        'CALL_CLICKS',
                        'WEBSITE_CLICKS'
                    ],
                    'dailyRange' => [
                        'startDate' => [
                            'year' => (int)$start_parts[0],
                            'month' => (int)$start_parts[1],
                            'day' => (int)$start_parts[2]
                        ],
                        'endDate' => [
                            'year' => (int)$end_parts[0],
                            'month' => (int)$end_parts[1],
                            'day' => (int)$end_parts[2]
                        ]
                    ]
                ]),
                'headers' => [
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ],
                'timeout' => 15
            ]
        );

        if (is_wp_error($response)) {
            return $response;
        }

        return json_decode(wp_remote_retrieve_body($response), true);
    }
}

/**
 * Which connected Google service a googleapis.com URL belongs to, or '' for
 * calls that do not use the stored OAuth token (token endpoint, API-key APIs).
 *
 * @param string $url Request URL
 * @return string gsc | analytics | gbp | ''
 */
function digispot_google_service_for_url($url) {
    $host = (string) wp_parse_url($url, PHP_URL_HOST);
    $path = (string) wp_parse_url($url, PHP_URL_PATH);
    if ('searchconsole.googleapis.com' === $host || ('www.googleapis.com' === $host && 0 === strpos($path, '/webmasters/'))) {
        return 'gsc';
    }
    if (in_array($host, array('analyticsdata.googleapis.com', 'analyticsadmin.googleapis.com'), true)) {
        return 'analytics';
    }
    if (false !== strpos($host, 'mybusiness') || 'businessprofileperformance.googleapis.com' === $host) {
        return 'gbp';
    }
    return '';
}

/**
 * Notice when Google refuses a stored access token (HTTP 401 from a Search
 * Console / Analytics / Business Profile API). Refreshing only happens when
 * the token's local expiry passes, so a revoked or foreign token otherwise
 * keeps failing while the UI still says "connected".
 *
 * First 401: expire the stored access token so the next call refreshes (a
 * failed refresh already flags reconnect). A second 401 within 15 minutes —
 * the fresh token is refused too — flags the service for reconnect.
 *
 * @param array|WP_Error $response HTTP response
 * @param array          $args     Request args
 * @param string         $url      Request URL
 * @return array|WP_Error Unchanged response
 */
function digispot_google_watch_unauthorized($response, $args, $url) {
    if (is_wp_error($response)) {
        return $response;
    }
    $service = digispot_google_service_for_url($url);
    if ('' === $service) {
        return $response;
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    if (200 === $code) {
        delete_transient('digispot_google_401_' . $service); // the token works again
        return $response;
    }
    if (401 !== $code) {
        return $response;
    }

    global $wpdb;
    $table  = $wpdb->prefix . 'digispot_google_connections';
    $strike = 'digispot_google_401_' . $service;
    if (get_transient($strike)) {
        delete_transient($strike);
        $wpdb->update(
            $table,
            array(
                'needs_reconnect' => 1,
                'last_error'      => 'Google no longer accepts this connection. Click Reconnect to sign in again.',
            ),
            array('service_type' => $service),
            array('%d', '%s'),
            array('%s')
        );
        if (function_exists('digispot_google_services_reset_connection_cache')) {
            digispot_google_services_reset_connection_cache();
        }
    } else {
        set_transient($strike, 1, 15 * MINUTE_IN_SECONDS);
        $wpdb->update($table, array('token_expires_at' => '1970-01-01 00:00:00'), array('service_type' => $service), array('%s'), array('%s'));
    }
    return $response;
}
add_filter('http_response', 'digispot_google_watch_unauthorized', 10, 3);

function digispot_init_google_oauth() {
    return new Digispot_Google_OAuth();
}

/**
 * Version-gated dbDelta upgrade for the OAuth tokens table, mirroring
 * digispot_google_services_check_db_version(). Runs on every request but the
 * get_option guard makes it a no-op after the first request post-upgrade.
 */
function digispot_google_oauth_check_db_version() {
    $current_version = get_option('digispot_google_oauth_db_version', '0.0.0');
    $required_version = Digispot_Google_OAuth::DB_VERSION;

    if (version_compare($current_version, $required_version, '<')) {
        $oauth = new Digispot_Google_OAuth();
        $oauth->create_table();
        update_option('digispot_google_oauth_db_version', $required_version);
    }
}
add_action('init', 'digispot_google_oauth_check_db_version', 5);
