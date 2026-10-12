<?php
/**
 * Uninstall Script for Digispot AI
 *
 * Runs when the plugin is deleted (not merely deactivated).
 *
 * Default: keep user SEO content — meta titles,
 * descriptions, focus keywords, schema, redirects, local SEO, robots, and
 * site settings — so AI-applied fixes survive reinstall. Operational data
 * (audit queues, Google sync caches, crawl logs) and secrets (API keys,
 * OAuth tokens) are always removed.
 *
 * To wipe everything (including SEO content), add before deleting:
 *
 *     add_filter( 'digispot_clear_data_on_uninstall', '__return_true' );
 *
 * @package    Digispot_AI
 * @since      1.0.0
 */

// If uninstall not called from WordPress, exit
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Lifecycle telemetry — MUST run before any option wipe, which may delete both
// the opt-in flag and the site id this needs to read. No-ops unless opted in.
// Loaded directly because the plugin is no longer bootstrapped at uninstall time.
$digispot_telemetry = __DIR__ . '/includes/class-telemetry.php';
if ( file_exists( $digispot_telemetry ) ) {
	require_once $digispot_telemetry;
	if ( class_exists( 'Digispot_Telemetry' ) ) {
		Digispot_Telemetry::track( 'plugin.uninstalled' );
	}
}

/**
 * Opt-in full wipe. Default false = preserve user SEO content.
 *
 * @since 1.0.0
 * @param bool $clear Whether to delete all Digispot data on uninstall.
 */
$digispot_clear_all = (bool) apply_filters( 'digispot_clear_data_on_uninstall', false );

require_once __DIR__ . '/includes/uninstall-cleanup.php';
if ( is_multisite() ) {
	// Every site holds its own tables, keys and OAuth tokens.
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $digispot_site_id ) {
		switch_to_blog( (int) $digispot_site_id );
		digispot_run_uninstall_cleanup( $digispot_clear_all );
		restore_current_blog();
	}
} else {
	digispot_run_uninstall_cleanup( $digispot_clear_all );
}

if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
	if ( $digispot_clear_all ) {
		error_log( 'Digispot AI: Plugin uninstalled. All Digispot data removed (clear filter set).' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	} else {
		error_log( 'Digispot AI: Plugin uninstalled. SEO content preserved; ops data and secrets removed.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
