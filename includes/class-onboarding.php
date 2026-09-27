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
 *   { dismissed?, skip?, wizard_complete?, wizard_suppressed?, migration_done? }.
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
                'label' => __( 'Import data from Rank Math or Yoast (optional)', 'digispot-ai' ),
                'href'  => '/settings/migration',
                'done'  => $this->has_migration_done(),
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
                'href'  => '/settings/site',
                'done'  => $this->has_site_identity(),
            ),
            array(
                'id'    => 'google',
                'label' => __( 'Connect Google (optional)', 'digispot-ai' ),
                'href'  => '/performance',
                'done'  => $this->has_google(),
            ),
        );

        foreach ( $steps as &$step ) {
            $step['skipped'] = in_array( $step['id'], $skipped, true );
            $step['done']    = (bool) $step['done'];
        }
        unset( $step );

        $complete = true;
        foreach ( $steps as $s ) {
            if ( ! $s['done'] && ! $s['skipped'] ) {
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
        );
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

        // Persist Setup Wizard progress so deep-links / refresh resume the same step.
        if ( null !== $request->get_param( 'wizard_step' ) ) {
            $stored['wizard_step'] = max( 0, min( 4, (int) $request->get_param( 'wizard_step' ) ) );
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
     * Last Setup Wizard step index (0–4). Defaults to 0 when unset.
     */
    private function get_wizard_step() {
        $stored = $this->stored();
        $step   = isset( $stored['wizard_step'] ) ? (int) $stored['wizard_step'] : 0;
        return max( 0, min( 4, $step ) );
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
        if ( ! empty( $stored['migration_done'] ) ) {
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
