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
	 * Load all checker class files
	 */
	private function load_checker_classes() {
		$checkers_dir = DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/checkers/';

		// All 27 checker files: Meta(7) + Content(8) + Technical(9) + Readability(3)
		$checker_files = array(
			// Meta checkers (7)
			'class-checker-meta-title.php',
			'class-checker-meta-description.php',
			'class-checker-canonical.php',
			'class-checker-meta-robots.php',
			'class-checker-og-tags.php',
			'class-checker-twitter-cards.php',
			'class-checker-focus-keyword.php',
			// Content checkers (8)
			'class-checker-h1-tag.php',
			'class-checker-heading-structure.php',
			'class-checker-word-count.php',
			'class-checker-keyword-usage.php',
			'class-checker-keyword-density.php',
			'class-checker-images.php',
			'class-checker-internal-links.php',
			'class-checker-external-links.php',
			// Technical checkers (8)
			'class-checker-https.php',
			'class-checker-mobile-friendly.php',
			'class-checker-sitemap.php',
			'class-checker-url-structure.php',
			'class-checker-schema-markup.php',
			'class-checker-analytics-setup.php',
			'class-checker-broken-links.php',
			'class-checker-page-speed.php',
			'class-checker-core-web-vitals.php',
			// Readability checkers (3)
			'class-checker-flesch-reading-ease.php',
			'class-checker-sentence-length.php',
			'class-checker-paragraph-length.php',
		);

		foreach ( $checker_files as $file ) {
			$file_path = $checkers_dir . $file;
			if ( file_exists( $file_path ) ) {
				require_once $file_path;
			}
		}
	}

	/**
	 * Register all SEO checkers
	 */
	private function register_checkers() {
		// Load checker classes
		$this->load_checker_classes();

		// Meta checkers (7)
		$this->register_checker( 'meta_title', 'Digispot_Checker_Meta_Title' );
		$this->register_checker( 'meta_description', 'Digispot_Checker_Meta_Description' );
		$this->register_checker( 'canonical_url', 'Digispot_Checker_Canonical' );
		$this->register_checker( 'meta_robots', 'Digispot_Checker_Meta_Robots' );
		$this->register_checker( 'og_tags', 'Digispot_Checker_OG_Tags' );
		$this->register_checker( 'twitter_cards', 'Digispot_Checker_Twitter_Cards' );
		$this->register_checker( 'focus_keyword', 'Digispot_Checker_Focus_Keyword' );

		// Content checkers (8)
		$this->register_checker( 'h1_tag', 'Digispot_Checker_H1_Tag' );
		$this->register_checker( 'heading_structure', 'Digispot_Checker_Heading_Structure' );
		$this->register_checker( 'word_count', 'Digispot_Checker_Word_Count' );
		$this->register_checker( 'keyword_usage', 'Digispot_Checker_Keyword_Usage' );
		$this->register_checker( 'keyword_density', 'Digispot_Checker_Keyword_Density' );
		$this->register_checker( 'images', 'Digispot_Checker_Images' );
		$this->register_checker( 'internal_links', 'Digispot_Checker_Internal_Links' );
		$this->register_checker( 'external_links', 'Digispot_Checker_External_Links' );

		// Technical checkers (9)
		$this->register_checker( 'https', 'Digispot_Checker_HTTPS' );
		$this->register_checker( 'mobile_friendly', 'Digispot_Checker_Mobile_Friendly' );
		$this->register_checker( 'sitemap', 'Digispot_Checker_Sitemap' );
		$this->register_checker( 'url_structure', 'Digispot_Checker_URL_Structure' );
		$this->register_checker( 'schema_markup', 'Digispot_Checker_Schema_Markup' );
		$this->register_checker( 'analytics_setup', 'Digispot_Checker_Analytics_Setup' );
		$this->register_checker( 'broken_links', 'Digispot_Checker_Broken_Links' );
		$this->register_checker( 'page_speed', 'Digispot_Checker_Page_Speed' );
		$this->register_checker( 'core_web_vitals', 'Digispot_Checker_Core_Web_Vitals' );

		// Readability checkers (3)
		$this->register_checker( 'flesch_reading_ease', 'Digispot_Checker_Flesch_Reading_Ease' );
		$this->register_checker( 'sentence_length', 'Digispot_Checker_Sentence_Length' );
		$this->register_checker( 'paragraph_length', 'Digispot_Checker_Paragraph_Length' );

		// Allow plugins to register custom checkers
		do_action( 'digispot_register_seo_checkers', $this );
	}

	/**
	 * Register a checker
	 *
	 * @param string $id    Checker ID
	 * @param string $class Checker class name
	 */
	public function register_checker( $id, $class ) {
		if ( class_exists( $class ) ) {
			$this->checkers[ $id ] = new $class();
		}
	}

	/**
	 * Extraction confidence for a post ('high' | 'low'), computed once via any
	 * registered checker (they share the base implementation + cached fetch).
	 *
	 * @param int $post_id
	 * @return string
	 */
	private function get_content_confidence( $post_id ) {
		$checker = reset( $this->checkers );
		if ( $checker && method_exists( $checker, 'content_confidence' ) ) {
			return $checker->content_confidence( $post_id );
		}
		return 'high';
	}

	/**
	 * Analyze a post
	 *
	 * @param int    $post_id Post ID
	 * @param string $run_id Optional run ID (will be generated if not provided)
	 * @return bool True on success
	 */
	public function analyze_post( $post_id, $run_id = null ) {
		global $wpdb;

		// Generate run_id if not provided (single-page analysis)
		if ( ! $run_id ) {
			$run_id = Digispot_SEO_Run_Manager::start_run( 1, 0, 'single' );
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			return false;
		}

		$start_time = microtime( true );

		// Run all checkers
		$results = array();
		foreach ( $this->checkers as $id => $checker ) {
			try {
				$result = $checker->check( $post_id );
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

		// Stamp extraction confidence onto content-dependent results. Computed
		// once per post (cheap — shares the cached rendered fetch). Meta and
		// technical checkers read post meta / globals, so their accuracy doesn't
		// depend on content extraction and stay 'high' unless they already
		// reported low confidence (e.g. title/desc fallbacks).
		if ( 'low' === $this->get_content_confidence( $post_id ) ) {
			foreach ( $results as &$r ) {
				if ( isset( $r['category'] ) && in_array( $r['category'], array( 'content', 'readability' ), true ) ) {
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

		// Calculate scores
		$scores = $this->calculate_scores( $results );

		// Calculate grade
		$grade = $this->calculate_grade( $scores['overall'] );

		// Count issues by severity
		$issue_counts = $this->count_issues( $results );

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
					// Fold extraction confidence into the data blob (no schema
					// change) so the UI can flag low-confidence content results.
					'data'           => maybe_serialize(
						array_merge(
							is_array( $result['data'] ) ? $result['data'] : array( 'value' => $result['data'] ),
							array( 'confidence' => $result['confidence'] ?? 'high' )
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

		$end_time      = microtime( true );
		$execution_time = round( ( $end_time - $start_time ) * 1000, 2 );

		// Log performance
		Digispot_Logger::debug( "Digispot SEO: Analyzed post {$post_id} in {$execution_time}ms" );

		// Fire action hook
		do_action( 'digispot_seo_analysis_complete', $post_id, $scores, $results );

		return true;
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
			if ( ! empty( $categories[ $category ] ) ) {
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
			return 0;
		}

		$total_weight = 0;
		$weighted_sum = 0;

		foreach ( $results as $result ) {
			// Tips / unscored findings (e.g. CWV no API key) must not inflate averages.
			if ( ! empty( $result['exclude_from_score'] ) ) {
				continue;
			}

			$checker = $this->get_checker_by_id( $result['checker_id'] );
			$weight  = $checker ? $checker->get_weight() : 5;

			$weighted_sum += $result['score'] * $weight;
			$total_weight += $weight;
		}

		if ( $total_weight === 0 ) {
			return 0;
		}

		return round( $weighted_sum / $total_weight );
	}

	/**
	 * Get checker by ID
	 *
	 * @param string $id Checker ID
	 * @return Digispot_Checker_Base|null
	 */
	private function get_checker_by_id( $id ) {
		return isset( $this->checkers[ $id ] ) ? $this->checkers[ $id ] : null;
	}

	/**
	 * Calculate grade from score.
	 *
	 * Bands match the dashboard / Pages UI and /seo-audit/stats:
	 * >=80 excellent, 60-79 good, 40-59 needs_improvement, <40 poor.
	 *
	 * @param int $score Overall score
	 * @return string Grade
	 */
	private function calculate_grade( $score ) {
		if ( $score >= 80 ) {
			return 'excellent';
		} elseif ( $score >= 60 ) {
			return 'good';
		} elseif ( $score >= 40 ) {
			return 'needs_improvement';
		}
		return 'poor';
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
				: wp_trim_words( wp_strip_all_tags( $post->post_content ), 30, '...' );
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
		$post = get_post( $post_id );
		if ( ! $post ) {
			return '';
		}

		$data = array(
			'content'           => $post->post_content,
			'title'             => $post->post_title,
			'excerpt'           => $post->post_excerpt,
			'meta_title'        => get_post_meta( $post_id, '_digispot_meta_title', true ),
			'meta_description'  => get_post_meta( $post_id, '_digispot_meta_description', true ),
			'canonical_url'     => get_post_meta( $post_id, '_digispot_canonical_url', true ),
			'focus_keyword'     => get_post_meta( $post_id, '_digispot_focus_keyword', true ),
			'schema_markup'     => get_post_meta( $post_id, '_digispot_schema_markup', true ),
		);

		return md5( serialize( $data ) );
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
				$issue['checker_name']= $issue['checker_name'] ?? ucfirst( str_replace( '_', ' ', $issue['checker_id'] ) );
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
