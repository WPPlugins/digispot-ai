<?php
/**
 * Per-source import progress, persisted so a page reload can resume a run.
 *
 * One small option (autoload off), written once per batch:
 * digispot_migration_progress = {
 *   <source>: { status: running|done|failed, task, task_done, after_id,
 *               totals: { processed_posts, processed_redirects, fields,
 *                         skipped, not_imported, errors },
 *               started_at, updated_at, finished_at, error }
 * }
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/abstract-importer.php';
require_once __DIR__ . '/class-migration-session.php';

final class Digispot_Migration_Progress {

	const OPTION = 'digispot_migration_progress';

	/** @return array<string, array> */
	public static function all(): array {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	public static function get( string $source ): ?array {
		$all = self::all();
		return isset( $all[ $source ] ) && is_array( $all[ $source ] ) ? $all[ $source ] : null;
	}

	/**
	 * Begin a run. Each run is one import session (see
	 * Digispot_Migration_Session): its id tags every change in the SEO change
	 * history so the whole run can be undone.
	 *
	 * @param string $mode keep | overwrite.
	 */
	public static function start( string $source, string $mode = 'keep' ): array {
		$now      = time();
		$importer = class_exists( 'Digispot_Migration_Detector' ) ? Digispot_Migration_Detector::importer( $source ) : null;
		$session  = Digispot_Migration_Session::start( $source, $importer ? $importer->label() : $source, $mode );
		return self::put(
			$source,
			array(
				'session_id'  => $session['id'],
				'mode'        => $session['mode'],
				'status'      => 'running',
				'task'        => null,
				'task_done'   => false,
				'after_id'    => 0,
				'totals'      => self::empty_totals(),
				'started_at'  => $now,
				'updated_at'  => $now,
				'finished_at' => null,
				'error'       => null,
			)
		);
	}

	/**
	 * Merge one batch result into the run and advance the cursor.
	 *
	 * @param array $result Importer batch result (processed, next_after_id, done, stats).
	 */
	public static function record( string $source, string $task, array $result ): array {
		$row = self::get( $source );
		if ( null === $row ) {
			$row = self::start( $source );
		}

		$totals = isset( $row['totals'] ) && is_array( $row['totals'] ) ? $row['totals'] : self::empty_totals();
		if ( 'postmeta' === $task ) {
			$totals['processed_posts'] = (int) ( $totals['processed_posts'] ?? 0 ) + (int) ( $result['processed'] ?? 0 );
		} elseif ( 'redirects' === $task ) {
			$totals['processed_redirects'] = (int) ( $totals['processed_redirects'] ?? 0 ) + (int) ( $result['processed'] ?? 0 );
		}
		if ( isset( $result['stats'] ) && is_array( $result['stats'] ) ) {
			$merged = Digispot_Import_Stats::merge( $totals, $result['stats'] );
			$totals = array_merge( $totals, $merged );
		}

		$row['status']     = 'running';
		$row['task']       = $task;
		$row['task_done']  = 'settings' === $task ? true : ! empty( $result['done'] );
		$row['after_id']   = (int) ( $result['next_after_id'] ?? 0 );
		$row['totals']     = $totals;
		$row['updated_at'] = time();
		$row['error']      = null;
		return self::put( $source, $row );
	}

	/**
	 * @param string $fingerprint Source data signature at finish time (see
	 *                            Digispot_Importer_Base::fingerprint()).
	 */
	public static function finish( string $source, string $fingerprint = '' ): array {
		$row                = self::get( $source ) ?? self::start( $source );
		$row['fingerprint'] = $fingerprint;
		$row['status']      = 'done';
		$row['task_done']   = true;
		$row['finished_at'] = time();
		$row['updated_at']  = time();
		$row['error']       = null;
		if ( ! empty( $row['session_id'] ) ) {
			Digispot_Migration_Session::update(
				(string) $row['session_id'],
				array(
					'status'      => 'done',
					'finished_at' => $row['finished_at'],
					'rows'        => Digispot_Migration_Session::row_count( (string) $row['session_id'] ),
				)
			);
		}
		return self::put( $source, $row );
	}

	/** The run's changes were all undone: the source reads as not imported again. */
	public static function mark_undone( string $source ): ?array {
		$row = self::get( $source );
		if ( null === $row ) {
			return null;
		}
		$row['status']     = 'undone';
		$row['updated_at'] = time();
		return self::put( $source, $row );
	}

	/**
	 * Session of the source's current run, opening one for a run that
	 * started before sessions existed (or a progress row without one).
	 */
	public static function session_id( string $source ): string {
		$row = self::get( $source );
		if ( null === $row ) {
			$row = self::start( $source );
		}
		if ( empty( $row['session_id'] ) || ! Digispot_Migration_Session::get( (string) $row['session_id'] ) ) {
			$importer          = class_exists( 'Digispot_Migration_Detector' ) ? Digispot_Migration_Detector::importer( $source ) : null;
			$session           = Digispot_Migration_Session::start( $source, $importer ? $importer->label() : $source, (string) ( $row['mode'] ?? 'keep' ) );
			$row['session_id'] = $session['id'];
			$row['mode']       = $session['mode'];
			self::put( $source, $row );
		}
		return (string) $row['session_id'];
	}

	public static function fail( string $source, string $message ): array {
		$row               = self::get( $source ) ?? self::start( $source );
		$row['status']     = 'failed';
		$row['error']      = wp_strip_all_tags( $message );
		$row['updated_at'] = time();
		return self::put( $source, $row );
	}

	public static function empty_totals(): array {
		return array(
			'processed_posts'     => 0,
			'processed_redirects' => 0,
			'fields'              => array(),
			'skipped'             => array(),
			'not_imported'        => array(),
			'errors'              => array(
				'count'  => 0,
				'sample' => array(),
			),
		);
	}

	/**
	 * Shape for REST: maps keep object form so an empty map is {} not [].
	 */
	public static function for_response( ?array $row ): ?array {
		if ( null === $row ) {
			return null;
		}
		$totals = isset( $row['totals'] ) && is_array( $row['totals'] ) ? array_merge( self::empty_totals(), $row['totals'] ) : self::empty_totals();
		foreach ( array( 'fields', 'skipped', 'not_imported' ) as $k ) {
			$totals[ $k ] = (object) ( is_array( $totals[ $k ] ) ? $totals[ $k ] : array() );
		}
		$row['totals'] = $totals;
		return $row;
	}

	private static function put( string $source, array $row ): array {
		// Only this source's row is written; other sources' rows are read fresh.
		Digispot_Migration_Session::locked_option_update(
			self::OPTION,
			static function ( $all ) use ( $source, $row ) {
				$all            = is_array( $all ) ? $all : array();
				$all[ $source ] = $row;
				return $all;
			}
		);
		return $row;
	}
}
