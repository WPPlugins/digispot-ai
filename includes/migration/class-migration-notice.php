<?php
/**
 * wp-admin notice while another SEO plugin prints the site's SEO tags.
 *
 * Shown only on the Dashboard and Plugins screens, only to users who can
 * manage options, and only while another SEO plugin is active. Dismissing
 * it hides it for that user until the situation changes (a different plugin
 * becomes active, or an import finishes), so it never nags.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Digispot_Migration_Notice {

	const USER_META = 'digispot_coexist_notice';
	const AJAX      = 'digispot_dismiss_coexist_notice';
	const SCREENS   = array( 'plugins' ); // Where the other plugin is switched off; not the WordPress Dashboard.

	public static function register(): void {
		add_action( 'admin_notices', array( __CLASS__, 'render' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::AJAX, array( __CLASS__, 'dismiss' ) );
	}

	/**
	 * Attach the notice's dismiss handler to core's always-loaded 'common'
	 * script, instead of an inline <script> tag printed with the notice
	 * markup (flagged by the WordPress.org plugin review).
	 */
	public static function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, self::SCREENS, true ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$config = wp_json_encode(
			array(
				'action' => self::AJAX,
				'url'    => admin_url( 'admin-ajax.php' ),
			)
		);
		wp_add_inline_script(
			'common',
			'(function(cfg){document.addEventListener("click",function(e){' .
			'var btn=e.target.closest&&e.target.closest(".digispot-coexist-notice .notice-dismiss");' .
			'if(!btn){return;}' .
			'var n=btn.closest(".digispot-coexist-notice"),body=new FormData();' .
			'body.append("action",cfg.action);' .
			'body.append("state",n.getAttribute("data-state"));' .
			'body.append("_ajax_nonce",n.getAttribute("data-nonce"));' .
			'fetch(cfg.url,{method:"POST",credentials:"same-origin",body:body});' .
			'});})(' . $config . ');',
			'after'
		);
	}

	/**
	 * @return array{owner:string, source:?string, imported:bool, finished_at:int, key:string}|null
	 */
	public static function state(): ?array {
		require_once __DIR__ . '/class-migration-detector.php';
		return Digispot_Migration_Detector::coexist_state();
	}

	public static function render(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, self::SCREENS, true ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		try {
			$state = self::state();
		} catch ( \Throwable $e ) {
			return; // Never break an admin screen over a hint.
		}
		if ( null === $state || get_user_meta( get_current_user_id(), self::USER_META, true ) === $state['key'] ) {
			return;
		}

		$owner  = $state['owner'];
		$target = admin_url( 'admin.php?page=digispot-ai' ) . '#/settings/migration' . ( $state['source'] ? '?source=' . rawurlencode( $state['source'] ) : '' );

		if ( $state['imported'] ) {
			/* translators: 1: plugin name, 2: date. */
			$message = sprintf( __( 'Your %1$s data was imported into Digispot AI on %2$s, but %1$s is still in charge of your SEO tags, so changes you make in Digispot won\'t appear on your site. Switch %1$s off to finish the move.', 'digispot-ai' ), $owner, date_i18n( (string) get_option( 'date_format' ), $state['finished_at'] ) );
			/* translators: %s: plugin name. */
			$action = sprintf( __( 'Switch off %s', 'digispot-ai' ), $owner );
		} elseif ( $state['source'] ) {
			/* translators: %s: plugin name. */
			$message = sprintf( __( 'You\'re running two SEO plugins. %1$s is currently in charge of your titles, descriptions, schema and sitemaps, so changes you make in Digispot AI won\'t appear on your site. Bring your %1$s settings into Digispot, then switch %1$s off.', 'digispot-ai' ), $owner );
			/* translators: %s: plugin name. */
			$action = sprintf( __( 'Import from %s', 'digispot-ai' ), $owner );
		} else {
			/* translators: %s: plugin name. */
			$message = sprintf( __( 'You\'re running two SEO plugins. %s is currently in charge of your SEO tags, so changes you make in Digispot AI won\'t appear on your site until it is switched off.', 'digispot-ai' ), $owner );
			$action  = __( 'See what Digispot takes over', 'digispot-ai' );
		}

		printf(
			'<div class="notice notice-warning is-dismissible digispot-coexist-notice" data-state="%1$s" data-nonce="%2$s"><p>%3$s</p><p><a class="button button-primary" href="%4$s">%5$s</a></p></div>',
			esc_attr( $state['key'] ),
			esc_attr( wp_create_nonce( self::AJAX ) ),
			esc_html( $message ),
			esc_url( $target ),
			esc_html( $action )
		);
		// The dismiss handler itself is enqueued (see enqueue()), not printed
		// here, so no inline <script> ships with the notice markup.
	}

	public static function dismiss(): void {
		check_ajax_referer( self::AJAX );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		$state = isset( $_POST['state'] ) ? sanitize_text_field( wp_unslash( $_POST['state'] ) ) : '';
		update_user_meta( get_current_user_id(), self::USER_META, substr( $state, 0, 100 ) );
		wp_send_json_success();
	}
}
