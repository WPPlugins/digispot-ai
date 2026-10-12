<?php
/**
 * Tracked keywords (free, from the owner's own Search Console data).
 *
 * Routes (namespace digispot-ai/v1):
 *   GET    /keywords/tracked?window=7|28&state=&search=&page=&per_page=&orderby=&fields=  edit_posts
 *   GET    /keywords/tracked/summary?window=7|28                                          edit_posts
 *   POST   /keywords/tracked {keywords[], post_id?, source?}                              SEO access
 *   POST   /keywords/tracked/from-focus                                                   SEO access
 *   DELETE /keywords/tracked/{id}                                                         SEO access
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-tracked-keywords.php';

// Refresh the tracked keywords' history after every query-level Search Console sync.
add_action( 'digispot_gsc_query_daily_synced', array( 'Digispot_Tracked_Keywords', 'on_query_sync' ), 10, 2 );

/** Reads: anyone who writes content. */
function digispot_tracked_can_read() {
	return current_user_can( 'edit_posts' );
}

/** Writes: SEO access (admins, and editors unless an admin restricted SEO tools). */
function digispot_tracked_can_write() {
	return class_exists( 'Digispot_Role_Manager' ) ? Digispot_Role_Manager::rest_can_use_workspace() : current_user_can( 'manage_options' );
}

/** Connection + data-freshness state every Tracked response carries. */
function digispot_tracked_context() {
	$connected = function_exists( 'digispot_google_services_is_gsc_connected' ) && digispot_google_services_is_gsc_connected();
	return array(
		'available'     => Digispot_Tracked_Keywords::ready(),
		'gsc_connected' => (bool) $connected,
		'cap'           => Digispot_Tracked_Keywords::CAP,
		// Readers without SEO access (restricted editors) see no Track / Add / Remove controls.
		'can_edit'      => (bool) digispot_tracked_can_write(),
	);
}

add_action(
	'rest_api_init',
	function () {
		$window = array(
			'type'    => 'integer',
			'enum'    => array( 7, 28 ),
			'default' => 28,
		);

		register_rest_route(
			'digispot-ai/v1',
			'/keywords/tracked',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => 'digispot_tracked_can_read',
					'callback'            => 'digispot_tracked_list_callback',
					'args'                => array(
						'window'   => $window,
						'state'    => array(
							'type'    => 'string',
							'enum'    => array_merge( array( '' ), Digispot_Tracked_Keywords::STATES ),
							'default' => '',
						),
						'search'   => array(
							'type'    => 'string',
							'default' => '',
						),
						'page'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 50,
						),
						'orderby'  => array(
							'type'    => 'string',
							'enum'    => array( 'position', 'clicks', 'impressions', 'change', 'keyword' ),
							'default' => 'position',
						),
						'fields'   => array(
							'type'    => 'string',
							'enum'    => array( '', 'keyword' ),
							'default' => '',
						),
					),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => 'digispot_tracked_can_write',
					'callback'            => 'digispot_tracked_add_callback',
					'args'                => array(
						'keywords' => array(
							'type'     => 'array',
							'items'    => array( 'type' => 'string' ),
							'required' => true,
							'maxItems' => Digispot_Tracked_Keywords::CAP,
						),
						'post_id'  => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
						'source'   => array(
							'type'    => 'string',
							'enum'    => Digispot_Tracked_Keywords::SOURCES,
							'default' => 'manual',
						),
					),
				),
			)
		);

		register_rest_route(
			'digispot-ai/v1',
			'/keywords/tracked/summary',
			array(
				'methods'             => 'GET',
				'permission_callback' => 'digispot_tracked_can_read',
				'callback'            => 'digispot_tracked_summary_callback',
				'args'                => array( 'window' => $window ),
			)
		);

		register_rest_route(
			'digispot-ai/v1',
			'/keywords/tracked/from-focus',
			array(
				'methods'             => 'POST',
				'permission_callback' => 'digispot_tracked_can_write',
				'callback'            => 'digispot_tracked_from_focus_callback',
			)
		);

		register_rest_route(
			'digispot-ai/v1',
			'/keywords/tracked/(?P<id>\d+)',
			array(
				'methods'             => 'DELETE',
				'permission_callback' => 'digispot_tracked_can_write',
				'callback'            => 'digispot_tracked_delete_callback',
			)
		);
	}
);

/** GET /keywords/tracked */
function digispot_tracked_list_callback( WP_REST_Request $request ) {
	$context = digispot_tracked_context();
	if ( 'keyword' === $request->get_param( 'fields' ) ) {
		return rest_ensure_response( $context + array( 'items' => Digispot_Tracked_Keywords::keywords() ) );
	}
	try {
		$data = Digispot_Tracked_Keywords::rows(
			(int) $request->get_param( 'window' ),
			array(
				'state'    => (string) $request->get_param( 'state' ),
				'search'   => (string) $request->get_param( 'search' ),
				'page'     => (int) $request->get_param( 'page' ),
				'per_page' => (int) $request->get_param( 'per_page' ),
				'orderby'  => (string) $request->get_param( 'orderby' ),
			)
		);
	} catch ( \Throwable $e ) {
		Digispot_Logger::error( 'Digispot AI: tracked keyword list failed', array( 'error' => $e->getMessage() ) );
		return new WP_Error( 'digispot_tracked_failed', __( 'Could not load your tracked keywords. Try again in a moment.', 'digispot-ai' ), array( 'status' => 500 ) );
	}
	return rest_ensure_response( $context + $data + array( 'window' => (int) $request->get_param( 'window' ) ) );
}

/** GET /keywords/tracked/summary */
function digispot_tracked_summary_callback( WP_REST_Request $request ) {
	try {
		$data = Digispot_Tracked_Keywords::summary( (int) $request->get_param( 'window' ) );
	} catch ( \Throwable $e ) {
		Digispot_Logger::error( 'Digispot AI: tracked keyword summary failed', array( 'error' => $e->getMessage() ) );
		return new WP_Error( 'digispot_tracked_failed', __( 'Could not load your tracked keywords. Try again in a moment.', 'digispot-ai' ), array( 'status' => 500 ) );
	}
	return rest_ensure_response( digispot_tracked_context() + $data );
}

/** Shape an add() result for the SPA. */
function digispot_tracked_add_response( $result ) {
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	return rest_ensure_response(
		array(
			'added'    => count( $result['added'] ),
			'existing' => count( $result['existing'] ),
			'invalid'  => (int) $result['invalid'],
			'over_cap' => (int) $result['over_cap'],
			'tracked'  => Digispot_Tracked_Keywords::count(),
			'cap'      => Digispot_Tracked_Keywords::CAP,
		)
	);
}

/** POST /keywords/tracked */
function digispot_tracked_add_callback( WP_REST_Request $request ) {
	$keywords = (array) $request->get_param( 'keywords' );
	if ( empty( $keywords ) ) {
		return new WP_Error( 'digispot_tracked_empty', __( 'Add at least one keyword.', 'digispot-ai' ), array( 'status' => 400 ) );
	}
	return digispot_tracked_add_response(
		Digispot_Tracked_Keywords::add( $keywords, (string) $request->get_param( 'source' ), (int) $request->get_param( 'post_id' ) )
	);
}

/** POST /keywords/tracked/from-focus */
function digispot_tracked_from_focus_callback() {
	return digispot_tracked_add_response( Digispot_Tracked_Keywords::add_focus_keywords() );
}

/** DELETE /keywords/tracked/{id} */
function digispot_tracked_delete_callback( WP_REST_Request $request ) {
	if ( ! Digispot_Tracked_Keywords::remove( (int) $request['id'] ) ) {
		return new WP_Error( 'digispot_tracked_not_found', __( 'That keyword is not tracked.', 'digispot-ai' ), array( 'status' => 404 ) );
	}
	return rest_ensure_response( array( 'deleted' => true ) );
}
