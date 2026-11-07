<?php
/**
 * Sync Housekeeping Manager
 *
 * Handles automated maintenance tasks:
 * - Auto-cleanup stuck jobs (running > 5 minutes)
 * - Auto-resume paused jobs after rate limit cooldown
 * - Health monitoring and recovery
 * - Orphaned job detection
 *
 * Runs via WordPress cron every 5 minutes
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Sync_Housekeeping {

    const HOUSEKEEPING_INTERVAL = 300; // Run every 5 minutes
    const STUCK_JOB_THRESHOLD = 300; // 5 minutes
    const RATE_LIMIT_WAIT = 900; // 15 minutes (must match Intelligent_Sync_Manager)

    private $jobs_table;

    public function __construct() {
        global $wpdb;
        $this->jobs_table = $wpdb->prefix . 'digispot_sync_jobs';
    }

    /**
     * Site-local DATETIME. started_at and paused_at are stored with
     * current_time('mysql'), not the MySQL session clock. See
     * Digispot_Intelligent_Sync_Manager::site_mysql_now().
     */
    private function site_now() {
        require_once plugin_dir_path(__FILE__) . 'class-intelligent-sync-manager.php';
        return Digispot_Intelligent_Sync_Manager::site_mysql_now();
    }

    /**
     * Register housekeeping cron job
     */
    public function register_housekeeping() {
        add_action('digispot_housekeeping', [$this, 'run_housekeeping']);

        // Schedule changes only on admin and cron requests, never on visitor page loads.
        if (!is_admin() && !wp_doing_cron()) {
            return;
        }

        // Sync jobs exist only while Search Console or Analytics is connected, so
        // the 5-minute check runs only then. Sites that never connected Google
        // (and 1.0.2 installs that scheduled it anyway) lose the event here.
        $needed = digispot_google_services_is_gsc_connected() || digispot_google_services_is_ga4_connected();
        $next = wp_next_scheduled('digispot_housekeeping');
        if ($needed && !$next) {
            wp_schedule_event(time() + self::HOUSEKEEPING_INTERVAL, 'digispot_5min', 'digispot_housekeeping');
        } elseif (!$needed && $next) {
            wp_clear_scheduled_hook('digispot_housekeeping');
        }
    }

    /**
     * Unregister housekeeping cron job (on plugin deactivation)
     */
    public function unregister_housekeeping() {
        wp_clear_scheduled_hook('digispot_housekeeping');
    }

    /**
     * Main housekeeping task - runs every 5 minutes
     */
    public function run_housekeeping() {
        Digispot_Logger::debug( "Digispot Housekeeping: Starting housekeeping run" );

        $actions_taken = [
            'stuck_jobs_cleared' => 0,
            'paused_jobs_resumed' => 0,
            'orphaned_jobs_cleaned' => 0
        ];

        // 1. Clear stuck jobs
        $stuck_cleared = $this->clear_stuck_jobs();
        $actions_taken['stuck_jobs_cleared'] = $stuck_cleared;

        // 2. Resume paused jobs past cooldown
        $paused_resumed = $this->resume_paused_jobs();
        $actions_taken['paused_jobs_resumed'] = $paused_resumed;

        // 3. Clean up orphaned jobs (stuck in pending for too long)
        $orphaned_cleaned = $this->clean_orphaned_jobs();
        $actions_taken['orphaned_jobs_cleaned'] = $orphaned_cleaned;

        // 4. Log summary if actions were taken
        if (array_sum($actions_taken) > 0) {
            Digispot_Logger::info( sprintf(
                "Digispot Housekeeping: Actions taken - Stuck: %d, Resumed: %d, Orphaned: %d",
                $actions_taken['stuck_jobs_cleared'],
                $actions_taken['paused_jobs_resumed'],
                $actions_taken['orphaned_jobs_cleaned']
            ) );
        } else {
            Digispot_Logger::debug( "Digispot Housekeeping: No actions needed" );
        }

        return $actions_taken;
    }

    /**
     * Clear jobs stuck in "running" state for more than threshold
     */
    private function clear_stuck_jobs() {
        global $wpdb;
        $site_now = $this->site_now();

        // Find stuck jobs. Compare site-local started_at to site-local now.
        $stuck_jobs = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, job_type, started_at,
                        TIMESTAMPDIFF(MINUTE, started_at, %s) as running_minutes
                 FROM {$this->jobs_table}
                 WHERE status = 'running'
                   AND TIMESTAMPDIFF(SECOND, started_at, %s) > %d",
                $site_now,
                $site_now,
                self::STUCK_JOB_THRESHOLD
            ),
            ARRAY_A
        );

        if (empty($stuck_jobs)) {
            return 0;
        }

        // Mark all stuck jobs as failed
        $cleared = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$this->jobs_table}
                 SET status = 'failed',
                     completed_at = %s,
                     error_message = 'Auto-cleared by housekeeping (stuck > %d seconds)'
                 WHERE status = 'running'
                   AND TIMESTAMPDIFF(SECOND, started_at, %s) > %d",
                $site_now,
                self::STUCK_JOB_THRESHOLD,
                $site_now,
                self::STUCK_JOB_THRESHOLD
            )
        );

        foreach ($stuck_jobs as $job) {
            Digispot_Logger::warning( sprintf(
                "Digispot Housekeeping: Auto-cleared stuck job ID %d (%s) - running for %d minutes",
                $job['id'],
                $job['job_type'],
                $job['running_minutes']
            ) );
        }

        return $cleared;
    }

    /**
     * Resume paused jobs that have passed the rate limit cooldown period
     */
    private function resume_paused_jobs() {
        global $wpdb;

        // Find paused jobs ready to resume (must have paused_at timestamp)
        // Use paused_at to calculate cooldown, not started_at
        $paused_jobs = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, job_type, paused_at,
                        TIMESTAMPDIFF(SECOND, paused_at, %s) as elapsed_seconds
                 FROM {$this->jobs_table}
                 WHERE status = 'pending'
                   AND paused_at IS NOT NULL
                   AND TIMESTAMPDIFF(SECOND, paused_at, %s) >= %d
                 ORDER BY paused_at ASC
                 LIMIT 5",
                $this->site_now(),
                $this->site_now(),
                self::RATE_LIMIT_WAIT
            ),
            ARRAY_A
        );

        if (empty($paused_jobs)) {
            return 0;
        }

        // Resume each job
        require_once plugin_dir_path(__FILE__) . 'class-intelligent-sync-manager.php';

        $resumed_count = 0;

        foreach ($paused_jobs as $job) {
            try {
                // Load appropriate sync service
                $sync_service = $this->load_sync_service($job['job_type']);

                if (!$sync_service) {
                    Digispot_Logger::error( "Digispot Housekeeping: Could not load sync service for {$job['job_type']}" );
                    continue;
                }

                $manager = new Digispot_Intelligent_Sync_Manager($sync_service);
                $result = $manager->resume_job($job['id']);

                if (!is_wp_error($result)) {
                    $resumed_count++;
                    Digispot_Logger::info( sprintf(
                        "Digispot Housekeeping: Auto-resumed paused job ID %d (%s) - paused for %d seconds",
                        $job['id'],
                        $job['job_type'],
                        $job['elapsed_seconds']
                    ) );
                } else {
                    Digispot_Logger::error( sprintf(
                        "Digispot Housekeeping: Failed to resume job ID %d - %s",
                        $job['id'],
                        $result->get_error_message()
                    ) );
                }
            } catch (Exception $e) {
                Digispot_Logger::error( "Digispot Housekeeping: Exception resuming job {$job['id']}: " . $e->getMessage() );
            }
        }

        return $resumed_count;
    }

    /**
     * Clean up orphaned jobs (pending for too long without progress)
     */
    private function clean_orphaned_jobs() {
        global $wpdb;

        // Jobs stuck in pending WITHOUT paused_at for more than 1 hour are orphaned
        // Jobs WITH paused_at are rate-limited and should NOT be cleaned up
        $site_now = $this->site_now();
        $orphaned = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$this->jobs_table}
                 SET status = 'failed',
                     completed_at = %s,
                     error_message = 'Auto-cleared by housekeeping (orphaned - no paused_at timestamp)'
                 WHERE status = 'pending'
                   AND paused_at IS NULL
                   AND TIMESTAMPDIFF(HOUR, started_at, %s) > 1",
                $site_now,
                $site_now
            )
        );

        if ($orphaned > 0) {
            Digispot_Logger::debug( "Digispot Housekeeping: Cleaned up $orphaned orphaned job(s) (pending without paused_at)" );
        }

        return $orphaned;
    }

    /**
     * Load sync service by type
     */
    private function load_sync_service($service_type) {
        switch ($service_type) {
            case 'gsc':
                require_once plugin_dir_path(__FILE__) . 'class-gsc-sync-service.php';
                return new Digispot_GSC_Sync_Service();

            case 'ga4':
                require_once plugin_dir_path(__FILE__) . 'class-ga4-sync-service.php';
                return new Digispot_GA4_Sync_Service();

            case 'gbp':
                require_once plugin_dir_path(__FILE__) . 'class-gbp-sync-service.php';
                return new Digispot_GBP_Sync_Service();

            default:
                return null;
        }
    }

    /**
     * Get housekeeping status for debugging
     */
    public function get_status() {
        global $wpdb;

        $next_run = wp_next_scheduled('digispot_housekeeping');

        $site_now = $this->site_now();
        $stats = [
            'next_run' => $next_run ? gmdate('Y-m-d H:i:s', $next_run) : 'Not scheduled',
            'next_run_in_seconds' => $next_run ? ($next_run - time()) : null,
            'stuck_jobs' => $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$this->jobs_table}
                     WHERE status = 'running'
                       AND TIMESTAMPDIFF(SECOND, started_at, %s) > %d",
                    $site_now,
                    self::STUCK_JOB_THRESHOLD
                )
            ),
            'paused_jobs_ready' => $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$this->jobs_table}
                     WHERE status = 'pending'
                       AND paused_at IS NOT NULL
                       AND TIMESTAMPDIFF(SECOND, paused_at, %s) >= %d",
                    $site_now,
                    self::RATE_LIMIT_WAIT
                )
            ),
            'paused_jobs_waiting' => $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$this->jobs_table}
                     WHERE status = 'pending'
                       AND paused_at IS NOT NULL
                       AND TIMESTAMPDIFF(SECOND, paused_at, %s) < %d",
                    $site_now,
                    self::RATE_LIMIT_WAIT
                )
            ),
            'orphaned_jobs' => $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$this->jobs_table}
                     WHERE status = 'pending'
                       AND paused_at IS NULL
                       AND TIMESTAMPDIFF(HOUR, started_at, %s) > 1",
                    $site_now
                )
            )
        ];

        return $stats;
    }
}
