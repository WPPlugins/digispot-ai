<?php
/**
 * Link health: every link in published content, checked in the background,
 * with the pages that use it and a fix per link (module `link_health`,
 * default on).
 *
 * Tables (dbDelta behind DB_OPTION, created on `init` while the module is on):
 *   {prefix}digispot_link_urls       one row per unique URL and its state
 *   {prefix}digispot_link_instances  one row per use (URL × post × anchor)
 *
 * Feeding: Digispot_Link_Counter::recount() passes each post's rendered
 * content to index_post() on every save; posts saved before the module was
 * on are collected by backfill() at the start of each run, oldest id first. Checking: cron `digispot_link_health_check` every
 * 15 minutes, at most BATCH_URLS URLs / BATCH_SECONDS seconds per run and
 * PER_HOST URLs per host. Internal links resolve locally first; only unknown
 * internal paths and external links get an HTTP request.
 *
 * States: unchecked, ok, redirect, warning, broken, blocked. "blocked" means
 * the other site refuses automated checks (401/403/405/429/999/5xx or a
 * private address); it is never reported as broken.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Link_Health {

	const DB_VERSION = '1.0.0';
	const DB_OPTION  = 'digispot_link_health_db';
	const OPTION     = 'digispot_link_health';
	const CRON       = 'digispot_link_health_check';
	const SCHEDULE   = 'digispot_quarter_hour';
	const LOCK       = 'digispot_link_health_lock';
	const CLEANUP    = 'digispot_link_health_cleanup';
	/** Last post id collected by the first-time scan; -1 once every post is in. */
	const BACKFILL   = 'digispot_link_health_backfill';
	const BACKFILL_SECONDS = 8;

	const BATCH_URLS    = 20;
	const BATCH_SECONDS = 20;
	const PER_HOST      = 2;
	const TIMEOUT       = 8;
	const MAX_HOPS      = 5;
	const MAX_URLS      = 50000;

	const STATES = array( 'unchecked', 'ok', 'redirect', 'warning', 'broken', 'blocked' );

	/** @var int|null Test clock (Unix time); null = time(). */
	public static $clock = null;

	public static function now() {
		return null === self::$clock ? time() : (int) self::$clock;
	}

	private static function gmt( $ts ) {
		return gmdate( 'Y-m-d H:i:s', (int) $ts );
	}

	public static function urls_table() {
		global $wpdb;
		return $wpdb->prefix . 'digispot_link_urls';
	}

	public static function instances_table() {
		global $wpdb;
		return $wpdb->prefix . 'digispot_link_instances';
	}

	/* ------------------------------------------------------------ boot */

	/** Wire schema, cron and the one-batch runner (module on only). */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'ensure_schema' ), 5 );
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- 15 minutes.
		add_action( self::CRON, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'ensure_cron' ), 20 );
	}

	public static function cron_schedules( $schedules ) {
		if ( ! isset( $schedules[ self::SCHEDULE ] ) ) {
			$schedules[ self::SCHEDULE ] = array(
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every 15 minutes', 'digispot-ai' ),
			);
		}
		return $schedules;
	}

	public static function ensure_cron() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::CRON );
		}
	}

	/** Clear the cron event (deactivation, module off). */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON );
	}

	/** Create or update the tables when the stored version differs. */
	public static function ensure_schema() {
		if ( get_option( self::DB_OPTION ) === self::DB_VERSION ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$urls    = self::urls_table();
		$uses    = self::instances_table();
		dbDelta(
			"CREATE TABLE {$urls} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			url TEXT NOT NULL,
			url_hash CHAR(32) NOT NULL,
			host VARCHAR(191) NOT NULL DEFAULT '',
			is_internal TINYINT(1) NOT NULL DEFAULT 0,
			state VARCHAR(12) NOT NULL DEFAULT 'unchecked',
			http_code SMALLINT NOT NULL DEFAULT 0,
			final_url TEXT NULL,
			redirect_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
			fail_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
			first_failed_at DATETIME NULL,
			last_checked_at DATETIME NULL,
			next_check_at DATETIME NULL,
			dismissed TINYINT(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY url_hash (url_hash),
			KEY state (state),
			KEY next_check_at (next_check_at),
			KEY host (host)
		) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$uses} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			url_id BIGINT UNSIGNED NOT NULL,
			post_id BIGINT UNSIGNED NOT NULL,
			anchor VARCHAR(255) NOT NULL DEFAULT '',
			anchor_hash CHAR(32) NOT NULL,
			kind VARCHAR(10) NOT NULL DEFAULT 'link',
			PRIMARY KEY  (id),
			UNIQUE KEY use_once (url_id, post_id, anchor_hash),
			KEY post_id (post_id)
		) {$charset};"
		);
		if ( self::ready( true ) ) {
			update_option( self::DB_OPTION, self::DB_VERSION, true ); // Read on every request: autoloaded.
		}
	}

	/** Both tables exist. */
	public static function ready( $recheck = false ) {
		static $ready = null;
		if ( null === $ready || $recheck ) {
			$ready = class_exists( 'Digispot_Database_Helper' )
				&& Digispot_Database_Helper::table_exists( self::urls_table() )
				&& Digispot_Database_Helper::table_exists( self::instances_table() );
		}
		return $ready;
	}

	public static function enabled() {
		return function_exists( 'digispot_module_enabled' ) && digispot_module_enabled( 'link_health' );
	}

	/* ------------------------------------------------------------ settings */

	public static function defaults() {
		return array(
			'check_external' => true,
			'excluded_hosts' => array(),
		);
	}

	public static function settings() {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$out   = self::defaults();
		if ( array_key_exists( 'check_external', $saved ) ) {
			$out['check_external'] = (bool) $saved['check_external'];
		}
		if ( isset( $saved['excluded_hosts'] ) && is_array( $saved['excluded_hosts'] ) ) {
			$out['excluded_hosts'] = $saved['excluded_hosts'];
		}
		return $out;
	}

	/** Save the keys present in $input; hosts are normalised to bare lowercase names. */
	public static function save_settings( array $input ) {
		$next = self::settings();
		if ( array_key_exists( 'check_external', $input ) ) {
			$next['check_external'] = (bool) $input['check_external'];
		}
		if ( array_key_exists( 'excluded_hosts', $input ) ) {
			$hosts = array();
			foreach ( (array) $input['excluded_hosts'] as $host ) {
				$host = strtolower( trim( (string) $host ) );
				$host = (string) preg_replace( '#^[a-z]+://#', '', $host );
				$host = (string) preg_replace( '#[/:?].*$#', '', $host );
				$host = (string) preg_replace( '/^www\./', '', $host );
				if ( '' !== $host && preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
					$hosts[ $host ] = true;
				}
			}
			$next['excluded_hosts'] = array_slice( array_keys( $hosts ), 0, 100 );
		}
		update_option( self::OPTION, $next, false );
		return $next;
	}

	/* ------------------------------------------------------------ feeding */

	/**
	 * Absolute, fragment-free http(s) URL for an href found on this site, or ''.
	 *
	 * @param string $href Raw href from the rendered HTML.
	 */
	public static function normalize( $href ) {
		$href = trim( html_entity_decode( (string) $href, ENT_QUOTES, 'UTF-8' ) );
		if ( '' === $href || '#' === $href[0] ) {
			return '';
		}
		$hash = strpos( $href, '#' );
		if ( false !== $hash ) {
			$href = substr( $href, 0, $hash );
		}
		if ( 0 === strpos( $href, '//' ) ) {
			$href = ( is_ssl() ? 'https:' : 'http:' ) . $href;
		} elseif ( 0 === strpos( $href, '/' ) ) {
			$home  = wp_parse_url( home_url() );
			$href  = ( $home['scheme'] ?? 'http' ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $href;
		}
		if ( ! preg_match( '#^https?://[^/\s]+#i', $href ) || strlen( $href ) > 2000 ) {
			return '';
		}
		return $href;
	}

	private static function host_of( $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return (string) preg_replace( '/^www\./', '', $host );
	}

	/**
	 * Same host and the same port as the site. Another port on the site's host
	 * (localhost:3306) is not the site: it takes the external path, whose
	 * request refuses private addresses.
	 */
	private static function is_internal_url( $url ) {
		if ( self::host_of( $url ) !== self::host_of( home_url() ) ) {
			return false;
		}
		// No port written: the site's own address (http vs https doesn't matter).
		return ! wp_parse_url( $url, PHP_URL_PORT ) || self::port_of( $url ) === self::port_of( home_url() );
	}

	private static function port_of( $url ) {
		$port = (int) wp_parse_url( $url, PHP_URL_PORT );
		if ( $port ) {
			return $port;
		}
		return 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ? 443 : 80;
	}

	/**
	 * Links written in a rendered post: href, anchor text. Auto links (added
	 * on display by a rule) are left out: they are not in the content.
	 *
	 * @return array<int,array{url:string,anchor:string}>
	 */
	public static function extract( $html ) {
		$out = array();
		if ( ! is_string( $html ) || false === stripos( $html, '<a' ) ) {
			return $out;
		}
		if ( ! preg_match_all( '#<a\b([^>]*)>(.*?)</a\s*>#is', $html, $m, PREG_SET_ORDER ) ) {
			return $out;
		}
		foreach ( $m as $set ) {
			if ( ! preg_match( '/\bhref\s*=\s*(["\'])(.*?)\1/is', $set[1], $h ) ) {
				continue;
			}
			if ( preg_match( '/\bdata-digispot-link\s*=\s*(["\'])auto\1/i', $set[1] ) ) {
				continue;
			}
			$url = self::normalize( $h[2] );
			if ( '' === $url ) {
				continue;
			}
			$anchor = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $set[2] ), ENT_QUOTES, 'UTF-8' ) ) );
			$out[]  = array(
				'url'    => $url,
				'anchor' => function_exists( 'mb_substr' ) ? mb_substr( $anchor, 0, 255 ) : substr( $anchor, 0, 255 ),
			);
		}
		return $out;
	}

	/**
	 * Store the links of one published post (called from recount()).
	 *
	 * @param int    $post_id  Post.
	 * @param string $rendered Rendered content (the_content applied).
	 */
	public static function index_post( $post_id, $rendered ) {
		if ( ! self::ready() ) {
			return;
		}
		global $wpdb;
		$post_id = (int) $post_id;
		$links   = self::extract( $rendered );
		$urls    = self::urls_table();
		$uses    = self::instances_table();

		$wpdb->delete( $uses, array( 'post_id' => $post_id ), array( '%d' ) );
		if ( ! $links ) {
			return;
		}

		$by_hash = array();
		foreach ( $links as $l ) {
			$by_hash[ md5( $l['url'] ) ] = $l['url'];
		}
		$hashes = array_keys( $by_hash );
		$in     = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		$ids    = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, url_hash FROM {$urls} WHERE url_hash IN ($in)", $hashes ) ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
			$ids[ $row->url_hash ] = (int) $row->id;
		}

		$missing = array_diff_key( $by_hash, $ids );
		if ( $missing ) {
			$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$urls}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$now   = self::gmt( self::now() );
			foreach ( $missing as $hash => $url ) {
				if ( $total >= self::MAX_URLS ) {
					break; // Cap reached: links already known keep being checked.
				}
				$wpdb->query(
					$wpdb->prepare(
						"INSERT IGNORE INTO {$urls} (url, url_hash, host, is_internal, state, next_check_at) VALUES (%s, %s, %s, %d, 'unchecked', %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$url,
						$hash,
						substr( self::host_of( $url ), 0, 191 ),
						self::is_internal_url( $url ) ? 1 : 0,
						$now
					)
				);
				if ( $wpdb->insert_id ) {
					$ids[ $hash ] = (int) $wpdb->insert_id;
					++$total;
				}
			}
		}

		foreach ( $links as $l ) {
			$hash = md5( $l['url'] );
			if ( empty( $ids[ $hash ] ) ) {
				continue;
			}
			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$uses} (url_id, post_id, anchor, anchor_hash, kind) VALUES (%d, %d, %s, %s, 'link')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$ids[ $hash ],
					$post_id,
					$l['anchor'],
					md5( $l['anchor'] )
				)
			);
		}
	}

	/** Forget a post's links (unpublished or deleted). */
	public static function forget_post( $post_id ) {
		if ( ! self::ready() ) {
			return;
		}
		global $wpdb;
		$wpdb->delete( self::instances_table(), array( 'post_id' => (int) $post_id ), array( '%d' ) );
	}

	/** Delete URLs no published post uses any more. */
	public static function cleanup() {
		if ( ! self::ready() ) {
			return 0;
		}
		global $wpdb;
		$urls = self::urls_table();
		$uses = self::instances_table();
		return (int) $wpdb->query( "DELETE u FROM {$urls} u LEFT JOIN {$uses} i ON i.url_id = u.id WHERE i.id IS NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/* ------------------------------------------------------------ checking */

	/**
	 * One batch: due URLs by next_check_at, at most BATCH_URLS / BATCH_SECONDS
	 * and PER_HOST per host. Locked against overlapping runs.
	 *
	 * @return array{checked:int, locked:bool}
	 */
	public static function run() {
		if ( ! self::ready() ) {
			return array( 'checked' => 0, 'locked' => false );
		}
		if ( get_transient( self::LOCK ) ) {
			return array( 'checked' => 0, 'locked' => true );
		}
		set_transient( self::LOCK, 1, 2 * self::BATCH_SECONDS + self::TIMEOUT * ( self::MAX_HOPS + 2 ) );

		$checked = 0;
		try {
			if ( ! get_transient( self::CLEANUP ) ) {
				set_transient( self::CLEANUP, 1, DAY_IN_SECONDS );
				self::cleanup();
			}

			self::backfill( self::BACKFILL_SECONDS );

			global $wpdb;
			$urls  = self::urls_table();
			$due   = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$urls} WHERE dismissed = 0 AND (next_check_at IS NULL OR next_check_at <= %s) ORDER BY next_check_at ASC, id ASC LIMIT 200", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					self::gmt( self::now() )
				),
				ARRAY_A
			);
			$start = microtime( true );
			$hosts = array();
			foreach ( (array) $due as $row ) {
				if ( $checked >= self::BATCH_URLS || microtime( true ) - $start >= self::BATCH_SECONDS ) {
					break;
				}
				$host = (string) $row['host'];
				// The per-host limit is politeness towards other sites; this
				// site's own links resolve locally and are never throttled.
				if ( empty( $row['is_internal'] ) && ( $hosts[ $host ] ?? 0 ) >= self::PER_HOST ) {
					continue;
				}
				$hosts[ $host ] = ( $hosts[ $host ] ?? 0 ) + 1;
				try {
					self::check_row( $row );
				} catch ( \Throwable $e ) {
					if ( class_exists( 'Digispot_Logger' ) ) {
						Digispot_Logger::error( 'Link check failed', array( 'url' => $row['url'], 'error' => $e->getMessage() ) );
					}
				}
				++$checked;
			}
		} finally {
			delete_transient( self::LOCK );
		}
		return array( 'checked' => $checked, 'locked' => false );
	}

	/**
	 * Collect links from published posts saved before the module was on, a
	 * few per run within $seconds. Resumes from the stored post id.
	 *
	 * @return int Posts collected in this call.
	 */
	public static function backfill( $seconds ) {
		$cursor = (int) get_option( self::BACKFILL, 0 );
		if ( $cursor < 0 ) {
			return 0;
		}
		global $wpdb;
		$types = array_values( array_filter( (array) apply_filters( 'digispot_seo_supported_post_types', array( 'post', 'page' ) ), 'is_string' ) );
		if ( ! $types ) {
			update_option( self::BACKFILL, -1, false );
			return 0;
		}
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$ids   = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in) AND ID > %d ORDER BY ID ASC LIMIT 50", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
				array_merge( $types, array( $cursor ) )
			)
		);
		$start   = microtime( true );
		$counter = new Digispot_Link_Counter();
		$done    = 0;
		foreach ( $ids as $id ) {
			if ( microtime( true ) - $start >= $seconds ) {
				break;
			}
			try {
				$counter->recount( (int) $id );
			} catch ( \Throwable $e ) {
				if ( class_exists( 'Digispot_Logger' ) ) {
					Digispot_Logger::error( 'Link collection failed', array( 'post_id' => (int) $id, 'error' => $e->getMessage() ) );
				}
			}
			$cursor = (int) $id;
			++$done;
		}
		$finished = count( $ids ) < 50 && $done === count( $ids );
		update_option( self::BACKFILL, $finished ? -1 : $cursor, false );
		return $done;
	}

	/** Check one URL row now and store the result. */
	public static function check_row( array $row ) {
		$settings = self::settings();
		$internal = ! empty( $row['is_internal'] );
		if ( ! $internal && ( ! $settings['check_external'] || in_array( self::host_of( $row['url'] ), $settings['excluded_hosts'], true ) ) ) {
			// Not checked by the owner's choice: look again tomorrow in case that changes.
			self::store( (int) $row['id'], array( 'next_check_at' => self::gmt( self::now() + DAY_IN_SECONDS ) ) );
			return;
		}
		$probe = $internal ? self::probe_internal( (string) $row['url'] ) : self::probe_external( (string) $row['url'] );
		self::store( (int) $row['id'], self::decide( $row, $probe ) );
	}

	/**
	 * Result for an internal URL, locally when the path resolves.
	 *
	 * @return array{outcome:string, code:int, final_url:string, hops:int}
	 */
	public static function probe_internal( $url ) {
		$post_id = url_to_postid( $url );
		if ( $post_id > 0 ) {
			$post = get_post( $post_id );
			$ok   = $post && 'publish' === $post->post_status;
			// Unpublished or trashed: broken now, no need to wait for a second failure.
			return array( 'outcome' => $ok ? 'ok' : 'dead', 'code' => $ok ? 200 : 404, 'final_url' => '', 'hops' => 0 );
		}
		if ( rtrim( strtok( $url, '?' ), '/' ) === rtrim( home_url(), '/' ) ) {
			return array( 'outcome' => 'ok', 'code' => 200, 'final_url' => '', 'hops' => 0 );
		}
		$redirect = self::redirect_for( $url );
		if ( $redirect ) {
			if ( in_array( (int) $redirect['redirect_type'], array( 410, 451 ), true ) ) {
				return array( 'outcome' => 'dead', 'code' => (int) $redirect['redirect_type'], 'final_url' => '', 'hops' => 0 );
			}
			$target = (string) $redirect['new_url'];
			$target = 0 === strpos( $target, '/' ) ? home_url( $target ) : $target;
			return array( 'outcome' => 'ok', 'code' => (int) $redirect['redirect_type'], 'final_url' => $target, 'hops' => 1 );
		}
		if ( ! class_exists( 'Digispot_Page_Fetcher' ) ) {
			require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-page-fetcher.php';
		}
		$res  = Digispot_Page_Fetcher::fetch( $url, array( 'timeout' => self::TIMEOUT ) );
		$code = (int) $res['status'];
		return array( 'outcome' => self::classify( $code ), 'code' => $code, 'final_url' => '', 'hops' => 0 );
	}

	/** Active exact redirect whose source is this URL's path. */
	private static function redirect_for( $url ) {
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_redirects';
		if ( ! class_exists( 'Digispot_Database_Helper' ) || ! Digispot_Database_Helper::table_exists( $table ) ) {
			return null;
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path = '/' . trim( $path, '/' );
		$row  = $wpdb->get_row(
			$wpdb->prepare( "SELECT new_url, redirect_type FROM {$table} WHERE status = 'active' AND match_type = 'exact' AND old_url IN (%s, %s) LIMIT 1", $path, $path . '/' ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		return $row ? $row : null;
	}

	/**
	 * HEAD (GET with a small Range when HEAD fails or returns 405), redirects
	 * followed by hand so the chain is recorded. Private and reserved
	 * addresses are refused by wp_safe_remote_request(); they are reported as
	 * "could not verify".
	 *
	 * @return array{outcome:string, code:int, final_url:string, hops:int}
	 */
	public static function probe_external( $url ) {
		$where = self::address_kind( $url );
		if ( 'public' !== $where ) {
			// DNS failure counts as a failure; a private address is never requested.
			return array( 'outcome' => 'none' === $where ? 'transient' : 'blocked', 'code' => 0, 'final_url' => '', 'hops' => 0 );
		}
		$current = $url;
		for ( $hops = 0; $hops <= self::MAX_HOPS; $hops++ ) {
			$res = self::request( $current, 'HEAD' );
			if ( is_wp_error( $res ) || 405 === (int) wp_remote_retrieve_response_code( $res ) ) {
				$res = self::request( $current, 'GET' );
			}
			if ( is_wp_error( $res ) ) {
				return array( 'outcome' => 'transient', 'code' => 0, 'final_url' => $hops ? $current : '', 'hops' => $hops );
			}
			$code     = (int) wp_remote_retrieve_response_code( $res );
			$location = (string) wp_remote_retrieve_header( $res, 'location' );
			if ( $code >= 300 && $code < 400 && '' !== $location ) {
				$next = WP_Http::make_absolute_url( $location, $current );
				if ( 'public' !== self::address_kind( $next ) ) {
					return array( 'outcome' => 'blocked', 'code' => $code, 'final_url' => $next, 'hops' => $hops + 1 );
				}
				$current = $next;
				continue;
			}
			return array( 'outcome' => self::classify( $code ), 'code' => $code, 'final_url' => $hops ? $current : '', 'hops' => $hops );
		}
		// Too many redirects (or a loop).
		return array( 'outcome' => 'transient', 'code' => 0, 'final_url' => $current, 'hops' => self::MAX_HOPS );
	}

	/** @var callable|null Test hook: host => IP (null = DNS). */
	public static $resolver = null;

	/**
	 * Where a URL's host points: public, private (private, loopback or
	 * reserved address; never requested) or none (does not resolve).
	 */
	public static function address_kind( $url ) {
		$host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		$host = trim( $host, '[]' );
		if ( '' === $host ) {
			return 'none';
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$ip = $host;
		} else {
			$ip = self::$resolver ? (string) call_user_func( self::$resolver, $host ) : gethostbyname( $host );
			if ( '' === $ip || $ip === $host ) {
				return 'none';
			}
		}
		return filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ? 'public' : 'private';
	}

	private static function request( $url, $method ) {
		$args = array(
			'method'      => $method,
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'user-agent'  => 'Mozilla/5.0 (compatible; DigispotSEO-LinkCheck/1.0; +' . home_url( '/' ) . ')',
			'sslverify'   => true,
		);
		if ( 'GET' === $method ) {
			$args['headers']             = array( 'Range' => 'bytes=0-1023' );
			$args['limit_response_size'] = 4096;
		}
		return wp_safe_remote_request( $url, $args );
	}

	/** HTTP code → ok | gone | blocked | transient ('dead' is set only by local checks). */
	public static function classify( $code ) {
		$code = (int) $code;
		if ( $code >= 200 && $code < 400 ) {
			return 'ok';
		}
		if ( 404 === $code || 410 === $code ) {
			return 'gone';
		}
		if ( 0 === $code ) {
			return 'transient';
		}
		// 401, 403, 405, 429, 999, 5xx and any other refusal: could not verify.
		return 'blocked';
	}

	/**
	 * Next state from the stored row and a probe.
	 *
	 * @return array Column => value to store.
	 */
	public static function decide( array $row, array $probe ) {
		$now  = self::now();
		$out  = array(
			'http_code'       => (int) $probe['code'],
			'last_checked_at' => self::gmt( $now ),
			'final_url'       => '' !== $probe['final_url'] ? $probe['final_url'] : null,
			'redirect_count'  => min( 255, (int) $probe['hops'] ),
		);
		$fail = in_array( $probe['outcome'], array( 'dead', 'gone', 'transient' ), true );
		if ( ! $fail ) {
			$out['fail_count']      = 0;
			$out['first_failed_at'] = null;
			if ( 'blocked' === $probe['outcome'] ) {
				$out['state']         = 'blocked';
				$out['next_check_at'] = self::gmt( $now + 14 * DAY_IN_SECONDS );
			} else {
				$out['state']         = '' !== $probe['final_url'] ? 'redirect' : 'ok';
				$out['next_check_at'] = self::gmt( $now + 7 * DAY_IN_SECONDS );
			}
			return $out;
		}

		$first = ! empty( $row['first_failed_at'] ) ? strtotime( $row['first_failed_at'] . ' UTC' ) : $now;
		$count = min( 255, (int) $row['fail_count'] + 1 );
		$span  = $now - $first;
		if ( 'dead' === $probe['outcome'] ) {
			$broken = true;
		} elseif ( 'gone' === $probe['outcome'] ) {
			$broken = $count >= 2 && $span >= HOUR_IN_SECONDS;
		} else {
			$broken = $count >= 3 && $span >= DAY_IN_SECONDS;
		}

		$out['fail_count']      = $count;
		$out['first_failed_at'] = self::gmt( $first );
		$out['state']           = $broken ? 'broken' : 'warning';
		if ( ! $broken ) {
			$out['next_check_at'] = self::gmt( $now + HOUR_IN_SECONDS );
		} else {
			$out['next_check_at'] = self::gmt( $now + ( $span < 7 * DAY_IN_SECONDS ? DAY_IN_SECONDS : 7 * DAY_IN_SECONDS ) );
		}
		return $out;
	}

	private static function store( $id, array $data ) {
		global $wpdb;
		$wpdb->update( self::urls_table(), $data, array( 'id' => (int) $id ) );
	}

	/* ------------------------------------------------------------ reads */

	/** Counts for the tiles, progress line and dashboard finding. */
	public static function summary() {
		$out = array_fill_keys( self::STATES, 0 ) + array(
			'total'     => 0,
			'dismissed' => 0,
			'ready'     => self::ready(),
			'scanning'  => false,
		);
		if ( ! self::ready() ) {
			return $out;
		}
		global $wpdb;
		$urls = self::urls_table();
		foreach ( (array) $wpdb->get_results( "SELECT state, dismissed, COUNT(*) AS n FROM {$urls} GROUP BY state, dismissed", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$n             = (int) $row['n'];
			$out['total'] += $n;
			if ( (int) $row['dismissed'] ) {
				$out['dismissed'] += $n;
			} elseif ( isset( $out[ $row['state'] ] ) ) {
				$out[ $row['state'] ] += $n;
			}
		}
		$out['checked']  = $out['total'] - $out['unchecked'] - $out['dismissed'];
		$out['scanning'] = (int) get_option( self::BACKFILL, 0 ) >= 0;
		return $out;
	}

	/**
	 * One page of URL rows with how many pages use each.
	 *
	 * @param array $args state, scope (internal|external), search, page, dismissed.
	 */
	public static function list_urls( array $args ) {
		if ( ! self::ready() ) {
			return array( 'items' => array(), 'total' => 0, 'page' => 1, 'per_page' => 50 );
		}
		global $wpdb;
		$urls  = self::urls_table();
		$uses  = self::instances_table();
		$where = array( 'u.dismissed = %d' );
		$vals  = array( ! empty( $args['dismissed'] ) ? 1 : 0 );
		if ( ! empty( $args['state'] ) && in_array( $args['state'], self::STATES, true ) ) {
			$where[] = 'u.state = %s';
			$vals[]  = $args['state'];
		} elseif ( empty( $args['dismissed'] ) ) {
			// Default view: problems first; working links are listed on request.
			$where[] = "u.state IN ('broken','warning','redirect','blocked')";
		}
		if ( ! empty( $args['scope'] ) && in_array( $args['scope'], array( 'internal', 'external' ), true ) ) {
			$where[] = 'u.is_internal = %d';
			$vals[]  = 'internal' === $args['scope'] ? 1 : 0;
		}
		if ( ! empty( $args['search'] ) ) {
			$where[] = 'u.url LIKE %s';
			$vals[]  = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
		}
		$per    = 50;
		$page   = max( 1, (int) ( $args['page'] ?? 1 ) );
		$clause = implode( ' AND ', $where );
		$total  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$urls} u WHERE {$clause}", $vals ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT u.*, (SELECT COUNT(DISTINCT i.post_id) FROM {$uses} i WHERE i.url_id = u.id) AS pages
				 FROM {$urls} u WHERE {$clause}
				 ORDER BY FIELD(u.state,'broken','warning','redirect','blocked','unchecked','ok'), pages DESC, u.id ASC
				 LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( $vals, array( $per, ( $page - 1 ) * $per ) )
			),
			ARRAY_A
		);
		return array(
			'items'    => array_map( array( __CLASS__, 'shape' ), (array) $rows ),
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per,
		);
	}

	/** One URL row with its uses (post title, edit link, anchor). */
	public static function get( $id ) {
		if ( ! self::ready() ) {
			return null;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::urls_table() . ' WHERE id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $row ) {
			return null;
		}
		$uses = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, anchor FROM ' . self::instances_table() . ' WHERE url_id = %d ORDER BY post_id ASC LIMIT 500', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out  = self::shape( $row );
		$by   = array();
		foreach ( $uses as $u ) {
			$pid = (int) $u['post_id'];
			if ( ! isset( $by[ $pid ] ) ) {
				$by[ $pid ] = array(
					'post_id'  => $pid,
					'title'    => html_entity_decode( (string) get_the_title( $pid ), ENT_QUOTES, 'UTF-8' ),
					'url'      => (string) get_permalink( $pid ),
					'edit_url' => current_user_can( 'edit_post', $pid ) ? (string) get_edit_post_link( $pid, 'raw' ) : '',
					'can_edit' => current_user_can( 'edit_post', $pid ),
					'anchors'  => array(),
				);
			}
			if ( '' !== $u['anchor'] ) {
				$by[ $pid ]['anchors'][] = $u['anchor'];
			}
		}
		$out['uses']        = array_values( $by );
		$out['pages']       = count( $by );
		$out['suggestions'] = 'broken' === $out['state'] && $out['is_internal'] ? self::suggest( $uses ) : array();
		return $out;
	}

	private static function shape( array $row ) {
		return array(
			'id'              => (int) $row['id'],
			'url'             => (string) $row['url'],
			'host'            => (string) $row['host'],
			'is_internal'     => (bool) (int) $row['is_internal'],
			'state'           => (string) $row['state'],
			'http_code'       => (int) $row['http_code'],
			'final_url'       => (string) ( $row['final_url'] ?? '' ),
			'redirect_count'  => (int) $row['redirect_count'],
			'last_checked_at' => $row['last_checked_at'] ? (string) $row['last_checked_at'] : null,
			'dismissed'       => (bool) (int) $row['dismissed'],
			'pages'           => isset( $row['pages'] ) ? (int) $row['pages'] : 0,
		);
	}

	/**
	 * Pages that could replace a broken internal URL, from the Site Graph by
	 * the anchor text people used for it.
	 *
	 * @param array $uses Instance rows (anchor).
	 * @return array<int,array{post_id:int,title:string,url:string}>
	 */
	private static function suggest( array $uses ) {
		if ( ! class_exists( 'Digispot_Graph_Query' ) ) {
			return array();
		}
		$anchors = array_filter( array_unique( array_column( $uses, 'anchor' ) ) );
		if ( ! $anchors ) {
			return array();
		}
		$result = Digispot_Graph_Query::run(
			'links',
			array(
				'keywords' => implode( ' ', array_slice( $anchors, 0, 3 ) ),
				'limit'    => 3,
				'fields'   => 'id,title,url',
			)
		);
		$out = array();
		foreach ( is_array( $result ) ? (array) ( $result['items'] ?? array() ) : array() as $item ) {
			$pid = (int) preg_replace( '/\D+/', '', (string) ( $item['id'] ?? '' ) );
			if ( $pid && ! empty( $item['url'] ) ) {
				$out[] = array(
					'post_id' => $pid,
					'title'   => (string) ( $item['title'] ?? '' ),
					'url'     => (string) $item['url'],
				);
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------ fixes */

	/** Re-check one URL now (outside the queue). */
	public static function recheck( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::urls_table() . ' WHERE id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $row ) {
			return new WP_Error( 'not_found', __( 'That link is no longer on your site.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		self::check_row( $row );
		return self::get( $id );
	}

	/**
	 * Apply a fix to one URL.
	 *
	 * @param int    $id       URL row.
	 * @param string $action   replace | unlink | redirect | use_final | dismiss | restore.
	 * @param string $value    New URL (replace, redirect).
	 * @param int[]  $post_ids Posts to change (replace, unlink, use_final); empty = all the user can edit.
	 * @return array|WP_Error {status, message, results[]}
	 */
	public static function fix( $id, $action, $value = '', array $post_ids = array() ) {
		$row = self::get( $id );
		if ( ! $row ) {
			return new WP_Error( 'not_found', __( 'That link is no longer on your site.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		global $wpdb;
		switch ( $action ) {
			case 'dismiss':
			case 'restore':
				self::store( $row['id'], array( 'dismissed' => 'dismiss' === $action ? 1 : 0 ) );
				return array(
					'status'  => 'applied',
					'message' => 'dismiss' === $action ? __( 'Hidden from the list.', 'digispot-ai' ) : __( 'Back in the list.', 'digispot-ai' ),
				);

			case 'redirect':
				if ( ! $row['is_internal'] ) {
					return new WP_Error( 'bad_action', __( 'Redirects can only be added for links to your own site.', 'digispot-ai' ), array( 'status' => 400 ) );
				}
				$target = self::clean_url( $value );
				if ( '' === $target ) {
					return new WP_Error( 'bad_value', __( 'Enter the page the old address should send visitors to.', 'digispot-ai' ), array( 'status' => 400 ) );
				}
				if ( ! class_exists( 'Digispot_Redirects_Manager' ) ) {
					require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/redirects-management.php';
				}
				$created = ( new Digispot_Redirects_Manager() )->create_redirect( $row['url'], $target, 301, 'exact' );
				if ( is_wp_error( $created ) ) {
					return $created;
				}
				// In SEO change history (source: broken links), undoable there.
				if ( class_exists( 'Digispot_Fix_Log_Recorder' ) && ! empty( $created['id'] ) ) {
					Digispot_Fix_Log_Recorder::run(
						array( 'source' => 'link_health' ),
						static function () use ( $created, $row, $target ) {
							Digispot_Fix_Log_Recorder::record( 'redirect', (int) $created['id'], '@redirect', 'add', null, array( 'source' => (string) $row['url'], 'target' => $target, 'type' => 301 ) );
						}
					);
				}
				self::store(
					$row['id'],
					array(
						'state'           => 'redirect',
						'final_url'       => $target,
						'redirect_count'  => 1,
						'fail_count'      => 0,
						'first_failed_at' => null,
						'next_check_at'   => self::gmt( self::now() ),
					)
				);
				return array(
					'status'  => 'applied',
					'message' => __( 'Redirect added. Visitors and search engines now reach the new page.', 'digispot-ai' ),
				);

			case 'use_final':
				if ( '' === $row['final_url'] ) {
					return new WP_Error( 'bad_action', __( 'This link does not redirect.', 'digispot-ai' ), array( 'status' => 400 ) );
				}
				return self::rewrite_posts( $row, 'replace', $row['final_url'], $post_ids );

			case 'replace':
				$target = self::clean_url( $value );
				if ( '' === $target ) {
					return new WP_Error( 'bad_value', __( 'Enter the new address for this link.', 'digispot-ai' ), array( 'status' => 400 ) );
				}
				return self::rewrite_posts( $row, 'replace', $target, $post_ids );

			case 'unlink':
				return self::rewrite_posts( $row, 'unlink', '', $post_ids );
		}
		return new WP_Error( 'bad_action', __( 'Unknown fix.', 'digispot-ai' ), array( 'status' => 400 ) );
	}

	private static function clean_url( $value ) {
		$value = trim( (string) $value );
		if ( 0 === strpos( $value, '/' ) && 0 !== strpos( $value, '//' ) ) {
			$value = home_url( $value );
		}
		$value = esc_url_raw( $value, array( 'http', 'https' ) );
		return preg_match( '#^https?://#i', $value ) ? $value : '';
	}

	/**
	 * Change every use of the URL in the chosen posts, one fix-engine plan
	 * per post (change history, undo, cache purge).
	 */
	private static function rewrite_posts( array $row, $mode, $target, array $post_ids ) {
		$wanted = array_map( 'intval', $post_ids );
		$posts  = array();
		foreach ( $row['uses'] as $use ) {
			if ( $wanted && ! in_array( $use['post_id'], $wanted, true ) ) {
				continue;
			}
			$posts[] = (int) $use['post_id'];
		}
		if ( ! $posts ) {
			return new WP_Error( 'no_pages', __( 'None of the chosen pages uses this link any more.', 'digispot-ai' ), array( 'status' => 409 ) );
		}
		self::load_fix_engine();

		$results = array();
		$done    = 0;
		foreach ( $posts as $pid ) {
			if ( ! current_user_can( 'edit_post', $pid ) ) {
				$results[] = array( 'post_id' => $pid, 'status' => 'forbidden', 'message' => __( 'You cannot edit this page.', 'digispot-ai' ) );
				continue;
			}
			$post  = get_post( $pid );
			$diff  = $post ? self::patches( (string) $post->post_content, $row['url'], $mode, $target ) : array();
			if ( ! $diff ) {
				$results[] = array( 'post_id' => $pid, 'status' => 'not_found', 'message' => __( 'The link is not written in this page\'s text (it may come from a block setting, a builder or a shortcode). Change it in the editor.', 'digispot-ai' ), 'edit_url' => (string) get_edit_post_link( $pid, 'raw' ) );
				continue;
			}
			$plan = Digispot_FixPlan::from_array(
				Digispot_FixPlan_Builder::build_and_sign(
					array(
						array(
							'fix_id'    => 'fx_linkhealth_' . $row['id'] . '_' . $pid,
							'operation' => 'patch_content',
							'post_id'   => $pid,
							'risk'      => 'high',
							'issue'     => 'broken_links',
							'rationale' => 'unlink' === $mode ? 'Remove broken link' : 'Update link address',
							'params'    => array(
								'post_id' => $pid,
								'diff'    => $diff,
							),
						),
					)
				)
			);
			if ( is_wp_error( $plan ) ) {
				$results[] = array( 'post_id' => $pid, 'status' => 'failed', 'message' => $plan->get_error_message() );
				continue;
			}
			$outcome = Digispot_Fix_Log_Recorder::run(
				array( 'source' => 'link_health' ),
				static function () use ( $plan ) {
					return ( new Digispot_Fix_Executor() )->execute_plan( $plan, false );
				}
			);
			$res       = $outcome['results'][0] ?? array( 'status' => 'failed', 'message' => '' );
			$results[] = array(
				'post_id'  => $pid,
				'status'   => (string) $res['status'],
				'message'  => (string) ( $res['message'] ?? '' ),
				'batch_id' => (string) ( $outcome['fix_plan_id'] ?? '' ),
				'edit_url' => (string) get_edit_post_link( $pid, 'raw' ),
			);
			if ( 'applied' === $res['status'] ) {
				++$done;
				( new Digispot_Link_Counter() )->recount( $pid );
			}
		}
		// A link no page uses any more leaves the list now, not at the daily run.
		if ( $done ) {
			self::cleanup();
		}

		return array(
			'status'  => $done === count( $posts ) ? 'applied' : ( $done ? 'partial' : 'failed' ),
			'message' => $done
				/* translators: %d: number of pages changed */
				? sprintf( _n( 'Updated %d page. You can undo it from the change history.', 'Updated %d pages. You can undo them from the change history.', $done, 'digispot-ai' ), $done )
				: __( 'No page was changed.', 'digispot-ai' ),
			'results' => $results,
		);
	}

	/**
	 * find/replace operations for one post's raw content: every <a> whose href
	 * is this URL (as written: plain, &amp; or &#038; encoded, relative or with
	 * a #fragment). Each distinct tag is one operation with expect_count set.
	 *
	 * @return array<int,array{find:string,replace:string,expect_count:int}>
	 */
	public static function patches( $content, $url, $mode, $target ) {
		if ( ! preg_match_all( '#<a\b[^>]*>.*?</a\s*>#is', (string) $content, $m ) ) {
			return array();
		}
		$counts = array_count_values( $m[0] );
		$ops    = array();
		foreach ( $counts as $tag => $count ) {
			if ( ! preg_match( '/^<a\b([^>]*)>(.*)<\/a\s*>$/is', $tag, $parts ) ) {
				continue;
			}
			if ( ! preg_match( '/\bhref\s*=\s*(["\'])(.*?)\1/is', $parts[1], $h ) ) {
				continue;
			}
			if ( self::normalize( $h[2] ) !== $url ) {
				continue;
			}
			if ( 'unlink' === $mode ) {
				$replace = $parts[2];
			} else {
				$fragment = strpos( html_entity_decode( $h[2], ENT_QUOTES, 'UTF-8' ), '#' );
				$new      = $target;
				if ( false !== $fragment && false === strpos( $target, '#' ) ) {
					$new .= substr( html_entity_decode( $h[2], ENT_QUOTES, 'UTF-8' ), $fragment );
				}
				$attr    = str_replace( $h[0], 'href=' . $h[1] . esc_url( $new ) . $h[1], $parts[1] );
				$replace = '<a' . $attr . '>' . $parts[2] . '</a>';
			}
			if ( '' === $replace || $replace === $tag ) {
				continue;
			}
			$ops[] = array(
				'find'         => $tag,
				'replace'      => $replace,
				'expect_count' => (int) $count,
			);
		}
		return $ops;
	}

	private static function load_fix_engine() {
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fix-executor.php';
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fixplan-builder.php';
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/builders/class-builder-registry.php';
	}
}
