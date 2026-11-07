<?php
/**
 * OAuth storage for AI agent sign-in: registered apps (clients), grants and tokens.
 *
 * A grant is one approval in wp-admin: one app, run as one agent account, for a
 * chosen lifetime. It holds the one-time authorization code; the tokens issued
 * for it live in their own table. Tokens and codes are random 256-bit values
 * stored only as SHA-256 hashes; the plain value is returned once and never kept.
 *
 * Several sessions can share one grant (two Claude Code terminals, Cursor and
 * Claude Code on the same site): every access token stays valid until it
 * expires, and a refresh token that was just rotated is accepted again for
 * REFRESH_GRACE seconds, so sessions that refresh at the same moment do not
 * lock each other out. A rotated refresh token presented after that is treated
 * as stolen and ends the whole grant.
 *
 * Grant ids are UUIDs, the same shape as application-password uuids, so the
 * guard, activity log and pause route treat both kinds of agent alike
 * (see Digispot_Agent_Credential).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Mcp_OAuth_Store {

	const DB_OPTION  = 'digispot_oauth_db';
	const DB_VERSION = '1';

	const CODE_TTL      = 60;      // seconds
	const ACCESS_TTL    = 3600;    // seconds
	const REFRESH_GRACE = 120;     // seconds a just-rotated refresh token still works
	const MAX_CLIENTS   = 500;     // registrations kept; unused ones are pruned first
	const LIFETIMES     = array( 86400, 2592000, 0 ); // 1 day, 30 days, until revoked

	const SCOPE_READ    = 'digispot:read';
	const SCOPE_WRITE   = 'digispot:write';
	// Suggest only: the app may call the change tools, but every change waits for the owner.
	const SCOPE_SUGGEST = 'digispot:suggest';

	/** What an approved app may do: read only, suggest changes for approval, or make changes. */
	const LEVELS = array( 'read', 'suggest', 'write' );

	/** client_id of API tokens created in wp-admin (no browser sign-in, no refresh). */
	const API_CLIENT   = 'pat';
	const TOKEN_PREFIX = 'dsp_';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'ensure_tables' ) );
		add_action( 'deleted_user', array( __CLASS__, 'revoke_for_user' ) );
	}

	/** Deleting an agent account in Users signs out every app that ran as it. */
	public static function revoke_for_user( $user_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- prefixed plugin table; value prepared.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT grant_id FROM ' . self::grants_table() . ' WHERE user_id = %d AND revoked_at IS NULL', (int) $user_id ) );
		foreach ( (array) $ids as $id ) {
			self::revoke( (string) $id );
		}
	}

	public static function clients_table() {
		global $wpdb;
		return $wpdb->prefix . 'digispot_oauth_clients';
	}

	public static function grants_table() {
		global $wpdb;
		return $wpdb->prefix . 'digispot_oauth_grants';
	}

	public static function tokens_table() {
		global $wpdb;
		return $wpdb->prefix . 'digispot_oauth_tokens';
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$clients = self::clients_table();
		$grants  = self::grants_table();
		$tokens  = self::tokens_table();
		dbDelta(
			"CREATE TABLE {$clients} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			client_id VARCHAR(255) NOT NULL DEFAULT '',
			client_name VARCHAR(200) NOT NULL DEFAULT '',
			redirect_uris TEXT NULL,
			kind VARCHAR(10) NOT NULL DEFAULT 'dcr',
			secret_hash CHAR(64) NULL,
			created_at DATETIME NOT NULL,
			last_used DATETIME NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY client_id (client_id(191))
		) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$grants} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			grant_id CHAR(36) NOT NULL DEFAULT '',
			client_id VARCHAR(255) NOT NULL DEFAULT '',
			client_name VARCHAR(200) NOT NULL DEFAULT '',
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			approved_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			scope VARCHAR(100) NOT NULL DEFAULT '',
			resource VARCHAR(255) NOT NULL DEFAULT '',
			redirect_uri TEXT NULL,
			code_hash CHAR(64) NULL,
			code_challenge VARCHAR(128) NOT NULL DEFAULT '',
			code_expires DATETIME NULL,
			expires_at DATETIME NULL,
			created_at DATETIME NOT NULL,
			last_used DATETIME NULL,
			revoked_at DATETIME NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY grant_id (grant_id),
			KEY code_hash (code_hash),
			KEY user_id (user_id)
		) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$tokens} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			token_hash CHAR(64) NOT NULL DEFAULT '',
			grant_id CHAR(36) NOT NULL DEFAULT '',
			type VARCHAR(8) NOT NULL DEFAULT 'access',
			expires_at DATETIME NULL,
			used_at DATETIME NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY grant_id (grant_id)
		) {$charset};"
		);
		update_option( self::DB_OPTION, self::DB_VERSION, true );
	}

	public static function ensure_tables() {
		if ( self::DB_VERSION !== get_option( self::DB_OPTION ) ) {
			self::create_tables();
		}
	}

	/* --------------------------------------------------------------- clients */

	/**
	 * Register an app (RFC 7591) or cache a Client ID Metadata Document.
	 *
	 * @return array Client row.
	 */
	public static function save_client( string $client_id, string $name, array $redirect_uris, string $kind = 'dcr', string $secret = '' ) {
		global $wpdb;
		$table = self::clients_table();
		$now   = current_time( 'mysql', true );
		$row   = array(
			'client_id'     => $client_id,
			'client_name'   => mb_substr( $name, 0, 200 ),
			'redirect_uris' => wp_json_encode( array_values( $redirect_uris ) ),
			'kind'          => $kind,
		);
		if ( '' !== $secret ) {
			// Confidential client (client_secret_basic / client_secret_post): only the hash is kept.
			$row['secret_hash'] = self::hash( $secret );
		}
		if ( self::client( $client_id ) ) {
			$wpdb->update( $table, $row, array( 'client_id' => $client_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			self::prune_clients();
			$wpdb->insert( $table, $row + array( 'created_at' => $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return self::client( $client_id );
	}

	/** @return array|null Client with redirect_uris decoded. */
	public static function client( string $client_id ) {
		global $wpdb;
		$table = self::clients_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE client_id = %s", $client_id ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		$row['redirect_uris'] = (array) json_decode( (string) $row['redirect_uris'], true );
		return $row;
	}

	/**
	 * Authenticate a client at the token endpoint. Public clients (no secret on
	 * file) pass with their client_id alone; confidential ones must present the
	 * secret they were issued, by HTTP Basic or in the body.
	 */
	public static function client_authenticates( string $client_id, string $secret ) {
		$client = self::client( $client_id );
		if ( ! $client ) {
			return false;
		}
		if ( empty( $client['secret_hash'] ) ) {
			return true;
		}
		return '' !== $secret && hash_equals( (string) $client['secret_hash'], self::hash( $secret ) );
	}

	/** Keep the registration table bounded: drop the oldest never-approved apps first. */
	private static function prune_clients() {
		global $wpdb;
		$table = self::clients_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		if ( $count < self::MAX_CLIENTS ) {
			return;
		}
		$grants = self::grants_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE c FROM {$table} c LEFT JOIN {$grants} g ON g.client_id = c.client_id WHERE g.id IS NULL ORDER BY c.id LIMIT 50" );
	}

	/* ---------------------------------------------------------------- grants */

	/**
	 * Create a grant from an approval and return its one-time authorization code.
	 *
	 * @param array $a {client_id, client_name, user_id, approved_by, scope, resource, redirect_uri, code_challenge, lifetime}.
	 * @return array{grant_id: string, code: string}
	 */
	public static function create_grant( array $a ) {
		global $wpdb;
		$code     = self::random();
		$grant_id = wp_generate_uuid4();
		$now      = time();
		$lifetime = in_array( (int) $a['lifetime'], self::LIFETIMES, true ) ? (int) $a['lifetime'] : 86400;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::grants_table(),
			array(
				'grant_id'       => $grant_id,
				'client_id'      => (string) $a['client_id'],
				'client_name'    => mb_substr( (string) $a['client_name'], 0, 200 ),
				'user_id'        => (int) $a['user_id'],
				'approved_by'    => (int) $a['approved_by'],
				'scope'          => (string) $a['scope'],
				'resource'       => mb_substr( (string) $a['resource'], 0, 255 ),
				'redirect_uri'   => (string) $a['redirect_uri'],
				'code_hash'      => self::hash( $code ),
				'code_challenge' => (string) $a['code_challenge'],
				'code_expires'   => gmdate( 'Y-m-d H:i:s', $now + self::CODE_TTL ),
				'expires_at'     => $lifetime ? gmdate( 'Y-m-d H:i:s', $now + $lifetime ) : null,
				'created_at'     => gmdate( 'Y-m-d H:i:s', $now ),
			)
		);
		return array(
			'grant_id' => $grant_id,
			'code'     => $code,
		);
	}

	/**
	 * An API token for apps that cannot open a browser (OpenAI API, n8n, scripts):
	 * a grant approved directly in wp-admin with one long-lived Bearer token that
	 * ends with the grant. Shown once; only its hash is stored.
	 *
	 * @return array{grant_id: string, token: string}|WP_Error
	 */
	public static function create_api_token( string $name, int $user_id, int $approved_by, string $level, int $lifetime ) {
		global $wpdb;
		$lifetime = in_array( $lifetime, self::LIFETIMES, true ) ? $lifetime : 2592000;
		$grant_id = wp_generate_uuid4();
		$now      = time();
		$expires  = $lifetime ? gmdate( 'Y-m-d H:i:s', $now + $lifetime ) : null;
		$token    = self::TOKEN_PREFIX . self::random();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$saved = $wpdb->insert(
			self::grants_table(),
			array(
				'grant_id'    => $grant_id,
				'client_id'   => self::API_CLIENT,
				'client_name' => mb_substr( $name, 0, 200 ),
				'user_id'     => $user_id,
				'approved_by' => $approved_by,
				'scope'       => self::scope_for( $level ),
				'expires_at'  => $expires,
				'created_at'  => gmdate( 'Y-m-d H:i:s', $now ),
			)
		);
		$saved = $saved && $wpdb->insert(
			self::tokens_table(),
			array(
				'token_hash' => self::hash( $token ),
				'grant_id'   => $grant_id,
				'type'       => 'pat',
				'expires_at' => $expires,
				'created_at' => gmdate( 'Y-m-d H:i:s', $now ),
			)
		);
		// phpcs:enable
		if ( ! $saved ) {
			self::revoke( $grant_id );
			return new WP_Error( 'digispot_token_not_saved', __( 'The site could not save the token, so it was not created. Try again; if it keeps failing, the database may be full or read-only.', 'digispot-ai' ), array( 'status' => 500 ) );
		}
		return array(
			'grant_id' => $grant_id,
			'token'    => $token,
		);
	}

	/**
	 * Exchange a code (single use, PKCE S256) for tokens.
	 *
	 * @return array|WP_Error Token response, or WP_Error with an OAuth error code.
	 */
	public static function redeem_code( string $code, string $client_id, string $redirect_uri, string $verifier ) {
		global $wpdb;
		$table = self::grants_table();
		$hash  = self::hash( $code );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$g = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE code_hash = %s", $hash ), ARRAY_A );
		if ( ! $g ) {
			return self::oauth_error( 'invalid_grant', 'The authorization code is unknown or was already used.' );
		}
		// Single use: clear the code before anything else can fail.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$cleared = $wpdb->update( $table, array( 'code_hash' => null ), array( 'id' => $g['id'], 'code_hash' => $hash ) );
		if ( 1 !== (int) $cleared ) {
			return self::oauth_error( 'invalid_grant', 'The authorization code was already used.' );
		}
		if ( strtotime( $g['code_expires'] . ' UTC' ) < time() ) {
			self::revoke( $g['grant_id'] );
			return self::oauth_error( 'invalid_grant', 'The authorization code expired.' );
		}
		if ( ! hash_equals( (string) $g['client_id'], $client_id ) || ! hash_equals( (string) $g['redirect_uri'], $redirect_uri ) ) {
			self::revoke( $g['grant_id'] );
			return self::oauth_error( 'invalid_grant', 'The code was issued to another app or redirect URI.' );
		}
		if ( '' === $verifier || ! hash_equals( (string) $g['code_challenge'], self::pkce_challenge( $verifier ) ) ) {
			self::revoke( $g['grant_id'] );
			return self::oauth_error( 'invalid_grant', 'PKCE verification failed.' );
		}
		return self::issue_tokens( $g );
	}

	/**
	 * Rotate a refresh token. A token rotated less than REFRESH_GRACE seconds ago
	 * still works (sessions refreshing at the same time); one rotated earlier
	 * revokes the grant, because someone else holds a copy.
	 *
	 * @return array|WP_Error
	 */
	public static function refresh( string $refresh, string $client_id ) {
		global $wpdb;
		$tokens = self::tokens_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$t = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tokens} WHERE token_hash = %s AND type = 'refresh'", self::hash( $refresh ) ), ARRAY_A );
		$g = $t ? self::grant( (string) $t['grant_id'] ) : null;
		if ( ! $t || ! $g ) {
			return self::oauth_error( 'invalid_grant', 'The refresh token is unknown, expired or was already used.' );
		}
		if ( ! hash_equals( (string) $g['client_id'], $client_id ) ) {
			return self::oauth_error( 'invalid_grant', 'The refresh token belongs to another app.' );
		}
		if ( ! self::grant_live( $g ) ) {
			return self::oauth_error( 'invalid_grant', 'This sign-in was revoked or has expired. Connect again.' );
		}
		if ( ! empty( $t['used_at'] ) ) {
			if ( strtotime( $t['used_at'] . ' UTC' ) < time() - self::REFRESH_GRACE ) {
				self::revoke( (string) $g['grant_id'] );
				return self::oauth_error( 'invalid_grant', 'This refresh token was already used, so the sign-in was ended for safety. Connect again.' );
			}
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( $tokens, array( 'used_at' => current_time( 'mysql', true ) ), array( 'id' => (int) $t['id'] ) );
		}
		return self::issue_tokens( $g );
	}

	/**
	 * Resolve an access token to its live grant.
	 *
	 * @return array|null Grant row.
	 */
	public static function grant_for_access_token( string $token ) {
		global $wpdb;
		if ( '' === $token ) {
			return null;
		}
		$tokens = self::tokens_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$t = $wpdb->get_row( $wpdb->prepare( "SELECT grant_id, expires_at FROM {$tokens} WHERE token_hash = %s AND type IN ('access', 'pat')", self::hash( $token ) ), ARRAY_A );
		// API tokens may have no end (NULL); sign-in access tokens always do.
		if ( ! $t || ( null !== $t['expires_at'] && strtotime( (string) $t['expires_at'] . ' UTC' ) < time() ) ) {
			return null;
		}
		$g = self::grant( (string) $t['grant_id'] );
		return $g && self::grant_live( $g ) ? $g : null;
	}

	/** Note that a grant was used (at most once a minute). */
	public static function touch( array $g ) {
		global $wpdb;
		if ( ! empty( $g['last_used'] ) && strtotime( $g['last_used'] . ' UTC' ) > time() - 60 ) {
			return;
		}
		$wpdb->update( self::grants_table(), array( 'last_used' => current_time( 'mysql', true ) ), array( 'id' => (int) $g['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** @return array|null Grant row by id. */
	public static function grant( string $grant_id ) {
		global $wpdb;
		if ( 36 !== strlen( $grant_id ) ) {
			return null;
		}
		$table = self::grants_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$g = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE grant_id = %s", strtolower( $grant_id ) ), ARRAY_A );
		return $g ?: null;
	}

	/** Revoke a grant: all its tokens stop working at once. */
	public static function revoke( string $grant_id ) {
		global $wpdb;
		$grant_id = strtolower( $grant_id );
		$wpdb->delete( self::tokens_table(), array( 'grant_id' => $grant_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::grants_table(),
			array(
				'revoked_at' => current_time( 'mysql', true ),
				'code_hash'  => null,
			),
			array( 'grant_id' => $grant_id )
		);
	}

	/** Revoke by presenting a token (RFC 7009): access or refresh. */
	public static function revoke_token( string $token ) {
		global $wpdb;
		$tokens = self::tokens_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT grant_id FROM {$tokens} WHERE token_hash = %s", self::hash( $token ) ) );
		if ( $id ) {
			self::revoke( (string) $id );
		}
	}

	/**
	 * Approved apps that are still live and have signed in, newest first.
	 *
	 * @return array<int, array>
	 */
	public static function live_grants() {
		global $wpdb;
		$table = self::grants_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = (array) $wpdb->get_results( "SELECT grant_id, client_id, client_name, user_id, approved_by, scope, expires_at, created_at, last_used FROM {$table} WHERE revoked_at IS NULL AND code_hash IS NULL AND ( last_used IS NOT NULL OR client_id = 'pat' ) ORDER BY id DESC LIMIT 100", ARRAY_A );
		$now  = time();
		return array_values(
			array_filter(
				$rows,
				static function ( $r ) use ( $now ) {
					return empty( $r['expires_at'] ) || strtotime( $r['expires_at'] . ' UTC' ) > $now;
				}
			)
		);
	}

	/**
	 * The agent account an app used last time, so reconnecting does not create
	 * another one. Matched by app name; 0 when none is still an agent account.
	 */
	public static function last_account_for( string $client_name ) {
		global $wpdb;
		$table = self::grants_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$table} WHERE client_name = %s AND ( last_used IS NOT NULL OR client_id = 'pat' ) ORDER BY id DESC LIMIT 5", $client_name ) );
		foreach ( $ids as $id ) {
			if ( get_userdata( (int) $id ) && get_user_meta( (int) $id, 'digispot_agent_account', true ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/* --------------------------------------------------------------- helpers */

	public static function hash( string $value ) {
		return hash( 'sha256', $value );
	}

	/** base64url(sha256(verifier)) — RFC 7636 S256. */
	public static function pkce_challenge( string $verifier ) {
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
	}

	/** Scope string stored for a level (unknown levels read only). */
	public static function scope_for( string $level ) {
		if ( 'write' === $level ) {
			return self::SCOPE_READ . ' ' . self::SCOPE_WRITE;
		}
		return 'suggest' === $level ? self::SCOPE_READ . ' ' . self::SCOPE_SUGGEST : self::SCOPE_READ;
	}

	/** Level of a grant row: read | suggest | write. */
	public static function level( array $g ) {
		$scopes = explode( ' ', (string) ( $g['scope'] ?? '' ) );
		if ( in_array( self::SCOPE_WRITE, $scopes, true ) ) {
			return 'write';
		}
		return in_array( self::SCOPE_SUGGEST, $scopes, true ) ? 'suggest' : 'read';
	}

	/**
	 * Live grants allowed to make changes (scope holds digispot:write).
	 *
	 * @return string[]
	 */
	public static function write_grant_ids() {
		global $wpdb;
		$table = self::grants_table();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT grant_id FROM {$table} WHERE revoked_at IS NULL AND scope LIKE %s", '%' . $wpdb->esc_like( self::SCOPE_WRITE ) . '%' ) ) );
	}

	/** Change what a live grant may do; its tokens follow on the next request. */
	public static function set_level( string $grant_id, string $level ) {
		global $wpdb;
		$g = self::grant( $grant_id );
		if ( ! $g || ! empty( $g['revoked_at'] ) || ! in_array( $level, self::LEVELS, true ) ) {
			return false;
		}
		$wpdb->update( self::grants_table(), array( 'scope' => self::scope_for( $level ) ), array( 'grant_id' => strtolower( $grant_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return true;
	}

	private static function grant_live( array $g ) {
		if ( ! empty( $g['revoked_at'] ) ) {
			return false;
		}
		return empty( $g['expires_at'] ) || strtotime( $g['expires_at'] . ' UTC' ) > time();
	}

	/** A new access + refresh token for a grant. Earlier access tokens keep working until they expire. */
	private static function issue_tokens( array $g ) {
		global $wpdb;
		$access  = self::random();
		$refresh = self::random();
		$now     = time();
		$ttl     = self::ACCESS_TTL;
		if ( ! empty( $g['expires_at'] ) ) {
			$ttl = max( 1, min( $ttl, strtotime( $g['expires_at'] . ' UTC' ) - $now ) );
		}
		$tokens  = self::tokens_table();
		$created = gmdate( 'Y-m-d H:i:s', $now );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$stored = $wpdb->insert(
			$tokens,
			array(
				'token_hash' => self::hash( $access ),
				'grant_id'   => (string) $g['grant_id'],
				'type'       => 'access',
				'expires_at' => gmdate( 'Y-m-d H:i:s', $now + $ttl ),
				'created_at' => $created,
			)
		);
		$stored = $stored && $wpdb->insert(
			$tokens,
			array(
				'token_hash' => self::hash( $refresh ),
				'grant_id'   => (string) $g['grant_id'],
				'type'       => 'refresh',
				'expires_at' => $g['expires_at'] ? $g['expires_at'] : null,
				'created_at' => $created,
			)
		);
		if ( ! $stored ) {
			// Never hand out tokens the site did not save: the app would loop on 401s.
			// phpcs:enable
			return new WP_Error( 'temporarily_unavailable', 'The site could not save the sign-in. Try again in a moment.', array( 'status' => 503 ) );
		}
		$wpdb->update( self::grants_table(), array( 'last_used' => $created ), array( 'id' => (int) $g['id'] ) );
		$wpdb->update( self::clients_table(), array( 'last_used' => $created ), array( 'client_id' => $g['client_id'] ) );
		// phpcs:enable
		self::maybe_prune_tokens();
		return array(
			'access_token'  => $access,
			'token_type'    => 'Bearer',
			'expires_in'    => $ttl,
			'refresh_token' => $refresh,
			'scope'         => (string) $g['scope'],
		);
	}

	/** Now and then: drop expired access tokens and refresh tokens used over a day ago. */
	private static function maybe_prune_tokens() {
		if ( 1 !== wp_rand( 1, 20 ) ) {
			return;
		}
		global $wpdb;
		$tokens = self::tokens_table();
		$now    = gmdate( 'Y-m-d H:i:s' );
		$day    = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$tokens} WHERE (type = 'access' AND expires_at < %s) OR (type = 'refresh' AND used_at IS NOT NULL AND used_at < %s) OR (expires_at IS NOT NULL AND expires_at < %s)", $now, $day, $now ) );
	}

	private static function random() {
		return bin2hex( random_bytes( 32 ) );
	}

	private static function oauth_error( string $code, string $description ) {
		return new WP_Error( $code, $description, array( 'status' => 400 ) );
	}
}
