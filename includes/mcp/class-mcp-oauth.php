<?php
/**
 * OAuth sign-in for AI agents: paste one URL into Claude, ChatGPT or Cursor,
 * approve in wp-admin, connected.
 *
 * The site is its own authorization server. Apps register themselves (RFC 7591)
 * or identify with a Client ID Metadata Document, the owner approves on a
 * wp-admin consent screen (run as which agent account, read or read + changes,
 * for how long), and the app receives tokens bound to this site's Digispot MCP
 * endpoint. Tokens work only on that endpoint; everything else ignores them.
 *
 * Discovery (how an app finds the sign-in endpoints):
 *  - A 401 from the MCP endpoint carries WWW-Authenticate: Bearer
 *    resource_metadata="<this site>/wp-json/digispot-ai/v1/oauth/resource" (RFC 9728).
 *  - That document names the issuer. Normally the site itself, whose metadata is
 *    served at /.well-known/oauth-authorization-server (RFC 8414). When the host
 *    keeps /.well-known away from WordPress (dot-path rules, subfolder installs),
 *    the issuer is https://wordpress.digispot.ai/as/<site>: that service only
 *    republishes this site's own metadata (endpoints still on this site). It
 *    never sees an approval, a token or an MCP call.
 *
 * REST (namespace digispot-ai/v1, public, rate-limited per IP):
 *   GET  /oauth/resource   protected-resource metadata
 *   GET  /oauth/metadata   authorization-server metadata
 *   POST /oauth/register   app registration
 *   GET  /oauth/authorize  → wp-admin consent (admin.php?page=digispot-ai-authorize)
 *   POST /oauth/token      authorization_code (PKCE S256) and refresh_token grants
 *   POST /oauth/revoke     token revocation (RFC 7009)
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Mcp_OAuth {

	const BROKER_URL     = 'https://wordpress.digispot.ai';
	const MODE_TRANSIENT = 'digispot_oauth_issuer_mode';
	const CONSENT_PAGE   = 'digispot-ai-authorize';
	const NS             = 'digispot-ai/v1';

	/** @var WP_Error|null Bearer token that was presented but is not valid. */
	private static $auth_error = null;

	/** @var bool Bearer sign-in already resolved for this request. */
	private static $resolved = false;

	public static function init() {
		Digispot_Mcp_OAuth_Store::init();
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'determine_current_user', array( __CLASS__, 'bearer_user' ), 21 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'auth_errors' ), 95 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'challenge' ), 10, 3 );
		add_filter( 'do_parse_request', array( __CLASS__, 'well_known' ), 0, 2 );
		add_action( 'admin_menu', array( __CLASS__, 'register_consent_page' ) );
		add_action( 'admin_post_digispot_oauth_consent', array( __CLASS__, 'handle_consent' ) );
		// Browser-based MCP clients (MCP Inspector, web agents) send and read these headers.
		add_filter( 'rest_allowed_cors_headers', array( __CLASS__, 'cors_allow_headers' ) );
		add_filter( 'rest_exposed_cors_headers', array( __CLASS__, 'cors_expose_headers' ) );
		// A confidential client sends HTTP Basic (client_id:secret) to the token endpoint;
		// WordPress must not try it as an application password and answer 401 first.
		add_filter( 'application_password_is_api_request', array( __CLASS__, 'skip_app_password_for_oauth' ) );
	}

	/** @param string[] $headers */
	public static function cors_allow_headers( $headers ) {
		return array_values( array_unique( array_merge( (array) $headers, array( 'Mcp-Session-Id', 'MCP-Protocol-Version', 'Last-Event-ID' ) ) ) );
	}

	/** @param string[] $headers */
	public static function cors_expose_headers( $headers ) {
		return array_values( array_unique( array_merge( (array) $headers, array( 'WWW-Authenticate', 'Mcp-Session-Id' ) ) ) );
	}

	/** Application-password sign-in is skipped for the OAuth endpoints only. */
	public static function skip_app_password_for_oauth( $is_api ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only.
		$route = isset( $_GET['rest_route'] ) ? (string) wp_unslash( $_GET['rest_route'] ) : (string) wp_parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
		// phpcs:enable
		return false !== strpos( $route, '/' . self::NS . '/oauth/' ) ? false : $is_api;
	}

	/** Lowercase scheme and host, no trailing slash: how resource URIs are compared (MCP spec). */
	public static function canonical( $uri ) {
		$p = wp_parse_url( trim( (string) $uri ) );
		if ( ! $p || empty( $p['scheme'] ) || empty( $p['host'] ) ) {
			return '';
		}
		$out = strtolower( $p['scheme'] ) . '://' . strtolower( $p['host'] ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) . ( $p['path'] ?? '' );
		$out = untrailingslashit( $out );
		return isset( $p['query'] ) ? $out . '?' . $p['query'] : $out;
	}

	/* ============================================================ discovery */

	/** The MCP endpoint tokens are issued for (RFC 8707 resource). */
	public static function resource() {
		return rest_url( 'mcp/' . Digispot_Mcp_Access::SERVER_ROUTE );
	}

	/** Where the protected-resource metadata lives (always reachable: a REST route). */
	public static function resource_metadata_url() {
		return rest_url( self::NS . '/oauth/resource' );
	}

	/** 'site' when /.well-known reaches WordPress at the domain root, else 'broker'. */
	public static function issuer_mode() {
		$forced = defined( 'DIGISPOT_OAUTH_ISSUER_MODE' ) ? (string) DIGISPOT_OAUTH_ISSUER_MODE : '';
		if ( in_array( $forced, array( 'site', 'broker' ), true ) ) {
			return $forced;
		}
		$mode = get_transient( self::MODE_TRANSIENT );
		if ( 'site' !== $mode && 'broker' !== $mode ) {
			$mode = self::self_check() ? 'site' : 'broker';
			set_transient( self::MODE_TRANSIENT, $mode, 'site' === $mode ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
		}
		return $mode;
	}

	public static function issuer( $mode = '' ) {
		$mode = '' !== $mode ? $mode : self::issuer_mode();
		if ( 'broker' === $mode ) {
			return self::broker_base() . '/as/' . self::b64url( rest_url( self::NS . '/oauth/metadata' ) );
		}
		return untrailingslashit( home_url() );
	}

	private static function broker_base() {
		$url = defined( 'DIGISPOT_OAUTH_BROKER_URL' ) ? (string) DIGISPOT_OAUTH_BROKER_URL : self::BROKER_URL;
		return untrailingslashit( $url );
	}

	/** Does this site's own /.well-known/oauth-authorization-server answer with our metadata? */
	private static function self_check() {
		$res = wp_remote_get(
			self::well_known_url( 'oauth-authorization-server' ),
			array(
				'timeout'     => 5,
				'redirection' => 0,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core filter.
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return false;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		return is_array( $data ) && ( $data['issuer'] ?? '' ) === self::issuer( 'site' );
	}

	/** RFC 8414 location for the site issuer: /.well-known/<name> + home path. */
	private static function well_known_url( $name ) {
		$home = wp_parse_url( home_url() );
		$base = ( $home['scheme'] ?? 'https' ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		return $base . '/.well-known/' . $name . untrailingslashit( (string) ( $home['path'] ?? '' ) );
	}

	/** RFC 9728 protected-resource metadata. */
	public static function resource_document() {
		return array(
			'resource'                 => self::resource(),
			'authorization_servers'    => array( self::issuer() ),
			'scopes_supported'         => array( Digispot_Mcp_OAuth_Store::SCOPE_READ, Digispot_Mcp_OAuth_Store::SCOPE_SUGGEST, Digispot_Mcp_OAuth_Store::SCOPE_WRITE ),
			'bearer_methods_supported' => array( 'header' ),
			'resource_name'            => sprintf( /* translators: %s: site name */ __( 'Digispot AI SEO — %s', 'digispot-ai' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
		);
	}

	/** RFC 8414 authorization-server metadata; every endpoint is on this site. */
	public static function server_document( $mode = '' ) {
		return array(
			'issuer'                                => self::issuer( $mode ),
			'authorization_endpoint'                => rest_url( self::NS . '/oauth/authorize' ),
			'token_endpoint'                        => rest_url( self::NS . '/oauth/token' ),
			'registration_endpoint'                 => rest_url( self::NS . '/oauth/register' ),
			'revocation_endpoint'                   => rest_url( self::NS . '/oauth/revoke' ),
			'response_types_supported'              => array( 'code' ),
			'grant_types_supported'                 => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'      => array( 'S256' ),
			'token_endpoint_auth_methods_supported' => array( 'none', 'client_secret_basic', 'client_secret_post' ),
			'revocation_endpoint_auth_methods_supported' => array( 'none', 'client_secret_basic', 'client_secret_post' ),
			// RFC 9207: the redirect back to the app carries iss, so an app talking to several servers can't be mixed up.
			'authorization_response_iss_parameter_supported' => true,
			'scopes_supported'                      => array( Digispot_Mcp_OAuth_Store::SCOPE_READ, Digispot_Mcp_OAuth_Store::SCOPE_SUGGEST, Digispot_Mcp_OAuth_Store::SCOPE_WRITE ),
			'client_id_metadata_document_supported' => true,
			// Lets wordpress.digispot.ai confirm it is republishing a Digispot site.
			'digispot_oauth'                        => 1,
		);
	}

	/**
	 * Serve the /.well-known documents when the host lets them reach WordPress.
	 *
	 * @param bool $parse Whether WordPress should parse the request.
	 * @return bool
	 */
	public static function well_known( $parse ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared, never output.
		$path = (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
		if ( false === strpos( $path, '/.well-known/' ) ) {
			return $parse;
		}
		$home     = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$resource = (string) wp_parse_url( self::resource(), PHP_URL_PATH );
		$doc      = null;
		if ( in_array( $path, array( '/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource' . $resource ), true ) ) {
			$doc = self::resource_document();
		} elseif ( in_array( $path, array( '/.well-known/oauth-authorization-server' . $home, '/.well-known/openid-configuration' . $home, $home . '/.well-known/openid-configuration' ), true ) ) {
			// Always the site issuer here: this is exactly what the self-check reads.
			$doc = self::server_document( 'site' );
		}
		if ( null === $doc ) {
			return $parse;
		}
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
		header( 'Access-Control-Allow-Origin: *' );
		echo wp_json_encode( $doc, JSON_UNESCAPED_SLASHES );
		exit;
	}

	/* ================================================================= REST */

	public static function register_routes() {
		$public = '__return_true';
		register_rest_route(
			self::NS,
			'/oauth/resource',
			array(
				'methods'             => 'GET',
				'permission_callback' => $public,
				'callback'            => static function () {
					return self::json( self::resource_document() );
				},
			)
		);
		register_rest_route(
			self::NS,
			'/oauth/metadata',
			array(
				'methods'             => 'GET',
				'permission_callback' => $public,
				'callback'            => static function () {
					return self::json( self::server_document() );
				},
			)
		);
		register_rest_route(
			self::NS,
			'/oauth/register',
			array(
				'methods'             => 'POST',
				'permission_callback' => $public,
				'callback'            => array( __CLASS__, 'register_client' ),
			)
		);
		register_rest_route(
			self::NS,
			'/oauth/authorize',
			array(
				'methods'             => 'GET',
				'permission_callback' => $public,
				'callback'            => array( __CLASS__, 'authorize' ),
			)
		);
		register_rest_route(
			self::NS,
			'/oauth/token',
			array(
				'methods'             => 'POST',
				'permission_callback' => $public,
				'callback'            => array( __CLASS__, 'token' ),
			)
		);
		register_rest_route(
			self::NS,
			'/oauth/revoke',
			array(
				'methods'             => 'POST',
				'permission_callback' => $public,
				'callback'            => array( __CLASS__, 'revoke' ),
			)
		);
	}

	/** POST /oauth/register — RFC 7591, public clients only. */
	public static function register_client( WP_REST_Request $request ) {
		if ( self::limited( 'reg', 20, HOUR_IN_SECONDS ) ) {
			return self::oauth_error( 'temporarily_unavailable', 'Too many registrations from this address. Try again later.', 429 );
		}
		$body = (array) $request->get_json_params();
		$uris = array_values( array_filter( (array) ( $body['redirect_uris'] ?? array() ), 'is_string' ) );
		if ( ! $uris || count( $uris ) > 10 ) {
			return self::oauth_error( 'invalid_redirect_uri', 'Send one to ten redirect_uris.' );
		}
		foreach ( $uris as $uri ) {
			if ( ! self::valid_redirect( $uri ) ) {
				return self::oauth_error( 'invalid_redirect_uri', 'Redirect URIs must use https, a loopback http address, or an app scheme.' );
			}
		}
		$auth = (string) ( $body['token_endpoint_auth_method'] ?? 'none' );
		if ( ! in_array( $auth, array( 'none', 'client_secret_basic', 'client_secret_post' ), true ) ) {
			return self::oauth_error( 'invalid_client_metadata', 'token_endpoint_auth_method must be none, client_secret_basic or client_secret_post.' );
		}
		$name   = sanitize_text_field( (string) ( $body['client_name'] ?? '' ) );
		$name   = '' !== $name ? $name : __( 'AI app', 'digispot-ai' );
		$id     = 'dsc_' . bin2hex( random_bytes( 16 ) );
		$secret = 'none' === $auth ? '' : 'dss_' . bin2hex( random_bytes( 32 ) );
		$client = Digispot_Mcp_OAuth_Store::save_client( $id, $name, $uris, 'dcr', $secret );
		if ( ! $client ) {
			return self::oauth_error( 'temporarily_unavailable', 'The site could not save the registration. Try again in a moment.', 503 );
		}
		$out = array(
			'client_id'                  => $id,
			'client_id_issued_at'        => strtotime( $client['created_at'] . ' UTC' ),
			'client_name'                => $name,
			'redirect_uris'              => $uris,
			'grant_types'                => array( 'authorization_code', 'refresh_token' ),
			'response_types'             => array( 'code' ),
			'token_endpoint_auth_method' => $auth,
		);
		if ( '' !== $secret ) {
			$out['client_secret']            = $secret;
			$out['client_secret_expires_at'] = 0;
		}
		return self::json( $out, 201 );
	}

	/** GET /oauth/authorize — check the request, then hand over to the wp-admin consent screen. */
	public static function authorize( WP_REST_Request $request ) {
		$params = self::authorize_params( $request->get_query_params() );
		$check  = self::check_authorize( $params );
		if ( is_wp_error( $check ) ) {
			if ( 'redirect' === ( $check->get_error_data()['mode'] ?? '' ) ) {
				return self::redirect_response( self::error_redirect( $params, $check ) );
			}
			return self::oauth_error( $check->get_error_code(), $check->get_error_message() );
		}
		return self::redirect_response( add_query_arg( array_map( 'rawurlencode', array( 'page' => self::CONSENT_PAGE ) + $params ), admin_url( 'admin.php' ) ) );
	}

	/** POST /oauth/token. */
	public static function token( WP_REST_Request $request ) {
		if ( self::limited( 'tok', 60, MINUTE_IN_SECONDS ) ) {
			return self::oauth_error( 'temporarily_unavailable', 'Too many token requests. Try again in a minute.', 429 );
		}
		$grant = (string) $request->get_param( 'grant_type' );
		list( $client, $secret ) = self::client_credentials( $request );
		if ( '' === $client ) {
			return self::oauth_error( 'invalid_request', 'client_id is required.' );
		}
		if ( ! Digispot_Mcp_OAuth_Store::client_authenticates( $client, $secret ) ) {
			$r = self::oauth_error( 'invalid_client', 'Client authentication failed.', 401 );
			$r->header( 'WWW-Authenticate', 'Basic realm="digispot-oauth"' );
			return $r;
		}
		$resource = (string) $request->get_param( 'resource' );
		if ( '' !== $resource && self::canonical( $resource ) !== self::canonical( self::resource() ) ) {
			return self::oauth_error( 'invalid_target', 'The resource must be this site’s Digispot MCP endpoint.' );
		}
		if ( 'authorization_code' === $grant ) {
			$result = Digispot_Mcp_OAuth_Store::redeem_code(
				(string) $request->get_param( 'code' ),
				$client,
				(string) $request->get_param( 'redirect_uri' ),
				(string) $request->get_param( 'code_verifier' )
			);
		} elseif ( 'refresh_token' === $grant ) {
			$result = Digispot_Mcp_OAuth_Store::refresh( (string) $request->get_param( 'refresh_token' ), $client );
		} else {
			return self::oauth_error( 'unsupported_grant_type', 'Use authorization_code or refresh_token.' );
		}
		if ( is_wp_error( $result ) ) {
			$status = (int) ( $result->get_error_data()['status'] ?? 400 );
			return self::oauth_error( $result->get_error_code(), $result->get_error_message(), $status );
		}
		return self::json( $result );
	}

	/**
	 * client_id and secret from HTTP Basic (client_secret_basic) or the body
	 * (client_secret_post / public clients).
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function client_credentials( WP_REST_Request $request ) {
		$basic = (string) $request->get_header( 'authorization' );
		if ( preg_match( '/^Basic\s+([A-Za-z0-9+\/=]+)$/i', trim( $basic ), $m ) ) {
			$pair = base64_decode( $m[1], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- HTTP Basic credentials.
			if ( false !== $pair && false !== strpos( $pair, ':' ) ) {
				list( $id, $secret ) = explode( ':', $pair, 2 );
				return array( rawurldecode( $id ), rawurldecode( $secret ) );
			}
		}
		return array( (string) $request->get_param( 'client_id' ), (string) $request->get_param( 'client_secret' ) );
	}

	/** POST /oauth/revoke — always 200, as RFC 7009 asks. */
	public static function revoke( WP_REST_Request $request ) {
		Digispot_Mcp_OAuth_Store::revoke_token( (string) $request->get_param( 'token' ) );
		return self::json( array() );
	}

	/* ============================================================== consent */

	public static function register_consent_page() {
		$hook = add_submenu_page(
			'', // Hidden: reached only from /oauth/authorize.
			__( 'Connect an AI app', 'digispot-ai' ),
			__( 'Connect an AI app', 'digispot-ai' ),
			'manage_options',
			self::CONSENT_PAGE,
			array( __CLASS__, 'render_consent' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'quiet_consent_page' ) );
		}
	}

	/** The consent screen is a decision, not a dashboard: other plugins' notices and nags stay off it. */
	public static function quiet_consent_page() {
		add_action(
			'admin_head',
			static function () {
				foreach ( array( 'admin_notices', 'all_admin_notices', 'user_admin_notices', 'network_admin_notices' ) as $hook ) {
					remove_all_actions( $hook );
				}
			},
			PHP_INT_MAX
		);
	}

	/** One choice: radio, bold label (+ optional "Recommended" pill), one-line description under it. */
	private static function consent_option( $name, $value, $label, $description, $checked, $recommended = false ) {
		$pill = $recommended ? ' <span class="dsc-pill">' . esc_html__( 'Recommended', 'digispot-ai' ) . '</span>' : '';
		return '<label class="dsc-opt"><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . ( $checked ? ' checked' : '' ) . '>'
			. '<span><strong>' . esc_html( $label ) . '</strong>' . $pill . '<span class="dsc-desc">' . esc_html( $description ) . '</span></span></label>';
	}

	/** A hover tip beside a heading, in plain wp-admin markup. */
	private static function consent_tip( $text ) {
		return ' <span class="dashicons dashicons-info-outline dsc-tip" title="' . esc_attr( $text ) . '" aria-label="' . esc_attr( $text ) . '" role="img"></span>';
	}

	public static function render_consent() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render; the decision posts with a nonce.
		$params = self::authorize_params( wp_unslash( $_GET ) );
		$check  = self::check_authorize( $params );
		echo '<div class="wrap digispot-consent">';
		echo '<style>'
			. '.digispot-consent{max-width:640px}.digispot-consent .dsc-card{background:#fff;border:1px solid #c3c4c7;border-radius:4px;padding:20px 24px 16px;margin-top:12px}'
			. '.digispot-consent h1{font-size:20px;line-height:1.3;margin:0 0 6px;padding:0}.digispot-consent .dsc-lead{margin:0 0 4px;color:#3c434a}'
			. '.digispot-consent .notice.inline{margin:10px 0 0}'
			. '.digispot-consent fieldset{margin:14px 0 0}.digispot-consent legend,.digispot-consent .dsc-label{font-weight:600;margin:0 0 6px;padding:0;display:flex;align-items:center;gap:2px}'
			. '.digispot-consent .dsc-tip{font-size:16px;width:16px;height:16px;color:#787c82;cursor:help;vertical-align:middle}'
			. '.digispot-consent .dsc-opt{display:flex;gap:8px;align-items:flex-start;padding:7px 10px;border:1px solid #dcdcde;border-radius:4px;margin:0 0 6px;cursor:pointer;background:#fff}'
			. '.digispot-consent .dsc-opt:has(input:checked){border-color:#2271b1;background:#f0f6fc}.digispot-consent .dsc-opt input{margin:2px 0 0}'
			. '.digispot-consent .dsc-desc{display:block;color:#646970;font-size:12px;line-height:1.5}'
			. '.digispot-consent .dsc-pill{display:inline-block;margin-left:6px;padding:0 6px;border-radius:9px;background:#edfaef;color:#007017;font-size:11px;font-weight:600;line-height:17px;vertical-align:1px}'
			. '.digispot-consent .dsc-list label{display:block;margin:0 0 4px}.digispot-consent .dsc-list input{margin:0 6px 0 0;vertical-align:-1px}'
			. '.digispot-consent .dsc-row{display:flex;align-items:center;gap:10px;margin:14px 0 0}.digispot-consent .dsc-row .dsc-label{margin:0}'
			. '.digispot-consent .dsc-note{margin:10px 0 0;color:#646970;font-size:12px}'
			. '.digispot-consent .submit{margin:16px 0 0;padding:14px 0 0;border-top:1px solid #f0f0f1;display:flex;align-items:center;gap:8px}.digispot-consent .submit .dsc-note{margin:0 0 0 auto}'
			. '</style>';
		if ( is_wp_error( $check ) ) {
			printf( '<div class="dsc-card"><h1>%s</h1><div class="notice notice-error inline"><p>%s</p></div></div></div>', esc_html__( 'This connection request is not valid', 'digispot-ai' ), esc_html( $check->get_error_message() ) );
			return;
		}
		$client   = $check;
		$host     = (string) wp_parse_url( $params['redirect_uri'], PHP_URL_HOST );
		$host     = '' !== $host ? $host : (string) wp_parse_url( $params['redirect_uri'], PHP_URL_SCHEME ) . ':';
		$accounts = Digispot_Mcp_Access::agent_accounts();
		// Reconnecting the same app reuses its agent account instead of creating another one.
		$previous = Digispot_Mcp_OAuth_Store::last_account_for( (string) $client['client_name'] );
		echo '<div class="dsc-card">';
		echo '<h1>' . esc_html( sprintf( /* translators: 1: app name, 2: site name */ __( 'Allow %1$s to use Digispot AI on %2$s?', 'digispot-ai' ), $client['client_name'], get_bloginfo( 'name' ) ) ) . '</h1>';
		echo '<p class="dsc-lead">' . esc_html( sprintf( /* translators: %s: host the app returns to, e.g. claude.ai */ __( 'After you allow it, you return to %s. The app only uses Digispot’s AI agent tools, under your guardrails.', 'digispot-ai' ), $host ) )
			. self::consent_tip( __( 'Guardrails: approvals, change limits, protected pages and the activity log. Nothing outside Digispot’s agent tools is reachable.', 'digispot-ai' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- consent_tip() escapes its text.
		$rhost = strtolower( (string) wp_parse_url( $params['redirect_uri'], PHP_URL_HOST ) );
		if ( self::is_loopback( $rhost ) ) {
			// MCP spec: warn for localhost-only redirects; any program on this computer could claim to be this app.
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This app signs in through a local address on your computer (localhost). Allow it only if you started this connection yourself just now, in an app you trust.', 'digispot-ai' ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'digispot_oauth_consent' );
		echo '<input type="hidden" name="action" value="digispot_oauth_consent">';
		foreach ( $params as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( 'oauth_' . $k ) . '" value="' . esc_attr( $v ) . '">';
		}

		echo '<fieldset class="dsc-list"><legend>' . esc_html__( 'Account', 'digispot-ai' ) . self::consent_tip( __( 'The app runs as a separate AI agent account, never as you. Reusing an account keeps its history and settings together.', 'digispot-ai' ) ) . '</legend>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- consent_tip() escapes its text.
		echo '<label><input type="radio" name="run_as" value="new"' . checked( 0, $previous, false ) . '>' . esc_html( sprintf( /* translators: %s: app name */ __( 'A new agent account for %s', 'digispot-ai' ), $client['client_name'] ) ) . '</label>';
		foreach ( $accounts as $a ) {
			$label = (string) ( $a['display_name'] ?? $a['username'] ?? '' );
			if ( (int) $a['user_id'] === $previous ) {
				/* translators: %s: agent account name */
				$label = sprintf( __( '%s (used by this app before)', 'digispot-ai' ), $label );
			}
			echo '<label><input type="radio" name="run_as" value="' . esc_attr( (string) $a['user_id'] ) . '"' . checked( (int) $a['user_id'], $previous, false ) . '>' . esc_html( $label ) . '</label>';
		}
		echo '</fieldset>';

		echo '<fieldset><legend>' . esc_html__( 'Account access', 'digispot-ai' ) . self::consent_tip( __( 'Change it later under AI Agent (MCP) → Activity → Connections.', 'digispot-ai' ) ) . '</legend>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- consent_tip() escapes its text.
		// Reconnecting keeps the account's current level unless the owner changes it here.
		$prev_user  = $previous ? get_userdata( $previous ) : false;
		$prev_admin = $prev_user && in_array( 'administrator', (array) $prev_user->roles, true );
		echo self::consent_option( 'account_access', 'seo', __( 'SEO auditor', 'digispot-ai' ), __( 'Page SEO and content through Digispot tools. No redirects or Digispot settings.', 'digispot-ai' ), ! $prev_admin, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		echo self::consent_option( 'account_access', 'admin', __( 'Full access', 'digispot-ai' ), __( 'Also redirects, sitemap and Digispot settings. Still only Digispot agent tools, under your guardrails.', 'digispot-ai' ), $prev_admin ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		echo '</fieldset>';

		echo '<fieldset><legend>' . esc_html__( 'It may', 'digispot-ai' ) . self::consent_tip( __( 'Every change stays within your limits and protected pages, and can be undone. Change this later under AI Agent (MCP) → Activity → Connections.', 'digispot-ai' ) ) . '</legend>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- consent_tip() escapes its text.
		$default = Digispot_Agent_Guard::settings()['default_level'];
		echo self::consent_option( 'access', 'read', __( 'Read only', 'digispot-ai' ), __( 'Sees SEO data and reports. Cannot change anything.', 'digispot-ai' ), 'read' === $default ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		echo self::consent_option( 'access', 'suggest', __( 'Suggest changes', 'digispot-ai' ), __( 'Proposes changes; each waits for your approval.', 'digispot-ai' ), 'suggest' === $default, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		echo self::consent_option( 'access', 'write', __( 'Make SEO changes', 'digispot-ai' ), __( 'Titles, descriptions, focus keywords and image alt text go live at once, with undo. Canonical, indexing, redirect, link, schema and content changes still wait for you.', 'digispot-ai' ), 'write' === $default ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		if ( ! Digispot_Mcp_Access::group_enabled( 'digispot-seo-changes' ) ) {
			echo '<p class="dsc-note">' . esc_html__( 'SEO changes are not shared with agents right now. Turn them on under AI Agent (MCP) → Permissions when you want this app to use them.', 'digispot-ai' ) . '</p>';
		}
		echo '</fieldset>';

		echo '<div class="dsc-row"><label class="dsc-label" for="digispot-oauth-lifetime">' . esc_html__( 'Valid for', 'digispot-ai' ) . '</label><select name="lifetime" id="digispot-oauth-lifetime">';
		echo '<option value="86400">' . esc_html__( '1 day', 'digispot-ai' ) . '</option>';
		echo '<option value="2592000" selected>' . esc_html__( '30 days', 'digispot-ai' ) . '</option>';
		echo '<option value="0">' . esc_html__( 'Until I revoke it', 'digispot-ai' ) . '</option>';
		echo '</select>' . self::consent_tip( __( 'After this the app has to be approved again. Revoke it earlier any time under AI Agent (MCP) → Activity → Connections.', 'digispot-ai' ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- consent_tip() escapes its text.
		if ( ! Digispot_Mcp_Access::is_on() ) {
			// Access is off by default; without it the app's first call is refused and its setup fails.
			echo '<div class="dsc-row"><label><input type="checkbox" name="access_on" value="1" checked> ' . esc_html__( 'Turn AI agent access on until I turn it off', 'digispot-ai' ) . '</label>'
				. self::consent_tip( __( 'Agent access is off right now, so the app could connect but every request would be refused. Turn it off any time under AI Agent (MCP).', 'digispot-ai' ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- consent_tip() escapes its text.
		}
		echo '<p class="submit"><button type="submit" name="decision" value="allow" class="button button-primary">' . esc_html__( 'Allow', 'digispot-ai' ) . '</button>';
		echo '<button type="submit" name="decision" value="deny" class="button">' . esc_html__( 'Cancel', 'digispot-ai' ) . '</button>';
		echo '<span class="dsc-note">' . esc_html__( 'Revoke any time under AI Agent (MCP) → Activity.', 'digispot-ai' ) . '</span></p>';
		echo '</form></div></div>';
	}

	public static function handle_consent() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Only an administrator can connect AI apps. Ask an administrator to approve this app.', 'digispot-ai' ), esc_html__( 'Connect an AI app', 'digispot-ai' ), array( 'response' => 403, 'back_link' => true ) );
		}
		check_admin_referer( 'digispot_oauth_consent' );
		$raw = array();
		foreach ( array_keys( self::authorize_params( array() ) ) as $k ) {
			$raw[ $k ] = isset( $_POST[ 'oauth_' . $k ] ) ? (string) wp_unslash( $_POST[ 'oauth_' . $k ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by check_authorize().
		}
		$params = self::authorize_params( $raw );
		$client = self::check_authorize( $params );
		if ( is_wp_error( $client ) ) {
			wp_die( esc_html( $client->get_error_message() ), esc_html__( 'Connect an AI app', 'digispot-ai' ), array( 'response' => 400, 'back_link' => true ) );
		}
		if ( 'allow' !== ( isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '' ) ) {
			self::send_redirect( self::error_redirect( $params, new WP_Error( 'access_denied', 'The site owner declined.' ) ) );
		}
		$run_as         = isset( $_POST['run_as'] ) ? sanitize_key( wp_unslash( $_POST['run_as'] ) ) : 'new';
		$account_access = isset( $_POST['account_access'] ) ? sanitize_key( wp_unslash( $_POST['account_access'] ) ) : 'seo';
		if ( ! isset( Digispot_Mcp_Access::AGENT_ACCESS[ $account_access ] ) ) {
			$account_access = 'seo';
		}
		// Full access makes an Administrator account; the REST route for agent accounts needs create_users too.
		if ( 'admin' === $account_access && ! current_user_can( 'create_users' ) ) {
			$account_access = 'seo';
		}
		if ( 'new' === $run_as ) {
			$account = Digispot_Mcp_Access::create_agent_user( (string) $client['client_name'], $account_access, false );
			if ( is_wp_error( $account ) ) {
				wp_die( esc_html( $account->get_error_message() ), esc_html__( 'Connect an AI app', 'digispot-ai' ), array( 'response' => 500, 'back_link' => true ) );
			}
			$user_id = (int) $account['user_id'];
		} else {
			$user_id = (int) $run_as;
			if ( ! $user_id || ! get_user_meta( $user_id, 'digispot_agent_account', true ) ) {
				wp_die( esc_html__( 'Choose an AI agent account.', 'digispot-ai' ), esc_html__( 'Connect an AI app', 'digispot-ai' ), array( 'response' => 400, 'back_link' => true ) );
			}
			// Apply the chosen level when reconnecting an existing account (e.g. promote to Full access for redirects).
			$set = Digispot_Mcp_Access::set_agent_access( $user_id, $account_access );
			if ( is_wp_error( $set ) ) {
				wp_die( esc_html( $set->get_error_message() ), esc_html__( 'Connect an AI app', 'digispot-ai' ), array( 'response' => 400, 'back_link' => true ) );
			}
		}
		$level = isset( $_POST['access'] ) ? sanitize_key( wp_unslash( $_POST['access'] ) ) : 'read';
		if ( ! empty( $_POST['access_on'] ) && ! Digispot_Mcp_Access::is_on() ) {
			Digispot_Mcp_Access::turn_on( 0 );
		}
		$grant = Digispot_Mcp_OAuth_Store::create_grant(
			array(
				'client_id'      => $params['client_id'],
				'client_name'    => $client['client_name'],
				'user_id'        => $user_id,
				'approved_by'    => get_current_user_id(),
				'scope'          => Digispot_Mcp_OAuth_Store::scope_for( $level ),
				'resource'       => self::resource(),
				'redirect_uri'   => $params['redirect_uri'],
				'code_challenge' => $params['code_challenge'],
				'lifetime'       => isset( $_POST['lifetime'] ) ? absint( $_POST['lifetime'] ) : 86400,
			)
		);
		$args = array( 'code' => $grant['code'] );
		if ( '' !== $params['state'] ) {
			$args['state'] = $params['state'];
		}
		$args['iss'] = self::issuer();
		self::send_redirect( add_query_arg( array_map( 'rawurlencode', $args ), $params['redirect_uri'] ) );
	}

	/* ===================================================== Bearer sign-in */

	/**
	 * Sign in the agent account behind a Bearer token, on the Digispot MCP
	 * endpoint only. Any other route ignores Bearer tokens.
	 *
	 * @param int|false $user_id User found so far.
	 * @return int|false
	 */
	public static function bearer_user( $user_id ) {
		if ( $user_id || self::$resolved ) {
			return $user_id;
		}
		$token = self::bearer_token();
		if ( '' === $token || ! self::is_mcp_request() ) {
			return $user_id;
		}
		self::$resolved = true;
		$grant          = Digispot_Mcp_OAuth_Store::grant_for_access_token( $token );
		$user           = $grant ? get_userdata( (int) $grant['user_id'] ) : false;
		if ( ! $grant || ! $user || ! get_user_meta( $user->ID, 'digispot_agent_account', true ) ) {
			self::$auth_error = new WP_Error( 'invalid_token', __( 'This sign-in is not valid any more. Reconnect the app to this site.', 'digispot-ai' ), array( 'status' => 401 ) );
			return $user_id;
		}
		Digispot_Agent_Credential::set_oauth( (string) $grant['grant_id'], (string) $grant['client_name'], Digispot_Mcp_OAuth_Store::level( $grant ) );
		Digispot_Mcp_OAuth_Store::touch( $grant );
		return (int) $user->ID;
	}

	/**
	 * @param WP_Error|null|true $result Earlier result.
	 * @return WP_Error|null|true
	 */
	public static function auth_errors( $result ) {
		if ( null !== $result || null === self::$auth_error ) {
			return $result;
		}
		return self::$auth_error;
	}

	/**
	 * Tell an app how to sign in when the MCP endpoint answers 401 (RFC 9728 §5.1).
	 *
	 * @param WP_HTTP_Response $response Response.
	 * @param WP_REST_Server   $server   Server.
	 * @param WP_REST_Request  $request  Request.
	 * @return WP_HTTP_Response
	 */
	public static function challenge( $response, $server, $request ) {
		if ( ! $response instanceof WP_HTTP_Response || 401 !== (int) $response->get_status() ) {
			return $response;
		}
		$route = '/mcp/' . Digispot_Mcp_Access::SERVER_ROUTE;
		if ( ! $request instanceof WP_REST_Request || untrailingslashit( (string) $request->get_route() ) !== $route ) {
			return $response;
		}
		$value = 'Bearer resource_metadata="' . self::resource_metadata_url() . '", scope="' . Digispot_Mcp_OAuth_Store::SCOPE_READ . ' ' . Digispot_Mcp_OAuth_Store::SCOPE_SUGGEST . ' ' . Digispot_Mcp_OAuth_Store::SCOPE_WRITE . '"';
		if ( null !== self::$auth_error ) {
			$value .= ', error="invalid_token"';
		}
		$response->header( 'WWW-Authenticate', $value );
		return $response;
	}

	/** Bearer token from the Authorization header ('' when none). */
	private static function bearer_token() {
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared and hashed, never output.
			$value = isset( $_SERVER[ $key ] ) ? trim( (string) wp_unslash( $_SERVER[ $key ] ) ) : '';
			if ( preg_match( '/^Bearer\s+([A-Za-z0-9._~+\/-]+=*)$/i', $value, $m ) ) {
				return $m[1];
			}
		}
		return '';
	}

	/** Is this request for the Digispot MCP endpoint (pretty permalinks or ?rest_route=)? */
	private static function is_mcp_request() {
		$route = '/mcp/' . Digispot_Mcp_Access::SERVER_ROUTE;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only.
		if ( isset( $_GET['rest_route'] ) ) {
			return untrailingslashit( (string) wp_unslash( $_GET['rest_route'] ) ) === $route;
		}
		$path = (string) wp_parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
		// phpcs:enable
		$suffix = '/' . rest_get_url_prefix() . $route;
		return substr( untrailingslashit( $path ), -strlen( $suffix ) ) === $suffix;
	}

	/* ============================================================ helpers */

	/** The authorize parameters we use, all strings. */
	private static function authorize_params( $source ) {
		$out = array();
		foreach ( array( 'response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state', 'scope', 'resource' ) as $k ) {
			$out[ $k ] = isset( $source[ $k ] ) && is_scalar( $source[ $k ] ) ? (string) $source[ $k ] : '';
		}
		return $out;
	}

	/**
	 * Validate an authorization request.
	 *
	 * @return array|WP_Error Client, or an error. Errors with data mode=redirect may go back to the
	 *                        app; the others must not (unknown app or redirect URI).
	 */
	private static function check_authorize( array $p ) {
		$client = self::resolve_client( $p['client_id'] );
		if ( ! $client ) {
			return new WP_Error(
				'invalid_client',
				0 === strpos( $p['client_id'], 'https://' )
					? __( 'The site could not read this app’s details from its address (it timed out or answered with an error). Try connecting again in a moment.', 'digispot-ai' )
					: __( 'This app is not registered with the site. Start the connection again from the app.', 'digispot-ai' )
			);
		}
		if ( ! self::redirect_registered( $p['redirect_uri'], (array) $client['redirect_uris'] ) ) {
			return new WP_Error( 'invalid_request', __( 'The app’s return address does not match its registration.', 'digispot-ai' ) );
		}
		$redirect = array( 'mode' => 'redirect' );
		if ( 'code' !== $p['response_type'] ) {
			return new WP_Error( 'unsupported_response_type', 'Only response_type=code is supported.', $redirect );
		}
		if ( 'S256' !== $p['code_challenge_method'] || ! preg_match( '/^[A-Za-z0-9_-]{43,128}$/', $p['code_challenge'] ) ) {
			return new WP_Error( 'invalid_request', 'PKCE with code_challenge_method=S256 is required.', $redirect );
		}
		if ( '' !== $p['resource'] && self::canonical( $p['resource'] ) !== self::canonical( self::resource() ) ) {
			return new WP_Error( 'invalid_target', 'The resource must be this site’s Digispot MCP endpoint.', $redirect );
		}
		return $client;
	}

	/** A registered app, or a Client ID Metadata Document fetched from its https client_id. */
	private static function resolve_client( $client_id ) {
		if ( '' === $client_id || strlen( $client_id ) > 255 ) {
			return null;
		}
		if ( 0 !== strpos( $client_id, 'https://' ) ) {
			return Digispot_Mcp_OAuth_Store::client( $client_id );
		}
		$cache = 'digispot_oauth_cimd_' . md5( $client_id );
		$known = Digispot_Mcp_OAuth_Store::client( $client_id );
		if ( $known && get_transient( $cache ) ) {
			return $known;
		}
		$res = wp_safe_remote_get(
			$client_id,
			array(
				'timeout'             => 3,
				'redirection'         => 0,
				'limit_response_size' => 32768,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		$doc = is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ? null : json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $doc ) || ( $doc['client_id'] ?? '' ) !== $client_id ) {
			return $known;
		}
		$uris = array_values( array_filter( (array) ( $doc['redirect_uris'] ?? array() ), array( __CLASS__, 'valid_redirect' ) ) );
		if ( ! $uris ) {
			return null;
		}
		$name = sanitize_text_field( (string) ( $doc['client_name'] ?? '' ) );
		set_transient( $cache, 1, DAY_IN_SECONDS );
		return Digispot_Mcp_OAuth_Store::save_client( $client_id, '' !== $name ? $name : (string) wp_parse_url( $client_id, PHP_URL_HOST ), $uris, 'cimd' );
	}

	/** https, http on loopback, or an app's own scheme (RFC 8252); never script-like schemes. */
	public static function valid_redirect( $uri ) {
		if ( ! is_string( $uri ) || strlen( $uri ) > 2000 ) {
			return false;
		}
		$p = wp_parse_url( $uri );
		if ( ! $p || empty( $p['scheme'] ) || isset( $p['fragment'] ) ) {
			return false;
		}
		$scheme = strtolower( $p['scheme'] );
		if ( 'https' === $scheme ) {
			return ! empty( $p['host'] );
		}
		if ( 'http' === $scheme ) {
			return self::is_loopback( (string) ( $p['host'] ?? '' ) );
		}
		return (bool) preg_match( '/^[a-z][a-z0-9+.-]*$/', $scheme ) && ! in_array( $scheme, array( 'javascript', 'data', 'file', 'vbscript', 'about', 'blob', 'ftp', 'ws', 'wss' ), true );
	}

	private static function is_loopback( $host ) {
		return in_array( strtolower( trim( $host, '[]' ) ), array( 'localhost', '127.0.0.1', '::1' ), true );
	}

	/** Exact match; loopback http may use any port (RFC 8252 §7.3). */
	private static function redirect_registered( $uri, array $registered ) {
		if ( in_array( $uri, $registered, true ) ) {
			return true;
		}
		$p = wp_parse_url( $uri );
		if ( ! $p || 'http' !== strtolower( (string) ( $p['scheme'] ?? '' ) ) || ! self::is_loopback( (string) ( $p['host'] ?? '' ) ) ) {
			return false;
		}
		foreach ( $registered as $r ) {
			$q = wp_parse_url( (string) $r );
			if ( $q && 'http' === strtolower( (string) ( $q['scheme'] ?? '' ) ) && strtolower( (string) ( $q['host'] ?? '' ) ) === strtolower( (string) $p['host'] )
				&& ( $q['path'] ?? '' ) === ( $p['path'] ?? '' ) && ( $q['query'] ?? '' ) === ( $p['query'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function error_redirect( array $p, WP_Error $e ) {
		$args = array(
			'error'             => $e->get_error_code(),
			'error_description' => $e->get_error_message(),
		);
		if ( '' !== $p['state'] ) {
			$args['state'] = $p['state'];
		}
		$args['iss'] = self::issuer();
		return add_query_arg( array_map( 'rawurlencode', $args ), $p['redirect_uri'] );
	}

	/** 302 to a registered app address (may be another host or an app scheme). */
	private static function send_redirect( $url ) {
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the address was registered by the app and checked by check_authorize().
		wp_redirect( $url, 302, 'Digispot AI' );
		exit;
	}

	private static function redirect_response( $url ) {
		$r = new WP_REST_Response( null, 302 );
		$r->header( 'Location', $url );
		$r->header( 'Cache-Control', 'no-store' );
		return $r;
	}

	private static function json( $data, $status = 200 ) {
		$r = new WP_REST_Response( $data, $status );
		$r->header( 'Cache-Control', 'no-store' );
		$r->header( 'Pragma', 'no-cache' );
		$r->header( 'Access-Control-Allow-Origin', '*' );
		return $r;
	}

	/** OAuth error body ({error, error_description}), not the WordPress REST error shape. */
	private static function oauth_error( $code, $description, $status = 400 ) {
		return self::json(
			array(
				'error'             => (string) $code,
				'error_description' => (string) $description,
			),
			$status
		);
	}

	/** Simple per-IP bucket: true when this request is over $max in $window seconds. */
	private static function limited( $bucket, $max, $window ) {
		$key   = 'digispot_oauth_rl_' . $bucket . '_' . substr( md5( Digispot_Mcp_Access::client_ip() ), 0, 12 ) . '_' . (int) floor( time() / $window );
		$count = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, $window );
		return $count > $max;
	}

	private static function b64url( $value ) {
		return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe site id, not obfuscation.
	}
}
