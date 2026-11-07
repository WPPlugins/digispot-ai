<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Database Installer for SEO Audit System
 *
 * Creates and manages 6 tables for SEO analysis:
 * - digispot_seo_runs: Track each analysis run with UUID
 * - digispot_seo_analysis: Main analysis cache with scores and metrics
 * - digispot_seo_issues: Individual checker results and recommendations
 * - digispot_seo_history: Historical snapshots for trend tracking
 * - digispot_seo_queue: Async processing queue with priority and retry logic
 * - digispot_seo_pack_scores: Latest per-pack score per post (2.1.0)
 * - digispot_content_facts / digispot_content_terms: Content tab facts (2.2.0)
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit
 */

class Digispot_SEO_Database_Installer {

	/**
	 * Bumped when a table is added/changed additively (new nullable/defaulted
	 * columns, new indexes, new tables) — never for a destructive change.
	 * 2.0.0 was 1.0.0's shipped schema; 2.1.0 adds digispot_seo_pack_scores;
	 * 2.2.0 adds digispot_content_facts + digispot_content_terms.
	 * 2.2.2 adds idx_issue_summary on digispot_seo_issues (site issue summary).
	 */
	const DB_VERSION = '2.2.2';

	/**
	 * Version-gated ensure-schema, called on every request from
	 * init_seo_audit() (module-gated). WordPress.org updates do not fire the
	 * activation hook, so this is what actually gets an auto-updated site's
	 * schema current — create_tables() is dbDelta-idempotent, so re-running
	 * it against an already-current site is a fast no-op (one option read).
	 */
	public static function ensure_schema() {
		if ( get_option( 'digispot_seo_db_version' ) !== self::DB_VERSION ) {
			( new self() )->create_tables();
		}
	}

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
			has_title TINYINT(1) DEFAULT 0,
			has_description TINYINT(1) DEFAULT 0,
			has_focus_keyword TINYINT(1) DEFAULT 0,
			has_og_image TINYINT(1) DEFAULT 0,
			has_schema TINYINT(1) DEFAULT 0,
			has_canonical TINYINT(1) DEFAULT 0,
			focus_keyword VARCHAR(255),
			keyword_in_title TINYINT(1) DEFAULT 0,
			keyword_in_description TINYINT(1) DEFAULT 0,
			keyword_in_content TINYINT(1) DEFAULT 0,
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
			fixed_manually TINYINT(1) DEFAULT 0,
			ignored TINYINT(1) DEFAULT 0,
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
			KEY idx_composite_run (run_id, post_id, checker_id),
			KEY idx_issue_summary (post_id, status, severity, score, checker_id)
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

		// Table 6: Pack Scores (2.1.0) — one row per post per pack, latest only.
		// Additive: legacy meta/content/technical/readability columns on
		// digispot_seo_analysis are untouched and keep being written the same way.
		$table_pack_scores = $wpdb->prefix . 'digispot_seo_pack_scores';
		$sql_pack_scores   = "CREATE TABLE $table_pack_scores (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			post_id BIGINT UNSIGNED NOT NULL,
			run_id CHAR(36) NULL,
			pack VARCHAR(20) NOT NULL,
			score TINYINT UNSIGNED NOT NULL DEFAULT 0,
			checks SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			issues SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_post_pack (post_id, pack),
			KEY idx_run_id (run_id),
			KEY idx_pack_score (pack, score)
		) $charset_collate;";

		dbDelta( $sql_pack_scores );

		// Tables 7-8: Content facts + phrases (2.2.0) — one facts row per post,
		// up to 30 phrase rows per post. Filled at audit time and by the
		// backfill (Digispot_Content_Facts); no shipped table changes.
		$table_facts = $wpdb->prefix . 'digispot_content_facts';
		$sql_facts   = "CREATE TABLE $table_facts (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			post_id BIGINT UNSIGNED NOT NULL,
			post_type VARCHAR(20) NOT NULL DEFAULT 'post',
			page_role VARCHAR(20) NOT NULL DEFAULT 'page',
			word_count INT UNSIGNED NOT NULL DEFAULT 0,
			is_thin TINYINT(1) NOT NULL DEFAULT 0,
			heading_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			h1_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
			h2_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			skipped_levels TINYINT UNSIGNED NOT NULL DEFAULT 0,
			empty_headings TINYINT UNSIGNED NOT NULL DEFAULT 0,
			flesch_score DECIMAL(5,1) NULL,
			internal_links_out SMALLINT UNSIGNED NULL,
			intent VARCHAR(20) NOT NULL DEFAULT 'unknown',
			intent_secondary VARCHAR(20) NOT NULL DEFAULT '',
			intent_confidence VARCHAR(10) NOT NULL DEFAULT 'low',
			keyword_intent VARCHAR(20) NOT NULL DEFAULT '',
			intent_mismatch TINYINT(1) NOT NULL DEFAULT 0,
			outline LONGTEXT NULL,
			signals TEXT NULL,
			facts_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
			computed_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_post_id (post_id),
			KEY idx_intent (intent),
			KEY idx_thin (is_thin),
			KEY idx_version (facts_version)
		) $charset_collate;";

		dbDelta( $sql_facts );

		$table_terms = $wpdb->prefix . 'digispot_content_terms';
		// utf8mb4 unique (post_id, n, term): BIGINT 8 + TINYINT 1 + 4*len.
		// VARCHAR(191) is 773 bytes and MySQL 5.6 COMPACT rejects it (>767).
		// 180 chars is 729 bytes. Never shorten a column that would cut a stored term.
		$term_len = 180;
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_terms ) ) === $table_terms ) {
			$longest = (int) $wpdb->get_var( "SELECT MAX(CHAR_LENGTH(term)) FROM `{$table_terms}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $longest > 180 ) {
				$term_len = 191;
			}
		}
		$sql_terms   = "CREATE TABLE $table_terms (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			post_id BIGINT UNSIGNED NOT NULL,
			n TINYINT UNSIGNED NOT NULL,
			term VARCHAR({$term_len}) NOT NULL,
			frequency SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			rank_in_page TINYINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_post_term (post_id,n,term),
			KEY idx_n_term (n,term),
			KEY idx_post_id (post_id)
		) $charset_collate;";

		dbDelta( $sql_terms );

		// The content backfill also fills the link map, whose tables were
		// only ever created on activation (an auto-updated site may lack them).
		if ( class_exists( 'Digispot_Link_Counter' ) ) {
			( new Digispot_Link_Counter() )->create_tables();
		}

		// Verify table creation before recording the version — ensure_schema()
		// re-runs create_tables() on every request until the version option
		// matches, so a failed dbDelta must never get marked as done (that
		// would strand a site on a half-created schema with no retry).
		if ( $this->tables_exist() ) {
			update_option( 'digispot_seo_db_version', self::DB_VERSION );
			// Already-audited pages get their content facts in the background.
			if ( class_exists( 'Digispot_Content_Facts' ) ) {
				Digispot_Content_Facts::schedule();
			}
		} else {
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
			$wpdb->prefix . 'digispot_seo_pack_scores',
			$wpdb->prefix . 'digispot_content_facts',
			$wpdb->prefix . 'digispot_content_terms',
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
			$wpdb->prefix . 'digispot_seo_pack_scores',
			$wpdb->prefix . 'digispot_content_facts',
			$wpdb->prefix . 'digispot_content_terms',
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
	 * Removes runs started more than 90 days ago (single-page runs are never
	 * marked completed, so the status can't be the test).
	 */
	public function cleanup_runs() {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_runs';

		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM $table
				WHERE started_at < %s",
				gmdate( 'Y-m-d H:i:s', strtotime( '-90 days' ) )
			)
		);

		return $deleted;
	}
}
