<?php
/**
 * Optional removal of the /category/ prefix from category links (crawl
 * cleanup switch `category_base`, off by default).
 *
 * - Category links drop the prefix: /category/treatments/implants/ →
 *   /treatments/implants/. Old prefixed URLs 301 to the new ones.
 * - A category whose path is already used by a page or post keeps the prefix
 *   (listed on the Crawl cleanup tab) instead of hiding that page.
 * - Refuses on plain permalinks and above MAX_TERMS categories; rules are
 *   built only when rewrite rules are flushed, never per request.
 * - Rules left behind after the switch, the module or the plugin is turned
 *   off are flushed on the next admin page load; deactivation deletes the
 *   stored rules.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Digispot_Category_Base {

	const MAX_TERMS       = 2000;
	const QUERY_VAR       = 'digispot_cat_redirect';
	const CONFLICT_OPTION = 'digispot_category_base_conflicts';
	/** '1' when the site has more than MAX_TERMS categories; refreshed at flush and on the admin screen. */
	const TOO_MANY_OPTION = 'digispot_category_base_too_many';

	/** @var self|null */
	private static $instance = null;

	/** @var bool */
	private $hooked = false;

	/** @var array<string,int>|null path => colliding post id (per request) */
	private $conflicts = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	/** Hooks that run whether or not the prefix removal is on. */
	public static function bootstrap(): void {
		$self = self::instance();
		add_action( 'init', array( $self, 'sync' ), 5 );
		add_action( 'admin_init', array( $self, 'flush_stale_rules' ), 5 );
		// Always on, so rules left from an active period never fall through
		// to the home page: an inactive request maps to the category archive.
		add_filter( 'query_vars', array( $self, 'query_vars' ) );
		add_filter( 'request', array( $self, 'handle_request' ) );
		// Module switched on/off: rebuild the rules in this same request.
		add_action( 'update_option_digispot_enabled_modules', array( $self, 'rebuild_now' ), 10, 0 );
		add_action( 'add_option_digispot_enabled_modules', array( $self, 'rebuild_now' ), 10, 0 );
		foreach ( array( 'created_category', 'edited_category', 'delete_category' ) as $hook ) {
			add_action( $hook, array( $self, 'request_flush' ) );
		}
		add_action( 'save_post_page', array( $self, 'maybe_flush_for_post' ), 10, 2 );
		add_action( 'save_post_post', array( $self, 'maybe_flush_for_post' ), 10, 2 );
	}

	/** Re-evaluate and rebuild rewrite rules immediately. */
	public function rebuild_now(): void {
		$this->sync();
		flush_rewrite_rules( false );
	}

	/**
	 * Empty when the prefix can be removed on this site, else why not.
	 * Per request this reads stored state only; `$fresh` (admin screen, save)
	 * counts categories and stores the answer.
	 */
	public function unavailable_reason( bool $fresh = false ): string {
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return __( 'Turn on pretty permalinks first.', 'digispot-ai' );
		}
		$too_many = get_option( self::TOO_MANY_OPTION, null );
		if ( $fresh || null === $too_many ) {
			$count    = wp_count_terms(
				array(
					'taxonomy'   => 'category',
					'hide_empty' => false,
				)
			);
			$too_many = ( ! is_wp_error( $count ) && (int) $count > self::MAX_TERMS ) ? '1' : '0';
			update_option( self::TOO_MANY_OPTION, $too_many, true );
		}
		if ( '1' === (string) $too_many ) {
			return __( 'Your site has more than 2,000 categories, so the prefix can\'t be removed safely.', 'digispot-ai' );
		}
		return '';
	}

	/** Switch on, module on, no other SEO plugin, and the site supports it. */
	public function is_active(): bool {
		if ( ! function_exists( 'digispot_module_enabled' ) || ! digispot_module_enabled( 'crawl_cleanup' ) ) {
			return false;
		}
		if ( digispot_other_seo_plugin_active() ) {
			return false;
		}
		$settings = Digispot_Crawl_Cleanup::settings();
		return ! empty( $settings['category_base'] ) && '' === $this->unavailable_reason();
	}

	/** Add or remove the filters to match the current setting. */
	public function sync(): void {
		$this->conflicts = null;
		$active          = $this->is_active();
		if ( $active && ! $this->hooked ) {
			add_filter( 'category_rewrite_rules', array( $this, 'rewrite_rules' ) );
			add_filter( 'term_link', array( $this, 'term_link' ), 10, 3 );
			$this->hooked = true;
		} elseif ( ! $active && $this->hooked ) {
			remove_filter( 'category_rewrite_rules', array( $this, 'rewrite_rules' ) );
			remove_filter( 'term_link', array( $this, 'term_link' ), 10 );
			$this->hooked = false;
		}
	}

	public function request_flush(): void {
		update_option( 'digispot_ai_flush_rewrite_rules', true );
	}

	/** A new or renamed page or post may now share a category's address. */
	public function maybe_flush_for_post( $post_id, $post ): void {
		if ( $post instanceof WP_Post && $this->hooked && get_term_by( 'slug', $post->post_name, 'category' ) ) {
			$this->request_flush();
		}
	}

	/** Our rules are still stored but the feature is off → rebuild them. */
	public function flush_stale_rules(): void {
		if ( $this->hooked ) {
			return;
		}
		$rules = get_option( 'rewrite_rules' );
		if ( is_array( $rules ) && false !== strpos( implode( ' ', $rules ), self::QUERY_VAR . '=' ) ) {
			flush_rewrite_rules( false );
		}
	}

	// ------------------------------------------------------------------
	// Rewrite + routing
	// ------------------------------------------------------------------

	/**
	 * Replace the category rules: prefix-free rules for every category that
	 * doesn't collide with a page, the stock prefixed rules for those that do,
	 * and a catch-all on the old prefix that redirects.
	 */
	public function rewrite_rules( $rules ) {
		$prefix     = preg_quote( $this->old_prefix(), '#' );
		$pagination = preg_quote( $GLOBALS['wp_rewrite']->pagination_base ?? 'page', '#' );
		$conflicts  = $this->conflicts( true );
		$top        = array();
		$free       = array();
		$paths      = $this->category_paths();
		update_option( self::TOO_MANY_OPTION, count( $paths ) > self::MAX_TERMS ? '1' : '0', true );

		foreach ( $paths as $path ) {
			// Slugs with non-ASCII letters are stored as lowercase %xx; browsers may send uppercase.
			$quoted = '(?i:' . preg_quote( $path, '#' ) . ')';
			if ( isset( $conflicts[ $path ] ) ) {
				$top += $this->rules_for( $prefix . '(' . $quoted . ')', $pagination );
			} else {
				$free += $this->rules_for( '(' . $quoted . ')', $pagination );
			}
		}
		$catch_all = array( $prefix . '(.+?)/?$' => 'index.php?' . self::QUERY_VAR . '=$matches[1]' );

		return $top + $free + $catch_all;
	}

	private function rules_for( string $pattern, string $pagination ): array {
		return array(
			$pattern . '/(?:feed/)?(feed|rdf|rss|rss2|atom)/?$' => 'index.php?category_name=$matches[1]&feed=$matches[2]',
			$pattern . '/' . $pagination . '/?([0-9]{1,})/?$'  => 'index.php?category_name=$matches[1]&paged=$matches[2]',
			$pattern . '/?$'                                    => 'index.php?category_name=$matches[1]',
		);
	}

	public function query_vars( $vars ) {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * Old /category/… URL → 301 to the prefix-free address. When the feature
	 * is off but its catch-all rule is still stored, route to the category
	 * archive (never the home page) until the rules are rebuilt.
	 */
	public function handle_request( $query_vars ) {
		if ( empty( $query_vars[ self::QUERY_VAR ] ) ) {
			return $query_vars;
		}
		$requested  = strtolower( trim( (string) $query_vars[ self::QUERY_VAR ], '/' ) );
		$pagination = $GLOBALS['wp_rewrite']->pagination_base ?? 'page';
		$path       = $requested;
		$suffix     = '';
		$extra      = array();
		if ( preg_match( '#^(.+?)/(?:(?:feed/)?(feed|rdf|rss|rss2|atom)|' . preg_quote( $pagination, '#' ) . '/([0-9]+))$#', $requested, $m ) ) {
			$path   = $m[1];
			$suffix = substr( $requested, strlen( $path ) );
			$extra  = ! empty( $m[2] ) ? array( 'feed' => $m[2] ) : array( 'paged' => (int) $m[3] );
		}
		if ( $this->hooked && ! isset( $this->conflicts()[ $path ] ) && get_category_by_path( $path, true ) ) {
			wp_safe_redirect( home_url( user_trailingslashit( $path . $suffix, 'category' ) ), 301, 'Digispot AI' );
			exit;
		}
		// Unknown category (404), a colliding one, or the feature is off.
		return array( 'category_name' => $path ) + $extra;
	}

	/** Drop the prefix from category links, only at the start of the URL. */
	public function term_link( $url, $term, $taxonomy ) {
		if ( 'category' !== $taxonomy || ! is_string( $url ) ) {
			return $url;
		}
		$old = trailingslashit( home_url() ) . $this->old_prefix();
		if ( 0 !== strpos( $url, $old ) ) {
			return $url;
		}
		$path = trim( substr( $url, strlen( $old ) ), '/' );
		if ( isset( $this->conflicts()[ $path ] ) ) {
			return $url;
		}
		return trailingslashit( home_url() ) . substr( $url, strlen( $old ) );
	}

	// ------------------------------------------------------------------
	// Conflicts
	// ------------------------------------------------------------------

	/**
	 * Category paths that a published page or post already answers.
	 * Computed at flush time and stored (tiny); reused per request.
	 *
	 * @return array<string,int> path => post id
	 */
	public function conflicts( bool $fresh = false ): array {
		if ( null !== $this->conflicts && ! $fresh ) {
			return $this->conflicts;
		}
		if ( ! $fresh ) {
			$stored = get_option( self::CONFLICT_OPTION, null );
			if ( is_array( $stored ) ) {
				$this->conflicts = $stored;
				return $stored;
			}
		}
		$this->conflicts = $this->find_conflicts();
		update_option( self::CONFLICT_OPTION, $this->conflicts, true );
		return $this->conflicts;
	}

	/** For the admin tab: [{category, path, page_id}]. Always fresh. */
	public function conflicts_for_display(): array {
		$found = $this->find_conflicts();
		$out   = array();
		foreach ( $found as $path => $post_id ) {
			$term  = get_category_by_path( $path, true );
			$out[] = array(
				'category' => $term ? $term->name : $path,
				'path'     => $path,
				'page_id'  => (int) $post_id,
			);
		}
		return $out;
	}

	/** One query: pages/posts whose slug equals a category's last segment. */
	private function find_conflicts(): array {
		global $wpdb;
		$paths = $this->category_paths();
		if ( ! $paths ) {
			return array();
		}
		$slugs = array();
		foreach ( $paths as $path ) {
			$parts                     = explode( '/', $path );
			$slugs[ end( $parts ) ] = true;
		}
		$slugs        = array_keys( $slugs );
		$placeholders = implode( ',', array_fill( 0, count( $slugs ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- placeholders built above; one bounded query at flush time.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_name FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('page','post') AND post_name IN ($placeholders)", $slugs ) );

		$lookup    = array_flip( $paths );
		$found     = array();
		$home_path = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		foreach ( (array) $rows as $row ) {
			if ( 'page' === $row->post_type ) {
				$uri = get_page_uri( (int) $row->ID );
			} else {
				// Posts: their real address, e.g. treatments/implants under /%category%/%postname%/.
				$uri = trim( (string) wp_parse_url( (string) get_permalink( (int) $row->ID ), PHP_URL_PATH ), '/' );
				if ( '' !== $home_path && 0 === strpos( $uri, $home_path . '/' ) ) {
					$uri = substr( $uri, strlen( $home_path ) + 1 );
				}
			}
			if ( is_string( $uri ) && isset( $lookup[ $uri ] ) ) {
				$found[ $uri ] = (int) $row->ID;
			}
		}
		return $found;
	}

	/** Every category's full slug path, e.g. treatments/implants. */
	private function category_paths(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'number'     => self::MAX_TERMS + 1,
			)
		);
		if ( is_wp_error( $terms ) || ! $terms ) {
			return array();
		}
		$by_id = array();
		foreach ( $terms as $t ) {
			$by_id[ $t->term_id ] = $t;
		}
		$paths = array();
		foreach ( $terms as $t ) {
			$segments = array( $t->slug );
			$parent   = (int) $t->parent;
			$guard    = 0;
			while ( $parent && isset( $by_id[ $parent ] ) && $guard++ < 20 ) {
				array_unshift( $segments, $by_id[ $parent ]->slug );
				$parent = (int) $by_id[ $parent ]->parent;
			}
			$paths[] = implode( '/', $segments );
		}
		return $paths;
	}

	/** The prefix as stored in the category permastruct, e.g. "category/" or "blog/category/". */
	private function old_prefix(): string {
		global $wp_rewrite;
		$struct = $wp_rewrite instanceof WP_Rewrite ? (string) $wp_rewrite->get_extra_permastruct( 'category' ) : '';
		$pos    = strpos( $struct, '%category%' );
		$prefix = false !== $pos ? ltrim( substr( $struct, 0, $pos ), '/' ) : '';
		if ( '' === $prefix ) {
			$base   = trim( (string) get_option( 'category_base' ), '/' );
			$prefix = ( '' !== $base ? $base : 'category' ) . '/';
		}
		return $prefix;
	}
}

Digispot_Category_Base::bootstrap();
