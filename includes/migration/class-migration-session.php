<?php
/**
 * Import sessions: one reversible unit per import run.
 *
 * Every value an import writes lands in the SEO change history
 * (`digispot_fix_log`) with batch_id = the session id and source `import`,
 * so undoing an import is a batch undo over that id: the one rollback path
 * the rest of the product (fix engine, AI, agents) already uses. This class
 * only keeps the small list of runs (option `digispot_migration_sessions`,
 * autoload off, newest first, capped) and derives live change counts from
 * the log.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Digispot_Migration_Session {

	const OPTION = 'digispot_migration_sessions';

	/** Sessions kept in the list; the change rows themselves follow the history's own retention. */
	const MAX_SESSIONS = 30;

	/** Change rows undone per request. */
	const UNDO_LIMIT = 250;

	const MODES = array( 'keep', 'overwrite' );

	/** Session ids are change-history batch ids: `import-` + a UUID. */
	const ID_PATTERN = '^import-[a-f0-9-]{36}$';

	/** @return array<int, array> Stored sessions, newest first. */
	private static function stored(): array {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? array_values( array_filter( $all, 'is_array' ) ) : array();
	}

	/** @return string[] Ids of the listed sessions. */
	public static function ids(): array {
		return array_values( array_filter( array_map( static function ( $s ) {
			return (string) ( $s['id'] ?? '' );
		}, self::stored() ) ) );
	}

	/** Change rows a finished run wrote (stored at finish; rows missing later make an undo partial). */
	public static function row_count( string $id ): int {
		$counts = self::counts( array( $id ) );
		return array_sum( $counts[ $id ] ?? array() );
	}

	public static function get( string $id ): ?array {
		foreach ( self::stored() as $session ) {
			if ( ( $session['id'] ?? '' ) === $id ) {
				return $session;
			}
		}
		return null;
	}

	/**
	 * Open a session for a new run.
	 *
	 * @param string $mode keep (fill empty Digispot fields only) | overwrite.
	 */
	public static function start( string $source, string $label, string $mode ): array {
		$session = array(
			'id'          => 'import-' . wp_generate_uuid4(),
			'source'      => $source,
			'label'       => $label,
			'mode'        => in_array( $mode, self::MODES, true ) ? $mode : 'keep',
			'status'      => 'running',
			'started_at'  => time(),
			'finished_at' => null,
			'undone_at'   => null,
			'user_id'     => get_current_user_id(),
		);
		self::locked_option_update(
			self::OPTION,
			static function ( $all ) use ( $session ) {
				$all = is_array( $all ) ? array_values( array_filter( $all, 'is_array' ) ) : array();
				array_unshift( $all, $session );
				return array_slice( $all, 0, self::MAX_SESSIONS );
			}
		);
		return $session;
	}

	public static function update( string $id, array $patch ): ?array {
		$out = null;
		self::locked_option_update(
			self::OPTION,
			static function ( $all ) use ( $id, $patch, &$out ) {
				$all = is_array( $all ) ? array_values( array_filter( $all, 'is_array' ) ) : array();
				foreach ( $all as $i => $session ) {
					if ( ( $session['id'] ?? '' ) === $id ) {
						$all[ $i ] = array_merge( $session, $patch );
						$out       = $all[ $i ];
						break;
					}
				}
				return $all;
			}
		);
		return $out;
	}

	/**
	 * Read-modify-write an import option safely: two imports (two sources, or a
	 * long run and the screen) must not write back each other's stale copy.
	 * Takes a short named lock and reads the value fresh from the database.
	 *
	 * @param string   $option Option name.
	 * @param callable $change fn( mixed $current ): mixed.
	 */
	public static function locked_option_update( string $option, callable $change ): void {
		global $wpdb;
		$lock   = 'digispot_' . substr( md5( $wpdb->prefix . $option ), 0, 16 );
		$locked = (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) );
		try {
			wp_cache_delete( $option, 'options' );
			update_option( $option, $change( get_option( $option, array() ) ), false );
		} finally {
			if ( $locked ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
	}

	/**
	 * Sessions with live counts from the change history, newest first.
	 *
	 * @return array<int, array>
	 */
	public static function all(): array {
		$sessions = self::stored();
		if ( ! $sessions ) {
			return array();
		}
		$counts = self::counts( wp_list_pluck( $sessions, 'id' ) );
		$out    = array();
		foreach ( $sessions as $session ) {
			$out[] = self::present( $session, $counts[ $session['id'] ] ?? array() );
		}
		return $out;
	}

	/** One session in API shape, or null. */
	public static function describe( string $id ): ?array {
		$session = self::get( $id );
		if ( ! $session ) {
			return null;
		}
		$counts = self::counts( array( $id ) );
		return self::present( $session, $counts[ $id ] ?? array() );
	}

	/**
	 * @param string[] $ids
	 * @return array<string, array{applied:int, undone:int}>
	 */
	private static function counts( array $ids ): array {
		$ids = array_values( array_filter( array_map( 'strval', $ids ) ) );
		if ( ! $ids || ! class_exists( 'Digispot_Fix_Log' ) || ! Digispot_Fix_Log::installed() ) {
			return array();
		}
		global $wpdb;
		$table        = Digispot_Fix_Log::table();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT batch_id, status, COUNT(*) AS n FROM {$table} WHERE batch_id IN ({$placeholders}) GROUP BY batch_id, status", $ids ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['batch_id'] ][ $r['status'] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * Status shown to the user: running | done | undone | partly_undone.
	 * `undone` needs every change undone (the stored flag alone would hide
	 * rows left behind by a conflict).
	 */
	private static function present( array $session, array $counts ): array {
		$applied = (int) ( $counts['applied'] ?? 0 );
		$undone  = (int) ( $counts['undone'] ?? 0 );
		$status  = (string) ( $session['status'] ?? 'done' );
		// Rows gone from the history (retention) can't be undone: never report "undone" then.
		$missing = max( 0, (int) ( $session['rows'] ?? 0 ) - array_sum( $counts ) );
		if ( 'running' !== $status ) {
			if ( $undone > 0 && 0 === $applied && 0 === $missing ) {
				$status = 'undone';
			} elseif ( $undone > 0 ) {
				$status = 'partly_undone';
			} else {
				$status = 'done';
			}
		}
		return array(
			'id'          => (string) $session['id'],
			'source'      => (string) ( $session['source'] ?? '' ),
			'label'       => (string) ( $session['label'] ?? '' ),
			'mode'        => (string) ( $session['mode'] ?? 'keep' ),
			'status'      => $status,
			'started_at'  => (int) ( $session['started_at'] ?? 0 ),
			'finished_at' => isset( $session['finished_at'] ) ? (int) $session['finished_at'] : null,
			'undone_at'   => isset( $session['undone_at'] ) ? (int) $session['undone_at'] : null,
			'changes'     => array(
				'applied' => $applied,
				'undone'  => $undone,
				'missing' => $missing,
			),
		);
	}

	/**
	 * Undo one slice of a session, newest change first. The client loops on
	 * `next_before_id` until `done`; conflicts (a field edited again after
	 * the import) are reported and left applied unless $force.
	 *
	 * @return array{undone:int, conflicts:array, failed:array, next_before_id:int, done:bool, session:array|null}
	 */
	public static function undo( string $id, bool $force = false, int $before_id = 0, int $limit = self::UNDO_LIMIT ): array {
		global $wpdb;
		$table = Digispot_Fix_Log::table();
		$limit = max( 1, min( 500, $limit ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $before_id > 0
			? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE batch_id = %s AND status = 'applied' AND id < %d ORDER BY id DESC LIMIT %d", $id, $before_id, $limit ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE batch_id = %s AND status = 'applied' ORDER BY id DESC LIMIT %d", $id, $limit ), ARRAY_A );
		// phpcs:enable

		// One cache purge for the whole undo, like the import itself.
		if ( class_exists( 'Digispot_Cache_Purger' ) ) {
			Digispot_Cache_Purger::suspend();
		}
		$undone    = 0;
		$conflicts = array();
		$failed    = array();
		$cursor    = $before_id;
		try {
			foreach ( (array) $rows as $row ) {
				$cursor = (int) $row['id'];
				if ( ! class_exists( 'Digispot_Fix_Log_REST' ) || ! Digispot_Fix_Log_REST::can_undo_row( $row ) ) {
					$failed[] = self::row_issue( $row, __( 'You are not allowed to change this item.', 'digispot-ai' ) );
					continue;
				}
				$result = Digispot_Fix_Log::undo( $row, $force );
				if ( true === $result ) {
					++$undone;
				} elseif ( 'change_conflict' === $result->get_error_code() ) {
					$conflicts[] = self::row_issue( $row, $result->get_error_message() );
				} else {
					$failed[] = self::row_issue( $row, $result->get_error_message() );
				}
			}
		} finally {
			if ( class_exists( 'Digispot_Cache_Purger' ) ) {
				Digispot_Cache_Purger::resume();
			}
		}

		$done = count( (array) $rows ) < $limit;
		if ( $done ) {
			self::after_undo( $id );
		}
		return array(
			'undone'         => $undone,
			'conflicts'      => $conflicts,
			'failed'         => $failed,
			'next_before_id' => $cursor,
			'done'           => $done,
			'session'        => $done ? self::describe( $id ) : null,
		);
	}

	/** Last slice done: stamp the session, reset the source's import state, purge once. */
	private static function after_undo( string $id ): void {
		$session = self::update( $id, array( 'undone_at' => time(), 'status' => 'done' ) );
		$live    = self::describe( $id );
		if ( $session && $live && 'undone' === $live['status'] ) {
			// The source reads as "not imported" again (coexist prompt, source
			// card), unless a newer run of the same source has happened since.
			$progress = Digispot_Migration_Progress::get( (string) $session['source'] );
			if ( $progress && ( $progress['session_id'] ?? '' ) === $id ) {
				Digispot_Migration_Progress::mark_undone( (string) $session['source'] );
			}
		}
		if ( class_exists( 'Digispot_Migration_Detector' ) ) {
			Digispot_Migration_Detector::invalidate();
		}
		if ( class_exists( 'Digispot_Cache_Purger' ) && class_exists( 'Digispot_Head_Manager' ) && Digispot_Head_Manager::owns_head() ) {
			try {
				Digispot_Cache_Purger::purge_all();
			} catch ( \Throwable $e ) {
				if ( class_exists( 'Digispot_Logger' ) ) {
					Digispot_Logger::warning( 'Post-undo cache purge failed', array( 'error' => $e->getMessage() ) );
				}
			}
		}
	}

	private static function row_issue( array $row, string $message ): array {
		$label = class_exists( 'Digispot_Fix_Log_REST' ) ? Digispot_Fix_Log_REST::field_label( (string) $row['object_type'], (string) $row['field'] ) : (string) $row['field'];
		$title = '';
		if ( 'post' === $row['object_type'] ) {
			$post  = get_post( (int) $row['object_id'] );
			$title = $post ? html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ) : '';
		}
		return array(
			'id'      => (int) $row['id'],
			'field'   => $label,
			'object'  => $title,
			'message' => $message,
		);
	}
}
