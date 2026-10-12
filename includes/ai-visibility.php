<?php
/**
 * AI visibility overview: one read-only summary of everything that decides
 * how AI assistants see the site, each part owned by its own screen:
 * AI crawler access (Robots.txt), llms.txt, AI crawler visits and AI
 * referrals (Crawl Log) and AI agent access (AI Agent).
 *
 * GET /digispot-ai/v1/ai-visibility
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'rest_api_init',
	static function () {
		register_rest_route(
			'digispot-ai/v1',
			'/ai-visibility',
			array(
				'methods'             => 'GET',
				'callback'            => 'digispot_ai_visibility_callback',
				'permission_callback' => static function () {
					return class_exists( 'Digispot_Role_Manager' ) ? Digispot_Role_Manager::rest_can_manage_settings() : current_user_can( 'manage_options' );
				},
			)
		);
	}
);

/**
 * @return WP_REST_Response
 */
function digispot_ai_visibility_callback() {
	$enabled = static function ( $module ) {
		return function_exists( 'digispot_module_enabled' ) && digispot_module_enabled( $module );
	};

	// Crawlers: null = Digispot does not write robots.txt here.
	$crawlers = function_exists( 'digispot_ai_crawler_access' ) ? digispot_ai_crawler_access() : null;

	$llms_config = function_exists( 'digispot_get_llms_txt_config' ) ? digispot_get_llms_txt_config() : array();

	// Crawl log: the same ~7-day hot window the Crawl Log screen shows.
	$crawl = array(
		'module_enabled' => $enabled( 'crawl_log' ),
		'ai_crawls'      => 0,
		'referrals'      => 0,
		'by_platform'    => array(),
	);
	if ( $crawl['module_enabled'] && function_exists( 'digispot_crawler_ai_ids' ) && class_exists( 'Digispot_Referral_Store' ) ) {
		global $wpdb;
		$ids = digispot_crawler_ai_ids();
		if ( $ids ) {
			$hot = $wpdb->prefix . 'digispot_crawl_hot';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from $wpdb->prefix; ids bound below.
			$crawl['ai_crawls'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(hits), 0) FROM {$hot} WHERE bot_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ')', $ids ) );
		}
		$summary              = ( new Digispot_Referral_Store() )->get_summary();
		$crawl['referrals']   = (int) $summary['total'];
		$crawl['by_platform'] = array_slice( $summary['by_platform'], 0, 5 );
	}

	$agent = array(
		'module_enabled' => $enabled( 'ai_agents' ),
		'on'             => class_exists( 'Digispot_Mcp_Access' ) && Digispot_Mcp_Access::is_on(),
		'until'          => class_exists( 'Digispot_Mcp_Access' ) ? (int) Digispot_Mcp_Access::state()['until'] : 0,
	);

	return rest_ensure_response(
		array(
			'site_public' => (bool) get_option( 'blog_public', 1 ),
			'crawlers'    => array(
				'managed'  => null !== $crawlers,
				'search'   => $crawlers ? $crawlers['search'] : array(),
				'training' => $crawlers ? $crawlers['training'] : array(),
			),
			'llms_txt'    => array(
				'module_enabled' => $enabled( 'llms_txt' ),
				'enabled'        => ! empty( $llms_config['enabled'] ),
				'url'            => home_url( '/llms.txt' ),
			),
			'crawl_log'   => $crawl,
			'agent'       => $agent,
		)
	);
}
