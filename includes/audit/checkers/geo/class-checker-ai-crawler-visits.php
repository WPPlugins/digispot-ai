<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * AI Crawler Visits Checker (1.0.1 site health, GEO pack)
 *
 * Whether AI crawlers have actually visited in the last 30 days, from the
 * Crawl Log's own daily rollup — nobody else can show this (it needs a
 * verified per-request crawler log, not a robots.txt policy read).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_AI_Crawler_Visits extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'ai_crawler_visits';
		$this->name     = __( 'AI Crawler Visits', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 3;
	}

	public function pack() {
		return 'geo';
	}

	public function scope() {
		return 'site';
	}

	public function check( $post_id ) {
		if ( ! function_exists( 'digispot_module_enabled' ) || ! digispot_module_enabled( 'crawl_log' ) ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 100,
				'exclude_from_score' => true,
				'message'            => __( 'Crawl Log is off — turn it on to see which AI crawlers actually visit your site', 'digispot-ai' ),
				'fix'                => array( 'label' => __( 'Turn on Crawl Log', 'digispot-ai' ), 'href' => '/settings/modules' ),
			) );
		}

		global $wpdb;
		$table = $wpdb->prefix . 'digispot_crawl_daily';
		if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 100,
				'exclude_from_score' => true,
				'message'            => __( 'No Crawl Log data yet', 'digispot-ai' ),
			) );
		}

		$ai_bot_ids = array();
		if ( function_exists( 'digispot_crawler_dictionary' ) ) {
			foreach ( digispot_crawler_dictionary() as $bot ) {
				if ( 'ai' === ( $bot['category'] ?? '' ) ) {
					$ai_bot_ids[] = $bot['id'];
				}
			}
		}
		if ( empty( $ai_bot_ids ) ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 100,
				'exclude_from_score' => true,
				'message'            => __( 'No AI crawlers tracked yet', 'digispot-ai' ),
			) );
		}

		$placeholders = implode( ',', array_fill( 0, count( $ai_bot_ids ), '%s' ) );
		$since        = gmdate( 'Y-m-d', strtotime( '-30 days' ) );
		$hits         = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(hits), 0) FROM {$table} WHERE traffic_type = 'crawl' AND bot_id IN ({$placeholders}) AND day >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is %s repeated, $table is a fixed prefix, both hardcoded/derived, never user input.
				array_merge( $ai_bot_ids, array( $since ) )
			)
		);

		if ( $hits > 0 ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => sprintf( /* translators: %s: hits */ __( 'AI crawlers visited %s time(s) in the last 30 days', 'digispot-ai' ), $hits ),
				'evidence' => array( 'hits_30d' => $hits ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'info',
			'score'          => 70,
			'message'        => __( 'No verified AI crawler visits in the last 30 days', 'digispot-ai' ),
			'recommendation' => __( 'This can mean AI crawlers are blocked, or your content hasn\'t been discovered yet — check AI Crawler Access above and your sitemap.', 'digispot-ai' ),
			'evidence'       => array( 'hits_30d' => 0 ),
			'fix'            => array( 'label' => __( 'Open Crawl Log', 'digispot-ai' ), 'href' => '/crawl-log' ),
		) );
	}
}
