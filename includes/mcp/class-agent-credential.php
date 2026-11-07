<?php
/**
 * Which agent credential signed in this request: an application password or an
 * OAuth grant. Every place that asks "is this an agent, and which one?" reads it
 * here, so the guardrails, activity log, change log and owner-only routes treat
 * both kinds the same.
 *
 * Both kinds are identified by a 36-character UUID (application-password uuid or
 * OAuth grant uuid), which is what the activity log's app_uuid column, the pause
 * route and the guard's agent key already store.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Agent_Credential {

	const APP_PASSWORD = 'app_password';
	const OAUTH        = 'oauth';

	/** @var array{id: string, name: string, level: string}|null OAuth grant that signed in this request. */
	private static $oauth = null;

	/** Called by the OAuth sign-in when a Bearer token is accepted. */
	/**
	 * Called by the OAuth sign-in when a Bearer token is accepted.
	 *
	 * @param string $level read | suggest | write (Digispot_Mcp_OAuth_Store::level()).
	 */
	public static function set_oauth( string $grant_id, string $name, string $level = 'write' ) {
		self::$oauth = array(
			'id'    => strtolower( $grant_id ),
			'name'  => $name,
			'level' => in_array( $level, array( 'read', 'suggest', 'write' ), true ) ? $level : 'read',
		);
	}

	/**
	 * Whether this credential may call the change tools. Both kinds need the owner to
	 * have allowed "Suggest changes" or "Make SEO changes": an OAuth grant in its scope,
	 * an application password on the Connections list (default: make changes).
	 */
	public static function can_write(): bool {
		return 'read' !== self::level();
	}

	/** The owner allowed this credential to suggest only: every change it asks for waits for approval. */
	public static function suggest_only(): bool {
		return 'suggest' === self::level();
	}

	/**
	 * read | suggest | write. An OAuth grant carries its own; an application
	 * password has its own or the default level; anything else (wp-admin, the
	 * owner's WP-CLI / STDIO or signed-in MCP session) is write here: those
	 * sessions keep every tool, and Digispot_Agent_Guard::needs_approval() applies
	 * the default level to their changes.
	 */
	private static function level(): string {
		if ( null !== self::$oauth ) {
			return self::$oauth['level'];
		}
		$uuid = self::app_password_uuid();
		return '' !== $uuid && class_exists( 'Digispot_Agent_Guard' ) ? Digispot_Agent_Guard::level_for( $uuid ) : 'write';
	}

	/** Forget the OAuth credential (tests, and the end of a nested run). */
	public static function clear() {
		self::$oauth = null;
	}

	/** '' when the request was not signed in by an agent credential. */
	public static function kind(): string {
		if ( null !== self::$oauth ) {
			return self::OAUTH;
		}
		return '' !== self::app_password_uuid() ? self::APP_PASSWORD : '';
	}

	/** Credential uuid (lowercase), or '' when none. */
	public static function id(): string {
		if ( null !== self::$oauth ) {
			return self::$oauth['id'];
		}
		return strtolower( self::app_password_uuid() );
	}

	/** True when an application password or OAuth grant signed in this request. */
	public static function is_set(): bool {
		return '' !== self::id();
	}

	/** Name the owner gave the credential (application password name, or the OAuth app name). */
	public static function name(): string {
		if ( null !== self::$oauth ) {
			return self::$oauth['name'];
		}
		$uuid = self::app_password_uuid();
		return '' === $uuid ? '' : (string) ( self::describe( get_current_user_id(), $uuid )['name'] ?? '' );
	}

	/**
	 * A stored credential id: its kind and name, or null when it no longer exists
	 * (revoked application password or grant).
	 *
	 * @return array{kind: string, name: string}|null
	 */
	public static function describe( int $user_id, string $id ) {
		if ( '' === $id ) {
			return null;
		}
		if ( class_exists( 'Digispot_Mcp_OAuth_Store' ) ) {
			$grant = Digispot_Mcp_OAuth_Store::grant( $id );
			if ( $grant && (int) $grant['user_id'] === $user_id ) {
				return empty( $grant['revoked_at'] ) ? array( 'kind' => self::OAUTH, 'name' => (string) $grant['client_name'] ) : null;
			}
		}
		if ( $user_id && class_exists( 'WP_Application_Passwords' ) ) {
			$item = WP_Application_Passwords::get_user_application_password( $user_id, $id );
			if ( is_array( $item ) ) {
				return array( 'kind' => self::APP_PASSWORD, 'name' => (string) $item['name'] );
			}
		}
		return null;
	}

	private static function app_password_uuid(): string {
		return function_exists( 'rest_get_authenticated_app_password' ) ? (string) rest_get_authenticated_app_password() : '';
	}
}
