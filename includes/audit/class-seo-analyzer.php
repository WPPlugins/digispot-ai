<?php
/**
 * SEO Analyzer
 *
 * Main class that orchestrates all SEO checkers and stores results.
 * Runs 27 checkers across 4 categories and calculates weighted scores.
 * Meta (7) + Content (8) + Technical (9) + Readability (3) = 27 total
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Load database helper for secure queries
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-database-helper.php';

// Load run and history managers
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-run-manager.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-history-manager.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/packs.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-checker-registry.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-audit-scoring.php';

class Digispot_SEO_Analyzer {

	/**
	 * Registered checkers
	 *
	 * @var array
	 */
	private $checkers = array();

	/**
	 * Initialize analyzer and register checkers
	 */
	public function __construct() {
		$this->register_checkers();
	}

	/**
	 * Register all SEO checkers: discovered by Digispot_Checker_Registry
	 * (glob of includes/audit/checkers/, no more hard-coded file list), then
	 * the digispot_register_seo_checkers hook fires exactly as before so a
	 * third party calling register_checker() still works.
	 */
	private function register_checkers() {
		$registry       = Digispot_Checker_Registry::instance();
		$this->checkers = $registry->all();

		// Allow plugins to register custom checkers.
		do_action( 'digispot_register_seo_checkers', $this );

		// Pick up anything registered during the hook above.
		$this->checkers = $registry->all();
	}

	/**
	 * Register a checker. Kept for backward compatibility with third-party
	 * callers of the digispot_register_seo_checkers hook — forwards to the
	 * shared registry so for_page()/for_site()/pack_of() see it too.
	 *
	 * @param string $id    Checker ID
	 * @param string $class Checker class name
	 */
	public function register_checker( $id, $class ) {
		if ( class_exists( $class ) ) {
			$checker = new $class();
			Digispot_Checker_Registry::instance()->register( $checker );
			$this->checkers[ $id ] = $checker;
		}
	}

	/**
	 * Extraction confidence for a post ('high' | 'low'), computed once via any
	 * registered checker (they share the base implementation + cached fetch).
	 * Explicitly binds $source so the check is correct even when that checker
	 * did not otherwise run (e.g. excluded by preview()'s $only filter).
	 *
	 * @param Digispot_Audit_Source $source
	 * @return string
	 */
	private function get_content_confidence( Digispot_Audit_Source $source ) {
		$checker = reset( $this->checkers );
		if ( $checker && method_exists( $checker, 'content_confidence' ) ) {
			return $checker->with_source( $source )->content_confidence( $source->post_id() );
		}
		return 'high';
	}

	/**
	 * Page-eligible checkers: active pack, and (when $post_id is given)
	 * applies_to( $post_id ). Site-scope checkers drop out once
	 * Digispot_Site_Auditor runs them instead (Digispot_Checker_Registry::for_page()).
	 * Used by compute()'s default iteration; preview() and instant_rules()
	 * call get_checkers( null ) too (page-agnostic — no specific post to
	 * check applies_to() against), not the full $this->checkers set.
	 *
	 * @param int|null $post_id Pass null for a page-agnostic list (e.g. instant rules).
	 * @return Digispot_Checker_Base[]
	 */
	public function get_checkers( $post_id = null ) {
		return Digispot_Checker_Registry::instance()->for_page( $post_id );
	}

	/**
	 * Run checkers against a source and return the scored result — no writes.
	 * Used by both analyze_post() (full audit, persisted) and preview()
	 * (draft, never persisted).
	 *
	 * @param int                         $post_id Post ID.
	 * @param Digispot_Audit_Source|null  $source  Defaults to a fresh (WordPress-reading) source.
	 * @param string[]|null               $only    Checker ids to run; null = all registered checkers.
	 * @return array{results:array,scores:array,grade:string,issue_counts:array,confidence:string,elapsed_ms:float}
	 */
	public function compute( $post_id, ?Digispot_Audit_Source $source = null, ?array $only = null ) {
		$post_id = (int) $post_id;
		if ( ! $source ) {
			$source = new Digispot_Audit_Source( $post_id );
		}

		$start_time = microtime( true );

		// Run checkers (page-eligible for this post via get_checkers(), or
		// the $only subset — preview() passes get_checkers(null)'s
		// supports_preview()-capable ids so network/site-level checkers
		// never run against a draft).
		$results  = array();
		$checkers = $this->get_checkers( $post_id );
		// Checkers that render content themselves must see the author's own
		// image alt text, not what Digispot_Image_SEO adds for visitors.
		Digispot_Image_SEO::suspend();
		try {
			foreach ( $checkers as $id => $checker ) {
				if ( null !== $only && ! in_array( $id, $only, true ) ) {
					continue;
				}
				try {
					$result = $checker->with_source( $source )->check( $post_id );
					if ( $result ) {
						$results[] = $result;
					}
				} catch ( \Throwable $e ) {
					// Catch Throwable (not just Exception) so a PHP 8 Error in one
					// checker (TypeError, DivisionByZeroError) is isolated to that
					// checker instead of fatalling the whole analysis/cron batch.
					Digispot_Logger::error( "SEO checker {$id} failed for post {$post_id}", array( 'error' => $e->getMessage() ) );
				}
			}
		} finally {
			Digispot_Image_SEO::resume();
		}

		$confidence = $this->get_content_confidence( $source );

		// Stamp extraction confidence onto content-dependent results. Computed
		// once per post (cheap — shares the cached rendered fetch). Meta and
		// technical checkers read post meta / globals, so their accuracy doesn't
		// depend on content extraction and stay 'high' unless they already
		// reported low confidence (e.g. title/desc fallbacks).
		if ( 'low' === $confidence ) {
			foreach ( $results as &$r ) {
				// Union of the legacy category test (1.0.0 behaviour — R1) and the
				// pack test (so a B3 aeo checker, which has no legacy category,
				// still gets stamped): a result matching either is downgraded.
				$legacy_match = isset( $r['category'] ) && in_array( $r['category'], array( 'content', 'readability' ), true );
				$pack_match   = isset( $r['pack'] ) && in_array( $r['pack'], array( 'content', 'readability', 'aeo' ), true );
				if ( $legacy_match || $pack_match ) {
					$r['confidence'] = 'low';
				}
			}
			unset( $r );
		}

		// Never present low-confidence findings as critical/warning failures —
		// extraction or render fallbacks must not look like hard SEO errors.
		// Exception: lock_severity (e.g. Digispot-only published noindex) keeps warning.
		foreach ( $results as &$r ) {
			if ( ! empty( $r['lock_severity'] ) || ( isset( $r['data']['lock_severity'] ) && $r['data']['lock_severity'] ) ) {
				continue;
			}
			if ( isset( $r['confidence'] ) && 'low' === $r['confidence']
				&& isset( $r['severity'] ) && in_array( $r['severity'], array( 'critical', 'warning' ), true ) ) {
				$r['severity'] = 'info';
			}
		}
		unset( $r );

		$scores      = $this->calculate_scores( $results );
		$pack_scores = $this->calculate_pack_scores( $results );
		$this->apply_pack_weighted_overall( $scores, $pack_scores );

		$grade        = $this->calculate_grade( $scores['overall'] );
		$issue_counts = $this->count_issues( $results );

		return array(
			'results'      => $results,
			'scores'       => $scores,
			'grade'        => $grade,
			'issue_counts' => $issue_counts,
			'confidence'   => $confidence,
			'pack_scores'  => $pack_scores,
			'elapsed_ms'   => round( ( microtime( true ) - $start_time ) * 1000, 2 ),
		);
	}

	/**
	 * Pack-weighted overall (1.0.1, B2 R2 / B3 section 4.3): on by default,
	 * with a filter escape hatch back to the legacy 30/35/25/10 category
	 * formula. Only $scores['overall'] changes -- the 4 legacy score
	 * columns, grade bands and every other field are computed exactly as
	 * before either way. Shared by compute() and preview() so a live,
	 * unsaved score and a stored one are never computed by two different
	 * formulas.
	 *
	 * @param array $scores      By reference; ['overall'] is overwritten in place.
	 * @param array $pack_scores From calculate_pack_scores().
	 */
	private function apply_pack_weighted_overall( array &$scores, array $pack_scores ) {
		if ( 'packs' !== apply_filters( 'digispot_audit_score_formula', 'packs' ) ) {
			return;
		}
		$weights = array();
		foreach ( Digispot_Audit_Packs::all() as $pack_id => $pack ) {
			$weights[ $pack_id ] = (int) $pack['weight'];
		}
		$scores['overall'] = Digispot_Audit_Scoring::overall_from_packs( $pack_scores, $weights );
	}

	/**
	 * Write a compute() result to the seo_analysis/seo_issues/seo_history
	 * tables. Identical to the pre-split analyze_post() write path.
	 *
	 * @param int     $post_id
	 * @param string  $run_id
	 * @param WP_Post $post
	 * @param array   $computed Return value of compute().
	 * @return int|false Analysis row id, or false.
	 */
	private function persist( $post_id, $run_id, $post, array $computed ) {
		global $wpdb;

		$results      = $computed['results'];
		$scores       = $computed['scores'];
		$grade        = $computed['grade'];
		$issue_counts = $computed['issue_counts'];
		$pack_scores  = isset( $computed['pack_scores'] ) ? $computed['pack_scores'] : array();

		// Get focus keyword metrics
		$keyword_metrics = $this->get_keyword_metrics( $post_id );

		// Calculate content hash
		$async_handler = new Digispot_SEO_Async_Handler();
		$content_hash  = $this->calculate_content_hash( $post_id );

		// Store main analysis
		$table_analysis = $wpdb->prefix . 'digispot_seo_analysis';
		$analysis_data  = array(
			'post_id'             => $post_id,
			'run_id'              => $run_id,
			'post_type'           => $post->post_type,
			'overall_score'       => $scores['overall'],
			'meta_score'          => $scores['meta'],
			'content_score'       => $scores['content'],
			'technical_score'     => $scores['technical'],
			'readability_score'   => $scores['readability'],
			'grade'               => $grade,
			'total_issues'        => $issue_counts['total'],
			'critical_issues'     => $issue_counts['critical'],
			'warning_issues'      => $issue_counts['warning'],
			'info_issues'         => $issue_counts['info'],
			'success_issues'      => isset( $issue_counts['success'] ) ? $issue_counts['success'] : 0,
			'has_title'           => ! empty( get_post_meta( $post_id, '_digispot_meta_title', true ) ),
			'has_description'     => ! empty( get_post_meta( $post_id, '_digispot_meta_description', true ) ),
			'has_focus_keyword'   => ! empty( get_post_meta( $post_id, '_digispot_focus_keyword', true ) ),
			'has_og_image'        => ! empty( $this->get_og_image( $post_id ) ),
			'has_schema'          => $this->post_has_schema( $post_id ),
			'has_canonical'       => ! empty( get_post_meta( $post_id, '_digispot_canonical_url', true ) ),
			'focus_keyword'       => $keyword_metrics['keyword'],
			'keyword_in_title'    => $keyword_metrics['in_title'],
			'keyword_in_description' => $keyword_metrics['in_description'],
			'keyword_in_content'  => $keyword_metrics['in_content'],
			'keyword_density'     => $keyword_metrics['density'],
			'word_count'          => $keyword_metrics['word_count'],
			'content_hash'        => $content_hash,
			'last_analyzed'       => current_time( 'mysql' ),
		);

		// Check if analysis exists and save historical snapshot
		$existing_data = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM $table_analysis WHERE post_id = %d",
				$post_id
			),
			ARRAY_A
		);

		// Save historical snapshot before overwriting
		if ( $existing_data ) {
			// Get existing issues for snapshot
			$table_issues      = $wpdb->prefix . 'digispot_seo_issues';
			$existing_issues   = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM $table_issues WHERE post_id = %d",
					$post_id
				),
				ARRAY_A
			);

			// Fold the pre-write pack scores into the snapshot (additive key
			// inside snapshot_data — save_snapshot()'s signature is unchanged;
			// it only ever reads specific legacy-column keys for the row
			// columns and json_encodes the rest of $analysis_data verbatim).
			// $wpdb never throws on a missing table (it returns false/null and
			// sets last_error, it doesn't raise a \Throwable) — a missing table
			// (dbDelta failed) must not break the page analysis this write is
			// otherwise about to save, and must never let a raw DB error string
			// leak into cron/REST output.
			$existing_data['pack_scores'] = array();
			$prev_suppress             = $wpdb->suppress_errors( true );
			$table_pack_scores         = $wpdb->prefix . 'digispot_seo_pack_scores';
			$existing_pack_score_rows  = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT pack, score, checks, issues, created_at FROM $table_pack_scores WHERE post_id = %d",
					$post_id
				),
				ARRAY_A
			);
			if ( $wpdb->last_error ) {
				Digispot_Logger::error( 'Digispot AI: could not read digispot_seo_pack_scores for snapshot', array( 'post_id' => $post_id, 'error' => $wpdb->last_error ) );
			} elseif ( $existing_pack_score_rows ) {
				$existing_data['pack_scores'] = $existing_pack_score_rows;
			}
			$wpdb->suppress_errors( $prev_suppress );

			// Save snapshot
			Digispot_SEO_History_Manager::save_snapshot(
				$post_id,
				$run_id,
				$existing_data,
				$existing_issues
			);

			// Check if score improved or declined
			$old_score = $existing_data['overall_score'];
			$new_score = $scores['overall'];

			if ( $new_score > $old_score ) {
				Digispot_SEO_Run_Manager::increment_improved( $run_id );
			} elseif ( $new_score < $old_score ) {
				Digispot_SEO_Run_Manager::increment_declined( $run_id );
			}

			// Update existing
			$wpdb->update(
				$table_analysis,
				$analysis_data,
				array( 'id' => $existing_data['id'] ),
				array(
					'%d', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s',
					'%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d',
					'%d', '%d', '%d', '%s', '%d', '%d', '%d', '%f', '%d',
					'%s', '%s',
				),
				array( '%d' )
			);
			$analysis_id = $existing_data['id'];
		} else {
			// Insert new
			$wpdb->insert(
				$table_analysis,
				$analysis_data,
				array(
					'%d', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s',
					'%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d',
					'%d', '%d', '%d', '%s', '%d', '%d', '%d', '%f', '%d',
					'%s', '%s',
				)
			);
			$analysis_id = $wpdb->insert_id;
		}

		// Increment analyzed counter
		Digispot_SEO_Run_Manager::increment_analyzed( $run_id );

		// Build map of previous issues for comparison
		$previous_issues_map = array();
		if ( isset( $existing_issues ) && ! empty( $existing_issues ) ) {
			foreach ( $existing_issues as $old_issue ) {
				$previous_issues_map[ $old_issue['checker_id'] ] = $old_issue;
			}
		}

		// Delete old issues
		$table_issues = $wpdb->prefix . 'digispot_seo_issues';
		$wpdb->delete(
			$table_issues,
			array( 'post_id' => $post_id ),
			array( '%d' )
		);

		// Store individual issues with auto-fix detection.
		// Preserve user dismissals: ignored / manually-fixed must survive re-audit
		// when the checker still fails — otherwise Mark fixed / Ignore is wiped
		// the next time the page is analyzed.
		$active_issue_counts = array(
			'critical' => 0,
			'warning'  => 0,
			'info'     => 0,
			'success'  => 0,
			'total'    => 0,
		);

		foreach ( $results as $result ) {
			$status         = 'active';
			$fixed_manually = 0;
			$ignored        = 0;
			$ignore_reason  = '';
			$fixed_at       = null;
			$fixed_by       = null;

			if ( isset( $previous_issues_map[ $result['checker_id'] ] ) ) {
				$old_issue        = $previous_issues_map[ $result['checker_id'] ];
				$old_status       = isset( $old_issue['status'] ) ? (string) $old_issue['status'] : 'active';
				$still_actionable = in_array( $result['severity'], array( 'critical', 'warning', 'info' ), true )
					&& (int) $result['score'] < 90;

				if ( $still_actionable && 'ignored' === $old_status ) {
					$status        = 'ignored';
					$ignored       = 1;
					$ignore_reason = isset( $old_issue['ignore_reason'] ) ? (string) $old_issue['ignore_reason'] : '';
					$fixed_at      = $old_issue['fixed_at'] ?? null;
					$fixed_by      = isset( $old_issue['fixed_by'] ) ? (int) $old_issue['fixed_by'] : null;
				} elseif ( $still_actionable && 'fixed' === $old_status && ! empty( $old_issue['fixed_manually'] ) ) {
					$status         = 'fixed';
					$fixed_manually = 1;
					$fixed_at       = $old_issue['fixed_at'] ?? current_time( 'mysql' );
					$fixed_by       = isset( $old_issue['fixed_by'] ) ? (int) $old_issue['fixed_by'] : ( get_current_user_id() ?: null );
				} elseif ( ! $still_actionable && 'fixed' === $old_status ) {
					// Fixed earlier and still passing: keep it in the fix history.
					$status         = 'fixed';
					$fixed_manually = (int) ( $old_issue['fixed_manually'] ?? 0 );
					$fixed_at       = $old_issue['fixed_at'] ?? current_time( 'mysql' );
					$fixed_by       = isset( $old_issue['fixed_by'] ) ? (int) $old_issue['fixed_by'] : null;
				} elseif (
					in_array( $old_issue['severity'], array( 'critical', 'warning' ), true ) &&
					in_array( $result['severity'], array( 'success', 'info' ), true )
				) {
					// Severity improved on re-audit — treat as auto-fixed.
					$status         = 'fixed';
					$fixed_manually = 0;
					$fixed_at       = current_time( 'mysql' );
					$fixed_by       = get_current_user_id() ?: null;
				}
			}

			$wpdb->insert(
				$table_issues,
				array(
					'analysis_id'    => $analysis_id,
					'post_id'        => $post_id,
					'run_id'         => $run_id,
					'checker_id'     => $result['checker_id'],
					'checker_name'   => $result['checker_name'],
					'category'       => $result['category'],
					'severity'       => $result['severity'],
					'status'         => $status,
					'score'          => $result['score'],
					'message'        => $result['message'],
					'recommendation' => $result['recommendation'],
					'fixed_manually' => $fixed_manually,
					'ignored'        => $ignored,
					'ignore_reason'  => $ignore_reason,
					'fixed_at'       => $fixed_at,
					'fixed_by'       => $fixed_by,
					// Fold extraction confidence and exclude_from_score into the
					// data blob (no schema change) so the UI can flag low-
					// confidence content results, and so the live-score preview
					// can correctly exclude a stored-only "tip" (e.g. Core Web
					// Vitals with no PSI key) from the category weighting when
					// it merges this row back in — that flag is compute-time-only
					// and would otherwise be lost across the persist boundary.
					'data'           => maybe_serialize(
						array_merge(
							is_array( $result['data'] ) ? $result['data'] : array( 'value' => $result['data'] ),
							array(
								'confidence'         => $result['confidence'] ?? 'high',
								'exclude_from_score' => ! empty( $result['exclude_from_score'] ),
							)
						)
					),
				),
				array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%s' )
			);

			// Active-only counts for dashboard chips (ignored/fixed must not inflate totals).
			if ( 'active' === $status && isset( $active_issue_counts[ $result['severity'] ] ) ) {
				$active_issue_counts[ $result['severity'] ]++;
			}
		}

		$active_issue_counts['total'] = $active_issue_counts['critical'] + $active_issue_counts['warning'];

		// Analysis row was written before dismissals were applied — correct it now.
		$wpdb->update(
			$table_analysis,
			array(
				'total_issues'    => $active_issue_counts['total'],
				'critical_issues' => $active_issue_counts['critical'],
				'warning_issues'  => $active_issue_counts['warning'],
				'info_issues'     => $active_issue_counts['info'],
				'success_issues'  => $active_issue_counts['success'],
			),
			array( 'id' => $analysis_id ),
			array( '%d', '%d', '%d', '%d', '%d' ),
			array( '%d' )
		);

		$this->upsert_pack_scores( $post_id, $run_id, $pack_scores );

		return $analysis_id;
	}

	/**
	 * Write this run's pack scores to digispot_seo_pack_scores (latest-only —
	 * one row per post per pack, R5) and delete rows for any pack that is no
	 * longer in the result set (pack disabled, or its only checker excluded
	 * by applies_to()). $wpdb-error-guarded (last_error, not \Throwable — $wpdb
	 * doesn't throw): a missing/broken table must not fail the page analysis
	 * persist() just saved, and must never leak a raw DB error string.
	 *
	 * @param int    $post_id
	 * @param string $run_id
	 * @param array  $pack_scores From calculate_pack_scores(): pack => [score, checks, issues].
	 */
	private function upsert_pack_scores( $post_id, $run_id, array $pack_scores ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_pack_scores';
		$now   = current_time( 'mysql' );

		// $wpdb never throws (a missing/broken table returns false and sets
		// last_error, it doesn't raise a \Throwable) — suppress its own error
		// output (which can otherwise leak raw HTML into a cron run or a REST
		// response) and check last_error explicitly instead.
		$prev_suppress = $wpdb->suppress_errors( true );

		// One multi-row INSERT … ON DUPLICATE KEY UPDATE instead of up to 10
		// single-row upserts (at most 10 packs today).
		if ( $pack_scores ) {
			$value_groups = array();
			$params       = array();
			foreach ( $pack_scores as $pack => $data ) {
				$value_groups[] = '(%d, %s, %s, %d, %d, %d, %s)';
				array_push( $params, $post_id, $run_id, $pack, (int) $data['score'], (int) $data['checks'], (int) $data['issues'], $now );
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $wpdb->prepare() below covers every value; $table is a fixed prefix+literal identifier.
			$sql = "INSERT INTO $table (post_id, run_id, pack, score, checks, issues, created_at) VALUES "
				. implode( ', ', $value_groups )
				. ' ON DUPLICATE KEY UPDATE run_id = VALUES(run_id), score = VALUES(score), checks = VALUES(checks), issues = VALUES(issues), created_at = VALUES(created_at)';

			$wpdb->query( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared; the only interpolation is the table name.

			if ( $wpdb->last_error ) {
				Digispot_Logger::error( 'Digispot AI: could not write digispot_seo_pack_scores', array( 'post_id' => $post_id, 'error' => $wpdb->last_error ) );
				$wpdb->suppress_errors( $prev_suppress );
				return;
			}
		}

		// Drop rows for packs no longer present in this run (e.g. the pack
		// was disabled, or every one of its checkers was excluded).
		$known_packs = array_keys( $pack_scores );
		if ( $known_packs ) {
			$placeholders = implode( ',', array_fill( 0, count( $known_packs ), '%s' ) );
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM $table WHERE post_id = %d AND pack NOT IN ($placeholders)",
					array_merge( array( $post_id ), $known_packs )
				)
			);
		} else {
			$wpdb->delete( $table, array( 'post_id' => $post_id ), array( '%d' ) );
		}

		if ( $wpdb->last_error ) {
			Digispot_Logger::error( 'Digispot AI: could not clean up digispot_seo_pack_scores', array( 'post_id' => $post_id, 'error' => $wpdb->last_error ) );
		}

		$wpdb->suppress_errors( $prev_suppress );
	}

	/**
	 * Analyze a post: compute() then persist(). Signature and return value
	 * unchanged from the pre-split implementation.
	 *
	 * @param int    $post_id Post ID
	 * @param string $run_id Optional run ID (will be generated if not provided)
	 * @return bool True on success
	 */
	public function analyze_post( $post_id, $run_id = null ) {
		// Generate run_id if not provided (single-page analysis)
		if ( ! $run_id ) {
			$run_id = Digispot_SEO_Run_Manager::start_run( 1, 0, 'single' );
		}

		$source = new Digispot_Audit_Source( (int) $post_id );
		$post   = $source->post();
		if ( ! $post ) {
			return false;
		}

		$start_time = microtime( true );

		$computed = $this->compute( $post_id, $source );
		// Two audits of the same page at once (queue batch + save trigger) must not
		// interleave their delete-then-insert of the issue rows: serialise the write.
		global $wpdb;
		$lock   = 'digispot_seo_' . $wpdb->prefix . (int) $post_id;
		$locked = (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', $lock ) );
		try {
			$analysis_id = $this->persist( $post_id, $run_id, $post, $computed );
		} finally {
			if ( $locked ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}

		// get_analysis() serves this cache for an hour; callers read it right after a fresh audit.
		delete_transient( "digispot_seo_{$post_id}" );

		// Content facts (Content tab) from the same source, so no second fetch.
		// A failure here never fails the audit.
		if ( false !== $analysis_id && class_exists( 'Digispot_Content_Facts' ) ) {
			try {
				$flesch = null;
				foreach ( $computed['results'] as $result ) {
					if ( 'flesch_reading_ease' === ( $result['checker_id'] ?? '' ) && isset( $result['data']['flesch_score'] ) && is_numeric( $result['data']['flesch_score'] ) ) {
						$flesch = (float) $result['data']['flesch_score'];
					}
				}
				Digispot_Content_Facts::record( $post_id, $source, $flesch );
			} catch ( \Throwable $e ) {
				Digispot_Logger::error( "Content facts failed for post {$post_id}", array( 'error' => $e->getMessage() ) );
			}
			// Videos on the page (video schema + video sitemap), from the same rendered content.
			if ( class_exists( 'Digispot_Video_Index' ) ) {
				try {
					Digispot_Video_Index::record( $post_id, $source );
				} catch ( \Throwable $e ) {
					Digispot_Logger::error( "Video index failed for post {$post_id}", array( 'error' => $e->getMessage() ) );
				}
			}
		}

		$execution_time = round( ( microtime( true ) - $start_time ) * 1000, 2 );

		// Log performance
		Digispot_Logger::debug( "Digispot SEO: Analyzed post {$post_id} in {$execution_time}ms" );

		// Fire action hook
		do_action( 'digispot_seo_analysis_complete', $post_id, $computed['scores'], $computed['results'] );

		return false !== $analysis_id;
	}

	/**
	 * Score a draft against the same 27 checkers, WITHOUT ever writing to
	 * seo_analysis/seo_issues/seo_history. Network/site-level checkers
	 * (supports_preview() === false) are never run, nor are the checkers the
	 * source can't score honestly (Digispot_Preview_Source::stored_only_checkers());
	 * their last stored result is merged in so the total stays on the same
	 * 0–100 scale, and their ids are surfaced via pending_checkers when no
	 * stored analysis exists yet.
	 *
	 * @param int                    $post_id Post ID.
	 * @param Digispot_Preview_Source $source Draft overlay source.
	 * @return array See Digispot_Preview_Endpoint for the full response shape.
	 */
	public function preview( $post_id, Digispot_Preview_Source $source ) {
		$post_id = (int) $post_id;

		// Page-scope, pack-active checkers only — site-scope checkers
		// (https, sitemap, analytics_setup) never entered a page's score,
		// live or persisted, and a disabled pack's checkers show no hints.
		$page_checkers = $this->get_checkers( null );
		$stored_only   = $source->stored_only_checkers();

		$live_ids = array();
		foreach ( $page_checkers as $id => $checker ) {
			if ( $checker->supports_preview() && ! in_array( $id, $stored_only, true ) ) {
				$live_ids[] = $id;
			}
		}

		$computed = $this->compute( $post_id, $source, $live_ids );
		$results  = $computed['results'];

		$stored = $this->get_analysis( $post_id );
		$stored_issues_by_checker = array();
		if ( $stored && ! empty( $stored['issues'] ) ) {
			foreach ( $stored['issues'] as $issue ) {
				$stored_issues_by_checker[ $issue['checker_id'] ] = $issue;
			}
		}

		$stored_checkers  = array();
		$pending_checkers = array();

		foreach ( $page_checkers as $id => $checker ) {
			if ( in_array( $id, $live_ids, true ) ) {
				continue;
			}

			$stored_checkers[] = $id;

			if ( isset( $stored_issues_by_checker[ $id ] ) ) {
				$old = $stored_issues_by_checker[ $id ];
				$results[] = array(
					'checker_id'         => $id,
					'checker_name'       => $checker->get_name(),
					'category'           => $old['category'],
					'pack'               => $checker->pack(),
					'severity'           => $old['severity'],
					'score'              => (int) $old['score'],
					'message'            => $old['message'],
					'recommendation'     => $old['recommendation'],
					'data'               => is_array( $old['data'] ) ? $old['data'] : array(),
					'confidence'         => isset( $old['data']['confidence'] ) ? $old['data']['confidence'] : 'high',
					// See persist()'s write of this key: without it a merged
					// "tip" (e.g. Core Web Vitals with no PSI key) would wrongly
					// count toward the category average in preview but not in
					// the full audit.
					'exclude_from_score' => ! empty( $old['data']['exclude_from_score'] ),
					'weight'             => $checker->get_weight(),
					'stored'             => true,
					'stored_at'          => isset( $stored['last_analyzed'] ) ? $stored['last_analyzed'] : null,
				);
			} else {
				$pending_checkers[] = $id;
			}
		}

		// Carry ignored / manually-fixed status from the stored issue onto the
		// matching live result so re-typing a draft doesn't resurrect a
		// dismissed issue as a fresh "preview" row.
		foreach ( $results as &$result ) {
			if ( ! empty( $result['stored'] ) ) {
				continue;
			}
			$old = $stored_issues_by_checker[ $result['checker_id'] ] ?? null;
			if ( $old && in_array( $old['status'], array( 'ignored', 'fixed' ), true )
				&& in_array( $result['severity'], array( 'critical', 'warning', 'info' ), true ) ) {
				$result['status'] = $old['status'];
			} else {
				$result['status'] = 'preview';
			}
		}
		unset( $result );

		$scores       = $this->calculate_scores( $results );
		$pack_scores  = $this->calculate_pack_scores( $results );
		$this->apply_pack_weighted_overall( $scores, $pack_scores );
		$grade        = $this->calculate_grade( $scores['overall'] );
		$issue_counts = $this->count_issues( $results );

		return array(
			'results'          => $results,
			'scores'           => $scores,
			'pack_scores'      => $pack_scores,
			'grade'            => $grade,
			'issue_counts'     => $issue_counts,
			'live_checkers'    => $live_ids,
			'stored_checkers'  => $stored_checkers,
			'pending_checkers' => $pending_checkers,
			'saved_score'      => $stored['overall_score'] ?? null,
			'saved_at'         => $stored['last_analyzed'] ?? null,
			'elapsed_ms'       => $computed['elapsed_ms'],
		);
	}

	/**
	 * Server-declared thresholds for the browser's instant (pre-score) hints,
	 * collected from every checker that declares one. See
	 * Digispot_Checker_Base::instant_rule().
	 *
	 * @return array[]
	 */
	public function instant_rules() {
		$rules = array();
		foreach ( $this->get_checkers( null ) as $checker ) {
			$rule = $checker->instant_rule();
			if ( is_array( $rule ) ) {
				$rules[] = $rule;
			}
		}
		return $rules;
	}

	/**
	 * Calculate scores by category
	 *
	 * @param array $results Checker results
	 * @return array Scores
	 */
	private function calculate_scores( $results ) {
		$categories = array(
			'meta'        => array(),
			'content'     => array(),
			'technical'   => array(),
			'readability' => array(),
		);

		// Group results by category
		foreach ( $results as $result ) {
			$category = $result['category'];
			if ( isset( $categories[ $category ] ) ) {
				$categories[ $category ][] = $result;
			}
		}

		// Calculate weighted average for each category
		$scores = array();
		foreach ( $categories as $category => $category_results ) {
			$scores[ $category ] = $this->calculate_weighted_score( $category_results );
		}

		// Calculate overall score (weighted average of categories)
		$category_weights = array(
			'meta'        => 30, // 30%
			'content'     => 35, // 35%
			'technical'   => 25, // 25%
			'readability' => 10, // 10%
		);

		$overall = 0;
		$active_weight = 0;
		foreach ( $category_weights as $category => $weight ) {
			if ( null !== $scores[ $category ] ) {
				$overall += ( $scores[ $category ] * $weight );
				$active_weight += $weight;
			}
		}

		$scores['overall'] = $active_weight > 0 ? round( $overall / $active_weight ) : 0;

		return $scores;
	}

	/**
	 * Calculate weighted score for category
	 *
	 * @param array $results Category results
	 * @return int Score (0-100)
	 */
	private function calculate_weighted_score( $results ) {
		if ( empty( $results ) ) {
			// No checkers ran for this category — e.g. every checker in the
			// content pack is disabled. NULL ("not measured"), not 0 ("scored
			// zero"): the legacy score columns allow NULL (no NOT NULL in
			// their CREATE TABLE), calculate_scores()'s overall-score loop
			// already treats an empty category as absent, and the SPA's
			// packScoresFromLegacy() only shows a chip for a numeric score.
			return null;
		}

		$scored_results = array_values(
			array_filter(
				$results,
				static function ( $result ) {
					return empty( $result['exclude_from_score'] );
				}
			)
		);
		if ( empty( $scored_results ) ) {
			return null;
		}

		return Digispot_Audit_Scoring::weighted( $scored_results, $this->checkers );
	}

	/**
	 * Group results by pack (a second axis on top of the legacy category —
	 * see includes/audit/packs.php) and weight each group the same way
	 * calculate_weighted_score() weights a legacy category. Additive: never
	 * read by calculate_scores()/overall_score in B2 (R2 — pack-weighted
	 * overall_score is a B3 change), only persisted to
	 * digispot_seo_pack_scores and returned to the SPA as pack chips.
	 *
	 * @param array $results Checker results (each carries 'pack').
	 * @return array<string,array{score:int,checks:int,issues:int}>
	 */
	private function calculate_pack_scores( array $results ) {
		$by_pack = array();
		foreach ( $results as $result ) {
			$pack = isset( $result['pack'] ) && $result['pack']
				? $result['pack']
				: Digispot_Audit_Packs::default_pack_for_category( isset( $result['category'] ) ? $result['category'] : 'meta' );
			$by_pack[ $pack ][] = $result;
		}

		$pack_scores = array();
		foreach ( $by_pack as $pack => $pack_results ) {
			$issues = 0;
			$scored = 0;
			foreach ( $pack_results as $result ) {
				if ( in_array( isset( $result['severity'] ) ? $result['severity'] : '', array( 'critical', 'warning' ), true ) ) {
					$issues++;
				}
				if ( empty( $result['exclude_from_score'] ) ) {
					$scored++;
				}
			}
			// scored=0 (every checker excluded itself) -> not measured, not a
			// "0/100" chip; matches upsert_pack_scores()'s own assumption.
			if ( 0 === $scored ) {
				continue;
			}

			$pack_scores[ $pack ] = array(
				'score'  => Digispot_Audit_Scoring::weighted( $pack_results, $this->checkers ),
				'checks' => count( $pack_results ),
				'issues' => $issues,
				// Results that actually count toward this pack's score (not
				// exclude_from_score) -- overall_from_packs() skips a pack
				// where this is 0, so a fully-excluded pack (e.g. every geo
				// checker excluded on this page) doesn't drag the weighted
				// overall toward 0.
				'scored' => $scored,
			);
		}

		return $pack_scores;
	}

	/**
	 * Calculate grade from score. Delegates to the shared
	 * Digispot_Audit_Scoring::grade() (same bands: dashboard / Pages UI /
	 * /seo-audit/stats, and Digispot_Site_Auditor use the identical function).
	 *
	 * @param int $score Overall score
	 * @return string Grade
	 */
	private function calculate_grade( $score ) {
		return Digispot_Audit_Scoring::grade( $score );
	}

	/**
	 * Count issues by severity.
	 *
	 * "total" is actionable issues only (critical + warning). Success and info
	 * are tracked separately so the UI "Issues Found" is not inflated by
	 * passed checks.
	 *
	 * @param array $results Checker results
	 * @return array Issue counts
	 */
	private function count_issues( $results ) {
		$counts = array(
			'critical' => 0,
			'warning'  => 0,
			'info'     => 0,
			'success'  => 0,
			'total'    => 0,
		);

		foreach ( $results as $result ) {
			$severity = isset( $result['severity'] ) ? $result['severity'] : '';
			if ( isset( $counts[ $severity ] ) ) {
				$counts[ $severity ]++;
			}
		}

		$counts['total'] = $counts['critical'] + $counts['warning'];

		return $counts;
	}

	/**
	 * Get keyword metrics for the analysis row.
	 *
	 * Uses the same sources and matcher as the meta/content checkers so stored
	 * flags (keyword_in_title, density, etc.) stay consistent with reported issues.
	 *
	 * @param int $post_id Post ID
	 * @return array Keyword metrics
	 */
	private function get_keyword_metrics( $post_id ) {
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-keyword-matcher.php';

		$keyword = get_post_meta( $post_id, '_digispot_focus_keyword', true );
		$post    = get_post( $post_id );

		if ( ! $post ) {
			return array(
				'keyword'        => '',
				'in_title'       => false,
				'in_description' => false,
				'in_content'     => false,
				'density'        => 0.0,
				'word_count'     => 0,
			);
		}

		// Prefer Digispot meta title/description (same as meta checkers), then fallbacks.
		$title = get_post_meta( $post_id, '_digispot_meta_title', true );
		if ( empty( $title ) ) {
			$title = $post->post_title;
		}
		$description = get_post_meta( $post_id, '_digispot_meta_description', true );
		if ( empty( $description ) ) {
			$description = ! empty( $post->post_excerpt )
				? $post->post_excerpt
				: wp_trim_words( wp_strip_all_tags( preg_replace( '/\[\/?[a-zA-Z][\w-]*[^\]]*\]/', ' ', strip_shortcodes( (string) $post->post_content ) ) ), 30, '...' );
		}

		setup_postdata( $post );
		$rendered_content = apply_filters( 'the_content', $post->post_content );
		wp_reset_postdata();

		$content    = wp_strip_all_tags( $rendered_content );
		$word_count = Digispot_Keyword_Matcher::word_count( $content );

		if ( empty( $keyword ) ) {
			return array(
				'keyword'        => '',
				'in_title'       => false,
				'in_description' => false,
				'in_content'     => false,
				'density'        => 0.0,
				'word_count'     => $word_count,
			);
		}

		return array(
			'keyword'        => $keyword,
			'in_title'       => Digispot_Keyword_Matcher::present( $keyword, $title ),
			'in_description' => Digispot_Keyword_Matcher::present( $keyword, $description ),
			'in_content'     => Digispot_Keyword_Matcher::present( $keyword, $content ),
			'density'        => Digispot_Keyword_Matcher::density( $keyword, $content ),
			'word_count'     => $word_count,
		);
	}

	/**
	 * Whether a post has schema markup in either store.
	 *
	 * Checks the page-schemas table (the live store written by the metabox,
	 * Quick Edit and Bulk Editor) before the legacy `_digispot_schema_markup`
	 * meta. Reading only the legacy meta reported correctly-configured pages
	 * as missing schema.
	 *
	 * @param int $post_id Post ID
	 * @return bool
	 */
	private function post_has_schema( $post_id ) {
		if ( class_exists( 'Digispot_Page_Schema_Manager' ) ) {
			$config = Digispot_Page_Schema_Manager::get_page_schema_with_fallback( $post_id );

			if ( $config && ( ! empty( $config['schema_json'] ) || ! empty( $config['auto_generate'] ) ) ) {
				return true;
			}
		}

		return ! empty( get_post_meta( $post_id, '_digispot_schema_markup', true ) );
	}

	/**
	 * Get OG image
	 *
	 * @param int $post_id Post ID
	 * @return string OG image URL
	 */
	private function get_og_image( $post_id ) {
		$og_image = get_post_meta( $post_id, '_digispot_og_image', true );

		if ( ! empty( $og_image ) ) {
			return $og_image;
		}

		if ( has_post_thumbnail( $post_id ) ) {
			return get_the_post_thumbnail_url( $post_id, 'full' );
		}

		return '';
	}

	/**
	 * Calculate content hash
	 *
	 * @param int $post_id Post ID
	 * @return string MD5 hash
	 */
	private function calculate_content_hash( $post_id ) {
		// The queue's change gate compares against this value, so both must be
		// the same hash (two different ones re-analyzed every page on every save).
		if ( ! class_exists( 'Digispot_SEO_Async_Handler' ) ) {
			require_once __DIR__ . '/class-seo-async-handler.php';
		}
		return Digispot_SEO_Async_Handler::calculate_content_hash( $post_id );
	}

	/**
	 * Get analysis for post
	 *
	 * @param int $post_id Post ID
	 * @return array|null Analysis data
	 */
	public function get_analysis( $post_id ) {
		// Try transient first
		$cache_key = "digispot_seo_{$post_id}";
		$cached    = get_transient( $cache_key );

		if ( $cached !== false ) {
			return $cached;
		}

		// Get from database
		global $wpdb;
		$table    = $wpdb->prefix . 'digispot_seo_analysis';
		$analysis = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM $table WHERE post_id = %d", $post_id ),
			ARRAY_A
		);

		if ( ! $analysis ) {
			return null;
		}

		// Ensure overall_score and grade are accurate if category scores exist
		if ( empty( $analysis['overall_score'] ) || (int) $analysis['overall_score'] === 0 ) {
			$meta = (int) ( $analysis['meta_score'] ?? 0 );
			$content = (int) ( $analysis['content_score'] ?? 0 );
			$tech = (int) ( $analysis['technical_score'] ?? 0 );
			$read = (int) ( $analysis['readability_score'] ?? 0 );
			if ( $meta > 0 || $content > 0 || $tech > 0 || $read > 0 ) {
				$analysis['overall_score'] = (int) round( ( $meta * 0.30 ) + ( $content * 0.35 ) + ( $tech * 0.25 ) + ( $read * 0.10 ) );
				$analysis['grade'] = $this->calculate_grade( $analysis['overall_score'] );
			}
		}

		// Get issues
		$table_issues = $wpdb->prefix . 'digispot_seo_issues';
		$issues       = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM $table_issues WHERE post_id = %d", $post_id ),
			ARRAY_A
		);

		// Unserialize data
		if ( is_array( $issues ) ) {
			foreach ( $issues as &$issue ) {
				$issue['data'] = maybe_unserialize( $issue['data'] );
				if ( ! is_array( $issue['data'] ) ) {
					$issue['data'] = array();
				}
				$issue['category']    = $issue['category'] ?? 'meta';
				$issue['severity']    = $issue['severity'] ?? 'info';
				$issue['score']       = (int) ( $issue['score'] ?? 0 );
				$issue['checker_id']  = $issue['checker_id'] ?? '';
				$issue['checker_name']= Digispot_Checker_Registry::instance()->name_of( $issue['checker_id'], $issue['checker_name'] ?? '' );
				// Second axis on top of category (works for 1.0.0-era rows too —
				// the registry falls back to a static map when a checker id is
				// unknown). See includes/audit/packs.php.
				$issue['pack']        = Digispot_Checker_Registry::instance()->pack_of( $issue['checker_id'] );
			}
			unset( $issue );
		} else {
			$issues = array();
		}

		$analysis['issues'] = $issues;

		// Attach WordPress post metadata
		$post = get_post( $post_id );
		if ( $post ) {
			$analysis['post_title']  = get_the_title( $post_id ) ?: $post->post_title;
			$analysis['post_url']    = get_permalink( $post_id ) ?: '';
			$analysis['post_slug']   = $post->post_name ?: '';
			$analysis['post_status'] = $post->post_status ?: 'publish';
			$analysis['post_type']   = $post->post_type ?: 'page';
		} else {
			$analysis['post_title']  = 'Page #' . $post_id;
			$analysis['post_url']    = '';
			$analysis['post_slug']   = '';
			$analysis['post_status'] = 'publish';
			$analysis['post_type']   = 'page';
		}

		// Ensure issue count keys exist
		$analysis['critical_issues'] = (int) ( $analysis['critical_issues'] ?? 0 );
		$analysis['warning_issues']  = (int) ( $analysis['warning_issues'] ?? 0 );
		$analysis['info_issues']     = (int) ( $analysis['info_issues'] ?? 0 );
		$analysis['total_issues']    = (int) ( $analysis['total_issues'] ?? ( $analysis['critical_issues'] + $analysis['warning_issues'] ) );

		// Pack scores (empty array for a 1.0.0-era row never re-audited since
		// the pack-scores table existed, or if the table write failed) — the
		// SPA derives 4 chips from the legacy columns when this is empty.
		$analysis['pack_scores'] = array();
		$prev_suppress           = $wpdb->suppress_errors( true );
		$table_pack_scores       = $wpdb->prefix . 'digispot_seo_pack_scores';
		$pack_rows               = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pack, score, checks, issues, created_at FROM $table_pack_scores WHERE post_id = %d",
				$post_id
			),
			ARRAY_A
		);
		if ( $wpdb->last_error ) {
			Digispot_Logger::error( 'Digispot AI: could not read digispot_seo_pack_scores', array( 'post_id' => $post_id, 'error' => $wpdb->last_error ) );
		} elseif ( $pack_rows ) {
			$analysis['pack_scores'] = $pack_rows;
		}
		$wpdb->suppress_errors( $prev_suppress );

		// Cache for 1 hour
		set_transient( $cache_key, $analysis, HOUR_IN_SECONDS );

		return $analysis;
	}

	/**
	 * Recompute analysis issue counters from active rows only.
	 * Call after Mark fixed / Ignore so page chips and dashboard stats stay honest.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function recount_post_issue_counts( $post_id ) {
		global $wpdb;

		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return;
		}

		$issues_table   = $wpdb->prefix . 'digispot_seo_issues';
		$analysis_table = $wpdb->prefix . 'digispot_seo_analysis';

		$counts = array(
			'critical' => 0,
			'warning'  => 0,
			'info'     => 0,
			'success'  => 0,
		);

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $issues_table is the plugin's prefixed table name.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT severity, COUNT(*) AS cnt
				FROM {$issues_table}
				WHERE post_id = %d AND status = %s
				GROUP BY severity",
				$post_id,
				'active'
			),
			ARRAY_A
		);

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$sev = isset( $row['severity'] ) ? (string) $row['severity'] : '';
				if ( isset( $counts[ $sev ] ) ) {
					$counts[ $sev ] = (int) $row['cnt'];
				}
			}
		}

		$total = $counts['critical'] + $counts['warning'];

		$wpdb->update(
			$analysis_table,
			array(
				'critical_issues' => $counts['critical'],
				'warning_issues'  => $counts['warning'],
				'info_issues'     => $counts['info'],
				'success_issues'  => $counts['success'],
				'total_issues'    => $total,
			),
			array( 'post_id' => $post_id ),
			array( '%d', '%d', '%d', '%d', '%d' ),
			array( '%d' )
		);

		delete_transient( "digispot_seo_{$post_id}" );
	}
}
