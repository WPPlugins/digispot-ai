<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Uninstall cleanup — preserve user SEO content by default (Yoast / Rank Math style).
 *
 * Called from uninstall.php. Safe to require from tests: does not check
 * WP_UNINSTALL_PLUGIN itself.
 *
 * Default: keep page SEO meta, redirects, local SEO, schemas, robots, site
 * settings, and non-secret options. Always drop operational tables, secrets,
 * OAuth connections, AI apply backups, crons, and Digispot transients.
 *
 * Full wipe (all tables, all _digispot% meta, all digispot% options):
 *
 *     add_filter( 'digispot_clear_data_on_uninstall', '__return_true' );
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * Run Digispot uninstall cleanup.
 *
 * @param bool $clear_all When true, wipe all Digispot data (Rank Math-style opt-in).
 */
function digispot_run_uninstall_cleanup( $clear_all = false ) {
	global $wpdb;

	$clear_all = (bool) $clear_all;

	$ops_tables = array(
		// SEO Audit Module
		$wpdb->prefix . 'digispot_seo_runs',
		$wpdb->prefix . 'digispot_seo_analysis',
		$wpdb->prefix . 'digispot_seo_issues',
		$wpdb->prefix . 'digispot_seo_history',
		$wpdb->prefix . 'digispot_seo_queue',

		// Google Services — metrics, sync, caches
		$wpdb->prefix . 'digispot_page_metrics',
		$wpdb->prefix . 'digispot_gsc_daily',
		$wpdb->prefix . 'digispot_ga4_daily',
		$wpdb->prefix . 'digispot_gsc_query_daily',
		$wpdb->prefix . 'digispot_business_metrics',
		$wpdb->prefix . 'digispot_metrics_daily',
		$wpdb->prefix . 'digispot_sync_jobs',
		$wpdb->prefix . 'digispot_summary_cache',
		$wpdb->prefix . 'digispot_top_pages_cache',
		$wpdb->prefix . 'digispot_api_logs',
		// Retired in 3.0.0
		$wpdb->prefix . 'digispot_page_metrics_ext',
		$wpdb->prefix . 'digispot_gsc_country_stats',
		$wpdb->prefix . 'digispot_gsc_device_stats_90d',
		$wpdb->prefix . 'digispot_ga4_country_stats',
		$wpdb->prefix . 'digispot_ga4_device_stats',
		$wpdb->prefix . 'digispot_ga4_daily_trends',

		// Link graph + Google OAuth tokens (always drop — secrets)
		$wpdb->prefix . 'digispot_link_counts',
		$wpdb->prefix . 'digispot_link_edges',
		$wpdb->prefix . 'digispot_google_connections',

		// Crawl log
		$wpdb->prefix . 'digispot_crawl_hot',
		$wpdb->prefix . 'digispot_crawl_daily',
		$wpdb->prefix . 'digispot_crawl_referrals',
		$wpdb->prefix . 'digispot_crawl_events',
	);

	$content_tables = array(
		$wpdb->prefix . 'digispot_redirects',
		$wpdb->prefix . 'digispot_404_log',
		$wpdb->prefix . 'digispot_page_schemas',
		$wpdb->prefix . 'digispot_local_seo_data',
		$wpdb->prefix . 'digispot_robots_config',
		$wpdb->prefix . 'digispot_site_settings',
	);

	$tables = $ops_tables;
	if ( $clear_all ) {
		$tables = array_merge( $tables, $content_tables );
	}

	foreach ( $tables as $table ) {
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	// Roles / capabilities
	$role_manager = __DIR__ . '/class-role-manager.php';
	if ( file_exists( $role_manager ) ) {
		require_once $role_manager;
		if ( class_exists( 'Digispot_Role_Manager' ) ) {
			Digispot_Role_Manager::cleanup();
		}
	}

	if ( $clear_all ) {
		$wpdb->query( "DELETE FROM `{$wpdb->options}` WHERE option_name LIKE 'digispot%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM `{$wpdb->options}` WHERE option_name LIKE '_digispot%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM `{$wpdb->postmeta}` WHERE meta_key LIKE '_digispot%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	} else {
		// Secrets and crypto material — never leave after uninstall.
		$secret_options = array(
			'digispot_ai_api_key',
			'digispot_ai_api_key_encrypted',
			'digispot_psi_api_key',
			'digispot_ai_provider_keys',
			'digispot_ai_kdf_fallback',
			'digispot_ext_key',
			'digispot_token_enc_key',
			'digispot_cloud_kdf_fallback',
			'digispot_fix_signing_key',
			'digispot_indexnow_key',
			'digispot_google_client_id',
		);
		foreach ( $secret_options as $option ) {
			delete_option( $option );
		}

		// AI apply backups only — keep titles, descriptions, focus keywords, schema, etc.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM `{$wpdb->postmeta}` WHERE meta_key LIKE %s",
				$wpdb->esc_like( '_digispot_backup_' ) . '%'
			)
		);
	}

	$cron_jobs = array(
		'digispot_process_seo_queue',
		'digispot_cleanup_seo_queue',
		'digispot_cleanup_api_logs',
		'digispot_cleanup_sync_jobs',
		'digispot_cleanup_old_snapshots',
		'digispot_cleanup_caches',
		'digispot_sync_today',
		'digispot_sync_7day',
		'digispot_sync_30day',
		'digispot_sync_reviews',
		'digispot_create_snapshots',
		'digispot_google_cleanup',
		'digispot_housekeeping',
		'digispot_crawl_verify',
		'digispot_crawl_maintain',
		'digispot_crawl_bootstrap_ranges',
		'digispot_resume_sync',
		'digispot_process_batch',
		'digispot_full_sync_gsc',
		'digispot_full_sync_ga4',
	);

	foreach ( $cron_jobs as $job ) {
		wp_clear_scheduled_hook( $job );
	}

	$wpdb->query( "DELETE FROM `{$wpdb->options}` WHERE option_name LIKE '_transient_digispot%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DELETE FROM `{$wpdb->options}` WHERE option_name LIKE '_transient_timeout_digispot%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
