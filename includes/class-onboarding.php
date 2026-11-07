<?php
/**
 * First-run onboarding state.
 *
 * Backs the dismissible setup checklist on the Dashboard. Most steps are derived
 * live from real state (audit run? AI provider chosen? site title set?) so the
 * checklist reflects reality instead of a stale stored flag; only "dismissed" and
 * explicit "skipped" choices are persisted.
 *
 * REST (admin-gated): GET /onboarding, POST /onboarding
 *   { dismissed?, skip?, wizard_complete?, wizard_suppressed?, migration_done?,
 *     migration_source_done? }. GET also returns migration_sources (detected imports).
 *
 * wizard_suppressed = user chose "Don't show again" when closing the Setup Wizard;
 * Dashboard must never surface the wizard CTA/banner again.
 *
 * wizard_snooze_until = unix timestamp; while in the future the Dashboard hides
 * wizard prompts. "Remind later" and first paint of the banner both set this to
 * ~3.5 days out (about twice per week max).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Onboarding {

    const OPTION = 'digispot_onboarding_state'; // { dismissed: bool, skipped: string[] }

    /** Seconds between Dashboard wizard prompts (~twice per week). */
    const WIZARD_SNOOZE_SECONDS = 302400; // 3.5 days

    public function init() {
        add_action( 'rest_api_init', array( $this, 'register_routes' ) );
    }

    public function register_routes() {
        register_rest_route(
            'digispot-ai/v1',
            '/onboarding',
            array(
                'methods'             => 'GET',
                'permission_callback' => array( $this, 'permission' ),
                'callback'            => array( $this, 'get_state' ),
            )
        );
        register_rest_route(
            'digispot-ai/v1',
            '/onboarding',
            array(
                'methods'             => 'POST',
                'permission_callback' => array( $this, 'permission' ),
                'callback'            => array( $this, 'update_state' ),
            )
        );
    }

    public function permission() {
        return current_user_can( 'manage_options' );
    }

    private function stored() {
        $s = get_option( self::OPTION, array() );
        return is_array( $s ) ? $s : array();
    }

    /**
     * Record an importer id as done in a { migration_sources_done, migration_done }
     * state array. Pure: callers persist $stored themselves (see update_state()
     * and mark_migration_source_done()).
     */
    private static function apply_migration_source_done( array $stored, string $id ): array {
        $id = sanitize_key( $id );
        if ( '' === $id ) {
            return $stored;
        }
        $done = isset( $stored['migration_sources_done'] ) && is_array( $stored['migration_sources_done'] ) ? $stored['migration_sources_done'] : array();
        if ( ! in_array( $id, $done, true ) ) {
            $done[] = $id;
        }
        $stored['migration_sources_done'] = $done;
        $stored['migration_done']         = true;
        return $stored;
    }

    /**
     * Mark an import finished, for callers outside a POST /onboarding request
     * (the migration REST endpoints call this directly when a run finishes).
     * The REST route keeps accepting `migration_source_done` for 1.0.0 SPA
     * builds, which otherwise post it themselves right after finishing.
     */
    public static function mark_migration_source_done( string $id ) {
        $stored = get_option( self::OPTION, array() );
        $stored = is_array( $stored ) ? $stored : array();
        update_option( self::OPTION, self::apply_migration_source_done( $stored, $id ), false );
    }

    /**
     * Compute the checklist, deriving each step's done-state from real signals.
     */
    public function build_state() {
        $stored  = $this->stored();
        $skipped = isset( $stored['skipped'] ) && is_array( $stored['skipped'] ) ? $stored['skipped'] : array();

        $steps = array(
            array(
                'id'    => 'wizard',
                'label' => __( 'Complete the setup wizard', 'digispot-ai' ),
                'href'  => '/setup-wizard',
                'done'  => $this->has_wizard_complete(),
            ),
            array(
                'id'    => 'migrate',
                'label' => __( 'Import data from your previous SEO plugin (optional)', 'digispot-ai' ),
                'href'  => '/settings/migration',
                'done'  => $this->has_migration_done(),
            ),
            array(
                'id'    => 'business',
                'label' => __( 'Add your business details (optional)', 'digispot-ai' ),
                'href'  => '/appearance/local-seo',
                'done'  => $this->has_business_profile(),
            ),
            array(
                'id'    => 'audit',
                'label' => __( 'Run your first site audit', 'digispot-ai' ),
                'href'  => '/seo-audit',
                'done'  => $this->has_audit_run(),
            ),
            array(
                'id'    => 'ai',
                'label' => __( 'Choose an AI provider for one-click fixes', 'digispot-ai' ),
                'href'  => '/settings/ai-provider',
                'done'  => $this->has_ai_provider(),
            ),
            array(
                'id'    => 'site',
                'label' => __( 'Set your site title & logo', 'digispot-ai' ),
                'href'  => '/appearance/schema',
                'done'  => $this->has_site_identity(),
            ),
            array(
                'id'    => 'google',
                'label' => __( 'Connect Google (optional)', 'digispot-ai' ),
                'href'  => '/performance',
                'done'  => $this->has_google(),
            ),
        );

        if ( Digispot_Addons::teasers_enabled() && ! Digispot_Addons::is_pro_active() ) {
            $steps[] = array(
                'id'    => 'pro',
                'label' => __( 'Add Digispot AI Pro (optional)', 'digispot-ai' ),
                'href'  => '/settings/pro',
                'done'  => false,
                'optional' => true,
            );
        }

        foreach ( $steps as &$step ) {
            $step['skipped'] = in_array( $step['id'], $skipped, true );
            $step['done']    = (bool) $step['done'];
        }
        unset( $step );

        $complete = true;
        foreach ( $steps as $s ) {
            if ( ! $s['done'] && ! $s['skipped'] && empty( $s['optional'] ) ) {
                $complete = false;
                break;
            }
        }

        return array(
            'dismissed'         => ! empty( $stored['dismissed'] ),
            'wizard_complete'   => $this->has_wizard_complete(),
            'wizard_suppressed' => $this->has_wizard_suppressed(),
            'wizard_snoozed'    => $this->is_wizard_snoozed(),
            'checklist_snoozed' => $this->is_checklist_snoozed(),
            'wizard_step'       => $this->get_wizard_step(),
            'complete'          => $complete,
            'steps'             => $steps,
            'migration_sources' => $this->migration_sources(),
        );
    }

    /**
     * Detected import sources (cached five minutes by the detector) so the
     * Setup Wizard needs no extra request. Never fails the checklist.
     */
    private function migration_sources() {
        try {
            require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/migration/class-migration-detector.php';
            return Digispot_Migration_Detector::sources();
        } catch ( \Throwable $e ) {
            return array();
        }
    }

    public function get_state() {
        return rest_ensure_response( $this->build_state() );
    }

    public function update_state( WP_REST_Request $request ) {
        $stored = $this->stored();

        $dismissed = $request->get_param( 'dismissed' );
        if ( null !== $dismissed ) {
            $stored['dismissed'] = (bool) $dismissed;
        }

        $skip = $request->get_param( 'skip' );
        if ( $skip && is_string( $skip ) ) {
            $skipped = isset( $stored['skipped'] ) && is_array( $stored['skipped'] ) ? $stored['skipped'] : array();
            if ( ! in_array( $skip, $skipped, true ) ) {
                $skipped[] = sanitize_key( $skip );
            }
            $stored['skipped'] = $skipped;
        }

        if ( $request->get_param( 'wizard_complete' ) ) {
            $stored['wizard_complete'] = true;
        }

        // Permanently hide Setup Wizard entry points on the Dashboard.
        // Also skip the "Complete the setup wizard" checklist step so it
        // does not stay open forever after the user chose "Don't show again".
        $suppress = $request->get_param( 'wizard_suppressed' );
        if ( null !== $suppress ) {
            $stored['wizard_suppressed'] = (bool) $suppress;
            if ( $stored['wizard_suppressed'] ) {
                $skipped = isset( $stored['skipped'] ) && is_array( $stored['skipped'] ) ? $stored['skipped'] : array();
                if ( ! in_array( 'wizard', $skipped, true ) ) {
                    $skipped[] = 'wizard';
                }
                $stored['skipped'] = $skipped;
                // Also hide the Finish Setting Up panel permanently.
                $stored['dismissed'] = true;
            }
        }

        // Rate-limit wizard CTA/banner (~2×/week) when the prompt was shown.
        if ( $request->get_param( 'wizard_shown' ) ) {
            $until    = time() + self::WIZARD_SNOOZE_SECONDS;
            $existing = isset( $stored['wizard_snooze_until'] ) ? (int) $stored['wizard_snooze_until'] : 0;
            $stored['wizard_snooze_until'] = max( $existing, $until );
        }

        // "Remind later" hides BOTH the wizard prompts and the checklist panel.
        if ( $request->get_param( 'wizard_remind_later' ) ) {
            $until = time() + self::WIZARD_SNOOZE_SECONDS;
            $wiz   = isset( $stored['wizard_snooze_until'] ) ? (int) $stored['wizard_snooze_until'] : 0;
            $chk   = isset( $stored['checklist_snooze_until'] ) ? (int) $stored['checklist_snooze_until'] : 0;
            $stored['wizard_snooze_until']    = max( $wiz, $until );
            $stored['checklist_snooze_until'] = max( $chk, $until );
        }

        if ( $request->get_param( 'migration_done' ) ) {
            $stored['migration_done'] = true;
        }

        $source_done = $request->get_param( 'migration_source_done' );
        if ( $source_done && is_string( $source_done ) ) {
            $stored = self::apply_migration_source_done( $stored, $source_done );
        }

        // Persist Setup Wizard progress so deep-links / refresh resume the same step.
        if ( null !== $request->get_param( 'wizard_step' ) ) {
            $stored['wizard_step'] = max( 0, min( 5, (int) $request->get_param( 'wizard_step' ) ) );
        }

        update_option( self::OPTION, $stored, false );
        return rest_ensure_response( $this->build_state() );
    }

    // ---- Derived signals --------------------------------------------------

    private function has_audit_run() {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_seo_analysis';
        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) > 0;
    }

    private function has_business_profile() {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_local_seo_data';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
            return false;
        }
        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) > 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
    }

    private function has_ai_provider() {
        $selected = get_option( 'digispot_ai_selected_provider', '' );
        return ! empty( $selected );
    }

    private function has_site_identity() {
        global $wpdb;
        $table  = $wpdb->prefix . 'digispot_site_settings';
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( $exists && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) > 0 ) {
            return true;
        }
        $title = get_bloginfo( 'name' );
        return '' !== $title && 'Local Dev Site' !== $title;
    }

    private function has_wizard_complete() {
        $stored = $this->stored();
        return ! empty( $stored['wizard_complete'] );
    }

    /**
     * Last Setup Wizard step index (0–5). Defaults to 0 when unset.
     */
    private function get_wizard_step() {
        $stored = $this->stored();
        $step   = isset( $stored['wizard_step'] ) ? (int) $stored['wizard_step'] : 0;
        return max( 0, min( 5, $step ) );
    }

    private function has_wizard_suppressed() {
        $stored = $this->stored();
        return ! empty( $stored['wizard_suppressed'] );
    }

    private function is_wizard_snoozed() {
        $stored = $this->stored();
        $until  = isset( $stored['wizard_snooze_until'] ) ? (int) $stored['wizard_snooze_until'] : 0;
        return $until > time();
    }

    private function is_checklist_snoozed() {
        $stored = $this->stored();
        $until  = isset( $stored['checklist_snooze_until'] ) ? (int) $stored['checklist_snooze_until'] : 0;
        return $until > time();
    }

    private function has_migration_done() {
        $stored = $this->stored();
        if ( ! empty( $stored['migration_done'] ) || ! empty( $stored['migration_sources_done'] ) ) {
            return true;
        }
        // Legacy data imported counts if Digispot meta exists without running wizard.
        global $wpdb;
        return (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key LIKE '_digispot_%' AND meta_value != ''"
        ) > 5;
    }

    private function has_google() {
        // Any Google service connected (GSC/GA4/GBP) counts.
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_google_connections';
        // Table may not exist if the module never initialized; guard.
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( ! $exists ) {
            return false;
        }
        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) > 0;
    }
}
