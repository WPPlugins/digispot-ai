<?php
/**
 * Internal links: suggestions (always available) and auto-link rules
 * (module `auto_links`, default off).
 *
 * Routes (namespace digispot-ai/v1):
 *   GET    /links/suggestions/{post_id}?direction=outbound|inbound  edit_post
 *   POST   /links/suggestions/apply   {source_id, target_id, anchor, sentence}  edit_post on source
 *   POST   /links/suggestions/dismiss {source_id, target_id}                    edit_post on source
 *   GET    /links/rules                manage_options
 *   GET    /links/targets?search=      manage_options (page picker for rules)
 *   POST   /links/rules                manage_options, module on
 *   PUT    /links/rules/{id}           manage_options, module on
 *   DELETE /links/rules/{id}           manage_options
 *   /links/health…                     broken links (link-health-rest.php)
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-link-text.php';
require_once __DIR__ . '/class-link-suggester.php';
require_once __DIR__ . '/class-auto-linker.php';
require_once __DIR__ . '/class-link-health.php';
require_once __DIR__ . '/link-health-rest.php';

/*
 * Module switches: Broken links re-reads every page when switched back on
 * (pages edited while it was off were never indexed); Auto links changes
 * every page's output, so page caches are cleared.
 */
add_action(
	'digispot_module_toggled',
	static function ( $id, $enabled ) {
		if ( 'link_health' === $id && $enabled ) {
			update_option( Digispot_Link_Health::BACKFILL, 0, false );
		}
		if ( 'auto_links' === $id && class_exists( 'Digispot_Cache_Purger' ) ) {
			Digispot_Cache_Purger::queue_all();
		}
	},
	10,
	2
);

/** Can the current user edit the post named by a request param? */
function digispot_links_can_edit( $request, $param ) {
	$id = (int) $request->get_param( $param );
	return $id > 0 && current_user_can( 'edit_post', $id );
}

add_action(
	'rest_api_init',
	function () {
		$ids = array(
			'source_id' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
			'target_id' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
		);

		register_rest_route(
			'digispot-ai/v1',
			'/links/suggestions/(?P<post_id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => static function ( $request ) {
					return digispot_links_can_edit( $request, 'post_id' );
				},
				'callback'            => 'digispot_links_suggestions_callback',
				'args'                => array(
					'direction' => array(
						'type'    => 'string',
						'enum'    => array( 'outbound', 'inbound' ),
						'default' => 'outbound',
					),
					'refresh'   => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/links/suggestions/apply',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function ( $request ) {
					return digispot_links_can_edit( $request, 'source_id' );
				},
				'callback'            => 'digispot_links_apply_callback',
				'args'                => $ids + array(
					'anchor'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'sentence' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/links/suggestions/dismiss',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function ( $request ) {
					return digispot_links_can_edit( $request, 'source_id' );
				},
				'callback'            => 'digispot_links_dismiss_callback',
				'args'                => $ids,
			)
		);

		register_rest_route(
			'digispot-ai/v1',
			'/links/rules',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
					'callback'            => 'digispot_links_rules_list_callback',
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
					'callback'            => 'digispot_links_rules_save_callback',
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/links/targets',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
				'callback'            => 'digispot_links_targets_callback',
				'args'                => array(
					'search' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/links/rules/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PUT',
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
					'callback'            => 'digispot_links_rules_save_callback',
				),
				array(
					'methods'             => 'DELETE',
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
					'callback'            => 'digispot_links_rules_delete_callback',
				),
			)
		);
	}
);

/**
 * GET /links/suggestions/{post_id}.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function digispot_links_suggestions_callback( $request ) {
	try {
		$id    = (int) $request['post_id'];
		$fresh = (bool) $request->get_param( 'refresh' );
		$data  = 'inbound' === $request->get_param( 'direction' )
			? Digispot_Link_Suggester::for_target( $id, $fresh )
			: Digispot_Link_Suggester::for_source( $id, $fresh );
		// Insert and Dismiss change the source page: say per row whether this
		// user may, so the list never offers an action that will be refused.
		foreach ( (array) ( $data['rows'] ?? array() ) as $i => $row ) {
			$data['rows'][ $i ]['can_edit'] = class_exists( 'Digispot_Role_Manager' )
				? Digispot_Role_Manager::can_edit_post_seo( (int) ( $row['source_id'] ?? 0 ) )
				: current_user_can( 'edit_post', (int) ( $row['source_id'] ?? 0 ) );
		}
		// "Make rule" needs the rules routes, which are admin-only.
		$data['auto_links'] = function_exists( 'digispot_module_enabled' ) && digispot_module_enabled( 'auto_links' ) && current_user_can( 'manage_options' );
		return rest_ensure_response( $data );
	} catch ( \Throwable $e ) {
		if ( class_exists( 'Digispot_Logger' ) ) {
			Digispot_Logger::error( 'Link suggestions failed: ' . $e->getMessage() );
		}
		return new WP_Error( 'digispot_links_failed', __( 'Link suggestions could not be loaded. Please try again.', 'digispot-ai' ), array( 'status' => 500 ) );
	}
}

/**
 * POST /links/suggestions/apply.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function digispot_links_apply_callback( $request ) {
	try {
		$result = Digispot_Link_Suggester::apply(
			(int) $request->get_param( 'source_id' ),
			(int) $request->get_param( 'target_id' ),
			wp_strip_all_tags( (string) $request->get_param( 'anchor' ) ),
			wp_strip_all_tags( (string) $request->get_param( 'sentence' ) )
		);
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	} catch ( \Throwable $e ) {
		if ( class_exists( 'Digispot_Logger' ) ) {
			Digispot_Logger::error( 'Link insert failed: ' . $e->getMessage() );
		}
		return new WP_Error( 'apply_failed', __( 'The link could not be added. Please try again.', 'digispot-ai' ), array( 'status' => 500 ) );
	}
}

/**
 * POST /links/suggestions/dismiss.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function digispot_links_dismiss_callback( $request ) {
	return rest_ensure_response( Digispot_Link_Suggester::dismiss( (int) $request->get_param( 'source_id' ), (int) $request->get_param( 'target_id' ) ) );
}

/**
 * GET /links/rules.
 *
 * @return WP_REST_Response
 */
function digispot_links_rules_list_callback() {
	$on = digispot_module_enabled( 'auto_links' );
	if ( $on ) {
		Digispot_Auto_Linker::ensure_schema();
	}
	return rest_ensure_response(
		array(
			'module_enabled' => $on,
			'limits'         => array(
				'per_page'      => Digispot_Auto_Linker::MAX_PER_PAGE,
				'per_target'    => 1,
				'per_paragraph' => 1,
			),
			'rules'          => $on || Digispot_Auto_Linker::table_ready() ? Digispot_Auto_Linker::all_rules() : array(),
		)
	);
}

/**
 * POST /links/rules and PUT /links/rules/{id}.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function digispot_links_rules_save_callback( $request ) {
	if ( ! digispot_module_enabled( 'auto_links' ) ) {
		return new WP_Error( 'module_off', __( 'Turn on Auto links in Settings → Modules first.', 'digispot-ai' ), array( 'status' => 409 ) );
	}
	Digispot_Auto_Linker::ensure_schema();
	$params = $request->get_json_params();
	$params = is_array( $params ) ? $params : $request->get_params();
	$result = Digispot_Auto_Linker::save_rule( $params, isset( $request['id'] ) ? (int) $request['id'] : 0 );
	return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
}

/**
 * DELETE /links/rules/{id}.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function digispot_links_rules_delete_callback( $request ) {
	if ( ! Digispot_Auto_Linker::table_ready() ) {
		return new WP_Error( 'not_found', __( 'That rule no longer exists.', 'digispot-ai' ), array( 'status' => 404 ) );
	}
	$ok = Digispot_Auto_Linker::delete_rule( (int) $request['id'] );
	return $ok ? rest_ensure_response( array( 'deleted' => true ) ) : new WP_Error( 'not_found', __( 'That rule no longer exists.', 'digispot-ai' ), array( 'status' => 404 ) );
}

/**
 * GET /links/targets: published pages matching a search, for the rule form.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function digispot_links_targets_callback( $request ) {
	$types = array_values(
		array_filter(
			get_post_types( array( 'public' => true ), 'names' ),
			static function ( $t ) {
				$obj = get_post_type_object( $t );
				return 'attachment' !== $t && $obj && empty( $obj->exclude_from_search );
			}
		)
	);
	$q     = new WP_Query(
		array(
			'post_type'      => $types,
			'post_status'    => 'publish',
			's'              => sanitize_text_field( (string) $request->get_param( 'search' ) ),
			'posts_per_page' => 10,
			'no_found_rows'  => true,
			'orderby'        => '' === (string) $request->get_param( 'search' ) ? 'modified' : 'relevance',
		)
	);
	$out = array();
	foreach ( $q->posts as $p ) {
		$out[] = array(
			'id'    => (int) $p->ID,
			'title' => html_entity_decode( get_the_title( $p ), ENT_QUOTES, 'UTF-8' ),
			'url'   => (string) get_permalink( $p ),
		);
	}
	return rest_ensure_response( $out );
}
