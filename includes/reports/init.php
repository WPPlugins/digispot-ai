<?php
/**
 * Scheduled SEO report email (off by default).
 *
 * Routes (namespace digispot-ai/v1), all manage_options (recipients are site-level settings):
 *   GET  /reports/email          Settings + schedule + last send status.
 *   POST /reports/email          Save {enabled?, frequency?, recipients?, sections?}.
 *   GET  /reports/email/preview  {subject, html, text, has_content} for the saved settings.
 *   POST /reports/email/test     Send the current report now (throttled).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-report-email.php';

Digispot_Report_Email::init();

/** Same gate as the site health alerts next to this card. */
function digispot_report_email_can_manage() {
	return current_user_can( 'manage_options' );
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'digispot-ai/v1',
			'/reports/email',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
					'callback'            => 'digispot_report_email_get_callback',
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
					'callback'            => 'digispot_report_email_save_callback',
					'args'                => array(
						'enabled'    => array(
							'type'              => 'boolean',
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
						'frequency'  => array(
							'type' => 'string',
							'enum' => array_keys( Digispot_Report_Email::FREQUENCIES ),
						),
						'recipients' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'sections'   => array(
							'type' => 'object',
						),
					),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/reports/email/preview',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
				'callback'            => 'digispot_report_email_preview_callback',
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/reports/email/test',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
				'callback'            => 'digispot_report_email_test_callback',
			)
		);
	}
);

/** GET /reports/email */
function digispot_report_email_get_callback() {
	$settings = Digispot_Report_Email::settings();
	$next     = wp_next_scheduled( Digispot_Report_Email::CRON_HOOK );
	$iso      = static function ( $ts ) {
		return $ts ? gmdate( 'c', (int) $ts ) : null;
	};
	return rest_ensure_response(
		array(
			'enabled'              => $settings['enabled'],
			'frequency'            => $settings['frequency'],
			'recipients'           => $settings['recipients'],
			'effective_recipients' => Digispot_Report_Email::effective_recipients(),
			'sections'             => $settings['sections'],
			'next_send_at'         => $settings['enabled'] ? $iso( $next ) : null,
			'last_sent_at'         => $iso( $settings['last_sent_at'] ),
			'last_error_at'        => $iso( $settings['last_error_at'] ),
			'last_skipped_at'      => $iso( $settings['last_skipped_at'] ),
			'max_recipients'       => Digispot_Report_Email::MAX_RECIPIENTS,
		)
	);
}

/** POST /reports/email */
function digispot_report_email_save_callback( WP_REST_Request $request ) {
	$patch = array();
	if ( $request->has_param( 'enabled' ) ) {
		$patch['enabled'] = (bool) $request->get_param( 'enabled' );
	}
	if ( $request->has_param( 'frequency' ) ) {
		$patch['frequency'] = (string) $request->get_param( 'frequency' );
	}
	if ( $request->has_param( 'recipients' ) ) {
		$recipients = (array) $request->get_param( 'recipients' );
		if ( count( $recipients ) > Digispot_Report_Email::MAX_RECIPIENTS ) {
			/* translators: %d: maximum number of recipients */
			return new WP_Error( 'digispot_too_many_recipients', sprintf( __( 'Up to %d recipients.', 'digispot-ai' ), Digispot_Report_Email::MAX_RECIPIENTS ), array( 'status' => 400 ) );
		}
		$clean = array();
		foreach ( $recipients as $recipient ) {
			$email = sanitize_email( (string) $recipient );
			if ( '' === $email || ! is_email( $email ) ) {
				/* translators: %s: the rejected address */
				return new WP_Error( 'digispot_invalid_email', sprintf( __( '"%s" is not a valid email address.', 'digispot-ai' ), sanitize_text_field( (string) $recipient ) ), array( 'status' => 400 ) );
			}
			$clean[] = $email;
		}
		$patch['recipients'] = $clean;
	}
	if ( $request->has_param( 'sections' ) ) {
		$sections = array();
		foreach ( (array) $request->get_param( 'sections' ) as $id => $on ) {
			if ( in_array( $id, Digispot_Report_Email::SECTIONS, true ) ) {
				$sections[ $id ] = rest_sanitize_boolean( $on );
			}
		}
		$patch['sections'] = $sections;
	}
	Digispot_Report_Email::save( $patch );
	return digispot_report_email_get_callback();
}

/** GET /reports/email/preview */
function digispot_report_email_preview_callback() {
	try {
		$report = Digispot_Report_Email::current_report();
		return rest_ensure_response(
			array(
				'subject'     => Digispot_Report_Email::subject( $report ),
				'html'        => Digispot_Report_Email::render_html( $report ),
				'text'        => Digispot_Report_Email::render_text( $report ),
				'has_content' => $report['has_content'],
				'sections'    => array_keys( $report['sections'] ),
			)
		);
	} catch ( \Throwable $e ) {
		Digispot_Logger::error( 'Digispot AI: email report preview failed', array( 'error' => $e->getMessage() ) );
		return new WP_Error( 'digispot_report_failed', __( 'Could not build the report. Try again in a moment.', 'digispot-ai' ), array( 'status' => 500 ) );
	}
}

/** POST /reports/email/test */
function digispot_report_email_test_callback() {
	if ( get_transient( 'digispot_report_email_test_throttle' ) ) {
		return new WP_Error( 'digispot_report_test_throttled', __( 'Please wait a moment before sending another test email.', 'digispot-ai' ), array( 'status' => 429 ) );
	}
	$recipients = Digispot_Report_Email::effective_recipients();
	if ( empty( $recipients ) ) {
		return new WP_Error( 'digispot_no_recipients', __( 'Add a recipient, or set a site admin email, first.', 'digispot-ai' ), array( 'status' => 400 ) );
	}
	set_transient( 'digispot_report_email_test_throttle', true, 60 );
	try {
		$sent = Digispot_Report_Email::send( $recipients, Digispot_Report_Email::current_report() );
	} catch ( \Throwable $e ) {
		Digispot_Logger::error( 'Digispot AI: email report test failed', array( 'error' => $e->getMessage() ) );
		$sent = false;
	}
	return rest_ensure_response(
		array(
			'sent'       => $sent,
			'recipients' => count( $recipients ),
		)
	);
}
