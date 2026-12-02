<?php
/**
 * AI agent access gateway: the timed on/off switch, per-group data sharing,
 * and the activity log for MCP calls.
 *
 * Access is OFF by default and only ever turned on for a fixed window
 * (1 hour … 7 days); it switches itself off when the window ends. Expiry is
 * checked on every request, so no cron is needed and a missed cron can never
 * leave the door open.
 *
 * Two enforcement points:
 *  - Abilities: every Digispot ability's permission check calls allows(), so
 *    the switch holds for Digispot data over REST and over STDIO
 *    (`wp mcp-adapter serve`), which never passes through REST.
 *  - REST (opt-in, scope "all"): `rest_request_before_callbacks` answers 403
 *    for every MCP Adapter server route — any plugin's tools — while access is
 *    off. Adapter routes are recognised by their handler (the adapter's
 *    transport class), not by path, so route case and custom namespaces
 *    cannot slip past.
 *
 * Logging is fail-open: a logging error never blocks a call. Only users who
 * can edit posts are logged, and the table is capped, so low-privilege
 * accounts cannot grow it.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Mcp_Access {

	const OPTION        = 'digispot_mcp_access';
	const DB_OPTION     = 'digispot_agent_activity_db';
	const DB_VERSION    = '2'; // 2: session_id (1.0.1)
	const RETENTION     = 30; // days
	const MAX_ROWS      = 20000;
	// 0 = until the owner turns it off (for scheduled agents and connected apps).
	const ALLOWED_HOURS = array( 1, 8, 24, 168, 0 );
	const FOREVER       = PHP_INT_MAX;
	const REMINDER_HOOK = 'digispot_mcp_access_reminder';

	/** @var float|null Start of the MCP request being timed. */
	private static $started = null;

	/** @var bool Whether the current MCP request was already logged (blocked early). */
	private static $logged = false;

	/** @var bool An MCP Adapter request is being served. */
	private static $in_mcp = false;

	/** @var bool A guardrail blocked a call in the current MCP request. */
	private static $guard_blocked = false;

	/** @var string Digispot ability run through core's /wp-abilities/v1 REST route by an application password. */
	private static $core_run = '';

	/** @var WP_REST_Request|null The outer request of that run (inner dispatches are not it). */
	private static $core_request = null;

	/** Groups that stay unshared until the owner turns them on (writes). */
	const OFF_BY_DEFAULT = array( 'digispot-seo-changes' );

	/** @var array<string,string> Ability name => capability ('seo' = Digispot SEO role check). */
	private static $caps = array();

	/**
	 * Ability-name prefixes that count as Digispot tools: offered on Digispot's MCP server,
	 * hidden by the read-only and group rules, and run under the agent guard. Built-in
	 * abilities are `digispot/<slug>`; an add-on adds its own namespace through the filter
	 * and inherits every guardrail without copying them.
	 *
	 * @return string[] Prefixes with their trailing slash, e.g. ['digispot/', 'digispot-pro/'].
	 */
	public static function namespaces() {
		/**
		 * Filters the ability namespaces treated as Digispot tools.
		 *
		 * @param string[] $namespaces Namespaces without a trailing slash.
		 */
		$namespaces = (array) apply_filters( 'digispot_mcp_ability_namespaces', array( 'digispot' ) );
		$out        = array();
		foreach ( $namespaces as $ns ) {
			$ns = trim( (string) $ns, '/ ' );
			if ( '' !== $ns ) {
				$out[] = $ns . '/';
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** Whether an ability name belongs to Digispot or one of its add-ons. */
	public static function is_ours( $name ) {
		$name = (string) $name;
		foreach ( self::namespaces() as $prefix ) {
			if ( 0 === strpos( $name, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'ensure_table' ) );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'gate' ), 5, 3 );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'after' ), 99, 3 );
		add_filter( 'mcp_adapter_default_server_config', array( __CLASS__, 'add_to_default_server' ) );
		add_action( 'mcp_adapter_init', array( __CLASS__, 'register_server' ) );
		add_filter( 'wp_is_application_passwords_available', array( __CLASS__, 'allow_local_app_passwords' ) );
		add_filter( 'mcp_adapter_tools_list', array( __CLASS__, 'filter_tools_list' ) );
		add_action( self::REMINDER_HOOK, array( __CLASS__, 'send_reminder' ) );
	}

	/**
	 * Rules for dedicated agent accounts. Hooked even with the ai_agents
	 * module off: the account and its application password outlive the
	 * module, and must never become a plain editor login.
	 */
	public static function init_account_rules() {
		// After gate() (5), which marks a running MCP request.
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'account_gate' ), 6, 3 );
		add_filter( 'authenticate', array( __CLASS__, 'refuse_agent_xmlrpc' ), 30 );
	}

	/* ------------------------------------------------------------------ state */

	/** @return array{until:int, scope:string, groups:array<string,bool>, by:int, local_testing:bool} */
	public static function state() {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'until'  => (int) ( $s['until'] ?? 0 ),
			// Default: guard Digispot data only, so updating never breaks another plugin's agents.
			'scope'  => in_array( $s['scope'] ?? '', array( 'all', 'digispot' ), true ) ? $s['scope'] : 'digispot',
			'groups' => is_array( $s['groups'] ?? null ) ? array_map( 'boolval', $s['groups'] ) : array(),
			'by'     => (int) ( $s['by'] ?? 0 ),
			// Local testing mode: allow application passwords while the site runs on a local address.
			'local_testing' => ! empty( $s['local_testing'] ),
		);
	}

	private static function save( array $state ) {
		update_option( self::OPTION, $state, true );
	}

	public static function is_on() {
		return self::state()['until'] > time();
	}

	/** Access stays on until the owner turns it off. */
	public static function is_forever() {
		return self::FOREVER === self::state()['until'];
	}

	/** Keep access on for $hours from now (one of ALLOWED_HOURS; 0 = until turned off). */
	public static function turn_on( $hours ) {
		$hours = (int) $hours;
		if ( ! in_array( $hours, self::ALLOWED_HOURS, true ) ) {
			return false;
		}
		$s          = self::state();
		$s['until'] = 0 === $hours ? self::FOREVER : time() + $hours * HOUR_IN_SECONDS;
		$s['by']    = get_current_user_id();
		self::save( $s );
		self::schedule_reminder( $s['until'], $hours );
		return true;
	}

	public static function turn_off() {
		$s          = self::state();
		$s['until'] = 0;
		self::save( $s );
		wp_unschedule_hook( self::REMINDER_HOOK );
	}

	/**
	 * Email whoever turned access on before a day-or-longer window ends, so
	 * scheduled agents don't stop without warning: a day before a 7-day window,
	 * two hours before a 1-day window. Shorter windows are attended sessions.
	 */
	private static function schedule_reminder( $until, $hours ) {
		wp_unschedule_hook( self::REMINDER_HOOK );
		if ( self::FOREVER === $until || $hours < 24 ) {
			return;
		}
		$at = $until - ( $hours >= 168 ? DAY_IN_SECONDS : 2 * HOUR_IN_SECONDS );
		wp_schedule_single_event( max( time() + MINUTE_IN_SECONDS, $at ), self::REMINDER_HOOK, array( (int) $until ) );
	}

	/** Cron: send the reminder if this window is still the current one. */
	public static function send_reminder( $until ) {
		$s = self::state();
		if ( (int) $until !== $s['until'] || ! self::is_on() ) {
			return;
		}
		$user = get_userdata( $s['by'] );
		if ( ! $user || ! is_email( $user->user_email ) ) {
			return;
		}
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$left = human_time_diff( time(), $s['until'] );
		/* translators: 1: site name, 2: time left, e.g. "1 day" */
		$subject = sprintf( __( '[%1$s] AI agent access switches off in %2$s', 'digispot-ai' ), $site, $left );
		$body    = sprintf(
			/* translators: 1: time left, 2: site name, 3: admin link */
			__( "AI agent access on %2\$s switches itself off in %1\$s. After that, connected AI apps and scheduled agents get \"access is off\" until you turn it on again.\n\nKeep it on (for a set time or until you turn it off):\n%3\$s", 'digispot-ai' ),
			$left,
			$site,
			admin_url( 'admin.php?page=digispot-ai-agent' )
		);
		wp_mail( $user->user_email, $subject, $body );
	}

	public static function set_scope( $scope ) {
		if ( ! in_array( $scope, array( 'all', 'digispot' ), true ) ) {
			return false;
		}
		$s          = self::state();
		$s['scope'] = $scope;
		self::save( $s );
		return true;
	}

	public static function set_group( $category, $enabled ) {
		$category = sanitize_key( $category );
		if ( 0 !== strpos( $category, 'digispot-' ) ) {
			return false;
		}
		$s                        = self::state();
		$s['groups'][ $category ] = (bool) $enabled;
		self::save( $s );
		return true;
	}

	public static function group_enabled( $category ) {
		$groups = self::state()['groups'];
		return array_key_exists( $category, $groups ) ? $groups[ $category ] : ! in_array( $category, self::OFF_BY_DEFAULT, true );
	}

	/* ---------------------------------------------------------- permissions */

	/** Record the capability an ability needs (matches the route it wraps). */
	public static function register_cap( $ability, $cap ) {
		self::$caps[ $ability ] = $cap;
	}

	/**
	 * Same levels as the REST routes the tools wrap: 'seo' = Use SEO tools,
	 * 'settings' = Change Digispot settings, anything else a WordPress cap.
	 *
	 * @param string $cap Capability or level.
	 */
	public static function user_can( $cap ) {
		if ( 'seo' === $cap ) {
			return class_exists( 'Digispot_Role_Manager' ) ? current_user_can( Digispot_Role_Manager::AREA_WORKSPACE ) : current_user_can( 'manage_options' );
		}
		if ( 'settings' === $cap ) {
			return class_exists( 'Digispot_Role_Manager' ) ? ( new Digispot_Role_Manager() )->can_manage_settings() : current_user_can( 'manage_options' );
		}
		return current_user_can( $cap );
	}

	/**
	 * Permission gate shared by every Digispot ability.
	 *
	 * @param string $category Ability category.
	 * @param string $cap      Capability the data needs ('seo' = role check).
	 * @return true|WP_Error|bool
	 */
	public static function allows( $category, $cap = 'manage_options' ) {
		if ( ! self::is_on() ) {
			return new WP_Error( 'digispot_mcp_off', self::off_message(), array( 'status' => 403 ) );
		}
		if ( ! self::group_enabled( $category ) ) {
			return new WP_Error( 'digispot_mcp_group_off', __( 'The site owner is not sharing this data with AI agents.', 'digispot-ai' ), array( 'status' => 403 ) );
		}
		return self::user_can( $cap );
	}

	private static function off_message() {
		return __( 'AI agent access is turned off on this site. An administrator can turn it on for a limited time in Digispot AI → AI Agent (MCP).', 'digispot-ai' );
	}

	/* ---------------------------------------------------------- MCP server */

	/** Digispot abilities in shared groups, as tools on the adapter's default server. */
	public static function add_to_default_server( $config ) {
		if ( ! is_array( $config ) || ! function_exists( 'wp_get_abilities' ) ) {
			return $config;
		}
		$names = array();
		foreach ( (array) wp_get_abilities() as $ability ) {
			if ( is_object( $ability ) && self::is_ours( $ability->get_name() ) && self::group_enabled( (string) $ability->get_category() ) ) {
				$meta = method_exists( $ability, 'get_meta' ) ? (array) $ability->get_meta() : array();
				if ( 'tool' !== ( $meta['mcp']['type'] ?? 'tool' ) ) {
					continue; // Playbooks are prompts, discovered by the adapter on their own.
				}
				$names[] = (string) $ability->get_name();
			}
		}
		$config['tools'] = array_values( array_unique( array_merge( (array) ( $config['tools'] ?? array() ), $names ) ) );
		return $config;
	}

	/**
	 * The site runs on a developer machine: localhost, a loopback IP, or a .test / .local /
	 * .localhost name. Read from home_url on every call, so a database copied to a real
	 * domain is never treated as local.
	 */
	public static function is_local_host() {
		$host = strtolower( trim( (string) wp_parse_url( home_url(), PHP_URL_HOST ), '[]' ) );
		return in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) || (bool) preg_match( '/\.(test|local|localhost)$/', $host );
	}

	/** Turn local testing mode on or off; it only ever takes effect on a local address. */
	public static function set_local_testing( $on ) {
		$s                  = self::state();
		$s['local_testing'] = (bool) $on;
		self::save( $s );
	}

	/** Local testing mode is on and this site is on a local address. */
	public static function local_testing_active() {
		return self::state()['local_testing'] && self::is_local_host();
	}

	/**
	 * wp_is_application_passwords_available: WordPress allows application passwords only
	 * over HTTPS or with WP_ENVIRONMENT_TYPE=local. Local testing mode lets an agency try
	 * AI agents on a plain-http local copy before rolling out; it never applies elsewhere.
	 *
	 * @param bool $available Availability so far.
	 * @return bool
	 */
	public static function allow_local_app_passwords( $available ) {
		return $available || self::local_testing_active();
	}

	/** Route of Digispot's own MCP server: /wp-json/mcp/digispot-ai. */
	const SERVER_ROUTE = 'digispot-ai';

	/** @var bool Digispot's own MCP server was created this request. */
	private static $server_ready = false;

	/**
	 * mcp_adapter_init: Digispot's own MCP server, named for the plugin, with only
	 * Digispot tools and playbooks. The adapter's default server keeps them too
	 * (add_to_default_server), so agents set up against that URL keep working.
	 *
	 * @param object $adapter WP\MCP\Core\McpAdapter.
	 */
	public static function register_server( $adapter ) {
		if ( ! is_object( $adapter ) || ! method_exists( $adapter, 'create_server' ) || ! class_exists( 'WP\MCP\Transport\HttpTransport' ) ) {
			return;
		}
		$tools   = self::add_to_default_server( array() )['tools'] ?? array();
		$prompts = array();
		foreach ( function_exists( 'wp_get_abilities' ) ? (array) wp_get_abilities() : array() as $ability ) {
			$meta = is_object( $ability ) && method_exists( $ability, 'get_meta' ) ? (array) $ability->get_meta() : array();
			if ( is_object( $ability ) && self::is_ours( $ability->get_name() ) && 'prompt' === ( $meta['mcp']['type'] ?? '' ) ) {
				$prompts[] = (string) $ability->get_name();
			}
		}
		$result = $adapter->create_server(
			self::SERVER_ROUTE,
			'mcp',
			self::SERVER_ROUTE,
			'Digispot AI SEO',
			__( 'SEO audits, fixes, keywords and site data from the Digispot AI plugin.', 'digispot-ai' ),
			DIGISPOT_AI_VERSION,
			array( 'WP\MCP\Transport\HttpTransport' ),
			class_exists( 'WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler' ) ? 'WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler' : null,
			class_exists( 'WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler' ) ? 'WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler' : null,
			$tools,
			array(),
			$prompts
		);
		self::$server_ready = ! is_wp_error( $result );
	}

	/** The MCP URL agents should use: Digispot's own server, or the adapter's default when it could not be created. */
	public static function endpoint() {
		return rest_url( self::$server_ready ? 'mcp/' . self::SERVER_ROUTE : 'mcp/mcp-adapter-default-server' );
	}

	/** tools/list: hide Digispot tools the user cannot run, unshared groups, and any denied tool. */
	public static function filter_tools_list( $tools ) {
		if ( ! is_array( $tools ) || ! function_exists( 'wp_get_abilities' ) ) {
			return $tools;
		}
		$read_only = ! Digispot_Agent_Credential::can_write();
		// Read-only and suggest-only apps are not offered other plugins' change tools.
		$hidden    = class_exists( 'Digispot_Agent_Guard' ) && ( $read_only || Digispot_Agent_Credential::suggest_only() ) ? Digispot_Agent_Guard::foreign_write_tools() : array();
		$denied    = class_exists( 'Digispot_Agent_Guard' ) ? Digispot_Agent_Guard::settings()['deny'] : array();
		foreach ( (array) wp_get_abilities() as $ability ) {
			$name = is_object( $ability ) ? (string) $ability->get_name() : '';
			if ( in_array( $name, $denied, true ) ) {
				$hidden[ $name ]                          = true;
				$hidden[ str_replace( '/', '-', $name ) ] = true;
				continue;
			}
			if ( ! self::is_ours( $name ) ) {
				continue;
			}
			// An app approved to read only is not offered the tools that change things.
			$writes = $read_only && empty( ( (array) $ability->get_meta() )['annotations']['readonly'] );
			if ( $writes || ! self::user_can( self::$caps[ $name ] ?? 'manage_options' ) || ! self::group_enabled( (string) $ability->get_category() ) ) {
				$hidden[ $name ]                          = true;
				$hidden[ str_replace( '/', '-', $name ) ] = true;
			}
		}
		if ( ! $hidden ) {
			return $tools;
		}
		return array_values(
			array_filter(
				$tools,
				static function ( $tool ) use ( $hidden ) {
					$name = is_object( $tool ) && method_exists( $tool, 'getName' ) ? (string) $tool->getName() : '';
					return ! isset( $hidden[ $name ] );
				}
			)
		);
	}

	/* ------------------------------------------------------------- gateway */

	/**
	 * True when the matched route is served by the MCP Adapter (any server,
	 * any namespace). Runs after WordPress's case-insensitive route match.
	 *
	 * @param array $handler Matched route handler.
	 */
	private static function is_mcp_handler( $handler ) {
		$cb = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		if ( is_array( $cb ) && isset( $cb[0] ) ) {
			$class = is_object( $cb[0] ) ? get_class( $cb[0] ) : (string) $cb[0];
			return 0 === strpos( ltrim( $class, '\\' ), 'WP\\MCP\\' );
		}
		return false;
	}

	/**
	 * rest_request_before_callbacks: time the call; with scope "all", block it
	 * while access is off; block tools/call from a paused agent or to a
	 * denied tool.
	 *
	 * @param mixed           $response Response so far.
	 * @param array           $handler  Matched handler.
	 * @param WP_REST_Request $request  Request.
	 */
	public static function gate( $response, $handler, $request ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! self::is_mcp_handler( $handler ) ) {
			// Most abilities dispatch an inner REST request: it must not clear the
			// outer abilities run before after() logs it.
			if ( '' !== self::$core_run ) {
				return $response;
			}
			self::$core_run = self::core_ability_run( $request );
			if ( '' !== self::$core_run ) {
				self::$core_request  = $request;
				self::$started       = microtime( true );
				self::$guard_blocked = false;
			}
			return $response;
		}
		self::$started       = microtime( true );
		self::$logged        = false;
		self::$in_mcp        = true;
		self::$guard_blocked = false;
		$blocked             = ( ! self::is_on() && 'all' === self::state()['scope'] )
			? new WP_Error( 'digispot_mcp_off', self::off_message(), array( 'status' => 403 ) )
			: self::guard_tool_calls( $request );
		if ( ! is_wp_error( $blocked ) ) {
			return $response;
		}
		self::record( $request, 403, true, self::session_id( $request ) );
		self::$logged = true;
		return $blocked;
	}

	/**
	 * Pause and deny list for tools/call over HTTP, for every plugin's tools.
	 * WordPress runs the ability guard hooks only from 7.1, so without this a
	 * paused agent could still call another plugin's tools on 6.9/7.0.
	 *
	 * @param WP_REST_Request $request MCP request.
	 * @return true|WP_Error
	 */
	private static function guard_tool_calls( $request ) {
		if ( ! $request instanceof WP_REST_Request || ! class_exists( 'Digispot_Agent_Guard' ) ) {
			return true;
		}
		try {
			$tools = array_filter( explode( ', ', self::parse_rpc( $request )[1] ) );
			if ( ! $tools ) {
				return true;
			}
			Digispot_Agent_Guard::hold_new_network();
			return Digispot_Agent_Guard::check_tool_calls( $tools );
		} catch ( \Throwable $e ) {
			return true; // Fail open, like the guard itself.
		}
	}

	/**
	 * rest_request_before_callbacks (6): agent accounts may write only
	 * through MCP tools. The MCP request itself passes; see agent_rest_write_gate().
	 *
	 * @param mixed           $response Response so far.
	 * @param array           $handler  Matched handler.
	 * @param WP_REST_Request $request  Request.
	 */
	public static function account_gate( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || self::is_mcp_handler( $handler ) ) {
			return $response;
		}
		return self::agent_rest_write_gate( $response, $request );
	}

	/**
	 * authenticate (30, after application passwords at 20): agent accounts
	 * cannot use XML-RPC, which accepts application passwords too and would
	 * skip every guardrail.
	 *
	 * @param WP_User|WP_Error|null $user Authenticated user so far.
	 * @return WP_User|WP_Error|null
	 */
	public static function refuse_agent_xmlrpc( $user ) {
		if ( $user instanceof WP_User && defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST && get_user_meta( $user->ID, 'digispot_agent_account', true ) ) {
			return new WP_Error( 'digispot_agent_xmlrpc', __( 'This AI agent account can change the site only through its MCP tools, where the site owner\'s guardrails apply.', 'digispot-ai' ) );
		}
		return $user;
	}

	/**
	 * A dedicated agent account (created on the AI Agent screen) may only
	 * change the site through MCP tools, where the access switch, approvals,
	 * rate limits and protected pages apply. Its application password is
	 * refused on every other REST write (Digispot routes and WordPress's own
	 * posts, media, users…). Reads stay open; a write dispatched internally by
	 * an MCP tool runs inside the MCP request and is allowed.
	 *
	 * @param mixed           $response Response so far.
	 * @param WP_REST_Request $request  Request.
	 */
	private static function agent_rest_write_gate( $response, $request ) {
		if ( self::$in_mcp || ! $request instanceof WP_REST_Request ) {
			return $response;
		}
		if ( in_array( strtoupper( $request->get_method() ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return $response;
		}
		$user_id = get_current_user_id();
		if ( ! Digispot_Agent_Credential::is_set() || ! $user_id || ! get_user_meta( $user_id, 'digispot_agent_account', true ) ) {
			return $response;
		}
		self::$guard_blocked = true;
		return new WP_Error(
			'digispot_agent_rest_write',
			__( 'This AI agent account can change the site only through its MCP tools, where the site owner\'s guardrails apply.', 'digispot-ai' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * rest_request_after_callbacks: log the finished MCP call.
	 *
	 * @param mixed           $response Response.
	 * @param array           $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 */
	public static function after( $response, $handler, $request ) {
		if ( '' !== self::$core_run && $request === self::$core_request ) {
			$status = is_wp_error( $response )
				? (int) ( $response->get_error_data()['status'] ?? 500 )
				: ( $response instanceof WP_HTTP_Response ? $response->get_status() : 200 );
			self::record( $request, $status, self::$guard_blocked, '', array( 'abilities/run', self::$core_run ) );
			self::$core_run     = '';
			self::$core_request = null;
			return $response;
		}
		if ( ! self::$logged && self::is_mcp_handler( $handler ) ) {
			$status = is_wp_error( $response )
				? (int) ( $response->get_error_data()['status'] ?? 500 )
				: ( $response instanceof WP_HTTP_Response ? $response->get_status() : 200 );
			// JSON-RPC carries a failed call inside an HTTP 200: log it as failed.
			if ( 200 === $status && $response instanceof WP_HTTP_Response && self::rpc_failed( $response->get_data() ) ) {
				$status = 400;
			}
			self::record( $request, $status, self::$guard_blocked, self::session_id( $request, $response ) );
			self::$logged = true;
		}
		if ( self::is_mcp_handler( $handler ) ) {
			self::$in_mcp = false;
		}
		return $response;
	}

	/**
	 * A Digispot ability run through core's abilities REST route
	 * (`/wp-abilities/v1/abilities/{name}/run`) with an application password:
	 * an agent working without the MCP adapter. Logged like an MCP call.
	 * Cookie-authenticated runs (the site's own screens) are not.
	 *
	 * @param mixed $request Request.
	 * @return string Ability name, or ''.
	 */
	private static function core_ability_run( $request ) {
		if ( ! $request instanceof WP_REST_Request ) {
			return '';
		}
		if ( ! preg_match( '#^/wp-abilities/v1/abilities/([a-z0-9-]+/[a-z0-9-]+)/run$#', (string) $request->get_route(), $m ) ) {
			return '';
		}
		// Any namespace an add-on registered (digispot-pro/ …), not only digispot/ (OPS-1).
		$ours = false;
		foreach ( self::namespaces() as $ns ) {
			if ( 0 === strpos( $m[1], $ns ) ) {
				$ours = true;
				break;
			}
		}
		return $ours && Digispot_Agent_Credential::is_set() ? $m[1] : '';
	}

	/**
	 * A JSON-RPC answer (or batch) with an error, or a tool result marked isError.
	 *
	 * @param mixed $data Response body.
	 */
	private static function rpc_failed( $data ) {
		if ( ! is_array( $data ) && ! is_object( $data ) ) {
			return false;
		}
		// In JSON-RPC, a batch request is a list of requests (indexed array).
		// A single request is an associative array or object.
		$is_batch = is_array( $data ) && isset( $data[0] );
		$messages = $is_batch ? $data : array( $data );
		foreach ( $messages as $msg ) {
			$msg_arr = (array) $msg;
			if ( ! empty( $msg_arr['error'] ) ) {
				return true;
			}
			if ( isset( $msg_arr['result'] ) ) {
				$res_arr = (array) $msg_arr['result'];
				if ( ! empty( $res_arr['isError'] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Is an MCP Adapter request being served right now? */
	public static function in_mcp_request() {
		return self::$in_mcp;
	}

	/** A guardrail blocked a call: the activity row is flagged. */
	public static function mark_blocked() {
		self::$guard_blocked = true;
	}

	/* --------------------------------------------------------- activity log */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'digispot_agent_activity';
	}

	public static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			app_uuid VARCHAR(36) NOT NULL DEFAULT '',
			app_name VARCHAR(100) NOT NULL DEFAULT '',
			client VARCHAR(120) NOT NULL DEFAULT '',
			ip VARCHAR(45) NOT NULL DEFAULT '',
			rpc_method VARCHAR(60) NOT NULL DEFAULT '',
			tool VARCHAR(160) NOT NULL DEFAULT '',
			session_id VARCHAR(64) NOT NULL DEFAULT '',
			status SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			blocked TINYINT(1) NOT NULL DEFAULT 0,
			duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY app_uuid (app_uuid)
		) {$charset};"
		);
		update_option( self::DB_OPTION, self::DB_VERSION, true );
	}

	/** Version-gated schema check (on init; one autoloaded option read). */
	public static function ensure_table() {
		if ( self::DB_VERSION !== get_option( self::DB_OPTION ) ) {
			self::create_table();
		}
	}

	private static function clean( $value, $max ) {
		return substr( sanitize_text_field( (string) $value ), 0, $max );
	}

	/** JSON-RPC method, tool name(s) and client name from an MCP request body. */
	private static function parse_rpc( WP_REST_Request $request ) {
		$body     = $request->get_json_params();
		$body     = is_array( $body ) ? $body : array();
		$is_batch = isset( $body[0] ) && is_array( $body[0] );
		$messages = $is_batch ? $body : array( $body );
		$methods  = array();
		$tools    = array();
		$client   = '';
		foreach ( $messages as $msg ) {
			if ( ! is_array( $msg ) ) {
				continue;
			}
			$m         = (string) ( $msg['method'] ?? '' );
			$params    = is_array( $msg['params'] ?? null ) ? $msg['params'] : array();
			$methods[] = $m;
			if ( 'tools/call' === $m ) {
				$args = is_array( $params['arguments'] ?? null ) ? $params['arguments'] : array();
				$name = (string) ( $params['name'] ?? '' );
				// Only the adapter's own execute tool names the real ability in its arguments; any
				// other tool is judged by its own name, so an extra argument cannot rename it.
				if ( 0 === strpos( $name, 'mcp-adapter' ) && isset( $args['ability_name'] ) && is_string( $args['ability_name'] ) ) {
					$name = $args['ability_name'];
				}
				$tools[] = $name;
			}
			if ( 'initialize' === $m && is_array( $params['clientInfo'] ?? null ) ) {
				$client = trim( ( $params['clientInfo']['name'] ?? '' ) . ' ' . ( $params['clientInfo']['version'] ?? '' ) );
			}
		}
		$method = $is_batch ? 'batch' : ( $methods[0] ?? '' );
		if ( '' === $method ) {
			$method = $request->get_method();
		}
		if ( '' === $client ) {
			$client = (string) $request->get_header( 'user_agent' );
		}
		return array( $method, implode( ', ', array_filter( $tools ) ), $client );
	}

	/** Caller IP through the trusted proxies, masked when the site asked for it. */
	public static function client_ip() {
		$s  = Digispot_Agent_Guard::settings();
		$ip = Digispot_Client_Ip::resolve( $s['trusted_proxies'], $s['cloudflare'] );
		return $s['mask_ip'] ? Digispot_Client_Ip::mask( $ip ) : $ip;
	}

	/** An IP for display: masked when masking is on (covers rows logged before it was). */
	private static function shown_ip( $ip ) {
		$ip = (string) $ip;
		return ( '' !== $ip && Digispot_Agent_Guard::settings()['mask_ip'] ) ? Digispot_Client_Ip::mask( $ip ) : $ip;
	}

	/**
	 * The MCP session: the client's Mcp-Session-Id header, or the one the
	 * adapter issues in its initialize response.
	 *
	 * @param WP_REST_Request $request  Request.
	 * @param mixed           $response Response (null when blocked before the handler ran).
	 */
	private static function session_id( WP_REST_Request $request, $response = null ) {
		$id = (string) $request->get_header( 'Mcp-Session-Id' );
		if ( '' === $id && $response instanceof WP_HTTP_Response ) {
			foreach ( $response->get_headers() as $name => $value ) {
				if ( 0 === strcasecmp( (string) $name, 'Mcp-Session-Id' ) ) {
					$id = (string) $value;
					break;
				}
			}
		}
		return substr( (string) preg_replace( '/[^A-Za-z0-9._:-]/', '', $id ), 0, 64 );
	}

	/**
	 * @param WP_REST_Request $request  Request.
	 * @param int             $status   HTTP status.
	 * @param bool            $blocked  A guardrail refused it.
	 * @param string          $session  MCP session id.
	 * @param array|null      $call     [ method, tool ] when not an MCP JSON-RPC body (core abilities run).
	 */
	private static function record( WP_REST_Request $request, $status, $blocked, $session = '', $call = null ) {
		$user_id = get_current_user_id();
		// Only accounts that could use Digispot data are logged; anyone lower
		// could otherwise fill the table with requests.
		if ( ! $user_id || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		try {
			global $wpdb;
			list( $method, $tool, $client ) = self::parse_rpc( $request );
			if ( is_array( $call ) ) {
				list( $method, $tool ) = $call;
			}
			$uuid     = Digispot_Agent_Credential::id();
			$app_name = Digispot_Agent_Credential::name();
			$table = self::table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$first = ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE app_uuid = %s AND user_id = %d LIMIT 1", substr( $uuid, 0, 36 ), $user_id ) );
			$row   = array(
				'created_at'  => current_time( 'mysql', true ),
				'user_id'     => $user_id,
				'app_uuid'    => substr( $uuid, 0, 36 ),
				'app_name'    => self::clean( $app_name, 100 ),
				'client'      => self::clean( $client, 120 ),
				'ip'          => self::client_ip(),
				'rpc_method'  => self::clean( $method, 60 ),
				'tool'        => self::clean( $tool, 160 ),
				'session_id'  => (string) $session,
				'status'      => (int) $status,
				'blocked'     => $blocked ? 1 : 0,
				'duration_ms' => null === self::$started ? 0 : (int) round( ( microtime( true ) - self::$started ) * 1000 ),
			);
			$wpdb->insert( $table, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$row['id'] = (int) $wpdb->insert_id; // Before do_action: listeners insert elsewhere and move insert_id.
			/**
			 * An MCP call was logged.
			 *
			 * @param array $row        The activity row.
			 * @param bool  $first_seen First call from this credential.
			 */
			do_action( 'digispot_mcp_activity_recorded', $row, $first );
			if ( 1 === wp_rand( 1, 50 ) ) {
				self::prune();
			}
		} catch ( \Throwable $e ) {
			if ( class_exists( 'Digispot_Logger' ) ) {
				Digispot_Logger::error( 'MCP activity log failed: ' . $e->getMessage() );
			}
		}
	}

	/** Drop rows past retention, and anything beyond MAX_ROWS. */
	public static function prune() {
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - self::RETENTION * DAY_IN_SECONDS ) ) );
		$max = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
		if ( $max > self::MAX_ROWS ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d", $max - self::MAX_ROWS ) );
		}
		// phpcs:enable
	}

	/** Latest calls, newest first. */
	public static function recent( $limit = 50 ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, created_at, user_id, app_uuid, app_name, client, ip, rpc_method, tool, session_id, status, blocked, duration_ms FROM {$table} ORDER BY id DESC LIMIT %d", max( 1, min( 200, (int) $limit ) ) ), ARRAY_A );
		$names = array();
		foreach ( $rows as &$row ) {
			$uid = (int) $row['user_id'];
			if ( ! isset( $names[ $uid ] ) ) {
				$u             = $uid ? get_userdata( $uid ) : false;
				$names[ $uid ] = $u ? $u->user_login : '';
			}
			$row['user']        = $names[ $uid ];
			$row['ip']          = self::shown_ip( $row['ip'] );
			$row['created_at']  = mysql2date( 'c', $row['created_at'] . '+00:00', false );
			$row['id']          = (int) $row['id'];
			$row['status']      = (int) $row['status'];
			$row['blocked']     = (bool) $row['blocked'];
			$row['duration_ms'] = (int) $row['duration_ms'];
			unset( $row['user_id'] );
		}
		unset( $row );
		return $rows;
	}

	/** Access levels offered when creating an agent account, and the role each one gets. */
	const AGENT_ACCESS = array(
		'seo'   => Digispot_Role_Manager::AGENT_ROLE,
		'admin' => 'administrator',
	);

	/**
	 * Message for MCP tools that need Digispot settings (redirects, site schema, …).
	 * SEO-auditor agent accounts cannot run them until the owner sets Account access to Full access.
	 */
	public static function agent_needs_admin_message() {
		return __( 'This AI agent account is an SEO auditor, so it cannot change redirects or Digispot site settings. Ask the site owner to open Digispot AI → AI Agent (MCP) → Activity → Connected apps (or Settings → Team access → AI agent accounts) and set Account access to Full access, then retry. Guardrails and approvals still apply.', 'digispot-ai' );
	}

	/**
	 * Permission for settings-level MCP tools: true, or a WP_Error the agent can show the owner.
	 *
	 * @return true|WP_Error|false
	 */
	public static function settings_tool_permission() {
		if ( ( new Digispot_Role_Manager() )->can_manage_settings() ) {
			return true;
		}
		if ( Digispot_Role_Manager::is_agent_account() ) {
			return new WP_Error( 'digispot_agent_needs_admin', self::agent_needs_admin_message(), array( 'status' => 403 ) );
		}
		return false;
	}

	private static function app_passwords_off() {
		if ( ! function_exists( 'wp_is_application_passwords_available' ) || ! wp_is_application_passwords_available() ) {
			return new WP_Error( 'app_passwords_off', __( 'Application passwords are turned off on this site (often by a security plugin or because the site is not on HTTPS). Turn them on, then try again.', 'digispot-ai' ), array( 'status' => 409 ) );
		}
		return null;
	}

	/**
	 * A unique, valid email for an agent account. WordPress requires an email to
	 * edit a user in wp-admin; agents are not real people, so we use the reserved
	 * .invalid TLD (RFC 2606) and never send mail there.
	 */
	private static function agent_email_for_login( string $login ) {
		$local = preg_replace( '/[^a-z0-9._+-]+/i', '-', $login );
		$local = trim( (string) $local, '.-_' );
		$local = '' !== $local ? strtolower( $local ) : 'digispot-agent';
		$base  = $local . '@agents.digispot.invalid';
		$email = $base;
		for ( $i = 2; email_exists( $email ); $i++ ) {
			$email = $local . '+' . $i . '@agents.digispot.invalid';
		}
		return $email;
	}

	/**
	 * Ensure an agent user has a valid email so WordPress Users → Edit works.
	 * Older accounts were created without one and fail save with "email is not correct".
	 */
	public static function ensure_agent_email( $user_id ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! get_user_meta( $user->ID, 'digispot_agent_account', true ) ) {
			return false;
		}
		if ( is_email( $user->user_email ) ) {
			return true;
		}
		$r = wp_update_user(
			array(
				'ID'         => $user->ID,
				'user_email' => self::agent_email_for_login( $user->user_login ),
			)
		);
		return ! is_wp_error( $r );
	}

	/**
	 * One click account for an AI agent: a new user and an application password
	 * for it. 'seo' gives the Digispot Agent role (edit content + Digispot SEO,
	 * no settings/plugins/users); 'admin' gives Administrator, which also opens
	 * the site-wide tools (redirects, site settings). Either way the account
	 * changes the site only through MCP tools, where guardrails and approvals
	 * apply. The password is returned once.
	 *
	 * @param string $label  Application-password name shown in the activity log (e.g. "Claude").
	 * @param string $access 'seo' or 'admin'.
	 * @return array{user_id:int, username:string, app_password:string, app_name:string, access:string}|WP_Error
	 */
	public static function create_agent_user( $label = '', $access = 'seo', $with_password = true ) {
		// An OAuth sign-in needs no application password, so it works where they are turned off.
		$off = $with_password ? self::app_passwords_off() : null;
		if ( $off ) {
			return $off;
		}
		$access = isset( self::AGENT_ACCESS[ $access ] ) ? $access : 'seo';
		( new Digispot_Role_Manager() )->ensure_agent_role();

		$base  = 'digispot-agent';
		$login = $base;
		for ( $i = 2; username_exists( $login ); $i++ ) {
			$login = $base . '-' . $i;
		}
		$label   = '' !== trim( (string) $label ) ? mb_substr( sanitize_text_field( (string) $label ), 0, 60 ) : 'AI agent';
		$user_id = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_pass'    => wp_generate_password( 32, true, true ),
				'user_email'   => self::agent_email_for_login( $login ),
				'role'         => self::AGENT_ACCESS[ $access ],
				/* translators: %s: agent name, e.g. Claude */
				'display_name' => sprintf( __( '%s (AI agent)', 'digispot-ai' ), $label ),
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		update_user_meta( $user_id, 'digispot_agent_account', 1 );
		if ( ! $with_password ) {
			return array(
				'user_id'      => (int) $user_id,
				'username'     => $login,
				'app_password' => '',
				'app_name'     => $label,
				'access'       => $access,
			);
		}
		$created = WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => $label ) );
		if ( is_wp_error( $created ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $user_id );
			return $created;
		}
		return array(
			'user_id'      => (int) $user_id,
			'username'     => $login,
			'app_password' => (string) $created[0],
			'app_name'     => $label,
			'access'       => $access,
		);
	}

	/** The agent account behind $user_id, or an error when it is not one. */
	private static function agent_user( $user_id ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! get_user_meta( $user->ID, 'digispot_agent_account', true ) ) {
			return new WP_Error( 'digispot_not_agent', __( 'That user is not an AI agent account.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		return $user;
	}

	/**
	 * Every account created on the AI Agent screen, so the screen can list them
	 * after a reload: access level and the application passwords each holds.
	 *
	 * @return array<int, array{user_id:int, username:string, display_name:string, access:string, created_at:string, passwords:array}>
	 */
	public static function agent_accounts() {
		$out = array();
		foreach ( get_users( array( 'meta_key' => 'digispot_agent_account', 'orderby' => 'registered', 'order' => 'DESC', 'number' => 50 ) ) as $user ) {
			self::ensure_agent_email( $user->ID );
			$user = get_userdata( $user->ID );
			if ( ! $user ) {
				continue;
			}
			$passwords = array();
			if ( class_exists( 'WP_Application_Passwords' ) ) {
				foreach ( (array) WP_Application_Passwords::get_user_application_passwords( $user->ID ) as $item ) {
					$passwords[] = array(
						'uuid'      => (string) $item['uuid'],
						'name'      => (string) $item['name'],
						'last_used' => ! empty( $item['last_used'] ) ? gmdate( 'c', (int) $item['last_used'] ) : null,
					);
				}
			}
			$out[] = array(
				'user_id'      => (int) $user->ID,
				'username'     => $user->user_login,
				'display_name' => $user->display_name,
				'access'       => user_can( $user, 'manage_options' ) ? 'admin' : 'seo',
				'created_at'   => mysql2date( 'c', $user->user_registered . '+00:00', false ),
				'edit_url'     => get_edit_user_link( $user->ID ),
				'passwords'    => $passwords,
			);
		}
		return $out;
	}

	/**
	 * A new application password for an existing agent account (WordPress
	 * shows a password only once, so this is how a lost one is replaced).
	 *
	 * @return array{user_id:int, username:string, app_password:string, app_name:string, access:string}|WP_Error
	 */
	public static function new_agent_password( $user_id, $label = '' ) {
		$off = self::app_passwords_off();
		if ( $off ) {
			return $off;
		}
		$user = self::agent_user( $user_id );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		$label   = '' !== trim( (string) $label ) ? mb_substr( sanitize_text_field( (string) $label ), 0, 60 ) : 'AI agent';
		$created = WP_Application_Passwords::create_new_application_password( $user->ID, array( 'name' => $label ) );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		return array(
			'user_id'      => (int) $user->ID,
			'username'     => $user->user_login,
			'app_password' => (string) $created[0],
			'app_name'     => $label,
			'access'       => user_can( $user, 'manage_options' ) ? 'admin' : 'seo',
		);
	}

	/**
	 * Delete an agent account and its application passwords. Anything it
	 * authored goes to the administrator deleting it.
	 */
	public static function delete_agent_user( $user_id ) {
		$user = self::agent_user( $user_id );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		if ( (int) $user->ID === get_current_user_id() ) {
			return new WP_Error( 'digispot_own_account', __( 'You cannot delete the account you are signed in with.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		if ( class_exists( 'WP_Application_Passwords' ) ) {
			WP_Application_Passwords::delete_all_application_passwords( $user->ID );
		}
		return wp_delete_user( $user->ID, get_current_user_id() )
			? true
			: new WP_Error( 'digispot_delete_failed', __( 'The account could not be deleted.', 'digispot-ai' ), array( 'status' => 500 ) );
	}

	/** Switch an agent account between 'seo' (Digispot Agent role) and 'admin' (Administrator). */
	public static function set_agent_access( $user_id, $access ) {
		if ( ! isset( self::AGENT_ACCESS[ $access ] ) ) {
			return new WP_Error( 'digispot_bad_access', __( 'Choose SEO auditor or Full access.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		$user = self::agent_user( $user_id );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		if ( (int) $user->ID === get_current_user_id() ) {
			return new WP_Error( 'digispot_own_access', __( 'You cannot change your own access here.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		( new Digispot_Role_Manager() )->ensure_agent_role();
		$user->set_role( self::AGENT_ACCESS[ $access ] );
		return true;
	}

	/**
	 * The whole activity log (retention window) as CSV text, newest first.
	 * IPs follow the masking setting.
	 */
	public static function export_csv() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT created_at, user_id, app_name, client, ip, rpc_method, tool, session_id, status, blocked, duration_ms FROM {$table} ORDER BY id DESC LIMIT %d", self::MAX_ROWS ), ARRAY_A );
		$out  = array( array( 'time_utc', 'user', 'agent', 'client', 'ip', 'method', 'tools', 'session', 'http_status', 'blocked', 'duration_ms' ) );
		$names = array();
		foreach ( $rows as $r ) {
			$uid = (int) $r['user_id'];
			if ( ! isset( $names[ $uid ] ) ) {
				$u             = $uid ? get_userdata( $uid ) : false;
				$names[ $uid ] = $u ? $u->user_login : '';
			}
			$out[] = array( $r['created_at'], $names[ $uid ], $r['app_name'], $r['client'], self::shown_ip( $r['ip'] ), $r['rpc_method'], $r['tool'], $r['session_id'], (int) $r['status'], $r['blocked'] ? 'yes' : 'no', (int) $r['duration_ms'] );
		}
		if ( ! class_exists( 'Digispot_SEO_CSV' ) ) {
			require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-seo-csv.php';
		}
		return Digispot_SEO_CSV::build( $out );
	}

	/**
	 * One row per credential seen in the log (retention window), with whether
	 * the application password still exists.
	 */
	public static function agents() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			"SELECT g.user_id, g.app_uuid, g.calls, g.blocked, g.first_seen, g.last_seen, l.app_name, l.client, l.ip
			FROM (
				SELECT user_id, app_uuid, MAX(id) AS last_id, COUNT(*) AS calls, SUM(blocked) AS blocked, MIN(created_at) AS first_seen, MAX(created_at) AS last_seen
				FROM {$table} WHERE user_id > 0 GROUP BY user_id, app_uuid ORDER BY last_id DESC LIMIT 50
			) g
			JOIN {$table} l ON l.id = g.last_id
			ORDER BY g.last_id DESC",
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$user  = get_userdata( (int) $r['user_id'] );
			$uuid  = (string) $r['app_uuid'];
			$item  = Digispot_Agent_Credential::describe( (int) $r['user_id'], $uuid );
			$key   = '' !== $uuid ? strtolower( $uuid ) : 'user-' . (int) $r['user_id'];
			$out[] = array(
				'key'        => $key,
				'paused'     => class_exists( 'Digispot_Agent_Guard' ) && Digispot_Agent_Guard::is_paused( $key ),
				// Paused by "hold new networks": the network it called from, and when.
				'held'       => class_exists( 'Digispot_Agent_Guard' ) ? ( Digispot_Agent_Guard::settings()['held'][ $key ] ?? null ) : null,
				// Application passwords only; an OAuth grant's level is on its Connected apps row.
				'level'      => is_array( $item ) && Digispot_Agent_Credential::APP_PASSWORD === $item['kind'] && class_exists( 'Digispot_Agent_Guard' ) ? Digispot_Agent_Guard::level_for( $uuid ) : null,
				'writes'     => class_exists( 'Digispot_Agent_Guard' ) ? Digispot_Agent_Guard::usage( $key ) : array( 'hour' => 0, 'day' => 0 ),
				'user_id'    => (int) $r['user_id'],
				'user'       => $user ? $user->user_login : '',
				'roles'      => $user ? array_values( (array) $user->roles ) : array(),
				'is_admin'   => $user ? user_can( $user, 'manage_options' ) : false,
				'app_uuid'   => $uuid,
				'kind'       => is_array( $item ) ? $item['kind'] : '',
				'app_name'   => is_array( $item ) ? (string) $item['name'] : (string) $r['app_name'],
				'revoked'    => '' !== $uuid && ! is_array( $item ),
				'client'     => (string) $r['client'],
				'ip'         => self::shown_ip( $r['ip'] ),
				'ip_masked'  => class_exists( 'Digispot_Agent_Guard' ) && Digispot_Agent_Guard::settings()['mask_ip'],
				'calls'      => (int) $r['calls'],
				'blocked'    => (int) $r['blocked'],
				'first_seen' => mysql2date( 'c', $r['first_seen'] . '+00:00', false ),
				'last_seen'  => mysql2date( 'c', $r['last_seen'] . '+00:00', false ),
			);
		}
		return $out;
	}

	/** Revoke an agent's application password or OAuth sign-in (grant). */
	public static function revoke( $user_id, $uuid ) {
		if ( ! current_user_can( 'edit_user', (int) $user_id ) ) {
			return false;
		}
		$grant = class_exists( 'Digispot_Mcp_OAuth_Store' ) ? Digispot_Mcp_OAuth_Store::grant( (string) $uuid ) : null;
		if ( $grant && (int) $grant['user_id'] === (int) $user_id ) {
			return empty( $grant['revoked_at'] ) && Digispot_Mcp_OAuth_Store::revoke( (string) $uuid );
		}
		if ( ! class_exists( 'WP_Application_Passwords' ) ) {
			return false;
		}
		return true === WP_Application_Passwords::delete_application_password( (int) $user_id, (string) $uuid );
	}

	/**
	 * Create an API token (wp-admin only) running as the agent account this name
	 * used before, or a new one.
	 *
	 * @param string $name            Label shown in Connected apps.
	 * @param bool   $write           OAuth write scope (SEO changes).
	 * @param int    $lifetime        Seconds, or 0 until revoked.
	 * @param string $account_access  'seo' (SEO auditor) or 'admin' (Full access).
	 * @return array|WP_Error {token, grant_id, app}
	 */
	public static function create_api_token( $name, $level, $lifetime, $account_access = 'seo' ) {
		$name           = '' !== trim( (string) $name ) ? mb_substr( sanitize_text_field( (string) $name ), 0, 60 ) : __( 'Automation', 'digispot-ai' );
		$account_access = isset( self::AGENT_ACCESS[ $account_access ] ) ? $account_access : 'seo';
		$user_id        = Digispot_Mcp_OAuth_Store::last_account_for( $name );
		if ( ! $user_id ) {
			$account = self::create_agent_user( $name, $account_access, false );
			if ( is_wp_error( $account ) ) {
				return $account;
			}
			$user_id = (int) $account['user_id'];
		} else {
			$set = self::set_agent_access( $user_id, $account_access );
			if ( is_wp_error( $set ) ) {
				return $set;
			}
		}
		$created = Digispot_Mcp_OAuth_Store::create_api_token( $name, $user_id, get_current_user_id(), (string) $level, (int) $lifetime );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$app = current( wp_list_filter( self::oauth_apps(), array( 'grant_id' => $created['grant_id'] ) ) );
		return array(
			'token'    => $created['token'],
			'grant_id' => $created['grant_id'],
			'app'      => $app ? $app : null,
		);
	}

	/**
	 * Apps connected with OAuth sign-in that are still live, for the Activity tab.
	 *
	 * @return array<int, array{grant_id: string, kind: string, app_name: string, user_id: int, user: string, level: string, expires_at: string|null, created_at: string, last_used: string|null}>
	 */
	public static function oauth_apps() {
		if ( ! class_exists( 'Digispot_Mcp_OAuth_Store' ) ) {
			return array();
		}
		$out = array();
		foreach ( Digispot_Mcp_OAuth_Store::live_grants() as $g ) {
			$user_id = (int) $g['user_id'];
			$user    = get_userdata( $user_id );
			if ( ! $user ) {
				// Its account was deleted (before 1.0.3, or with the module off): the app
				// can no longer sign in, so it is not a connected app.
				Digispot_Mcp_OAuth_Store::revoke( (string) $g['grant_id'] );
				continue;
			}
			self::ensure_agent_email( $user_id );
			$out[] = array(
				'grant_id'   => (string) $g['grant_id'],
				// token = API token made in wp-admin; oauth = an app that signed in through the browser.
				'kind'       => Digispot_Mcp_OAuth_Store::API_CLIENT === $g['client_id'] ? 'token' : 'oauth',
				'app_name'   => (string) $g['client_name'],
				'user_id'    => $user_id,
				'user'       => $user ? $user->display_name : '',
				// Role of the agent account (seo vs admin). Separate from OAuth "write" scope.
				'access'     => $user && user_can( $user, 'manage_options' ) ? 'admin' : 'seo',
				// read | suggest | write: what the owner approved the app to do.
				'level'      => Digispot_Mcp_OAuth_Store::level( $g ),
				'expires_at' => $g['expires_at'] ? mysql2date( 'c', $g['expires_at'] . '+00:00', false ) : null,
				'created_at' => mysql2date( 'c', $g['created_at'] . '+00:00', false ),
				'last_used'  => $g['last_used'] ? mysql2date( 'c', $g['last_used'] . '+00:00', false ) : null,
				// Pause state lives on the guard by agent key (= grant id), also before the app's first call.
				'paused'     => class_exists( 'Digispot_Agent_Guard' ) && Digispot_Agent_Guard::is_paused( strtolower( (string) $g['grant_id'] ) ),
			);
		}
		return $out;
	}
}
