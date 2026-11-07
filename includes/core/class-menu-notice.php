<?php
/**
 * One-time "what moved" notice for sites updated from a version before the 1.0.3 menu.
 *
 * Upgrade detection: 1.0.0–1.0.2 never stored the plugin version, so the first load of
 * 1.0.3+ records it in `digispot_ai_version`. When that option is missing and the site
 * already has `digispot_seo_db_version` (written by every earlier release when its audit
 * tables were created), the site ran an older build and `digispot_menu_notice` is set to
 * the menu release. A fresh install has neither option (the activation hook records the
 * version before any table is created), so it never sees the notice. Later upgrades only
 * rewrite `digispot_ai_version`; the flag stays until uninstall.
 *
 * Seen state is per user (user meta `digispot_menu_notice_seen` = menu release), set by
 * POST /digispot-ai/v1/menu-notice/dismiss. The notice only renders inside the Digispot
 * admin app (window.digispotAiData.menuNotice), never on other wp-admin screens.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Menu_Notice {

    /** Plugin version last loaded on this site (autoloaded, tiny). */
    const VERSION_OPTION = 'digispot_ai_version';
    /** Set to MENU_RELEASE when the site updated from an older menu. */
    const FLAG_OPTION = 'digispot_menu_notice';
    /** Per-user: MENU_RELEASE once that user dismissed the notice. */
    const USER_META = 'digispot_menu_notice_seen';
    /** The release that reorganised the menu. */
    const MENU_RELEASE = '1.0.3';
    /** Option every earlier release writes when it creates its audit tables. */
    const LEGACY_MARKER = 'digispot_seo_db_version';

    public static function init(): void {
        // Before any module, schema check or provisioning can create the legacy marker.
        add_action( 'plugins_loaded', array( __CLASS__, 'record_version' ), 1 );
        add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
    }

    /**
     * Record the running version; flag the notice on an update from before MENU_RELEASE.
     * One autoloaded option read per request once recorded.
     */
    public static function record_version(): void {
        $stored = (string) get_option( self::VERSION_OPTION, '' );
        if ( DIGISPOT_AI_VERSION === $stored ) {
            return;
        }
        $previous = $stored;
        if ( '' === $previous && false !== get_option( self::LEGACY_MARKER ) ) {
            $previous = '1.0.0'; // Some release before the version was recorded.
        }
        if ( '' !== $previous
            && version_compare( $previous, self::MENU_RELEASE, '<' )
            && version_compare( DIGISPOT_AI_VERSION, self::MENU_RELEASE, '>=' )
            && false === get_option( self::FLAG_OPTION ) ) {
            add_option( self::FLAG_OPTION, self::MENU_RELEASE, '', false );
        }
        update_option( self::VERSION_OPTION, DIGISPOT_AI_VERSION, true );
    }

    /** Whether the current user should see the notice. */
    public static function should_show(): bool {
        $user_id = get_current_user_id();
        if ( ! $user_id || self::MENU_RELEASE !== get_option( self::FLAG_OPTION ) ) {
            return false;
        }
        return self::MENU_RELEASE !== get_user_meta( $user_id, self::USER_META, true );
    }

    public static function register_routes(): void {
        register_rest_route(
            'digispot-ai/v1',
            '/menu-notice/dismiss',
            array(
                'methods'             => 'POST',
                'callback'            => array( __CLASS__, 'rest_dismiss' ),
                'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_use_workspace' ),
            )
        );
    }

    /** POST /menu-notice/dismiss → { ok: true, show: false } for the current user. */
    public static function rest_dismiss() {
        $user_id = get_current_user_id();
        if ( ! $user_id ) {
            return new WP_Error( 'digispot_menu_notice_user', __( 'Please sign in again.', 'digispot-ai' ), array( 'status' => 401 ) );
        }
        update_user_meta( $user_id, self::USER_META, self::MENU_RELEASE );
        return rest_ensure_response( array( 'ok' => true, 'show' => false ) );
    }
}
