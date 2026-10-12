<?php
/**
 * HTML sitemap for visitors: the `digispot/html-sitemap` block and the
 * [digispot_html_sitemap] shortcode render the same cached list of published,
 * indexable content. Always available (placed content, not a module).
 *
 * REST: GET|POST /digispot-ai/v1/html-sitemap, POST /html-sitemap/page
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Digispot_Html_Sitemap {

	const OPTION      = 'digispot_html_sitemap';
	const VER_OPTION  = 'digispot_html_sitemap_ver';
	const SHORTCODE   = 'digispot_html_sitemap';
	const BLOCK       = 'digispot/html-sitemap';
	const CACHE_TTL   = 12 * HOUR_IN_SECONDS;
	const ORDERS      = array( 'title', 'date', 'menu_order' );

	const DEFAULTS = array(
		'post_types' => array( 'page', 'post' ),
		'taxonomies' => array( 'category' ),
		'order'      => 'title',
		'show_dates' => false,
		'page_id'    => 0,
	);

	/** @var self|null */
	private static $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	public function boot(): void {
		add_action( 'init', array( $this, 'register' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		// Any content change can change the list: bump the cache version.
		add_action( 'save_post', array( $this, 'bump_for_post' ), 10, 2 );
		add_action( 'deleted_post', array( $this, 'bump_for_post' ), 10, 2 );
		foreach ( array( 'edited_term', 'created_term', 'delete_term', 'update_option_' . self::OPTION, 'update_option_digispot_exclude_posts', 'add_option_digispot_exclude_posts' ) as $hook ) {
			add_action( $hook, array( $this, 'bump_version' ), 10, 0 );
		}
		// A page switched to (or from) noindex leaves (or rejoins) the list.
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'bump_for_meta' ), 10, 3 );
		}
	}

	public function register(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
		if ( function_exists( 'register_block_type' ) ) {
			register_block_type( __DIR__ . '/blocks/html-sitemap', array( 'render_callback' => array( $this, 'render' ) ) );
		}
	}

	public static function settings(): array {
		$saved = get_option( self::OPTION, array() );
		$s     = wp_parse_args( is_array( $saved ) ? $saved : array(), self::DEFAULTS );
		$s['post_types'] = array_values( array_filter( (array) $s['post_types'], 'post_type_exists' ) );
		$s['taxonomies'] = array_values( array_filter( (array) $s['taxonomies'], 'taxonomy_exists' ) );
		$s['order']      = in_array( $s['order'], self::ORDERS, true ) ? $s['order'] : 'title';
		$s['show_dates'] = (bool) $s['show_dates'];
		$s['page_id']    = (int) $s['page_id'];
		return $s;
	}

	public function bump_for_post( $post_id, $post = null ): void {
		$post = $post instanceof WP_Post ? $post : get_post( (int) $post_id );
		if ( ! $post || wp_is_post_revision( $post ) || ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}
		$this->bump_version();
	}

	public function bump_for_meta( $meta_id, $object_id, $meta_key ): void {
		if ( '_digispot_meta_robots' === $meta_key ) {
			$this->bump_version();
		}
	}

	public function bump_version(): void {
		update_option( self::VER_OPTION, (int) get_option( self::VER_OPTION, 0 ) + 1, false );
	}

	public function shortcode(): string {
		return $this->render();
	}

	// ------------------------------------------------------------------
	// Render
	// ------------------------------------------------------------------

	/** Cached HTML; built at most once per content change. */
	public function render(): string {
		$settings = self::settings();
		unset( $settings['page_id'] );
		$key    = 'digispot_html_sitemap_' . md5( wp_json_encode( $settings ) . get_locale() ) . '_' . (int) get_option( self::VER_OPTION, 0 );
		$cached = get_transient( $key );
		if ( is_string( $cached ) ) {
			return $cached;
		}
		try {
			$html = $this->build( $settings );
		} catch ( \Throwable $e ) {
			Digispot_Logger::error( 'Digispot AI: HTML sitemap failed: ' . $e->getMessage() );
			return '';
		}
		set_transient( $key, $html, self::CACHE_TTL );
		return $html;
	}

	private function build( array $settings ): string {
		$generator = new Digispot_Sitemap_Generator();
		// Posts excluded in the XML sitemap settings stay out here too.
		$excluded  = Digispot_Sitemap_Generator::excluded_id_map( json_decode( (string) get_option( 'digispot_exclude_posts', '[]' ), true ) );
		$limit     = max( 1, (int) apply_filters( 'digispot_html_sitemap_limit', 500 ) );
		$sections  = '';

		foreach ( $settings['post_types'] as $post_type ) {
			$type = get_post_type_object( $post_type );
			if ( ! $type || ! $type->public || 'attachment' === $post_type ) {
				continue;
			}
			$query = new WP_Query(
				array_merge(
					array(
						'post_type'              => $post_type,
						'post_status'            => 'publish',
						'posts_per_page'         => $limit,
						'no_found_rows'          => true,
						'ignore_sticky_posts'    => true,
						'update_post_term_cache' => false,
						'has_password'           => false,
					),
					$this->order_args( $settings['order'] )
				)
			);
			$posts = array();
			foreach ( $query->posts as $post ) {
				if ( ! isset( $excluded[ $post->ID ] ) && $generator->is_indexable_post( $post ) ) {
					$posts[] = $post;
				}
			}
			if ( ! $posts ) {
				continue;
			}
			$nest   = $type->hierarchical && 'date' !== $settings['order'];
			$items  = $nest ? $this->nested_list( $posts, $settings['show_dates'] ) : $this->flat_list( $posts, $settings['show_dates'] );
			$sections .= '<section><h2>' . esc_html( $type->labels->name ) . '</h2>' . $items . '</section>';
		}

		foreach ( $settings['taxonomies'] as $taxonomy ) {
			$tax = get_taxonomy( $taxonomy );
			if ( ! $tax || ! $tax->public ) {
				continue;
			}
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => true,
					'number'     => $limit,
					'orderby'    => 'name',
				)
			);
			if ( is_wp_error( $terms ) || ! $terms ) {
				continue;
			}
			$li = '';
			foreach ( $terms as $term ) {
				$link = get_term_link( $term );
				if ( ! is_wp_error( $link ) ) {
					$li .= '<li><a href="' . esc_url( $link ) . '">' . esc_html( $term->name ) . '</a></li>';
				}
			}
			$sections .= '<section><h2>' . esc_html( $tax->labels->name ) . '</h2><ul>' . $li . '</ul></section>';
		}

		if ( '' === $sections ) {
			return '';
		}
		return '<nav class="digispot-html-sitemap" aria-label="' . esc_attr__( 'Sitemap', 'digispot-ai' ) . '">' . $sections . '</nav>';
	}

	private function order_args( string $order ): array {
		if ( 'date' === $order ) {
			return array(
				'orderby' => 'date',
				'order'   => 'DESC',
			);
		}
		if ( 'menu_order' === $order ) {
			return array(
				'orderby' => array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				),
			);
		}
		return array(
			'orderby' => 'title',
			'order'   => 'ASC',
		);
	}

	private function item( WP_Post $post, bool $show_dates ): string {
		$html = '<a href="' . esc_url( get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a>';
		if ( $show_dates ) {
			$html .= ' <time datetime="' . esc_attr( get_the_date( 'c', $post ) ) . '">' . esc_html( get_the_date( '', $post ) ) . '</time>';
		}
		return $html;
	}

	private function flat_list( array $posts, bool $show_dates ): string {
		$li = '';
		foreach ( $posts as $post ) {
			$li .= '<li>' . $this->item( $post, $show_dates ) . '</li>';
		}
		return '<ul>' . $li . '</ul>';
	}

	/** Children under their parent; a child whose parent isn't listed moves to the top level. */
	private function nested_list( array $posts, bool $show_dates ): string {
		$ids      = array_flip( wp_list_pluck( $posts, 'ID' ) );
		$children = array();
		foreach ( $posts as $post ) {
			$parent                = isset( $ids[ $post->post_parent ] ) ? (int) $post->post_parent : 0;
			$children[ $parent ][] = $post;
		}
		return $this->branch( $children, 0, $show_dates, 0 );
	}

	private function branch( array $children, int $parent, bool $show_dates, int $depth ): string {
		if ( empty( $children[ $parent ] ) || $depth > 10 ) {
			return '';
		}
		$li = '';
		foreach ( $children[ $parent ] as $post ) {
			$li .= '<li>' . $this->item( $post, $show_dates ) . $this->branch( $children, (int) $post->ID, $show_dates, $depth + 1 ) . '</li>';
		}
		return '<ul>' . $li . '</ul>';
	}

	// ------------------------------------------------------------------
	// REST
	// ------------------------------------------------------------------

	public function register_routes(): void {
		register_rest_route(
			'digispot-ai/v1',
			'/html-sitemap',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rest_get' ),
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_save' ),
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/html-sitemap/page',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_create_page' ),
				'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
			)
		);
	}

	public function rest_get(): WP_REST_Response {
		return rest_ensure_response( $this->state() );
	}

	/** @return WP_REST_Response|WP_Error */
	public function rest_save( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		$patch  = is_array( $params ) && isset( $params['settings'] ) && is_array( $params['settings'] ) ? $params['settings'] : null;
		if ( null === $patch ) {
			return new WP_Error( 'digispot_invalid_settings', __( 'Nothing to save.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		$next = self::settings();
		if ( array_key_exists( 'post_types', $patch ) ) {
			$allowed            = wp_list_pluck( $this->post_type_choices(), 'name' );
			$next['post_types'] = array_values( array_intersect( array_map( 'sanitize_key', (array) $patch['post_types'] ), $allowed ) );
		}
		if ( array_key_exists( 'taxonomies', $patch ) ) {
			$allowed            = wp_list_pluck( $this->taxonomy_choices(), 'name' );
			$next['taxonomies'] = array_values( array_intersect( array_map( 'sanitize_key', (array) $patch['taxonomies'] ), $allowed ) );
		}
		if ( array_key_exists( 'order', $patch ) ) {
			if ( ! in_array( $patch['order'], self::ORDERS, true ) ) {
				return new WP_Error( 'digispot_invalid_order', __( 'Choose title, date or page order.', 'digispot-ai' ), array( 'status' => 400 ) );
			}
			$next['order'] = $patch['order'];
		}
		if ( array_key_exists( 'show_dates', $patch ) ) {
			$next['show_dates'] = rest_sanitize_boolean( $patch['show_dates'] );
		}
		update_option( self::OPTION, $next, false );
		return rest_ensure_response( $this->state() );
	}

	/** One click: a draft page holding the block. 409 while the last one still exists. */
	public function rest_create_page() {
		if ( ! current_user_can( 'edit_pages' ) ) {
			return new WP_Error( 'digispot_forbidden', __( 'You need permission to create pages.', 'digispot-ai' ), array( 'status' => 403 ) );
		}
		if ( $this->page_state() ) {
			return new WP_Error( 'digispot_sitemap_page_exists', __( 'Your sitemap page already exists.', 'digispot-ai' ), array( 'status' => 409 ) );
		}
		$page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => __( 'Sitemap', 'digispot-ai' ),
				'post_content' => '<!-- wp:' . self::BLOCK . ' /-->',
			),
			true
		);
		if ( is_wp_error( $page_id ) ) {
			return new WP_Error( 'digispot_sitemap_page_failed', __( 'The sitemap page could not be created. Please try again.', 'digispot-ai' ), array( 'status' => 500 ) );
		}
		$settings            = self::settings();
		$settings['page_id'] = (int) $page_id;
		update_option( self::OPTION, $settings, false );
		return rest_ensure_response( $this->state() );
	}

	private function state(): array {
		$settings = self::settings();
		return array(
			'settings'   => $settings,
			'page'       => $this->page_state(),
			'post_types' => $this->post_type_choices(),
			'taxonomies' => $this->taxonomy_choices(),
		);
	}

	private function page_state(): ?array {
		$id   = (int) self::settings()['page_id'];
		$page = $id ? get_post( $id ) : null;
		if ( ! $page || 'trash' === $page->post_status || 'page' !== $page->post_type ) {
			return null;
		}
		$view = 'publish' === $page->post_status ? get_permalink( $page ) : get_preview_post_link( $page );
		return array(
			'id'       => (int) $page->ID,
			'title'    => get_the_title( $page ),
			'status'   => $page->post_status,
			'edit_url' => (string) get_edit_post_link( $page->ID, 'raw' ),
			'view_url' => (string) $view,
		);
	}

	private function post_type_choices(): array {
		$out = array();
		// Visitor-facing content only: builder libraries and similar internal
		// types are public but hidden from menus/search or have nothing published.
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( 'attachment' !== $type->name && empty( $type->exclude_from_search ) && ! empty( $type->show_in_nav_menus )
				&& is_post_type_viewable( $type ) && $this->has_published( $type->name ) ) {
				$out[] = array(
					'name'  => $type->name,
					'label' => $type->labels->name,
				);
			}
		}
		return $out;
	}

	/** Types with nothing published (e.g. builder-internal types) aren't offered. */
	private function has_published( string $post_type ): bool {
		$counts = wp_count_posts( $post_type );
		return ! empty( $counts->publish );
	}

	private function taxonomy_choices(): array {
		$out = array();
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
			if ( 'post_format' !== $tax->name ) {
				$out[] = array(
					'name'  => $tax->name,
					'label' => $tax->labels->name,
				);
			}
		}
		return $out;
	}
}

Digispot_Html_Sitemap::instance()->boot();
