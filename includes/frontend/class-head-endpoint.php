<?php
/**
 * REST routes for head output (namespace digispot-ai/v1):
 *
 *  GET  /head/compat       theme, head owner, Title rewrite, builders, page cache, headless
 *  POST /head/compat       { title_rewrite?: bool, headless?: bool }
 *  POST /head/purge-cache  { post_id?: int }  clear one page or the whole page cache
 *  GET  /head?url=…        headless: SEO head for a public URL on this site. Registered only
 *                          when the owner turns it on (option digispot_headless_head); public,
 *                          returns only what the page's public HTML already contains.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-rendered-meta.php';

final class Digispot_Head_Endpoint {

	const NS              = 'digispot-ai/v1';
	const OPTION_HEADLESS = 'digispot_headless_head';
	const CACHE_GROUP     = 'digispot_head';

	public static function register_routes(): void {
		if ( self::headless_enabled() ) {
			add_action( 'digispot_cache_purged', array( __CLASS__, 'invalidate_cache' ), 10, 2 );
		}

		register_rest_route(
			self::NS,
			'/head/compat',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_compat' ),
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'save_compat' ),
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
					'args'                => array(
						'title_rewrite' => array(
							'type'     => 'boolean',
							'required' => false,
						),
						'headless'      => array(
							'type'     => 'boolean',
							'required' => false,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/head/purge-cache',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'purge_cache' ),
				'permission_callback' => array( __CLASS__, 'can_manage_seo' ),
				'args'                => array(
					'post_id' => array(
						'type'              => 'integer',
						'required'          => false,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		if ( self::headless_enabled() ) {
			register_rest_route(
				self::NS,
				'/head',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_head' ),
					'permission_callback' => '__return_true', // Public by design when switched on.
					'args'                => array(
						'url' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'esc_url_raw',
						),
					),
				)
			);
		}
	}

	public static function can_manage_seo(): bool {
		return ( new Digispot_Role_Manager() )->can_manage_seo();
	}

	public static function headless_enabled(): bool {
		return (bool) get_option( self::OPTION_HEADLESS, false );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_compat() {
		try {
			return rest_ensure_response( self::compat_payload() );
		} catch ( \Throwable $e ) {
			return new WP_Error( 'digispot_head_compat_failed', __( 'Couldn\'t load theme details. Please try again.', 'digispot-ai' ), array( 'status' => 500 ) );
		}
	}

	/**
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_compat( $request ) {
		try {
			$purged = null;
			if ( null !== $request->get_param( 'title_rewrite' ) ) {
				$on      = rest_sanitize_boolean( $request->get_param( 'title_rewrite' ) );
				$changed = Digispot_Theme_Compat::title_rewrite_enabled() !== $on;
				Digispot_Theme_Compat::set_title_rewrite( $on ); // Clears all page caches when it changes.
				if ( $changed ) {
					$purged = (int) get_option( Digispot_Cache_Purger::OPTION_LAST_PURGE, 0 );
				}
			}
			if ( null !== $request->get_param( 'headless' ) ) {
				update_option( self::OPTION_HEADLESS, rest_sanitize_boolean( $request->get_param( 'headless' ) ) ? 1 : 0, true );
			}
			$payload                 = self::compat_payload();
			$payload['cache_purged'] = null !== $purged;
			return rest_ensure_response( $payload );
		} catch ( \Throwable $e ) {
			return new WP_Error( 'digispot_head_compat_save_failed', __( 'Couldn\'t save these settings. Please try again.', 'digispot-ai' ), array( 'status' => 500 ) );
		}
	}

	/**
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public static function purge_cache( $request ) {
		$post_id = (int) $request->get_param( 'post_id' );
		try {
			if ( $post_id > 0 ) {
				if ( ! get_post( $post_id ) ) {
					return new WP_Error( 'digispot_not_found', __( 'That page no longer exists.', 'digispot-ai' ), array( 'status' => 404 ) );
				}
				if ( ! Digispot_Role_Manager::can_edit_post_seo( $post_id ) ) {
					return new WP_Error( 'digispot_forbidden', __( 'You can\'t change this page.', 'digispot-ai' ), array( 'status' => 403 ) );
				}
				$r = Digispot_Cache_Purger::purge_post( $post_id );
				return rest_ensure_response(
					array(
						'scope'        => 'post',
						'post_id'      => $post_id,
						'vendors'      => $r['vendors'],
						'vendor_names' => Digispot_Cache_Purger::names( $r['vendors'] ),
						'purged_at'    => time(),
					)
				);
			}
			// Whole-site purge is a settings-level action, not a per-page editing one.
			if ( ! Digispot_Role_Manager::rest_can_manage_settings() ) {
				return new WP_Error( 'digispot_forbidden', __( 'You can\'t change site-wide settings.', 'digispot-ai' ), array( 'status' => 403 ) );
			}
			$r = Digispot_Cache_Purger::purge_all();
			return rest_ensure_response(
				array(
					'scope'        => 'all',
					'vendors'      => $r['vendors'],
					'vendor_names' => Digispot_Cache_Purger::names( $r['vendors'] ),
					'purged_at'    => $r['purged_at'],
				)
			);
		} catch ( \Throwable $e ) {
			return new WP_Error( 'digispot_purge_failed', __( 'Couldn\'t clear the page cache. Please try again.', 'digispot-ai' ), array( 'status' => 500 ) );
		}
	}

	/**
	 * Headless: resolve a URL on this site as an anonymous visitor would and
	 * return its SEO head.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_head( $request ) {
		$url  = (string) $request->get_param( 'url' );
		$path = self::same_site_path( $url );
		if ( null === $path ) {
			return new WP_Error( 'invalid_url', __( 'Use a full address on this site, for example https://example.com/about/.', 'digispot-ai' ), array( 'status' => 400 ) );
		}

		// Short-lived object cache keyed on the path: a decoupled front end asks
		// for the same handful of URLs repeatedly, and this build costs a whole
		// extra main-query resolution. A no-op on sites with no persistent object
		// cache (get/set just miss every time).
		$cache_key = 'head_' . md5( $path );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			$response = rest_ensure_response( $cached );
			$response->header( 'Cache-Control', 'public, max-age=300' );
			return $response;
		}

		try {
			$resolved = self::with_front_query(
				$path,
				function () use ( $url ) {
					global $wp_query;
					if ( $wp_query->is_singular() ) {
						$post = $wp_query->get_queried_object();
						if ( ! $post instanceof WP_Post || post_password_required( $post ) || ! is_post_type_viewable( $post->post_type ) || ! self::is_publicly_viewable( $post ) ) {
							return new WP_Error( 'not_public', __( 'That page isn\'t public.', 'digispot-ai' ), array( 'status' => 404 ) );
						}
					}
					$context = Digispot_Head_Context::current();
					$html    = Digispot_Head_Manager::instance()->render_head_html( $context );
					$meta    = Digispot_Rendered_Meta::from_html( $html );
					return array(
						'url'     => $url,
						'context' => array(
							'type'      => $context->type(),
							'object_id' => $context->object_id(),
							'paged'     => $context->paged(),
						),
						'tags'    => array(
							'title'       => $meta['title'],
							'description' => $meta['description'],
							'canonical'   => $meta['canonical'],
							'robots'      => $meta['robots'],
						),
						'html'    => $html,
					);
				}
			);
		} catch ( \Throwable $e ) {
			return new WP_Error( 'digispot_head_failed', __( 'Couldn\'t build the SEO tags for that address.', 'digispot-ai' ), array( 'status' => 500 ) );
		}

		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		wp_cache_set( $cache_key, $resolved, self::CACHE_GROUP, 5 * MINUTE_IN_SECONDS );
		$response = rest_ensure_response( $resolved );
		$response->header( 'Cache-Control', 'public, max-age=300' );
		return $response;
	}

	/**
	 * Keep the headless cache from serving a page's old tags for its 5-minute
	 * window right after Digispot changes it.
	 *
	 * @param string     $scope  'post', 'url' or 'all'.
	 * @param int|string $target Post id, URL, or '' for 'all'.
	 */
	public static function invalidate_cache( string $scope, $target ): void {
		if ( 'post' === $scope && is_numeric( $target ) ) {
			$url = get_permalink( (int) $target );
			if ( $url ) {
				$path = self::same_site_path( (string) $url );
				if ( null !== $path ) {
					wp_cache_delete( 'head_' . md5( $path ), self::CACHE_GROUP );
				}
			}
		}
		// 'all' (site-wide purge, e.g. Title rewrite toggled): the 5-minute TTL
		// on each cached path is short enough that a full-group flush isn't
		// worth a backend-specific implementation here.
	}

	/**
	 * Whether a queried singular object is something the public would see:
	 * published, or an attachment ('inherit' status) whose parent post is
	 * published (attachments never get their own 'publish' status).
	 */
	private static function is_publicly_viewable( WP_Post $post ): bool {
		if ( 'publish' === $post->post_status ) {
			return true;
		}
		if ( 'attachment' === $post->post_type && 'inherit' === $post->post_status ) {
			return 0 === (int) $post->post_parent || 'publish' === get_post_status( $post->post_parent );
		}
		return false;
	}

	// ------------------------------------------------------------------

	private static function compat_payload(): array {
		$payload          = Digispot_Theme_Compat::detect();
		$last             = (int) get_option( Digispot_Cache_Purger::OPTION_LAST_PURGE, 0 );
		$payload['cache'] = array(
			'vendors'    => Digispot_Cache_Purger::detect(),
			'last_purge' => $last > 0 ? $last : null,
		);
		$payload['headless'] = array(
			'enabled' => self::headless_enabled(),
			'url'     => rest_url( self::NS . '/head' ) . '?url=',
		);
		return $payload;
	}

	/**
	 * Path + query of $url when it is an absolute http(s) URL on this site's host.
	 */
	private static function same_site_path( string $url ): ?string {
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return null;
		}
		$host_ok = strtolower( $parts['host'] ) === strtolower( (string) ( $home['host'] ?? '' ) )
			&& (int) ( $parts['port'] ?? 0 ) === (int) ( $home['port'] ?? 0 );
		if ( ! $host_ok ) {
			return null;
		}
		return ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	}

	/**
	 * Run $callback with WordPress's main query set up for $path as an
	 * anonymous front-end visitor, then restore everything.
	 *
	 * @return mixed Whatever $callback returns.
	 */
	private static function with_front_query( string $path, callable $callback ) {
		global $wp, $wp_query, $wp_the_query, $post;

		$saved = array(
			'wp'           => $wp,
			'wp_query'     => $wp_query,
			'wp_the_query' => $wp_the_query,
			'post'         => $post,
			'user'         => get_current_user_id(),
			'uri'          => $_SERVER['REQUEST_URI'] ?? null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			'path_info'    => $_SERVER['PATH_INFO'] ?? null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			'get'          => $_GET, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		);

		try {
			wp_set_current_user( 0 ); // What a visitor sees: no private posts, no previews.
			$query_string = (string) wp_parse_url( $path, PHP_URL_QUERY );
			$get          = array();
			wp_parse_str( $query_string, $get );
			unset( $get['preview'], $get['preview_id'], $get['preview_nonce'] );
			$_GET                   = $get; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$_SERVER['REQUEST_URI'] = $path;
			unset( $_SERVER['PATH_INFO'] );

			$wp_the_query = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$wp_query     = $wp_the_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$wp           = new WP(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$wp->parse_request();
			$wp->query_posts();
			if ( ! $wp_query->is_404() && ! $wp_query->have_posts() && ( $wp_query->is_singular() || $wp_query->is_paged() ) ) {
				$wp_query->set_404();
			}
			$wp->register_globals();
			Digispot_Head_Context::reset();

			return $callback();
		} finally {
			Digispot_Head_Context::reset();
			$wp           = $saved['wp']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$wp_query     = $saved['wp_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$wp_the_query = $saved['wp_the_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$post         = $saved['post']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$_GET         = $saved['get']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( null === $saved['uri'] ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $saved['uri'];
			}
			if ( null !== $saved['path_info'] ) {
				$_SERVER['PATH_INFO'] = $saved['path_info'];
			}
			wp_set_current_user( $saved['user'] );
		}
	}
}
