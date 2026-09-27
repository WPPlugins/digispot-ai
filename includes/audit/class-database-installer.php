<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Database Installer for SEO Audit System
 *
 * Creates and manages 5 tables for SEO analysis:
 * - digispot_seo_runs: Track each analysis run with UUID
 * - digispot_seo_analysis: Main analysis cache with scores and metrics
 * - digispot_seo_issues: Individual checker results and recommendations
 * - digispot_seo_history: Historical snapshots for trend tracking
 * - digispot_seo_queue: Async processing queue with priority and retry logic
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit
 */

class Digispot_SEO_Database_Installer {

	/**
	 * Create all SEO audit tables
	 *
	 * Uses dbDelta() for safe table creation/updates
	 */
	public function create_tables() {
		global $wpdb;
		require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );

		$charset_collate = $wpdb->get_charset_collate();

		// Table 1: SEO Analysis Runs - Track each analysis run with UUID
		$table_runs = $wpdb->prefix . 'digispot_seo_runs';
		$sql_runs   = "CREATE TABLE $table_runs (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			run_id CHAR(36) NOT NULL,
			started_at DATETIME NOT NULL,
			completed_at DATETIME NULL,
			total_pages SMALLINT UNSIGNED DEFAULT 0,
			pages_analyzed SMALLINT UNSIGNED DEFAULT 0,
			pages_improved SMALLINT UNSIGNED DEFAULT 0,
			pages_declined SMALLINT UNSIGNED DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			triggered_by BIGINT UNSIGNED NULL,
			trigger_type VARCHAR(20) DEFAULT 'manual',
			PRIMARY KEY  (id),
			UNIQUE KEY idx_run_id (run_id),
			KEY idx_started_at (started_at),
			KEY idx_status (status)
		) $charset_collate;";

		dbDelta( $sql_runs );

		// Table 2: Main SEO Analysis Cache
		$table_analysis = $wpdb->prefix . 'digispot_seo_analysis';
		$sql_analysis   = "CREATE TABLE $table_analysis (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			post_id BIGINT UNSIGNED NOT NULL,
			run_id CHAR(36) NULL,
			post_type VARCHAR(20) NOT NULL DEFAULT 'post',
			overall_score TINYINT UNSIGNED DEFAULT 0,
			meta_score TINYINT UNSIGNED DEFAULT 0,
			content_score TINYINT UNSIGNED DEFAULT 0,
			technical_score TINYINT UNSIGNED DEFAULT 0,
			readability_score TINYINT UNSIGNED DEFAULT 0,
			grade VARCHAR(20) DEFAULT 'poor',
			total_issues SMALLINT UNSIGNED DEFAULT 0,
			critical_issues SMALLINT UNSIGNED DEFAULT 0,
			warning_issues SMALLINT UNSIGNED DEFAULT 0,
			info_issues SMALLINT UNSIGNED DEFAULT 0,
			success_issues SMALLINT UNSIGNED DEFAULT 0,
			has_title BOOLEAN DEFAULT 0,
			has_description BOOLEAN DEFAULT 0,
			has_focus_keyword BOOLEAN DEFAULT 0,
			has_og_image BOOLEAN DEFAULT 0,
			has_schema BOOLEAN DEFAULT 0,
			has_canonical BOOLEAN DEFAULT 0,
			focus_keyword VARCHAR(255),
			keyword_in_title BOOLEAN DEFAULT 0,
			keyword_in_description BOOLEAN DEFAULT 0,
			keyword_in_content BOOLEAN DEFAULT 0,
			keyword_density DECIMAL(4,2) DEFAULT 0.00,
			word_count SMALLINT UNSIGNED DEFAULT 0,
			content_hash CHAR(32) NOT NULL,
			last_analyzed DATETIME NOT NULL,
			created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_post_id (post_id),
			KEY idx_run_id (run_id),
			KEY idx_overall_score (overall_score),
			KEY idx_grade (grade),
			KEY idx_post_type (post_type),
			KEY idx_content_hash (content_hash),
			KEY idx_last_analyzed (last_analyzed),
			KEY idx_composite_filter (post_type, overall_score, grade)
		) $charset_collate;";

		dbDelta( $sql_analysis );

		// Table 3: Individual SEO Issues
		$table_issues = $wpdb->prefix . 'digispot_seo_issues';
		$sql_issues   = "CREATE TABLE $table_issues (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			analysis_id BIGINT UNSIGNED NOT NULL,
			post_id BIGINT UNSIGNED NOT NULL,
			run_id CHAR(36) NULL,
			checker_id VARCHAR(50) NOT NULL,
			checker_name VARCHAR(100) NOT NULL,
			category VARCHAR(20) NOT NULL,
			severity VARCHAR(20) NOT NULL DEFAULT 'info',
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			score TINYINT UNSIGNED DEFAULT 0,
			message TEXT,
			recommendation TEXT,
			data LONGTEXT,
			fixed_manually BOOLEAN DEFAULT 0,
			ignored BOOLEAN DEFAULT 0,
			fixed_by BIGINT UNSIGNED NULL,
			fixed_at DATETIME NULL,
			ignore_reason TEXT,
			created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY idx_analysis_id (analysis_id),
			KEY idx_post_id (post_id),
			KEY idx_run_id (run_id),
			KEY idx_checker_id (checker_id),
			KEY idx_severity (severity),
			KEY idx_category (category),
			KEY idx_status (status),
			KEY idx_fixed_manually (fixed_manually),
			KEY idx_ignored (ignored),
			KEY idx_composite_lookup (post_id, severity, category),
			KEY idx_composite_run (run_id, post_id, checker_id)
		) $charset_collate;";

		dbDelta( $sql_issues );

		// Table 4: Historical Snapshots - Track SEO improvements over time
		$table_history = $wpdb->prefix . 'digispot_seo_history';
		$sql_history   = "CREATE TABLE $table_history (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			post_id BIGINT UNSIGNED NOT NULL,
			run_id CHAR(36) NOT NULL,
			overall_score TINYINT UNSIGNED DEFAULT 0,
			meta_score TINYINT UNSIGNED DEFAULT 0,
			content_score TINYINT UNSIGNED DEFAULT 0,
			technical_score TINYINT UNSIGNED DEFAULT 0,
			readability_score TINYINT UNSIGNED DEFAULT 0,
			grade VARCHAR(20) DEFAULT 'poor',
			critical_issues SMALLINT UNSIGNED DEFAULT 0,
			warning_issues SMALLINT UNSIGNED DEFAULT 0,
			info_issues SMALLINT UNSIGNED DEFAULT 0,
			analyzed_at DATETIME NOT NULL,
			snapshot_data LONGTEXT,
			PRIMARY KEY  (id),
			KEY idx_post_id (post_id),
			KEY idx_run_id (run_id),
			KEY idx_analyzed_at (analyzed_at),
			KEY idx_composite_trends (post_id, analyzed_at)
		) $charset_collate;";

		dbDelta( $sql_history );

		// Table 5: Async Processing Queue
		$table_queue = $wpdb->prefix . 'digispot_seo_queue';
		$sql_queue   = "CREATE TABLE $table_queue (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			post_id BIGINT UNSIGNED NOT NULL,
			post_type VARCHAR(20) NOT NULL,
			run_id CHAR(36) NULL,
			priority TINYINT UNSIGNED DEFAULT 5,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			attempts TINYINT UNSIGNED DEFAULT 0,
			max_attempts TINYINT UNSIGNED DEFAULT 3,
			locked_at DATETIME NULL,
			locked_by VARCHAR(100) NULL,
			started_at DATETIME NULL,
			completed_at DATETIME NULL,
			error_message TEXT,
			created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_post_id (post_id),
			KEY idx_run_id (run_id),
			KEY idx_status (status),
			KEY idx_priority (priority),
			KEY idx_locked_at (locked_at),
			KEY idx_composite_queue (status, priority, created_at)
		) $charset_collate;";

		dbDelta( $sql_queue );

		// Store database version for future migrations
		update_option( 'digispot_seo_db_version', '2.0.0' );

		// Verify table creation and set transient if failed
		if ( ! $this->tables_exist() ) {
			Digispot_Logger::error( 'Digispot AI: Database tables failed to install properly via dbDelta.' );
			set_transient( 'digispot_db_install_failed', true, 60 );
		}
	}

	/**
	 * Drop all SEO audit tables (for uninstall)
	 *
	 * @param bool $confirm Safety confirmation
	 */
	public function drop_tables( $confirm = false ) {
		if ( ! $confirm ) {
			return;
		}

		global $wpdb;

		$tables = array(
			$wpdb->prefix . 'digispot_seo_runs',
			$wpdb->prefix . 'digispot_seo_analysis',
			$wpdb->prefix . 'digispot_seo_issues',
			$wpdb->prefix . 'digispot_seo_history',
			$wpdb->prefix . 'digispot_seo_queue',
		);

		foreach ( $tables as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS $table" );
		}

		delete_option( 'digispot_seo_db_version' );
	}

	/**
	 * Check if tables exist
	 *
	 * @return bool True if all tables exist
	 */
	public function tables_exist() {
		global $wpdb;

		$tables = array(
			$wpdb->prefix . 'digispot_seo_runs',
			$wpdb->prefix . 'digispot_seo_analysis',
			$wpdb->prefix . 'digispot_seo_issues',
			$wpdb->prefix . 'digispot_seo_history',
			$wpdb->prefix . 'digispot_seo_queue',
		);

		foreach ( $tables as $table ) {
			if ( $wpdb->get_var( "SHOW TABLES LIKE '$table'" ) !== $table ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Clean up old queue entries
	 *
	 * Removes completed/failed entries older than 24 hours
	 */
	public function cleanup_queue() {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_queue';

		// Delete completed entries older than 24 hours. updated_at is filled by
		// the column's CURRENT_TIMESTAMP default/on-update, i.e. the DB clock,
		// so the threshold must come from the DB clock too (the old gmdate()
		// threshold was wrong whenever the DB clock isn't UTC).
		$wpdb->query(
			"DELETE FROM $table
			WHERE status IN ('completed', 'failed')
			AND updated_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)"
		);

		// Release locks older than 5 minutes (stuck processes). locked_at is
		// written with current_time('mysql') (WP-local clock), so compare on
		// the same clock — this is a backstop; process_queue() now reclaims
		// stalled rows itself on every tick.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE $table
				SET status = 'pending', locked_at = NULL, locked_by = NULL
				WHERE status = 'processing'
				AND locked_at < %s",
				gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 5 * MINUTE_IN_SECONDS )
			)
		);
	}

	/**
	 * Clean up old history entries
	 *
	 * Removes historical snapshots older than 90 days
	 */
	public function cleanup_history() {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_history';

		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM $table
				WHERE analyzed_at < %s",
				gmdate( 'Y-m-d H:i:s', strtotime( '-90 days' ) )
			)
		);

		return $deleted;
	}

	/**
	 * Clean up old runs
	 *
	 * Removes completed runs older than 90 days
	 */
	public function cleanup_runs() {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_runs';

		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM $table
				WHERE status = 'completed'
				AND completed_at < %s",
				gmdate( 'Y-m-d H:i:s', strtotime( '-90 days' ) )
			)
		);

		return $deleted;
	}
}
