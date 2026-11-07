<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-page-fetcher.php';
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

	/** Bump when checks or scoring change, so every page is re-scored once. */
	const ENGINE_VERSION = '1.0.1';

	/** Queue worker hook: a 15-minute sweep plus a one-off run whenever pages are queued. */
	const QUEUE_HOOK = 'digispot_process_seo_queue';

	/** 900-second schedule; the broken-link scanner registers the same name and interval. */
	const SWEEP_SCHEDULE = 'digispot_quarter_hour';

	/** Args that mark the one-off run, so it never collides with the args-less sweep. */
	const KICK_ARGS = array( 'kick' );

	/**
	 * Initialize the async handler
	 */
	public function __construct() {
		// Hook into post save
		add_action( 'save_post', array( $this, 'on_post_save' ), 20, 3 );

		// Hook into meta field updates
		add_action( 'updated_post_meta', array( $this, 'on_meta_update' ), 10, 4 );

		// Register queue processor
		add_action( self::QUEUE_HOOK, array( $this, 'process_queue' ) );
		if ( ! has_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ) ) {
			add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- 15 minutes.
		}

		// Register manual queue triggers
		add_action( 'digispot_queue_analysis', array( $this, 'queue_analysis_from_hook' ), 10, 1 );
		add_action( 'wp_ajax_digispot_queue_analysis', array( $this, 'ajax_queue_analysis' ) );

		// Register cleanup task
		add_action( 'digispot_cleanup_seo_queue', array( $this, 'cleanup_queue' ) );

		// Site health: a single-event kick (from trigger_site_audit()) and
		// the daily recurring check. Both just call Digispot_Site_Auditor::run() —
		// no dependency on Digispot_SEO_Run_Manager::complete_run() (R8).
		add_action( 'digispot_site_audit_run', array( $this, 'run_site_audit' ) );
		add_action( 'digispot_site_audit_daily', array( $this, 'run_daily_site_audit' ) );

		// Schedule cron events if not already scheduled
		$this->schedule_cron_events();

		if ( is_admin() && ! has_action( 'admin_init', array( __CLASS__, 'purge_leftover_renders' ) ) ) {
			// 0 args: admin_init passes '' and the batch size must keep its default.
			add_action( 'admin_init', array( __CLASS__, 'purge_leftover_renders' ), 20, 0 );
		}
	}

	/**
	 * Up to 1.0.2 every audited page left its rendered HTML (and the fetch
	 * timing) in wp_options as a transient. Remove those rows in batches on
	 * admin loads until none are left, then stop checking.
	 *
	 * @param int $batch Rows per prefix per call.
	 * @return int Rows deleted.
	 */
	public static function purge_leftover_renders( $batch = 1000 ) {
		if ( get_option( 'digispot_render_rows_purged' ) ) {
			return 0;
		}
		global $wpdb;
		$batch   = max( 1, (int) $batch );
		$deleted = 0;
		$more    = false;
		foreach ( array( '_transient_digispot_rendered_', '_transient_timeout_digispot_rendered_', '_transient_digispot_fetch_meta_', '_transient_timeout_digispot_fetch_meta_' ) as $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$n = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT %d", $wpdb->esc_like( $prefix ) . '%', $batch ) );
			if ( false === $n ) {
				return $deleted; // Try again on the next admin load.
			}
			$deleted += (int) $n;
			$more     = $more || (int) $n >= $batch;
		}
		if ( ! $more ) {
			update_option( 'digispot_render_rows_purged', 1, true );
		}
		return $deleted;
	}

	/**
	 * Schedule WP-Cron events
	 */
	private function schedule_cron_events() {
		// Queue processor: a 15-minute sweep. Queuing a page schedules a
		// one-off run right away (kick_queue()), so an empty queue no longer
		// wakes WP-Cron every minute. Replaces 1.0.2's every-minute event
		// in place on update (activation never runs on a WordPress.org update).
		if ( self::SWEEP_SCHEDULE !== wp_get_schedule( self::QUEUE_HOOK ) ) {
			wp_clear_scheduled_hook( self::QUEUE_HOOK );
			wp_schedule_event( time() + 15 * MINUTE_IN_SECONDS, self::SWEEP_SCHEDULE, self::QUEUE_HOOK );
		}

		// Queue cleanup: Daily
		if ( ! wp_next_scheduled( 'digispot_cleanup_seo_queue' ) ) {
			wp_schedule_event( time(), 'daily', 'digispot_cleanup_seo_queue' );
		}

		// Site health: Daily
		if ( ! wp_next_scheduled( 'digispot_site_audit_daily' ) ) {
			wp_schedule_event( time(), 'daily', 'digispot_site_audit_daily' );
		}
	}

	/**
	 * @param array $schedules Cron schedules.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		if ( ! isset( $schedules[ self::SWEEP_SCHEDULE ] ) ) {
			$schedules[ self::SWEEP_SCHEDULE ] = array(
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display'  => did_action( 'after_setup_theme' ) ? __( 'Every 15 minutes', 'digispot-ai' ) : 'Every 15 minutes',
			);
		}
		return $schedules;
	}

	/**
	 * Run the queue worker soon. One pending one-off run at a time.
	 *
	 * @param int $delay Seconds from now.
	 */
	public static function kick_queue( $delay = 0 ) {
		if ( ! wp_next_scheduled( self::QUEUE_HOOK, self::KICK_ARGS ) ) {
			wp_schedule_single_event( time() + max( 0, (int) $delay ), self::QUEUE_HOOK, self::KICK_ARGS );
		}
	}

	/**
	 * digispot_site_audit_run handler — the single-event kick fired by
	 * trigger_site_audit() so a manual "Run audit" also refreshes Site health.
	 */
	public function run_site_audit( $trigger = 'site_audit' ) {
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-site-auditor.php';
		( new Digispot_Site_Auditor() )->run( is_string( $trigger ) ? $trigger : 'site_audit' );
	}

	/**
	 * digispot_site_audit_daily handler.
	 */
	public function run_daily_site_audit() {
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-site-auditor.php';
		( new Digispot_Site_Auditor() )->run( 'daily' );
		$this->queue_stale( 100 );
	}

	/**
	 * Re-check pages whose last audit is older than 30 days, oldest first, a
	 * batch per day, so an untouched page still gets fresh scores.
	 *
	 * @param int $limit Pages per run.
	 * @return int Pages queued.
	 */
	public function queue_stale( $limit = 100 ) {
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_seo_analysis';
		$types = $this->get_supported_post_types();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT a.post_id FROM {$table} a INNER JOIN {$wpdb->posts} p ON p.ID = a.post_id WHERE p.post_status = 'publish' AND p.post_type IN ({$in}) AND a.last_analyzed < %s ORDER BY a.last_analyzed ASC LIMIT %d", array_merge( $types, array( gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ), (int) $limit ) ) ) );
		foreach ( (array) $ids as $id ) {
			$this->queue_analysis( (int) $id, 1 );
		}
		return count( (array) $ids );
	}

	/**
	 * Ask the background backfill to re-check every published page whose
	 * fingerprint changed (engine upgrade, audit packs switched). Runs in
	 * chunks on the next admin page loads.
	 */
	public static function request_backfill() {
		update_option( 'digispot_initial_audit_pending', true, false );
		delete_option( 'digispot_initial_audit_cursor' );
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
			Digispot_Page_Fetcher::cache_forget( (int) $post_id );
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
			Digispot_Page_Fetcher::cache_forget( (int) $post_id );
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
		Digispot_Page_Fetcher::cache_forget( (int) $post_id );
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
		$current_hash = self::calculate_content_hash( $post_id );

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
	public static function calculate_content_hash( $post_id ) {
		$post = get_post( $post_id );

		if ( ! $post ) {
			return '';
		}

		// Collect all data that affects SEO analysis. The engine version and
		// the audit-pack switches are part of it, so a plugin update or a pack
		// change re-scores pages that didn't change themselves.
		$packs = get_option( 'digispot_audit_packs', array() );
		$data  = array(
			'engine'            => self::ENGINE_VERSION,
			'packs'             => is_array( $packs ) ? $packs : array(),
			'schema_fields'     => get_post_meta( $post_id, '_digispot_schema_fields', true ),
			'local_location'    => get_post_meta( $post_id, '_digispot_local_location', true ),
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

		// Drafts, pending and private posts: still an edit, so it stays above
		// bulk work (1-5) and survives "Stop audit" (CANCEL_MAX_PRIORITY).
		return 6;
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
			// Already queued - only ever raise the priority, so a background
			// request (backfill, stale re-check) never demotes an edit's re-check.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table.
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET priority = GREATEST(priority, %d), updated_at = %s WHERE id = %d", (int) $priority, current_time( 'mysql' ), (int) $existing->id ) );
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
		self::kick_queue();
	}

	/**
	 * Queue every published page of the audited post types in one statement
	 * ("Run site audit"). Nothing is loaded into PHP, so memory stays flat on
	 * sites with tens of thousands of pages. Rows already pending or
	 * processing keep their state (priority bumped); finished rows go back to
	 * pending, as queue_analysis() does one at a time.
	 *
	 * @param int $priority Queue priority.
	 * @return int Pages in the queue for this run.
	 */
	public static function queue_all_published( $priority = 5 ) {
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_seo_queue';
		$types = array_values( array_filter( array_map( 'sanitize_key', self::audited_post_types() ) ) );
		if ( ! $types ) {
			return 0;
		}
		$in  = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$now = current_time( 'mysql' );
		// Assignments run left to right and see earlier ones, so `status` is set last.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (post_id, post_type, priority, status, attempts, created_at, updated_at)
				SELECT ID, post_type, %d, 'pending', 0, %s, %s FROM {$wpdb->posts}
				WHERE post_status = 'publish' AND post_type IN ({$in})
				ON DUPLICATE KEY UPDATE
					priority      = IF(status IN ('pending','processing'), GREATEST(priority, VALUES(priority)), VALUES(priority)),
					post_type     = VALUES(post_type),
					updated_at    = VALUES(updated_at),
					attempts      = IF(status IN ('pending','processing'), attempts, 0),
					locked_at     = IF(status IN ('pending','processing'), locked_at, NULL),
					locked_by     = IF(status IN ('pending','processing'), locked_by, NULL),
					started_at    = IF(status IN ('pending','processing'), started_at, NULL),
					completed_at  = IF(status IN ('pending','processing'), completed_at, NULL),
					error_message = IF(status IN ('pending','processing'), error_message, NULL),
					status        = IF(status IN ('pending','processing'), status, 'pending')",
				array_merge( array( (int) $priority, $now, $now ), $types )
			)
		);
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in})", $types ) );
		// Cached renders and results must not be reused by this run.
		if ( wp_using_ext_object_cache() ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$table} WHERE status = 'pending' AND updated_at = %s", $now ) );
			foreach ( $ids as $id ) {
				delete_transient( 'digispot_seo_' . (int) $id );
				Digispot_Page_Fetcher::cache_forget( (int) $id );
			}
		} else {
			// Prefix LIKE uses the option_name index; REGEXP scanned every option row.
			foreach ( array( 'digispot_seo_', 'digispot_rendered_' ) as $prefix ) {
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
						$wpdb->esc_like( '_transient_' . $prefix ) . '%',
						$wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%'
					)
				);
			}
		}
		// phpcs:enable
		if ( $count > 0 ) {
			self::kick_queue();
		}
		return $count;
	}

	/**
	 * Process queue (called by WP-Cron)
	 */
	public function process_queue( $trigger = '' ) {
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

			// Queue renders stay in memory and go once the item is analysed.
			Digispot_Page_Fetcher::bulk( true );
			try {
				$this->process_item( $item );
			} finally {
				Digispot_Page_Fetcher::bulk( false );
				Digispot_Page_Fetcher::cache_forget( (int) $item->post_id );
			}
		}

		// More waiting: run again shortly instead of waiting for the sweep.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table.
		if ( $wpdb->get_var( "SELECT 1 FROM {$table} WHERE status = 'pending' LIMIT 1" ) ) {
			self::kick_queue( MINUTE_IN_SECONDS );
		}
	}


	/**
	 * Finish or drop a queue row only while this worker still owns it.
	 *
	 * A second worker may reclaim the row after the 5-minute stale lock
	 * (claim SQL is unchanged). Completion, failure, retry, and trash
	 * updates must match locked_by and status=processing so the first
	 * worker cannot overwrite the new owner.
	 *
	 * @param object $item   Queue row; locked_by is the worker id.
	 * @param array  $data   Columns to set.
	 * @param array  $format Formats for $data.
	 * @return int|false Rows updated, or 0 when this worker no longer owns the row.
	 */
	public static function update_owned_queue_row( $item, array $data, array $format ) {
		global $wpdb;
		if ( empty( $item->locked_by ) || empty( $item->id ) ) {
			return 0;
		}
		return $wpdb->update(
			$wpdb->prefix . 'digispot_seo_queue',
			$data,
			array(
				'id'        => $item->id,
				'locked_by' => $item->locked_by,
				'status'    => 'processing',
			),
			$format,
			array( '%d', '%s', '%s' )
		);
	}

	/**
	 * Delete a trashed or missing post's queue row only if this worker owns it.
	 *
	 * @param object $item Queue row.
	 * @return int|false
	 */
	public static function delete_owned_queue_row( $item ) {
		global $wpdb;
		if ( empty( $item->locked_by ) || empty( $item->id ) ) {
			return 0;
		}
		return $wpdb->delete(
			$wpdb->prefix . 'digispot_seo_queue',
			array(
				'id'        => $item->id,
				'locked_by' => $item->locked_by,
				'status'    => 'processing',
			),
			array( '%d', '%s', '%s' )
		);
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
			self::delete_owned_queue_row( $item );
			return;
		}

		try {
			// Run SEO analysis
			$analyzer = new Digispot_SEO_Analyzer();
			$result   = $analyzer->analyze_post( $item->post_id );

			if ( $result ) {
				// Mark as completed
				self::update_owned_queue_row(
					$item,
					array(
						'status'       => 'completed',
						'completed_at' => current_time( 'mysql' ),
					),
					array( '%s', '%s' )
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
				self::update_owned_queue_row(
					$item,
					array(
						'status'        => 'failed',
						'attempts'      => $attempts,
						'error_message' => $e->getMessage(),
						'completed_at'  => current_time( 'mysql' ),
					),
					array( '%s', '%d', '%s', '%s' )
				);
			} else {
				// Retry later
				self::update_owned_queue_row(
					$item,
					array(
						'status'        => 'pending',
						'attempts'      => $attempts,
						'error_message' => $e->getMessage(),
						'locked_at'     => null,
						'locked_by'     => null,
					),
					array( '%s', '%d', '%s', '%s', '%s' )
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
	public function get_supported_post_types() {
		return self::audited_post_types();
	}

	/**
	 * Post types the audit scores: posts, pages, and WooCommerce products
	 * when the store is active (so product checks such as the merchant
	 * listing run).
	 *
	 * @return string[]
	 */
	public static function audited_post_types() {
		$types = array( 'post', 'page' );
		if ( post_type_exists( 'product' ) && class_exists( 'WooCommerce' ) ) {
			$types[] = 'product';
		}
		return (array) apply_filters( 'digispot_seo_supported_post_types', $types );
	}

	/**
	 * Admin load: after an engine upgrade, re-score every page once (the
	 * background backfill queues those whose fingerprint changed).
	 */
	public static function maybe_backfill_after_upgrade() {
		if ( get_option( 'digispot_audit_engine' ) === self::ENGINE_VERSION ) {
			return;
		}
		update_option( 'digispot_audit_engine', self::ENGINE_VERSION, false );
		self::request_backfill();
		// Pack scores and content facts of deleted posts were never removed
		// before 1.0.1: sweep them once.
		global $wpdb;
		foreach ( array( 'digispot_seo_pack_scores', 'digispot_content_facts' ) as $t ) {
			$table = $wpdb->prefix . $t;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table.
				$wpdb->query( "DELETE t FROM {$table} t LEFT JOIN {$wpdb->posts} p ON p.ID = t.post_id WHERE p.ID IS NULL" );
			}
		}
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
				Digispot_Page_Fetcher::bulk( true );
				try {
					$result = $this->process_item_with_result( $item );
				} finally {
					Digispot_Page_Fetcher::bulk( false );
					Digispot_Page_Fetcher::cache_forget( (int) $item->post_id );
				}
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
			self::delete_owned_queue_row( $item );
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
				self::update_owned_queue_row(
					$item,
					array(
						'status'       => 'completed',
						'completed_at' => current_time( 'mysql' ),
					),
					array( '%s', '%s' )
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
				self::update_owned_queue_row(
					$item,
					array(
						'status'        => 'failed',
						'attempts'      => $attempts,
						'error_message' => $e->getMessage(),
						'completed_at'  => current_time( 'mysql' ),
					),
					array( '%s', '%d', '%s', '%s' )
				);
			} else {
				self::update_owned_queue_row(
					$item,
					array(
						'status'        => 'pending',
						'attempts'      => $attempts,
						'error_message' => $e->getMessage(),
						'locked_at'     => null,
						'locked_by'     => null,
					),
					array( '%s', '%d', '%s', '%s', '%s' )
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
	 * Highest queue priority a "Stop audit" drops. Site audit 5, PageSpeed 4,
	 * backfill 2, stale re-check 1; edits and manual re-audits are 6-10.
	 */
	const CANCEL_MAX_PRIORITY = 5;

	/**
	 * Stop a running audit ("Stop audit"): drop the bulk work still waiting
	 * (site audit, backfill, stale and PageSpeed re-checks) and stop the
	 * background backfill from queueing more. Re-checks asked for by an edit
	 * or a manual re-audit stay queued. Pages being audited right now finish;
	 * finished pages keep their new results and the rest keep their previous
	 * ones, so no audit data is lost. Running the audit again re-queues
	 * everything.
	 *
	 * @return int Pages removed from the queue.
	 */
	public function cancel_pending() {
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_seo_queue';
		delete_option( 'digispot_initial_audit_pending' );
		delete_option( 'digispot_initial_audit_cursor' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table.
		$removed = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status = 'pending' AND priority <= %d", self::CANCEL_MAX_PRIORITY ) );
		return false === $removed ? 0 : (int) $removed;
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
			Digispot_Page_Fetcher::cache_forget( (int) $post_id );
		}
	}

	/**
	 * Handle AJAX queue analysis trigger
	 */
	public function ajax_queue_analysis() {
		check_ajax_referer( 'digispot_seo_metabox', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? intval( $_POST['post_id'] ) : 0;
		if ( $post_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid post ID', 'digispot-ai' ) ) );
		}

		if ( ! Digispot_Role_Manager::can_edit_post_seo( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized', 'digispot-ai' ) ) );
		}

		$this->queue_analysis_from_hook( $post_id );
		wp_send_json_success( array( 'message' => __( 'Post queued for analysis', 'digispot-ai' ) ) );
	}
}
