<?php
/**
 * Broken links REST (namespace digispot-ai/v1). All routes need
 * can_manage_seo; replace / unlink / use_final also check edit_post on each
 * page they change.
 *
 *   GET  /links/health?state=&scope=internal|external&search=&page=&dismissed=
 *   GET  /links/health/summary
 *   GET  /links/health/settings            POST {check_external, excluded_hosts[]}
 *   POST /links/health/run                 one batch now ("Check now")
 *   GET  /links/health/{id}                URL + the pages using it
 *   POST /links/health/{id}/recheck
 *   POST /links/health/{id}/fix            {action, value?, post_ids?}
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

add_action(
	'rest_api_init',
	function () {
		$can = static function () {
			return class_exists( 'Digispot_Role_Manager' ) ? Digispot_Role_Manager::rest_can_use_workspace() : current_user_can( 'manage_options' );
		};
		$ns  = 'digispot-ai/v1';

		register_rest_route(
			$ns,
			'/links/health',
			array(
				'methods'             => 'GET',
				'permission_callback' => $can,
				'callback'            => static function ( $request ) {
					return rest_ensure_response(
						Digispot_Link_Health::list_urls(
							array(
								'state'     => (string) $request['state'],
								'scope'     => (string) $request['scope'],
								'search'    => (string) $request['search'],
								'page'      => (int) $request['page'],
								'dismissed' => (bool) $request['dismissed'],
							)
						)
					);
				},
				'args'                => array(
					'state'     => array(
						'type' => 'string',
						'enum' => array_merge( array( '' ), Digispot_Link_Health::STATES ),
					),
					'scope'     => array(
						'type' => 'string',
						'enum' => array( '', 'internal', 'external' ),
					),
					'search'    => array(
						'type'      => 'string',
						'maxLength' => 200,
					),
					'page'      => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'dismissed' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/links/health/summary',
			array(
				'methods'             => 'GET',
				'permission_callback' => $can,
				'callback'            => static function () {
					$summary                   = Digispot_Link_Health::summary();
					$summary['module_enabled'] = Digispot_Link_Health::enabled();
					$summary['check_external'] = Digispot_Link_Health::settings()['check_external'];
					$summary['next_run']       = wp_next_scheduled( Digispot_Link_Health::CRON ) ? gmdate( 'c', (int) wp_next_scheduled( Digispot_Link_Health::CRON ) ) : null;
					return rest_ensure_response( $summary );
				},
			)
		);

		register_rest_route(
			$ns,
			'/links/health/settings',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $can,
					'callback'            => static function () {
						return rest_ensure_response( Digispot_Link_Health::settings() );
					},
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
					'callback'            => static function ( $request ) {
						return rest_ensure_response( Digispot_Link_Health::save_settings( array_intersect_key( (array) $request->get_params(), array_flip( array( 'check_external', 'excluded_hosts' ) ) ) ) );
					},
					'args'                => array(
						'check_external' => array( 'type' => 'boolean' ),
						'excluded_hosts' => array(
							'type'     => 'array',
							'items'    => array(
								'type'      => 'string',
								'maxLength' => 191,
							),
							'maxItems' => 100,
						),
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/links/health/run',
			array(
				'methods'             => 'POST',
				'permission_callback' => $can,
				'callback'            => static function () {
					if ( ! Digispot_Link_Health::enabled() ) {
						return new WP_Error( 'module_off', __( 'Turn on Broken links in Settings → Modules first.', 'digispot-ai' ), array( 'status' => 409 ) );
					}
					$run            = Digispot_Link_Health::run();
					$run['summary'] = Digispot_Link_Health::summary();
					return rest_ensure_response( $run );
				},
			)
		);

		register_rest_route(
			$ns,
			'/links/health/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => $can,
				'callback'            => static function ( $request ) {
					$row = Digispot_Link_Health::get( (int) $request['id'] );
					return $row ? rest_ensure_response( $row ) : new WP_Error( 'not_found', __( 'That link is no longer on your site.', 'digispot-ai' ), array( 'status' => 404 ) );
				},
			)
		);

		register_rest_route(
			$ns,
			'/links/health/(?P<id>\d+)/recheck',
			array(
				'methods'             => 'POST',
				'permission_callback' => $can,
				'callback'            => static function ( $request ) {
					return rest_ensure_response( Digispot_Link_Health::recheck( (int) $request['id'] ) );
				},
			)
		);

		register_rest_route(
			$ns,
			'/links/health/(?P<id>\d+)/fix',
			array(
				'methods'             => 'POST',
				'permission_callback' => $can,
				'callback'            => static function ( $request ) {
					try {
						return rest_ensure_response(
							Digispot_Link_Health::fix(
								(int) $request['id'],
								(string) $request['action'],
								(string) $request['value'],
								array_map( 'intval', (array) $request['post_ids'] )
							)
						);
					} catch ( \Throwable $e ) {
						if ( class_exists( 'Digispot_Logger' ) ) {
							Digispot_Logger::error( 'Broken link fix failed', array( 'error' => $e->getMessage() ) );
						}
						return new WP_Error( 'fix_failed', __( 'The change could not be made. Please try again.', 'digispot-ai' ), array( 'status' => 500 ) );
					}
				},
				'args'                => array(
					'action'   => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'replace', 'unlink', 'redirect', 'use_final', 'dismiss', 'restore' ),
					),
					'value'    => array(
						'type'      => 'string',
						'maxLength' => 2000,
						'default'   => '',
					),
					'post_ids' => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'integer' ),
						'default' => array(),
					),
				),
			)
		);
	}
);
