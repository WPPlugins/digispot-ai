<?php
/**
 * REST routes for audit packs, Site health and Site health alerts
 * (namespace digispot-ai/v1):
 *
 *   GET  /seo-audit/packs                       Pack list + enabled/active state.
 *   POST /seo-audit/packs/{id}                  Toggle a pack ({enabled}).
 *   GET  /seo-audit/site-health                 Latest site-wide check result.
 *   POST /seo-audit/site-health/run             Run it now (synchronous).
 *   POST /seo-audit/site-health/{checker_id}/ignore   Acknowledge a finding.
 *   POST /seo-audit/site-health/{checker_id}/restore  Un-acknowledge it.
 *   GET  /seo-audit/alerts                      Alert settings.
 *   POST /seo-audit/alerts                      Save alert settings.
 *   POST /seo-audit/alerts/test                 Send a test email.
 *
 * All additive to the shipped /seo-audit/* surface; every route requires
 * manage_options (same gate as the Settings -> Modules REST routes these
 * pack toggles and alerts live next to).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/packs.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-checker-registry.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-site-auditor.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-site-alerts.php';

final class Digispot_Audit_Packs_Endpoint {

	const NS = 'digispot-ai/v1';

	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/seo-audit/packs',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_packs' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);

		register_rest_route(
			self::NS,
			'/seo-audit/packs/(?P<id>[a-z_]+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'toggle_pack' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'enabled' => array(
						'required'          => true,
						'type'              => 'boolean',
						'sanitize_callback' => 'rest_sanitize_boolean',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/seo-audit/site-health',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_site_health' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);

		register_rest_route(
			self::NS,
			'/seo-audit/site-health/run',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'run_site_health' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);

		register_rest_route(
			self::NS,
			'/seo-audit/site-health/(?P<checker_id>[a-z_]+)/ignore',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'ignore_finding' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);

		register_rest_route(
			self::NS,
			'/seo-audit/site-health/(?P<checker_id>[a-z_]+)/restore',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'restore_finding' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);

		register_rest_route(
			self::NS,
			'/seo-audit/site-health/(?P<checker_id>[a-z_]+)/fix',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'fix_finding' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);

		register_rest_route(
			self::NS,
			'/seo-audit/alerts',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_alerts' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'save_alerts' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
					'args'                => array(
						// Optional (has_param()-gated in save_alerts()) — but when
						// sent, must be coerced properly: an unsanitized "false"
						// string is truthy in PHP.
						'enabled' => array(
							'type'              => 'boolean',
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/seo-audit/alerts/test',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'test_alert' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
	}

	/**
	 * @return bool|WP_Error
	 */
	public static function can_manage( $request = null ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_forbidden', __( 'You must be logged in to access this endpoint.', 'digispot-ai' ), array( 'status' => 401 ) );
		}
		$route  = $request instanceof WP_REST_Request ? (string) $request->get_route() : '';
		$method = $request instanceof WP_REST_Request ? strtoupper( $request->get_method() ) : 'POST';
		// The site-health fixes change WordPress's own settings (search
		// visibility): administrators only.
		if ( preg_match( '#/site-health/[a-z_]+/fix$#', $route ) ) {
			$ok = current_user_can( 'manage_options' );
		} elseif ( 'GET' === $method ) {
			// Reading packs and site health: anyone with the SEO tools.
			$ok = class_exists( 'Digispot_Role_Manager' ) ? Digispot_Role_Manager::rest_can_use_workspace() : current_user_can( 'manage_options' );
		} else {
			// Switching packs, alerts, re-running or ignoring checks: site settings.
			$ok = class_exists( 'Digispot_Role_Manager' ) ? Digispot_Role_Manager::rest_can_manage_settings() : current_user_can( 'manage_options' );
		}
		if ( ! $ok ) {
			return new WP_Error( 'rest_forbidden', __( "You don't have permission to manage audit settings.", 'digispot-ai' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * One pack manifest entry -> its full REST row (checkers, counts, gating).
	 *
	 * @param array $pack Digispot_Audit_Packs manifest entry.
	 * @return array
	 */
	private static function pack_row( array $pack ) {
		$id       = $pack['id'];
		$registry = Digispot_Checker_Registry::instance();

		$checker_ids = array();
		$page_checks = 0;
		$site_checks = 0;
		foreach ( $registry->all() as $checker_id => $checker ) {
			if ( $checker->pack() !== $id ) {
				continue;
			}
			$checker_ids[] = $checker_id;
			if ( 'site' === $checker->scope() ) {
				$site_checks++;
			} else {
				$page_checks++;
			}
		}

		$enabled_ids    = Digispot_Audit_Packs::enabled_ids();
		$module_enabled = true;
		if ( ! empty( $pack['requires_module'] ) && function_exists( 'digispot_module_enabled' ) ) {
			$module_enabled = digispot_module_enabled( $pack['requires_module'] );
		}

		return array(
			'id'              => $id,
			'label'           => $pack['label'],
			'description'     => $pack['description'],
			'weight'          => (int) $pack['weight'],
			'enabled'         => ! empty( $enabled_ids[ $id ] ),
			'active'          => Digispot_Audit_Packs::is_active( $id ),
			'can_disable'     => ! empty( $pack['can_disable'] ),
			'requires_module' => $pack['requires_module'] ? $pack['requires_module'] : null,
			'module_enabled'  => $module_enabled,
			'checkers'        => $checker_ids,
			'page_checks'     => $page_checks,
			'site_checks'     => $site_checks,
			'available'       => count( $checker_ids ) > 0,
		);
	}

	public static function get_packs( WP_REST_Request $request ) {
		$rows = array();
		foreach ( Digispot_Audit_Packs::all() as $pack ) {
			$rows[] = self::pack_row( $pack );
		}
		return rest_ensure_response( array( 'packs' => $rows ) );
	}

	public static function toggle_pack( WP_REST_Request $request ) {
		$id   = (string) $request['id'];
		$pack = Digispot_Audit_Packs::get( $id );

		if ( ! $pack ) {
			return new WP_Error( 'digispot_pack_not_found', __( 'Unknown audit pack.', 'digispot-ai' ), array( 'status' => 404 ) );
		}

		if ( empty( $pack['can_disable'] ) ) {
			return new WP_Error( 'digispot_pack_locked', __( 'This pack is always on.', 'digispot-ai' ), array( 'status' => 400 ) );
		}

		Digispot_Audit_Packs::set_enabled( $id, (bool) $request->get_param( 'enabled' ) );

		$row         = self::pack_row( Digispot_Audit_Packs::get( $id ) );
		$row['note'] = __( 'Scores update as pages are re-checked.', 'digispot-ai' );

		return rest_ensure_response( $row );
	}

	/**
	 * @return array Shared shape for GET /seo-audit/site-health and the two write routes.
	 */
	private static function site_health_payload() {
		$latest = Digispot_Site_Auditor::latest();
		$stale  = false;

		if ( $latest ) {
			$ack = get_option( Digispot_Site_Auditor::OPTION_ACK, array() );
			$ack = is_array( $ack ) ? $ack : array();
			foreach ( $latest['results'] as &$result ) {
				$result['status'] = isset( $ack[ $result['checker_id'] ] ) ? 'ignored' : ( $result['status'] ?? 'active' );
			}
			unset( $result );

			if ( ! empty( $latest['finished_at'] ) ) {
				$finished_ts = strtotime( $latest['finished_at'] . ' UTC' );
				if ( $finished_ts ) {
					$stale = ( time() - $finished_ts ) > ( 25 * HOUR_IN_SECONDS );
				}
			}
		}

		$next_daily = wp_next_scheduled( 'digispot_site_audit_daily' );

		return array(
			'status'     => $latest ? 'ok' : 'never',
			'latest'     => $latest,
			'history'    => Digispot_Site_Auditor::history(),
			'stale'      => $stale,
			'next_daily' => $next_daily ? $next_daily : null,
		);
	}

	public static function get_site_health( WP_REST_Request $request ) {
		return rest_ensure_response( self::site_health_payload() );
	}

	public static function run_site_health( WP_REST_Request $request ) {
		$result  = ( new Digispot_Site_Auditor() )->run( 'manual' );
		$payload = self::site_health_payload();
		if ( isset( $result['note'] ) ) {
			$payload['note'] = $result['note'];
		}
		return rest_ensure_response( $payload );
	}

	/**
	 * Reject a checker_id that isn't an actual site-scope checker — this
	 * writes into digispot_site_audit_ack keyed by whatever string is passed,
	 * so an arbitrary id would otherwise sit there inertly forever (and could
	 * later collide if a future checker reuses that id).
	 *
	 * @param string $checker_id
	 * @return WP_Error|null
	 */
	private static function validate_site_checker_id( $checker_id ) {
		$site_checkers = Digispot_Checker_Registry::instance()->for_site();
		if ( ! isset( $site_checkers[ $checker_id ] ) ) {
			return new WP_Error( 'digispot_unknown_site_checker', __( 'Unknown site health check.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		return null;
	}

	public static function ignore_finding( WP_REST_Request $request ) {
		$checker_id = (string) $request['checker_id'];
		$error      = self::validate_site_checker_id( $checker_id );
		if ( $error ) {
			return $error;
		}
		Digispot_Site_Auditor::ignore( $checker_id );
		return rest_ensure_response( self::site_health_payload() );
	}

	public static function restore_finding( WP_REST_Request $request ) {
		$checker_id = (string) $request['checker_id'];
		$error      = self::validate_site_checker_id( $checker_id );
		if ( $error ) {
			return $error;
		}
		Digispot_Site_Auditor::restore( $checker_id );
		return rest_ensure_response( self::site_health_payload() );
	}

	/**
	 * Apply a site finding's own one-click fix. Never trusts the request
	 * body for the operation/params -- only the latest stored finding's
	 * data.fix.op/params (§4.4), so a caller can't smuggle an arbitrary
	 * whitelisted op through this route. manage_options is already the
	 * route's own permission_callback (can_manage()) -- the same gate the
	 * spec calls for on set_search_visibility.
	 */
	public static function fix_finding( WP_REST_Request $request ) {
		$checker_id = (string) $request['checker_id'];
		$error      = self::validate_site_checker_id( $checker_id );
		if ( $error ) {
			return $error;
		}

		$latest = Digispot_Site_Auditor::latest();
		$finding = null;
		foreach ( (array) ( $latest['results'] ?? array() ) as $result ) {
			if ( ( $result['checker_id'] ?? '' ) === $checker_id ) {
				$finding = $result;
			}
		}

		$fix = is_array( $finding['data']['fix'] ?? null ) ? $finding['data']['fix'] : null;
		$op  = $fix['op'] ?? '';
		if ( ! $fix || '' === $op ) {
			return new WP_Error(
				'digispot_no_site_fix',
				__( 'This finding has no one-click fix.', 'digispot-ai' ),
				array( 'status' => 400 )
			);
		}

		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fix-executor.php';
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fixplan-builder.php';

		$entry  = Digispot_FixPlan_Builder::fix_for_site_op( $op, is_array( $fix['params'] ?? null ) ? $fix['params'] : array() );
		$signed = Digispot_FixPlan_Builder::build_and_sign( array( $entry ) );
		$plan   = Digispot_FixPlan::from_array( $signed );

		if ( is_wp_error( $plan ) ) {
			$plan->add_data( array( 'status' => 422 ) );
			return $plan;
		}

		$outcome = ( new Digispot_Fix_Executor() )->execute_plan( $plan, false );
		$result  = $outcome['results'][0] ?? array( 'status' => 'failed', 'message' => '' );
		$applied = 'applied' === ( $result['status'] ?? '' );

		if ( ! $applied ) {
			return new WP_Error(
				'digispot_site_fix_failed',
				$result['message'] ?: __( "Couldn't apply this fix.", 'digispot-ai' ),
				array( 'status' => 500 )
			);
		}

		// A fix must always show its own result, not a same-minute lock
		// hit (60s dedupe exists for a user's rapid double-click, not for
		// this deliberate, single, server-initiated re-check).
		delete_transient( Digispot_Site_Auditor::LOCK_TRANSIENT );
		( new Digispot_Site_Auditor() )->run( 'manual' );

		return rest_ensure_response( array(
			'applied'     => true,
			'message'     => $result['message'],
			'site_health' => self::site_health_payload(),
		) );
	}

	public static function get_alerts( WP_REST_Request $request ) {
		$settings     = Digispot_Site_Alerts::settings();
		$last_sent_at = null;
		if ( ! empty( $settings['sent'] ) ) {
			$last_sent_at = gmdate( 'Y-m-d H:i:s', max( $settings['sent'] ) );
		}

		return rest_ensure_response( array(
			'enabled'              => $settings['enabled'],
			'recipients'           => $settings['recipients'],
			'effective_recipients' => Digispot_Site_Alerts::effective_recipients(),
			'last_sent_at'         => $last_sent_at,
		) );
	}

	public static function save_alerts( WP_REST_Request $request ) {
		$current = Digispot_Site_Alerts::settings();

		$enabled    = $request->has_param( 'enabled' ) ? (bool) $request->get_param( 'enabled' ) : $current['enabled'];
		$recipients = $request->has_param( 'recipients' ) ? $request->get_param( 'recipients' ) : $current['recipients'];
		$recipients = is_array( $recipients ) ? $recipients : array();

		if ( count( $recipients ) > Digispot_Site_Alerts::MAX_RECIPIENTS ) {
			return new WP_Error(
				'digispot_too_many_recipients',
				/* translators: %d: maximum number of recipients */
				sprintf( __( 'Up to %d recipients.', 'digispot-ai' ), Digispot_Site_Alerts::MAX_RECIPIENTS ),
				array( 'status' => 400 )
			);
		}

		$clean = array();
		foreach ( $recipients as $recipient ) {
			$recipient = sanitize_email( (string) $recipient );
			if ( '' === $recipient || ! is_email( $recipient ) ) {
				return new WP_Error(
					'digispot_invalid_email',
					/* translators: %s: the email address that was entered */
					sprintf( __( '"%s" is not a valid email address.', 'digispot-ai' ), $recipient ),
					array( 'status' => 400 )
				);
			}
			$clean[] = $recipient;
		}

		Digispot_Site_Alerts::save( $enabled, $clean );

		return self::get_alerts( $request );
	}

	const TEST_ALERT_THROTTLE_SECONDS = 60;

	public static function test_alert( WP_REST_Request $request ) {
		// Per-site throttle (not per-user) — a test email is a real wp_mail
		// send, so a repeated click/retry storm must not spam the recipient.
		if ( get_transient( 'digispot_site_alert_test_throttle' ) ) {
			return new WP_Error(
				'digispot_test_alert_throttled',
				__( 'Please wait a moment before sending another test email.', 'digispot-ai' ),
				array( 'status' => 429 )
			);
		}

		$recipients = Digispot_Site_Alerts::effective_recipients();
		if ( empty( $recipients ) ) {
			return new WP_Error( 'digispot_no_recipients', __( 'Add a recipient, or set a site admin email, first.', 'digispot-ai' ), array( 'status' => 400 ) );
		}

		set_transient( 'digispot_site_alert_test_throttle', true, self::TEST_ALERT_THROTTLE_SECONDS );

		$sent = Digispot_Site_Alerts::send_test( $recipients );

		return rest_ensure_response( array( 'sent' => $sent ) );
	}
}
