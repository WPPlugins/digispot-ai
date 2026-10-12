<?php
/**
 * Digispot_Site_Alerts
 *
 * Optional email alert (off by default, wp_mail only) when Digispot_Site_Auditor
 * finds a critical site-wide issue. Piggybacks the site audit's own
 * digispot_site_audit_complete action — no cron of its own (R9).
 *
 * A per-finding cooldown, opt-in, plain-text email — "new" is derived from
 * any critical site finding rather than a hard-coded check list, and there
 * is no Slack integration.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Site_Alerts {

	const OPTION         = 'digispot_site_alerts';
	const COOLDOWN_DAYS  = 7;
	const MAX_RECIPIENTS = 5;

	/**
	 * Hook the site-audit-complete action. Called once from init_seo_audit()
	 * (module-gated) — the option itself defaults to disabled, so an
	 * un-opted-in site pays only the cost of one hook registration.
	 */
	public static function init() {
		add_action( 'digispot_site_audit_complete', array( __CLASS__, 'on_site_audit_complete' ), 10, 2 );
	}

	/**
	 * @return array{enabled:bool,recipients:string[],sent:array<string,int>}
	 */
	public static function settings() {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'enabled'    => ! empty( $stored['enabled'] ),
			'recipients' => isset( $stored['recipients'] ) && is_array( $stored['recipients'] ) ? array_values( $stored['recipients'] ) : array(),
			'sent'       => isset( $stored['sent'] ) && is_array( $stored['sent'] ) ? $stored['sent'] : array(),
		);
	}

	/**
	 * Configured recipients, or the site admin email when none are set.
	 *
	 * @return string[]
	 */
	public static function effective_recipients() {
		$settings = self::settings();
		if ( ! empty( $settings['recipients'] ) ) {
			return $settings['recipients'];
		}
		$admin = get_option( 'admin_email' );
		return $admin ? array( $admin ) : array();
	}

	/**
	 * @param bool     $enabled
	 * @param string[] $recipients Already-validated email addresses.
	 * @return array Updated settings (see settings()).
	 */
	public static function save( $enabled, array $recipients ) {
		$settings              = self::settings();
		$settings['enabled']   = (bool) $enabled;
		$settings['recipients'] = array_slice( array_values( array_unique( $recipients ) ), 0, self::MAX_RECIPIENTS );
		update_option( self::OPTION, $settings, true );
		return $settings;
	}

	/**
	 * digispot_site_audit_complete handler: one email per newly-critical
	 * finding (cooldown COOLDOWN_DAYS per finding, so a finding that stays
	 * broken across daily runs doesn't spam the inbox).
	 *
	 * @param array      $stored   The just-stored site-audit snapshot.
	 * @param array|null $previous Unused — cooldown is tracked per finding, not per-run diff.
	 */
	public static function on_site_audit_complete( $stored, $previous ) {
		$settings = self::settings();
		if ( empty( $settings['enabled'] ) ) {
			return;
		}

		$recipients = self::effective_recipients();
		if ( empty( $recipients ) ) {
			return;
		}

		$now          = time();
		$sent         = $settings['sent'];
		$new_findings = array();

		foreach ( (array) $stored['results'] as $result ) {
			if ( 'critical' !== ( $result['severity'] ?? '' ) ) {
				continue;
			}
			if ( 'active' !== ( $result['status'] ?? 'active' ) ) {
				continue; // ignored/acknowledged findings don't alert.
			}
			$checker_id = $result['checker_id'];
			$last_sent  = isset( $sent[ $checker_id ] ) ? (int) $sent[ $checker_id ] : 0;
			if ( $last_sent && ( $now - $last_sent ) < self::COOLDOWN_DAYS * DAY_IN_SECONDS ) {
				continue;
			}
			$new_findings[] = $result;
		}

		if ( empty( $new_findings ) ) {
			return;
		}

		if ( self::send( $recipients, $new_findings ) ) {
			foreach ( $new_findings as $result ) {
				$sent[ $result['checker_id'] ] = $now;
			}
			$settings['sent'] = $sent;
			update_option( self::OPTION, $settings, true );
		}
	}

	/**
	 * @return string 'text/plain' — used as a wp_mail_content_type filter callback.
	 */
	public static function plain_text_content_type() {
		return 'text/plain';
	}

	/**
	 * @param string[] $recipients
	 * @param array    $findings
	 * @return bool
	 */
	private static function send( array $recipients, array $findings ) {
		$count   = count( $findings );
		$subject = sprintf(
			/* translators: 1: site name, 2: number of issues */
			_n( '[%1$s] %2$d site-wide SEO issue needs attention', '[%1$s] %2$d site-wide SEO issues need attention', $count, 'digispot-ai' ),
			get_bloginfo( 'name' ),
			$count
		);

		$lines = array();
		foreach ( $findings as $finding ) {
			$line = '- ' . $finding['message'];
			if ( ! empty( $finding['recommendation'] ) ) {
				$line .= ' ' . $finding['recommendation'];
			}
			$lines[] = $line;
		}

		$body = implode( "\n", $lines )
			. "\n\n" . admin_url( 'admin.php?page=digispot-ai' )
			. "\n\n" . __( 'Turn these emails off: Settings -> Modules -> Audit alerts', 'digispot-ai' );

		add_filter( 'wp_mail_content_type', array( __CLASS__, 'plain_text_content_type' ) );
		$sent = wp_mail( $recipients, $subject, $body );
		remove_filter( 'wp_mail_content_type', array( __CLASS__, 'plain_text_content_type' ) );

		if ( ! $sent ) {
			Digispot_Logger::error( 'Digispot AI: site alert email failed to send', array( 'recipients' => $recipients ) );
		}

		return (bool) $sent;
	}

	/**
	 * Send a one-off test email (Settings -> Modules -> Audit alerts -> Send test).
	 *
	 * @param string[] $recipients
	 * @return bool
	 */
	public static function send_test( array $recipients ) {
		/* translators: %s: site name */
		$subject = sprintf( __( '[%s] Digispot AI test alert', 'digispot-ai' ), get_bloginfo( 'name' ) );
		$body    = __( "This is a test of Digispot AI's site setup alert email.", 'digispot-ai' )
			. "\n\n" . __( 'Turn these emails off: Settings -> Modules -> Audit alerts', 'digispot-ai' );

		add_filter( 'wp_mail_content_type', array( __CLASS__, 'plain_text_content_type' ) );
		$sent = wp_mail( $recipients, $subject, $body );
		remove_filter( 'wp_mail_content_type', array( __CLASS__, 'plain_text_content_type' ) );

		if ( ! $sent ) {
			Digispot_Logger::error( 'Digispot AI: test alert email failed to send', array( 'recipients' => $recipients ) );
		}

		return (bool) $sent;
	}
}
