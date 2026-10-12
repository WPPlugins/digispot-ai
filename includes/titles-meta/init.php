<?php
/**
 * Titles & meta (module `titles_meta`): per-page-type title and description
 * templates with %variables%, plus a noindex/nofollow default per type.
 * Applied by Digispot_Head_Context when a type has saved settings.
 *
 * Routes (namespace digispot-ai/v1, manage_options):
 *   GET  /titles-meta                 → separator, page types (saved + recommended), variables, head owner
 *   POST /titles-meta                 → {separator}
 *   POST /titles-meta/{object}        → {title?, description?, noindex?, nofollow?} | {reset: true}
 *   POST /titles-meta/preview         → {object, title?, description?} resolved on a real example
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-template-store.php';
require_once __DIR__ . '/class-variable-resolver.php';

add_action(
	'rest_api_init',
	function () {
		$admin = static function () {
			return current_user_can( 'manage_options' );
		};
		register_rest_route(
			'digispot-ai/v1',
			'/titles-meta',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
					'callback'            => 'digispot_titles_meta_payload',
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
					'callback'            => static function ( $request ) {
						if ( ! Digispot_Template_Store::set_separator( (string) $request->get_param( 'separator' ) ) ) {
							return new WP_Error( 'digispot_bad_separator', __( 'Choose one of the listed separators.', 'digispot-ai' ), array( 'status' => 400 ) );
						}
						return digispot_titles_meta_payload();
					},
					'args'                => array(
						'separator' => array( 'type' => 'string', 'required' => true, 'enum' => Digispot_Template_Store::SEPARATORS ),
					),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/titles-meta/preview',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
				'callback'            => 'digispot_titles_meta_preview',
				'args'                => array(
					'object'      => array( 'type' => 'string', 'required' => true, 'pattern' => '^[a-z0-9_-]{1,60}$' ),
					'title'       => array( 'type' => 'string', 'maxLength' => Digispot_Template_Store::MAX_TEMPLATE ),
					'description' => array( 'type' => 'string', 'maxLength' => Digispot_Template_Store::MAX_TEMPLATE ),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/titles-meta/(?P<object>[a-z0-9_-]{1,60})',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
				'callback'            => static function ( $request ) {
					$object = (string) $request['object'];
					if ( ! Digispot_Template_Store::is_object( $object ) ) {
						return new WP_Error( 'digispot_unknown_page_type', __( 'Unknown page type.', 'digispot-ai' ), array( 'status' => 404 ) );
					}
					if ( $request->get_param( 'reset' ) ) {
						Digispot_Template_Store::reset( $object );
					} else {
						$fields = array_intersect_key( (array) $request->get_params(), array_flip( array( 'title', 'description', 'noindex', 'nofollow' ) ) );
						Digispot_Template_Store::set( $object, $fields );
					}
					return rest_ensure_response( digispot_titles_meta_object( $object ) );
				},
				'args'                => array(
					'title'       => array( 'type' => 'string', 'maxLength' => Digispot_Template_Store::MAX_TEMPLATE ),
					'description' => array( 'type' => 'string', 'maxLength' => Digispot_Template_Store::MAX_TEMPLATE ),
					'noindex'     => array( 'type' => 'boolean' ),
					'nofollow'    => array( 'type' => 'boolean' ),
					'reset'       => array( 'type' => 'boolean' ),
				),
			)
		);
	}
);

/** One page type for the UI. */
function digispot_titles_meta_object( string $object ): array {
	$saved       = Digispot_Template_Store::get( $object );
	$recommended = digispot_titles_meta_recommended( $object );
	$meta        = null;
	foreach ( Digispot_Template_Store::objects() as $o ) {
		if ( $o['id'] === $object ) {
			$meta = $o;
		}
	}
	return array(
		'id'          => $object,
		'label'       => $meta ? $meta['label'] : $object,
		'group'       => $meta ? $meta['group'] : '',
		'saved'       => null !== $saved,
		'settings'    => $saved ? $saved : $recommended,
		'recommended' => $recommended,
	);
}

/** GET /titles-meta. */
function digispot_titles_meta_payload() {
	$variables = array();
	foreach ( digispot_titles_meta_variables() as $name => $v ) {
		$variables[] = array(
			'name'  => $name,
			'label' => $v[0],
			'scope' => $v[1],
		);
	}
	$owner = null;
	if ( function_exists( 'digispot_other_seo_plugins_active' ) ) {
		$others = (array) digispot_other_seo_plugins_active();
		$owner  = $others ? (string) reset( $others ) : null;
	}
	return rest_ensure_response(
		array(
			'separator'      => Digispot_Template_Store::separator(),
			'separators'     => Digispot_Template_Store::SEPARATORS,
			'module_enabled' => ! function_exists( 'digispot_module_enabled' ) || digispot_module_enabled( 'titles_meta' ),
			'head_owner'     => $owner,
			'objects'        => array_map( 'digispot_titles_meta_object', wp_list_pluck( Digispot_Template_Store::objects(), 'id' ) ),
			'variables'      => $variables,
		)
	);
}

/**
 * A real example for a page type: the latest post, the busiest term, and so on.
 *
 * @return array{ctx: array, label: string}
 */
function digispot_titles_meta_example( string $object ): array {
	$ctx = array( 'paged' => 1, 'pages' => 1 );
	if ( 0 === strpos( $object, 'pt_' ) ) {
		$posts = get_posts( array( 'post_type' => substr( $object, 3 ), 'post_status' => 'attachment' === substr( $object, 3 ) ? 'inherit' : 'publish', 'numberposts' => 1 ) );
		if ( $posts ) {
			$ctx['post'] = $posts[0];
			return array( 'ctx' => $ctx, 'label' => get_the_title( $posts[0] ) );
		}
	} elseif ( 0 === strpos( $object, 'tax_' ) ) {
		$terms = get_terms( array( 'taxonomy' => substr( $object, 4 ), 'number' => 1, 'orderby' => 'count', 'order' => 'DESC', 'hide_empty' => false ) );
		if ( is_array( $terms ) && $terms ) {
			$ctx['term'] = $terms[0];
			return array( 'ctx' => $ctx, 'label' => $terms[0]->name );
		}
	} elseif ( 0 === strpos( $object, 'pta_' ) ) {
		$ctx['post_type'] = substr( $object, 4 );
	} elseif ( 'author' === $object ) {
		$ctx['user'] = wp_get_current_user();
	} elseif ( 'date' === $object ) {
		$ctx['date'] = date_i18n( 'F Y' );
	} elseif ( 'search' === $object ) {
		$ctx['search'] = __( 'opening hours', 'digispot-ai' );
	} elseif ( 'home' === $object ) {
		$ctx['post_type'] = 'post';
	}
	return array( 'ctx' => $ctx, 'label' => '' );
}

/**
 * POST /titles-meta/preview.
 *
 * @param WP_REST_Request $request Request.
 */
function digispot_titles_meta_preview( $request ) {
	$object = (string) $request->get_param( 'object' );
	if ( ! Digispot_Template_Store::is_object( $object ) ) {
		return new WP_Error( 'digispot_unknown_page_type', __( 'Unknown page type.', 'digispot-ai' ), array( 'status' => 404 ) );
	}
	$example = digispot_titles_meta_example( $object );
	$out     = array( 'example' => $example['label'] );
	foreach ( array( 'title', 'description' ) as $field ) {
		$template      = Digispot_Template_Store::clean_template( (string) $request->get_param( $field ) );
		$out[ $field ] = '' === $template ? '' : Digispot_Variable_Resolver::resolve( $template, $example['ctx'], true );
	}
	return rest_ensure_response( $out );
}
