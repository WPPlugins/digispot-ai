<?php
/**
 * AI Agent (MCP) — connect Claude, Cursor and other MCP clients safely.
 *
 * Routes (namespace digispot-ai/v1, manage_options; the ones that change
 * anything also refuse application passwords — digispot_mcp_owner_permission()):
 *   GET    /mcp/status           → readiness checks, timed access state, data groups + tools
 *   POST   /mcp/access           → {action:on, hours} | {action:off} | {scope} | {group, enabled}
 *   GET    /mcp/activity         → recent MCP calls + connected agents (30-day log)
 *   DELETE /mcp/agents/{uuid}    → revoke an agent's application password (?user_id=)
 *   GET    /mcp/auth-probe       → did an Authorization header reach PHP? (hosts often strip it)
 *   GET    /mcp/guard            → guardrail settings + every registered ability (source, read/write, denied)
 *   POST   /mcp/guard            → partial guardrail settings update
 *   POST   /mcp/agents/{key}/pause → {paused} pause or resume one agent (app-password uuid or user-{id})
 *   POST   /mcp/agents/{uuid}/level → {level} read | suggest | write for one application password
 *   GET    /mcp/approvals        → queued agent writes (?status=, or ?post_id= pending for one page)
 *   POST   /mcp/approvals/{id}   → {decision: approve|reject}; approve runs the write as you
 *   POST   /mcp/apps/{grant}/level → {level: read|suggest|write} what a connected app may do
 *
 * Everything here is gated by the `ai_agents` module (Settings → Modules, on by default).
 *
 * Abilities are listed from the registry, so a module that registers
 * `digispot/*` abilities shows up here without changes to this file.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-agent-credential.php';
require_once __DIR__ . '/class-mcp-oauth-store.php';
require_once __DIR__ . '/class-mcp-oauth.php';
require_once __DIR__ . '/class-mcp-access.php';
require_once __DIR__ . '/class-agent-guard.php';
require_once __DIR__ . '/class-agent-approvals.php';
require_once dirname( __DIR__ ) . '/abilities/class-content-change-check.php';
require_once dirname( __DIR__ ) . '/abilities/class-page-inspector.php';
require_once dirname( __DIR__ ) . '/abilities/class-data-abilities.php';
require_once dirname( __DIR__ ) . '/abilities/class-seo-write-abilities.php';
require_once dirname( __DIR__ ) . '/abilities/class-graph-abilities.php';
require_once dirname( __DIR__ ) . '/abilities/class-seo-playbooks.php';
require_once dirname( __DIR__ ) . '/core/module-helpers.php';

// Agent accounts stay MCP-only whether or not the module is on.
Digispot_Mcp_Access::init_account_rules();

// The classes stay loaded (activation, the crawl log and the agent-account
// helper read them). With the ai_agents module off nothing else is hooked: no
// abilities, no MCP gate or activity log, no /mcp routes.
if ( ! digispot_module_enabled( 'ai_agents' ) ) {
	return;
}
Digispot_Mcp_Access::init();
Digispot_Mcp_OAuth::init();
Digispot_Agent_Guard::init();
Digispot_Agent_Approvals::init();
Digispot_Data_Abilities::init();
Digispot_Seo_Write_Abilities::init();
Digispot_Graph_Abilities::init();
Digispot_Seo_Playbooks::init();

add_action(
	'rest_api_init',
	function () {
		$admin = static function () {
			return current_user_can( 'manage_options' );
		};
		$owner = 'digispot_mcp_owner_permission';
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/status',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => 'digispot_mcp_status_callback',
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/access',
			array(
				'methods'             => 'POST',
				'permission_callback' => $owner,
				'callback'            => 'digispot_mcp_access_callback',
				'args'                => array(
					'action'  => array( 'type' => 'string', 'enum' => array( 'on', 'off' ) ),
					'hours'   => array( 'type' => 'integer', 'enum' => Digispot_Mcp_Access::ALLOWED_HOURS ),
					'scope'   => array( 'type' => 'string', 'enum' => array( 'all', 'digispot' ) ),
					'group'   => array( 'type' => 'string', 'pattern' => '^digispot-[a-z0-9-]+$', 'maxLength' => 60 ),
					'enabled' => array( 'type' => 'boolean' ),
					'local_testing' => array( 'type' => 'boolean' ),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/activity',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => static function ( $request ) {
					return rest_ensure_response(
						array(
							'agents'         => Digispot_Mcp_Access::agents(),
							'apps'           => Digispot_Mcp_Access::oauth_apps(),
							'calls'          => Digispot_Mcp_Access::recent( (int) $request->get_param( 'limit' ) ),
							'retention_days' => Digispot_Mcp_Access::RETENTION,
						)
					);
				},
				'args'                => array(
					'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50 ),
				),
			)
		);
		// Creating, re-keying and promoting agent accounts needs an administrator
		// signed in to wp-admin: an agent holding an application password must not
		// mint itself a fresh credential that outlives revoking the one it has.
		$manage_agents = static function () {
			if ( ! current_user_can( 'create_users' ) ) {
				return false;
			}
			return digispot_mcp_owner_permission();
		};
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/agent-user/(?P<id>\d+)',
			array(
				'methods'             => 'DELETE',
				'permission_callback' => static function () use ( $manage_agents ) {
					return current_user_can( 'delete_users' ) ? $manage_agents() : false;
				},
				'callback'            => static function ( $request ) {
					$result = Digispot_Mcp_Access::delete_agent_user( (int) $request['id'] );
					return is_wp_error( $result ) ? $result : rest_ensure_response( array( 'accounts' => Digispot_Mcp_Access::agent_accounts() ) );
				},
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/agent-user',
			array(
				'methods'             => 'GET',
				'permission_callback' => $manage_agents,
				'callback'            => static function () {
					return rest_ensure_response( array( 'accounts' => Digispot_Mcp_Access::agent_accounts() ) );
				},
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/agent-user',
			array(
				'methods'             => 'POST',
				'permission_callback' => $manage_agents,
				'callback'            => static function ( $request ) {
					$result = Digispot_Mcp_Access::create_agent_user( (string) $request->get_param( 'name' ), (string) $request->get_param( 'access' ) );
					return is_wp_error( $result ) ? $result : rest_ensure_response( array( 'success' => true ) + $result );
				},
				'args'                => array(
					'name'   => array( 'type' => 'string', 'maxLength' => 60 ),
					'access' => array( 'type' => 'string', 'enum' => array_keys( Digispot_Mcp_Access::AGENT_ACCESS ), 'default' => 'seo' ),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/agent-user/(?P<id>\d+)/password',
			array(
				'methods'             => 'POST',
				'permission_callback' => $manage_agents,
				'callback'            => static function ( $request ) {
					$result = Digispot_Mcp_Access::new_agent_password( (int) $request['id'], (string) $request->get_param( 'name' ) );
					return is_wp_error( $result ) ? $result : rest_ensure_response( array( 'success' => true ) + $result );
				},
				'args'                => array(
					'name' => array( 'type' => 'string', 'maxLength' => 60 ),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/agent-user/(?P<id>\d+)/access',
			array(
				'methods'             => 'POST',
				'permission_callback' => $manage_agents,
				'callback'            => static function ( $request ) {
					$result = Digispot_Mcp_Access::set_agent_access( (int) $request['id'], (string) $request->get_param( 'access' ) );
					return is_wp_error( $result ) ? $result : rest_ensure_response( array( 'accounts' => Digispot_Mcp_Access::agent_accounts() ) );
				},
				'args'                => array(
					'access' => array( 'type' => 'string', 'enum' => array_keys( Digispot_Mcp_Access::AGENT_ACCESS ), 'required' => true ),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/activity/export',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => static function () {
					return rest_ensure_response(
						array(
							'filename' => 'digispot-agent-activity-' . gmdate( 'Y-m-d' ) . '.csv',
							'csv'      => Digispot_Mcp_Access::export_csv(),
						)
					);
				},
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/agents/(?P<uuid>[a-f0-9-]{36})',
			array(
				'methods'             => 'DELETE',
				'permission_callback' => $owner,
				'callback'            => static function ( $request ) {
					if ( ! Digispot_Mcp_Access::revoke( (int) $request->get_param( 'user_id' ), (string) $request['uuid'] ) ) {
						return new WP_Error( 'digispot_mcp_revoke_failed', __( 'That application password could not be revoked. It may already be gone.', 'digispot-ai' ), array( 'status' => 400 ) );
					}
					return rest_ensure_response( array( 'revoked' => true ) );
				},
				'args'                => array(
					'user_id' => array( 'type' => 'integer', 'minimum' => 1, 'required' => true ),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/guard',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $admin,
					'callback'            => 'digispot_mcp_guard_payload',
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => $owner,
					'callback'            => static function ( $request ) {
						$patch = array_intersect_key( (array) $request->get_json_params(), Digispot_Agent_Guard::defaults() );
						Digispot_Agent_Guard::update( $patch );
						return digispot_mcp_guard_payload();
					},
					'args'                => array(
						'default_level'   => array( 'type' => 'string', 'enum' => Digispot_Agent_Guard::LEVELS ),
						'hold_new_network' => array( 'type' => 'boolean' ),
						'hourly_limit'    => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 10000 ),
						'daily_limit'     => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 10000 ),
						'deny'            => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'maxLength' => 160 ), 'maxItems' => 500 ),
						'protect_core'    => array( 'type' => 'boolean' ),
						'protected_ids'   => array( 'type' => 'array', 'items' => array( 'type' => 'integer', 'minimum' => 1 ), 'maxItems' => 500 ),
						'protected_types' => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'maxLength' => 20 ), 'maxItems' => 50 ),
						'mask_ip'         => array( 'type' => 'boolean' ),
						'cloudflare'      => array( 'type' => 'boolean' ),
						'trusted_proxies' => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'maxLength' => 64 ), 'maxItems' => 50 ),
						'alerts'          => array(
							'type'       => 'object',
							'properties' => array(
								'enabled' => array( 'type' => 'boolean' ),
								'email'   => array( 'type' => 'string', 'maxLength' => 200 ),
							),
						),
					),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/agents/(?P<key>[a-f0-9-]{36}|user-\d+)/pause',
			array(
				'methods'             => 'POST',
				'permission_callback' => $owner,
				'callback'            => static function ( $request ) {
					if ( ! Digispot_Agent_Guard::set_paused( (string) $request['key'], (bool) $request->get_param( 'paused' ) ) ) {
						return new WP_Error( 'digispot_mcp_bad_agent', __( 'Unknown agent.', 'digispot-ai' ), array( 'status' => 400 ) );
					}
					return rest_ensure_response( array( 'paused' => Digispot_Agent_Guard::is_paused( Digispot_Agent_Guard::clean_key( (string) $request['key'] ) ) ) );
				},
				'args'                => array(
					'paused' => array( 'type' => 'boolean', 'required' => true ),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/agents/(?P<key>[a-f0-9-]{36})/level',
			array(
				'methods'             => 'POST',
				'permission_callback' => $owner,
				'callback'            => static function ( $request ) {
					if ( ! Digispot_Agent_Guard::set_level( (string) $request['key'], (string) $request->get_param( 'level' ) ) ) {
						return new WP_Error( 'digispot_mcp_bad_agent', __( 'Unknown agent.', 'digispot-ai' ), array( 'status' => 400 ) );
					}
					return rest_ensure_response( array( 'level' => Digispot_Agent_Guard::level_for( (string) $request['key'] ) ) );
				},
				'args'                => array(
					'level' => array( 'type' => 'string', 'enum' => array( 'read', 'suggest', 'write' ), 'required' => true ),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/approvals',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => static function ( $request ) {
					$post_id = (int) $request->get_param( 'post_id' );
					$count_only = rest_sanitize_boolean( $request->get_param( 'count_only' ) );
					return rest_ensure_response(
						array(
							// post_id: the editor panel's "AI suggestions waiting for you" (pending, this page only).
							'items'   => $count_only ? array() : ( $post_id ? Digispot_Agent_Approvals::pending_for_post( $post_id ) : Digispot_Agent_Approvals::items( (string) $request->get_param( 'status' ) ) ),
							'pending' => Digispot_Agent_Approvals::pending_count(),
						)
					);
				},
				'args'                => array(
					'status'  => array( 'type' => 'string', 'enum' => array_merge( array( '' ), Digispot_Agent_Approvals::STATUSES ), 'default' => '' ),
					'post_id' => array( 'type' => 'integer', 'minimum' => 0, 'default' => 0 ),
					'count_only' => array( 'type' => 'boolean', 'default' => false ),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/approvals/(?P<id>\d+)',
			array(
				'methods'             => 'POST',
				'permission_callback' => $owner,
				'callback'            => static function ( $request ) {
					$result = Digispot_Agent_Approvals::decide( (int) $request['id'], (string) $request->get_param( 'decision' ) );
					return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
				},
				'args'                => array(
					'decision' => array( 'type' => 'string', 'enum' => array( 'approve', 'reject' ), 'required' => true ),
				),
			)
		);
		// What a connected app (sign-in or API token) may do: read only, suggest, or make changes.
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/apps/(?P<grant_id>[a-f0-9-]{36})/level',
			array(
				'methods'             => 'POST',
				'permission_callback' => $owner,
				'callback'            => static function ( $request ) {
					if ( ! Digispot_Mcp_OAuth_Store::set_level( (string) $request['grant_id'], (string) $request->get_param( 'level' ) ) ) {
						return new WP_Error( 'digispot_app_missing', __( 'That app is not connected any more.', 'digispot-ai' ), array( 'status' => 404 ) );
					}
					return rest_ensure_response( array( 'level' => Digispot_Mcp_OAuth_Store::level( (array) Digispot_Mcp_OAuth_Store::grant( (string) $request['grant_id'] ) ) ) );
				},
				'args'                => array(
					'level' => array( 'type' => 'string', 'enum' => Digispot_Mcp_OAuth_Store::LEVELS, 'required' => true ),
				),
			)
		);
		// API tokens for apps that cannot open a browser (OpenAI API, n8n, scripts).
		// Shown once; listed and revoked with the connected apps.
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/api-tokens',
			array(
				'methods'             => 'POST',
				'permission_callback' => $owner,
				'callback'            => static function ( $request ) {
					$result = Digispot_Mcp_Access::create_api_token(
						(string) $request->get_param( 'name' ),
						(string) $request->get_param( 'access' ),
						(int) $request->get_param( 'lifetime' ),
						(string) $request->get_param( 'account_access' )
					);
					return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
				},
				'args'                => array(
					'name'           => array( 'type' => 'string', 'maxLength' => 60, 'default' => '' ),
					'access'         => array( 'type' => 'string', 'enum' => Digispot_Mcp_OAuth_Store::LEVELS, 'default' => 'suggest' ),
					'account_access' => array( 'type' => 'string', 'enum' => array( 'seo', 'admin' ), 'default' => 'seo' ),
					'lifetime'       => array( 'type' => 'integer', 'enum' => Digispot_Mcp_OAuth_Store::LIFETIMES, 'default' => 2592000 ),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/mcp/auth-probe',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => static function () {
					// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- presence check only.
					$seen = ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) || ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) || ! empty( $_SERVER['PHP_AUTH_USER'] );
					return rest_ensure_response( array( 'header' => $seen ) );
				},
			)
		);
	}
);

/**
 * Permission for the routes that change AI agent access, guardrails,
 * approvals and agent credentials: an administrator, signed in to wp-admin.
 * An application password is refused even for an administrator, so an agent
 * holding one cannot reopen its own access, approve its own queued changes,
 * resume itself or loosen its guardrails.
 *
 * @return true|false|WP_Error
 */
function digispot_mcp_owner_permission() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return false;
	}
	// An application password or an OAuth grant: either way an agent, never the owner.
	if ( Digispot_Agent_Credential::is_set() ) {
		return new WP_Error( 'digispot_mcp_owner_only', __( 'AI agent access and guardrails can be changed only from Digispot AI → AI Agent (MCP) in wp-admin, not with an application password.', 'digispot-ai' ), array( 'status' => 403 ) );
	}
	return true;
}

/**
 * Digispot abilities grouped by category, in registration order.
 *
 * @return array<int, array{id: string, label: string, description: string, tools: array}>
 */
function digispot_mcp_ability_groups() {
	if ( ! function_exists( 'wp_get_abilities' ) ) {
		return array();
	}
	$groups = array();
	foreach ( (array) wp_get_abilities() as $ability ) {
		if ( ! is_object( $ability ) || ! method_exists( $ability, 'get_name' ) ) {
			continue;
		}
		$name = (string) $ability->get_name();
		if ( ! Digispot_Mcp_Access::is_ours( $name ) ) {
			continue;
		}
		$cat = (string) $ability->get_category();
		if ( ! isset( $groups[ $cat ] ) ) {
			$category       = function_exists( 'wp_get_ability_category' ) ? wp_get_ability_category( $cat ) : null;
			$groups[ $cat ] = array(
				'id'          => $cat,
				'label'       => $category && method_exists( $category, 'get_label' ) ? (string) $category->get_label() : $cat,
				'description' => $category && method_exists( $category, 'get_description' ) ? (string) $category->get_description() : '',
				'enabled'     => Digispot_Mcp_Access::group_enabled( $cat ),
				'source'      => 'ready',
				'tools'       => array(),
			);
		}
		$annotations               = (array) ( $ability->get_meta()['annotations'] ?? array() );
		$groups[ $cat ]['tools'][] = array(
			'name'        => $name,
			'label'       => (string) $ability->get_label(),
			'description' => (string) $ability->get_description(),
			'readonly'    => ! empty( $annotations['readonly'] ),
		);
	}
	// Data source state, so the owner sees which groups have data behind them.
	if ( isset( $groups['digispot-search-console'] ) || isset( $groups['digispot-analytics'] ) ) {
		$google = rest_do_request( new WP_REST_Request( 'GET', '/digispot-ai/v1/google/connection-status' ) );
		$g      = $google->is_error() ? array() : (array) $google->get_data();
		foreach ( array( 'digispot-search-console' => 'gsc', 'digispot-analytics' => 'analytics' ) as $cat => $key ) {
			if ( isset( $groups[ $cat ] ) ) {
				$groups[ $cat ]['source'] = ! empty( $g[ $key ] ) ? 'ready' : ( ! empty( $g[ $key . '_oauth' ] ) ? 'reconnect' : 'not_connected' );
			}
		}
	}
	return array_values( $groups );
}

/**
 * GET /mcp/guard: guardrail settings, the ability catalogue and what the
 * protected-content defaults resolve to.
 *
 * @return WP_REST_Response
 */
function digispot_mcp_guard_payload() {
	$core = array();
	foreach ( array( 'page_on_front', 'wp_page_for_privacy_policy' ) as $option ) {
		$id = (int) get_option( $option );
		if ( $id && get_post( $id ) ) {
			$core[] = array(
				'id'    => $id,
				'title' => get_the_title( $id ),
			);
		}
	}
	$types = array();
	foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
		$types[] = array(
			'name'  => $type->name,
			'label' => $type->labels->name,
		);
	}
	return rest_ensure_response(
		array(
			'settings'    => Digispot_Agent_Guard::settings(),
			'abilities'   => Digispot_Agent_Guard::catalogue(),
			'core_pages'  => $core,
			'post_types'  => $types,
			'admin_email' => (string) get_option( 'admin_email' ),
		)
	);
}

/** Timed access state for the UI. */
function digispot_mcp_access_payload() {
	$s       = Digispot_Mcp_Access::state();
	$u       = $s['by'] ? get_userdata( $s['by'] ) : false;
	$forever = Digispot_Mcp_Access::is_forever();
	return array(
		'on'           => Digispot_Mcp_Access::is_on(),
		// On until the owner turns it off: no end time, no countdown.
		'forever'      => $forever,
		'until'        => ! $forever && $s['until'] > time() ? gmdate( 'c', $s['until'] ) : null,
		// Seconds left by the server's clock; the UI counts down from this, so a
		// wrong browser clock can never show access as off while it is on.
		'remaining'    => $forever ? null : max( 0, $s['until'] - time() ),
		'turned_on_by' => $u ? $u->display_name : '',
		'scope'        => $s['scope'],
		'hours'        => Digispot_Mcp_Access::ALLOWED_HOURS,
	);
}

/**
 * GET /mcp/status: what an MCP client needs to connect, checked live.
 *
 * @return WP_REST_Response
 */
function digispot_mcp_status_callback() {
	global $wp_version;
	$user = wp_get_current_user();
	return rest_ensure_response(
		array(
			'wp_version'      => $wp_version,
			'environment'     => function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production',
			'abilities_api'   => function_exists( 'wp_register_ability' ),
			'guard_hooks'     => class_exists( 'Digispot_Agent_Guard' ) && Digispot_Agent_Guard::core_runs_guard_hooks(),
			// What a new connection may do unless the owner picks otherwise (read | suggest | write).
			'default_level'   => Digispot_Agent_Guard::settings()['default_level'],
			'adapter_active'  => class_exists( 'WP\\MCP\\Core\\McpAdapter' ),
			'app_passwords'   => function_exists( 'wp_is_application_passwords_available' ) && wp_is_application_passwords_available(),
			'https'           => is_ssl() || 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ),
			'local'           => Digispot_Mcp_Access::is_local_host(),
			'local_testing'   => Digispot_Mcp_Access::local_testing_active(),
			'access'          => digispot_mcp_access_payload(),
			'approvals'       => Digispot_Agent_Approvals::pending_count(),
			'agent_accounts'  => Digispot_Mcp_Access::agent_accounts(),
			'groups'          => digispot_mcp_ability_groups(),
			'endpoint'        => Digispot_Mcp_Access::endpoint(),
			// One-URL sign-in: the URL to paste, and how apps discover the sign-in
			// (site = this site's /.well-known; broker = wordpress.digispot.ai republishes it).
			'oauth'           => array(
				'url'         => Digispot_Mcp_OAuth::resource(),
				'issuer_mode' => Digispot_Mcp_OAuth::issuer_mode(),
				'apps'        => count( Digispot_Mcp_Access::oauth_apps() ),
			),
			'site_name'       => get_bloginfo( 'name' ),
			'username'        => $user ? $user->user_login : '',
			'profile_url'     => admin_url( 'profile.php#application-passwords-section' ),
			'new_user_url'    => admin_url( 'user-new.php' ),
			'update_core_url' => current_user_can( 'update_core' ) ? admin_url( 'update-core.php' ) : '',
			'adapter_url'     => 'https://wordpress.org/plugins/mcp-adapter/',
		) + digispot_mcp_adapter_setup()
	);
}

/**
 * Where the MCP Adapter stands, plus the one-click links to fix it.
 *
 * adapter_state: active | broken (active but its code did not load, e.g. the
 * GitHub source zip without vendor/) | inactive | missing. The links are empty
 * when the current user may not install or activate plugins.
 *
 * @return array{adapter_state: string, install_url: string, activate_url: string, plugins_url: string}
 */
function digispot_mcp_adapter_setup() {
	$out = array(
		'adapter_state' => 'missing',
		'install_url'   => '',
		'activate_url'  => '',
		'plugins_url'   => current_user_can( 'activate_plugins' ) ? admin_url( 'plugins.php?s=mcp-adapter' ) : '',
	);
	if ( class_exists( 'WP\\MCP\\Core\\McpAdapter' ) ) {
		$out['adapter_state'] = 'active';
		return $out;
	}
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$file = '';
	foreach ( array_keys( get_plugins() ) as $candidate ) {
		if ( 'mcp-adapter.php' === basename( $candidate ) ) {
			$file = $candidate;
			break;
		}
	}
	$install = '';
	if ( current_user_can( 'install_plugins' ) ) {
		// Plugins are installed from the network admin on multisite.
		$base    = is_multisite() ? network_admin_url( 'update.php' ) : admin_url( 'update.php' );
		$install = add_query_arg(
			array(
				'action'   => 'install-plugin',
				'plugin'   => 'mcp-adapter',
				'_wpnonce' => wp_create_nonce( 'install-plugin_mcp-adapter' ),
			),
			$base
		);
	}
	if ( '' === $file ) {
		$out['install_url'] = $install;
		return $out;
	}
	if ( is_plugin_active( $file ) || is_plugin_active_for_network( $file ) ) {
		$out['adapter_state'] = 'broken';
		$out['install_url']   = $install;
		return $out;
	}
	$out['adapter_state'] = 'inactive';
	if ( current_user_can( 'activate_plugin', $file ) ) {
		$out['activate_url'] = add_query_arg(
			array(
				'action'   => 'activate',
				'plugin'   => rawurlencode( $file ),
				'_wpnonce' => wp_create_nonce( 'activate-plugin_' . $file ),
			),
			admin_url( 'plugins.php' )
		);
	}
	return $out;
}

/**
 * POST /mcp/access.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function digispot_mcp_access_callback( $request ) {
	$action = (string) $request->get_param( 'action' );
	if ( 'on' === $action && ! Digispot_Mcp_Access::turn_on( (int) $request->get_param( 'hours' ) ) ) {
		return new WP_Error( 'digispot_mcp_bad_hours', __( 'Choose how long to allow access.', 'digispot-ai' ), array( 'status' => 400 ) );
	}
	if ( 'off' === $action ) {
		Digispot_Mcp_Access::turn_off();
	}
	if ( null !== $request->get_param( 'scope' ) ) {
		Digispot_Mcp_Access::set_scope( (string) $request->get_param( 'scope' ) );
	}
	if ( null !== $request->get_param( 'local_testing' ) ) {
		Digispot_Mcp_Access::set_local_testing( (bool) $request->get_param( 'local_testing' ) );
	}
	if ( null !== $request->get_param( 'group' ) ) {
		Digispot_Mcp_Access::set_group( (string) $request->get_param( 'group' ), (bool) $request->get_param( 'enabled' ) );
	}
	return rest_ensure_response( array( 'access' => digispot_mcp_access_payload(), 'groups' => Digispot_Mcp_Access::state()['groups'] ) );
}
