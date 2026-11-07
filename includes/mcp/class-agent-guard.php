<?php
/**
 * AI agent guardrails: per-agent pause, ability deny list, protected content,
 * write rate limits, the "needs approval" decision and email alerts.
 *
 * Runs only in an agent context — a request authenticated with an
 * application password, an MCP Adapter request, or WP-CLI (the adapter's
 * STDIO transport) — so the admin screens are never affected.
 *
 * Order for every ability call (any plugin), via wp_pre_execute_ability:
 *   access on + group shared (Digispot abilities) → agent paused → ability
 *   denied → protected content (writes) → write rate limit.
 * Digispot write abilities then ask needs_approval(): high-impact changes
 * (canonical, redirects, content, schema…) always queue; everything else
 * follows the connection's level (suggest = queue, make changes = apply).
 * Queued writes live in Digispot_Agent_Approvals.
 *
 * Guard errors carry a clear message for the agent. Checks are fail-open
 * on internal errors: only an explicit rule ever blocks a call.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Agent_Guard {

	const OPTION = 'digispot_agent_guard';

	/** Abilities that are plumbing for the adapter itself; never guarded or deniable. */
	const PLUMBING_PREFIX = 'mcp-adapter/';

	const LEVELS = array( 'read', 'suggest', 'write' );

	public static function init() {
		// On init: this file loads before the core helpers settings() reads.
		add_action( 'init', array( __CLASS__, 'migrate_levels' ), 1 );
		add_filter( 'wp_pre_execute_ability', array( __CLASS__, 'pre_execute' ), 10, 4 );
		add_filter( 'wp_ability_permission_result', array( __CLASS__, 'permission_result' ), 10, 4 );
		add_action( 'digispot_mcp_activity_recorded', array( __CLASS__, 'on_activity' ), 10, 2 );
	}

	/* -------------------------------------------------------------- settings */

	public static function defaults() {
		return array(
			// What a connection without its own level may do (application passwords
			// with no level set; preselected on sign-in and API-token forms).
			'default_level'   => 'suggest',
			'hourly_limit'    => 30,
			'daily_limit'     => 200,
			// Digispot Cloud lookups (keyword demand, web vitals) per agent per
			// day: the site's free allowance is shared with the people using it.
			'lookup_limit'    => 100,
			'deny'            => array(),
			'paused'          => array(),
			// Application password uuid => read | suggest | write. Missing = the
			// default level; an OAuth grant carries its level in its scope.
			'levels'          => array(),
			// Pause an application-password agent the first time it calls a tool
			// from a network it never used, until the owner resumes it.
			'hold_new_network' => false,
			// Agent key => {net, at}: why an agent is paused by the hold.
			'held'            => array(),
			'protect_core'    => true,
			'protected_ids'   => array(),
			'protected_types' => array(),
			'alerts'          => array(
				'enabled' => true,
				'email'   => '',
			),
			'mask_ip'         => false,
			'cloudflare'      => false,
			'trusted_proxies' => array(),
		);
	}

	/** Stored settings merged over the defaults, types enforced. */
	public static function settings() {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		$d = self::defaults();
		// Before 1.0.3 a global review switch (`approval`, on by default) queued
		// every change: that is today's "suggest" default.
		$default = $s['default_level'] ?? ( array_key_exists( 'approval', $s ) && ! $s['approval'] ? 'write' : $d['default_level'] );
		return array(
			'default_level'   => in_array( $default, self::LEVELS, true ) ? $default : $d['default_level'],
			'hourly_limit'    => max( 0, (int) ( $s['hourly_limit'] ?? $d['hourly_limit'] ) ),
			'daily_limit'     => max( 0, (int) ( $s['daily_limit'] ?? $d['daily_limit'] ) ),
			'lookup_limit'    => max( 0, (int) ( $s['lookup_limit'] ?? $d['lookup_limit'] ) ),
			'deny'            => array_values( array_filter( array_map( 'strval', (array) ( $s['deny'] ?? array() ) ) ) ),
			'paused'          => array_values( array_filter( array_map( 'strval', (array) ( $s['paused'] ?? array() ) ) ) ),
			'levels'          => array_filter(
				(array) ( $s['levels'] ?? array() ),
				static function ( $level, $key ) {
					return in_array( $level, self::LEVELS, true ) && preg_match( '/^[a-f0-9-]{36}$/', (string) $key );
				},
				ARRAY_FILTER_USE_BOTH
			),
			'hold_new_network' => (bool) ( $s['hold_new_network'] ?? false ),
			'held'            => array_filter(
				(array) ( $s['held'] ?? array() ),
				static function ( $v, $key ) {
					return is_array( $v ) && '' !== self::clean_key( $key );
				},
				ARRAY_FILTER_USE_BOTH
			),
			'protect_core'    => (bool) ( $s['protect_core'] ?? $d['protect_core'] ),
			'protected_ids'   => array_values( array_filter( array_map( 'absint', (array) ( $s['protected_ids'] ?? array() ) ) ) ),
			'protected_types' => array_values( array_filter( array_map( 'sanitize_key', (array) ( $s['protected_types'] ?? array() ) ) ) ),
			'alerts'          => array(
				'enabled' => (bool) ( $s['alerts']['enabled'] ?? true ),
				'email'   => sanitize_email( (string) ( $s['alerts']['email'] ?? '' ) ),
			),
			'mask_ip'         => (bool) ( $s['mask_ip'] ?? false ),
			'cloudflare'      => (bool) ( $s['cloudflare'] ?? false ),
			'trusted_proxies' => Digispot_Client_Ip::clean_list( $s['trusted_proxies'] ?? array() ),
		);
	}

	/**
	 * Merge a partial update into the settings (unknown keys ignored).
	 *
	 * @param array $patch Partial settings.
	 * @return array Saved settings.
	 */
	public static function update( array $patch ) {
		$s = self::settings();
		if ( isset( $patch['default_level'] ) && in_array( $patch['default_level'], self::LEVELS, true ) ) {
			$s['default_level'] = $patch['default_level'];
		}
		foreach ( array( 'protect_core', 'mask_ip', 'cloudflare', 'hold_new_network' ) as $k ) {
			if ( array_key_exists( $k, $patch ) ) {
				$s[ $k ] = (bool) $patch[ $k ];
			}
		}
		foreach ( array( 'hourly_limit', 'daily_limit', 'lookup_limit' ) as $k ) {
			if ( array_key_exists( $k, $patch ) ) {
				$s[ $k ] = max( 0, min( 10000, (int) $patch[ $k ] ) );
			}
		}
		if ( array_key_exists( 'deny', $patch ) ) {
			$s['deny'] = array_values(
				array_unique(
					array_filter(
						array_map( array( __CLASS__, 'clean_ability_name' ), (array) $patch['deny'] ),
						static function ( $n ) {
							return '' !== $n && 0 !== strpos( $n, self::PLUMBING_PREFIX );
						}
					)
				)
			);
		}
		if ( array_key_exists( 'protected_ids', $patch ) ) {
			$s['protected_ids'] = array_values( array_unique( array_filter( array_map( 'absint', (array) $patch['protected_ids'] ) ) ) );
		}
		if ( array_key_exists( 'protected_types', $patch ) ) {
			$s['protected_types'] = array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $patch['protected_types'] ) ) ) );
		}
		if ( array_key_exists( 'trusted_proxies', $patch ) ) {
			$s['trusted_proxies'] = Digispot_Client_Ip::clean_list( $patch['trusted_proxies'] );
		}
		if ( isset( $patch['alerts'] ) && is_array( $patch['alerts'] ) ) {
			if ( array_key_exists( 'enabled', $patch['alerts'] ) ) {
				$s['alerts']['enabled'] = (bool) $patch['alerts']['enabled'];
			}
			if ( array_key_exists( 'email', $patch['alerts'] ) ) {
				$s['alerts']['email'] = sanitize_email( (string) $patch['alerts']['email'] );
			}
		}
		update_option( self::OPTION, $s, false );
		return $s;
	}

	private static function clean_ability_name( $name ) {
		$name = strtolower( trim( (string) $name ) );
		return preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#', $name ) ? $name : '';
	}

	/** Pause or resume one agent (key from agent_key()). */
	public static function set_paused( $key, $paused ) {
		$key = self::clean_key( $key );
		if ( '' === $key ) {
			return false;
		}
		$s    = self::settings();
		$list = array_diff( $s['paused'], array( $key ) );
		if ( $paused ) {
			$list[] = $key;
		} else {
			unset( $s['held'][ $key ] ); // Resuming a held agent approves its new network.
		}
		$s['paused'] = array_values( $list );
		update_option( self::OPTION, $s, false );
		return true;
	}

	/** Agent keys are an application-password uuid or `user-{id}`. */
	public static function clean_key( $key ) {
		$key = strtolower( (string) $key );
		return preg_match( '/^([a-f0-9-]{36}|user-\d+)$/', $key ) ? $key : '';
	}

	public static function is_paused( $key ) {
		return in_array( $key, self::settings()['paused'], true );
	}

	/**
	 * What one application password may do: read, suggest (every change waits for
	 * approval) or write. OAuth grants keep their level in the grant instead.
	 */
	public static function set_level( $uuid, $level ) {
		$uuid = self::clean_key( $uuid );
		if ( ! preg_match( '/^[a-f0-9-]{36}$/', $uuid ) || ! in_array( $level, array( 'read', 'suggest', 'write' ), true ) ) {
			return false;
		}
		$s                    = self::settings();
		$s['levels'][ $uuid ] = $level;
		update_option( self::OPTION, $s, false );
		return true;
	}

	/** read | suggest | write for an application password uuid (its own level, else the default). */
	public static function level_for( $uuid ) {
		$s = self::settings();
		return $s['levels'][ strtolower( (string) $uuid ) ] ?? $s['default_level'];
	}

	/**
	 * 1.0.3: the connection's level alone decides (read / suggest / make changes);
	 * the global review switch is gone. Keeps every existing connection doing what
	 * it did: with the switch on (the default) a "make changes" connection had every
	 * change queued, so OAuth grants at write move to suggest and the default level
	 * becomes suggest; with it off, the default is write. Runs once.
	 */
	public static function migrate_levels() {
		$raw = get_option( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		if ( isset( $raw['default_level'] ) ) {
			return;
		}
		$review = ! array_key_exists( 'approval', $raw ) || (bool) $raw['approval'];
		if ( $review && class_exists( 'Digispot_Mcp_OAuth_Store' ) ) {
			foreach ( Digispot_Mcp_OAuth_Store::write_grant_ids() as $grant_id ) {
				Digispot_Mcp_OAuth_Store::set_level( $grant_id, 'suggest' );
			}
		}
		$s                  = self::settings();
		$s['default_level'] = $review ? 'suggest' : 'write';
		update_option( self::OPTION, $s, false );
	}

	/* ---------------------------------------------------------- agent identity */

	/**
	 * The calling agent, or null outside an agent context.
	 *
	 * @return array{key:string, name:string, user_id:int}|null
	 */
	public static function agent() {
		$uuid = Digispot_Agent_Credential::id();
		$cli  = defined( 'WP_CLI' ) && WP_CLI;
		if ( '' === $uuid && ! $cli && ! Digispot_Mcp_Access::in_mcp_request() ) {
			return null;
		}
		$user_id = get_current_user_id();
		$name    = Digispot_Agent_Credential::name();
		if ( '' === $name ) {
			$user = $user_id ? get_userdata( $user_id ) : false;
			$name = $user ? $user->user_login : 'WP-CLI';
			if ( $cli && '' === $uuid ) {
				$name .= ' (WP-CLI)';
			}
		}
		return array(
			'key'     => '' !== $uuid ? strtolower( $uuid ) : 'user-' . $user_id,
			'name'    => $name,
			'user_id' => $user_id,
		);
	}

	/* ---------------------------------------------------------------- checks */

	private static function is_write( $ability ) {
		$meta = is_object( $ability ) && method_exists( $ability, 'get_meta' ) ? (array) $ability->get_meta() : array();
		return empty( $meta['annotations']['readonly'] );
	}

	/** Post IDs agents may never change. */
	public static function protected_ids() {
		$s   = self::settings();
		$ids = $s['protected_ids'];
		if ( $s['protect_core'] ) {
			$ids[] = (int) get_option( 'page_on_front' );
			$ids[] = (int) get_option( 'wp_page_for_privacy_policy' );
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/** Is this post off limits for agent writes? */
	public static function is_protected( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return false;
		}
		if ( in_array( $post_id, self::protected_ids(), true ) ) {
			return true;
		}
		$types = self::settings()['protected_types'];
		return $types && in_array( get_post_type( $post_id ), $types, true );
	}

	/**
	 * Post IDs an ability input points at: post_id / attachment_id / id /
	 * source_id, each
	 * page of a batch (pages[].post_id), and the posts an undo would change
	 * (change_id or batch_id resolved through the change log).
	 */
	private static function target_ids( $input ) {
		if ( ! is_array( $input ) ) {
			return array();
		}
		$ids = array();
		foreach ( array( 'post_id', 'attachment_id', 'id', 'source_id' ) as $k ) { // source_id: the page add-internal-link edits.
			if ( isset( $input[ $k ] ) && is_numeric( $input[ $k ] ) ) {
				$ids[] = (int) $input[ $k ];
			}
		}
		foreach ( (array) ( $input['pages'] ?? array() ) as $page ) {
			if ( is_array( $page ) && isset( $page['post_id'] ) && is_numeric( $page['post_id'] ) ) {
				$ids[] = (int) $page['post_id'];
			}
		}
		if ( class_exists( 'Digispot_Fix_Log' ) ) {
			$rows = array();
			if ( ! empty( $input['change_id'] ) && is_numeric( $input['change_id'] ) ) {
				$row  = Digispot_Fix_Log::get( (int) $input['change_id'] );
				$rows = $row ? array( $row ) : array();
			} elseif ( ! empty( $input['batch_id'] ) && is_string( $input['batch_id'] ) ) {
				$rows = Digispot_Fix_Log::applied_rows( 'batch_id', $input['batch_id'] );
			}
			foreach ( $rows as $row ) {
				if ( 'post' === ( $row['object_type'] ?? '' ) ) {
					$ids[] = (int) $row['object_id'];
				}
			}
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Does WordPress run wp_pre_execute_ability / wp_ability_permission_result?
	 * Both arrived in 7.1; on 6.9 and 7.0 the Abilities API calls neither.
	 */
	public static function core_runs_guard_hooks() {
		$version = (string) get_bloginfo( 'version' );
		return (bool) apply_filters( 'digispot_core_runs_ability_guard_hooks', version_compare( $version, '7.1-alpha', '>=' ) );
	}

	/**
	 * Guard for Digispot's own abilities, called from their execute callbacks.
	 * On WordPress 7.1+ the core hooks already ran check(), so this is a no-op;
	 * before 7.1 it runs the same checks so pause, deny list, protected pages
	 * and rate limits still apply to every Digispot tool.
	 *
	 * @param string $name  Ability name.
	 * @param mixed  $input Ability input.
	 * @return true|WP_Error
	 */
	public static function enforce( $name, $input ) {
		if ( self::core_runs_guard_hooks() ) {
			return true;
		}
		try {
			$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( (string) $name ) : null;
			return self::check( (string) $name, $input, $ability );
		} catch ( \Throwable $e ) {
			return true; // Fail open, like pre_execute().
		}
	}

	/**
	 * Run the guard for one ability call.
	 *
	 * @param string $name  Ability name.
	 * @param mixed  $input Raw input.
	 * @param object $ability WP_Ability.
	 * @return true|WP_Error
	 */
	public static function check( $name, $input, $ability ) {
		$agent = self::agent();
		if ( null === $agent || 0 === strpos( $name, self::PLUMBING_PREFIX ) ) {
			return true;
		}
		$s = self::settings();

		// 1. Access switch + group sharing (Digispot tools; others follow the REST gate).
		if ( is_object( $ability ) && Digispot_Mcp_Access::is_ours( $name ) ) {
			$allowed = Digispot_Mcp_Access::allows( (string) $ability->get_category(), 'read' );
			if ( is_wp_error( $allowed ) ) {
				return self::block( $agent, $name, $allowed );
			}
		}
		// 2. Per-agent pause.
		if ( in_array( $agent['key'], $s['paused'], true ) ) {
			return self::block( $agent, $name, self::paused_error() );
		}
		// 3. Deny list.
		if ( in_array( $name, $s['deny'], true ) ) {
			return self::block( $agent, $name, self::denied_error() );
		}
		if ( ! self::is_write( $ability ) ) {
			// 3b. Cloud lookups spend the site's free allowance: capped per agent.
			$cost = is_object( $ability ) && 'digispot-cloud' === (string) $ability->get_category() ? self::lookup_cost( $name, $input ) : 0;
			if ( $cost > 0 ) {
				$limited = self::take_lookup_slot( $agent, $s, $cost );
				if ( is_wp_error( $limited ) ) {
					return self::block( $agent, $name, $limited, false );
				}
			}
			return true;
		}
		// 3b'. A suggest-only app's changes must be able to wait for approval, and only
		// Digispot's change tools queue: other plugins' change tools are refused.
		if ( Digispot_Agent_Credential::suggest_only() && ! Digispot_Mcp_Access::is_ours( $name ) ) {
			return self::block( $agent, $name, new WP_Error( 'digispot_suggest_only', __( 'This app is approved to suggest changes only. Tools from other plugins that change the site are not available to it; Digispot\'s SEO tools send each change to the site owner for approval.', 'digispot-ai' ), array( 'status' => 403 ) ) );
		}
		// 3c. A credential set to read only (OAuth grant or application password) may preview changes but never make them.
		if ( ! Digispot_Agent_Credential::can_write() && ! ( is_array( $input ) && ! empty( $input['dry_run'] ) ) ) {
			return self::block( $agent, $name, new WP_Error( 'digispot_read_only_signin', __( 'This app is approved to read only. The site owner can let it suggest or make changes under Digispot AI → AI Agent (MCP) → Activity → Connections.', 'digispot-ai' ), array( 'status' => 403 ) ) );
		}
		// 4. Protected content.
		foreach ( self::target_ids( $input ) as $id ) {
			if ( self::is_protected( $id ) ) {
				return self::block( $agent, $name, new WP_Error( 'digispot_protected_content', __( 'This page is protected: AI agents cannot change it. The site owner can edit it directly.', 'digispot-ai' ), array( 'status' => 403 ) ) );
			}
		}
		// 5. Write rate limits (count every write attempt, queued or applied;
		// previews change nothing, so they don't use a slot).
		if ( is_array( $input ) && ! empty( $input['dry_run'] ) ) {
			return true;
		}
		// A batch (update-pages-seo, batch undo) counts one write per page it changes.
		$limited = self::take_write_slot( $agent, $s, max( 1, count( array_unique( self::target_ids( $input ) ) ) ) );
		if ( is_wp_error( $limited ) ) {
			self::alert( 'burst', $agent, $name );
			return self::block( $agent, $name, $limited, false );
		}
		return true;
	}

	/**
	 * Pause and deny list for the tool names of one MCP tools/call request
	 * (ability names, or MCP tool names where "/" became "-"). Adapter
	 * plumbing is never blocked, as in check().
	 *
	 * @param string[] $tools Tool or ability names.
	 * @return true|WP_Error
	 */
	public static function check_tool_calls( array $tools ) {
		$agent = self::agent();
		if ( null === $agent ) {
			return true;
		}
		$s    = self::settings();
		$deny = array_merge(
			$s['deny'],
			array_map(
				static function ( $n ) {
					return str_replace( '/', '-', $n );
				},
				$s['deny']
			)
		);
		$foreign_writes = ( ! Digispot_Agent_Credential::can_write() || Digispot_Agent_Credential::suggest_only() ) ? self::foreign_write_tools() : array();
		foreach ( $tools as $name ) {
			$name = (string) $name;
			if ( 0 === strpos( $name, self::PLUMBING_PREFIX ) || 0 === strpos( $name, 'mcp-adapter-' ) ) {
				continue;
			}
			if ( in_array( $agent['key'], $s['paused'], true ) ) {
				return self::block( $agent, $name, self::paused_error( $agent['key'] ) );
			}
			if ( in_array( $name, $deny, true ) ) {
				return self::block( $agent, $name, self::denied_error() );
			}
			// Read-only and suggest-only apps: another plugin's change tool cannot wait for
			// approval, so it is refused here too (core runs the ability hooks only from 7.1).
			if ( isset( $foreign_writes[ $name ] ) ) {
				return self::block( $agent, $name, new WP_Error( 'digispot_suggest_only', __( 'This app may not use tools from other plugins that change the site. The site owner decides this under Digispot AI → AI Agent (MCP) → Activity → Connections.', 'digispot-ai' ), array( 'status' => 403 ) ) );
			}
		}
		return true;
	}

	/**
	 * Change tools from other plugins, by ability name and MCP tool name ("/" → "-").
	 *
	 * @return array<string, true>
	 */
	public static function foreign_write_tools() {
		$out = array();
		foreach ( function_exists( 'wp_get_abilities' ) ? (array) wp_get_abilities() : array() as $ability ) {
			$name = is_object( $ability ) ? (string) $ability->get_name() : '';
			if ( '' === $name || Digispot_Mcp_Access::is_ours( $name ) || 0 === strpos( $name, self::PLUMBING_PREFIX ) || ! self::is_write( $ability ) ) {
				continue;
			}
			$out[ $name ]                          = true;
			$out[ str_replace( '/', '-', $name ) ] = true;
		}
		return $out;
	}

	/** wp_pre_execute_ability: short-circuit with a guard error. */
	public static function pre_execute( $pre, $name, $input, $ability ) {
		try {
			$result = self::check( (string) $name, $input, $ability );
		} catch ( \Throwable $e ) {
			return $pre; // Fail open.
		}
		return is_wp_error( $result ) ? $result : $pre;
	}

	/**
	 * wp_ability_permission_result: pause and deny also answer permission
	 * pre-checks — the adapter's execute tool checks permission first and
	 * passes a WP_Error message through to the agent. Nothing is counted here.
	 */
	public static function permission_result( $permission, $name, $input, $ability ) {
		if ( true !== $permission || 0 === strpos( (string) $name, self::PLUMBING_PREFIX ) ) {
			return $permission;
		}
		$agent = self::agent();
		if ( null === $agent ) {
			return $permission;
		}
		$s = self::settings();
		if ( in_array( $agent['key'], $s['paused'], true ) ) {
			return self::block( $agent, (string) $name, self::paused_error( $agent['key'] ) );
		}
		if ( in_array( (string) $name, $s['deny'], true ) ) {
			return self::block( $agent, (string) $name, self::denied_error() );
		}
		return $permission;
	}

	private static function paused_error( $key = '' ) {
		if ( '' !== $key && isset( self::settings()['held'][ $key ] ) ) {
			return new WP_Error( 'digispot_agent_held', __( 'This agent connected from a new network, so it is paused until the site owner resumes it in Digispot AI → AI Agent (MCP) → Activity.', 'digispot-ai' ), array( 'status' => 403 ) );
		}
		return new WP_Error( 'digispot_agent_paused', __( 'The site owner has paused this agent. Ask them to resume it in Digispot AI → AI Agent (MCP).', 'digispot-ai' ), array( 'status' => 403 ) );
	}

	/**
	 * Hold new networks: a credential (application password, sign-in or API
	 * token) calling a tool from a network (IPv4 /24, IPv6 /48) it never used is
	 * paused before the call runs, until the owner resumes it. Its first ever
	 * connection is not held: the owner approved that when creating it.
	 * Runs ahead of check_tool_calls(), which then refuses the paused call.
	 */
	public static function hold_new_network() {
		$s = self::settings();
		if ( ! $s['hold_new_network'] || '' === Digispot_Agent_Credential::kind() ) {
			return;
		}
		$agent = self::agent();
		if ( null === $agent || in_array( $agent['key'], $s['paused'], true ) ) {
			return;
		}
		$ip  = Digispot_Mcp_Access::client_ip();
		$net = Digispot_Client_Ip::mask( $ip );
		$row = array(
			'app_uuid' => $agent['key'],
			'user_id'  => $agent['user_id'],
			'id'       => PHP_INT_MAX,
		);
		if ( '' === $net || ! self::is_new_network( $row, $net ) ) {
			return;
		}
		$s['paused'][]              = $agent['key'];
		$s['held'][ $agent['key'] ] = array(
			'net' => $net,
			'ip'  => $ip,
			'at'  => time(),
		);
		update_option( self::OPTION, $s, false );
		/* translators: %s: IP address */
		self::alert( 'held', $agent, '', sprintf( __( 'IP address: %s', 'digispot-ai' ), $ip ) );
	}

	private static function denied_error() {
		return new WP_Error( 'digispot_ability_denied', __( 'The site owner does not allow AI agents to use this tool.', 'digispot-ai' ), array( 'status' => 403 ) );
	}

	private static function block( array $agent, $name, WP_Error $error, $alert = true ) {
		Digispot_Mcp_Access::mark_blocked();
		if ( $alert ) {
			self::alert( 'blocked', $agent, $name, $error->get_error_message() );
		}
		return $error;
	}

	/** Hour/day buckets per agent; 0 = no limit. */
	private static function take_write_slot( array $agent, array $s, $count = 1 ) {
		$count   = max( 1, (int) $count );
		$base    = 'digispot_agw_' . substr( md5( $agent['key'] ), 0, 12 );
		$buckets = array(
			array( $base . '_h' . gmdate( 'YmdH' ), $s['hourly_limit'], HOUR_IN_SECONDS ),
			array( $base . '_d' . gmdate( 'Ymd' ), $s['daily_limit'], DAY_IN_SECONDS ),
		);
		foreach ( $buckets as $b ) {
			if ( $b[1] > 0 && (int) get_transient( $b[0] ) + $count > $b[1] ) {
				return new WP_Error(
					'digispot_agent_rate_limited',
					sprintf(
						/* translators: %d: maximum number of changes */
						__( 'Write limit reached (%d changes). Try again later, or ask the site owner to raise the limit.', 'digispot-ai' ),
						$b[1]
					),
					array( 'status' => 429 )
				);
			}
		}
		foreach ( $buckets as $b ) {
			set_transient( $b[0], (int) get_transient( $b[0] ) + $count, $b[2] );
		}
		return true;
	}

	/**
	 * Lookups one Digispot Cloud tool call can spend: one per keyword for a
	 * batch, none for pages-demand (it lists demand already stored on the site).
	 */
	private static function lookup_cost( $name, $input ) {
		if ( 'digispot/pages-demand' === $name ) {
			return 0;
		}
		if ( 'digispot/keyword-demand-batch' === $name ) {
			return max( 1, count( (array) ( is_array( $input ) ? ( $input['keywords'] ?? array() ) : array() ) ) );
		}
		return 1;
	}

	/** Spend $cost Digispot Cloud lookups from the agent's daily lookup cap. */
	private static function take_lookup_slot( array $agent, array $s, $cost = 1 ) {
		if ( $s['lookup_limit'] <= 0 ) {
			return true;
		}
		$key  = 'digispot_agw_' . substr( md5( $agent['key'] ), 0, 12 ) . '_l' . gmdate( 'Ymd' );
		$used = (int) get_transient( $key );
		if ( $used + $cost > $s['lookup_limit'] ) {
			return new WP_Error(
				'digispot_agent_lookup_limited',
				sprintf(
					/* translators: %d: maximum number of lookups */
					__( 'Daily lookup limit reached (%d keyword or Web Vitals lookups). page-dossier still shows cached search demand; try again tomorrow, or ask the site owner to raise the limit.', 'digispot-ai' ),
					$s['lookup_limit']
				),
				array( 'status' => 429 )
			);
		}
		set_transient( $key, $used + $cost, DAY_IN_SECONDS );
		return true;
	}

	/** Writes used in the current hour/day, and today's cloud lookups (for the UI). */
	public static function usage( $key ) {
		$base = 'digispot_agw_' . substr( md5( (string) $key ), 0, 12 );
		return array(
			'hour'    => (int) get_transient( $base . '_h' . gmdate( 'YmdH' ) ),
			'day'     => (int) get_transient( $base . '_d' . gmdate( 'Ymd' ) ),
			'lookups' => (int) get_transient( $base . '_l' . gmdate( 'Ymd' ) ),
		);
	}

	/**
	 * Should this Digispot write be queued instead of applied?
	 *
	 * @param bool $high_impact Canonical, redirects, robots: always reviewed.
	 * @return string '' (apply now: the connection may make changes), 'high_impact' or 'suggest' (it may suggest only).
	 */
	public static function needs_approval( $high_impact ) {
		if ( null === self::agent() ) {
			return '';
		}
		if ( $high_impact ) {
			return 'high_impact';
		}
		if ( Digispot_Agent_Credential::suggest_only() ) {
			return 'suggest';
		}
		// The owner's own session (WP-CLI / STDIO, signed in): no credential level, so
		// the default decides; anything short of "make changes" queues (as the old
		// review switch did) rather than refusing the owner.
		if ( '' === Digispot_Agent_Credential::kind() && 'write' !== self::settings()['default_level'] ) {
			return 'suggest';
		}
		return '';
	}

	/* --------------------------------------------------------------- catalogue */

	/** Every registered ability with its source, read/write and deny state. */
	public static function catalogue() {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}
		$deny = self::settings()['deny'];
		$out  = array();
		foreach ( (array) wp_get_abilities() as $ability ) {
			if ( ! is_object( $ability ) ) {
				continue;
			}
			$name  = (string) $ability->get_name();
			$ns    = strtok( $name, '/' );
			$out[] = array(
				'name'      => $name,
				'label'     => (string) $ability->get_label(),
				'source'    => self::source_label( $ns ),
				'readonly'  => ! self::is_write( $ability ),
				'denied'    => in_array( $name, $deny, true ),
				'deniable'  => 0 !== strpos( $name, self::PLUMBING_PREFIX ),
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp( $a['name'], $b['name'] );
			}
		);
		return $out;
	}

	private static function source_label( $ns ) {
		$known = array(
			'digispot'     => 'Digispot AI',
			'digispot-pro' => 'Digispot AI Pro',
			'core'         => 'WordPress',
			'mcp-adapter'  => 'MCP Adapter',
		);
		return $known[ $ns ] ?? $ns;
	}

	/* ------------------------------------------------------------------ alerts */

	/**
	 * digispot_mcp_activity_recorded: alert on an agent's first call, and when
	 * a known agent calls from a network (IPv4 /24, IPv6 /48) it never used.
	 *
	 * @param array $row        Inserted activity row (with its id).
	 * @param bool  $first_seen First call from this credential.
	 */
	public static function on_activity( $row, $first_seen ) {
		$agent = array(
			'key'     => '' !== ( $row['app_uuid'] ?? '' ) ? (string) $row['app_uuid'] : 'user-' . (int) ( $row['user_id'] ?? 0 ),
			'name'    => (string) ( $row['app_name'] ?? '' ),
			'user_id' => (int) ( $row['user_id'] ?? 0 ),
		);
		if ( $first_seen ) {
			self::alert( 'new_agent', $agent, '', (string) ( $row['ip'] ?? '' ) );
			return;
		}
		// Application-password agents only: a signed-in admin moving between networks is not news.
		if ( '' === ( $row['app_uuid'] ?? '' ) || ! self::settings()['alerts']['enabled'] ) {
			return;
		}
		$ip  = (string) ( $row['ip'] ?? '' );
		$net = Digispot_Client_Ip::mask( $ip );
		if ( '' === $net || ! self::is_new_network( $row, $net ) ) {
			return;
		}
		$s       = self::settings();
		$country = Digispot_Client_Ip::country( $s['cloudflare'] );
		/* translators: 1: IP address, 2: two-letter country code */
		$detail = '' !== $country ? sprintf( __( 'IP address: %1$s (country: %2$s, from Cloudflare)', 'digispot-ai' ), $ip, $country )
			/* translators: %s: IP address */
			: sprintf( __( 'IP address: %s', 'digispot-ai' ), $ip );
		self::alert( 'new_ip', $agent, '', $detail );
	}

	/**
	 * Has this agent never called from this network before? The networks it
	 * used are cached per agent for a day, so a steady agent costs one lookup.
	 *
	 * @param array  $row Activity row (app_uuid, user_id, id).
	 * @param string $net Masked network of this call.
	 */
	private static function is_new_network( array $row, $net ) {
		$key   = 'digispot_agnet_' . substr( md5( $row['app_uuid'] . '|' . (int) $row['user_id'] ), 0, 12 );
		$known = get_transient( $key );
		if ( is_array( $known ) && in_array( $net, $known, true ) ) {
			return false;
		}
		global $wpdb;
		$table = Digispot_Mcp_Access::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ips   = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ip FROM {$table} WHERE app_uuid = %s AND user_id = %d AND id < %d AND ip <> '' GROUP BY ip LIMIT 500", $row['app_uuid'], (int) $row['user_id'], (int) ( $row['id'] ?? PHP_INT_MAX ) ) );
		$known = array_values( array_unique( array_filter( array_map( array( 'Digispot_Client_Ip', 'mask' ), array_map( 'strval', $ips ) ) ) ) );
		$new   = $known && ! in_array( $net, $known, true );
		$known[] = $net;
		set_transient( $key, array_slice( array_values( array_unique( $known ) ), -50 ), DAY_IN_SECONDS );
		return $new;
	}

	/** Throttle windows per alert kind, seconds (0 = every time). */
	const ALERT_THROTTLE = array(
		'new_agent' => 0,
		'new_ip'    => HOUR_IN_SECONDS,
		'blocked'   => HOUR_IN_SECONDS,
		'burst'     => HOUR_IN_SECONDS,
		'approval'  => 1800,
		'held'      => 0,
	);

	/**
	 * Email the owner, at most once per throttle window per agent and kind.
	 *
	 * @param string $kind   new_agent|new_ip|held|blocked|burst|approval.
	 * @param array  $agent  Agent from agent().
	 * @param string $tool   Ability name.
	 * @param string $detail Extra line (IP, reason).
	 * @return bool Sent.
	 */
	public static function alert( $kind, array $agent, $tool = '', $detail = '' ) {
		try {
			$s = self::settings();
			if ( ! $s['alerts']['enabled'] || ! isset( self::ALERT_THROTTLE[ $kind ] ) ) {
				return false;
			}
			$lock = 'digispot_aga_' . $kind . '_' . substr( md5( $agent['key'] ), 0, 12 );
			if ( self::ALERT_THROTTLE[ $kind ] > 0 ) {
				if ( get_transient( $lock ) ) {
					return false;
				}
				set_transient( $lock, 1, self::ALERT_THROTTLE[ $kind ] );
			}
			$to   = $s['alerts']['email'] ? $s['alerts']['email'] : (string) get_option( 'admin_email' );
			$name = $agent['name'] ? $agent['name'] : $agent['key'];
			$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
			switch ( $kind ) {
				case 'new_agent':
					/* translators: 1: site name, 2: agent name */
					$subject = sprintf( __( '[%1$s] New AI agent connected: %2$s', 'digispot-ai' ), $site, $name );
					/* translators: %s: agent name */
					$body = sprintf( __( 'An AI agent made its first call to your site: %s.', 'digispot-ai' ), $name );
					break;
				case 'new_ip':
					/* translators: 1: site name, 2: agent name */
					$subject = sprintf( __( '[%1$s] AI agent connected from a new network: %2$s', 'digispot-ai' ), $site, $name );
					/* translators: %s: agent name */
					$body = sprintf( __( '%s called your site from a network it has not used before. If you do not recognise this, pause or revoke the agent.', 'digispot-ai' ), $name );
					break;
				case 'held':
					/* translators: 1: site name, 2: agent name */
					$subject = sprintf( __( '[%1$s] AI agent paused: new network: %2$s', 'digispot-ai' ), $site, $name );
					/* translators: %s: agent name */
					$body = sprintf( __( '%s called your site from a network it has not used before, so it is paused until you resume it. Resume it if you recognise the network; otherwise revoke it or block the address.', 'digispot-ai' ), $name );
					break;
				case 'blocked':
					/* translators: 1: site name, 2: agent name */
					$subject = sprintf( __( '[%1$s] AI agent call blocked: %2$s', 'digispot-ai' ), $site, $name );
					/* translators: 1: agent name, 2: tool name */
					$body = sprintf( __( 'Your guardrails blocked a call from %1$s to %2$s.', 'digispot-ai' ), $name, $tool );
					break;
				case 'burst':
					/* translators: 1: site name, 2: agent name */
					$subject = sprintf( __( '[%1$s] AI agent hit its write limit: %2$s', 'digispot-ai' ), $site, $name );
					/* translators: %s: agent name */
					$body = sprintf( __( '%s tried to make more changes than your limit allows. Further changes are blocked until the limit resets.', 'digispot-ai' ), $name );
					break;
				default:
					/* translators: 1: site name, 2: agent name */
					$subject = sprintf( __( '[%1$s] AI agent change waiting for approval: %2$s', 'digispot-ai' ), $site, $name );
					/* translators: %s: agent name */
					$body = sprintf( __( '%s proposed a change that needs your approval.', 'digispot-ai' ), $name );
			}
			if ( '' !== $detail ) {
				$body .= "\n\n" . $detail;
			}
			$body .= "\n\n" . __( 'Review agents, approvals and activity:', 'digispot-ai' ) . "\n" . admin_url( 'admin.php?page=digispot-ai-agent' );
			return (bool) wp_mail( $to, $subject, $body );
		} catch ( \Throwable $e ) {
			return false;
		}
	}
}
