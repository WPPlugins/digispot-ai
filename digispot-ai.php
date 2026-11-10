<?php
/**
 * Plugin Name: Digispot AI
 * Description: SEO optimization powered by Digispot AI
 * Version: 1.0.4
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: Digispot AI
 * Author URI: https://digispot.ai
 * Text Domain: digispot-ai
 * Domain Path: /languages
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

// If this file is called directly, abort.
if (!defined('WPINC')) {
    die;
}

define('DIGISPOT_AI_VERSION', '1.0.4');
/**
 * Add-on API version (integer). An add-on such as Digispot AI Pro declares the version it
 * was built against when it registers (Digispot_Addons::register()); a different number
 * means the hooks, module contract, REST helpers or window.digispotAi surface changed in a
 * way the add-on cannot rely on. Bump only on a breaking change; additive changes keep it.
 */
define('DIGISPOT_AI_ADDON_API_VERSION', 1);
define('DIGISPOT_AI_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('DIGISPOT_AI_PLUGIN_URL', plugin_dir_url(__FILE__));

/**
 * Optional bundled Client ID fallback (public). Left empty on purpose —
 * personal/developer OAuth Client IDs must never ship in the plugin.
 *
 * Production / shared proxy: Client ID comes from
 * https://wordpress.digispot.ai/oauth/config (matches Cloud Run secret).
 * Local/self-hosted: set DIGISPOT_GOOGLE_CLIENT_ID or digispot_google_client_id
 * to the same Client ID as your OAuth proxy secret.
 */
if (! defined('DIGISPOT_GOOGLE_CLIENT_ID_DEFAULT')) {
	define('DIGISPOT_GOOGLE_CLIENT_ID_DEFAULT', '');
}

/**
 * Whether this WordPress install looks like local/dev (not a public site).
 * Used to gate local-oauth-config.php so a copied-up file cannot break production.
 */
function digispot_ai_is_local_site() {
	if (defined('DIGISPOT_ALLOW_LOCAL_OAUTH') && DIGISPOT_ALLOW_LOCAL_OAUTH) {
		return true;
	}

	$candidates = array();
	if (defined('WP_HOME') && WP_HOME) {
		$candidates[] = (string) WP_HOME;
	}
	if (defined('WP_SITEURL') && WP_SITEURL) {
		$candidates[] = (string) WP_SITEURL;
	}
	if (function_exists('get_option')) {
		$candidates[] = (string) get_option('home', '');
		$candidates[] = (string) get_option('siteurl', '');
	}

	foreach ($candidates as $url) {
		if (digispot_ai_url_is_local($url)) {
			return true;
		}
	}

	return false;
}

/**
 * @param string $url Site or home URL.
 * @return bool
 */
function digispot_ai_url_is_local($url) {
	if (! is_string($url) || '' === $url) {
		return false;
	}
	$host = function_exists('wp_parse_url')
		? wp_parse_url($url, PHP_URL_HOST)
		: wp_parse_url($url, PHP_URL_HOST);
	if (! is_string($host) || '' === $host) {
		return false;
	}
	$host = strtolower($host);
	if ('localhost' === $host || '127.0.0.1' === $host || '::1' === $host) {
		return true;
	}
	// Common local TLDs (Laravel Valet, etc.)
	return (bool) preg_match('/\.(local|test|localhost)$/', $host);
}

/**
 * Public OAuth proxy base URL used by this site (no trailing slash).
 *
 * @return string
 */
function digispot_ai_get_oauth_proxy_url() {
	if (defined('DIGISPOT_OAUTH_PROXY_URL') && DIGISPOT_OAUTH_PROXY_URL) {
		$url = (string) DIGISPOT_OAUTH_PROXY_URL;
	} elseif (function_exists('get_option')) {
		$url = (string) get_option('digispot_oauth_proxy_url', 'https://wordpress.digispot.ai');
	} else {
		$url = 'https://wordpress.digispot.ai';
	}

	$url = rtrim($url, '/');
	if ('' === $url) {
		$url = 'https://wordpress.digispot.ai';
	}

	// Never leave a live site pointed at Docker/local gateways.
	if (! digispot_ai_is_local_site()
		&& preg_match('#^https?://(localhost|127\.0\.0\.1|host\.docker\.internal|host\.containers\.internal|oauth-proxy)(:\d+)?(/|$)#i', $url)
	) {
		return 'https://wordpress.digispot.ai';
	}

	return $url;
}

/**
 * Whether this site uses Digispot's shared OAuth proxy (wordpress.digispot.ai).
 *
 * @return bool
 */
function digispot_ai_uses_shared_oauth_proxy() {
	return false !== strpos(strtolower(digispot_ai_get_oauth_proxy_url()), 'wordpress.digispot.ai');
}

/**
 * Fetch the public Client ID that matches the OAuth proxy's secret.
 * Cached in a transient so Connect does not hit the network every time.
 *
 * @param bool $force_refresh Bypass cache.
 * @return string Empty string when the proxy does not expose /oauth/config yet.
 */
function digispot_ai_fetch_proxy_client_id($force_refresh = false) {
	$cache_key = 'digispot_oauth_proxy_client_id';
	if (! $force_refresh && function_exists('get_transient')) {
		$cached = get_transient($cache_key);
		if (is_string($cached) && '' !== $cached) {
			return $cached;
		}
	}

	$proxy = digispot_ai_get_oauth_proxy_url();
	if ('' === $proxy || ! function_exists('wp_remote_get')) {
		return '';
	}

	$response = wp_remote_get($proxy . '/oauth/config', array(
		'timeout' => 8,
		'headers' => array('Accept' => 'application/json'),
	));

	if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
		return '';
	}

	$body = json_decode(wp_remote_retrieve_body($response), true);
	$client_id = (is_array($body) && ! empty($body['client_id']))
		? sanitize_text_field((string) $body['client_id'])
		: '';

	if ('' !== $client_id && function_exists('set_transient')) {
		set_transient($cache_key, $client_id, DAY_IN_SECONDS);
	}

	return $client_id;
}

/**
 * Drop cached proxy Client ID (call after unauthorized_client).
 */
function digispot_ai_clear_proxy_client_id_cache() {
	if (function_exists('delete_transient')) {
		delete_transient('digispot_oauth_proxy_client_id');
	}
	if (function_exists('delete_option')) {
		delete_option('digispot_google_client_id');
	}
}

/**
 * Effective Google OAuth Client ID for this site.
 *
 * Priority:
 * 1) Live Client ID from the OAuth proxy (/oauth/config) — always matches the secret
 * 2) DIGISPOT_GOOGLE_CLIENT_ID (self-hosted / local wp-config)
 * 3) digispot_google_client_id option (local/custom proxy only — ignored on shared proxy)
 * 4) DIGISPOT_GOOGLE_CLIENT_ID_DEFAULT (empty by default; never a personal ID)
 *
 * @return string
 */
function digispot_ai_get_google_client_id() {
	// Prefer the Client ID the live proxy is actually using. This is the only
	// way to guarantee auth + token exchange use the same Google OAuth client.
	$from_proxy = digispot_ai_fetch_proxy_client_id();
	if ('' !== $from_proxy) {
		return $from_proxy;
	}

	// Shared Digispot proxy: do not use saved/custom personal Client IDs.
	// Wait for /oauth/config (or Digispot shared credentials via Cloud Run).
	if (digispot_ai_uses_shared_oauth_proxy()) {
		$default = defined('DIGISPOT_GOOGLE_CLIENT_ID_DEFAULT')
			? (string) DIGISPOT_GOOGLE_CLIENT_ID_DEFAULT
			: '';
		return $default;
	}

	if (defined('DIGISPOT_GOOGLE_CLIENT_ID') && DIGISPOT_GOOGLE_CLIENT_ID) {
		return (string) DIGISPOT_GOOGLE_CLIENT_ID;
	}

	$option = function_exists('get_option') ? (string) get_option('digispot_google_client_id', '') : '';
	if ('' !== $option) {
		return $option;
	}

	return defined('DIGISPOT_GOOGLE_CLIENT_ID_DEFAULT')
		? (string) DIGISPOT_GOOGLE_CLIENT_ID_DEFAULT
		: '';
}

/**
 * Drop a mismatched saved Client ID when using the shared Digispot proxy.
 */
function digispot_ai_maybe_clear_mismatched_google_client_id() {
	if (! function_exists('get_option') || ! function_exists('delete_option')) {
		return;
	}
	if (! digispot_ai_uses_shared_oauth_proxy()) {
		return;
	}
	// Custom saved IDs cannot work with the shared proxy's secret.
	$saved = (string) get_option('digispot_google_client_id', '');
	if ('' !== $saved) {
		delete_option('digispot_google_client_id');
	}
}
add_action('plugins_loaded', 'digispot_ai_maybe_clear_mismatched_google_client_id', 5);

/**
 * OAuth proxy URL overrides (optional, local/dev only).
 *
 * Production default: https://wordpress.digispot.ai (see google-oauth.php).
 * Local Podman/Docker: copy local-oauth-config.sample.php → local-oauth-config.php
 * or define DIGISPOT_OAUTH_PROXY_* / DIGISPOT_ALLOW_LOCAL_OAUTH in wp-config.php.
 *
 * Never load local-oauth-config.php on a non-local site URL — that file points at
 * host.containers.internal / localhost:8080 and breaks live sites (e.g. after a
 * plugin zip that accidentally included the gitignored local config).
 */
$digispot_local_oauth = DIGISPOT_AI_PLUGIN_DIR . 'local-oauth-config.php';
if (is_readable($digispot_local_oauth) && digispot_ai_is_local_site()) {
	require_once $digispot_local_oauth;
}

/**
 * Register the shared design-token stylesheet (idempotent).
 *
 * tokens.css holds the CSS custom properties (--ds-*) and self-hosted Inter @font-face
 * consumed by the React SPA and every PHP-rendered panel (Elementor, quick-edit, schema
 * metabox). Each enqueue context calls this then declares 'digispot-tokens' as a style
 * dependency so the variables are loaded before any consuming stylesheet.
 */
function digispot_register_design_tokens() {
    if (wp_style_is('digispot-tokens', 'registered')) {
        return;
    }
    $tokens_file = DIGISPOT_AI_PLUGIN_DIR . 'admin/css/tokens.css';
    wp_register_style(
        'digispot-tokens',
        DIGISPOT_AI_PLUGIN_URL . 'admin/css/tokens.css',
        array(),
        file_exists($tokens_file) ? filemtime($tokens_file) : DIGISPOT_AI_VERSION
    );
}

// Include the core class
// Lifecycle telemetry (opt-in). Loaded early so the activation/deactivation hooks
// below can reach it; uninstall.php requires this file directly.
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-telemetry.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-telemetry-admin.php';

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-digispot-ai.php';

// Include Google OAuth
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/google-oauth.php';

// Shared module-enabled helper (must load before google-services/init.php).
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/core/module-helpers.php';

// Translations for the admin app and editor bundles (entry + shared chunks).
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/core/class-script-translations.php';
Digispot_Script_Translations::boot();

// Front-end head output (title, description, canonical, robots, social cards).
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/titles-meta/init.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/frontend/class-head-context.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/frontend/class-head-manager.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/frontend/class-title-rewriter.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/compat/class-theme-compat.php';
Digispot_Theme_Compat::init();

// Page-cache purge after Digispot changes what visitors see.
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/compat/class-cache-purger.php';
Digispot_Cache_Purger::init();

// Admin-bar SEO menu + noindex warning; Digispot capability group in Members / User Role Editor.
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/frontend/class-admin-bar-notice.php';
// Editor extras: primary category, keep-modified-date on save.
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/editor/class-primary-term.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/editor/class-modified-date.php';
// Crawl cleanup (module crawl_cleanup): junk-URL redirects, search guard, REST.
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/technical/class-crawl-cleanup.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/technical/class-search-guard.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/technical/class-category-base.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/compat/class-plugin-compat.php';
Digispot_Admin_Bar_Notice::init();
Digispot_Plugin_Compat::init();

// PageSpeed Insights key + limited runPagespeed client (audits + Performance tab).
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-pagespeed-insights.php';

// Load Google Services Module (built-in feature for Google API integration)
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/google-services/init.php';

// Load Digispot Cloud bridge (rank tracking / backlinks / AI content from digispot-server)
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/cloud/init.php';

// Load multi-provider AI engine (OpenAI/Anthropic/Gemini/DeepSeek BYOK + Digispot managed)
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai/class-ai-manager.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai/class-ai-settings-rest.php';

// SEO change history + undo: records every SEO field change (editor, bulk, AI,
// fix engine, importer, agents) before any feature below can write one.
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fix-log-recorder.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fix-log-rest.php';
Digispot_Fix_Log_Recorder::init();
Digispot_Fix_Log_REST::init();

// Load Module Registry (decomposes features into toggleable modules)
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/core/interface-module.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/core/class-module-base.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/core/class-access.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/core/class-addons.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/core/class-addons-rest.php';
Digispot_Addons_REST::init();
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/core/class-menu-notice.php';
Digispot_Menu_Notice::init();
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/core/class-client-ip.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/core/class-ip-blocklist.php';
Digispot_Ip_Blocklist::init();
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/core/class-rest-batch.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/core/class-module-registry.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/core/modules.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/multilingual/interface-language-provider.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/multilingual/class-provider-polylang.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/multilingual/class-multilingual.php';

// WP-CLI: `wp digispot …` (audit, meta, changes, sitemap, redirect, import).
if ( defined( 'WP_CLI' ) && WP_CLI ) {
    require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/cli/class-cli.php';
    Digispot_CLI::register();
}
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/core/class-modules-rest.php';

// Telemetry consent UI + deactivation feedback modal (admin only).
if ( is_admin() ) {
    add_action( 'init', function () {
        ( new Digispot_Telemetry_Admin() )->init();
    } );
}

/**
 * Begins execution of the plugin.
 */
function digispot_ai_run() {
    $plugin = new Digispot_AI();
    $plugin->run();
}
digispot_ai_run();

/**
 * Load the Elementor integration after Elementor has booted.
 *
 * The integration coordinator self-instantiates (guarded by did_action('elementor/loaded'))
 * and wires the DigiSpot AI panel/top-bar/inline-controls/page-generator into the editor.
 * It must be required AFTER Elementor fires 'elementor/loaded' — Elementor instantiates on
 * plugins_loaded@0, and our main plugin file loads before Elementor (alphabetical order), so
 * requiring it at file-load time would run while Elementor is not yet active and the
 * integration would bail with a "missing" notice. plugins_loaded@15 runs after Elementor (0)
 * and before our module boot (20). No-op when Elementor isn't installed.
 */
add_action(
    'plugins_loaded',
    function () {
        // Builder-agnostic page generation: research, outline and content are
        // generic WordPress work, so this loads whether or not Elementor is
        // installed. Rendering is chosen per site by Digispot_Renderer_Registry.
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/page-generation/init.php';

        if ( did_action( 'elementor/loaded' ) ) {
            require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/elementor-integration/class-elementor-integration.php';
        }
    },
    15
);

// Page builder adapters (Elementor, Beaver Builder, and read-only
// Bricks/Divi/WPBakery guidance) — the audit source, the fix executor and
// the sitemap generator all dispatch through this registry. Not gated by
// any module: builder detection/guidance always applies.
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/builders/class-builder-registry.php';

// In-builder SEO dock (Elementor/Beaver Builder only — read-only builders
// have no editor_hooks()). Registers its own init@20 hook; safe to call
// before the module registry boots below since it only checks
// digispot_module_enabled() once init@20 actually fires.
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/builders/class-builder-panel.php';
Digispot_Builder_Panel::boot();

/**
 * Boot the module registry: let modules (and add-ons) self-register, then start
 * enabled ones. Pro modules the add-on did not provide stay as locked stubs.
 */
add_action(
    'plugins_loaded',
    function () {
        $registry = Digispot_Module_Registry::instance();
        do_action( 'digispot_register_modules', $registry );
        $registry->boot();
        // Locked Pro stubs never run (disabled, empty register()); they carry translated names,
        // so they join the registry at init, when translations may load.
        add_action(
            'init',
            function () use ( $registry ) {
                Digispot_Addons::register_pro_stubs( $registry );
            },
            1
        );
        /**
         * Digispot AI is fully loaded: modules are registered and booted. Add-ons
         * that need a booted module (not just its registration) start here.
         *
         * @param Digispot_Module_Registry $registry The module registry.
         */
        do_action( 'digispot_ai_loaded', $registry );
    },
    20
);

// Register the Modules REST endpoints (GET /modules, POST /modules/{id}/toggle).
add_action( 'rest_api_init', 'digispot_register_modules_rest' );

// Register AI provider settings REST endpoints.
add_action( 'rest_api_init', 'digispot_register_ai_settings_rest' );

// Head output REST: Theme & Cache settings, cache purge, optional headless head.
add_action( 'rest_api_init', function () {
    require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/frontend/class-head-endpoint.php';
    Digispot_Head_Endpoint::register_routes();
} );

// Live-score preview REST: POST /seo-audit/preview (never writes analysis/issues/history).
add_action( 'rest_api_init', function () {
    require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-preview-endpoint.php';
    Digispot_Preview_Endpoint::register_routes();
} );

// Content tab REST: overview, pages, terms, page facts, backfill.
add_action( 'rest_api_init', function () {
    require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/content/class-content-endpoint.php';
    Digispot_Content_Endpoint::register_routes();
} );

// Audit packs, Site health and Site health alerts REST.
add_action( 'rest_api_init', function () {
    require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-audit-packs-endpoint.php';
    Digispot_Audit_Packs_Endpoint::register_routes();
} );

// Register Migration REST endpoints.
add_action( 'rest_api_init', function() {
    require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/api/class-migration-endpoints.php';
    $endpoints = new Digispot_Migration_Endpoints();
    $endpoints->register_routes();
} );

// Detected import sources are cached for five minutes; any plugin (de)activation
// changes what "active" means, so drop the cache then.
function digispot_migration_invalidate_sources() {
    require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/migration/class-migration-detector.php';
    Digispot_Migration_Detector::invalidate();
}
add_action( 'activated_plugin', 'digispot_migration_invalidate_sources' );
add_action( 'deactivated_plugin', 'digispot_migration_invalidate_sources' );

// While another SEO plugin prints the SEO tags: one dismissible notice on the
// Dashboard and Plugins screens that leads to the import.
if ( is_admin() ) {
    require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/migration/class-migration-notice.php';
    Digispot_Migration_Notice::register();
}
/** Bump when a site needs its tables/roles provisioned again (see digispot_ai_maybe_provision()). */
define('DIGISPOT_AI_PROVISION_VERSION', 1);

/**
 * Register activation hook
 *
 * @param bool $network_wide Network activation: every site is provisioned on
 *                           its first load instead (digispot_ai_maybe_provision()).
 */
function digispot_ai_activate($network_wide = false) {
    // First, so a fresh install is told apart from an update before any table exists.
    Digispot_Menu_Notice::record_version();
    digispot_ai_provision_site(true);

    // Lifecycle telemetry. No-ops unless the site owner has explicitly opted in;
    // a fresh install never has, so the first activation is silent by design.
    if ( class_exists( 'Digispot_Telemetry' ) ) {
        Digispot_Telemetry::track( 'plugin.activated' );
    }
}

/**
 * Create this site's tables, role and defaults. Idempotent (dbDelta).
 *
 * @param bool $activation Called from activation (lands the user on the dashboard after).
 */
function digispot_ai_provision_site($activation = false) {
    // Install SEO audit tables
    require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-database-installer.php';
    $installer = new Digispot_SEO_Database_Installer();
    $installer->create_tables();

    // SEO change history table
    Digispot_Fix_Log::create_table();

    // Create Google OAuth table
    $google_oauth = new Digispot_Google_OAuth();
    $google_oauth->create_table();

    // Activate Google Services module
    digispot_google_services_activate();

    // Run existing activation
    $plugin = new Digispot_AI();
    $plugin->register_activation_hook($activation);

    // Provision the install identity now, so every later lifecycle event can be
    // correlated back to this activation. Digispot_Telemetry only ever READS the id —
    // minting stays with the fix engine, which also owns the clone-tripwire re-mint on
    // domain change — so without this an early activation would report an empty siteId.
    $fixplan_validator = DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fixplan-validator.php';
    if ( file_exists( $fixplan_validator ) ) {
        require_once $fixplan_validator;
        if ( class_exists( 'Digispot_FixPlan_Validator' ) ) {
            Digispot_FixPlan_Validator::ensure_site_id();
        }
    }

    update_option('digispot_ai_provisioned', DIGISPOT_AI_PROVISION_VERSION, true);
}
register_activation_hook(__FILE__, 'digispot_ai_activate');

/**
 * Provision a site that was never activated on its own: a multisite subsite
 * (network activation, or a site added later) or an install whose activation
 * didn't run. One autoloaded option read per load once done.
 */
function digispot_ai_maybe_provision() {
    if ( (int) get_option('digispot_ai_provisioned', 0) >= DIGISPOT_AI_PROVISION_VERSION ) {
        return;
    }
    // One request does it; the others carry on.
    if ( get_transient('digispot_ai_provisioning') ) {
        return;
    }
    set_transient('digispot_ai_provisioning', 1, 5 * MINUTE_IN_SECONDS);
    digispot_ai_provision_site(false);
    delete_transient('digispot_ai_provisioning');
}
add_action('init', 'digispot_ai_maybe_provision', 1);

/**
 * A site added to a network where the plugin is network-active.
 *
 * @param WP_Site $site New site.
 */
function digispot_ai_provision_new_site($site) {
    if ( ! function_exists('is_plugin_active_for_network') ) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    if ( ! is_plugin_active_for_network(plugin_basename(__FILE__)) ) {
        return;
    }
    switch_to_blog((int) $site->blog_id);
    digispot_ai_provision_site(false);
    restore_current_blog();
}
add_action('wp_initialize_site', 'digispot_ai_provision_new_site', 20);

/**
 * Register deactivation hook
 */
function digispot_ai_deactivate() {
    // Deactivate Google Services module (preserves database)
    digispot_google_services_deactivate();

    wp_clear_scheduled_hook( Digispot_Fix_Log::CRON_HOOK );
    if ( class_exists( 'Digispot_Report_Email' ) ) {
        Digispot_Report_Email::unschedule();
    }
    if ( class_exists( 'Digispot_Link_Health' ) ) {
        Digispot_Link_Health::unschedule();
    }
    // Background jobs that reschedule themselves while the plugin runs.
    if ( function_exists( 'digispot_crawl_log_clear_cron' ) ) {
        digispot_crawl_log_clear_cron();
    }
    foreach ( array( 'digispot_process_seo_queue', 'digispot_site_audit_daily', 'digispot_indexnow_submit', 'digispot_sitemap_regenerate', 'digispot_overview_snapshot' ) as $digispot_hook ) {
        wp_unschedule_hook( $digispot_hook );
    }

    // Prefix-free category rules must not outlive the plugin: WordPress
    // rebuilds the stock rules on the next request.
    $crawl_cleanup = get_option( 'digispot_crawl_cleanup' );
    if ( is_array( $crawl_cleanup ) && ! empty( $crawl_cleanup['category_base'] ) ) {
        delete_option( 'rewrite_rules' );
    }

    // Lifecycle telemetry. The reason, when the user gave one, is stashed by the
    // deactivation feedback modal immediately before WordPress runs this hook.
    if ( class_exists( 'Digispot_Telemetry' ) ) {
        $reason = get_option( 'digispot_deactivation_reason', array() );
        Digispot_Telemetry::track( 'plugin.deactivated', is_array( $reason ) ? $reason : array() );
        delete_option( 'digispot_deactivation_reason' );
    }
}
register_deactivation_hook(__FILE__, 'digispot_ai_deactivate');
