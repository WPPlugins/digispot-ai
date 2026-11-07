<?php
/**
 * Crawl cleanup: keeps junk URLs (attachment pages, comment-reply links,
 * tracking parameters, spam searches, extra feeds and head links) away from
 * search engines, and counts how many crawler requests each rule cleaned.
 *
 * Every rule is a switch in one small autoloaded option and registers its
 * hook only when on. Nothing touches the database on a normal page view;
 * the counters are written only when a rule fires for a known crawler.
 * Steps aside entirely while another SEO plugin is active.
 *
 * REST: GET|POST /digispot-ai/v1/crawl-cleanup
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Digispot_Crawl_Cleanup {

	const OPTION        = 'digispot_crawl_cleanup';
	const COUNTS_OPTION = 'digispot_crawl_cleanup_counts';
	const COUNT_DAYS    = 14;
	const MAX_PARAMS    = 20;

	/** @var array<int, array{0:string,1:string[]}> Counts waiting for flush_counts(). */
	private static $pending = array();

	const DEFAULTS = array(
		'attachment_redirect' => true,
		'replytocom'          => true,
		'strip_tracking'      => false,
		'tracking_params'     => array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id', 'gclid', 'fbclid', 'msclkid', 'dclid', 'gbraid', 'wbraid', 'twclid', 'mc_cid', 'mc_eid', '_ga', '_gl', 'igshid', 'yclid' ),
		'feed_noindex'        => false,
		'feed_links_extra'    => false,
		'head_cleanup'        => false,
		'rest_link'           => false,
		'oembed_links'        => false,
		'search_guard'        => false,
		'search_max_length'   => 100,
		'search_block_emoji'  => true,
		'search_block_links'  => true,
		'category_base'       => false,
	);

	/** Query args WordPress (or a shop) needs; never removable as "tracking". */
	const RESERVED_PARAMS = array( 's', 'p', 'page_id', 'paged', 'page', 'cpage', 'preview', 'preview_id', 'preview_nonce', 'replytocom', 'add-to-cart', 'orderby', 'order', 'post_type', 'lang' );

	/** Rules whose counts the admin screen shows. */
	const COUNTED_RULES = array( 'attachment', 'replytocom', 'tracking', 'search_blocked' );

	/** @var self|null */
	private static $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	/**
	 * Current settings merged over the defaults (1.0.0 sites have no option).
	 */
	public static function settings(): array {
		$saved = get_option( self::OPTION, array() );
		$out   = wp_parse_args( is_array( $saved ) ? $saved : array(), self::DEFAULTS );
		if ( ! is_array( $out['tracking_params'] ) ) {
			$out['tracking_params'] = self::DEFAULTS['tracking_params'];
		}
		return $out;
	}

	/** Called from Digispot_AI::run() when the crawl_cleanup module is on. */
	public function init(): void {
		add_action( 'init', array( $this, 'wire' ), 5 );
	}

	/**
	 * Register only the rules that are switched on. Another SEO plugin owns
	 * these jobs when it is active, so nothing is registered then.
	 */
	public function wire(): void {
		if ( is_admin() || digispot_other_seo_plugin_active() ) {
			return;
		}
		$s = self::settings();

		if ( $s['attachment_redirect'] ) {
			add_action( 'template_redirect', array( $this, 'redirect_attachment' ), 2 );
		}
		if ( $s['replytocom'] ) {
			add_filter( 'comment_reply_link', array( $this, 'reply_link_to_anchor' ), 10, 1 );
			add_action( 'template_redirect', array( $this, 'redirect_replytocom' ), 2 );
		}
		if ( $s['strip_tracking'] ) {
			add_action( 'template_redirect', array( $this, 'strip_tracking' ), 2 );
		}
		if ( $s['feed_noindex'] ) {
			add_action( 'template_redirect', array( $this, 'feed_noindex_header' ), 2 );
		}
		if ( $s['feed_links_extra'] ) {
			remove_action( 'wp_head', 'feed_links_extra', 3 );
		}
		if ( $s['head_cleanup'] ) {
			remove_action( 'wp_head', 'rsd_link' );
			remove_action( 'wp_head', 'wlwmanifest_link' );
			remove_action( 'wp_head', 'wp_generator' );
			add_filter( 'the_generator', '__return_empty_string' );
			remove_action( 'wp_head', 'wp_shortlink_wp_head', 10 );
			remove_action( 'template_redirect', 'wp_shortlink_header', 11 );
		}
		if ( $s['rest_link'] ) {
			remove_action( 'wp_head', 'rest_output_link_wp_head', 10 );
			remove_action( 'template_redirect', 'rest_output_link_header', 11 );
		}
		if ( $s['oembed_links'] ) {
			remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
		}
		if ( $s['search_guard'] ) {
			Digispot_Search_Guard::instance()->register( $s );
		}
	}

	// ------------------------------------------------------------------
	// Rules
	// ------------------------------------------------------------------

	/** Attachment page → its published parent post, else the file itself. */
	public function redirect_attachment(): void {
		if ( ! is_attachment() ) {
			return;
		}
		$attachment = get_queried_object();
		if ( ! $attachment instanceof WP_Post ) {
			return;
		}
		$parent = $attachment->post_parent ? get_post( $attachment->post_parent ) : null;
		if ( $parent && 'publish' === $parent->post_status && is_post_type_viewable( $parent->post_type ) ) {
			$target = get_permalink( $parent );
			if ( $target ) {
				$this->count( 'attachment' );
				wp_safe_redirect( $target, 301, 'Digispot AI' );
				exit;
			}
		}
		$file = wp_get_attachment_url( $attachment->ID );
		if ( $file ) {
			$this->count( 'attachment' );
			// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- target is this site's uploads URL, which may live on an offload/CDN host.
			wp_redirect( $file, 301, 'Digispot AI' );
			exit;
		}
	}

	/** Reply links point at the comment instead of a ?replytocom= duplicate URL. */
	public function reply_link_to_anchor( $link ) {
		if ( ! is_string( $link ) || false === strpos( $link, 'replytocom=' ) ) {
			return $link;
		}
		// Without the comment-reply script the ?replytocom= link is the only
		// way to reply to a comment, so leave it working. Block themes enqueue
		// the script later, while rendering the comment form (threaded comments on).
		$script_coming = wp_is_block_theme() && get_option( 'thread_comments' );
		if ( ! wp_script_is( 'comment-reply', 'enqueued' ) && ! $script_coming ) {
			return $link;
		}
		return (string) preg_replace( '#href=([\'"])[^\'"]*?replytocom=(\d+)[^\'"]*\1#', 'href="#comment-$2"', $link );
	}

	/** Old ?replytocom=N links → the post, scrolled to the comment. */
	public function redirect_replytocom(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect of a public URL.
		if ( ! isset( $_GET['replytocom'] ) || ! is_singular() ) {
			return;
		}
		// Only crawlers are sent to the comment. A visitor on a ?replytocom=
		// link is replying (it is the no-JavaScript reply path, which the link
		// filter above keeps), so the reply form must stay where it is.
		if ( ! function_exists( 'digispot_match_crawler' ) && file_exists( DIGISPOT_AI_PLUGIN_DIR . 'includes/crawl-log/crawler-dictionary.php' ) ) {
			require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/crawl-log/crawler-dictionary.php';
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( ! function_exists( 'digispot_match_crawler' ) || null === digispot_match_crawler( $ua ) ) {
			return;
		}
		$comment_id = absint( wp_unslash( $_GET['replytocom'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$permalink  = get_permalink( get_queried_object_id() );
		if ( ! $comment_id || ! $permalink ) {
			return;
		}
		$args = $this->query_args_without( array( 'replytocom' ) );
		$this->count( 'replytocom' );
		wp_safe_redirect( $this->with_query( $permalink, $args ) . '#comment-' . $comment_id, 301, 'Digispot AI' );
		exit;
	}

	/** Drop listed tracking parameters with a 301 to the clean URL. */
	public function strip_tracking(): void {
		if ( empty( $_GET ) || is_user_logged_in() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return;
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI )
			|| is_robots() || is_feed() || is_preview() || is_404() ) {
			return;
		}
		// Shops: carts and checkouts can rely on campaign parameters.
		if ( ( function_exists( 'is_cart' ) && is_cart() ) || ( function_exists( 'is_checkout' ) && is_checkout() ) || ( function_exists( 'is_account_page' ) && is_account_page() ) ) {
			return;
		}

		$listed   = array_map( 'strtolower', (array) self::settings()['tracking_params'] );
		$prefixed = in_array( true, array_map( static fn( $p ) => 0 === strpos( $p, 'utm_' ), $listed ), true );
		$removed  = array();
		foreach ( array_keys( $_GET ) as $key ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$lower = strtolower( (string) $key );
			if ( in_array( $lower, $listed, true ) || ( $prefixed && 0 === strpos( $lower, 'utm_' ) ) ) {
				$removed[] = (string) $key;
			}
		}
		if ( ! $removed ) {
			return;
		}

		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '/';
		$home = wp_parse_url( home_url( '/' ) );
		$base = ( $home['scheme'] ?? 'http' ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );

		$this->count( 'tracking', $removed );
		wp_safe_redirect( $this->with_query( $base . ( '' !== $path ? $path : '/' ), $this->query_args_without( $removed ) ), 301, 'Digispot AI' );
		exit;
	}

	/** Feeds stay crawlable for readers but out of search results. */
	public function feed_noindex_header(): void {
		if ( is_feed() && ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, follow', true );
		}
	}

	// ------------------------------------------------------------------
	// Counters (crawler requests only)
	// ------------------------------------------------------------------

	/**
	 * Count a cleaned request when it came from a known crawler (once per
	 * request, plus each parameter it removed). Never throws: a failed write
	 * must not stop the redirect that follows.
	 *
	 * @param string   $rule   attachment|replytocom|tracking|search_blocked.
	 * @param string[] $params Tracking parameters removed by this request.
	 */
	public function count( string $rule, array $params = array() ): void {
		try {
			$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
			if ( ! function_exists( 'digispot_match_crawler' ) || null === digispot_match_crawler( $ua ) ) {
				return;
			}
			// Buffered: the redirect goes out first and one write lands on shutdown.
			if ( ! self::$pending ) {
				add_action( 'shutdown', array( __CLASS__, 'flush_counts' ) );
			}
			self::$pending[] = array( $rule, $params );
		} catch ( \Throwable $e ) {
			if ( class_exists( 'Digispot_Logger' ) ) {
				Digispot_Logger::error( 'Crawl cleanup counter failed: ' . $e->getMessage() );
			}
		}
	}

	/**
	 * Add this request's counts to the stored counters in one write, read
	 * fresh from the database just before (shortest window for a concurrent
	 * crawler hit to be lost).
	 */
	public static function flush_counts(): void {
		$pending       = self::$pending;
		self::$pending = array();
		if ( ! $pending ) {
			return;
		}
		try {
			wp_cache_delete( self::COUNTS_OPTION, 'options' );
			$counts = self::counts();
			$day    = current_time( 'Y-m-d' );
			foreach ( $pending as list( $rule, $params ) ) {
				$counts['days'][ $day ][ $rule ] = (int) ( $counts['days'][ $day ][ $rule ] ?? 0 ) + 1;
				foreach ( $params as $param ) {
					$key                      = substr( strtolower( (string) $param ), 0, 40 );
					$counts['params'][ $key ] = (int) ( $counts['params'][ $key ] ?? 0 ) + 1;
				}
			}

			// Keep the last COUNT_DAYS days only.
			$cutoff = gmdate( 'Y-m-d', strtotime( $day . ' -' . ( self::COUNT_DAYS - 1 ) . ' days' ) );
			foreach ( array_keys( $counts['days'] ) as $d ) {
				if ( $d < $cutoff ) {
					unset( $counts['days'][ $d ] );
				}
			}
			if ( $counts['params'] ) {
				arsort( $counts['params'] );
				$counts['params'] = array_slice( $counts['params'], 0, self::MAX_PARAMS, true );
			}
			update_option( self::COUNTS_OPTION, $counts, false );
		} catch ( \Throwable $e ) {
			if ( class_exists( 'Digispot_Logger' ) ) {
				Digispot_Logger::error( 'Crawl cleanup counter failed: ' . $e->getMessage() );
			}
		}
	}

	/** Stored counters, normalised. */
	public static function counts(): array {
		$c = get_option( self::COUNTS_OPTION, array() );
		$c = is_array( $c ) ? $c : array();
		return array(
			'days'   => isset( $c['days'] ) && is_array( $c['days'] ) ? $c['days'] : array(),
			'params' => isset( $c['params'] ) && is_array( $c['params'] ) ? $c['params'] : array(),
		);
	}

	// ------------------------------------------------------------------
	// REST
	// ------------------------------------------------------------------

	public static function register_routes(): void {
		register_rest_route(
			'digispot-ai/v1',
			'/crawl-cleanup',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'rest_get' ),
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'rest_save' ),
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
				),
			)
		);
	}

	public static function rest_get(): WP_REST_Response {
		return rest_ensure_response( self::state() );
	}

	/**
	 * POST { settings: { …partial } }. Validates everything before saving
	 * anything; a bad value returns 400 with a message the owner can act on.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_save( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_body_params();
		}
		$patch = isset( $params['settings'] ) && is_array( $params['settings'] ) ? $params['settings'] : null;
		if ( null === $patch ) {
			return new WP_Error( 'digispot_invalid_settings', __( 'Nothing to save.', 'digispot-ai' ), array( 'status' => 400 ) );
		}

		$current = self::settings();
		$next    = $current;

		foreach ( self::DEFAULTS as $key => $default ) {
			if ( ! array_key_exists( $key, $patch ) ) {
				continue;
			}
			$value = $patch[ $key ];
			if ( is_bool( $default ) ) {
				$next[ $key ] = rest_sanitize_boolean( $value );
			} elseif ( 'search_max_length' === $key ) {
				$next[ $key ] = max( 20, min( 500, absint( $value ) ) );
			} elseif ( 'tracking_params' === $key ) {
				$clean = self::validate_params( $value );
				if ( is_wp_error( $clean ) ) {
					return $clean;
				}
				$next[ $key ] = $clean;
			}
		}

		$category_changed = (bool) $next['category_base'] !== (bool) $current['category_base'];
		if ( $category_changed && $next['category_base'] && class_exists( 'Digispot_Category_Base' ) ) {
			$reason = Digispot_Category_Base::instance()->unavailable_reason( true );
			if ( '' !== $reason ) {
				return new WP_Error( 'digispot_category_base_unavailable', $reason, array( 'status' => 400 ) );
			}
		}

		update_option( self::OPTION, $next, true );

		if ( $category_changed && class_exists( 'Digispot_Category_Base' ) ) {
			Digispot_Category_Base::instance()->sync();
			flush_rewrite_rules( false );
			// Category links changed: rebuild the sitemaps that list them.
			do_action( 'digispot_ai_settings_updated', array( 'category_base' => $next['category_base'] ) );
		}

		return rest_ensure_response( self::state() );
	}

	/**
	 * @param mixed $value
	 * @return array|WP_Error
	 */
	private static function validate_params( $value ) {
		if ( ! is_array( $value ) ) {
			return new WP_Error( 'digispot_invalid_params', __( 'Tracking parameters must be a list.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		$clean = array();
		foreach ( $value as $p ) {
			$p = strtolower( trim( (string) $p ) );
			if ( '' === $p ) {
				continue;
			}
			if ( ! preg_match( '/^[a-z0-9_\-]{1,40}$/', $p ) ) {
				/* translators: %s: the rejected parameter name */
				return new WP_Error( 'digispot_invalid_params', sprintf( __( '"%s" isn\'t a valid parameter name. Use letters, numbers, - and _ only.', 'digispot-ai' ), $p ), array( 'status' => 400 ) );
			}
			$clean[] = $p;
		}
		$clean = array_values( array_unique( $clean ) );
		if ( count( $clean ) > 50 ) {
			return new WP_Error( 'digispot_invalid_params', __( 'Use 50 tracking parameters or fewer.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		$reserved = array_values( array_intersect( $clean, self::RESERVED_PARAMS ) );
		if ( $reserved ) {
			return new WP_Error(
				'digispot_reserved_param',
				/* translators: %s: comma-separated parameter names */
				sprintf( __( 'These can\'t be removed because your site needs them: %s', 'digispot-ai' ), implode( ', ', $reserved ) ),
				array( 'status' => 400 )
			);
		}
		return $clean;
	}

	/** GET/POST response shape. */
	public static function state(): array {
		$counts = self::counts();
		$since  = gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' -6 days' ) );
		$week   = array_fill_keys( self::COUNTED_RULES, 0 );
		foreach ( $counts['days'] as $day => $rules ) {
			if ( $day < $since || ! is_array( $rules ) ) {
				continue;
			}
			foreach ( self::COUNTED_RULES as $rule ) {
				$week[ $rule ] += (int) ( $rules[ $rule ] ?? 0 );
			}
		}
		$week['total'] = array_sum( $week );

		$params = $counts['params'];
		arsort( $params );
		$top = array();
		foreach ( array_slice( $params, 0, 10, true ) as $name => $hits ) {
			$top[] = array(
				'param' => (string) $name,
				'hits'  => (int) $hits,
			);
		}

		$category = array(
			'conflicts' => array(),
			'reason'    => '',
		);
		if ( class_exists( 'Digispot_Category_Base' ) ) {
			$cb       = Digispot_Category_Base::instance();
			$category = array(
				'conflicts' => $cb->conflicts_for_display(),
				'reason'    => $cb->unavailable_reason( true ),
			);
		}

		$other = digispot_other_seo_plugin_active();
		return array(
			'module_enabled'          => digispot_module_enabled( 'crawl_cleanup' ),
			'other_seo_plugin'        => $other ? (string) $other : '',
			'settings'                => self::settings(),
			'counts_7d'               => $week,
			'top_params'              => $top,
			'category_conflicts'      => $category['conflicts'],
			'category_base_available' => '' === $category['reason'],
			'category_base_reason'    => $category['reason'],
		);
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	/** Current query args minus the given keys (raw, unslashed). */
	private function query_args_without( array $drop ): array {
		$args = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- rebuilt into a same-site redirect URL, encoded by http_build_query().
		foreach ( $drop as $key ) {
			unset( $args[ $key ] );
		}
		return is_array( $args ) ? $args : array();
	}

	private function with_query( string $url, array $args ): string {
		// Plain permalinks already carry ?p=ID; don't repeat keys the URL has.
		$existing = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( '' !== $existing ) {
			parse_str( $existing, $have );
			$args = array_diff_key( $args, $have );
		}
		if ( ! $args ) {
			return $url;
		}
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}
}

add_action( 'rest_api_init', array( 'Digispot_Crawl_Cleanup', 'register_routes' ) );
