<?php
/**
 * Database Security Helper
 *
 * Provides secure database operations with SQL injection prevention
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Database_Helper {

	/**
	 * Validate table name to prevent SQL injection
	 *
	 * @param string $table_name Table name to validate
	 * @return string|WP_Error Validated table name or error
	 */
	public static function validate_table_name( $table_name ) {
		// Table names must contain only alphanumeric characters and underscores
		if ( ! preg_match( '/^[a-zA-Z0-9_]+$/', $table_name ) ) {
			return new WP_Error(
				'invalid_table_name',
				__( 'Invalid table name: contains illegal characters', 'digispot-ai' ),
				array( 'table' => $table_name )
			);
		}

		// Additional length check (MySQL limit is 64 chars)
		if ( strlen( $table_name ) > 64 ) {
			return new WP_Error(
				'table_name_too_long',
				__( 'Table name exceeds 64 character limit', 'digispot-ai' ),
				array( 'table' => $table_name, 'length' => strlen( $table_name ) )
			);
		}

		return $table_name;
	}

	/**
	 * Get validated table name with prefix
	 *
	 * @param string $table_suffix Table name without prefix (e.g., 'digispot_redirects')
	 * @return string|WP_Error Validated full table name or error
	 */
	public static function get_table_name( $table_suffix ) {
		global $wpdb;

		$full_name = $wpdb->prefix . $table_suffix;
		return self::validate_table_name( $full_name );
	}

	/**
	 * Safely execute query with table name validation
	 *
	 * @param string $query SQL query with %i placeholder for table name
	 * @param string $table_name Table name to validate and insert
	 * @param array  $params Optional query parameters
	 * @return mixed Query result or WP_Error
	 */
	public static function safe_query( $query, $table_name, $params = array() ) {
		global $wpdb;

		$validated_table = self::validate_table_name( $table_name );
		if ( is_wp_error( $validated_table ) ) {
			return $validated_table;
		}

		// Replace %i placeholder with validated table name
		$safe_query = str_replace( '%i', $validated_table, $query );

		// If additional parameters, prepare them
		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
			$safe_query = $wpdb->prepare( $safe_query, ...$params );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
		return $wpdb->query( $safe_query );
	}

	/**
	 * Safely get results with table name validation
	 *
	 * @param string $query SQL query with %i placeholder for table name
	 * @param string $table_name Table name to validate and insert
	 * @param array  $params Optional query parameters
	 * @param string $output Type of output (OBJECT, ARRAY_A, ARRAY_N)
	 * @return mixed Query results or WP_Error
	 */
	public static function safe_get_results( $query, $table_name, $params = array(), $output = OBJECT ) {
		global $wpdb;

		$validated_table = self::validate_table_name( $table_name );
		if ( is_wp_error( $validated_table ) ) {
			return $validated_table;
		}

		$safe_query = str_replace( '%i', $validated_table, $query );

		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
			$safe_query = $wpdb->prepare( $safe_query, ...$params );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
		return $wpdb->get_results( $safe_query, $output );
	}

	/**
	 * Safely get single var with table name validation
	 *
	 * @param string $query SQL query with %i placeholder for table name
	 * @param string $table_name Table name to validate and insert
	 * @param array  $params Optional query parameters
	 * @return mixed Query result or WP_Error
	 */
	public static function safe_get_var( $query, $table_name, $params = array() ) {
		global $wpdb;

		$validated_table = self::validate_table_name( $table_name );
		if ( is_wp_error( $validated_table ) ) {
			return $validated_table;
		}

		$safe_query = str_replace( '%i', $validated_table, $query );

		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
			$safe_query = $wpdb->prepare( $safe_query, ...$params );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
		return $wpdb->get_var( $safe_query );
	}

	/**
	 * Safely get single row with table name validation
	 *
	 * @param string $query SQL query with %i placeholder for table name
	 * @param string $table_name Table name to validate and insert
	 * @param array  $params Optional query parameters
	 * @param string $output Type of output (OBJECT, ARRAY_A, ARRAY_N)
	 * @return mixed Query result or WP_Error
	 */
	public static function safe_get_row( $query, $table_name, $params = array(), $output = OBJECT ) {
		global $wpdb;

		$validated_table = self::validate_table_name( $table_name );
		if ( is_wp_error( $validated_table ) ) {
			return $validated_table;
		}

		$safe_query = str_replace( '%i', $validated_table, $query );

		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
			$safe_query = $wpdb->prepare( $safe_query, ...$params );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
		return $wpdb->get_row( $safe_query, $output );
	}

	/**
	 * Check if table exists safely
	 *
	 * @param string $table_name Full table name (with prefix)
	 * @return bool True if table exists
	 */
	public static function table_exists( $table_name ) {
		global $wpdb;

		$validated_table = self::validate_table_name( $table_name );
		if ( is_wp_error( $validated_table ) ) {
			return false;
		}

		$result = $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $validated_table )
		);

		return $result === $validated_table;
	}

	/**
	 * dbDelta() one CREATE TABLE and confirm the table exists. MySQL 5.6 and
	 * MariaDB 10.0/10.1 (COMPACT rows, no large index prefix) refuse an index
	 * over 767 bytes, which a utf8mb4 VARCHAR(500) key is; then the table is
	 * created again with prefix lengths that fit. Newer servers never take
	 * the second path, so their schema is unchanged.
	 *
	 * @param string $sql One CREATE TABLE statement.
	 * @return bool The table exists.
	 */
	public static function delta( $sql ) {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		if ( ! preg_match( '/CREATE\s+TABLE\s+`?([A-Za-z0-9_$]+)`?/i', $sql, $m ) ) {
			return true;
		}
		if ( self::table_exists( $m[1] ) ) {
			return true;
		}
		$short = self::short_index_sql( $sql );
		if ( $short !== $sql ) {
			dbDelta( $short );
		}
		$ok = self::table_exists( $m[1] );
		if ( ! $ok && class_exists( 'Digispot_Logger' ) ) {
			global $wpdb;
			Digispot_Logger::error( 'Could not create table ' . $m[1], array( 'error' => $wpdb->last_error ) );
		}
		return $ok;
	}

	/**
	 * The same CREATE TABLE with prefix lengths on long VARCHAR index columns,
	 * so each index stays within 767 bytes at 4 bytes per character.
	 *
	 * @param string $sql CREATE TABLE statement.
	 * @return string
	 */
	public static function short_index_sql( $sql ) {
		preg_match_all( '/^\s*`?(\w+)`?\s+varchar\s*\((\d+)\)/im', $sql, $cols, PREG_SET_ORDER );
		$len = array();
		foreach ( $cols as $c ) {
			$len[ strtolower( $c[1] ) ] = (int) $c[2];
		}
		if ( ! $len || max( $len ) <= 191 ) {
			return $sql;
		}
		return (string) preg_replace_callback(
			'/^(\s*(?:UNIQUE\s+)?KEY\s+`?\w+`?\s*)\(([^()]*)\)/im',
			static function ( $k ) use ( $len ) {
				$parts = array_map( 'trim', explode( ',', $k[2] ) );
				$names = array_map(
					static function ( $p ) {
						return strtolower( trim( $p, '` ' ) );
					},
					$parts
				);
				$short = 0;
				$long  = 0;
				foreach ( $names as $n ) {
					if ( isset( $len[ $n ] ) && $len[ $n ] > 191 ) {
						++$long;
					} elseif ( isset( $len[ $n ] ) ) {
						$short += $len[ $n ];
					}
				}
				if ( ! $long ) {
					return $k[0];
				}
				// 767 bytes / 4 = 191 characters, less a few bytes for DATE/INT columns.
				$each = max( 32, (int) floor( ( 187 - $short ) / $long ) );
				foreach ( $names as $i => $n ) {
					if ( isset( $len[ $n ] ) && $len[ $n ] > 191 ) {
						$parts[ $i ] = $parts[ $i ] . '(' . $each . ')';
					}
				}
				return $k[1] . '(' . implode( ', ', $parts ) . ')';
			},
			$sql
		);
	}
	// ------------------------------------------------------------------
	// Request-path mirrors: a small autoloaded copy of what front-end
	// requests read from a plugin table, cleared whenever that table is
	// written (by any code path, through $wpdb) and rebuilt on next read.
	// ------------------------------------------------------------------

	/** Table (without prefix) => mirror options cleared when it is written. */
	const MIRRORS = array(
		'digispot_redirects'     => array( 'digispot_redirects_state' ),
		'digispot_site_settings' => array( 'digispot_site_settings_row' ),
	);

	/** Mirrors above this size are stored without autoload. */
	const MIRROR_AUTOLOAD_MAX = 32768;

	/** Small version stamps read on every request: autoloaded since 1.0.3. */
	const AUTOLOAD_OPTIONS = array(
		'digispot_redirects_db',
		'digispot_link_health_db',
		'digispot_link_rules_db',
		'digispot_local_seo_db_version',
		'digispot_crawl_db_version',
	);
	const AUTOLOAD_STAMP = 'digispot_autoload_ver';

	/** @var array<string,bool> Mirrors cleared in this request and not rebuilt since. */
	private static $cleared = array();
	/** @var array<string,bool> Every mirror cleared in this request (cleared again on shutdown). */
	private static $cleared_any = array();
	/** @var int While > 0, writes do not clear mirrors (hit counters). */
	private static $quiet = 0;
	/** @var bool Re-entry guard: delete_option() runs a query of its own. */
	private static $busy = false;

	/**
	 * A mirrored value: the stored copy while younger than $ttl, else
	 * $build() (null = could not read, nothing is stored and null returned).
	 *
	 * @param string   $option Mirror option (listed in MIRRORS).
	 * @param int      $ttl    Seconds a copy is trusted (bounds edits made outside WordPress).
	 * @param callable $build  Reads the source of truth.
	 * @return mixed|null
	 */
	public static function mirrored( $option, $ttl, callable $build ) {
		$stored = get_option( $option );
		if ( is_array( $stored ) && isset( $stored['at'] ) && array_key_exists( 'data', $stored ) && ( time() - (int) $stored['at'] ) < $ttl ) {
			return $stored['data'];
		}
		try {
			$data = $build();
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( null === $data ) {
			return null;
		}
		$autoload = strlen( (string) maybe_serialize( $data ) ) <= self::MIRROR_AUTOLOAD_MAX;
		update_option( $option, array( 'at' => time(), 'data' => $data ), $autoload );
		unset( self::$cleared[ $option ] );
		return $data;
	}

	/** Run $fn without clearing mirrors (writes that do not change what is mirrored). */
	public static function quietly( callable $fn ) {
		++self::$quiet;
		try {
			return $fn();
		} finally {
			--self::$quiet;
		}
	}

	/**
	 * 'query' filter: a write to a mirrored table clears its mirror before
	 * it runs, and again on shutdown (a concurrent request may have rebuilt
	 * the copy between the two).
	 *
	 * @param string $query SQL.
	 * @return string
	 */
	public static function watch_writes( $query ) {
		if ( self::$quiet > 0 || self::$busy ) {
			return $query;
		}
		$verb = strtoupper( substr( ltrim( (string) $query ), 0, 6 ) );
		if ( 'INSERT' !== $verb && 'UPDATE' !== $verb && 'DELETE' !== $verb && 'REPLAC' !== $verb && 'TRUNCA' !== $verb ) {
			return $query;
		}
		global $wpdb;
		foreach ( self::MIRRORS as $suffix => $options ) {
			if ( false === stripos( $query, $wpdb->prefix . $suffix ) ) {
				continue;
			}
			foreach ( $options as $option ) {
				if ( isset( self::$cleared[ $option ] ) ) {
					continue;
				}
				if ( ! self::$cleared_any ) {
					add_action( 'shutdown', array( __CLASS__, 'clear_on_shutdown' ), 1 );
				}
				self::$cleared[ $option ]     = true;
				self::$cleared_any[ $option ] = true;
				self::$busy                   = true;
				delete_option( $option );
				self::$busy = false;
			}
		}
		return $query;
	}

	/** Shutdown: clear every mirror this request wrote to once more. */
	public static function clear_on_shutdown() {
		self::$busy = true;
		foreach ( array_keys( self::$cleared_any ) as $option ) {
			delete_option( $option );
		}
		self::$busy = false;
	}

	/**
	 * Once per site: version stamps that 1.0.0–1.0.2 stored without autoload
	 * become autoloaded (update_option() keeps the old flag when the value is
	 * unchanged, so the flag is set directly).
	 */
	public static function upgrade_autoload() {
		if ( '1' === get_option( self::AUTOLOAD_STAMP ) ) {
			return;
		}
		if ( function_exists( 'wp_set_option_autoload_values' ) ) {
			wp_set_option_autoload_values( array_fill_keys( self::AUTOLOAD_OPTIONS, true ) );
		} else {
			global $wpdb;
			$in = implode( ', ', array_fill( 0, count( self::AUTOLOAD_OPTIONS ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above; one-time flag flip.
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET autoload = 'yes' WHERE option_name IN ({$in})", self::AUTOLOAD_OPTIONS ) );
			wp_cache_delete( 'alloptions', 'options' );
			foreach ( self::AUTOLOAD_OPTIONS as $option ) {
				wp_cache_delete( $option, 'options' );
			}
		}
		update_option( self::AUTOLOAD_STAMP, '1', true );
	}

	/**
	 * One-time repair (1.0.3): a GET → POST round trip of /site-settings used to store
	 * site_level_schema JSON-encoded twice, which every reader decodes once into a string.
	 * Unwrap such a row to the plain JSON object. Stamped, so it runs once per site.
	 */
	public static function repair_site_schema() {
		if ( '1' === get_option( 'digispot_site_schema_fix' ) ) {
			return;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_site_settings';
		if ( self::table_exists( $table ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time repair of the plugin's own table.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, site_level_schema FROM %i', $table ) );
			foreach ( (array) $rows as $row ) {
				$once = json_decode( (string) $row->site_level_schema, true );
				if ( is_string( $once ) && is_array( json_decode( $once, true ) ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time repair of the plugin's own table.
					$wpdb->update( $table, array( 'site_level_schema' => $once ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) );
				}
			}
		}
		update_option( 'digispot_site_schema_fix', '1', true );
	}
}

add_filter( 'query', array( 'Digispot_Database_Helper', 'watch_writes' ) );
add_action( 'init', array( 'Digispot_Database_Helper', 'upgrade_autoload' ), 1 );
add_action( 'init', array( 'Digispot_Database_Helper', 'repair_site_schema' ), 1 );
