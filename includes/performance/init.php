<?php
/**
 * Main image priority (LCP) — REST. Output is wired in Digispot_AI::run().
 *
 *   GET  /performance/lcp/{post_id}        chosen image, last PageSpeed element, candidates   edit_post
 *   POST /performance/lcp/{post_id}        {url|attachment_id, type, source} or {clear: true} edit_post
 *   POST /performance/lcp/{post_id}/test   fresh PageSpeed run: {before, after, element}      edit_post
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
				'methods'             => 'POST',
				'permission_callback' => $can_edit,
				'callback'            => static function ( $request ) {
					$post_id = (int) $request['post_id'];
					$url     = (string) get_permalink( $post_id );
					$before  = Digispot_Lcp_Image::last_element( $post_id );
					if ( ! class_exists( 'Digispot_PageSpeed_Insights' ) ) {
						return new WP_Error( 'unavailable', __( 'PageSpeed is not available.', 'digispot-ai' ), array( 'status' => 503 ) );
					}
					$run = Digispot_PageSpeed_Insights::analyze( $url, 'mobile', true, 60 );
					if ( 'ok' !== ( $run['status'] ?? '' ) ) {
						return new WP_Error( 'psi_failed', (string) ( $run['message'] ?? __( 'PageSpeed could not test the page. Try again in a minute.', 'digispot-ai' ) ), array( 'status' => 502 ) );
					}
					// The page's Core Web Vitals check re-reads the fresh run on the next audit.
					delete_transient( 'digispot_cwv_' . md5( $url ) );
					return rest_ensure_response(
						array(
							'before'  => $before['lcp'],
							'after'   => $run['data']['lcp'] ?? null,
							'element' => $run['data']['lcp_element'] ?? null,
						)
					);
				},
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
