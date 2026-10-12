<?php
/**
 * SEO change log: storage, queries and undo.
 *
 * One row per changed SEO field, whoever changed it (editor, quick/bulk edit,
 * AI, fix engine, importer, AI agent). Rows are written by
 * Digispot_Fix_Log_Recorder; this class owns the table and the inverse
 * operations. Values are stored with maybe_serialize() so an undo restores the
 * exact stored type (arrays stay arrays, '' stays '').
 *
 * Kinds: add (field did not exist), update, delete (field removed).
 * Special fields (post objects): '@content' (title + content + builder data
 * snapshot), '@page_schema' (row in digispot_page_schemas). Redirect objects
 * use field '@redirect'. Options use object_type 'option', object_id 0.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Fix_Log {

	const DB_OPTION  = 'digispot_fix_log_db';
	const DB_VERSION = '1';
	const CRON_HOOK  = 'digispot_fix_log_prune';
	const RETENTION  = 180; // days
	const MAX_ROWS   = 100000;

	/** Pseudo option field: the site-wide fallback description (site settings table, not an option). */
	const SITE_DESCRIPTION = '@site_description';

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'digispot_fix_log';
	}

	/* ------------------------------------------------------------ schema */

	public static function create_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			batch_id VARCHAR(64) NOT NULL DEFAULT '',
			fix_id VARCHAR(64) NOT NULL DEFAULT '',
			object_type VARCHAR(20) NOT NULL DEFAULT 'post',
			object_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			field VARCHAR(191) NOT NULL DEFAULT '',
			kind VARCHAR(10) NOT NULL DEFAULT 'update',
			source VARCHAR(20) NOT NULL DEFAULT 'manual',
			agent VARCHAR(100) NOT NULL DEFAULT '',
			before_value LONGTEXT NULL,
			after_value LONGTEXT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'applied',
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			note VARCHAR(255) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL,
			undone_at DATETIME NULL,
			undone_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY object_lookup (object_type,object_id,id),
			KEY batch_id (batch_id),
			KEY fix_id (fix_id),
			KEY created_at (created_at)
		) {$charset};"
		);
		update_option( self::DB_OPTION, self::DB_VERSION, true );
	}

	/** Version-gated: one autoloaded option read per request once installed. */
	public static function ensure_table(): void {
		if ( self::DB_VERSION !== get_option( self::DB_OPTION ) ) {
			self::create_table();
		}
	}

	public static function installed(): bool {
		return self::DB_VERSION === get_option( self::DB_OPTION );
	}

	/* ------------------------------------------------------------- write */

	/**
	 * Insert one change row. Returns the row id, or 0 when nothing was stored.
	 *
	 * @param array $row object_type, object_id, field, kind, before, after, and
	 *                   optionally batch_id, fix_id, source, agent, note.
	 */
	public static function insert( array $row ): int {
		if ( ! self::installed() ) {
			return 0;
		}
		global $wpdb;
		$kind = in_array( $row['kind'] ?? '', array( 'add', 'update', 'delete' ), true ) ? $row['kind'] : 'update';
		$ok   = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			self::table(),
			array(
				'batch_id'     => substr( (string) ( $row['batch_id'] ?? '' ), 0, 64 ),
				'fix_id'       => substr( (string) ( $row['fix_id'] ?? '' ), 0, 64 ),
				'object_type'  => substr( (string) ( $row['object_type'] ?? 'post' ), 0, 20 ),
				'object_id'    => max( 0, (int) ( $row['object_id'] ?? 0 ) ),
				'field'        => substr( (string) ( $row['field'] ?? '' ), 0, 191 ),
				'kind'         => $kind,
				'source'       => substr( (string) ( $row['source'] ?? 'manual' ), 0, 20 ),
				'agent'        => substr( sanitize_text_field( (string) ( $row['agent'] ?? '' ) ), 0, 100 ),
				'before_value' => 'add' === $kind ? null : maybe_serialize( $row['before'] ?? null ),
				'after_value'  => 'delete' === $kind ? null : maybe_serialize( $row['after'] ?? null ),
				'status'       => 'applied',
				'user_id'      => get_current_user_id(),
				'note'         => substr( sanitize_text_field( (string) ( $row['note'] ?? '' ) ), 0, 255 ),
				'created_at'   => current_time( 'mysql', true ),
			)
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/* ------------------------------------------------------------- query */

	/** @return array|null Raw row (values still serialized). */
	public static function get( int $id ): ?array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return $row ?: null;
	}

	/**
	 * Applied changes since a GMT time, grouped by source (for the email report).
	 * Undone changes are left out.
	 *
	 * @param string $since_gmt Y-m-d H:i:s (GMT), inclusive.
	 * @param string $until_gmt Y-m-d H:i:s (GMT), exclusive; '' = now.
	 * @return array{changes:int,pages:int,by_source:array<string,int>}
	 */
	public static function totals_since( string $since_gmt, string $until_gmt = '' ): array {
		$out = array(
			'changes'   => 0,
			'pages'     => 0,
			'by_source' => array(),
		);
		if ( ! self::installed() ) {
			return $out;
		}
		global $wpdb;
		$table = self::table();
		$until = '' !== $until_gmt ? $until_gmt : '9999-12-31 00:00:00';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT source, COUNT(*) AS n FROM {$table} WHERE created_at >= %s AND created_at < %s AND status = 'applied' GROUP BY source ORDER BY n DESC", $since_gmt, $until ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$out['by_source'][ (string) $row['source'] ] = (int) $row['n'];
			$out['changes']                           += (int) $row['n'];
		}
		if ( $out['changes'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$out['pages'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT object_id) FROM {$table} WHERE created_at >= %s AND created_at < %s AND status = 'applied' AND object_type = 'post'", $since_gmt, $until ) );
		}
		return $out;
	}

	/**
	 * Whether this plan already applied this fix (a retried plan is a no-op;
	 * a fix that was undone, or re-sent in a new plan, may apply again).
	 */
	public static function fix_applied( string $plan_id, string $fix_id ): bool {
		if ( '' === $fix_id || '' === $plan_id || ! self::installed() ) {
			return false;
		}
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE batch_id = %s AND fix_id = %s AND status = 'applied' LIMIT 1", $plan_id, $fix_id ) );
	}

	/**
	 * Filtered, paginated list, newest first.
	 *
	 * @param array $filters object_type, object_id, source, status, batch_id, fix_id, page, per_page.
	 * @return array{rows: array, total: int}
	 */
	public static function query( array $filters ): array {
		global $wpdb;
		$table  = self::table();
		$where  = array( '1=1' );
		$params = array();
		foreach ( array( 'object_type', 'source', 'status', 'batch_id', 'fix_id' ) as $col ) {
			if ( isset( $filters[ $col ] ) && '' !== (string) $filters[ $col ] ) {
				$where[]  = "{$col} = %s";
				$params[] = (string) $filters[ $col ];
			}
		}
		if ( ! empty( $filters['object_id'] ) ) {
			$where[]  = 'object_id = %d';
			$params[] = (int) $filters['object_id'];
		}
		$per_page = max( 1, min( 100, (int) ( $filters['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $filters['page'] ?? 1 ) );
		$sql_where = implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_where}";
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) );
		$rows      = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$sql_where} ORDER BY id DESC LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) )
			),
			ARRAY_A
		);
		// phpcs:enable
		return array(
			'rows'  => (array) $rows,
			'total' => $total,
		);
	}

	/** Applied rows of a batch or fix, newest first (undo order). */
	public static function applied_rows( string $column, string $value ): array {
		if ( ! in_array( $column, array( 'batch_id', 'fix_id' ), true ) || '' === $value ) {
			return array();
		}
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$column} = %s AND status = 'applied' ORDER BY id DESC", $value ), ARRAY_A );
	}

	/* -------------------------------------------------------------- undo */

	/**
	 * Current stored value of a row's field: array{exists: bool, value: mixed}.
	 */
	public static function current_state( array $row ): array {
		$id    = (int) $row['object_id'];
		$field = (string) $row['field'];
		switch ( $row['object_type'] ) {
			case 'post':
				if ( '@content' === $field ) {
					return array( 'exists' => (bool) get_post( $id ), 'value' => self::content_snapshot( $id ) );
				}
				if ( '@page_schema' === $field ) {
					$schema = self::page_schema_snapshot( $id );
					return array( 'exists' => null !== $schema, 'value' => $schema );
				}
				return array( 'exists' => metadata_exists( 'post', $id, $field ), 'value' => get_post_meta( $id, $field, true ) );
			case 'option':
				if ( self::SITE_DESCRIPTION === $field ) {
					$value = self::site_description();
					return array( 'exists' => null !== $value, 'value' => $value );
				}
				$missing = new stdClass();
				$value   = get_option( $field, $missing );
				return array( 'exists' => $value !== $missing, 'value' => $value === $missing ? null : $value );
			case 'redirect':
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$found = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->prefix . 'digispot_redirects', $id ), ARRAY_A );
				return array( 'exists' => (bool) $found, 'value' => $found ? $found : null );
		}
		return array( 'exists' => false, 'value' => null );
	}

	/** Put an updated redirect row back to its earlier values (hits and last hit kept). */
	private static function revert_redirect( $id, array $row ) {
		global $wpdb;
		$table   = $wpdb->prefix . 'digispot_redirects';
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row     = array_diff_key( array_intersect_key( $row, array_flip( (array) $columns ) ), array_flip( array( 'id', 'hits', 'last_hit', 'created_at' ) ) );
		if ( empty( $row['old_url'] ) ) {
			return new WP_Error( 'undo_failed', __( 'The earlier redirect could not be read back.', 'digispot-ai' ), array( 'status' => 500 ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( false === $wpdb->update( $table, $row, array( 'id' => (int) $id ) ) ) {
			return new WP_Error( 'undo_failed', __( 'The redirect could not be put back.', 'digispot-ai' ), array( 'status' => 500 ) );
		}
		return true;
	}

	/** Put a deleted redirect row back as it was (same id). */
	private static function restore_redirect( array $row ) {
		global $wpdb;
		$table   = $wpdb->prefix . 'digispot_redirects';
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row     = array_intersect_key( $row, array_flip( (array) $columns ) );
		if ( empty( $row['id'] ) || empty( $row['old_url'] ) ) {
			return new WP_Error( 'undo_failed', __( 'The deleted redirect could not be read back.', 'digispot-ai' ), array( 'status' => 500 ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( false === $wpdb->insert( $table, $row ) ) {
			return new WP_Error( 'undo_failed', __( 'The redirect could not be restored.', 'digispot-ai' ), array( 'status' => 500 ) );
		}
		return true;
	}

	/**
	 * Has the field changed since this row was written? Undoing then would
	 * silently throw away the newer edit, so callers ask the user first.
	 */
	public static function has_conflict( array $row ): bool {
		$now = self::current_state( $row );
		if ( 'redirect' === $row['object_type'] ) {
			// Undoing an add removes the redirect; undoing a delete restores it;
			// undoing an update (CSV import) puts the old values back.
			if ( 'delete' === $row['kind'] ) {
				return $now['exists'];
			}
			if ( ! $now['exists'] ) {
				return true;
			}
			// Edited since (new target, type, source or switched off): undoing
			// would throw that edit away, so ask first.
			return self::redirect_changed_since( (array) $now['value'], maybe_unserialize( $row['after_value'] ) );
		}
		if ( 'delete' === $row['kind'] ) {
			return $now['exists'];
		}
		$after = maybe_unserialize( $row['after_value'] );
		return ! $now['exists'] || ! self::same( $now['value'], $after );
	}

	/**
	 * Does the stored redirect differ from what this change wrote? `after`
	 * is either a full row (updates) or {source, target, type} (adds).
	 *
	 * @param array $current Current table row.
	 * @param mixed $after   Logged after value.
	 */
	private static function redirect_changed_since( array $current, $after ): bool {
		if ( ! is_array( $after ) ) {
			return false;
		}
		// Adds log what the caller passed ({source, target, type}); the stored
		// source can be a rewritten form of it (importers store regex sources
		// as whole-path patterns), so only target and type are compared there.
		$map = isset( $after['new_url'] ) || isset( $after['old_url'] )
			? array( 'old_url' => 'old_url', 'new_url' => 'new_url', 'redirect_type' => 'redirect_type', 'status' => 'status', 'match_type' => 'match_type' )
			: array( 'target' => 'new_url', 'type' => 'redirect_type' );
		foreach ( $map as $from => $column ) {
			if ( ! array_key_exists( $from, $after ) || ! array_key_exists( $column, $current ) ) {
				continue;
			}
			$a = rtrim( (string) $after[ $from ], '/' );
			$b = rtrim( (string) $current[ $column ], '/' );
			// Sources and targets may have been stored normalised (path only, decoded).
			if ( in_array( $column, array( 'old_url', 'new_url' ), true ) ) {
				$a = rtrim( (string) wp_parse_url( rawurldecode( $a ), PHP_URL_PATH ) . ( wp_parse_url( $a, PHP_URL_HOST ) ? '@' . wp_parse_url( $a, PHP_URL_HOST ) : '' ), '/' );
				$b = rtrim( (string) wp_parse_url( rawurldecode( $b ), PHP_URL_PATH ) . ( wp_parse_url( $b, PHP_URL_HOST ) ? '@' . wp_parse_url( $b, PHP_URL_HOST ) : '' ), '/' );
			}
			if ( $a !== $b ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Undo one row. Returns true, or WP_Error (409 change_conflict when the
	 * field changed since and $force is false).
	 *
	 * @return true|WP_Error
	 */
	public static function undo( array $row, bool $force = false ) {
		if ( 'applied' !== $row['status'] ) {
			return new WP_Error( 'already_undone', __( 'This change was already undone.', 'digispot-ai' ), array( 'status' => 409 ) );
		}
		if ( ! $force && self::has_conflict( $row ) ) {
			return new WP_Error(
				'change_conflict',
				__( 'This field changed again after this edit. Undo anyway to restore the older value.', 'digispot-ai' ),
				array( 'status' => 409 )
			);
		}

		$before = maybe_unserialize( $row['before_value'] );
		$id     = (int) $row['object_id'];
		$field  = (string) $row['field'];

		Digispot_Fix_Log_Recorder::pause();
		try {
			switch ( $row['object_type'] ) {
				case 'post':
					$result = self::undo_post( $id, $field, (string) $row['kind'], $before );
					break;
				case 'option':
					// update_option()/delete_option() return false for "no change" too, so
					// their return value says nothing about failure.
					if ( self::SITE_DESCRIPTION === $field ) {
						$result = self::set_site_description( 'add' === $row['kind'] ? '' : (string) $before );
						break;
					}
					if ( 'add' === $row['kind'] ) {
						delete_option( $field );
					} else {
						update_option( $field, $before );
					}
					$result = true;
					break;
				case 'redirect':
					if ( 'delete' === $row['kind'] ) {
						$result = self::restore_redirect( is_array( $before ) ? $before : array() );
						break;
					}
					if ( 'update' === $row['kind'] ) {
						$result = self::revert_redirect( $id, is_array( $before ) ? $before : array() );
						break;
					}
					if ( ! class_exists( 'Digispot_Redirects_Manager' ) ) {
						require_once dirname( __DIR__ ) . '/redirects-management.php';
					}
					$result = ( new Digispot_Redirects_Manager() )->delete_redirect( $id )
						? true
						: new WP_Error( 'undo_failed', __( 'The redirect could not be removed.', 'digispot-ai' ), array( 'status' => 500 ) );
					break;
				default:
					$result = new WP_Error( 'undo_unsupported', __( 'This change cannot be undone.', 'digispot-ai' ), array( 'status' => 400 ) );
			}
		} catch ( \Throwable $e ) {
			$result = new WP_Error( 'undo_failed', $e->getMessage(), array( 'status' => 500 ) );
		} finally {
			Digispot_Fix_Log_Recorder::resume();
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			self::table(),
			array(
				'status'    => 'undone',
				'undone_at' => current_time( 'mysql', true ),
				'undone_by' => get_current_user_id(),
			),
			array( 'id' => (int) $row['id'] )
		);

		if ( 'post' === $row['object_type'] && class_exists( 'Digispot_Cache_Purger' ) ) {
			Digispot_Cache_Purger::purge_post( $id );
		}
		return true;
	}

	/** @return true|WP_Error */
	private static function undo_post( int $post_id, string $field, string $kind, $before ) {
		if ( ! get_post( $post_id ) ) {
			return new WP_Error( 'undo_failed', __( 'The page no longer exists.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		if ( '@content' === $field ) {
			return self::restore_content( $post_id, is_array( $before ) ? $before : array() );
		}
		if ( '@page_schema' === $field ) {
			if ( ! class_exists( 'Digispot_Page_Schema_Manager' ) ) {
				return new WP_Error( 'undo_failed', __( 'Page schema storage is not available.', 'digispot-ai' ), array( 'status' => 500 ) );
			}
			if ( 'add' === $kind || ! is_array( $before ) ) {
				Digispot_Page_Schema_Manager::delete_page_schema( $post_id );
				return true;
			}
			return false === Digispot_Page_Schema_Manager::save_page_schema( $post_id, $before )
				? new WP_Error( 'undo_failed', __( 'The page schema could not be restored.', 'digispot-ai' ), array( 'status' => 500 ) )
				: true;
		}
		if ( 'add' === $kind ) {
			delete_post_meta( $post_id, $field );
		} else {
			update_post_meta( $post_id, $field, wp_slash( $before ) );
		}
		return true;
	}

	/** Site-wide fallback description from the latest site settings row; null when there is no row. */
	public static function site_description(): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT meta_description FROM %i ORDER BY id DESC LIMIT 1', $wpdb->prefix . 'digispot_site_settings' ), ARRAY_A );
		// Not get_var(): it reports an empty string as null.
		return $row ? (string) $row['meta_description'] : null;
	}

	/** @return true|WP_Error */
	private static function set_site_description( string $value ) {
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_site_settings';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 1', $table ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $id || false === $wpdb->update( $table, array( 'meta_description' => $value ), array( 'id' => $id ), array( '%s' ), array( '%d' ) ) ) {
			return new WP_Error( 'undo_failed', __( 'The site-wide description could not be restored.', 'digispot-ai' ), array( 'status' => 500 ) );
		}
		wp_cache_delete( 'digispot_ai_site_settings', 'options' );
		return true;
	}

	/* --------------------------------------------------------- snapshots */

	/** Builder layout meta keys whose raw value is part of a content snapshot. */
	public static function builder_meta_keys(): array {
		/**
		 * Filter the builder meta keys saved with a content snapshot so undo can
		 * restore a builder layout together with post_content.
		 *
		 * @param string[] $keys Meta keys.
		 */
		return (array) apply_filters( 'digispot_fix_log_builder_meta_keys', array( '_elementor_data', '_fl_builder_data', '_fl_builder_draft' ) );
	}

	/** Title, content and builder data of a post, for '@content' rows. */
	public static function content_snapshot( int $post_id ): array {
		$post = get_post( $post_id );
		$meta = array();
		foreach ( self::builder_meta_keys() as $key ) {
			if ( metadata_exists( 'post', $post_id, $key ) ) {
				$meta[ $key ] = get_post_meta( $post_id, $key, true );
			}
		}
		return array(
			'post_title'   => $post ? (string) $post->post_title : '',
			'post_content' => $post ? (string) $post->post_content : '',
			'meta'         => $meta,
		);
	}

	/**
	 * wp_slash() that also reaches object properties: Beaver Builder stores
	 * its layout as arrays of stdClass nodes, which wp_slash() leaves as is,
	 * so update_post_meta()'s unslash would strip their backslashes.
	 *
	 * @param mixed $value Value to slash (objects are copied, not changed).
	 * @return mixed
	 */
	private static function deep_slash( $value ) {
		if ( is_string( $value ) ) {
			return addslashes( $value );
		}
		if ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'deep_slash' ), $value );
		}
		if ( is_object( $value ) ) {
			$copy = clone $value;
			foreach ( get_object_vars( $copy ) as $prop => $v ) {
				$copy->$prop = self::deep_slash( $v );
			}
			return $copy;
		}
		return $value;
	}

	/** @return true|WP_Error */
	private static function restore_content( int $post_id, array $snap ) {
		$updated = wp_update_post(
			wp_slash(
				array(
					'ID'           => $post_id,
					'post_title'   => (string) ( $snap['post_title'] ?? '' ),
					'post_content' => (string) ( $snap['post_content'] ?? '' ),
				)
			),
			true
		);
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		$saved = is_array( $snap['meta'] ?? null ) ? $snap['meta'] : array();
		foreach ( self::builder_meta_keys() as $key ) {
			if ( array_key_exists( $key, $saved ) ) {
				update_post_meta( $post_id, $key, self::deep_slash( $saved[ $key ] ) );
			} else {
				delete_post_meta( $post_id, $key );
			}
		}
		if ( class_exists( 'Digispot_Builder_Registry' ) ) {
			$registry = Digispot_Builder_Registry::instance();
			$registry->write_and_purge( $registry->for_post( $post_id ), $post_id );
		}
		return true;
	}

	/** The stored page-schema row (no legacy fallback), in save_page_schema() input shape. */
	public static function page_schema_snapshot( int $post_id ): ?array {
		if ( ! class_exists( 'Digispot_Page_Schema_Manager' ) ) {
			return null;
		}
		$row = Digispot_Page_Schema_Manager::get_page_schema( $post_id );
		if ( ! $row ) {
			return null;
		}
		return array(
			'schema_mode'   => (string) ( $row['schema_mode'] ?? 'site_and_page' ),
			'schema_type'   => $row['schema_type'] ?? null,
			'schema_json'   => $row['schema_json'] ?? null,
			'auto_generate' => ! empty( $row['auto_generate'] ),
		);
	}

	/** Loose equality that treats '1'/1 and array key order sanely. */
	public static function same( $a, $b ): bool {
		if ( is_scalar( $a ) && is_scalar( $b ) ) {
			return (string) $a === (string) $b;
		}
		return maybe_serialize( $a ) === maybe_serialize( $b );
	}

	/* ----------------------------------------------------------- pruning */

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/** Drop rows past retention, and the oldest beyond MAX_ROWS. */
	public static function prune(): void {
		if ( ! self::installed() ) {
			return;
		}
		global $wpdb;
		$table = self::table();
		/** Days a change stays in the history (and can be undone). */
		$days = max( 7, (int) apply_filters( 'digispot_fix_log_retention_days', self::RETENTION ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
		$max = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
		/** Most change rows kept (oldest beyond it are trimmed, listed imports excepted). */
		$cap = max( 1000, (int) apply_filters( 'digispot_fix_log_max_rows', self::MAX_ROWS ) );
		if ( $max > $cap ) {
			// The row cap never takes a listed import's rows: its undo must stay whole
			// for the full retention (a large import alone can exceed the cap).
			$keep = class_exists( 'Digispot_Migration_Session' ) ? Digispot_Migration_Session::ids() : array();
			if ( $keep ) {
				$in = implode( ',', array_fill( 0, count( $keep ), '%s' ) );
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d AND batch_id NOT IN ({$in})", array_merge( array( $max - $cap ), $keep ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			} else {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d", $max - $cap ) );
			}
		}
		// phpcs:enable
	}
}
