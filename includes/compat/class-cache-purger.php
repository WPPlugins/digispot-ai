<?php
/**
 * Page-cache purger.
 *
 * After Digispot changes something visitors see (title, description, canonical,
 * robots, social cards, schema), the page cache must drop the old copy or the
 * change never reaches visitors or search engines. This clears the touched
 * page in every common cache plugin / managed host we can detect, or the whole
 * cache for site-wide changes.
 *
 * Every vendor call is guarded by an existence check and wrapped in a Throwable
 * catch, so a vendor API change can never break a fix. Hosts can add their own
 * purge through the `digispot_cache_purge_vendors` filter or listen on the
 * `digispot_cache_purged` action.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-page-fetcher.php';

final class Digispot_Cache_Purger {

	const OPTION_LAST_PURGE = 'digispot_head_last_purge';

	/** Post meta that changes front-end output; writing one auto-purges that page. */
	const OUTPUT_META_KEYS = array(
		'_digispot_lcp_image',
		'_digispot_meta_title',
		'_digispot_meta_description',
		'_digispot_canonical_url',
		'_digispot_meta_robots',
		'_digispot_social_unified',
		'_digispot_social_cards_image',
		'_digispot_og_title',
		'_digispot_og_description',
		'_digispot_og_image',
		'_digispot_twitter_title',
		'_digispot_twitter_description',
		'_digispot_twitter_image',
		'_digispot_schema_markup',
		'_digispot_schema_fields',
		'_digispot_schema_mode',
		'_digispot_local_location',
		'_digispot_gtin',
		'_digispot_mpn',
		'_digispot_brand',
	);

	/**
	 * Subset of OUTPUT_META_KEYS that Digispot_Head_Manager itself prints
	 * (title/description/canonical/robots/social). When another SEO plugin
	 * owns the head, Digispot doesn't print these, so writing them changes
	 * nothing on the live page and there is nothing to purge for. Schema
	 * markup keys are not in this list: the schema renderer runs regardless
	 * of who owns the head.
	 */
	const HEAD_META_KEYS = array(
		'_digispot_meta_title',
		'_digispot_meta_description',
		'_digispot_canonical_url',
		'_digispot_meta_robots',
		'_digispot_social_unified',
		'_digispot_social_cards_image',
		'_digispot_og_title',
		'_digispot_og_description',
		'_digispot_og_image',
		'_digispot_twitter_title',
		'_digispot_twitter_description',
		'_digispot_twitter_image',
	);

	/** Above this many queued posts, one purge_all() replaces per-post purges. */
	const BULK_THRESHOLD = 10;

	/** @var array<int,bool> Posts queued for the shutdown purge. */
	private static $queued = array();

	/** @var array<int,bool> Posts already purged in this request. */
	private static $purged = array();

	/** @var bool */
	private static $initialised = false;

	/** @var int Nesting depth of suspend(); purging is skipped while > 0. */
	private static $suspended = 0;

	public static function init(): void {
		if ( self::$initialised ) {
			return;
		}
		self::$initialised = true;
		add_action( 'added_post_meta', array( __CLASS__, 'on_meta_write' ), 10, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_meta_write' ), 10, 3 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'on_meta_write' ), 10, 3 );
		add_action( 'shutdown', array( __CLASS__, 'flush_queue' ), 5 );
		// Settings that change the head or schema of every page: one site-wide
		// purge at the end of the request that saved them.
		foreach ( self::SITE_OPTIONS as $option ) {
			add_action( 'update_option_' . $option, array( __CLASS__, 'queue_all' ) );
			add_action( 'add_option_' . $option, array( __CLASS__, 'queue_all' ) );
		}
	}

	/** Options whose change alters every page's head or JSON-LD. */
	const SITE_OPTIONS = array( 'digispot_schema_config', 'digispot_schema_templates', 'digispot_titles_meta', 'digispot_image_attributes', 'digispot_woocommerce' );

	/** @var bool A site-wide purge is waiting for shutdown. */
	private static $queued_all = false;

	public static function queue_all(): void {
		self::$queued_all = true;
	}

	/** Queue one published post (writes outside post meta, e.g. the page-schemas table). */
	public static function queue_post( int $post_id ): void {
		if ( $post_id > 0 && 'publish' === get_post_status( $post_id ) ) {
			self::$queued[ $post_id ] = true;
		}
	}

	/**
	 * Queue a purge when output-affecting Digispot meta changes (metabox,
	 * Gutenberg sidebar, quick edit, bulk editor, CSV, importers).
	 *
	 * @param mixed $meta_ids Meta id(s).
	 * @param int   $post_id  Post id.
	 * @param mixed $meta_key Meta key.
	 */
	public static function on_meta_write( $meta_ids, $post_id, $meta_key ): void {
		if ( ! is_string( $meta_key ) || 0 !== strpos( $meta_key, '_digispot_' ) ) {
			return;
		}
		/**
		 * Filters the post meta keys whose change clears the page cache.
		 *
		 * @param string[] $keys
		 */
		$keys = (array) apply_filters( 'digispot_cache_purge_meta_keys', self::OUTPUT_META_KEYS );
		if ( ! in_array( $meta_key, $keys, true ) ) {
			return;
		}
		// Nothing to purge for a key another plugin's head prints, not ours.
		if ( in_array( $meta_key, self::HEAD_META_KEYS, true )
			&& class_exists( 'Digispot_Head_Manager' ) && ! Digispot_Head_Manager::owns_head() ) {
			return;
		}
		$post_id = (int) $post_id;
		if ( $post_id > 0 && 'publish' === get_post_status( $post_id ) ) {
			self::$queued[ $post_id ] = true;
		}
	}

	/**
	 * Suspend auto-purging (per-post and shutdown-queued) until resume(). Calls
	 * nest: an inner suspend/resume pair inside an outer one is a no-op. Callers
	 * that batch many writes (importers, bulk editor) suspend for the batch and
	 * purge once when the whole run finishes, instead of once per row.
	 */
	public static function suspend(): void {
		++self::$suspended;
	}

	public static function resume(): void {
		self::$suspended = max( 0, self::$suspended - 1 );
	}

	/**
	 * @return bool Whether purging is currently suspended (nested count > 0 or
	 *              the `digispot_cache_purge_suspended` filter says so).
	 */
	public static function is_suspended(): bool {
		return self::$suspended > 0 || apply_filters( 'digispot_cache_purge_suspended', false );
	}

	public static function flush_queue(): void {
		if ( self::$queued_all && ! self::is_suspended() ) {
			self::$queued_all = false;
			self::$queued     = array();
			self::purge_all();
			return;
		}
		$ids          = array_keys( self::$queued );
		self::$queued = array();
		if ( empty( $ids ) || self::is_suspended() ) {
			return;
		}
		// A bulk write (CSV, importer, batch fix) touches many posts in one
		// request; purging each one individually is one remote/DB round-trip
		// per post for no benefit over a single site-wide purge.
		if ( count( $ids ) > self::BULK_THRESHOLD ) {
			foreach ( $ids as $post_id ) {
				clean_post_cache( (int) $post_id );
				Digispot_Page_Fetcher::cache_forget( (int) $post_id );
				self::$purged[ (int) $post_id ] = true;
			}
			self::purge_all();
			return;
		}
		foreach ( $ids as $post_id ) {
			if ( empty( self::$purged[ $post_id ] ) ) {
				self::purge_post( (int) $post_id );
			}
		}
	}

	/**
	 * Cache plugins / hosts detected on this site.
	 *
	 * @return array<int,array{id:string,name:string,scope:string}>
	 */
	public static function detect(): array {
		$out = array();
		foreach ( self::vendors() as $vendor ) {
			if ( self::is_active( $vendor ) ) {
				$out[] = array(
					'id'    => $vendor['id'],
					'name'  => $vendor['name'],
					'scope' => isset( $vendor['post'] ) ? 'post' : 'all',
				);
			}
		}
		return $out;
	}

	/**
	 * Clear one page everywhere we can. Vendors without a per-page purge are
	 * left alone here (a single edit must not flush a whole site's cache).
	 *
	 * @return array{scope:string,post_id:int,url:string,vendors:string[]}
	 */
	public static function purge_post( int $post_id ): array {
		$url = (string) get_permalink( $post_id );

		clean_post_cache( $post_id );
		Digispot_Page_Fetcher::cache_forget( (int) $post_id );

		$ran = array();
		foreach ( self::vendors() as $vendor ) {
			if ( isset( $vendor['post'] ) && self::is_active( $vendor ) && self::call( $vendor, 'post', array( $post_id, $url ) ) ) {
				$ran[] = $vendor['id'];
			}
		}
		self::$purged[ $post_id ] = true;
		unset( self::$queued[ $post_id ] );

		/**
		 * Fires after Digispot cleared page caches.
		 *
		 * @param string     $scope   'post', 'url' or 'all'.
		 * @param int|string $target  Post id, URL, or '' for all.
		 * @param string[]   $vendors Vendor ids that were called.
		 */
		do_action( 'digispot_cache_purged', 'post', $post_id, $ran );

		return array( 'scope' => 'post', 'post_id' => $post_id, 'url' => $url, 'vendors' => $ran );
	}

	/**
	 * Clear a single URL (vendors that purge by URL only).
	 *
	 * @return array{scope:string,url:string,vendors:string[]}
	 */
	public static function purge_url( string $url ): array {
		$ran = array();
		foreach ( self::vendors() as $vendor ) {
			if ( isset( $vendor['url'] ) && self::is_active( $vendor ) && self::call( $vendor, 'url', array( $url ) ) ) {
				$ran[] = $vendor['id'];
			}
		}
		do_action( 'digispot_cache_purged', 'url', $url, $ran );
		return array( 'scope' => 'url', 'url' => $url, 'vendors' => $ran );
	}

	/**
	 * Clear the whole page cache (site-wide changes such as Title rewrite).
	 *
	 * @return array{scope:string,vendors:string[],purged_at:int}
	 */
	public static function purge_all(): array {
		$ran = array();
		foreach ( self::vendors() as $vendor ) {
			if ( isset( $vendor['all'] ) && self::is_active( $vendor ) && self::call( $vendor, 'all', array() ) ) {
				$ran[] = $vendor['id'];
			}
		}
		$now = time();
		update_option( self::OPTION_LAST_PURGE, $now, false );
		do_action( 'digispot_cache_purged', 'all', '', $ran );
		return array( 'scope' => 'all', 'vendors' => $ran, 'purged_at' => $now );
	}

	/**
	 * Vendor names of the given ids (for user-facing hints).
	 *
	 * @param string[] $ids
	 * @return string[]
	 */
	public static function names( array $ids ): array {
		$names = array();
		foreach ( self::vendors() as $vendor ) {
			if ( in_array( $vendor['id'], $ids, true ) ) {
				$names[] = $vendor['name'];
			}
		}
		return $names;
	}

	// ------------------------------------------------------------------

	private static function is_active( array $vendor ): bool {
		try {
			return (bool) call_user_func( $vendor['detect'] );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	private static function call( array $vendor, string $scope, array $args ): bool {
		try {
			call_user_func_array( $vendor[ $scope ], $args );
			return true;
		} catch ( \Throwable $e ) {
			if ( class_exists( 'Digispot_Logger' ) ) {
				Digispot_Logger::warning( 'Cache purge failed', array( 'vendor' => $vendor['id'], 'scope' => $scope, 'error' => $e->getMessage() ) );
			}
			return false;
		}
	}

	private static function w3tc_run_queue(): void {
		if ( class_exists( '\\W3TC\\Dispatcher' ) && method_exists( '\\W3TC\\Dispatcher', 'component' ) ) {
			$flusher = \W3TC\Dispatcher::component( 'CacheFlush' );
			if ( is_object( $flusher ) && method_exists( $flusher, 'execute_delayed_operations' ) ) {
				$flusher->execute_delayed_operations();
			}
		}
	}

	/**
	 * Vendor table. Each: id, name, detect(), and any of post($id, $url), url($url), all().
	 * API names verified against each plugin's current source (2026-09-27).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function vendors(): array {
		$vendors = array(
			array(
				'id'     => 'wp_rocket',
				'name'   => 'WP Rocket',
				'detect' => function () { return function_exists( 'rocket_clean_post' ); },
				'post'   => function ( $id ) { rocket_clean_post( $id ); },
				'all'    => function () { if ( function_exists( 'rocket_clean_domain' ) ) { rocket_clean_domain(); } },
			),
			array(
				'id'     => 'litespeed',
				'name'   => 'LiteSpeed Cache',
				'detect' => function () { return defined( 'LSCWP_V' ) && has_action( 'litespeed_purge_post' ); },
				'post'   => function ( $id ) { do_action( 'litespeed_purge_post', $id ); },
				'url'    => function ( $url ) { do_action( 'litespeed_purge_url', $url ); },
				'all'    => function () { do_action( 'litespeed_purge_all' ); },
			),
			array(
				'id'     => 'w3tc',
				'name'   => 'W3 Total Cache',
				'detect' => function () { return function_exists( 'w3tc_flush_post' ); },
				// W3TC queues flushes until shutdown and skips a post it already queued this
				// request; queue the URL as well and run the queue now so the live check sees it.
				'post'   => function ( $id, $url ) {
					w3tc_flush_post( $id, true );
					if ( function_exists( 'w3tc_flush_url' ) && '' !== $url ) {
						w3tc_flush_url( $url );
					}
					self::w3tc_run_queue();
				},
				'url'    => function ( $url ) { if ( function_exists( 'w3tc_flush_url' ) ) { w3tc_flush_url( $url ); self::w3tc_run_queue(); } },
				'all'    => function () { if ( function_exists( 'w3tc_flush_all' ) ) { w3tc_flush_all(); self::w3tc_run_queue(); } },
			),
			array(
				'id'     => 'wp_super_cache',
				'name'   => 'WP Super Cache',
				'detect' => function () { return function_exists( 'wp_cache_post_change' ); },
				'post'   => function ( $id ) { wp_cache_post_change( $id ); },
				'all'    => function () {
					if ( function_exists( 'wp_cache_clear_cache' ) ) {
						wp_cache_clear_cache();
					} elseif ( function_exists( 'wp_cache_clean_cache' ) ) {
						global $file_prefix;
						wp_cache_clean_cache( $file_prefix, true );
					}
				},
			),
			array(
				'id'     => 'wp_fastest_cache',
				'name'   => 'WP Fastest Cache',
				'detect' => function () { return function_exists( 'wpfc_clear_post_cache_by_id' ) || isset( $GLOBALS['wp_fastest_cache'] ); },
				'post'   => function ( $id ) {
					if ( function_exists( 'wpfc_clear_post_cache_by_id' ) ) {
						wpfc_clear_post_cache_by_id( $id );
					} elseif ( isset( $GLOBALS['wp_fastest_cache'] ) && method_exists( $GLOBALS['wp_fastest_cache'], 'singleDeleteCache' ) ) {
						$GLOBALS['wp_fastest_cache']->singleDeleteCache( false, $id );
					}
				},
				'all'    => function () { if ( function_exists( 'wpfc_clear_all_cache' ) ) { wpfc_clear_all_cache( true ); } },
			),
			array(
				'id'     => 'siteground',
				'name'   => 'SiteGround Speed Optimizer',
				'detect' => function () { return function_exists( 'sg_cachepress_purge_cache' ); },
				'post'   => function ( $id, $url ) { sg_cachepress_purge_cache( $url ); },
				'url'    => function ( $url ) { sg_cachepress_purge_cache( $url ); },
				'all'    => function () {
					if ( function_exists( 'sg_cachepress_purge_everything' ) ) {
						sg_cachepress_purge_everything();
					} else {
						sg_cachepress_purge_cache();
					}
				},
			),
			array(
				'id'     => 'nginx_helper',
				'name'   => 'Nginx Helper',
				'detect' => function () { return isset( $GLOBALS['nginx_purger'] ) && is_object( $GLOBALS['nginx_purger'] ); },
				'post'   => function ( $id, $url ) { $GLOBALS['nginx_purger']->purge_url( $url ); },
				'url'    => function ( $url ) { $GLOBALS['nginx_purger']->purge_url( $url ); },
				'all'    => function () { do_action( 'rt_nginx_helper_purge_all' ); },
			),
			array(
				'id'     => 'breeze',
				'name'   => 'Breeze',
				'detect' => function () { return class_exists( 'Breeze_PurgeCache' ) || has_action( 'breeze_clear_all_cache' ); },
				'all'    => function () { do_action( 'breeze_clear_all_cache' ); },
			),
			array(
				'id'     => 'wp_engine',
				'name'   => 'WP Engine',
				'detect' => function () { return class_exists( 'WpeCommon' ); },
				'post'   => function ( $id ) { if ( method_exists( 'WpeCommon', 'purge_varnish_cache' ) ) { WpeCommon::purge_varnish_cache( $id ); } },
				'all'    => function () {
					if ( method_exists( 'WpeCommon', 'purge_memcached' ) ) {
						WpeCommon::purge_memcached();
					}
					if ( method_exists( 'WpeCommon', 'purge_varnish_cache' ) ) {
						WpeCommon::purge_varnish_cache();
					}
				},
			),
			array(
				'id'     => 'kinsta',
				'name'   => 'Kinsta',
				'detect' => function () { return isset( $GLOBALS['kinsta_cache'] ) && is_object( $GLOBALS['kinsta_cache'] ); },
				'all'    => function () {
					$kc = $GLOBALS['kinsta_cache'];
					if ( isset( $kc->kinsta_cache_purge ) && method_exists( $kc->kinsta_cache_purge, 'purge_complete_caches' ) ) {
						$kc->kinsta_cache_purge->purge_complete_caches();
					}
				},
			),
			array(
				'id'     => 'cache_enabler',
				'name'   => 'Cache Enabler',
				'detect' => function () { return (bool) has_action( 'cache_enabler_clear_page_cache_by_post' ); },
				'post'   => function ( $id ) { do_action( 'cache_enabler_clear_page_cache_by_post', $id ); },
				'url'    => function ( $url ) { do_action( 'cache_enabler_clear_page_cache_by_url', $url ); },
				'all'    => function () { do_action( 'cache_enabler_clear_complete_cache' ); },
			),
			array(
				'id'     => 'hummingbird',
				'name'   => 'Hummingbird',
				'detect' => function () { return (bool) has_action( 'wphb_clear_page_cache' ); },
				'post'   => function ( $id ) { do_action( 'wphb_clear_page_cache', $id ); },
				'all'    => function () { do_action( 'wphb_clear_page_cache' ); },
			),
			array(
				'id'     => 'cloudflare',
				'name'   => 'Cloudflare',
				'detect' => function () { return isset( $GLOBALS['cloudflareHooks'] ) && is_object( $GLOBALS['cloudflareHooks'] ); },
				'post'   => function ( $id ) {
					if ( method_exists( $GLOBALS['cloudflareHooks'], 'purgeCacheByRelevantURLs' ) ) {
						$GLOBALS['cloudflareHooks']->purgeCacheByRelevantURLs( array( $id ) );
					}
				},
				'all'    => function () {
					if ( method_exists( $GLOBALS['cloudflareHooks'], 'purgeCacheEverything' ) ) {
						$GLOBALS['cloudflareHooks']->purgeCacheEverything();
					}
				},
			),
			array(
				'id'     => 'pantheon',
				'name'   => 'Pantheon',
				'detect' => function () { return function_exists( 'pantheon_wp_clear_edge_paths' ); },
				'post'   => function ( $id, $url ) {
					$path = wp_parse_url( $url, PHP_URL_PATH );
					pantheon_wp_clear_edge_paths( array( $path ? $path : '/' ) );
				},
				'all'    => function () { if ( function_exists( 'pantheon_wp_clear_edge_all' ) ) { pantheon_wp_clear_edge_all(); } },
			),
		);

		/**
		 * Filters the cache vendors Digispot purges. Add your host's purge here:
		 * array( 'id' => 'myhost', 'name' => 'My Host', 'detect' => callable,
		 *        'post' => callable( $post_id, $url ), 'all' => callable ).
		 *
		 * @param array $vendors
		 */
		$vendors = apply_filters( 'digispot_cache_purge_vendors', $vendors );

		return array_values(
			array_filter(
				is_array( $vendors ) ? $vendors : array(),
				function ( $v ) {
					return is_array( $v ) && ! empty( $v['id'] ) && ! empty( $v['name'] ) && isset( $v['detect'] ) && is_callable( $v['detect'] );
				}
			)
		);
	}
}
