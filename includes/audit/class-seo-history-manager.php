<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * SEO History Manager
 *
 * Manages historical snapshots of SEO analysis for trend tracking.
 * Stores before-analysis data for comparison and reporting.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit
 */

class Digispot_SEO_History_Manager {

	/**
	 * Save a historical snapshot before new analysis
	 *
	 * @param int    $post_id Post ID
	 * @param string $run_id Run ID
	 * @param array  $analysis_data Current analysis data
	 * @param array  $issues Current issues
	 * @return bool Success
	 */
	public static function save_snapshot( $post_id, $run_id, $analysis_data, $issues = array() ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_history';

		// Prepare snapshot data
		$snapshot = array(
			'analysis' => $analysis_data,
			'issues'   => $issues,
		);

		$result = $wpdb->insert(
			$table,
			array(
				'post_id'          => $post_id,
				'run_id'           => $run_id,
				'overall_score'    => $analysis_data['overall_score'],
				'meta_score'       => $analysis_data['meta_score'],
				'content_score'    => $analysis_data['content_score'],
				'technical_score'  => $analysis_data['technical_score'],
				'readability_score' => $analysis_data['readability_score'],
				'grade'            => $analysis_data['grade'],
				'critical_issues'  => $analysis_data['critical_issues'],
				'warning_issues'   => $analysis_data['warning_issues'],
				'info_issues'      => $analysis_data['info_issues'],
				// When the snapshotted analysis ran (the row being replaced), so
				// "score at time T" reads the score that was live at T.
				'analyzed_at'      => ! empty( $analysis_data['last_analyzed'] ) ? (string) $analysis_data['last_analyzed'] : current_time( 'mysql' ),
				'snapshot_data'    => wp_json_encode( $snapshot ),
			),
			array( '%d', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%d', '%d', '%d', '%s', '%s' )
		);

		return $result !== false;
	}

	/**
	 * Get historical snapshots for a post
	 *
	 * @param int    $post_id Post ID
	 * @param int    $limit Number of snapshots to retrieve
	 * @param string $order_by Order by field (default: analyzed_at)
	 * @param string $order Order direction (ASC or DESC)
	 * @return array Snapshots
	 */
	public static function get_post_history( $post_id, $limit = 10, $order_by = 'analyzed_at', $order = 'DESC' ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_history';

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM $table WHERE post_id = %d ORDER BY {$order_by} {$order} LIMIT %d",
				$post_id,
				$limit
			),
			ARRAY_A
		);

		// Decode snapshot data
		foreach ( $results as &$result ) {
			if ( ! empty( $result['snapshot_data'] ) ) {
				$decoded = json_decode( $result['snapshot_data'], true );
				if ( json_last_error() === JSON_ERROR_NONE ) {
					$result['snapshot_data'] = $decoded;
				}
			}
		}

		return $results;
	}

	/**
	 * Get trend data for a post (scores over time)
	 *
	 * @param int    $post_id Post ID
	 * @param int    $days Number of days to look back
	 * @return array Trend data with dates and scores
	 */
	public static function get_post_trends( $post_id, $days = 30 ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_history';

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					analyzed_at,
					overall_score,
					meta_score,
					content_score,
					technical_score,
					readability_score,
					grade,
					critical_issues,
					warning_issues,
					info_issues
				FROM $table
				WHERE post_id = %d
				AND analyzed_at >= DATE_SUB(NOW(), INTERVAL %d DAY)
				ORDER BY analyzed_at ASC",
				$post_id,
				$days
			),
			ARRAY_A
		);

		return $results;
	}

	/**
	 * Get improvement/decline comparison between two runs
	 *
	 * @param int    $post_id Post ID
	 * @param string $old_run_id Previous run ID
	 * @param string $new_run_id New run ID
	 * @return array Comparison data
	 */
	public static function compare_runs( $post_id, $old_run_id, $new_run_id ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_history';

		$old = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM $table WHERE post_id = %d AND run_id = %s",
				$post_id,
				$old_run_id
			),
			ARRAY_A
		);

		$new = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM $table WHERE post_id = %d AND run_id = %s",
				$post_id,
				$new_run_id
			),
			ARRAY_A
		);

		if ( ! $old || ! $new ) {
			return null;
		}

		return array(
			'overall_score_change'    => $new['overall_score'] - $old['overall_score'],
			'meta_score_change'       => $new['meta_score'] - $old['meta_score'],
			'content_score_change'    => $new['content_score'] - $old['content_score'],
			'technical_score_change'  => $new['technical_score'] - $old['technical_score'],
			'readability_score_change' => $new['readability_score'] - $old['readability_score'],
			'grade_change'            => array( 'from' => $old['grade'], 'to' => $new['grade'] ),
			'critical_issues_change'  => $new['critical_issues'] - $old['critical_issues'],
			'warning_issues_change'   => $new['warning_issues'] - $old['warning_issues'],
			'old_data'                => $old,
			'new_data'                => $new,
		);
	}

	/**
	 * Get previous analysis for comparison
	 *
	 * @param int $post_id Post ID
	 * @return array|null Previous analysis data
	 */
	public static function get_previous_analysis( $post_id ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_history';

		$result = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM $table WHERE post_id = %d ORDER BY analyzed_at DESC LIMIT 1",
				$post_id
			),
			ARRAY_A
		);

		if ( $result && ! empty( $result['snapshot_data'] ) ) {
			$decoded = json_decode( $result['snapshot_data'], true );
			if ( json_last_error() === JSON_ERROR_NONE ) {
				$result['snapshot_data'] = $decoded;
			}
		}

		return $result;
	}

	/**
	 * Get site-wide history for a run
	 *
	 * @param string $run_id Run ID
	 * @return array History records for all pages in this run
	 */
	public static function get_run_history( $run_id ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_history';

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM $table WHERE run_id = %s ORDER BY overall_score DESC",
				$run_id
			),
			ARRAY_A
		);

		return $results;
	}

	/**
	 * Calculate if score improved, declined, or stayed same
	 *
	 * @param int $old_score Previous score
	 * @param int $new_score New score
	 * @return string 'improved', 'declined', or 'unchanged'
	 */
	public static function get_score_change_status( $old_score, $new_score ) {
		$diff = $new_score - $old_score;

		if ( $diff > 0 ) {
			return 'improved';
		} elseif ( $diff < 0 ) {
			return 'declined';
		}

		return 'unchanged';
	}

	/**
	 * Get summary statistics for a date range
	 *
	 * @param int    $post_id Post ID
	 * @param string $start_date Start date (Y-m-d format)
	 * @param string $end_date End date (Y-m-d format)
	 * @return array Statistics
	 */
	public static function get_summary_stats( $post_id, $start_date, $end_date ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_history';

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					AVG(overall_score) as avg_score,
					MIN(overall_score) as min_score,
					MAX(overall_score) as max_score,
					AVG(critical_issues) as avg_critical,
					AVG(warning_issues) as avg_warnings,
					COUNT(*) as analysis_count
				FROM $table
				WHERE post_id = %d
				AND analyzed_at BETWEEN %s AND %s",
				$post_id,
				$start_date,
				$end_date
			),
			ARRAY_A
		);

		return $results[0] ?? null;
	}
}
