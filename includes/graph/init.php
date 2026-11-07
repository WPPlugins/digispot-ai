<?php
/**
 * Site Graph (Beta) — bootstrap and self-registered REST.
 *
 * Read-only: no tables, no hooks on content, no cron. The graph is computed
 * on request by Digispot_Graph_Builder and cached in one option (autoload
 * off) keyed by a cheap fingerprint of its inputs, so repeat visits cost one
 * fingerprint query and a read of that option.
 *
 * Routes (namespace digispot-ai/v1, Digispot SEO access):
 *   GET /graph             → node-link graph + clusters + insights
 *   GET /graph?refresh=1   → rebuild regardless of the cache
 *   GET /graph?method=lpa  → compare with label propagation (never cached)
 *   GET /graph/query/{pages|opportunities|links|coverage} → paged agent read contract
 *   (MCP connection readiness lives in includes/mcp/init.php: GET /mcp/status.)
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-graph-builder.php';
require_once __DIR__ . '/class-graph-query.php';

/** Option holding the cached graph payload (autoload off). */
const DIGISPOT_GRAPH_OPTION = 'digispot_graph';

/** Largest cached payload (stored string) kept in the option. */
const DIGISPOT_GRAPH_MAX_BYTES = 900000;

/**
 * Larger payloads go to a short transient instead (up to this size), so
 * repeated agent calls on a big site don't each rebuild. P1 replaces both
 * with the table/file snapshot.
 */
const DIGISPOT_GRAPH_BIG_MAX_BYTES = 4000000;
const DIGISPOT_GRAPH_BIG_TRANSIENT = 'digispot_graph_big';

/**
 * Deterministic graph version: the builder is seeded, so the same inputs
 * give the same graph and the same version (cursors survive a cache miss).
 */
function digispot_graph_version( $fingerprint ) {
	return substr( md5( $fingerprint . Digispot_Graph_Builder::SCHEMA_VERSION ), 0, 12 );
}

/**
 * JSON string from a cached entry: compressed ('z') or plain ('json', and
 * entries written before compression). '' when it cannot be decoded.
 *
 * @param array $entry Cached option value.
 * @return string
 */
function digispot_graph_unpack( array $entry ) {
	if ( isset( $entry['z'] ) ) {
		$raw  = base64_decode( (string) $entry['z'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$json = ( false !== $raw && function_exists( 'gzinflate' ) ) ? @gzinflate( $raw ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return false === $json ? '' : $json;
	}
	return (string) ( $entry['json'] ?? '' );
}

/**
 * The cached graph when its fingerprint still matches the inputs; never builds.
 * Cheap readers (the Overview) use this so a cache miss costs nothing.
 *
 * @param string|null $fingerprint Precomputed fingerprint, or null to compute it.
 * @return array{data: array, version: string, cached: bool}|null
 */
function digispot_graph_cached( $fingerprint = null ) {
	$fingerprint = null === $fingerprint ? Digispot_Graph_Builder::fingerprint() : (string) $fingerprint;
	foreach ( array( get_option( DIGISPOT_GRAPH_OPTION ), get_transient( DIGISPOT_GRAPH_BIG_TRANSIENT ) ) as $cached ) {
		if ( is_array( $cached ) && ( $cached['fingerprint'] ?? '' ) === $fingerprint && ( isset( $cached['z'] ) || isset( $cached['json'] ) ) ) {
			$data = json_decode( digispot_graph_unpack( $cached ), true );
			if ( is_array( $data ) ) {
				return array( 'data' => $data, 'version' => digispot_graph_version( $fingerprint ), 'cached' => true );
			}
		}
	}
	return null;
}

/**
 * The current graph: the cached payload when its fingerprint still matches,
 * otherwise a fresh build (cached again when it fits).
 *
 * `version` follows the inputs (fingerprint + schema), so cursors issued
 * against different inputs are rejected as stale and survive a cache miss.
 *
 * @param bool $refresh Rebuild regardless of the cache.
 * @return array{data: array, version: string, cached: bool}
 */
function digispot_graph_get( $refresh = false ) {
	$fingerprint = Digispot_Graph_Builder::fingerprint();
	$version     = digispot_graph_version( $fingerprint );

	if ( ! $refresh ) {
		$hit = digispot_graph_cached( $fingerprint );
		if ( null !== $hit ) {
			return $hit;
		}
	}

	$data = ( new Digispot_Graph_Builder() )->build();

	// Truncated builds are cached too: the cap is deterministic, and a
	// rebuild on every visit would cost the full budget each time.
	// Compressed; a payload still over the cap is served uncached (P1
	// moves the snapshot to a file/table).
	$json   = (string) wp_json_encode( $data );
	$packed = function_exists( 'gzdeflate' ) ? gzdeflate( $json, 6 ) : false;
	$entry  = false !== $packed
		? array( 'fingerprint' => $fingerprint, 'version' => $version, 'z' => base64_encode( $packed ) ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		: array( 'fingerprint' => $fingerprint, 'version' => $version, 'json' => $json );
	$size = strlen( $entry['z'] ?? $entry['json'] );
	if ( $size <= DIGISPOT_GRAPH_MAX_BYTES ) {
		update_option( DIGISPOT_GRAPH_OPTION, $entry, false );
		delete_transient( DIGISPOT_GRAPH_BIG_TRANSIENT );
	} else {
		// Too big for the option: keep only the marker there, the payload in
		// a 10-minute transient when it fits (P1: table/file snapshot).
		update_option( DIGISPOT_GRAPH_OPTION, array( 'fingerprint' => $fingerprint, 'version' => $version ), false );
		if ( $size <= DIGISPOT_GRAPH_BIG_MAX_BYTES ) {
			set_transient( DIGISPOT_GRAPH_BIG_TRANSIENT, $entry, 10 * MINUTE_IN_SECONDS );
		}
	}
	return array( 'data' => $data, 'version' => $version, 'cached' => false );
}

/**
 * Graph routes follow the same rule as the Content screens it sits beside
 * (anyone with Digispot SEO access), so an SEO Manager sees the map too.
 */
function digispot_graph_permission() {
	return class_exists( 'Digispot_Role_Manager' ) ? Digispot_Role_Manager::rest_can_use_workspace() : current_user_can( 'manage_options' );
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'digispot-ai/v1',
			'/graph',
			array(
				'methods'             => 'GET',
				'permission_callback' => 'digispot_graph_permission',
				'callback'            => 'digispot_graph_callback',
				'args'                => array(
					'refresh' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'method'  => array(
						'type'    => 'string',
						'enum'    => array( 'louvain', 'lpa' ),
						'default' => 'louvain',
					),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/graph/query/(?P<resource>pages|opportunities|links|coverage)',
			array(
				'methods'             => 'GET',
				'permission_callback' => 'digispot_graph_permission',
				'callback'            => 'digispot_graph_query_callback',
				'args'                => Digispot_Graph_Abilities::rest_args(),
			)
		);
	}
);

/**
 * GET /graph.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function digispot_graph_callback( $request ) {
	try {
		if ( 'lpa' === (string) $request->get_param( 'method' ) ) {
			$data           = ( new Digispot_Graph_Builder( 'lpa' ) )->build();
			$data['cached'] = false;
			return rest_ensure_response( $data );
		}
		$graph                  = digispot_graph_get( (bool) $request->get_param( 'refresh' ) );
		$data                   = $graph['data'];
		$data['cached']         = $graph['cached'];
		$data['graph_version']  = $graph['version'];
		return rest_ensure_response( $data );
	} catch ( \Throwable $e ) {
		if ( class_exists( 'Digispot_Logger' ) ) {
			Digispot_Logger::error( 'Site Graph build failed: ' . $e->getMessage() );
		}
		return new WP_Error( 'digispot_graph_failed', __( 'The site graph could not be built. Please try again.', 'digispot-ai' ), array( 'status' => 500 ) );
	}
}

/**
 * GET /graph/query/{resource}: the paged agent read contract over REST
 * (same code path as the abilities).
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function digispot_graph_query_callback( $request ) {
	// Only declared (schema-validated) params reach the query layer.
	$args = array_intersect_key( $request->get_params(), Digispot_Graph_Abilities::rest_args() );
	$result = Digispot_Graph_Query::run( (string) $request['resource'], $args );
	return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
}
