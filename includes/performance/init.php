<?php
/**
 * Main image priority (LCP) — REST. Output is wired in Digispot_AI::run().
 *
 *   GET  /performance/lcp/{post_id}        chosen image, last PageSpeed element, candidates   edit_post
 *   POST /performance/lcp/{post_id}        {url|attachment_id, type, source} or {clear: true} edit_post
 *   POST /performance/lcp/{post_id}/test   fresh PageSpeed run: {before, after, element}      edit_post
 *                                          background=1: starts it in WP-Cron, {status: queued}
 *   GET  /performance/lcp/{post_id}/test   that run: {status: queued|running|done|failed, ...} edit_post
 *   GET  /performance/lcp-rules            post-type rules                                     can_manage_seo
 *   POST /performance/lcp-rules            {post_type: {featured_image_is_main}}               can_manage_seo
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-lcp-image.php';

add_action(
	'rest_api_init',
	function () {
		$can_edit = static function ( $request ) {
			$id = (int) $request['post_id'];
			return $id > 0 && current_user_can( 'edit_post', $id );
		};
		$can_seo  = static function () {
			return class_exists( 'Digispot_Role_Manager' ) ? Digispot_Role_Manager::rest_can_use_workspace() : current_user_can( 'manage_options' );
		};

		register_rest_route(
			'digispot-ai/v1',
			'/performance/lcp/(?P<post_id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $can_edit,
					'callback'            => static function ( $request ) {
						return rest_ensure_response( Digispot_Lcp_Image::payload( (int) $request['post_id'] ) );
					},
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => $can_edit,
					'callback'            => static function ( $request ) {
						$post_id = (int) $request['post_id'];
						if ( '' !== Digispot_Lcp_Image::manager() && ! $request['clear'] ) {
							return new WP_Error(
								'managed_elsewhere',
								/* translators: %s: plugin name */
								sprintf( __( '%s already manages image loading. We left it in charge.', 'digispot-ai' ), Digispot_Lcp_Image::manager() ),
								array( 'status' => 409 )
							);
						}
						$res = Digispot_Lcp_Image::apply(
							$post_id,
							array(
								'url'           => (string) $request['url'],
								'attachment_id' => (int) $request['attachment_id'],
								'type'          => (string) $request['type'],
								'source'        => (string) $request['source'],
								'clear'         => (bool) $request['clear'],
							)
						);
						if ( is_wp_error( $res ) ) {
							return $res;
						}
						$res['state'] = Digispot_Lcp_Image::payload( $post_id );
						return rest_ensure_response( $res );
					},
					'args'                => array(
						'url'           => array(
							'type'      => 'string',
							'maxLength' => 2000,
							'default'   => '',
						),
						'attachment_id' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
						'type'          => array(
							'type'    => 'string',
							'enum'    => array( 'image', 'background' ),
							'default' => 'image',
						),
						'source'        => array(
							'type'    => 'string',
							'enum'    => array( 'psi', 'manual' ),
							'default' => 'manual',
						),
						'clear'         => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);

		register_rest_route(
			'digispot-ai/v1',
			'/performance/lcp/(?P<post_id>\d+)/test',
			array(
				array(
					'methods'             => 'POST',
					'permission_callback' => $can_edit,
					'args'                => array(
						'background' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
					'callback'            => static function ( $request ) {
						$post_id = (int) $request['post_id'];
						if ( ! class_exists( 'Digispot_PageSpeed_Insights' ) ) {
							return new WP_Error( 'unavailable', __( 'PageSpeed is not available.', 'digispot-ai' ), array( 'status' => 503 ) );
						}
						if ( $request->get_param( 'background' ) ) {
							return rest_ensure_response( digispot_lcp_test_start( $post_id ) );
						}
						// Without background: the 1.0.2 one-request test (kept for older callers).
						$run = digispot_lcp_test_measure( $post_id, 60 );
						if ( 'done' !== $run['status'] ) {
							return new WP_Error( 'psi_failed', $run['message'], array( 'status' => 502 ) );
						}
						return rest_ensure_response( $run['result'] );
					},
				),
				array(
					'methods'             => 'GET',
					'permission_callback' => $can_edit,
					'callback'            => static function ( $request ) {
						return rest_ensure_response( digispot_lcp_test_state( (int) $request['post_id'] ) );
					},
				),
			)
		);

		register_rest_route(
			'digispot-ai/v1',
			'/performance/lcp-rules',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $can_seo,
					'callback'            => 'digispot_lcp_rules_payload',
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
					'callback'            => static function ( $request ) {
						Digispot_Lcp_Image::save_rules( (array) $request->get_json_params() );
						return digispot_lcp_rules_payload();
					},
				),
			)
		);
	}
);

/** Post types with a featured image, and their rule. */
function digispot_lcp_rules_payload() {
	$rules = Digispot_Lcp_Image::rules();
	$types = array();
	foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
		if ( 'attachment' === $type->name || ! post_type_supports( $type->name, 'thumbnail' ) ) {
			continue;
		}
		$types[] = array(
			'post_type'              => $type->name,
			'label'                  => $type->labels->name,
			'featured_image_is_main' => ! empty( $rules[ $type->name ]['featured_image_is_main'] ),
		);
	}
	return rest_ensure_response(
		array(
			'types'   => $types,
			'manager' => Digispot_Lcp_Image::manager(),
		)
	);
}

add_action( 'digispot_lcp_test_run', 'digispot_lcp_test_run' );

/**
 * PageSpeed needs 15-40 s per page, longer than shared hosts let one admin
 * request run, so the test runs in WP-Cron and the screen polls its state.
 */
function digispot_lcp_test_key( $post_id ) {
	return 'digispot_lcp_test_' . (int) $post_id;
}

/**
 * @param int $post_id Post ID.
 * @return array State for the poll.
 */
function digispot_lcp_test_start( $post_id ) {
	$state = array(
		'status'     => 'queued',
		'started_at' => time(),
	);
	set_transient( digispot_lcp_test_key( $post_id ), $state, 15 * MINUTE_IN_SECONDS );
	if ( ! wp_next_scheduled( 'digispot_lcp_test_run', array( (int) $post_id ) ) ) {
		wp_schedule_single_event( time(), 'digispot_lcp_test_run', array( (int) $post_id ) );
	}
	if ( function_exists( 'spawn_cron' ) ) {
		spawn_cron();
	}
	return $state;
}

/**
 * Poll. When WP-Cron has not picked the run up after 20 s (cron disabled or
 * loopback blocked), the poll measures it itself with a short timeout.
 *
 * @param int $post_id Post ID.
 * @return array
 */
function digispot_lcp_test_state( $post_id ) {
	$state = get_transient( digispot_lcp_test_key( $post_id ) );
	if ( ! is_array( $state ) ) {
		return array( 'status' => 'none' );
	}
	if ( 'queued' === $state['status'] && time() - (int) ( $state['started_at'] ?? 0 ) > 20 ) {
		wp_clear_scheduled_hook( 'digispot_lcp_test_run', array( (int) $post_id ) );
		$state = digispot_lcp_test_run( $post_id, 25 );
	}
	return $state;
}

/**
 * Cron: run the test and store the outcome for the poll.
 *
 * @param int $post_id Post ID.
 * @param int $timeout Seconds PageSpeed may take.
 * @return array Final state.
 */
function digispot_lcp_test_run( $post_id, $timeout = 60 ) {
	$key = digispot_lcp_test_key( $post_id );
	set_transient(
		$key,
		array(
			'status'     => 'running',
			'started_at' => time(),
		),
		15 * MINUTE_IN_SECONDS
	);
	try {
		$run = digispot_lcp_test_measure( (int) $post_id, (int) $timeout );
	} catch ( \Throwable $e ) {
		$run = array(
			'status'  => 'failed',
			'message' => __( 'PageSpeed could not test the page. Try again in a minute.', 'digispot-ai' ),
		);
	}
	$state = 'done' === $run['status']
		? array_merge( array( 'status' => 'done' ), $run['result'] )
		: array(
			'status'  => 'failed',
			'message' => $run['message'],
		);
	set_transient( $key, $state, 15 * MINUTE_IN_SECONDS );
	return $state;
}

/**
 * One fresh PageSpeed run for a page.
 *
 * @param int $post_id Post ID.
 * @param int $timeout Seconds.
 * @return array{status:string,message?:string,result?:array}
 */
function digispot_lcp_test_measure( $post_id, $timeout ) {
	$url    = (string) get_permalink( $post_id );
	$before = Digispot_Lcp_Image::last_element( $post_id );
	if ( '' === $url || ! class_exists( 'Digispot_PageSpeed_Insights' ) ) {
		return array(
			'status'  => 'failed',
			'message' => __( 'PageSpeed is not available.', 'digispot-ai' ),
		);
	}
	$run = Digispot_PageSpeed_Insights::analyze( $url, 'mobile', true, $timeout );
	if ( 'ok' !== ( $run['status'] ?? '' ) ) {
		return array(
			'status'  => 'failed',
			'message' => (string) ( $run['message'] ?? __( 'PageSpeed could not test the page. Try again in a minute.', 'digispot-ai' ) ),
		);
	}
	// The page's Core Web Vitals check re-reads the fresh run on the next audit.
	delete_transient( 'digispot_cwv_' . md5( $url ) );
	return array(
		'status' => 'done',
		'result' => array(
			'before'  => $before['lcp'],
			'after'   => $run['data']['lcp'] ?? null,
			'element' => $run['data']['lcp_element'] ?? null,
		),
	);
}
