<?php
/**
 * Overview (core, not module-gated): GET /overview, POST /overview/dismiss,
 * the daily snapshot cron and cache invalidation.
 *
 * The built payload is cached for 15 minutes. Dismissals and connection
 * flags are applied after the cache read so they are always current.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/overview
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-overview-store.php';
require_once __DIR__ . '/class-overview-data.php';
require_once __DIR__ . '/class-overview-summary.php';

define( 'DIGISPOT_OVERVIEW_CACHE', 'digispot_overview_cache' );
define( 'DIGISPOT_OVERVIEW_CRON', 'digispot_overview_snapshot' );

/** Schema + schedule on admin and cron requests only; the REST route ensures its own schema. */
function digispot_overview_boot() {
	if ( ! is_admin() && ! wp_doing_cron() ) {
		return;
	}
	Digispot_Overview_Store::ensure_schema();
	if ( ! wp_next_scheduled( DIGISPOT_OVERVIEW_CRON ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', DIGISPOT_OVERVIEW_CRON );
	}
}
add_action( 'init', 'digispot_overview_boot', 6 );

/** Daily snapshot: one row for today, then retention. Never fatal. */
function digispot_overview_cron_snapshot() {
	try {
		Digispot_Overview_Store::ensure_schema();
		Digispot_Overview_Store::write_snapshot( ( new Digispot_Overview_Data() )->snapshot_values() );
		Digispot_Overview_Store::prune();
	} catch ( \Throwable $e ) {
		Digispot_Logger::error( 'Overview snapshot failed', array( 'error' => $e->getMessage() ) );
	}
}
add_action( DIGISPOT_OVERVIEW_CRON, 'digispot_overview_cron_snapshot' );

/** Drop the cached payload (new audit results, a new site check, a Search Console sync). */
function digispot_overview_flush_cache() {
	delete_transient( DIGISPOT_OVERVIEW_CACHE );
}
add_action( 'digispot_seo_analysis_complete', 'digispot_overview_flush_cache', 10, 0 );
add_action( 'digispot_site_audit_complete', 'digispot_overview_flush_cache', 10, 0 );
add_action( 'digispot_migration_finished', 'digispot_overview_flush_cache', 10, 0 );

/**
 * The payload as the page receives it.
 *
 * @param bool $refresh Rebuild instead of reading the cache.
 * @return array
 */
function digispot_overview_payload( $refresh = false ) {
	Digispot_Overview_Store::ensure_schema();
	if ( $refresh ) {
		delete_transient( DIGISPOT_OVERVIEW_CACHE );
	}
	$o = get_transient( DIGISPOT_OVERVIEW_CACHE );
	// A payload cached before the WordPress-data cells existed is rebuilt once.
	$cached = is_array( $o ) && array_key_exists( 'site_data', $o );
	if ( ! $cached ) {
		$o = ( new Digispot_Overview_Data() )->build();
		unset( $o['_ctx'] );
		set_transient( DIGISPOT_OVERVIEW_CACHE, $o, 15 * MINUTE_IN_SECONDS );
	}
	$o['cached'] = $cached;

	// Trends fill even when WP-Cron never runs: the first view of the day writes the row.
	if ( ! Digispot_Overview_Store::has_today() ) {
		Digispot_Overview_Store::write_snapshot( Digispot_Overview_Data::snapshot_from( $o ) );
		$o['trends']['snapshots'] = Digispot_Overview_Data::snapshot_series();
	}

	$o['connections']      = Digispot_Overview_Data::connections();
	$o['summary']['items'] = Digispot_Overview_Summary::select( (array) $o['summary']['items'], Digispot_Overview_Store::dismissed() );
	return digispot_overview_for_viewer( $o );
}

/**
 * The cache is shared by every viewer; this trims it to what the current user can open, mirroring
 * the menu: settings-level cells (crawl log, technical, appearance) and links into settings-level
 * screens need the settings tier, the import line needs an administrator.
 */
function digispot_overview_for_viewer( array $o ) {
	$access = class_exists( 'Digispot_Role_Manager' ) ? Digispot_Role_Manager::access_summary() : array( 'settings' => current_user_can( 'manage_options' ), 'admin' => current_user_can( 'manage_options' ) );
	if ( empty( $access['admin'] ) && isset( $o['site_data'] ) ) {
		$o['site_data']['migration'] = null;
	}
	// Links into screens this user cannot open are dropped: Settings and AI Agent need an
	// administrator; SEO Audit › Links, Search Appearance, Technical SEO and Crawl Log need settings.
	if ( ! empty( $access['settings'] ) ) {
		if ( ! empty( $access['admin'] ) ) {
			return $o;
		}
		$blocked = '#^/(settings|ai-agent)(/|\?|$)#';
	} else {
		if ( isset( $o['site_data'] ) ) {
			foreach ( Digispot_Overview_Data::SETTINGS_CELLS as $k ) {
				$o['site_data'][ $k ] = null;
			}
		}
		$blocked = '#^/(seo-audit/links|appearance|technical|crawl-log|settings|ai-agent)(/|\?|$)#';
	}
	$strip = static function ( array $items ) use ( $blocked ) {
		foreach ( $items as $i => $item ) {
			if ( isset( $item['href'] ) && is_string( $item['href'] ) && preg_match( $blocked, $item['href'] ) ) {
				$items[ $i ]['href'] = null;
			}
		}
		return $items;
	};
	$o['do_next']          = $strip( (array) ( $o['do_next'] ?? array() ) );
	$o['summary']['items'] = $strip( (array) ( $o['summary']['items'] ?? array() ) );
	return $o;
}

function digispot_overview_rest_get( WP_REST_Request $request ) {
	try {
		return rest_ensure_response( digispot_overview_payload( (bool) $request->get_param( 'refresh' ) ) );
	} catch ( \Throwable $e ) {
		Digispot_Logger::error( 'Overview build failed', array( 'error' => $e->getMessage() ) );
		return new WP_Error( 'digispot_overview_failed', __( 'The Overview could not be loaded. Try again in a moment.', 'digispot-ai' ), array( 'status' => 500 ) );
	}
}

function digispot_overview_rest_dismiss( WP_REST_Request $request ) {
	$id    = sanitize_key( (string) $request->get_param( 'id' ) );
	$known = in_array( $id, Digispot_Overview_Summary::RULE_IDS, true );
	if ( ! $known && '' !== $id ) {
		$o = get_transient( DIGISPOT_OVERVIEW_CACHE );
		if ( ! is_array( $o ) ) {
			try {
				digispot_overview_payload( false );
			} catch ( \Throwable $e ) {
				Digispot_Logger::error( 'Overview build failed', array( 'error' => $e->getMessage() ) );
			}
			$o = get_transient( DIGISPOT_OVERVIEW_CACHE );
		}
		foreach ( (array) ( $o['summary']['items'] ?? array() ) as $item ) {
			if ( ( $item['id'] ?? '' ) === $id ) {
				$known = true;
				break;
			}
		}
	}
	if ( ! $known ) {
		return new WP_Error( 'digispot_overview_unknown_item', __( 'That summary item no longer exists.', 'digispot-ai' ), array( 'status' => 400 ) );
	}
	return rest_ensure_response(
		array(
			'ok'        => true,
			'dismissed' => Digispot_Overview_Store::dismiss( $id ),
		)
	);
}

add_action(
	'rest_api_init',
	static function () {
		$can = array( 'Digispot_Role_Manager', 'rest_can_use_workspace' );
		register_rest_route(
			'digispot-ai/v1',
			'/overview',
			array(
				'methods'             => 'GET',
				'permission_callback' => $can,
				'callback'            => 'digispot_overview_rest_get',
				'args'                => array(
					'refresh' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/overview/dismiss',
			array(
				'methods'             => 'POST',
				'permission_callback' => $can,
				'callback'            => 'digispot_overview_rest_dismiss',
				'args'                => array(
					'id' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
	}
);
