<?php
/**
 * Admin surface for lifecycle telemetry: the consent setting and the deactivation
 * feedback modal.
 *
 * Two responsibilities:
 *
 *  1. CONSENT. Renders the opt-in checkbox and persists it. WordPress.org requires that
 *     any phone-home be opt-in, so this is the only thing that can ever switch telemetry
 *     on. Default is off.
 *
 *  2. DEACTIVATION FEEDBACK. On the Plugins screen, intercepts our own Deactivate link
 *     and asks why. This is the WordPress analogue of the Chrome extension's
 *     setUninstallURL survey — WordPress has no post-removal callback, so the only place
 *     to ask is just before deactivation happens. The answer is stashed in an option that
 *     digispot_ai_deactivate() reads, sends, and deletes.
 *
 * Skipping the modal always proceeds with the deactivation. It is a question, not a gate.
 *
 * @package Digispot_AI
 * @since   1.1.0
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Digispot_Telemetry_Admin {

    const REASON_OPTION = 'digispot_deactivation_reason';
    const NONCE_ACTION  = 'digispot-telemetry';

    /** Reason codes offered by the modal. Kept short and stable for grouping in Looker. */
    private static function reasons() {
        return array(
            'temporary'    => __( 'Temporary deactivation / debugging', 'digispot-ai' ),
            'not_working'  => __( "It didn't work as expected", 'digispot-ai' ),
            'confusing'    => __( 'It was hard to understand or set up', 'digispot-ai' ),
            'missing'      => __( 'A feature I need is missing', 'digispot-ai' ),
            'better_alt'   => __( 'I found a better plugin', 'digispot-ai' ),
            'no_longer'    => __( 'I no longer need it', 'digispot-ai' ),
            'other'        => __( 'Other', 'digispot-ai' ),
        );
    }

    public function init() {
        add_action( 'admin_footer-plugins.php', array( $this, 'render_modal' ) );
        add_action( 'wp_ajax_digispot_deactivation_reason', array( $this, 'ajax_save_reason' ) );
        add_action( 'wp_ajax_digispot_telemetry_opt_in', array( $this, 'ajax_save_opt_in' ) );
    }

    /**
     * Persist the deactivation reason. The modal calls this, then follows the original
     * Deactivate link — so this must stay fast and must never block the deactivation.
     */
    public function ajax_save_reason() {
        check_ajax_referer( self::NONCE_ACTION, 'nonce' );

        if ( ! current_user_can( 'activate_plugins' ) ) {
            wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
        }

        $reason  = isset( $_POST['reason'] ) ? sanitize_key( wp_unslash( $_POST['reason'] ) ) : '';
        $details = isset( $_POST['reasonText'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reasonText'] ) ) : '';

        if ( ! array_key_exists( $reason, self::reasons() ) ) {
            $reason = 'other';
        }

        update_option(
            self::REASON_OPTION,
            array(
                'reason'     => $reason,
                // Bounded: this is free text from a form and ends up in a JSON payload.
                'reasonText' => mb_substr( $details, 0, 500 ),
            ),
            false
        );

        wp_send_json_success();
    }

    /** Persist the consent checkbox. */
    public function ajax_save_opt_in() {
        check_ajax_referer( self::NONCE_ACTION, 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
        }

        $enabled = isset( $_POST['enabled'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['enabled'] ) );
        update_option( Digispot_Telemetry::OPT_IN_OPTION, $enabled, false );

        wp_send_json_success( array( 'enabled' => $enabled ) );
    }

    /**
     * Renders the modal markup on the Plugins screen.
     *
     * Only rendered for users who can actually deactivate plugins, and only when the
     * owner has opted in — with telemetry off there is nothing to send, so asking for a
     * reason we would then discard would be dishonest.
     */
    public function render_modal() {
        if ( ! current_user_can( 'activate_plugins' ) || ! Digispot_Telemetry::has_opt_in() ) {
            return;
        }

        $slug = 'digispot-ai';
        ?>
        <div id="digispot-deactivate-modal" style="display:none;position:fixed;inset:0;z-index:100000;background:rgba(0,0,0,.5);">
            <div style="background:#fff;max-width:480px;margin:10vh auto;padding:24px;border-radius:6px;">
                <h2 style="margin-top:0;"><?php esc_html_e( 'Quick question before you go', 'digispot-ai' ); ?></h2>
                <p style="color:#555;">
                    <?php esc_html_e( 'If you have a moment, what made you deactivate Digispot AI? This is anonymous and helps us fix the right things.', 'digispot-ai' ); ?>
                </p>
                <?php foreach ( self::reasons() as $key => $label ) : ?>
                    <label style="display:block;margin:6px 0;">
                        <input type="radio" name="digispot-deactivate-reason" value="<?php echo esc_attr( $key ); ?>" />
                        <?php echo esc_html( $label ); ?>
                    </label>
                <?php endforeach; ?>
                <textarea id="digispot-deactivate-text" rows="3" style="width:100%;margin-top:10px;"
                    placeholder="<?php esc_attr_e( 'Anything else? (optional)', 'digispot-ai' ); ?>"></textarea>
                <p style="margin-bottom:0;text-align:right;">
                    <button type="button" class="button" id="digispot-deactivate-skip"><?php esc_html_e( 'Skip &amp; deactivate', 'digispot-ai' ); ?></button>
                    <button type="button" class="button button-primary" id="digispot-deactivate-submit"><?php esc_html_e( 'Send &amp; deactivate', 'digispot-ai' ); ?></button>
                </p>
            </div>
        </div>
        <?php ob_start(); ?>
        (function () {
            var slug = <?php echo wp_json_encode( $slug ); ?>;
            var nonce = <?php echo wp_json_encode( wp_create_nonce( self::NONCE_ACTION ) ); ?>;
            var ajaxUrl = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
            var modal = document.getElementById('digispot-deactivate-modal');
            var target = null;

            // Match only OUR row's Deactivate link — never another plugin's.
            var row = document.querySelector('tr[data-slug="' + slug + '"], tr#' + slug);
            var link = row && row.querySelector('a[href*="action=deactivate"]');
            if (!link || !modal) { return; }

            link.addEventListener('click', function (e) {
                e.preventDefault();
                target = link.href;
                modal.style.display = 'block';
            });

            function go() { if (target) { window.location.href = target; } }

            document.getElementById('digispot-deactivate-skip').addEventListener('click', go);

            document.getElementById('digispot-deactivate-submit').addEventListener('click', function () {
                var picked = document.querySelector('input[name="digispot-deactivate-reason"]:checked');
                if (!picked) { go(); return; }
                var body = new URLSearchParams();
                body.append('action', 'digispot_deactivation_reason');
                body.append('nonce', nonce);
                body.append('reason', picked.value);
                body.append('reasonText', document.getElementById('digispot-deactivate-text').value || '');
                // Deactivate regardless of whether the POST succeeds — feedback must
                // never stand between the user and removing the plugin.
                fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
                    .then(go).catch(go);
            });
        })();
        <?php digispot_ai_add_inline_script( 'deactivate-modal', ob_get_clean() ); ?>
        <?php
    }
}
