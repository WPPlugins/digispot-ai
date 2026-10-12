<?php
/**
 * Centralized Database Manager
 *
 * Manages all 17 database tables used by Digispot AI:
 * - Creation during activation
 * - Cleanup jobs to prevent bloat
 * - Uninstallation cleanup
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Load dependencies
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-database-helper.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-logger.php';

class Digispot_Database_Manager {

	/**
	 * Get all table names used by the plugin
	 *
	 * @return array List of table names (without prefix)
	 */
	public static function get_all_tables() {
		return array(
			// SEO Audit Module (3 tables)
			'digispot_seo_analysis'       => 'Main SEO analysis cache with scores',
			'digispot_seo_issues'         => 'Individual checker results',
			'digispot_seo_queue'          => 'Async processing queue',

			// Google Services Module (8 tables)
			'digispot_page_metrics'       => 'Page-level Google metrics',
			'digispot_business_metrics'   => 'Google Business Profile metrics',
			'digispot_metrics_daily'      => 'Daily snapshot history',
			'digispot_sync_jobs'          => 'Background sync jobs',
			'digispot_summary_cache'      => 'Summary data cache',
			'digispot_top_pages_cache'    => 'Top pages cache',
			'digispot_api_logs'           => 'Google API call logs',
			'digispot_gsc_country_stats'  => 'Country-level search stats',

			// Core Features (6 tables)
			'digispot_redirects'          => '301/302 redirect management',
			'digispot_site_settings'      => 'Plugin settings and configuration',
			'digispot_local_seo_data'     => 'Local business information',
			'digispot_google_connections' => 'Google OAuth connections',
			'digispot_robots_config'      => 'Robots.txt configuration',
			'digispot_internal_links'     => 'Internal link tracking',

			// Digispot Cloud (1 table)
			'digispot_lookup_cache'       => 'Cached free lookups: keyword demand, domain age, CrUX, PageSpeed',
		);
	}

	/**
	 * Get table statistics
	 *
	 * @return array Table sizes and row counts
	 */
	public static function get_table_stats() {
		global $wpdb;

		$tables = self::get_all_tables();
		$stats  = array();

		foreach ( array_keys( $tables ) as $table_suffix ) {
			$table_name = $wpdb->prefix . $table_suffix;

			// Check if table exists
			if ( ! Digispot_Database_Helper::table_exists( $table_name ) ) {
				continue;
			}

			$row_count = Digispot_Database_Helper::safe_get_var(
				"SELECT COUNT(*) FROM %i",
				$table_name
			);

			$table_size = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT ROUND(((data_length + index_length) / 1024 / 1024), 2)
					FROM information_schema.TABLES
					WHERE table_schema = %s
					AND table_name = %s",
					DB_NAME,
					$table_name
				)
			);

			$stats[ $table_suffix ] = array(
				'rows'    => (int) $row_count,
				'size_mb' => (float) $table_size,
			);
		}

		return $stats;
	}

	/**
	 * Schedule automated cleanup jobs
	 *
	 * Prevents database bloat by:
	 * - Cleaning old queue entries
	 * - Removing old API logs
	 * - Pruning stale cache entries
	 */
	public static function schedule_cleanup_jobs() {
		// Cleanup old SEO queue entries (failed/completed jobs older than 7 days)
		if ( ! wp_next_scheduled( 'digispot_cleanup_seo_queue' ) ) {
			wp_schedule_event( time(), 'daily', 'digispot_cleanup_seo_queue' );
		}

		// Cleanup old API logs (older than 30 days)
		if ( ! wp_next_scheduled( 'digispot_cleanup_api_logs' ) ) {
			wp_schedule_event( time(), 'daily', 'digispot_cleanup_api_logs' );
		}

		// Cleanup old sync jobs (completed jobs older than 14 days)
		if ( ! wp_next_scheduled( 'digispot_cleanup_sync_jobs' ) ) {
			wp_schedule_event( time(), 'daily', 'digispot_cleanup_sync_jobs' );
		}

		// Cleanup old daily snapshots (older than 90 days)
		if ( ! wp_next_scheduled( 'digispot_cleanup_old_snapshots' ) ) {
			wp_schedule_event( time(), 'weekly', 'digispot_cleanup_old_snapshots' );
		}

		// Vacuum caches (remove stale entries older than 7 days)
		if ( ! wp_next_scheduled( 'digispot_cleanup_caches' ) ) {
			wp_schedule_event( time(), 'daily', 'digispot_cleanup_caches' );
		}
	}

	/**
	 * Cleanup old SEO queue entries
	 *
	 * Removes:
	 * - Completed jobs older than 7 days
	 * - Failed jobs older than 7 days (after max retries)
	 */
	public static function cleanup_seo_queue() {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_queue';

		if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
			return;
		}

		$deleted = Digispot_Database_Helper::safe_query(
			"DELETE FROM %i
			WHERE status IN ('completed', 'failed')
			AND created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)",
			$table
		);

		if ( $deleted > 0 ) {
			Digispot_Logger::info( 'Cleanup: Removed old SEO queue entries', array( 'deleted' => $deleted ) );
		}
	}

	/**
	 * Cleanup old API logs
	 *
	 * Keeps only last 30 days of Google API call logs
	 */
	public static function cleanup_api_logs() {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_api_logs';

		if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
			return;
		}

		$deleted = Digispot_Database_Helper::safe_query(
			"DELETE FROM %i WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)",
			$table
		);

		if ( $deleted > 0 ) {
			Digispot_Logger::info( 'Cleanup: Removed old API logs', array( 'deleted' => $deleted ) );
		}
	}

	/**
	 * Cleanup old sync jobs
	 *
	 * Removes completed jobs older than 14 days
	 */
	public static function cleanup_sync_jobs() {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_sync_jobs';

		if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
			return;
		}

		$deleted = Digispot_Database_Helper::safe_query(
			"DELETE FROM %i
			WHERE status = 'completed'
			AND completed_at < DATE_SUB(NOW(), INTERVAL 14 DAY)",
			$table
		);

		if ( $deleted > 0 ) {
			Digispot_Logger::info( 'Cleanup: Removed old sync jobs', array( 'deleted' => $deleted ) );
		}
	}

	/**
	 * Cleanup old daily snapshots
	 *
	 * Keeps only last 90 days of historical data
	 */
	public static function cleanup_old_snapshots() {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_metrics_daily';

		if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
			return;
		}

		$deleted = Digispot_Database_Helper::safe_query(
			"DELETE FROM %i WHERE snapshot_date < DATE_SUB(NOW(), INTERVAL 90 DAY)",
			$table
		);

		if ( $deleted > 0 ) {
			Digispot_Logger::info( 'Cleanup: Removed old snapshots', array( 'deleted' => $deleted ) );
		}

		// SEO audit history and run rows: 90 days.
		if ( ! class_exists( 'Digispot_SEO_Database_Installer' ) ) {
			require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-database-installer.php';
		}
		$installer = new Digispot_SEO_Database_Installer();
		$installer->cleanup_history();
		$installer->cleanup_runs();

		// 1.0.0 kept a full copy of the post in a new meta row on every SEO save
		// (_digispot_backup_<timestamp>); change history replaced it.
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key REGEXP '^_digispot_backup_[0-9]+$'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
	}

	/**
	 * Cleanup stale cache entries
	 *
	 * Removes cache entries older than 7 days
	 */
	public static function cleanup_caches() {
		global $wpdb;

		$cache_tables = array(
			$wpdb->prefix . 'digispot_summary_cache',
			$wpdb->prefix . 'digispot_top_pages_cache',
		);

		$total_deleted = 0;

		foreach ( $cache_tables as $table ) {
			if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
				continue;
			}

			$deleted = Digispot_Database_Helper::safe_query(
				"DELETE FROM %i WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)",
				$table
			);

			$total_deleted += $deleted;
		}

		if ( class_exists( 'Digispot_Lookup_Cache' ) ) {
			$total_deleted += Digispot_Lookup_Cache::purge_expired();
		}

		if ( $total_deleted > 0 ) {
			Digispot_Logger::info( 'Cleanup: Removed stale cache entries', array( 'deleted' => $total_deleted ) );
		}
	}

	/**
	 * Optimize all tables
	 *
	 * Runs OPTIMIZE TABLE on all plugin tables
	 * Should be run weekly or monthly to reclaim space
	 */
	public static function optimize_tables() {
		global $wpdb;

		$tables   = self::get_all_tables();
		$optimized = 0;

		foreach ( array_keys( $tables ) as $table_suffix ) {
			$table_name = $wpdb->prefix . $table_suffix;

			if ( ! Digispot_Database_Helper::table_exists( $table_name ) ) {
				continue;
			}

			// OPTIMIZE TABLE doesn't support placeholders
			$result = $wpdb->query( "OPTIMIZE TABLE `{$table_name}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			if ( $result !== false ) {
				$optimized++;
			}
		}

		Digispot_Logger::info( 'Database optimization complete', array( 'tables_optimized' => $optimized ) );

		return $optimized;
	}
}
