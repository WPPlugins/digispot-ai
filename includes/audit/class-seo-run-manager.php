<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * SEO Run Manager
 *
 * Manages analysis runs with UUID tracking for historical analysis.
 * Each run represents a site-wide or single-page analysis session.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit
 */

class Digispot_SEO_Run_Manager {

	/**
	 * Start a new analysis run
	 *
	 * @param int    $total_pages Number of pages to analyze
	 * @param int    $user_id User triggering the run
	 * @param string $trigger_type 'manual', 'auto', 'save_post', 'bulk'
	 * @return string Run ID (UUID)
	 */
	public static function start_run( $total_pages = 1, $user_id = 0, $trigger_type = 'manual' ) {
		global $wpdb;

		$run_id = wp_generate_uuid4();
		$table  = $wpdb->prefix . 'digispot_seo_runs';

		$wpdb->insert(
			$table,
			array(
				'run_id'        => $run_id,
				'started_at'    => current_time( 'mysql' ),
				'total_pages'   => $total_pages,
				'status'        => 'running',
				'triggered_by'  => $user_id > 0 ? $user_id : get_current_user_id(),
				'trigger_type'  => $trigger_type,
			),
			array( '%s', '%s', '%d', '%s', '%d', '%s' )
		);

		Digispot_Logger::debug( "Digispot SEO: Started run {$run_id} for {$total_pages} pages" );

		return $run_id;
	}

	/**
	 * Complete an analysis run
	 *
	 * @param string $run_id Run ID
	 * @param int    $pages_analyzed Number of pages successfully analyzed
	 * @param int    $pages_improved Number of pages with improved scores
	 * @param int    $pages_declined Number of pages with declined scores
	 * @return bool Success
	 */
	public static function complete_run( $run_id, $pages_analyzed = 0, $pages_improved = 0, $pages_declined = 0 ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_runs';

		$result = $wpdb->update(
			$table,
			array(
				'completed_at'    => current_time( 'mysql' ),
				'pages_analyzed'  => $pages_analyzed,
				'pages_improved'  => $pages_improved,
				'pages_declined'  => $pages_declined,
				'status'          => 'completed',
			),
			array( 'run_id' => $run_id ),
			array( '%s', '%d', '%d', '%d', '%s' ),
			array( '%s' )
		);

		$execution_time = self::get_run_duration( $run_id );
		Digispot_Logger::info( "Digispot SEO: Completed run {$run_id} in {$execution_time}s - {$pages_analyzed} pages, {$pages_improved} improved, {$pages_declined} declined" );

		return $result !== false;
	}

	/**
	 * Mark a run as failed
	 *
	 * @param string $run_id Run ID
	 * @param string $error_message Error message
	 * @return bool Success
	 */
	public static function fail_run( $run_id, $error_message = '' ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_runs';

		$result = $wpdb->update(
			$table,
			array(
				'status'      => 'failed',
				'completed_at' => current_time( 'mysql' ),
			),
			array( 'run_id' => $run_id ),
			array( '%s', '%s' ),
			array( '%s' )
		);

		Digispot_Logger::error( "Digispot SEO: Run {$run_id} failed - {$error_message}" );

		return $result !== false;
	}

	/**
	 * Get run details
	 *
	 * @param string $run_id Run ID
	 * @return object|null Run data
	 */
	public static function get_run( $run_id ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_runs';

		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM $table WHERE run_id = %s",
				$run_id
			)
		);
	}

	/**
	 * Get latest run
	 *
	 * @param string $status Filter by status (optional)
	 * @return object|null Run data
	 */
	public static function get_latest_run( $status = null ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_runs';

		if ( $status ) {
			return $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM $table WHERE status = %s ORDER BY started_at DESC LIMIT 1",
					$status
				)
			);
		}

		return $wpdb->get_row(
			"SELECT * FROM $table ORDER BY started_at DESC LIMIT 1"
		);
	}

	/**
	 * Get all runs with pagination
	 *
	 * @param int $page Page number (1-indexed)
	 * @param int $per_page Items per page
	 * @return array Runs
	 */
	public static function get_runs( $page = 1, $per_page = 20 ) {
		global $wpdb;

		$table  = $wpdb->prefix . 'digispot_seo_runs';
		$offset = ( $page - 1 ) * $per_page;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM $table ORDER BY started_at DESC LIMIT %d OFFSET %d",
				$per_page,
				$offset
			)
		);
	}

	/**
	 * Get total run count
	 *
	 * @return int Total runs
	 */
	public static function get_run_count() {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_runs';

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" );
	}

	/**
	 * Get run duration in seconds
	 *
	 * @param string $run_id Run ID
	 * @return float Duration in seconds
	 */
	public static function get_run_duration( $run_id ) {
		$run = self::get_run( $run_id );

		if ( ! $run || ! $run->completed_at ) {
			return 0;
		}

		$start = strtotime( $run->started_at );
		$end   = strtotime( $run->completed_at );

		return round( $end - $start, 2 );
	}

	/**
	 * Increment pages_analyzed counter
	 *
	 * @param string $run_id Run ID
	 * @return bool Success
	 */
	public static function increment_analyzed( $run_id ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_runs';

		return $wpdb->query(
			$wpdb->prepare(
				"UPDATE $table SET pages_analyzed = pages_analyzed + 1 WHERE run_id = %s",
				$run_id
			)
		) !== false;
	}

	/**
	 * Increment pages_improved counter
	 *
	 * @param string $run_id Run ID
	 * @return bool Success
	 */
	public static function increment_improved( $run_id ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_runs';

		return $wpdb->query(
			$wpdb->prepare(
				"UPDATE $table SET pages_improved = pages_improved + 1 WHERE run_id = %s",
				$run_id
			)
		) !== false;
	}

	/**
	 * Increment pages_declined counter
	 *
	 * @param string $run_id Run ID
	 * @return bool Success
	 */
	public static function increment_declined( $run_id ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_runs';

		return $wpdb->query(
			$wpdb->prepare(
				"UPDATE $table SET pages_declined = pages_declined + 1 WHERE run_id = %s",
				$run_id
			)
		) !== false;
	}
}
