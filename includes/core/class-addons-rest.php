<?php
/**
 * REST endpoints for Settings → Pro: whether the Digispot AI Pro add-on is installed and
 * active, and activating it once the site owner has uploaded it.
 *
 *   GET  /digispot-ai/v1/pro/status    → installed / active / registered / version / can_activate
 *   POST /digispot-ai/v1/pro/activate  → activate an uploaded Pro, or answer with the upload steps
 *
 * WordPress.org guideline 8: this plugin never downloads or installs plugins from anywhere but
 * WordPress.org. Pro is downloaded from the account and uploaded under Plugins → Add New by the
 * site owner; this plugin only activates what is already installed. No remote calls, no licence check.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Addons_REST {

    public static function init(): void {
        add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
    }

    public static function register_routes(): void {
        $permission = function () {
            return current_user_can( 'manage_options' );
        };
        register_rest_route(
            'digispot-ai/v1',
            '/pro/status',
            array(
                'methods'             => 'GET',
                'callback'            => array( __CLASS__, 'get_status' ),
                'permission_callback' => $permission,
            )
        );
        register_rest_route(
            'digispot-ai/v1',
            '/pro/teasers',
            array(
                'methods'             => 'POST',
                'callback'            => array( __CLASS__, 'set_teasers' ),
                'permission_callback' => $permission,
                'args'                => array(
                    'enabled' => array( 'type' => 'boolean', 'required' => true ),
                ),
            )
        );
        register_rest_route(
            'digispot-ai/v1',
            '/pro/activate',
            array(
                'methods'             => 'POST',
                'callback'            => array( __CLASS__, 'activate' ),
                'permission_callback' => $permission,
            )
        );
    }

    /** Whether this user may activate plugins. */
    private static function can_activate(): bool {
        return current_user_can( 'activate_plugins' );
    }

    /** @return array{installed:bool,version:string} */
    private static function installed(): array {
        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugins = get_plugins();
        $row     = $plugins[ Digispot_Addons::PRO_FILE ] ?? null;
        return array(
            'installed' => is_array( $row ),
            'version'   => is_array( $row ) ? (string) ( $row['Version'] ?? '' ) : '',
        );
    }

    public static function get_status() {
        if ( ! function_exists( 'is_plugin_active' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $found      = self::installed();
        $active     = is_plugin_active( Digispot_Addons::PRO_FILE );
        $registered = Digispot_Addons::is_pro_active();
        return rest_ensure_response(
            array(
                'ok'   => true,
                'data' => array(
                    'installed'            => $found['installed'],
                    'active'               => $active,
                    'registered'           => $registered,
                    'version'              => $found['version'],
                    // null while Pro is not active; false = active but it did not register (needs an update).
                    'api_ok'               => $active ? $registered : null,
                    /**
                     * Why an active add-on stayed dormant (it says so through this filter), or ''.
                     *
                     * @param string $reason Sentence for the owner.
                     * @param string $slug   Add-on slug.
                     */
                    'dormant_reason'       => $active && ! $registered ? (string) apply_filters('digispot_addon_dormant_reason', '', Digispot_Addons::PRO_SLUG) : '',
                    'plugins_url'          => admin_url('plugins.php'),
                    'can_activate'         => self::can_activate(),
                    'download_url'         => Digispot_Addons::DOWNLOAD_URL,
                    'pro_url'              => Digispot_Addons::PRO_URL,
                    'teasers'              => Digispot_Addons::teasers_enabled(),
                ),
            )
        );
    }

    /** Settings → Pro switch: show or hide the locked Pro tabs and cards. */
    public static function set_teasers( WP_REST_Request $request ) {
        Digispot_Addons::set_teasers( (bool) $request->get_param( 'enabled' ) );
        return rest_ensure_response( array( 'ok' => true, 'data' => array( 'teasers' => Digispot_Addons::teasers_enabled() ) ) );
    }

    /** The "upload the zip yourself" answer. Not an error: nothing went wrong. */
    private static function manual( string $message ) {
        return rest_ensure_response(
            array(
                'ok'   => true,
                'data' => array(
                    'action'       => 'manual',
                    'message'      => $message,
                    'download_url' => Digispot_Addons::DOWNLOAD_URL,
                    'steps'        => array(
                        __( 'Keep Digispot AI 1.0.3 or later installed and active.', 'digispot-ai' ),
                        __( 'Download the Digispot AI Pro zip from your Digispot account.', 'digispot-ai' ),
                        __( 'In WordPress, open Plugins → Add New → Upload Plugin, choose the zip, click Install Now, then activate Digispot AI Pro.', 'digispot-ai' ),
                        __( 'If this site is not connected, create a WordPress key in your Digispot AI account and connect it in Digispot AI → Settings → AI Provider. There is no separate Pro licence key.', 'digispot-ai' ),
                    ),
                ),
            )
        );
    }

    private static function done( string $action ) {
        return rest_ensure_response( array( 'ok' => true, 'data' => array( 'action' => $action ) ) );
    }

    public static function activate() {
        if ( ! self::can_activate() ) {
            return new WP_Error(
                'pro_cannot_install',
                __( 'Your account cannot activate plugins. Ask a site administrator to add Digispot AI Pro.', 'digispot-ai' ),
                array( 'status' => 403 )
            );
        }
        if ( Digispot_Addons::is_pro_active() ) {
            return self::done( 'already_active' );
        }
        try {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
            if ( ! self::installed()['installed'] ) {
                return self::manual(
                    __( 'Add Digispot AI Pro by uploading its zip. It takes under a minute.', 'digispot-ai' )
                );
            }
            if ( is_plugin_active( Digispot_Addons::PRO_FILE ) ) {
                // Active but it never registered: built for another add-on API version.
                return new WP_Error(
                    'pro_needs_update',
                    __( 'Digispot AI Pro is installed but built for another version of Digispot AI. Update Digispot AI Pro.', 'digispot-ai' ),
                    array( 'status' => 409 )
                );
            }
            $activated = activate_plugin( Digispot_Addons::PRO_FILE );
            if ( is_wp_error( $activated ) ) {
                return new WP_Error( 'pro_install_failed', $activated->get_error_message(), array( 'status' => 500 ) );
            }
            return self::done( 'activated' );
        } catch ( \Throwable $e ) {
            return new WP_Error( 'pro_install_failed', $e->getMessage(), array( 'status' => 500 ) );
        }
    }
}
