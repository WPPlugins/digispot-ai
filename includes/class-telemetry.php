<?php
/**
 * Lifecycle telemetry — activate / deactivate / uninstall.
 *
 * Reports plugin lifecycle events to POST {cloud}/api/v1/wordpress/track so we can
 * see install and churn counts and read deactivation feedback. The endpoint is
 * public and unauthenticated: this plugin ships through the WordPress.org directory,
 * so a site may never connect a Digispot account, and activation/uninstall are exactly
 * when no token exists.
 *
 * OPT-IN, ALWAYS. Nothing is sent unless the site owner explicitly enabled it
 * (`digispot_telemetry_opt_in`). WordPress.org guidelines treat an unconsented
 * phone-home as grounds for rejection, and there is no "legitimate interest" carve-out
 * here — the default is off and stays off until someone ticks the box.
 *
 * WHAT IS SENT: an opaque per-install id, the event name, plugin/WP/PHP versions, and
 * (for deactivation) the reason the user chose. WHAT IS NEVER SENT: site URL, admin
 * email, post content, or any other value identifying the site or its owner.
 *
 * This file is deliberately dependency-free — no plugin classes, no constants beyond
 * what it defines itself — because uninstall.php loads it directly while WordPress is
 * tearing the plugin down and most of the plugin is no longer bootstrapped.
 *
 * @package Digispot_AI
 * @since   1.1.0
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! class_exists( 'Digispot_Telemetry' ) ) {

    class Digispot_Telemetry {

        /** Option holding the site owner's explicit opt-in (bool). Absent/false = do not send. */
        const OPT_IN_OPTION = 'digispot_telemetry_opt_in';

        /** Option holding the opaque per-install id, shared with the fix engine. */
        const SITE_ID_OPTION = 'digispot_site_id';

        /** Default cloud base; mirrors Digispot_Cloud_Client::DEFAULT_BASE_URL. */
        const DEFAULT_BASE_URL = 'https://api.digispot.ai';

        const ENDPOINT = '/api/v1/wordpress/track';

        /**
         * Short by design. This call sits in the activation/deactivation/uninstall path,
         * where the user is waiting on a page load. Telemetry is never worth making
         * someone wait, so a slow server simply loses the event.
         */
        const TIMEOUT_SECONDS = 3;

        /**
         * Record a lifecycle event. Never throws, never surfaces an error to the user.
         *
         * @param string $event_name One of plugin.activated|plugin.deactivated|plugin.uninstalled.
         * @param array  $props      Optional context (e.g. deactivation reason).
         * @return bool True when a request was actually dispatched.
         */
        public static function track( $event_name, $props = array() ) {
            if ( ! self::has_opt_in() ) {
                return false;
            }

            // Every string is clipped to the server's @Size bound before sending. The
            // server validates the whole request, so ONE over-long field 400s the batch and
            // the event is lost. This is not hypothetical: PHP_VERSION on Debian/Ubuntu with
            // the Sury repo is e.g. "8.2.20-1+ubuntu22.04.1+deb.sury.org+1" — 37 chars against
            // a 32 limit. A truncated version string is still perfectly good analytics; a
            // dropped event is not.
            $body = array(
                array(
                    'eventName'     => self::clip( (string) $event_name, 64 ),
                    'siteId'        => self::clip( self::site_id(), 64 ),
                    'pluginVersion' => self::clip( defined( 'DIGISPOT_AI_VERSION' ) ? DIGISPOT_AI_VERSION : '', 32 ),
                    'wpVersion'     => self::clip( get_bloginfo( 'version' ), 32 ),
                    'phpVersion'    => self::clip( PHP_VERSION, 32 ),
                    'eventProps'    => (object) $props,
                    'occurredAt'    => gmdate( 'c' ),
                ),
            );

            $response = wp_remote_post(
                self::base_url() . self::ENDPOINT,
                array(
                    // blocking must stay true: during uninstall PHP may exit before a
                    // non-blocking request is ever flushed, losing the event entirely.
                    'blocking' => true,
                    'timeout'  => self::TIMEOUT_SECONDS,
                    'headers'  => array(
                        'Content-Type' => 'application/json',
                        'Accept'       => 'application/json',
                    ),
                    'body'     => wp_json_encode( $body ),
                )
            );

            // Swallow everything. A telemetry failure must never block an uninstall or
            // leave a warning on the plugins screen.
            return ! is_wp_error( $response );
        }

        /** True only when the site owner explicitly opted in. */
        public static function has_opt_in() {
            return (bool) get_option( self::OPT_IN_OPTION, false );
        }

        /**
         * The opaque per-install id.
         *
         * Reuses the fix engine's `digispot_site_id` so one install has exactly one
         * identity. That option stores `{id, host}`; older installs stored a bare string.
         * Read-only here — minting belongs to Digispot_FixPlan_Validator::ensure_site_id(),
         * which also owns the clone-tripwire re-mint on domain change. Returns '' when the
         * id does not exist yet rather than creating one, so merely reading telemetry
         * state never provisions identity.
         */
        public static function site_id() {
            $stored = get_option( self::SITE_ID_OPTION, '' );
            if ( is_array( $stored ) ) {
                return isset( $stored['id'] ) ? (string) $stored['id'] : '';
            }
            return is_string( $stored ) ? $stored : '';
        }

        /**
         * Clip a value to the server's field bound.
         *
         * mb_substr, not substr: a multibyte string cut mid-character would produce
         * invalid UTF-8 and make wp_json_encode() return false, which would drop the
         * whole event rather than just shorten one field.
         */
        private static function clip( $value, $max ) {
            $value = (string) $value;
            return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
        }

        /** Cloud base URL, overridable for dev/staging. */
        private static function base_url() {
            if ( defined( 'DIGISPOT_CLOUD_BASE_URL' ) && DIGISPOT_CLOUD_BASE_URL ) {
                return rtrim( (string) DIGISPOT_CLOUD_BASE_URL, '/' );
            }
            return self::DEFAULT_BASE_URL;
        }
    }
}
