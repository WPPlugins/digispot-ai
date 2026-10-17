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

	/** @var array{id: string, name: string, write: bool}|null OAuth grant that signed in this request. */
	private static $oauth = null;

	/** Called by the OAuth sign-in when a Bearer token is accepted. */
	public static function set_oauth( string $grant_id, string $name, bool $can_write = true ) {
		self::$oauth = array(
			'id'    => strtolower( $grant_id ),
			'name'  => $name,
			'write' => $can_write,
		);
	}

	/**
	 * Whether this credential may make changes. Application passwords follow the
	 * account's role and the guardrails; an OAuth grant also needs the owner to
	 * have approved "Read and SEO changes".
	 */
	public static function can_write(): bool {
		return null === self::$oauth || self::$oauth['write'];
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
