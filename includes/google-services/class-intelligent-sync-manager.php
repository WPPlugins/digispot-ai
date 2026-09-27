<?php
/**
 * Intelligent Sync Manager
 *
 * Handles large site syncs with:
 * - Chunked batch processing (100 URLs at a time)
 * - Rate limit pause/resume (15min wait, then continue)
 * - Progress checkpoints (resume from where it left off)
 * - Mutex locking (prevent concurrent syncs)
 * - Real-time progress tracking
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services
 */

if (!defined('ABSPATH')) {
    exit;
}

// Load database helper for secure queries
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-database-helper.php';

class Digispot_Intelligent_Sync_Manager {

    const BATCH_SIZE = 100; // Process 100 URLs per batch
    const RATE_LIMIT_WAIT = 900; // 15 minutes in seconds
    const LOCK_TIMEOUT = 300; // 5 minutes max lock time (reduced from 1 hour to prevent stuck locks)

    private $sync_service;
    private $jobs_table;
    private $metrics_table;

    public function __construct($sync_service) {
        global $wpdb;
        $this->sync_service = $sync_service;
        $this->jobs_table = $wpdb->prefix . 'digispot_sync_jobs';
        $this->metrics_table = $wpdb->prefix . 'digispot_page_metrics';
    }

    /**
     * Start or resume a sync job
     *
     * @param string $service gsc|ga4|gbp
     * @param string $window today|7d|30d
     * @return array|WP_Error
     */
    public function start_sync($service, $window = '7d') {
        // Check for existing running job (mutex)
        $existing_job = $this->get_running_job($service);

        if ($existing_job) {
            // Check if job is stale (stuck)
            $started = strtotime($existing_job['started_at']);
            $elapsed = time() - $started;

            if ($elapsed > self::LOCK_TIMEOUT) {
                Digispot_Logger::error( "Digispot: Stale sync job detected (ID: {$existing_job['id']}), running for " . round($elapsed/60) . " minutes. Marking as failed." );
                $this->fail_job($existing_job['id'], 'Job timeout - exceeded ' . (self::LOCK_TIMEOUT/60) . ' minutes');
                // Now allow the new sync to proceed by falling through
            } else {
                $remaining = ceil((self::LOCK_TIMEOUT - $elapsed) / 60);
                return new WP_Error(
                    'sync_in_progress',
                    "Sync started {$remaining}m ago is still running. It will auto-timeout in {$remaining}m if stuck.",
                    [
                        'job_id' => $existing_job['id'],
                        'progress' => $this->get_job_progress($existing_job['id']),
                        'elapsed_minutes' => round($elapsed/60, 1)
                    ]
                );
            }
        }

        // Check for paused job (rate limited)
        $paused_job = $this->get_paused_job($service);

        if ($paused_job) {
            // Check if cooldown period has passed
            if ($this->can_resume_job($paused_job['id'])) {
                Digispot_Logger::debug( "Digispot: Resuming paused job (ID: {$paused_job['id']})" );
                return $this->resume_job($paused_job['id']);
            } else {
                $wait_time = $this->get_wait_time($paused_job['id']);
                return new WP_Error(
                    'rate_limited',
                    "Rate limited. Sync will auto-resume in {$wait_time}.",
                    ['retry_after' => $wait_time, 'job_id' => $paused_job['id']]
                );
            }
        }

        // Start fresh sync
        return $this->create_and_run_job($service, $window);
    }

    /**
     * Create new sync job and start processing
     */
    private function create_and_run_job($service, $window) {
        global $wpdb;

        // Get all published pages/posts
        $urls = $this->get_all_urls();
        $total_urls = count($urls);

        if ($total_urls === 0) {
            return new WP_Error('no_urls', 'No published pages/posts found');
        }

        // Create job record
        $wpdb->insert(
            $this->jobs_table,
            [
                'job_type' => $service,
                'window_type' => $window,
                'status' => 'running',
                'target_urls' => json_encode($urls),
                'total' => $total_urls,
                'processed' => 0,
                'pages_synced' => 0,
                'started_at' => current_time('mysql')
            ],
            ['%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s']
        );

        $job_id = $wpdb->insert_id;

        Digispot_Logger::info( "Digispot: Created sync job ID: $job_id ($service/$window) - {$total_urls} URLs to process" );

        // Start processing first batch
        return $this->process_batch($job_id);
    }

    /**
     * Process one batch of URLs
     * Public so WordPress cron can call it
     */
    public function process_batch($job_id) {
        global $wpdb;

        $job = Digispot_Database_Helper::safe_get_row(
            "SELECT * FROM %i WHERE id = %d",
            $this->jobs_table,
            array($job_id),
            ARRAY_A
        );

        if (!$job) {
            return new WP_Error('job_not_found', 'Sync job not found');
        }

        $all_urls = json_decode($job['target_urls'], true);
        $processed = (int) $job['processed'];
        $total = (int) $job['total'];

        // Get next batch
        $batch_urls = array_slice($all_urls, $processed, self::BATCH_SIZE);
        $batch_count = count($batch_urls);

        if ($batch_count === 0) {
            // Job complete!
            return $this->complete_job($job_id);
        }

        Digispot_Logger::debug( "Digispot: Processing batch {$processed}-" . ($processed + $batch_count) . " of {$total}" );

        // Call Google API for this batch
        $result = $this->fetch_batch_from_google($batch_urls, $job);

        if (is_wp_error($result)) {
            // Check if it's a rate limit error
            if ($result->get_error_code() === 'rate_limited' || $result->get_error_code() === 429) {
                return $this->pause_job($job_id, $result->get_error_message());
            }

            // Other error - fail the job
            return $this->fail_job($job_id, $result->get_error_message());
        }

        // Update progress
        $pages_synced = $result['pages_synced'] ?? $batch_count;

        $wpdb->update(
            $this->jobs_table,
            [
                'processed' => $processed + $batch_count,
                'pages_synced' => (int) $job['pages_synced'] + $pages_synced
            ],
            ['id' => $job_id],
            ['%d', '%d'],
            ['%d']
        );

        // ✨ NEW: Update cache incrementally after each batch
        require_once plugin_dir_path(__FILE__) . 'class-metrics-cache-manager.php';
        $cache_manager = new Digispot_Metrics_Cache_Manager();
        $cache_manager->update_cache_incremental($job_id, $result);

        // Schedule next batch (async via WordPress cron)
        $this->schedule_next_batch($job_id);

        return [
            'status' => 'processing',
            'job_id' => $job_id,
            'progress' => round((($processed + $batch_count) / $total) * 100, 1),
            'processed' => $processed + $batch_count,
            'total' => $total,
            'batch_synced' => $pages_synced
        ];
    }

    /**
     * Fetch batch data from Google API
     */
    private function fetch_batch_from_google($urls, $job) {
        $service_type = $job['job_type'];
        $window = $job['window_type'];

        try {
            // Call appropriate service sync method with URL filter
            $result = $this->sync_service->sync_batch($urls, $window);

            if (is_wp_error($result)) {
                if ($result->get_error_code() === 'rate_limited') {
                    return $result;
                }
                $error_data = $result->get_error_data();
                $status = isset($error_data['status']) ? (int) $error_data['status'] : 0;
                $body = isset($error_data['body']) ? $error_data['body'] : '';
                if (Digispot_Google_API_Client::is_rate_limited_response($status, $body)) {
                    return new WP_Error('rate_limited', 'Google API rate limit exceeded. Try again in 15 minutes.', $error_data);
                }
                return $result;
            }

            return $result;

        } catch (Exception $e) {
            Digispot_Logger::error( "Digispot: Batch sync exception: " . $e->getMessage() );
            return new WP_Error('sync_exception', $e->getMessage());
        }
    }

    /**
     * Pause job due to rate limiting
     */
    private function pause_job($job_id, $reason = 'Rate limited') {
        global $wpdb;

        Digispot_Logger::debug( "Digispot: Pausing job $job_id - $reason" );

        $wpdb->update(
            $this->jobs_table,
            [
                'status' => 'pending', // Pending = paused, waiting to resume
                'paused_at' => current_time('mysql'), // Track when paused
                'error_message' => $reason,
                'retry_count' => new stdClass() // Increment using SQL
            ],
            ['id' => $job_id],
            ['%s', '%s', '%s'],
            ['%d']
        );

        // Increment retry_count
        $wpdb->query($wpdb->prepare(
            "UPDATE {$this->jobs_table} SET retry_count = retry_count + 1 WHERE id = %d",
            $job_id
        ));

        // Schedule resume after 15 minutes
        wp_schedule_single_event(
            time() + self::RATE_LIMIT_WAIT,
            'digispot_resume_sync',
            [$job_id]
        );

        // Register the hook if not already registered
        if (!has_action('digispot_resume_sync')) {
            add_action('digispot_resume_sync', [$this, 'resume_job']);
        }

        return [
            'status' => 'paused',
            'job_id' => $job_id,
            'reason' => $reason,
            'resume_at' => gmdate('Y-m-d H:i:s', time() + self::RATE_LIMIT_WAIT),
            'wait_seconds' => self::RATE_LIMIT_WAIT
        ];
    }

    /**
     * Resume paused job
     */
    public function resume_job($job_id) {
        global $wpdb;

        Digispot_Logger::debug( "Digispot: Resuming job $job_id" );

        // Update status back to running
        $wpdb->update(
            $this->jobs_table,
            [
                'status' => 'running',
                'error_message' => null
            ],
            ['id' => $job_id],
            ['%s', '%s'],
            ['%d']
        );

        // Continue processing from where it left off
        return $this->process_batch($job_id);
    }

    /**
     * Complete job successfully
     */
    private function complete_job($job_id) {
        global $wpdb;

        $wpdb->update(
            $this->jobs_table,
            [
                'status' => 'completed',
                'completed_at' => current_time('mysql')
            ],
            ['id' => $job_id],
            ['%s', '%s'],
            ['%d']
        );

        $job = Digispot_Database_Helper::safe_get_row("SELECT * FROM %i WHERE id = %d", $this->jobs_table, array($job_id), ARRAY_A);

        // ✨ NEW: Calculate deltas on completion
        require_once plugin_dir_path(__FILE__) . 'class-metrics-cache-manager.php';
        $cache_manager = new Digispot_Metrics_Cache_Manager();
        $cache_manager->calculate_deltas_on_completion($job_id);

        // ✨ NEW: Refresh top pages cache
        $cache_manager->refresh_top_pages_cache($job['window_type'], 100);

        Digispot_Logger::info( "Digispot: Job $job_id completed - {$job['pages_synced']} pages synced, cache updated" );

        return [
            'status' => 'completed',
            'job_id' => $job_id,
            'pages_synced' => $job['pages_synced'],
            'total' => $job['total']
        ];
    }

    /**
     * Fail job with error
     */
    private function fail_job($job_id, $error_message) {
        global $wpdb;

        $wpdb->update(
            $this->jobs_table,
            [
                'status' => 'failed',
                'completed_at' => current_time('mysql'),
                'error_message' => $error_message
            ],
            ['id' => $job_id],
            ['%s', '%s', '%s'],
            ['%d']
        );

        Digispot_Logger::error( "Digispot: Job $job_id failed - $error_message" );

        return new WP_Error('sync_failed', $error_message, ['job_id' => $job_id]);
    }

    /**
     * Schedule next batch processing
     */
    private function schedule_next_batch($job_id) {
        // Process next batch immediately (or with small delay to avoid overwhelming server)
        wp_schedule_single_event(time() + 2, 'digispot_process_batch', [$job_id]);

        if (!has_action('digispot_process_batch')) {
            add_action('digispot_process_batch', [$this, 'process_batch']);
        }
    }

    /**
     * Get all published URLs
     * Ordered by ID DESC so new pages/posts get synced first
     * If rate limited, older pages are in last chunk and can wait
     */
    private function get_all_urls() {
        global $wpdb;

        $posts = $wpdb->get_results(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_status = 'publish'
               AND post_type IN ('post', 'page')
             ORDER BY ID DESC",
            ARRAY_A
        );

        $urls = [];
        foreach ($posts as $post) {
            $urls[] = get_permalink($post['ID']);
        }

        return $urls;
    }

    /**
     * Get running job for service
     */
    private function get_running_job($service) {
        global $wpdb;

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$this->jobs_table}
                 WHERE job_type = %s AND status = 'running'
                 ORDER BY started_at DESC LIMIT 1",
                $service
            ),
            ARRAY_A
        );
    }

    /**
     * Get paused job for service
     */
    private function get_paused_job($service) {
        global $wpdb;

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$this->jobs_table}
                 WHERE job_type = %s AND status = 'pending'
                 ORDER BY started_at DESC LIMIT 1",
                $service
            ),
            ARRAY_A
        );
    }

    /**
     * Check if paused job can be resumed
     */
    private function can_resume_job($job_id) {
        global $wpdb;

        $job = Digispot_Database_Helper::safe_get_row(
            "SELECT * FROM %i WHERE id = %d",
            $this->jobs_table,
            array($job_id),
            ARRAY_A
        );

        if (!$job || $job['status'] !== 'pending') {
            return false;
        }

        // Check if 15 minutes have passed since pause (not since start)
        if (!$job['paused_at']) {
            // Fallback: if no paused_at, this is an orphaned job
            return false;
        }

        $paused = strtotime($job['paused_at']);
        $elapsed = time() - $paused;

        return $elapsed >= self::RATE_LIMIT_WAIT;
    }

    /**
     * Get wait time remaining
     */
    private function get_wait_time($job_id) {
        global $wpdb;

        $job = Digispot_Database_Helper::safe_get_row(
            "SELECT * FROM %i WHERE id = %d",
            $this->jobs_table,
            array($job_id),
            ARRAY_A
        );

        // Use paused_at if available, otherwise fall back to started_at
        $reference_time = $job['paused_at'] ? strtotime($job['paused_at']) : strtotime($job['started_at']);
        $elapsed = time() - $reference_time;
        $remaining = max(0, self::RATE_LIMIT_WAIT - $elapsed);

        $minutes = floor($remaining / 60);
        $seconds = $remaining % 60;

        return "{$minutes}m {$seconds}s";
    }

    /**
     * Get job progress
     */
    public function get_job_progress($job_id) {
        global $wpdb;

        $job = Digispot_Database_Helper::safe_get_row(
            "SELECT * FROM %i WHERE id = %d",
            $this->jobs_table,
            array($job_id),
            ARRAY_A
        );

        if (!$job) {
            return null;
        }

        $progress = $job['total'] > 0 ? round(($job['processed'] / $job['total']) * 100, 1) : 0;

        return [
            'job_id' => $job_id,
            'status' => $job['status'],
            'progress' => $progress,
            'processed' => $job['processed'],
            'total' => $job['total'],
            'pages_synced' => $job['pages_synced'],
            'started_at' => $job['started_at'],
            'error_message' => $job['error_message']
        ];
    }
}
