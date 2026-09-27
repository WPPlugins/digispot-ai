<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * SEO Async Handler
 *
 * Manages asynchronous SEO analysis through WP-Cron queue system:
 * - Detects content changes using MD5 hash
 * - Queues analysis jobs with priority
 * - Processes queue in background (non-blocking)
 * - Implements retry logic for failed analyses
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit
 */

class Digispot_SEO_Async_Handler {

	/**
	 * Initialize the async handler
	 */
	public function __construct() {
		// Hook into post save
		add_action( 'save_post', array( $this, 'on_post_save' ), 20, 3 );

		// Hook into meta field updates
		add_action( 'updated_post_meta', array( $this, 'on_meta_update' ), 10, 4 );

		// Register queue processor
		add_action( 'digispot_process_seo_queue', array( $this, 'process_queue' ) );

		// Register manual queue triggers
		add_action( 'digispot_queue_analysis', array( $this, 'queue_analysis_from_hook' ), 10, 1 );
		add_action( 'wp_ajax_digispot_queue_analysis', array( $this, 'ajax_queue_analysis' ) );

		// Register cleanup task
		add_action( 'digispot_cleanup_seo_queue', array( $this, 'cleanup_queue' ) );

		// Schedule cron events if not already scheduled
		$this->schedule_cron_events();
	}

	/**
	 * Schedule WP-Cron events
	 */
	private function schedule_cron_events() {
		// Queue processor: Every 1 minute
		if ( ! wp_next_scheduled( 'digispot_process_seo_queue' ) ) {
			wp_schedule_event( time(), 'every_minute', 'digispot_process_seo_queue' );
		}

		// Queue cleanup: Daily
		if ( ! wp_next_scheduled( 'digispot_cleanup_seo_queue' ) ) {
			wp_schedule_event( time(), 'daily', 'digispot_cleanup_seo_queue' );
		}
	}

	/**
	 * Handle post save event
	 *
	 * @param int     $post_id Post ID
	 * @param WP_Post $post    Post object
	 * @param bool    $update  Whether this is an update
	 */
	public function on_post_save( $post_id, $post, $update ) {
		// Skip autosaves and revisions
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		// Skip trash
		if ( $post->post_status === 'trash' ) {
			return;
		}

		// Skip unsupported post types
		if ( ! in_array( $post->post_type, $this->get_supported_post_types(), true ) ) {
			return;
		}

		// Check if analysis is needed
		if ( $this->needs_analysis( $post_id ) ) {
			$priority = $this->get_priority( $post, $update );
			$this->queue_analysis( $post_id, $priority );

			// Clear transient caches (analysis + rendered-page HTML).
			delete_transient( "digispot_seo_{$post_id}" );
			delete_transient( "digispot_rendered_{$post_id}" );
		}
	}

	/**
	 * Handle meta field updates
	 *
	 * @param int    $meta_id    Meta ID
	 * @param int    $post_id    Post ID
	 * @param string $meta_key   Meta key
	 * @param mixed  $meta_value Meta value
	 */
	public function on_meta_update( $meta_id, $post_id, $meta_key, $meta_value ) {
		// Only track Digispot SEO meta fields
		$seo_meta_fields = array(
			'_digispot_meta_title',
			'_digispot_meta_description',
			'_digispot_canonical_url',
			'_digispot_focus_keyword',
			'_digispot_secondary_keywords',
			'_digispot_schema_markup',
			'_digispot_meta_robots',
			'_digispot_og_title',
			'_digispot_og_description',
			'_digispot_og_image',
			'_digispot_twitter_title',
			'_digispot_twitter_description',
			'_digispot_twitter_image',
		);

		if ( ! in_array( $meta_key, $seo_meta_fields, true ) ) {
			return;
		}

		// Queue re-analysis
		if ( $this->needs_analysis( $post_id ) ) {
			$this->queue_analysis( $post_id, 7 ); // High priority for meta changes
			delete_transient( "digispot_seo_{$post_id}" );
			delete_transient( "digispot_rendered_{$post_id}" );
		}
	}

	/**
	 * Enqueue a post for analysis at an explicit (low) priority, honoring the
	 * needs_analysis change-detection gate. Used by the one-time post-activation
	 * backfill so existing content is queued *behind* any user-driven edits.
	 *
	 * @param int $post_id  Post ID.
	 * @param int $priority 1-10 (default 2 = background backfill).
	 * @return bool True if it was (re)queued.
	 */
	public function enqueue_for_backfill( $post_id, $priority = 2 ) {
		if ( ! $this->needs_analysis( $post_id ) ) {
			return false;
		}
		$this->queue_analysis( $post_id, $priority );
		delete_transient( "digispot_seo_{$post_id}" );
		delete_transient( "digispot_rendered_{$post_id}" );
		return true;
	}

	/**
	 * Check if post needs analysis
	 *
	 * @param int $post_id Post ID
	 * @return bool True if analysis needed
	 */
	private function needs_analysis( $post_id ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_analysis';

		// Get current content hash
		$current_hash = $this->calculate_content_hash( $post_id );

		// Check if analysis exists
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT content_hash, last_analyzed FROM $table WHERE post_id = %d",
				$post_id
			)
		);

		// New post - needs analysis
		if ( ! $existing ) {
			return true;
		}

		// Content changed - needs analysis
		if ( $existing->content_hash !== $current_hash ) {
			return true;
		}

		// Re-analyze if older than 30 days
		$last_analyzed = strtotime( $existing->last_analyzed );
		if ( time() - $last_analyzed > ( 30 * DAY_IN_SECONDS ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Calculate content hash for change detection
	 *
	 * @param int $post_id Post ID
	 * @return string MD5 hash
	 */
	private function calculate_content_hash( $post_id ) {
		$post = get_post( $post_id );

		if ( ! $post ) {
			return '';
		}

		// Collect all data that affects SEO analysis
		$data = array(
			'content'           => $post->post_content,
			'title'             => $post->post_title,
			'excerpt'           => $post->post_excerpt,
			'meta_title'        => get_post_meta( $post_id, '_digispot_meta_title', true ),
			'meta_description'  => get_post_meta( $post_id, '_digispot_meta_description', true ),
			'canonical_url'     => get_post_meta( $post_id, '_digispot_canonical_url', true ),
			'focus_keyword'     => get_post_meta( $post_id, '_digispot_focus_keyword', true ),
			'secondary_keywords' => get_post_meta( $post_id, '_digispot_secondary_keywords', true ),
			'schema_markup'     => get_post_meta( $post_id, '_digispot_schema_markup', true ),
			'meta_robots'       => get_post_meta( $post_id, '_digispot_meta_robots', true ),
			'og_title'          => get_post_meta( $post_id, '_digispot_og_title', true ),
			'og_description'    => get_post_meta( $post_id, '_digispot_og_description', true ),
			'og_image'          => get_post_meta( $post_id, '_digispot_og_image', true ),
			'twitter_title'     => get_post_meta( $post_id, '_digispot_twitter_title', true ),
			'twitter_description' => get_post_meta( $post_id, '_digispot_twitter_description', true ),
			'twitter_image'     => get_post_meta( $post_id, '_digispot_twitter_image', true ),
		);

		return md5( serialize( $data ) );
	}

	/**
	 * Determine priority for queue
	 *
	 * @param WP_Post $post   Post object
	 * @param bool    $update Whether this is an update
	 * @return int Priority (1-10, 10 = highest)
	 */
	private function get_priority( $post, $update ) {
		// New posts get highest priority
		if ( ! $update ) {
			return 10;
		}

		// Published posts get high priority
		if ( $post->post_status === 'publish' ) {
			return 8;
		}

		// Scheduled posts get medium-high priority
		if ( $post->post_status === 'future' ) {
			return 6;
		}

		// Drafts get medium priority
		if ( $post->post_status === 'draft' ) {
			return 5;
		}

		// Everything else gets low priority
		return 3;
	}

	/**
	 * Add post to analysis queue
	 *
	 * @param int $post_id  Post ID
	 * @param int $priority Priority (1-10)
	 */
	public function queue_analysis( $post_id, $priority = 5 ) {
		global $wpdb;

		$table     = $wpdb->prefix . 'digispot_seo_queue';
		$post      = get_post( $post_id );
		$post_type = $post ? $post->post_type : 'post';

		// The queue has a UNIQUE key on post_id, so each post has at most one
		// row that carries its latest queue state. Look it up regardless of
		// status — completed/failed rows must be recycled back to pending,
		// otherwise re-audits are blocked until the 24h cleanup removes them.
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, status FROM $table WHERE post_id = %d",
				$post_id
			)
		);

		if ( $existing && in_array( $existing->status, array( 'pending', 'processing' ), true ) ) {
			// Already queued - just bump priority
			$wpdb->update(
				$table,
				array(
					'priority'   => $priority,
					'updated_at' => current_time( 'mysql' ),
				),
				array( 'id' => $existing->id ),
				array( '%d', '%s' ),
				array( '%d' )
			);
		} elseif ( $existing ) {
			// Completed/failed row - reset it to pending for re-analysis
			$wpdb->update(
				$table,
				array(
					'post_type'     => $post_type,
					'priority'      => $priority,
					'status'        => 'pending',
					'attempts'      => 0,
					'locked_at'     => null,
					'locked_by'     => null,
					'started_at'    => null,
					'completed_at'  => null,
					'error_message' => null,
					'updated_at'    => current_time( 'mysql' ),
				),
				array( 'id' => $existing->id ),
				array( '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' ),
				array( '%d' )
			);
		} else {
			// Insert new queue item
			$wpdb->insert(
				$table,
				array(
					'post_id'   => $post_id,
					'post_type' => $post_type,
					'priority'  => $priority,
					'status'    => 'pending',
					'attempts'  => 0,
				),
				array( '%d', '%s', '%d', '%s', '%d' )
			);
		}
	}

	/**
	 * Process queue (called by WP-Cron)
	 */
	public function process_queue() {
		global $wpdb;

		$table      = $wpdb->prefix . 'digispot_seo_queue';
		$batch_size = 10; // Process 10 items per cron run
		// Unique per-run owner id so overlapping cron runs can't be confused.
		$lock_id    = 'cron_' . wp_generate_password( 12, false, false );
		// locked_at is written with current_time('mysql') (WP-local clock), so
		// the stale-lock threshold must be computed on the SAME clock. The old
		// gmdate()/strtotime() threshold was UTC, so on any non-UTC site lock
		// expiry was off by the full timezone offset.
		$now         = current_time( 'mysql' );
		$stale_locks = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 5 * MINUTE_IN_SECONDS );

		// Candidates: pending items, plus 'processing' items whose lock went
		// stale (worker crashed / timed out mid-run). Without the stalled
		// clause a hard crash (OOM, max_execution_time, killed process) left
		// rows stuck in 'processing' until the daily cleanup — up to 24h.
		$items = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM $table
				WHERE (status = 'pending'
					OR (status = 'processing' AND locked_at < %s))
				ORDER BY priority DESC, created_at ASC
				LIMIT %d",
				$stale_locks,
				$batch_size
			)
		);

		if ( ! $items ) {
			return;
		}

		foreach ( $items as $item ) {
			$was_stalled = ( 'processing' === $item->status );

			// A stalled row that already burned its attempts crash-looped the
			// worker; retrying it every tick would loop forever. Fail it.
			if ( $was_stalled && (int) $item->attempts >= (int) $item->max_attempts ) {
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE $table
						SET status = 'failed', error_message = %s, completed_at = %s
						WHERE id = %d AND status = 'processing' AND locked_at < %s",
						'Worker crashed or timed out repeatedly',
						$now,
						$item->id,
						$stale_locks
					)
				);
				continue;
			}

			// Atomically CLAIM the row: flip it to processing only if it is
			// still pending, or still stalled. Under overlapping cron runs the
			// loser's UPDATE affects 0 rows, so each item is processed exactly
			// once (the old SELECT-then-UPDATE pattern raced and
			// double-processed posts). Reclaiming a stalled row counts as an
			// attempt so a crash-looping post is bounded by max_attempts; the
			// attempts assignment must precede the status assignment because
			// MySQL evaluates SET left to right.
			$claimed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE $table
					SET attempts = IF(status = 'processing', attempts + 1, attempts),
						status = 'processing', locked_at = %s, locked_by = %s, started_at = %s
					WHERE id = %d
					AND (status = 'pending' OR (status = 'processing' AND locked_at < %s))",
					$now,
					$lock_id,
					$now,
					$item->id,
					$stale_locks
				)
			);

			if ( 1 !== (int) $claimed ) {
				// Another run already claimed this item — skip it.
				continue;
			}

			// We own it; reflect the claimed state on the in-memory object.
			$item->status    = 'processing';
			$item->locked_by = $lock_id;
			if ( $was_stalled ) {
				$item->attempts = (int) $item->attempts + 1;
			}

			$this->process_item( $item );
		}
	}

	/**
	 * Process single queue item
	 *
	 * @param object $item Queue item
	 */
	private function process_item( $item ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_queue';

		// A post can be deleted or trashed after it was queued (e.g. a transient
		// draft that gets removed, or a post trashed before the worker runs).
		// There is nothing to analyze and retrying will never succeed, so drop
		// the row cleanly instead of burning 3 attempts and marking it "failed".
		// Note: drafts/scheduled posts are intentionally analyzable (see
		// get_priority()), so only skip non-existent or trashed posts.
		$post = get_post( $item->post_id );
		if ( ! $post || 'trash' === $post->post_status ) {
			$wpdb->delete( $table, array( 'id' => $item->id ), array( '%d' ) );
			return;
		}

		try {
			// Run SEO analysis
			$analyzer = new Digispot_SEO_Analyzer();
			$result   = $analyzer->analyze_post( $item->post_id );

			if ( $result ) {
				// Mark as completed
				$wpdb->update(
					$table,
					array(
						'status'       => 'completed',
						'completed_at' => current_time( 'mysql' ),
					),
					array( 'id' => $item->id ),
					array( '%s', '%s' ),
					array( '%d' )
				);
			} else {
				throw new Exception( 'Analysis returned false' );
			}
		} catch ( \Throwable $e ) {
			// Catch Throwable so a fatal Error inside analysis marks this one
			// item failed (with retry) instead of aborting the entire cron tick
			// and leaving the rest of the batch unprocessed.
			// Increment attempts
			$attempts = $item->attempts + 1;

			if ( $attempts >= $item->max_attempts ) {
				// Max attempts reached - mark as failed
				$wpdb->update(
					$table,
					array(
						'status'        => 'failed',
						'attempts'      => $attempts,
						'error_message' => $e->getMessage(),
						'completed_at'  => current_time( 'mysql' ),
					),
					array( 'id' => $item->id ),
					array( '%s', '%d', '%s', '%s' ),
					array( '%d' )
				);
			} else {
				// Retry later
				$wpdb->update(
					$table,
					array(
						'status'        => 'pending',
						'attempts'      => $attempts,
						'error_message' => $e->getMessage(),
						'locked_at'     => null,
						'locked_by'     => null,
					),
					array( 'id' => $item->id ),
					array( '%s', '%d', '%s', '%s', '%s' ),
					array( '%d' )
				);
			}
		}
	}

	/**
	 * Clean up old queue entries
	 */
	public function cleanup_queue() {
		$installer = new Digispot_SEO_Database_Installer();
		$installer->cleanup_queue();
	}

	/**
	 * Get supported post types
	 *
	 * @return array Supported post types
	 */
	private function get_supported_post_types() {
		$post_types = apply_filters(
			'digispot_seo_supported_post_types',
			array( 'post', 'page' )
		);

		return $post_types;
	}

	/**
	 * Process a small batch of queued items synchronously and return results.
	 *
	 * Designed to be called from a REST endpoint so the admin browser drives
	 * queue processing directly, bypassing the WP-Cron loopback that fails on
	 * single-threaded localhost dev servers. Uses the same atomic-claim SQL as
	 * process_queue(), so concurrent WP-Cron runs are safe — each row is
	 * processed exactly once.
	 *
	 * @param int $batch_size Number of items to process (default 3).
	 * @return array { processed: [...], stats: {...}, recent_completed: [...] }
	 */
	public function process_batch_sync( $batch_size = 3 ) {
		global $wpdb;

		$table   = $wpdb->prefix . 'digispot_seo_queue';
		$lock_id = 'rest_' . wp_generate_password( 12, false, false );
		$now     = current_time( 'mysql' );
		$stale   = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 5 * MINUTE_IN_SECONDS );

		$items = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM $table
				WHERE (status = 'pending'
					OR (status = 'processing' AND locked_at < %s))
				ORDER BY priority DESC, created_at ASC
				LIMIT %d",
				$stale,
				$batch_size
			)
		);

		$processed = array();

		if ( $items ) {
			foreach ( $items as $item ) {
				$was_stalled = ( 'processing' === $item->status );

				// Fail crash-looped items.
				if ( $was_stalled && (int) $item->attempts >= (int) $item->max_attempts ) {
					$wpdb->query(
						$wpdb->prepare(
							"UPDATE $table
							SET status = 'failed', error_message = %s, completed_at = %s
							WHERE id = %d AND status = 'processing' AND locked_at < %s",
							'Worker crashed or timed out repeatedly',
							$now,
							$item->id,
							$stale
						)
					);
					$post = get_post( $item->post_id );
					$processed[] = array(
						'post_id'    => (int) $item->post_id,
						'post_title' => $post ? $post->post_title : '(deleted)',
						'score'      => 0,
						'success'    => false,
					);
					continue;
				}

				// Atomically claim.
				$claimed = $wpdb->query(
					$wpdb->prepare(
						"UPDATE $table
						SET attempts = IF(status = 'processing', attempts + 1, attempts),
							status = 'processing', locked_at = %s, locked_by = %s, started_at = %s
						WHERE id = %d
						AND (status = 'pending' OR (status = 'processing' AND locked_at < %s))",
						$now,
						$lock_id,
						$now,
						$item->id,
						$stale
					)
				);

				if ( 1 !== (int) $claimed ) {
					continue;
				}

				$item->status    = 'processing';
				$item->locked_by = $lock_id;
				if ( $was_stalled ) {
					$item->attempts = (int) $item->attempts + 1;
				}

				// Process and collect result.
				$result = $this->process_item_with_result( $item );
				$processed[] = $result;
			}
		}

		return array(
			'processed'        => $processed,
			'stats'            => $this->get_queue_stats(),
			'recent_completed' => $this->get_recent_completed(),
		);
	}

	/**
	 * Process a single queue item and return a result array.
	 *
	 * Similar to process_item() but returns structured data instead of void,
	 * so process_batch_sync() can relay per-page results to the frontend.
	 *
	 * @param object $item Queue item row.
	 * @return array { post_id, post_title, score, success }
	 */
	private function process_item_with_result( $item ) {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_queue';
		$post  = get_post( $item->post_id );

		if ( ! $post || 'trash' === $post->post_status ) {
			$wpdb->delete( $table, array( 'id' => $item->id ), array( '%d' ) );
			return array(
				'post_id'    => (int) $item->post_id,
				'post_title' => $post ? $post->post_title : '(deleted)',
				'score'      => 0,
				'success'    => false,
			);
		}

		try {
			$analyzer = new Digispot_SEO_Analyzer();
			$result   = $analyzer->analyze_post( $item->post_id );

			if ( $result ) {
				$wpdb->update(
					$table,
					array(
						'status'       => 'completed',
						'completed_at' => current_time( 'mysql' ),
					),
					array( 'id' => $item->id ),
					array( '%s', '%s' ),
					array( '%d' )
				);

				// Fetch the saved score.
				$analysis_table = $wpdb->prefix . 'digispot_seo_analysis';
				$score = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT overall_score FROM $analysis_table WHERE post_id = %d",
						$item->post_id
					)
				);

				return array(
					'post_id'    => (int) $item->post_id,
					'post_title' => $post->post_title,
					'score'      => $score,
					'success'    => true,
				);
			} else {
				throw new \Exception( 'Analysis returned false' );
			}
		} catch ( \Throwable $e ) {
			$attempts = $item->attempts + 1;

			if ( $attempts >= $item->max_attempts ) {
				$wpdb->update(
					$table,
					array(
						'status'        => 'failed',
						'attempts'      => $attempts,
						'error_message' => $e->getMessage(),
						'completed_at'  => current_time( 'mysql' ),
					),
					array( 'id' => $item->id ),
					array( '%s', '%d', '%s', '%s' ),
					array( '%d' )
				);
			} else {
				$wpdb->update(
					$table,
					array(
						'status'        => 'pending',
						'attempts'      => $attempts,
						'error_message' => $e->getMessage(),
						'locked_at'     => null,
						'locked_by'     => null,
					),
					array( 'id' => $item->id ),
					array( '%s', '%d', '%s', '%s', '%s' ),
					array( '%d' )
				);
			}

			return array(
				'post_id'    => (int) $item->post_id,
				'post_title' => $post->post_title,
				'score'      => 0,
				'success'    => false,
			);
		}
	}

	/**
	 * Get recently completed pages from the queue for the live-progress UI.
	 *
	 * @param int $limit Max number of results (default 50).
	 * @return array Array of { post_id, post_title, score }.
	 */
	public function get_recent_completed( $limit = 50 ) {
		global $wpdb;

		$queue_table    = $wpdb->prefix . 'digispot_seo_queue';
		$analysis_table = $wpdb->prefix . 'digispot_seo_analysis';

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT q.post_id, p.post_title, COALESCE(a.overall_score, 0) AS score
				FROM $queue_table q
				INNER JOIN {$wpdb->posts} p ON p.ID = q.post_id
				LEFT JOIN $analysis_table a ON a.post_id = q.post_id
				WHERE q.status = 'completed'
				ORDER BY q.completed_at DESC
				LIMIT %d",
				$limit
			),
			ARRAY_A
		);

		if ( ! $rows ) {
			return array();
		}

		return array_map( function ( $row ) {
			return array(
				'post_id'    => (int) $row['post_id'],
				'post_title' => $row['post_title'],
				'score'      => (int) $row['score'],
			);
		}, $rows );
	}

	/**
	 * Get queue stats
	 *
	 * @return array Queue statistics
	 */
	public function get_queue_stats() {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_queue';

		$stats = array(
			'pending'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE status = 'pending'" ),
			'processing' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE status = 'processing'" ),
			'completed'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE status = 'completed'" ),
			'failed'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE status = 'failed'" ),
		);

		$stats['total'] = $stats['pending'] + $stats['processing'] + $stats['completed'] + $stats['failed'];

		return $stats;
	}

	/**
	 * Handle manual queue analysis trigger via action hook
	 *
	 * @param int $post_id Post ID
	 */
	public function queue_analysis_from_hook( $post_id ) {
		$post_id = intval( $post_id );
		if ( $post_id > 0 ) {
			// Trigger with high priority (8) as it is a manual request
			$this->queue_analysis( $post_id, 8 );
			delete_transient( "digispot_seo_{$post_id}" );
			delete_transient( "digispot_rendered_{$post_id}" );
		}
	}

	/**
	 * Handle AJAX queue analysis trigger
	 */
	public function ajax_queue_analysis() {
		check_ajax_referer( 'digispot_seo_metabox', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? intval( $_POST['post_id'] ) : 0;
		if ( $post_id <= 0 ) {
			wp_send_json_error( array( 'message' => 'Invalid post ID' ) );
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ) );
		}

		$this->queue_analysis_from_hook( $post_id );
		wp_send_json_success( array( 'message' => 'Post queued for analysis' ) );
	}
}
