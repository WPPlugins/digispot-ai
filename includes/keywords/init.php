<?php
/**
 * Tracked keywords (free, from the owner's own Search Console data).
 *
 * Routes (namespace digispot-ai/v1):
 *   GET    /keywords/tracked?window=7|28&state=&search=&page=&per_page=&orderby=&fields=&standing=  edit_posts
 *   GET    /keywords/tracked/summary?window=7|28                                          edit_posts
 *   GET    /keywords/overview?window=7|28   standing of every keyword + opportunities + top pages  edit_posts
 *   POST   /keywords/tracked {keywords[], post_id?, source?}                              SEO access
 *   POST   /keywords/tracked/from-focus                                                   SEO access
 *   DELETE /keywords/tracked/{id}                                                         SEO access
 *   GET    /search-ai/summary   counts for the Keywords → Rankings → AI visibility step bar   edit_posts
 *   GET    /keywords/potential/rivals   keywords tracked competitors rank for, not saved yet  edit_posts
 *   GET    /keywords/starter    Auto-suggested state                                         edit_posts
 *   POST   /keywords/starter {force?}   pick the Auto-suggested keywords (free lookups)      SEO access
 *   DELETE /keywords/starter    remove the Auto-suggested keywords nobody acted on           SEO access
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-tracked-keywords.php';
require_once __DIR__ . '/class-keywords-overview.php';
require_once __DIR__ . '/class-keyword-starter.php';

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
						// Only the keywords in one Overview standing (Keywords → Overview links).
						'standing' => array(
							'type'    => 'string',
							'enum'    => array_merge( array( '' ), Digispot_Keywords_Overview::STANDINGS ),
							'default' => '',
						),
						// One lane beside the standings: Rivals rank, you don't · Auto-suggested (1.0.3).
						'lane'     => array(
							'type'    => 'string',
							'enum'    => array( '', 'rivals', 'starter' ),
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
			'/keywords/overview',
			array(
				'methods'             => 'GET',
				'permission_callback' => 'digispot_tracked_can_read',
				'callback'            => 'digispot_keywords_overview_callback',
				'args'                => array( 'window' => $window ),
			)
		);

		register_rest_route(
			'digispot-ai/v1',
			'/search-ai/summary',
			array(
				'methods'             => 'GET',
				'permission_callback' => 'digispot_tracked_can_read',
				'callback'            => 'digispot_search_ai_summary_callback',
			)
		);

		register_rest_route(
			'digispot-ai/v1',
			'/keywords/potential/rivals',
			array(
				'methods'             => 'GET',
				'permission_callback' => 'digispot_tracked_can_read',
				'callback'            => 'digispot_potential_rivals_callback',
			)
		);

		register_rest_route(
			'digispot-ai/v1',
			'/keywords/starter',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => 'digispot_tracked_can_read',
					'callback'            => 'digispot_keyword_starter_state_callback',
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => 'digispot_tracked_can_write',
					'callback'            => 'digispot_keyword_starter_run_callback',
					'args'                => array(
						'force' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => 'DELETE',
					'permission_callback' => 'digispot_tracked_can_write',
					'callback'            => 'digispot_keyword_starter_remove_callback',
				),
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
		$args     = array(
			'state'    => (string) $request->get_param( 'state' ),
			'search'   => (string) $request->get_param( 'search' ),
			'page'     => (int) $request->get_param( 'page' ),
			'per_page' => (int) $request->get_param( 'per_page' ),
			'orderby'  => (string) $request->get_param( 'orderby' ),
		);
		$standing = (string) $request->get_param( 'standing' );
		$lane     = (string) $request->get_param( 'lane' );
		if ( '' !== $standing ) {
			$overview    = Digispot_Keywords_Overview::build( (int) $request->get_param( 'window' ) );
			$args['ids'] = $overview['ids'][ $standing ] ?? array();
		} elseif ( 'starter' === $lane ) {
			$args['ids'] = Digispot_Tracked_Keywords::ids_by_source( Digispot_Keyword_Starter::SOURCE );
		} elseif ( 'rivals' === $lane ) {
			$overview    = Digispot_Keywords_Overview::build( (int) $request->get_param( 'window' ) );
			$args['ids'] = $overview['lane_ids']['rivals'];
		}
		$data = Digispot_Tracked_Keywords::rows( (int) $request->get_param( 'window' ), $args );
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

/** GET /keywords/overview */
function digispot_keywords_overview_callback( WP_REST_Request $request ) {
	try {
		$data = Digispot_Keywords_Overview::build( (int) $request->get_param( 'window' ) );
	} catch ( \Throwable $e ) {
		Digispot_Logger::error( 'Digispot AI: keyword overview failed', array( 'error' => $e->getMessage() ) );
		return new WP_Error( 'digispot_tracked_failed', __( 'Could not load your keyword overview. Try again in a moment.', 'digispot-ai' ), array( 'status' => 500 ) );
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

/**
 * GET /search-ai/summary: the step bar shared by Search & AI → Keywords and the add-on's Rankings
 * and AI visibility screens. Free knows the saved keywords; an add-on adds its own counts.
 */
function digispot_search_ai_summary_callback() {
	$summary = array(
		'keywords'        => Digispot_Tracked_Keywords::ready() ? (int) Digispot_Tracked_Keywords::count() : 0,
		'tracked'         => null,
		'watched'         => null,
		'ai_checked_at'   => null,
		'rankings_locked' => true,
		'ai_locked'       => true,
		// 1.0.3: the add-on is active but its module is switched off in Modules.
		'rankings_off'    => false,
		'ai_off'          => false,
	);
	/**
	 * Filters the Search & AI step bar counts. An add-on that provides rank tracking or AI
	 * answers sets `tracked` / `watched` / `ai_checked_at` and clears the matching `*_locked`.
	 *
	 * @param array $summary keywords, tracked, watched, ai_checked_at, rankings_locked, ai_locked, rankings_off, ai_off.
	 */
	$filtered = apply_filters( 'digispot_search_ai_summary', $summary );
	$out      = is_array( $filtered ) ? array_merge( $summary, array_intersect_key( $filtered, $summary ) ) : $summary;
	// Additive (1.0.3): what Add keywords needs to localise keywords and leave brand searches alone.
	$out['places']      = digispot_keyword_places();
	$out['brand_terms'] = Digispot_Keywords_Overview::brand_terms();
	return rest_ensure_response( $out );
}

/**
 * Places Add keywords can localise for, from Local SEO (one per location: its city, else its
 * state), as in the desktop app: `known` lists every place word a keyword may already name, `page`
 * is the location's own page. Empty when no location is set.
 *
 * @return array<int, array{place:string, country:string, known:string[], page:?string}>
 */
function digispot_keyword_places() {
	global $wpdb;
	$table = $wpdb->prefix . 'digispot_local_seo_data';
	if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
		return array();
	}
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- prefixed plugin table, no input.
	$rows   = $wpdb->get_results( "SELECT city, state_province, country, website_url FROM {$table} ORDER BY id ASC LIMIT 50", ARRAY_A );
	$places = array();
	foreach ( (array) $rows as $r ) {
		$city  = trim( preg_replace( '/\s+/', ' ', wp_specialchars_decode( (string) $r['city'], ENT_QUOTES ) ) );
		$state = trim( preg_replace( '/\s+/', ' ', wp_specialchars_decode( (string) $r['state_province'], ENT_QUOTES ) ) );
		$place = strlen( $city ) >= 3 ? $city : $state;
		if ( strlen( $place ) < 3 ) {
			continue;
		}
		$key = strtolower( $place );
		if ( ! isset( $places[ $key ] ) ) {
			$places[ $key ] = array(
				'place'   => $place,
				'country' => sanitize_text_field( (string) $r['country'] ),
				'known'   => array(),
				'page'    => ! empty( $r['website_url'] ) ? esc_url_raw( (string) $r['website_url'] ) : null,
			);
		} else {
			// Two locations in one city share the place; neither page is the city's.
			$places[ $key ]['page'] = null;
		}
		foreach ( array( $city, $state ) as $t ) {
			if ( strlen( $t ) >= 3 && ! in_array( $t, $places[ $key ]['known'], true ) ) {
				$places[ $key ]['known'][] = $t;
			}
		}
	}
	return array_values( $places );
}

/** GET /keywords/potential/rivals: keywords tracked competitors rank for that are not saved yet. */
function digispot_potential_rivals_callback() {
	$gaps = Digispot_Keywords_Overview::rival_gaps();
	if ( null === $gaps ) {
		return rest_ensure_response( array( 'provided' => false, 'rows' => array(), 'total' => 0 ) );
	}
	$saved = array();
	foreach ( Digispot_Tracked_Keywords::keywords() as $k ) {
		$saved[ $k['keyword'] ] = true;
	}
	$brands = Digispot_Keywords_Overview::brand_terms();
	$rows   = array();
	foreach ( $gaps as $kw => $g ) {
		if ( isset( $saved[ $kw ] ) || Digispot_Keywords_Overview::is_brand( $kw, $brands ) ) {
			continue;
		}
		$rows[] = $g;
	}
	usort(
		$rows,
		static function ( $a, $b ) {
			return array( (int) $b['volume'], $a['position'], $a['keyword'] ) <=> array( (int) $a['volume'], $b['position'], $b['keyword'] );
		}
	);
	return rest_ensure_response(
		array(
			'provided' => true,
			'rows'     => $rows,
			'total'    => count( $rows ),
		)
	);
}

/** GET /keywords/starter */
function digispot_keyword_starter_state_callback() {
	return rest_ensure_response( Digispot_Keyword_Starter::state() );
}

/** POST /keywords/starter */
function digispot_keyword_starter_run_callback( WP_REST_Request $request ) {
	try {
		$out = Digispot_Keyword_Starter::run( (bool) $request->get_param( 'force' ) );
	} catch ( \Throwable $e ) {
		Digispot_Logger::error( 'Digispot AI: auto-suggested keywords failed', array( 'error' => $e->getMessage() ) );
		return new WP_Error( 'digispot_starter_failed', __( 'Keyword ideas could not be picked right now. Try again later.', 'digispot-ai' ), array( 'status' => 500 ) );
	}
	return rest_ensure_response( $out + Digispot_Keyword_Starter::state() );
}

/** DELETE /keywords/starter */
function digispot_keyword_starter_remove_callback() {
	try {
		$out = Digispot_Keyword_Starter::remove_all();
	} catch ( \Throwable $e ) {
		Digispot_Logger::error( 'Digispot AI: removing auto-suggested keywords failed', array( 'error' => $e->getMessage() ) );
		return new WP_Error( 'digispot_starter_failed', __( 'The keyword ideas could not be removed. Nothing was changed.', 'digispot-ai' ), array( 'status' => 500 ) );
	}
	return rest_ensure_response( $out );
}
