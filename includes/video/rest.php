<?php
/**
 * Video schema REST (namespace digispot-ai/v1).
 *
 *   GET  /schema/videos/{post_id}   videos found on the page and what is sent to Google   edit_post
 *   GET  /schema/video-settings     {auto}                                                can_manage_seo
 *   POST /schema/video-settings     {auto}                                                can_manage_seo
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

add_action(
	'rest_api_init',
	function () {
		$can_seo = static function () {
			return class_exists( 'Digispot_Role_Manager' ) ? Digispot_Role_Manager::rest_can_manage_seo() : current_user_can( 'manage_options' );
		};

		register_rest_route(
			'digispot-ai/v1',
			'/schema/videos/(?P<post_id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => static function ( $request ) {
					$id = (int) $request['post_id'];
					return $id > 0 && current_user_can( 'edit_post', $id );
				},
				'callback'            => static function ( $request ) {
					$post  = get_post( (int) $request['post_id'] );
					$items = array();
					foreach ( Digispot_Video_Index::get( $post->ID ) as $v ) {
						$r       = Digispot_Video_Index::resolved( $v, $post );
						$items[] = array(
							'provider'       => (string) $v['provider'],
							'url'            => Digispot_Video_Index::url_of( $v ),
							'name'           => (string) $r['name'],
							'thumbnail_url'  => (string) $r['thumbnail_url'],
							'upload_date'    => (string) $r['upload_date'],
							'date_estimated' => 'post' === ( $r['upload_date_source'] ?? 'post' ),
							'duration'       => Digispot_Video_Index::iso_duration( $v['duration'] ?? 0 ),
							'in_schema'      => Digispot_Video_Index::auto_on() && '' !== (string) $r['thumbnail_url'],
						);
					}
					return rest_ensure_response(
						array(
							'auto'   => Digispot_Video_Index::auto_on(),
							'videos' => $items,
						)
					);
				},
			)
		);

		register_rest_route(
			'digispot-ai/v1',
			'/schema/video-settings',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $can_seo,
					'callback'            => static function () {
						return rest_ensure_response( array( 'auto' => Digispot_Video_Index::auto_on() ) );
					},
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
					'callback'            => static function ( $request ) {
						Digispot_Video_Index::set_auto( (bool) $request['auto'] );
						return rest_ensure_response( array( 'auto' => Digispot_Video_Index::auto_on() ) );
					},
					'args'                => array(
						'auto' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);
	}
);
