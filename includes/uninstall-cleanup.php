<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Uninstall cleanup — preserve user SEO content by default so a reinstall picks it up.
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
 * @param bool $clear_all When true, wipe all Digispot data (explicit opt-in).
 */
function digispot_run_uninstall_cleanup( $clear_all = false ) {
	global $wpdb;

	$clear_all = (bool) $clear_all;

	$ops_tables = array(
		// AI agent (MCP) activity log
		$wpdb->prefix . 'digispot_agent_activity',
		$wpdb->prefix . 'digispot_agent_approvals',
		// AI agent OAuth sign-in (registered apps, grants)
		$wpdb->prefix . 'digispot_oauth_clients',
		$wpdb->prefix . 'digispot_oauth_grants',
		$wpdb->prefix . 'digispot_oauth_tokens',
		// SEO Audit Module
		$wpdb->prefix . 'digispot_seo_runs',
		$wpdb->prefix . 'digispot_seo_analysis',
		$wpdb->prefix . 'digispot_seo_issues',
		$wpdb->prefix . 'digispot_seo_history',
		$wpdb->prefix . 'digispot_seo_queue',
		// Modular audit packs (1.0.1)
		$wpdb->prefix . 'digispot_seo_pack_scores',
		// Content tab facts + phrases (1.0.1)
		$wpdb->prefix . 'digispot_content_facts',
		$wpdb->prefix . 'digispot_content_terms',

		// Google Services — metrics, sync, caches
		$wpdb->prefix . 'digispot_page_metrics',
		$wpdb->prefix . 'digispot_gsc_daily',
		$wpdb->prefix . 'digispot_ga4_daily',
		$wpdb->prefix . 'digispot_ga4_dims_daily',
		$wpdb->prefix . 'digispot_gsc_query_daily',
		$wpdb->prefix . 'digispot_business_metrics',
		$wpdb->prefix . 'digispot_metrics_daily',
		$wpdb->prefix . 'digispot_sync_jobs',
		$wpdb->prefix . 'digispot_summary_cache',
		$wpdb->prefix . 'digispot_top_pages_cache',
		$wpdb->prefix . 'digispot_api_logs',
		$wpdb->prefix . 'digispot_index_status',
		// Google Search status feed (public incidents, 1.0.1)
		$wpdb->prefix . 'digispot_google_incidents',
		// Digispot Cloud lookup cache (keyword demand, domain age, CrUX, PageSpeed)
		$wpdb->prefix . 'digispot_lookup_cache',
		// Per-page keyword demand (1.0.1)
		$wpdb->prefix . 'digispot_page_demand',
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
		$wpdb->prefix . 'digispot_ip_intel',
		// Broken links: rebuilt from content by the next check (1.0.1)
		$wpdb->prefix . 'digispot_link_urls',
		$wpdb->prefix . 'digispot_link_instances',
		// Overview daily snapshots (1.0.3): derived numbers, rebuilt daily
		$wpdb->prefix . 'digispot_overview_daily',
	);

	$content_tables = array(
		// Undo history describes the SEO values kept above. Drop it only on a full wipe.
		$wpdb->prefix . 'digispot_fix_log',
		$wpdb->prefix . 'digispot_redirects',
		$wpdb->prefix . 'digispot_404_log',
		$wpdb->prefix . 'digispot_page_schemas',
		$wpdb->prefix . 'digispot_local_seo_data',
		$wpdb->prefix . 'digispot_robots_config',
		$wpdb->prefix . 'digispot_site_settings',
		// Auto-link rules the owner wrote (1.0.1)
		$wpdb->prefix . 'digispot_link_rules',
		// Keywords the owner chose to track, and their history past Search Console's own retention (1.0.1)
		$wpdb->prefix . 'digispot_tracked_keywords',
		$wpdb->prefix . 'digispot_tracked_keyword_daily',
	);

	$tables = $ops_tables;
	if ( $clear_all ) {
		$tables = array_merge( $tables, $content_tables );
	}

	foreach ( $tables as $table ) {
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	// Tables were dropped: a reinstall (or a network subsite's first load after it) provisions again.
	delete_option( 'digispot_ai_provisioned' );

	// Roles / capabilities
	$role_manager = __DIR__ . '/class-role-manager.php';
	if ( file_exists( $role_manager ) ) {
		require_once $role_manager;
		if ( class_exists( 'Digispot_Role_Manager' ) ) {
			Digispot_Role_Manager::cleanup();
		}
	}

	// Site health is operational/derived state (like the seo_* tables above),
	// not user-authored content — always cleared, and digispot_site_alerts
	// stores recipient email addresses, which never survive an uninstall.
	foreach ( array( 'digispot_site_audit', 'digispot_site_audit_history', 'digispot_site_audit_ack', 'digispot_site_alerts', 'digispot_crawl_cleanup_counts', 'digispot_crawl_ip_ranges', 'digispot_crawl_db_version', 'digispot_category_base_conflicts', 'digispot_category_base_too_many', 'digispot_html_sitemap_ver', 'digispot_incidents_last_modified', 'digispot_incidents_last_fetch', 'digispot_incident_impact_ver', 'digispot_graph', 'digispot_mcp_access', 'digispot_agent_activity_db', 'digispot_agent_guard', 'digispot_agent_approvals_db', 'digispot_oauth_db','digispot_fix_log_db', 'digispot_migration_sessions', 'digispot_content_facts_version', 'digispot_link_rules_ver', 'digispot_report_email', 'digispot_link_health', 'digispot_link_health_db', 'digispot_link_health_backfill', 'digispot_analytics_tag', 'digispot_video_backfill', 'digispot_pro_teasers', 'digispot_keyword_starter', 'digispot_crawl_ranges_at', 'digispot_ip_blocklist', 'digispot_redirects_state', 'digispot_site_settings_row', 'digispot_autoload_ver', 'digispot_site_schema_fix', 'digispot_overview_db_version', 'digispot_overview_dismissed', 'digispot_indexnow_log' ) as $option ) {
		delete_option( $option );
	}
	// Cached HTML sitemap markup (rebuilt on demand).
	$wpdb->query( "DELETE FROM `{$wpdb->options}` WHERE option_name LIKE '\\_transient\\_digispot\\_html\\_sitemap\\_%' OR option_name LIKE '\\_transient\\_timeout\\_digispot\\_html\\_sitemap\\_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	// Per-user dismissal of the "two SEO plugins" notice (UI state only).
	delete_metadata( 'user', 0, 'digispot_coexist_notice', '', true );
	// "What moved" notice: upgrade flag and per-user dismissal. digispot_ai_version stays with
	// digispot_seo_db_version (both go with clear-all below), so a reinstall is not read as an update.
	delete_option( 'digispot_menu_notice' );
	delete_metadata( 'user', 0, 'digispot_menu_notice_seen', '', true );

	// Dismissed internal link suggestions (UI state only).
	delete_metadata( 'post', 0, '_digispot_link_dismissed', '', true );
	// Videos found on each page (rebuilt by the next audit).
	delete_metadata( 'post', 0, '_digispot_videos', '', true );

	if ( $clear_all ) {
		// Pro (digispot_pro_*) owns its rows and cleans them in its own uninstall; a free-plugin
		// wipe must not strand an installed Pro without its version and readiness flags.
		// "_" is escaped so it matches only a literal underscore.
		$wpdb->query( "DELETE FROM `{$wpdb->options}` WHERE option_name LIKE 'digispot%' AND option_name NOT LIKE 'digispot\\_pro\\_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM `{$wpdb->options}` WHERE option_name LIKE '\\_digispot%' AND option_name NOT LIKE '\\_digispot\\_pro\\_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM `{$wpdb->postmeta}` WHERE meta_key LIKE '\\_digispot%' AND meta_key NOT LIKE '\\_digispot\\_pro\\_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	} else {
		// Secrets and crypto material — never leave after uninstall.
		$secret_options = array(
			'digispot_ai_api_key',
			'digispot_ai_api_key_encrypted',
			'digispot_psi_api_key',
			'digispot_ai_provider_keys',
			'digispot_ai_kdf_fallback',
			'digispot_ext_key',
			'digispot_ext_key_enc',
			'digispot_token_enc_key',
			'digispot_cloud_kdf_fallback',
			'digispot_cloud_token',
			'digispot_cloud_meta',
			'digispot_fix_signing_key',
			'digispot_indexnow_key',
			'digispot_google_client_id',
		);
		foreach ( $secret_options as $option ) {
			delete_option( $option );
		}
		// Generated llms.txt copies (rebuilt on demand; can be large).
		foreach ( array( 'digispot_llms_txt_copy', 'digispot_llms_txt_full_copy', 'digispot_llms_txt_lock', 'digispot_llms_txt_full_lock' ) as $option ) {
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
		'digispot_site_audit_run',
		'digispot_site_audit_daily',
		'digispot_content_facts_backfill',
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
		'digispot_crawl_verify_soon',
		'digispot_sitemap_regenerate',
		'digispot_resume_sync',
		'digispot_process_batch',
		'digispot_full_sync_gsc',
		'digispot_full_sync_ga4',
		'digispot_index_inspect',
		'digispot_google_incidents_sync',
		'digispot_page_demand_drip',
		'digispot_fix_log_prune',
		'digispot_report_email_event',
		'digispot_link_health_check',
		'digispot_video_backfill_run',
		'digispot_redirect_window_purge',
		'digispot_indexnow_submit',
		'digispot_llms_txt_rebuild',
		'digispot_psi_retry',
		'digispot_psi_measure',
		'digispot_lcp_test_run',
		'digispot_mcp_access_reminder',
		'digispot_overview_snapshot',
	);

	foreach ( $cron_jobs as $job ) {
		// wp_unschedule_hook() (not wp_clear_scheduled_hook() with no $args)
		// removes every scheduled event for the hook regardless of its args —
		// digispot_site_audit_run is always scheduled with an arg
		// (wp_schedule_single_event( time(), 'digispot_site_audit_run', array( $trigger ) )),
		// so the no-args form would silently leave it stuck in the cron table.
		wp_unschedule_hook( $job );
	}

	$wpdb->query( "DELETE FROM `{$wpdb->options}` WHERE option_name LIKE '_transient_digispot%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DELETE FROM `{$wpdb->options}` WHERE option_name LIKE '_transient_timeout_digispot%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	// Generated sitemap files (XML, styles, the KML with business addresses) are
	// derived output, rebuilt on demand: never leave them behind.
	$uploads = wp_upload_dir( null, false );
	$dir     = trailingslashit( $uploads['basedir'] ) . 'digispot-ai/sitemap/';
	if ( is_dir( $dir ) ) {
		foreach ( (array) glob( $dir . '*' ) as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		@rmdir( dirname( $dir ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- only if empty.
	}
}
