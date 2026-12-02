<?php

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
// Load sitemap logic files
require_once __DIR__ . '/sitemap/class-sitemap-stylesheet.php';
require_once __DIR__ . '/sitemap/class-html-sitemap.php';
require_once __DIR__ . '/sitemap/class-sitemap-generator.php';
require_once __DIR__ . '/sitemap/class-sitemap-manager.php';

// Load redirects management file
require_once __DIR__ . '/redirects-management.php';
require_once __DIR__ . '/redirects/class-redirects-csv.php';

// Load 404 monitor
require_once __DIR__ . '/class-404-monitor.php';

// Load Image SEO
require_once __DIR__ . '/class-image-seo.php';

// Load breadcrumbs
require_once __DIR__ . '/class-breadcrumbs.php';

// Load IndexNow (instant indexing)
require_once __DIR__ . '/class-indexnow.php';

// Load role manager (per-role plugin access)
require_once __DIR__ . '/class-role-manager.php';

// Load first-run onboarding (setup checklist state + REST)
require_once __DIR__ . '/class-onboarding.php';

// Load link counter (internal/external/incoming link tracking)
require_once __DIR__ . '/class-link-counter.php';

// Load SEO meta CSV import/export
require_once __DIR__ . '/class-seo-csv.php';

// Load local SEO functionality
require_once __DIR__ . '/local-seo.php';

// Load robots.txt management
require_once __DIR__ . '/robots-txt.php';

// Load llms.txt management
require_once __DIR__ . '/llms-txt.php';

// Load crawl log (verified crawler traffic capture)
require_once __DIR__ . '/crawl-log/init.php';

// AI visibility overview (GET /ai-visibility: crawlers, llms.txt, AI referrals, agent access)
require_once __DIR__ . '/ai-visibility.php';

// Load Site Graph (Beta: read-only builder + GET /graph)
require_once __DIR__ . '/graph/init.php';

// Internal link suggestions (sentence + anchor, insert through the fix engine) + auto-link rules
require_once __DIR__ . '/links/init.php';

// Video index (videos on each page → automatic VideoObject schema + video sitemap)
require_once __DIR__ . '/video/class-video-index.php';
require_once __DIR__ . '/video/rest.php';

// Location blocks + shortcodes (address, hours, map on click, locations with Near me); local_seo module
require_once __DIR__ . '/local-seo/class-location-blocks.php';

// Main image priority (LCP): fetchpriority/preload for the image a page waits for
require_once __DIR__ . '/performance/init.php';

// Analytics tag (GA4 tag with consent defaults + contact/form/shop events; module analytics_tag, default off)
require_once __DIR__ . '/analytics-tag/init.php';

// Tracked keywords (Search Console positions for keywords the owner picks)
require_once __DIR__ . '/keywords/init.php';

// Scheduled SEO report email (off by default)
require_once __DIR__ . '/reports/init.php';

// Overview: one aggregate read of local data, rule-based summary, daily snapshot (core, not module-gated)
require_once __DIR__ . '/overview/init.php';
// Site Graph read abilities (Abilities API / MCP); B13's class-abilities.php will own the category.
require_once __DIR__ . '/abilities/class-graph-abilities.php';

// AI Agent (MCP): connection readiness + GET /mcp/status
require_once __DIR__ . '/mcp/init.php';

// Posts/Pages list tools: Quick Edit SEO panel now, bulk editor with the audit module.
require_once __DIR__ . '/list-table/class-list-table.php';
Digispot_List_Table::boot();

// Load Database Helper for secure queries
require_once __DIR__ . '/class-database-helper.php';

// Load Logger for centralized logging
require_once __DIR__ . '/class-logger.php';

// Load Page Schema system
require_once __DIR__ . '/database/class-page-schema-installer.php';
require_once __DIR__ . '/page-schema/class-page-schema-manager.php';
require_once __DIR__ . '/page-schema/class-page-schema-migrator.php';
require_once __DIR__ . '/page-schema/class-schema-types.php';
require_once __DIR__ . '/page-schema/class-schema-templates.php';
require_once __DIR__ . '/page-schema/class-schema-graph.php';
require_once __DIR__ . '/page-schema/class-schema-blocks.php';
require_once __DIR__ . '/page-schema/class-schema-renderer.php';
require_once __DIR__ . '/page-schema/class-page-schema-metabox.php';
require_once __DIR__ . '/page-schema/api-callbacks.php';
require_once __DIR__ . '/page-schema/class-woocommerce-seo.php';
require_once __DIR__ . '/commerce/class-woocommerce-permalinks.php';

/**
 * The core plugin class.
 */
class Digispot_AI
{

    /**
     * Audit data
     */
    private $audit_data = [];

    /**
     * Redirects manager instance
     */
    private $redirects_manager;

    /**
     * 404 monitor instance
     */
    private $monitor_404;

    /**
     * Role manager instance
     */
    private $role_manager;

    /**
     * Robots manager instance
     */
    private $robots_manager;

    /**
     * Whether a module is enabled (delegates to digispot_module_enabled()).
     */
    private function module_enabled($module_id)
    {
        return digispot_module_enabled($module_id);
    }

    /**
     * Initialize the plugin.
     */
    public function run()
    {
        $this->define_admin_hooks();
        $this->define_rest_api();
        $this->define_meta_hooks();

        // Redirects + 404 monitor (request hooks gated; instances always exist for REST).
        $this->redirects_manager = new Digispot_Redirects_Manager();
        // 1.0.1 scheduling/group columns on tables created by 1.0.0 (additive dbDelta).
        add_action('init', array('Digispot_Redirects_Manager', 'ensure_schema'), 5);
        add_action('digispot_redirect_window_purge', array('Digispot_Redirects_Manager', 'purge_window_url'));
        $this->monitor_404       = new Digispot_404_Monitor();
        if ($this->module_enabled('redirects')) {
            $this->redirects_manager->init();
            $this->monitor_404->init();
        }

        // Image SEO (automated alt tags)
        new Digispot_Image_SEO();

        // Breadcrumbs (JSON-LD + shortcode) — part of core on-page SEO output.
        (new Digispot_Breadcrumbs())->init();

        // IndexNow — serves the key file + optional auto-submit (lightweight).
        (new Digispot_IndexNow())->init();

        // First-run onboarding checklist (REST only; UI on the Dashboard).
        (new Digispot_Onboarding())->init();

        // Role manager backs the REST permission callbacks — always initialized.
        $this->role_manager = new Digispot_Role_Manager();
        $this->role_manager->init();

        // Link counter (recount internal/external links on save).
        (new Digispot_Link_Counter())->init();

        // Robots manager (gated by the "robots" module toggle).
        if ($this->module_enabled('robots')) {
            $this->robots_manager = digispot_init_robots_manager();
        }

        // llms.txt handler (gated by the "llms_txt" module toggle, default off).
        if ($this->module_enabled('llms_txt')) {
            digispot_llms_txt_init();
        }

        // Crawl log (gated by the "crawl_log" module toggle, default off). The
        // request-path logger only registers its hook when enabled, so a site
        // with the module off pays zero cost.
        if ($this->module_enabled('crawl_log')) {
            digispot_crawl_log_init();
        }

        // SEO audit engine (gated by seo_analysis module).
        if ($this->module_enabled('seo_analysis')) {
            $this->init_seo_audit();
        }

        // Sitemap Manager initialization (gated by sitemap module).
        if ($this->module_enabled('sitemap')) {
            $sitemap_manager = new Digispot_Sitemap_Manager();
            $sitemap_manager->init();
        }

        // Auto-link rules (gated by auto_links module, default off): links are
        // added to the served page only, never written to the content.
        if ($this->module_enabled('auto_links')) {
            Digispot_Auto_Linker::init();
        }

        // Broken links (gated by link_health module, on by default): tables,
        // and a 15-minute background check of a few links at a time.
        if ($this->module_enabled('link_health')) {
            Digispot_Link_Health::init();
        } elseif (wp_next_scheduled(Digispot_Link_Health::CRON)) {
            // Module switched off: stop the background checks.
            Digispot_Link_Health::unschedule();
        }

        // Video index backfill for pages audited before it existed (admin/cron only).
        Digispot_Video_Index::init();

        // Location blocks and shortcodes (gated by local_seo): nothing shows until
        // the owner inserts one; style/script load only where one renders.
        if ($this->module_enabled('local_seo')) {
            Digispot_Location_Blocks::init();
        }

        // Main image priority: output only on pages with a chosen image or a
        // post-type rule, and never while a speed plugin manages image loading.
        Digispot_Lcp_Image::init();

        // Analytics tag (gated by analytics_tag module, default off): prints the
        // owner's GA4 tag and event data on the front end only.
        if ($this->module_enabled('analytics_tag')) {
            Digispot_Analytics_Tag::init();
            if (Digispot_Analytics_Providers::shop_active()) {
                Digispot_Analytics_Shop_Woocommerce::init();
            }
        }

        // Crawl cleanup (gated by crawl_cleanup module, on by default).
        if ($this->module_enabled('crawl_cleanup')) {
            Digispot_Crawl_Cleanup::instance()->init();
        }

        // Advanced WooCommerce SEO Features (Identifiers, etc.)
        new Digispot_WooCommerce_SEO();

        // Setup database cleanup cron actions
        $this->setup_cleanup_hooks();

        // One-time flush of rewrite rules if REST API endpoints are not registered
        add_action('admin_init', array($this, 'maybe_flush_rewrite_rules'));

        // One-time backfill: enqueue existing content for audit after activation so
        // a fresh install shows real scores without the user clicking anything.
        // A plugin update that changes checks re-scores every page once.
        add_action('admin_init', function () {
            if ($this->module_enabled('seo_analysis')) {
                require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-async-handler.php';
                Digispot_SEO_Async_Handler::maybe_backfill_after_upgrade();
            }
        }, 9);
        add_action('admin_init', array($this, 'maybe_run_initial_audit'));
        // 1.0.0's SEO Manager role had no page caps; the preset backfills them once.
        add_action('admin_init', array($this->role_manager, 'ensure_seo_manager_role'));
        add_action('admin_init', array($this->role_manager, 'ensure_agent_role'));

        // One-time, non-destructive backfill of legacy schema meta into the
        // page-schemas table (guarded by its own option).
        Digispot_Page_Schema_Migrator::init();

        // One-time redirect to the dashboard right after activation.
        add_action('admin_init', array($this, 'maybe_activation_redirect'));

        // Cleanup orphaned SEO audit data when a post is permanently deleted.
        add_action('deleted_post', array($this, 'cleanup_deleted_post_data'));
    }

    /**
     * After activation, enqueue all existing published content for SEO analysis
     * once, in chunks, at low priority. Reuses the async queue + per-minute cron;
     * user-driven edits (priority 8-10) still jump ahead of this backfill (2).
     *
     * Chunked via a cursor option so a site with thousands of posts doesn't stall
     * the admin request. Cleared (and marked done) when the last chunk is queued.
     */
    public function maybe_run_initial_audit()
    {
        if (!$this->module_enabled('seo_analysis')) {
            return;
        }
        if (!get_option('digispot_initial_audit_pending', false)) {
            return;
        }
        if (!current_user_can('edit_posts')) {
            return; // wait for a capable user; avoids running for low-priv requests
        }

        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-async-handler.php';
        $handler = new Digispot_SEO_Async_Handler();
        $chunk = 200;
        $cursor = (int) get_option('digispot_initial_audit_cursor', 0);

        $post_ids = get_posts(array(
            'post_type' => Digispot_SEO_Async_Handler::audited_post_types(),
            'post_status' => 'publish',
            'posts_per_page' => $chunk,
            'offset' => $cursor,
            'orderby' => 'ID',
            'order' => 'ASC',
            'fields' => 'ids',
        ));

        foreach ($post_ids as $post_id) {
            // Low priority (2) so any user-driven edit (priority 8-10) is analyzed
            // ahead of this background backfill. Honors the change-detection gate.
            $handler->enqueue_for_backfill($post_id, 2);
        }

        if (count($post_ids) < $chunk) {
            // Last chunk queued — finish up.
            delete_option('digispot_initial_audit_pending');
            delete_option('digispot_initial_audit_cursor');
            update_option('digispot_initial_audit_done', true, false);
            // Start draining now instead of waiting for the next visitor (WP-Cron).
            if (function_exists('spawn_cron')) {
                spawn_cron();
            }
        } else {
            update_option('digispot_initial_audit_cursor', $cursor + $chunk, false);
        }
    }

    /**
     * Cleanup SEO analysis, issues, and audit history when a post is permanently deleted.
     *
     * @param int $post_id Deleted post ID
     */
    public function cleanup_deleted_post_data($post_id)
    {
        global $wpdb;

        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return;
        }

        $tables = array(
            $wpdb->prefix . 'digispot_seo_issues',
            $wpdb->prefix . 'digispot_seo_analysis',
            $wpdb->prefix . 'digispot_seo_history',
            $wpdb->prefix . 'digispot_seo_analysis_history',
            $wpdb->prefix . 'digispot_seo_queue',
            $wpdb->prefix . 'digispot_seo_pack_scores',
            $wpdb->prefix . 'digispot_content_facts',
        );

        foreach ($tables as $table) {
            if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table)) === $table) {
                $wpdb->delete($table, array('post_id' => $post_id), array('%d'));
            }
        }
    }

    /**
     * @param bool $redirect Land the user on the dashboard on the next admin load (real activation only).
     */
    public function register_activation_hook($redirect = true)
    {
        // Set a flag to generate sitemap on next page load
        update_option('digispot_ai_generate_sitemap_on_load', true);

        // Create redirects table
        $redirects_manager = new Digispot_Redirects_Manager();
        $redirects_manager->create_table();

        // Create 404 monitor table
        $monitor_404 = new Digispot_404_Monitor();
        $monitor_404->create_table();

        // Ensure the optional "SEO Manager" role exists
        (new Digispot_Role_Manager())->ensure_seo_manager_role();
        (new Digispot_Role_Manager())->ensure_agent_role();

        // Create link counter tables
        (new Digispot_Link_Counter())->create_tables();

        // Create crawl log tables (hot + daily rollup)
        digispot_crawl_log_create_tables();

        // AI agent (MCP) activity log
        Digispot_Mcp_Access::create_table();
        Digispot_Agent_Approvals::create_table();
        Digispot_Mcp_OAuth_Store::create_tables();

        // Create local SEO table
        digispot_create_local_seo_table();

        // Create site settings table
        $this->create_site_settings_table();

        // Create page schemas table
        Digispot_Page_Schema_Installer::create_table();

        // Create the Digispot lookup cache (keyword demand, domain age, CrUX, PageSpeed)
        if ( class_exists( 'Digispot_Lookup_Cache' ) ) {
            Digispot_Lookup_Cache::create_table();
        }
        // Per-page keyword demand (also created lazily, so 1.0.0 sites upgrade without reactivation)
        if ( class_exists( 'Digispot_Page_Demand' ) ) {
            Digispot_Page_Demand::create_table();
        }

        // Schedule automated cleanup jobs to prevent DB bloat
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-database-manager.php';
        Digispot_Database_Manager::schedule_cleanup_jobs();

        // Initial sync - copy WordPress settings to plugin settings
        $this->initial_sync();

        // Set flag to flush rewrite rules on next admin load
        update_option('digispot_ai_flush_rewrite_rules', true);

        // Queue an initial site-wide audit so the dashboard isn't empty on first
        // open. We only set a flag here (activation runs before post types/hooks
        // are fully reliable); the actual enqueue happens on the next admin_init
        // via maybe_run_initial_audit(), chunked so large sites don't stall.
        if (false === get_option('digispot_initial_audit_done', false)) {
            update_option('digispot_initial_audit_pending', true, false);
            update_option('digispot_initial_audit_cursor', 0, false);
        }

        // Redirect to the Digispot dashboard on the next admin load (single-site
        // activation only) so a new user lands on the product, not the plugins list.
        if ($redirect && !is_network_admin()) {
            set_transient('digispot_activation_redirect', 1, 30);
        }
    }

    /**
     * One-time redirect to the Digispot dashboard right after activation, so a
     * new user sees the product immediately instead of the plugins list. Skipped
     * for bulk/network activations and AJAX/REST requests.
     */
    public function maybe_activation_redirect()
    {
        if (!get_transient('digispot_activation_redirect')) {
            return;
        }
        delete_transient('digispot_activation_redirect');

        // Don't hijack bulk activation or non-interactive requests.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- core bulk-activation flag, only used to skip the redirect.
        if (isset($_GET['activate-multi']) || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }
        if (!current_user_can('manage_options')) {
            return;
        }

        wp_safe_redirect(admin_url('admin.php?page=digispot-ai'));
        exit;
    }

    /**
     * Maybe flush rewrite rules if needed (one-time check)
     */
    public function maybe_flush_rewrite_rules()
    {
        if (get_option('digispot_ai_flush_rewrite_rules', false)) {
            flush_rewrite_rules();
            delete_option('digispot_ai_flush_rewrite_rules');
        }
    }

    /**
     * Register all of the hooks related to the admin area functionality.
     */
    private function define_admin_hooks()
    {
        // Add admin menu
        add_action('admin_menu', array($this, 'add_admin_menu'));

        // Enqueue admin menu CSS
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_menu_css'));
        add_filter('admin_body_class', array($this, 'filter_admin_body_class'));

        // Register scripts and styles
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));

        // Enqueue scripts for Gutenberg editor pages (post/page edit screens)
        add_action('enqueue_block_editor_assets', array($this, 'enqueue_gutenberg_editor_assets'));

        // Add module type for Gutenberg editor JS
        add_filter('script_loader_tag', array($this, 'add_module_type_to_gutenberg_editor'), 10, 3);

        // Admin notice for failed DB installation
        add_action('admin_notices', array($this, 'display_db_install_notice'));
    }

    /**
     * Display admin notice if database installation failed
     */
    public function display_db_install_notice()
    {
        if (get_transient('digispot_db_install_failed')) {
            ?>
            <div class="notice notice-error is-dismissible">
                <p><strong>Digispot AI:</strong> Database tables failed to install properly during activation. Some features may not work correctly. Please deactivate and reactivate the plugin, or check your database user permissions.</p>
            </div>
            <?php
            delete_transient('digispot_db_install_failed');
        }
    }

    /**
     * Register meta hooks for pages and posts
     */
    private function define_meta_hooks()
    {
        // Register meta fields
        add_action('init', array($this, 'register_meta_fields'));

        // Title, description, canonical, robots and social cards on every page type
        // (includes/frontend/). Stands down when another SEO plugin owns the head.
        Digispot_Head_Manager::instance()->register();

        // Add site favicon and logo to all pages
        add_action('wp_head', array($this, 'output_site_assets'), 5);

        // Make site logo available to themes
        add_filter('get_custom_logo', array($this, 'filter_custom_logo'), 10, 2);
        add_action('init', array($this, 'register_logo_functions'), 10);

        // Block WordPress default site title and tagline from outputting
        add_filter('pre_option_blogname', array($this, 'block_default_site_title'));
        add_filter('pre_option_blogdescription', array($this, 'block_default_tagline'));

        // Bidirectional sync between WordPress settings and plugin site settings
        add_action('update_option_blogname', array($this, 'sync_wp_to_plugin_title'), 10, 2);
        add_action('update_option_blogdescription', array($this, 'sync_wp_to_plugin_tagline'), 10, 2);
        add_action('update_option_site_icon', array($this, 'sync_wp_to_plugin_site_icon'), 10, 2);

        // REST API filters to inject site schema into all page responses
        add_filter('rest_prepare_post', array($this, 'inject_site_schema_in_rest_response'), 10, 3);
        add_filter('rest_prepare_page', array($this, 'inject_site_schema_in_rest_response'), 10, 3);
        add_filter('rest_request_before_callbacks', array($this, 'drop_readonly_site_schema_meta'), 10, 3);

        // Cache protection for plugin APIs
        add_filter('rest_pre_serve_request', array($this, 'add_cache_control_headers'), 10, 4);
        add_action('rest_api_init', array($this, 'disable_caching_for_plugin_apis'), 1);
    }

    /**
     * Register meta fields for pages and posts
     */
    public function register_meta_fields()
    {
        // Define post types to register meta for
        $post_types = array('post', 'page');

        // Register meta for each post type
        foreach ($post_types as $post_type) {
            // Register meta title
            register_post_meta($post_type, '_digispot_meta_title', array(
                'show_in_rest' => true,
                'single' => true,
                'type' => 'string',
                'sanitize_callback' => array('Digispot_Template_Store', 'clean_text'), // keeps %variables%
                'auth_callback' => array('Digispot_Role_Manager', 'rest_meta_auth')
            ));

            // Register meta description
            register_post_meta($post_type, '_digispot_meta_description', array(
                'show_in_rest' => true,
                'single' => true,
                'type' => 'string',
                'sanitize_callback' => array('Digispot_Template_Store', 'clean_text'), // keeps %variables%
                'auth_callback' => array('Digispot_Role_Manager', 'rest_meta_auth')
            ));

            // Register canonical URL
            register_post_meta($post_type, '_digispot_canonical_url', array(
                'show_in_rest' => true,
                'single' => true,
                'type' => 'string',
                'sanitize_callback' => 'esc_url_raw',
                'auth_callback' => array('Digispot_Role_Manager', 'rest_meta_auth')
            ));

            // Register secondary (additional) focus keywords (JSON array string)
            register_post_meta($post_type, '_digispot_secondary_keywords', array(
                'show_in_rest' => true,
                'single' => true,
                'type' => 'string',
                'sanitize_callback' => 'sanitize_textarea_field',
                'auth_callback' => array('Digispot_Role_Manager', 'rest_meta_auth')
            ));

            // Register meta robots field
            register_post_meta($post_type, '_digispot_meta_robots', array(
                'show_in_rest' => true,
                'single' => true,
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'auth_callback' => array('Digispot_Role_Manager', 'rest_meta_auth')
            ));

            // Register schema markup (page-level only)
            register_post_meta($post_type, '_digispot_schema_markup', array(
                'show_in_rest' => true,
                'single' => true,
                'type' => 'string',
                'sanitize_callback' => array($this, 'sanitize_schema_markup'),
                'auth_callback' => array('Digispot_Role_Manager', 'rest_meta_auth')
            ));

            // Register site-level schema as a separate field (handled specially)
            register_post_meta($post_type, '_digispot_site_schema', array(
                'show_in_rest' => true,
                'single' => true,
                'type' => 'string',
                'sanitize_callback' => array($this, 'sanitize_site_schema'),
                'auth_callback' => function () {
                    return current_user_can('manage_options');
                }
            ));

            // Register Social Cards Image
            register_post_meta($post_type, '_digispot_social_cards_image', array(
                'show_in_rest' => array(
                    'schema' => array(
                        'type' => 'object',
                        'properties' => array(
                            'url' => array('type' => 'string'),
                            'alt' => array('type' => 'string'),
                            'width' => array('type' => 'integer'),
                            'height' => array('type' => 'integer')
                        )
                    )
                ),
                'single' => true,
                'type' => 'object',
                'default' => array(
                    'url' => '',
                    'alt' => '',
                    'width' => 0,
                    'height' => 0
                ),
                'auth_callback' => array('Digispot_Role_Manager', 'rest_meta_auth')
            ));

            // Unified social-card data written by the Gutenberg "Social Cards"
            // tab (useEntityProp) and read by the frontend OG/Twitter output.
            // It was never registered, so the block editor's REST save
            // silently dropped everything entered in that tab.
            register_post_meta($post_type, '_digispot_social_unified', array(
                'show_in_rest' => array(
                    'schema' => array(
                        'type' => 'object',
                        'properties' => array(
                            'title' => array('type' => 'string'),
                            'description' => array('type' => 'string'),
                            'site_name' => array('type' => 'string'),
                            'og_type' => array('type' => 'string'),
                            'twitter_handle' => array('type' => 'string'),
                            'image' => array(
                                'type' => 'object',
                                'properties' => array(
                                    'url' => array('type' => 'string'),
                                    'alt' => array('type' => 'string'),
                                    'id' => array('type' => 'integer'),
                                    'width' => array('type' => 'integer'),
                                    'height' => array('type' => 'integer'),
                                ),
                                'additionalProperties' => true,
                            ),
                        ),
                        'additionalProperties' => true,
                    ),
                ),
                'single' => true,
                'type' => 'object',
                'auth_callback' => array('Digispot_Role_Manager', 'rest_meta_auth')
            ));
        }
    }

    /**
     * Sanitize meta title - Save full user input without truncation
     */
    public function sanitize_meta_title($value)
    {
        // Use sanitize_text_field to strip tags but avoid HTML entity encoding (like &amp;)
        return sanitize_text_field($value);
    }

    /**
     * Sanitize meta description - Save full user input without truncation
     */
    public function sanitize_meta_description($value)
    {
        // Use sanitize_textarea_field to allow newlines but strip HTML tags
        return sanitize_textarea_field($value);
    }

    /**
     * Sanitize schema markup (legacy single string)
     */
    public function sanitize_schema_markup($value)
    {
        // If the value is empty, return an empty string
        if (empty($value)) {
            return '';
        }

        // If the value is already a JSON string, validate it
        if (is_string($value)) {
            $decoded = json_decode($value);
            // If the JSON is invalid, return an empty string
            if (json_last_error() !== JSON_ERROR_NONE) {
                Digispot_Logger::warning( 'Invalid JSON in schema markup: ' . json_last_error_msg() );
                return '';
            }

            // Return the original valid JSON string
            return $value;
        }

        // If we got an array or object, encode it to JSON
        if (is_array($value) || is_object($value)) {
            $json = wp_json_encode($value);
            if ($json === false) {
                Digispot_Logger::error( 'Failed to encode schema markup to JSON' );
                return '';
            }
            return $json;
        }

        // If we get here, the value is not valid
        return '';
    }

    /**
     * Sanitize site-level schema markup (special handling to update digispot_site_settings table)
     */
    public function sanitize_site_schema($value)
    {
        // Sanitize the schema markup first
        $sanitized = $this->sanitize_schema_markup($value);

        // Update the site-level schema in digispot_site_settings table
        if ($sanitized !== $this->get_site_schema()) {
            $this->update_site_schema($sanitized);
        }

        // Return empty string since we don't actually store this in post meta
        // We use post meta field just to expose it via REST API
        return '';
    }

    /**
     * Inject site schema into REST API responses for pages and posts
     */
    public function inject_site_schema_in_rest_response($response, $post, $request)
    {
        // Get the enhanced site schema from digispot_site_settings table
        $site_schema_raw = $this->get_site_schema();
        $enhanced_schema = $this->enhance_site_schema($site_schema_raw);

        // Convert back to JSON string for REST API response
        $site_schema = $enhanced_schema ? wp_json_encode($enhanced_schema) : '';

        // Inject into the meta field in the response
        if (isset($response->data['meta']['_digispot_site_schema'])) {
            $response->data['meta']['_digispot_site_schema'] = $site_schema;
        }

        return $response;
    }

    /**
     * The block editor sends back every meta field it loaded, including the
     * site schema injected above. Only admins may change it, so for everyone
     * else drop it from post/page saves when it is unchanged; otherwise core
     * rejects the whole save with a 403 on that one field. A changed value is
     * left in place, so core still refuses it.
     */
    public function drop_readonly_site_schema_meta($response, $handler, $request)
    {
        if (!($request instanceof WP_REST_Request)
            || 'GET' === $request->get_method()
            || !preg_match('#^/wp/v2/(posts|pages)/\d+/?$#', $request->get_route())
            || current_user_can('manage_options')) {
            return $response;
        }
        $meta = $request->get_param('meta');
        if (!is_array($meta) || !array_key_exists('_digispot_site_schema', $meta)) {
            return $response;
        }
        if ($this->is_current_site_schema($meta['_digispot_site_schema'])) {
            unset($meta['_digispot_site_schema']);
            $request->set_param('meta', $meta);
        }
        return $response;
    }

    /**
     * Is $sent the site schema the editor was given (or empty)? The editor
     * loads the enhanced site schema and sends it back unchanged on save.
     *
     * @param mixed $sent Value sent by the editor.
     * @return bool
     */
    private function is_current_site_schema($sent)
    {
        $sent = is_string($sent) ? trim($sent) : '';
        if ('' === $sent) {
            return true;
        }
        $current = $this->enhance_site_schema($this->get_site_schema());
        if (!$current) {
            return false;
        }
        $current_json = wp_json_encode($current);
        return $sent === $current_json || json_decode($sent, true) == json_decode($current_json, true);
    }

    /**
     * Output site favicon and logo assets for all pages
     */
    public function output_site_assets()
    {
        // Output favicon
        $favicon_url = $this->get_site_favicon();
        if ($favicon_url) {
            echo '<link rel="icon" href="' . esc_url($favicon_url) . '" />' . "\n";
            echo '<link rel="shortcut icon" href="' . esc_url($favicon_url) . '" />' . "\n";
            echo '<link rel="apple-touch-icon" href="' . esc_url($favicon_url) . '" />' . "\n";
        }

        // Output site logo as meta property (for themes and other plugins to access)
        $logo_url = $this->get_site_logo();
        if ($logo_url) {
            echo '<meta property="site:logo" content="' . esc_url($logo_url) . '" />' . "\n";
            echo '<meta name="site-logo" content="' . esc_url($logo_url) . '" />' . "\n";
        }

        // Google Site Verification
        $google_verification = get_option('digispot_google_site_verification', '');
        if (!empty($google_verification)) {
            echo '<meta name="google-site-verification" content="' . esc_attr($google_verification) . '" />' . "\n";
        }
    }

    /**
     * Filter WordPress custom logo to use our site settings logo if no logo is set
     */
    public function filter_custom_logo($html, $blog_id)
    {
        // Only replace if no custom logo is already set
        if (empty($html)) {
            $logo_url = $this->get_site_logo();
            if ($logo_url) {
                $site_name = get_bloginfo('name');
                $html = sprintf(
                    '<a href="%1$s" class="custom-logo-link" rel="home" itemprop="url"><img src="%2$s" class="custom-logo" alt="%3$s" itemprop="logo" /></a>',
                    esc_url(home_url('/')),
                    esc_url($logo_url),
                    esc_attr($site_name)
                );
            }
        }
        return $html;
    }

    /**
     * Register global functions for accessing site logo
     */
    public function register_logo_functions()
    {
        // Create global functions for theme developers
        if (!function_exists('digispot_get_site_logo')) {
            function digispot_get_site_logo()
            {
                global $digispot_ai_instance;
                if ($digispot_ai_instance) {
                    return $digispot_ai_instance->get_site_logo();
                }
                return '';
            }
        }

        if (!function_exists('digispot_get_site_favicon')) {
            function digispot_get_site_favicon()
            {
                global $digispot_ai_instance;
                if ($digispot_ai_instance) {
                    return $digispot_ai_instance->get_site_favicon();
                }
                return '';
            }
        }
    }

    /**
     * Output combined schema markup using @graph when both site and page schemas exist
     *
     * @deprecated Superseded by Digispot_Schema_Renderer, which is now the sole
     * JSON-LD renderer. Running both emitted duplicate, conflicting markup because
     * each read a different store. Retained unused for one release as a quick
     * rollback path; delete once the consolidation has shipped cleanly.
     *
     * @phpcs:disable
     */
    private function output_combined_schema($post_id)
    {
        // Get site-level schema from digispot_site_settings table
        $site_schema_raw = $this->get_site_schema();

        // Get page-level schema from post meta
        $page_schema_raw = get_post_meta($post_id, '_digispot_schema_markup', true);

        // Parse and validate schemas (with dynamic enhancement for site schema)
        $site_schema = $this->enhance_site_schema($site_schema_raw);
        $page_schema = $this->parse_schema($page_schema_raw);

        // If neither schema exists, return early
        if (!$site_schema && !$page_schema) {
            return;
        }

        $flags = JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

        // If only one schema exists, output it as is
        if ($site_schema && !$page_schema) {
            echo '<script type="application/ld+json">' . wp_json_encode($site_schema, $flags) . '</script>';
            return;
        }

        if ($page_schema && !$site_schema) {
            echo '<script type="application/ld+json">' . wp_json_encode($page_schema, $flags) . '</script>';
            return;
        }

        // Both schemas exist - combine them using @graph
        $combined_schema = array(
            '@context' => 'https://schema.org',
            '@graph' => array()
        );

        // Add site schema to graph
        if (isset($site_schema['@graph']) && is_array($site_schema['@graph'])) {
            // If site schema already has @graph, merge its items
            $combined_schema['@graph'] = array_merge($combined_schema['@graph'], $site_schema['@graph']);
        } else {
            // Remove @context from individual schema and add to graph
            $site_schema_clean = $site_schema;
            unset($site_schema_clean['@context']);
            $combined_schema['@graph'][] = $site_schema_clean;
        }

        // Add page schema to graph
        if (isset($page_schema['@graph']) && is_array($page_schema['@graph'])) {
            // If page schema already has @graph, merge its items
            $combined_schema['@graph'] = array_merge($combined_schema['@graph'], $page_schema['@graph']);
        } else {
            // Remove @context from individual schema and add to graph
            $page_schema_clean = $page_schema;
            unset($page_schema_clean['@context']);
            $combined_schema['@graph'][] = $page_schema_clean;
        }

        // Output the combined schema
        echo '<script type="application/ld+json">' . wp_json_encode($combined_schema, $flags) . '</script>';
    }

    /**
     * Parse and validate JSON schema
     */
    private function parse_schema($schema_raw)
    {
        if (empty($schema_raw)) {
            return false;
        }

        // Try to decode JSON
        $schema = json_decode($schema_raw, true);

        // If JSON is invalid, return false
        if (json_last_error() !== JSON_ERROR_NONE) {
            Digispot_Logger::warning( 'Digispot AI: Invalid JSON in schema markup: ' . json_last_error_msg() );
            return false;
        }

        // Ensure it's an array/object
        if (!is_array($schema)) {
            return false;
        }

        // Add default @context if not present
        if (!isset($schema['@context'])) {
            $schema['@context'] = 'https://schema.org';
        }

        return $schema;
    }

    /**
     * Block WordPress default site title from outputting
     */
    public function block_default_site_title($value)
    {
        // Only override on frontend, not in admin
        if (is_admin()) {
            return $value;
        }
        // Secondary language: let WordPress and the language plugin return the translated text.
        if (class_exists('Digispot_Multilingual') && Digispot_Multilingual::is_secondary_language()) {
            return $value;
        }

        // Override with the Digispot site title when one is configured;
        // otherwise fall back to the WordPress default (returning $value,
        // typically false, lets get_option() resolve normally).
        $site_data = $this->get_site_settings_data();
        return !empty($site_data['site_title']) ? $site_data['site_title'] : $value;
    }

    /**
     * Prefer plugin site tagline on the frontend — never swap in the SEO meta
     * description (that conflates theme tagline display with SERP copy).
     */
    public function block_default_tagline($value)
    {
        if (is_admin()) {
            return $value;
        }
        // Secondary language: let WordPress and the language plugin return the translated text.
        if (class_exists('Digispot_Multilingual') && Digispot_Multilingual::is_secondary_language()) {
            return $value;
        }

        $site_data = $this->get_site_settings_data();
        if (!empty($site_data['site_tagline'])) {
            return $site_data['site_tagline'];
        }
        if (!empty($site_data['tagline'])) {
            return $site_data['tagline'];
        }

        return $value;
    }

    /**
     * Sync WordPress site title to plugin site settings
     */
    public function sync_wp_to_plugin_title($old_value, $new_value)
    {
        // Prevent infinite loop by checking if this is already a sync operation
        if (get_transient('digispot_syncing_wp_to_plugin')) {
            return;
        }

        // Set flag to prevent infinite loop
        set_transient('digispot_syncing_wp_to_plugin', true, 5);

        // Update plugin site settings
        $this->update_site_setting('site_title', $new_value);

        // Clear flag
        delete_transient('digispot_syncing_wp_to_plugin');
    }

    /**
     * Sync WordPress tagline to plugin site settings
     */
    public function sync_wp_to_plugin_tagline($old_value, $new_value)
    {
        // Prevent infinite loop by checking if this is already a sync operation
        if (get_transient('digispot_syncing_wp_to_plugin')) {
            return;
        }

        // Set flag to prevent infinite loop
        set_transient('digispot_syncing_wp_to_plugin', true, 5);

        // Update plugin site settings
        $this->update_site_setting('meta_description', $new_value);

        // Clear flag
        delete_transient('digispot_syncing_wp_to_plugin');
    }

    /**
     * Sync WordPress site icon to plugin site settings
     */
    public function sync_wp_to_plugin_site_icon($old_value, $new_value)
    {
        // Prevent infinite loop by checking if this is already a sync operation
        if (get_transient('digispot_syncing_wp_to_plugin')) {
            return;
        }

        // Set flag to prevent infinite loop
        set_transient('digispot_syncing_wp_to_plugin', true, 5);

        // Get the site icon URL from WordPress
        $site_icon_url = '';
        if ($new_value) {
            $site_icon_url = wp_get_attachment_url($new_value);
        }

        // Update plugin site settings
        $this->update_site_setting('favicon_logo', $site_icon_url);

        // Clear flag
        delete_transient('digispot_syncing_wp_to_plugin');
    }

    /**
     * Sync plugin site settings to WordPress settings
     */
    public function sync_plugin_to_wp($setting_name, $new_value)
    {
        // Prevent infinite loop by checking if this is already a sync operation
        if (get_transient('digispot_syncing_plugin_to_wp')) {
            return;
        }

        // Set flag to prevent infinite loop
        set_transient('digispot_syncing_plugin_to_wp', true, 5);

        // Sync based on setting name
        if ($setting_name === 'site_title') {
            update_option('blogname', $new_value);
        } elseif ($setting_name === 'meta_description') {
            update_option('blogdescription', $new_value);
        } elseif ($setting_name === 'favicon_logo') {
            // For site icon, we need to find the attachment ID from the URL
            if (!empty($new_value)) {
                $attachment_id = attachment_url_to_postid($new_value);
                if ($attachment_id) {
                    update_option('site_icon', $attachment_id);
                }
            } else {
                // If empty, remove the site icon
                update_option('site_icon', 0);
            }
        }

        // Clear flag
        delete_transient('digispot_syncing_plugin_to_wp');
    }

    /**
     * Update a single site setting in the database
     */
    private function update_site_setting($setting_name, $value)
    {
        global $wpdb;

        $table_name = $wpdb->prefix . 'digispot_site_settings';

        // Check if we have existing data
        $existing = Digispot_Database_Helper::safe_get_row(
            "SELECT id FROM %i ORDER BY id DESC LIMIT 1",
            $table_name
        );

        if ($existing) {
            // Update existing record
            $wpdb->update(
                $table_name,
                array($setting_name => $value),
                array('id' => $existing->id),
                array('%s'),
                array('%d')
            );
        } else {
            // Insert new record with minimal data
            $site_data = array(
                'site_title' => '',
                'site_url' => '',
                'meta_description' => '',
                'site_logo' => '',
                'favicon_logo' => '',
                'social_media_platforms' => wp_json_encode(array()),
                'site_level_schema' => ''
            );
            $site_data[$setting_name] = $value;

            $wpdb->insert(
                $table_name,
                $site_data,
                array('%s', '%s', '%s', '%s', '%s', '%s', '%s')
            );
        }
    }

    /**
     * Initial sync on plugin activation - copy WordPress values to plugin settings
     */
    public function initial_sync()
    {
        // Get current WordPress values
        $wp_site_title = get_option('blogname', '');
        $wp_tagline = get_option('blogdescription', '');
        $wp_site_icon_id = get_option('site_icon', 0);

        // Get site icon URL if it exists
        $wp_site_icon_url = '';
        if ($wp_site_icon_id) {
            $wp_site_icon_url = wp_get_attachment_url($wp_site_icon_id);
        }

        // Check if plugin settings already exist
        $site_data = $this->get_site_settings_data();

        // Only sync if plugin settings don't exist or are empty
        if (empty($site_data) || (empty($site_data['site_title']) && empty($site_data['meta_description']) && empty($site_data['favicon_logo']))) {
            $this->update_site_setting('site_title', $wp_site_title);
            $this->update_site_setting('meta_description', $wp_tagline);
            $this->update_site_setting('favicon_logo', $wp_site_icon_url);
        }
    }

    /**
     * Add cache control headers to prevent API caching
     */
    public function add_cache_control_headers($served, $result, $request, $server)
    {
        // Check if this is our plugin's API
        if (strpos($request->get_route(), 'digispot-ai/v1') !== false) {
            // Add comprehensive no-cache headers
            header('Cache-Control: no-cache, no-store, must-revalidate, private');
            header('Pragma: no-cache');
            header('Expires: 0');
            header('Last-Modified: ' . gmdate('D, d M Y H:i:s') . ' GMT');
            header('ETag: "' . md5(microtime()) . '"');

            // Additional headers for specific cache plugins
            header('X-Cache-Status: BYPASS');
            header('X-Digispot-Cache: DISABLED');
        }

        return $served;
    }

    /**
     * Disable caching for plugin APIs
     */
    public function disable_caching_for_plugin_apis()
    {
        // Clear any existing caches for our plugin
        wp_cache_delete('digispot_ai_settings', 'options');
        wp_cache_delete('digispot_ai_sitemap_config', 'options');
        wp_cache_delete('digispot_ai_robots_config', 'options');
        wp_cache_delete('digispot_ai_site_settings', 'options');

        // Exclude our plugin from popular cache plugins
        $this->exclude_from_cache_plugins();
    }

    /**
     * Exclude plugin APIs from popular cache plugins
     */
    private function exclude_from_cache_plugins()
    {
        // WP Rocket exclusions
        if (function_exists('rocket_clean_domain')) {
            add_filter('rocket_cache_reject_uri', function ($uri) {
                $uri[] = '/' . rest_get_url_prefix() . '/digispot-ai/v1/';
                return $uri;
            });

            add_filter('rocket_cache_reject_cookies', function ($cookies) {
                $cookies[] = 'digispot_ai_';
                return $cookies;
            });
        }

        // W3 Total Cache exclusions
        if (function_exists('w3tc_flush_all')) {
            add_filter('w3tc_cache_reject_uri', function ($uri) {
                $uri[] = '/' . rest_get_url_prefix() . '/digispot-ai/v1/';
                return $uri;
            });

            add_filter('w3tc_cache_reject_cookies', function ($cookies) {
                $cookies[] = 'digispot_ai_';
                return $cookies;
            });
        }

        // WP Super Cache exclusions
        if (function_exists('wp_cache_clear_cache')) {
            add_filter('wp_cache_reject_uri', function ($uri) {
                $uri[] = '/' . rest_get_url_prefix() . '/digispot-ai/v1/';
                return $uri;
            });

            add_filter('wp_cache_reject_cookies', function ($cookies) {
                $cookies[] = 'digispot_ai_';
                return $cookies;
            });
        }

        // LiteSpeed Cache exclusions
        if (class_exists('LiteSpeed\Core')) {
            add_filter('litespeed_cache_reject_uri', function ($uri) {
                $uri[] = '/' . rest_get_url_prefix() . '/digispot-ai/v1/';
                return $uri;
            });
        }

        // WP Fastest Cache exclusions
        if (class_exists('WpFastestCache')) {
            add_filter('wpfc_exclude_uri', function ($uri) {
                $uri[] = '/' . rest_get_url_prefix() . '/digispot-ai/v1/';
                return $uri;
            });
        }

        // WP Optimize exclusions
        if (class_exists('WP_Optimize')) {
            add_filter('wp_optimize_cache_reject_uri', function ($uri) {
                $uri[] = '/' . rest_get_url_prefix() . '/digispot-ai/v1/';
                return $uri;
            });
        }

        // Cache Enabler exclusions
        if (class_exists('Cache_Enabler')) {
            add_filter('cache_enabler_cache_reject_uri', function ($uri) {
                $uri[] = '/' . rest_get_url_prefix() . '/digispot-ai/v1/';
                return $uri;
            });
        }

        // Hummingbird exclusions
        if (class_exists('WP_Hummingbird')) {
            add_filter('wphb_cache_reject_uri', function ($uri) {
                $uri[] = '/' . rest_get_url_prefix() . '/digispot-ai/v1/';
                return $uri;
            });
        }

        // Autoptimize exclusions
        if (class_exists('autoptimizeCache')) {
            add_filter('autoptimize_cache_reject_uri', function ($uri) {
                $uri[] = '/' . rest_get_url_prefix() . '/digispot-ai/v1/';
                return $uri;
            });
        }
    }

    /**
     * Clear plugin-specific caches when settings change
     */
    public function clear_plugin_caches()
    {
        // Clear WordPress object cache
        wp_cache_delete('digispot_ai_settings', 'options');
        wp_cache_delete('digispot_ai_sitemap_config', 'options');
        wp_cache_delete('digispot_ai_robots_config', 'options');
        wp_cache_delete('digispot_ai_site_settings', 'options');

        // Clear popular cache plugins
        if (function_exists('rocket_clean_domain')) {
            rocket_clean_domain();
        }

        if (function_exists('w3tc_flush_all')) {
            w3tc_flush_all();
        }

        if (function_exists('wp_cache_clear_cache')) {
            wp_cache_clear_cache();
        }

        if (class_exists('LiteSpeed\Core')) {
            do_action('litespeed_purge_all');
        }

        if (class_exists('WpFastestCache')) {
            $wpfc = new WpFastestCache();
            $wpfc->deleteCache();
        }

        if (class_exists('WP_Optimize')) {
            do_action('wp_optimize_clear_cache');
        }

        if (class_exists('Cache_Enabler')) {
            do_action('cache_enabler_clear_cache');
        }

        if (class_exists('WP_Hummingbird')) {
            do_action('wphb_clear_cache');
        }

        if (class_exists('autoptimizeCache')) {
            autoptimizeCache::clearall();
        }
    }

    /**
     * Register REST API endpoints
     */
    private function define_rest_api()
    {
        add_action('rest_api_init', array($this, 'register_rest_routes'));
    }

    /**
     * Add admin menu pages.
     */
    public function add_admin_menu()
    {
        // Add top level menu
        add_menu_page(
            esc_html__('Digispot AI', 'digispot-ai'),
            esc_html__('Digispot AI', 'digispot-ai'),
            // Opens for the SEO workspace (admins, SEO Managers, roles given
            // "Use SEO tools", and Editors unless access is restricted).
            Digispot_Role_Manager::AREA_WORKSPACE,
            'digispot-ai',
            array($this, 'display_admin_page'),
            plugin_dir_url(dirname(__FILE__)) . 'includes/assets/images/digispot-ai-icon.svg',
            99
        );

        // ---------------------------------------------------------------
        // Primary navigation. All render the same React app; the SPA routes
        // by the ?page= slug and shows sub-tabs internally.
        // Crawl Log is a top-level item (before Settings) so it stays visible.
        // Labels must match NAV_SECTIONS in src/constants/navigation.ts.
        // ---------------------------------------------------------------
        $sections = array(
            array(esc_html__('Overview', 'digispot-ai'),          esc_html__('Overview', 'digispot-ai'),          'digispot-ai'),               // parent default
            array(esc_html__('SEO Audit', 'digispot-ai'),         esc_html__('SEO Audit', 'digispot-ai'),         'digispot-ai-seo-audit'),
            array(esc_html__('Search & AI', 'digispot-ai'),       esc_html__('Search & AI', 'digispot-ai'),       'digispot-ai-search-ai'),
            array(esc_html__('Analytics', 'digispot-ai'),         esc_html__('Analytics', 'digispot-ai'),         'digispot-ai-google-services'),
            array(esc_html__('Search Appearance', 'digispot-ai'), esc_html__('Search Appearance', 'digispot-ai'), 'digispot-ai-appearance'),
            array(esc_html__('Technical SEO', 'digispot-ai'),     esc_html__('Technical SEO', 'digispot-ai'),     'digispot-ai-sitemap'),
            array(esc_html__('Crawl Log', 'digispot-ai'),         esc_html__('Crawl Log', 'digispot-ai'),         'digispot-ai-crawl-log'),
            array(esc_html__('AI Agent (MCP)', 'digispot-ai'),    esc_html__('AI Agent (MCP)', 'digispot-ai'),    'digispot-ai-agent'),
            array(esc_html__('Settings', 'digispot-ai'),          esc_html__('Settings', 'digispot-ai'),          'digispot-ai-settings'),
        );
        // Who sees each section: the workspace for SEO work, site settings for
        // site-wide SEO configuration, administrators for AI agents and Settings
        // (every Settings tab is admin-only since Site & Branding moved to
        // Search Appearance).
        $section_caps = array(
            'digispot-ai-appearance' => Digispot_Role_Manager::AREA_SETTINGS,
            'digispot-ai-sitemap'    => Digispot_Role_Manager::AREA_SETTINGS,
            'digispot-ai-crawl-log'  => Digispot_Role_Manager::AREA_SETTINGS,
            'digispot-ai-settings'   => 'manage_options',
            'digispot-ai-agent'      => 'manage_options',
        );
        foreach ($sections as $s) {
            // AI Agent module off: the page stays routable (bookmarks show a "turned off" notice) but leaves the menu.
            $hidden = 'digispot-ai-agent' === $s[2] && ! $this->module_enabled('ai_agents');
            add_submenu_page(
                $hidden ? '' : 'digispot-ai',
                $s[0],
                $s[1],
                $section_caps[$s[2]] ?? Digispot_Role_Manager::AREA_WORKSPACE,
                $s[2],
                array($this, 'display_admin_page')
            );
        }

        // ---------------------------------------------------------------
        // Legacy slugs — kept routable so old bookmarks (?page=…) still boot
        // the SPA, which then redirects to the new nested route. An empty
        // string parent (not null: null reaches plugin_basename() on stock
        // WP with PHP 8.1+ and throws a strpos() deprecation) registers a
        // real, capability-checked page that WP never attaches to a menu, so
        // it stays hidden without the add-then-remove_submenu_page dance,
        // which dropped the slug from $submenu before admin.php could
        // resolve a page hook for it and made every one of these bookmarks
        // 403 ("Sorry, you are not allowed to access this page") for every
        // user, including administrators.
        // ---------------------------------------------------------------
        $legacy_slugs = array(
            // 1.0.2 sections: Content and AI SEO merged into SEO Audit and Search Appearance (1.0.3).
            'digispot-ai-pages',
            'digispot-ai-ai-settings',
            'digispot-ai-redirects',
            'digispot-ai-local-seo',
            'digispot-ai-robots',
            'digispot-ai-llms',
            'digispot-ai-indexnow',
            'digispot-ai-site-settings',
            'digispot-ai-cloud',
            'digispot-ai-modules',
            'digispot-ai-migration',
            'digispot-ai-page-generator',
            'digispot-ai-setup',
        );
        foreach ($legacy_slugs as $slug) {
            add_submenu_page(
                '',
                $slug,
                $slug,
                Digispot_Role_Manager::AREA_WORKSPACE,
                $slug,
                array($this, 'display_admin_page')
            );
        }
    }

    public function enqueue_admin_menu_css()
    {
        ?>
        <?php ob_start(); ?>
            /*
             * Admin menu icon: keep a consistent 20×20 brand mark.
             * When Digispot is the active menu, WP paints the row blue (#2271b1).
             * Our logo is also blue, so without a light plate it vanishes and only
             * the white "D" remains — looking like a tiny speck.
             */
            #toplevel_page_digispot-ai .wp-menu-image {
                display: flex !important;
                align-items: center !important;
                justify-content: center !important;
            }
            #toplevel_page_digispot-ai .wp-menu-image img,
            #toplevel_page_digispot-ai.wp-has-current-submenu .wp-menu-image img,
            #toplevel_page_digispot-ai.current .wp-menu-image img,
            #toplevel_page_digispot-ai:hover .wp-menu-image img {
                width: 20px !important;
                height: 20px !important;
                max-width: 20px !important;
                max-height: 20px !important;
                padding: 0 !important;
                margin: 0 !important;
                opacity: 1 !important;
                filter: none !important;
                object-fit: contain !important;
                box-sizing: border-box !important;
                border-radius: 4px;
            }
            /* Active / hover: white plate so the blue mark stays visible on blue row */
            #toplevel_page_digispot-ai.wp-has-current-submenu .wp-menu-image img,
            #toplevel_page_digispot-ai.current .wp-menu-image img,
            #toplevel_page_digispot-ai:hover .wp-menu-image img {
                background: #fff !important;
                box-shadow: 0 0 0 2px #fff;
            }
            /* Remove WordPress default admin wrapper padding for our app */
            body.digispot-ai-spa #wpcontent {
                padding-left: 0 !important;
                padding-right: 0 !important;
            }
            body.digispot-ai-spa #wpbody-content {
                padding-bottom: 0 !important;
                float: none !important;
            }
            body.digispot-ai-spa .wrap {
                margin: 0 !important;
                padding: 0 !important;
            }
            #digispot-ai-app {
                margin: 0 !important;
                width: 100% !important;
                min-width: 0 !important;
            }
            /* Floated admin output from other plugins (e.g. Hello Dolly's #dolly) would otherwise narrow the app. */
            body.digispot-ai-spa #digispot-ai-app {
                clear: both;
            }
            /* SPA header is primary nav — hide duplicate WP submenu items */
            body.digispot-ai-spa #toplevel_page_digispot-ai .wp-submenu-wrap {
                display: none !important;
            }
        <?php digispot_ai_add_inline_style( 'admin-menu', ob_get_clean() ); ?>
        <?php
    }

    /**
     * Tag Digispot admin screens so we can hide duplicate WP submenu chrome.
     *
     * @param string $classes Space-separated admin body classes.
     * @return string
     */
    public function filter_admin_body_class($classes)
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        // Not the AI app sign-in consent screen: it is plain wp-admin markup and needs WordPress's own spacing.
        if ($screen && strpos($screen->id, 'digispot-ai') !== false
            && ! (class_exists('Digispot_Mcp_OAuth') && 'admin_page_' . Digispot_Mcp_OAuth::CONSENT_PAGE === $screen->id)) {
            $classes .= ' digispot-ai-spa';
        }
        return $classes;
    }

    /**
     * Display the admin page content.
     */
    public function display_admin_page()
    {
        echo '<div id="digispot-ai-app"></div>';
    }

    /**
     * Register REST API routes
     */
    public function register_rest_routes()
    {
        // Get pages and posts
        register_rest_route('digispot-ai/v1', '/pages', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_pages'),
            'permission_callback' => function () {
                return current_user_can('edit_posts');
            }
        ));

        register_rest_route('digispot-ai/v1', '/posts', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_posts'),
            'permission_callback' => function () {
                return current_user_can('edit_posts');
            }
        ));

        // Get page detail with SEO analysis data
        register_rest_route('digispot-ai/v1', '/pages/(?P<id>\d+)', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_page_seo_analysis'),
            // The report renders the post's content and schema, so the caller must be able to
            // edit this post (edit_posts alone would expose other users' private pages).
            'permission_callback' => function ($request) {
                return current_user_can('edit_posts')
                    && Digispot_Role_Manager::can_edit_post_seo((int) $request['id']);
            },
            'args' => array(
                'id' => array(
                    'required' => true,
                    'validate_callback' => function ($param) {
                        return is_numeric($param);
                    }
                )
            )
        ));

        // Get meta for a specific content
        register_rest_route('digispot-ai/v1', '/meta/(?P<type>[a-zA-Z0-9-]+)/(?P<id>\d+)', array(
            'methods' => 'GET',
            'callback' => array(
                $this,
                'get_content_meta'

            ),
            'permission_callback' => function ($request) {
                return Digispot_Role_Manager::can_edit_post_seo((int) $request['id']);
            }
        ));

        // Update content and meta
        register_rest_route('digispot-ai/v1', '/update-content', array(
            'methods' => 'POST',
            'callback' => array($this, 'update_content'),
            'permission_callback' => function ($request) {
                // Per-post check; a missing or unknown id falls through to the
                // SEO-tier gate so the handler still answers 400/404.
                $id = (int) $request->get_param('id');
                return ($id > 0 && get_post($id))
                    ? Digispot_Role_Manager::can_edit_post_seo($id)
                    : Digispot_Role_Manager::rest_can_manage_seo();
            }
        ));

        // Apply a signed FixPlan (validate + execute whitelisted operations)
        register_rest_route('digispot-ai/v1', '/fix/apply', array(
            'methods' => 'POST',
            'callback' => array($this, 'apply_fix_plan'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            }
        ));

        // Trust & Fix All: build + sign a FixPlan locally from field/value
        // pairs, then run it through the full validate + execute pipeline.
        register_rest_route('digispot-ai/v1', '/fix/bulk-apply', array(
            'methods' => 'POST',
            'callback' => array($this, 'bulk_apply_fixes'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            }
        ));

        // Batch-set alt text on media-library attachments (image bulk fix)
        register_rest_route('digispot-ai/v1', '/image-alt', array(
            'methods' => 'POST',
            'callback' => array($this, 'set_image_alt_batch'),
            'permission_callback' => function () {
                return current_user_can('edit_posts');
            }
        ));

        // Competitor detection endpoint
        register_rest_route('digispot-ai/v1', '/competitor-check', array(
            'methods' => 'GET',
            'callback' => array($this, 'check_competitor_plugins'),
            'permission_callback' => function () {
                return current_user_can('edit_posts');
            }
        ));

        // Migration endpoint — site-wide SEO meta overwrite; admins only.
        register_rest_route('digispot-ai/v1', '/migrate-from-competitor', array(
            'methods' => 'POST',
            'callback' => array($this, 'migrate_from_competitor'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            }
        ));

        // Settings endpoints
        register_rest_route('digispot-ai/v1', '/settings', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_settings'),
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' )
        ));

        register_rest_route('digispot-ai/v1', '/settings', array(
            'methods' => 'POST',
            'callback' => array($this, 'update_settings'),
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' )
        ));

        // Force a full Digispot XML sitemap rebuild (uploads/digispot-ai/sitemap/).
        register_rest_route('digispot-ai/v1', '/sitemap/regenerate', array(
            'methods' => 'POST',
            'callback' => array($this, 'regenerate_sitemap'),
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' )
        ));

        // Initialize and register AI endpoints
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/api/class-ai-endpoints.php';
        $ai_endpoints = new Digispot_AI_Endpoints();
        $ai_endpoints->register_routes();

        // Redirects endpoints
        register_rest_route('digispot-ai/v1', '/redirects', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_redirects'),
            'permission_callback' => array($this, 'rest_admin_permission_check')
        ));

        register_rest_route('digispot-ai/v1', '/redirects', array(
            'methods' => 'POST',
            'callback' => array($this, 'create_redirect'),
            'permission_callback' => array($this, 'rest_admin_permission_check')
        ));

        register_rest_route('digispot-ai/v1', '/redirects/(?P<id>\d+)', array(
            'methods' => 'PUT',
            'callback' => array($this, 'update_redirect'),
            'permission_callback' => array($this, 'rest_admin_permission_check')
        ));

        register_rest_route('digispot-ai/v1', '/redirects/(?P<id>\d+)', array(
            'methods' => 'DELETE',
            'callback' => array($this, 'delete_redirect'),
            'permission_callback' => array($this, 'rest_admin_permission_check')
        ));

        register_rest_route('digispot-ai/v1', '/redirects/stats', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_redirect_stats'),
            'permission_callback' => array($this, 'rest_admin_permission_check')
        ));

        // Redirect suggestions (e.g. an unpublished product → its category).
        register_rest_route('digispot-ai/v1', '/redirects/suggestions', array(
            'methods' => 'GET',
            'callback' => static function () {
                return rest_ensure_response(Digispot_Redirects_Manager::pending_suggestions());
            },
            'permission_callback' => array($this, 'rest_admin_permission_check')
        ));
        register_rest_route('digispot-ai/v1', '/redirects/suggestions/(?P<sid>[a-f0-9]{12})', array(
            array(
                'methods' => 'POST',
                'callback' => static function ($request) {
                    $params = $request->get_json_params();
                    $target = is_array($params) && isset($params['target']) ? esc_url_raw((string) $params['target']) : '';
                    return rest_ensure_response(Digispot_Redirects_Manager::accept_suggestion((string) $request['sid'], $target));
                },
                'permission_callback' => array($this, 'rest_admin_permission_check')
            ),
            array(
                'methods' => 'DELETE',
                'callback' => static function ($request) {
                    return rest_ensure_response(array('dismissed' => Digispot_Redirects_Manager::dismiss_suggestion((string) $request['sid'])));
                },
                'permission_callback' => array($this, 'rest_admin_permission_check')
            ),
        ));

        // Bulk actions, CSV export/import (1.0.1).
        register_rest_route('digispot-ai/v1', '/redirects/bulk', array(
            'methods' => 'POST',
            'callback' => function ($request) {
                return rest_ensure_response($this->redirects_manager->bulk((array) $request['ids'], (string) $request['action'], (string) $request['group']));
            },
            'permission_callback' => array($this, 'rest_admin_permission_check'),
            'args' => array(
                'ids' => array('type' => 'array', 'items' => array('type' => 'integer'), 'required' => true),
                'action' => array('type' => 'string', 'enum' => array('enable', 'pause', 'delete', 'group'), 'required' => true),
                'group' => array('type' => 'string', 'maxLength' => 60, 'default' => ''),
            ),
        ));
        register_rest_route('digispot-ai/v1', '/redirects/export', array(
            'methods' => 'GET',
            'callback' => static function () {
                return rest_ensure_response(array('filename' => 'redirects-' . gmdate('Y-m-d') . '.csv', 'csv' => Digispot_Redirects_CSV::export()));
            },
            'permission_callback' => array($this, 'rest_admin_permission_check'),
        ));
        register_rest_route('digispot-ai/v1', '/redirects/import', array(
            'methods' => 'POST',
            'callback' => static function ($request) {
                return rest_ensure_response(Digispot_Redirects_CSV::import(
                    (string) $request['csv'],
                    (bool) $request['dry_run'],
                    (int) $request['offset'],
                    (int) $request['limit'],
                    (string) $request['import_id']
                ));
            },
            'permission_callback' => array($this, 'rest_admin_permission_check'),
            'args' => array(
                'csv' => array('type' => 'string', 'required' => true),
                'dry_run' => array('type' => 'boolean', 'default' => true),
                'offset' => array('type' => 'integer', 'minimum' => 0, 'default' => 0),
                'limit' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 200),
                'import_id' => array('type' => 'string', 'maxLength' => 64, 'default' => ''),
            ),
        ));

        register_rest_route('digispot-ai/v1', '/redirects/(?P<id>\d+)/toggle-status', array(
            'methods' => 'POST',
            'callback' => array($this, 'toggle_redirect_status'),
            'permission_callback' => array($this, 'rest_admin_permission_check')
        ));

        // 404 monitor endpoints
        register_rest_route('digispot-ai/v1', '/404-monitor', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_404_logs'),
            'permission_callback' => array($this, 'rest_admin_permission_check')
        ));
        register_rest_route('digispot-ai/v1', '/404-monitor/stats', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_404_stats'),
            'permission_callback' => array($this, 'rest_admin_permission_check')
        ));
        register_rest_route('digispot-ai/v1', '/404-monitor/clear-bots', array(
            'methods' => 'POST',
            'callback' => array($this, 'clear_404_bot_logs'),
            'permission_callback' => array($this, 'rest_admin_permission_check')
        ));
        register_rest_route('digispot-ai/v1', '/404-monitor/(?P<id>\d+)', array(
            'methods' => 'DELETE',
            'callback' => array($this, 'delete_404_log'),
            'permission_callback' => array($this, 'rest_admin_permission_check')
        ));
        register_rest_route('digispot-ai/v1', '/404-monitor/(?P<id>\d+)/redirect', array(
            'methods' => 'POST',
            'callback' => array($this, 'create_redirect_from_404'),
            'permission_callback' => array($this, 'rest_admin_permission_check')
        ));

        // IndexNow (instant indexing) endpoints
        register_rest_route('digispot-ai/v1', '/indexnow', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_indexnow_config'),
            'permission_callback' => array($this, 'rest_admin_permission_check')
        ));
        register_rest_route('digispot-ai/v1', '/indexnow', array(
            'methods' => 'POST',
            'callback' => array($this, 'save_indexnow_config'),
            'permission_callback' => array($this, 'rest_admin_permission_check')
        ));
        register_rest_route('digispot-ai/v1', '/indexnow/submit', array(
            'methods' => 'POST',
            'callback' => array($this, 'submit_indexnow'),
            'permission_callback' => array($this, 'rest_admin_permission_check')
        ));

        // SEO meta CSV import/export
        register_rest_route('digispot-ai/v1', '/seo-csv/export', array(
            'methods' => 'GET',
            'callback' => array($this, 'export_seo_csv'),
            'permission_callback' => array($this, 'rest_admin_permission_check')
        ));
        register_rest_route('digispot-ai/v1', '/seo-csv/import', array(
            'methods' => 'POST',
            'callback' => array($this, 'import_seo_csv'),
            'permission_callback' => array($this, 'rest_admin_permission_check')
        ));

        // Link counter endpoints
        register_rest_route('digispot-ai/v1', '/link-counts/summary', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_link_counts_summary'),
            'permission_callback' => array('Digispot_Role_Manager', 'rest_can_use_workspace')
        ));
        register_rest_route('digispot-ai/v1', '/link-counts/(?P<id>\d+)', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_post_link_counts'),
            'permission_callback' => array($this, 'rest_permission_check')
        ));

        // Role manager endpoints (admin only)
        register_rest_route('digispot-ai/v1', '/roles', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_roles_matrix'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            }
        ));
        register_rest_route('digispot-ai/v1', '/roles', array(
            'methods' => 'POST',
            'callback' => array($this, 'save_roles_matrix'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            }
        ));

        // Team access → People (WordPress's own user caps decide each action)
        register_rest_route('digispot-ai/v1', '/roles/people', array(
            array(
                'methods' => 'GET',
                'callback' => array('Digispot_Role_Manager', 'rest_list_people'),
                'permission_callback' => function () {
                    return current_user_can('manage_options') && current_user_can('list_users');
                }
            ),
            array(
                'methods' => 'POST',
                'callback' => array('Digispot_Role_Manager', 'rest_add_person'),
                'permission_callback' => function () {
                    return current_user_can('manage_options') && (current_user_can('create_users') || current_user_can('promote_users'));
                }
            ),
        ));
        register_rest_route('digispot-ai/v1', '/roles/people/(?P<id>\\d+)', array(
            'methods' => 'POST',
            'callback' => array('Digispot_Role_Manager', 'rest_change_role'),
            'permission_callback' => function () {
                return current_user_can('manage_options') && current_user_can('promote_users');
            }
        ));

        // WooCommerce status endpoint
        register_rest_route('digispot-ai/v1', '/woocommerce-status', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_woocommerce_status'),
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_use_workspace' )
        ));

        // Local SEO endpoint
        register_rest_route('digispot-ai/v1', '/local-seo', array(
            'methods' => array('GET', 'POST', 'DELETE'),
            'callback' => 'digispot_local_seo_api_handler',
            'permission_callback' => function () {
                return Digispot_Role_Manager::rest_can_manage_settings() && digispot_module_enabled('local_seo');
            }
        ));

        // Local SEO - Set as site schema endpoint
        register_rest_route('digispot-ai/v1', '/local-seo/set-site-schema', array(
            'methods' => 'POST',
            'callback' => 'digispot_set_site_schema_callback',
            'permission_callback' => function () {
                return Digispot_Role_Manager::rest_can_manage_settings() && digispot_module_enabled('local_seo');
            }
        ));

        // Local SEO - Get site schema record ID endpoint
        register_rest_route('digispot-ai/v1', '/local-seo/site-schema-id', array(
            'methods' => 'GET',
            'callback' => 'digispot_get_site_schema_id_callback',
            'permission_callback' => function () {
                return Digispot_Role_Manager::rest_can_manage_settings() && digispot_module_enabled('local_seo');
            }
        ));

        // Schema configuration endpoints
        register_rest_route('digispot-ai/v1', '/schema/site', array(
            array(
                'methods' => 'GET',
                'callback' => 'digispot_get_schema_config_callback',
                'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' )
            ),
            array(
                'methods' => 'POST',
                'callback' => 'digispot_save_schema_config_callback',
                'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' )
            )
        ));

        // Page Schema endpoints
        digispot_register_page_schema_routes();

        // SEO Audit endpoints
        register_rest_route('digispot-ai/v1', '/seo-audit/analysis/(?P<id>\d+)', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_seo_analysis'),
            // Per-post, not only can_manage_seo(). Missing posts fall through
            // so the handler can 404; an existing post requires can_edit_post_seo.
            'permission_callback' => function ($request) {
                $id = (int) $request['id'];
                return ($id > 0 && get_post($id))
                    ? Digispot_Role_Manager::can_edit_post_seo($id)
                    : $this->rest_permission_check($request);
            }
        ));

        register_rest_route('digispot-ai/v1', '/seo-audit/pages', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_seo_pages_list'),
            'permission_callback' => array('Digispot_Role_Manager', 'rest_can_use_workspace')
        ));

        // Aggregate site-wide stats (score buckets + totals) in one indexed
        // query — so the Pages cards and Dashboard site score are correct at any
        // page count, instead of being computed over a 100-row FE sample.
        register_rest_route('digispot-ai/v1', '/seo-audit/stats', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_seo_stats'),
            'permission_callback' => array('Digispot_Role_Manager', 'rest_can_use_workspace')
        ));

        register_rest_route('digispot-ai/v1', '/seo-audit/queue/stats', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_seo_queue_stats'),
            'permission_callback' => array('Digispot_Role_Manager', 'rest_can_use_workspace')
        ));

        // Frontend-driven batch processor: processes 3 queued pages synchronously
        // per request so audit progress moves even on localhost where WP-Cron fails.
        register_rest_route('digispot-ai/v1', '/seo-audit/queue/process-batch', array(
            'methods' => 'POST',
            'callback' => array($this, 'process_seo_queue_batch'),
            'permission_callback' => array('Digispot_Role_Manager', 'rest_can_use_workspace')
        ));

        // "Stop audit": pages still waiting are dropped; results so far are kept.
        register_rest_route('digispot-ai/v1', '/seo-audit/queue/cancel', array(
            'methods' => 'POST',
            'callback' => array($this, 'cancel_seo_queue'),
            'permission_callback' => array('Digispot_Role_Manager', 'rest_can_use_workspace')
        ));

        register_rest_route('digispot-ai/v1', '/seo-audit/trigger/(?P<id>\d+)', array(
            'methods' => 'POST',
            'callback' => array($this, 'trigger_seo_analysis'),
            // Re-audit one page: people who may edit that page's SEO.
            'permission_callback' => function ($request) {
                $id = (int) $request['id'];
                return ($id > 0 && get_post($id))
                    ? Digispot_Role_Manager::can_edit_post_seo($id)
                    : $this->rest_permission_check($request);
            }
        ));

        // Site-wide audit trigger endpoint
        register_rest_route('digispot-ai/v1', '/seo-audit/trigger-site', array(
            'methods' => 'POST',
            'callback' => array($this, 'trigger_site_audit'),
            'permission_callback' => array('Digispot_Role_Manager', 'rest_can_use_workspace')
        ));

        // Issue summary endpoint
        register_rest_route('digispot-ai/v1', '/seo-audit/issues/summary', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_issues_summary'),
            'permission_callback' => array('Digispot_Role_Manager', 'rest_can_use_workspace')
        ));

        // Filter pages by issue endpoint
        register_rest_route('digispot-ai/v1', '/seo-audit/pages/by-issue', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_pages_by_issue'),
            'permission_callback' => array('Digispot_Role_Manager', 'rest_can_use_workspace')
        ));

        // Images missing alt text across the site (drives the image bulk-fix UI)
        register_rest_route('digispot-ai/v1', '/seo-audit/images-without-alt', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_images_without_alt'),
            'permission_callback' => array('Digispot_Role_Manager', 'rest_can_use_workspace')
        ));

        // CSV export endpoint
        register_rest_route('digispot-ai/v1', '/seo-audit/export', array(
            'methods' => 'GET',
            'callback' => array($this, 'export_seo_data'),
            'permission_callback' => array('Digispot_Role_Manager', 'rest_can_use_workspace')
        ));

        // Get analysis runs list
        register_rest_route('digispot-ai/v1', '/seo-audit/runs', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_analysis_runs'),
            'permission_callback' => array('Digispot_Role_Manager', 'rest_can_use_workspace')
        ));

        // Get run details
        register_rest_route('digispot-ai/v1', '/seo-audit/runs/(?P<run_id>[a-f0-9\-]+)', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_run_details'),
            'permission_callback' => array('Digispot_Role_Manager', 'rest_can_use_workspace')
        ));

        // Get post history/trends
        register_rest_route('digispot-ai/v1', '/seo-audit/history/(?P<post_id>\d+)', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_post_history'),
            'permission_callback' => array($this, 'rest_permission_check')
        ));

        // Mark issue as fixed manually
        register_rest_route('digispot-ai/v1', '/seo-audit/issues/(?P<issue_id>\d+)/mark-fixed', array(
            'methods' => 'POST',
            'callback' => array($this, 'mark_issue_fixed'),
            'permission_callback' => array($this, 'rest_permission_check')
        ));

        // Mark issue as ignored
        register_rest_route('digispot-ai/v1', '/seo-audit/issues/(?P<issue_id>\d+)/ignore', array(
            'methods' => 'POST',
            'callback' => array($this, 'ignore_issue'),
            'permission_callback' => array($this, 'rest_permission_check')
        ));

        // Get recently fixed issues
        register_rest_route('digispot-ai/v1', '/seo-audit/recently-fixed', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_recently_fixed_issues'),
            'permission_callback' => array('Digispot_Role_Manager', 'rest_can_use_workspace')
        ));

        // AI generation endpoint
        register_rest_route('digispot-ai/v1', '/ai/generate', array(
            'methods' => 'POST',
            'callback' => array($this, 'ai_generate_content'),
            'permission_callback' => function ($request) {
                // Per-post check; a missing or unknown post_id falls through to
                // the SEO-tier gate so the handler still answers 400/404.
                $id = (int) $request->get_param('post_id');
                return ($id > 0 && get_post($id))
                    ? Digispot_Role_Manager::can_edit_post_seo($id)
                    : Digispot_Role_Manager::rest_can_manage_seo();
            }
        ));

        // Site Settings endpoints
        register_rest_route('digispot-ai/v1', '/site-settings', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_site_settings'),
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' )
        ));

        register_rest_route('digispot-ai/v1', '/site-settings', array(
            'methods' => 'POST',
            'callback' => array($this, 'save_site_settings'),
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' )
        ));

        // Robots.txt endpoints
        register_rest_route('digispot-ai/v1', '/robots-info', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_robots_info'),
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' )
        ));

        register_rest_route('digispot-ai/v1', '/robots-config', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_robots_config_api'),
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' )
        ));

        register_rest_route('digispot-ai/v1', '/robots-config', array(
            'methods' => 'POST',
            'callback' => array($this, 'save_robots_config_api'),
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' )
        ));

        register_rest_route('digispot-ai/v1', '/robots-update-physical', array(
            'methods' => 'POST',
            'callback' => array($this, 'update_physical_robots_file_api'),
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' )
        ));

        register_rest_route('digispot-ai/v1', '/robots-reset', array(
            'methods' => 'POST',
            'callback' => array($this, 'reset_robots_config_api'),
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' )
        ));

        // LLMs.txt endpoints
        register_rest_route('digispot-ai/v1', '/llms-txt-settings', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_llms_txt_settings_api'),
            'permission_callback' => function () {
                return current_user_can('edit_posts');
            }
        ));

        register_rest_route('digispot-ai/v1', '/llms-txt-settings', array(
            'methods' => 'POST',
            'callback' => array($this, 'save_llms_txt_settings_api'),
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' )
        ));

        register_rest_route('digispot-ai/v1', '/llms-txt-preview', array(
            'methods' => 'GET',
            'callback' => array($this, 'preview_llms_txt_api'),
            'permission_callback' => function () {
                return current_user_can('edit_posts');
            }
        ));

        register_rest_route('digispot-ai/v1', '/llms-txt-cache', array(
            'methods' => array('DELETE', 'POST'),
            'callback' => array($this, 'clear_llms_txt_cache_api'),
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' )
        ));

        // Google OAuth endpoints
        register_rest_route('digispot-ai/v1', '/google/auth-url/(?P<service>[a-zA-Z0-9_-]+)', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_google_auth_url'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            }
        ));

        register_rest_route('digispot-ai/v1', '/google/callback', array(
            'methods' => array('GET', 'POST'),
            'callback' => array($this, 'handle_google_callback'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            }
        ));

        register_rest_route('digispot-ai/v1', '/google/status/(?P<service>[a-zA-Z0-9_-]+)', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_google_connection_status'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            }
        ));

        // Get all Google services connection status at once
        register_rest_route('digispot-ai/v1', '/google/connection-status', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_all_google_connection_status'),
            'permission_callback' => function () {
                return current_user_can('edit_posts');
            }
        ));

        register_rest_route('digispot-ai/v1', '/google/disconnect/(?P<service>[a-zA-Z0-9_-]+)', array(
            'methods' => 'POST',
            'callback' => array($this, 'disconnect_google_service'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            }
        ));

        // Google Search Console endpoints
        register_rest_route('digispot-ai/v1', '/google/gsc/properties', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_gsc_properties'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            }
        ));

        register_rest_route('digispot-ai/v1', '/google/gsc/data', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_gsc_data'),
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_use_workspace' )
        ));

        register_rest_route('digispot-ai/v1', '/google/gsc/select-property', array(
            'methods' => 'POST',
            'callback' => array($this, 'save_gsc_property'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            }
        ));

        // Google Analytics endpoints
        register_rest_route('digispot-ai/v1', '/google/analytics/properties', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_analytics_properties'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            }
        ));

        register_rest_route('digispot-ai/v1', '/google/analytics/data', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_analytics_data'),
            'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_use_workspace' )
        ));

        register_rest_route('digispot-ai/v1', '/google/analytics/select-property', array(
            'methods' => 'POST',
            'callback' => array($this, 'save_analytics_property'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            }
        ));

        // Google Business Profile endpoints
        register_rest_route('digispot-ai/v1', '/google/gbp/accounts', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_gbp_accounts'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            }
        ));

        register_rest_route('digispot-ai/v1', '/google/gbp/locations', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_gbp_locations'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            }
        ));

        register_rest_route('digispot-ai/v1', '/google/gbp/insights', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_gbp_insights'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            }
        ));

        register_rest_route('digispot-ai/v1', '/google/gbp/select-location', array(
            'methods' => 'POST',
            'callback' => array($this, 'save_gbp_location'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            }
        ));
    }

    /**
     * Get social cards image data
     */
    private function get_social_cards_image($post_id)
    {
        $social_image = get_post_meta($post_id, '_digispot_social_cards_image', true);
        if (empty($social_image)) {
            return array(
                'url' => '',
                'alt' => '',
                'width' => 0,
                'height' => 0
            );
        }
        return $social_image;
    }

    /**
     * Enqueue admin scripts and styles.
     */
    public function enqueue_scripts($hook)
    {
        // Only load on plugin pages (main and all submenu pages). Match by
        // prefix instead of a hardcoded list — the old whitelist silently
        // missed newer submenus (indexnow/migration/crawl-log/setup), which
        // rendered a blank page because the SPA bundle never enqueued. Hidden
        // legacy slugs (registered with an empty parent) get the admin_page_
        // prefix and must load the app too, so their redirect runs.
        if ('toplevel_page_digispot-ai' !== $hook
            && 0 !== strpos($hook, 'digispot-ai_page_digispot-ai')
            && 0 !== strpos($hook, 'admin_page_digispot-ai')) {
            return;
        }
        // The AI app sign-in consent screen is plain wp-admin markup with no app container.
        if (class_exists('Digispot_Mcp_OAuth') && 'admin_page_' . Digispot_Mcp_OAuth::CONSENT_PAGE === $hook) {
            return;
        }

        // Enqueue WordPress media library
        wp_enqueue_media();

        // Get file paths for versioning
        $js_file = DIGISPOT_AI_PLUGIN_DIR . 'admin/js/digispot-ai-app.js';
        $css_file = DIGISPOT_AI_PLUGIN_DIR . 'admin/css/digispot-ai-app.css';

        // Shared design tokens (CSS custom properties + self-hosted Inter @font-face).
        // Registered once, enqueued/depended-on by the SPA and every PHP panel.
        digispot_register_design_tokens();
        wp_enqueue_style('digispot-tokens');

        // Digispot screens are a full app shell: suppress other plugins'
        // admin notices here (they rendered BEHIND the fixed app header as a
        // clipped sliver and pushed the whole app ~130px down). Scoped to
        // this enqueue, which only runs on digispot-ai admin pages.
        wp_add_inline_style('digispot-tokens', '
            #wpbody-content .notice,
            #wpbody-content .updated,
            #wpbody-content .update-nag,
            #wpbody-content .error,
            #wpbody-content .e-notice { display: none !important; }
        ');

        // Preload the self-hosted Inter woff2 so it is fetched early (font-display:swap
        // means text renders immediately in the system fallback, then swaps in).
        add_action('admin_head', array($this, 'preload_inter_font'));

        // Enqueue the Vite-built React app as a module with file-based versioning
        wp_enqueue_script(
            'digispot-ai-app',
            DIGISPOT_AI_PLUGIN_URL . 'admin/js/digispot-ai-app.js',
            // wp-date: dates in the site's own format, timezone and language (src/lib/siteDate.ts).
            // wp-hooks: window.digispotAi.hooks for add-ons (src/sdk/).
            array('wp-i18n', 'wp-date', 'wp-hooks'),
            file_exists($js_file) ? filemtime($js_file) : DIGISPOT_AI_VERSION,
            true
        );
        Digispot_Script_Translations::set('digispot-ai-app');

        // Add module type attribute to the script
        add_filter('script_loader_tag', array($this, 'add_module_to_script'), 10, 3);

        // Enqueue styles with file-based versioning. Depends on digispot-tokens so the
        // CSS custom properties (--ds-*) referenced by the bundle are loaded first.
        wp_enqueue_style(
            'digispot-ai-app-styles',
            DIGISPOT_AI_PLUGIN_URL . 'admin/css/digispot-ai-app.css',
            array('digispot-tokens'),
            file_exists($css_file) ? filemtime($css_file) : DIGISPOT_AI_VERSION
        );

        // Keep the WordPress admin menu pinned while the (often tall) Digispot
        // SPA content scrolls. Without this the whole admin document scrolls as
        // one, taking the left admin menu out of view.
        wp_add_inline_style('digispot-ai-app-styles', '
            #adminmenuwrap {
                position: sticky;
                top: 32px;
                height: calc(100vh - 32px);
                overflow-y: auto;
            }
            @media screen and (max-width: 782px) {
                #adminmenuwrap { position: relative; top: 0; height: auto; }
            }
            #digispot-ai-app a, #digispot-ai-app a:visited { color: inherit; text-decoration: none; }
            #digispot-ai-app .text-white, #digispot-ai-app .text-white:hover, #digispot-ai-app .text-white:focus, #digispot-ai-app .text-white:active, #digispot-ai-app .text-white:visited, #digispot-ai-app .text-white *, #digispot-ai-app button.text-white, #digispot-ai-app button.text-white:hover, #digispot-ai-app button[class*="bg-blue-600"], #digispot-ai-app button[class*="bg-blue-600"]:hover, #digispot-ai-app button[class*="bg-blue-600"]:focus, #digispot-ai-app button[class*="bg-blue-600"]:active, #digispot-ai-app button[class*="bg-blue-600"] * { color: #ffffff !important; }
        ');

        // Add WordPress data to window object for the React app
        wp_add_inline_script(
            'digispot-ai-app',
            'window.digispotAiData = ' . wp_json_encode(array(
                'root' => esc_url_raw(rest_url()),
                'restUrl' => esc_url_raw(rest_url()),
                // Plugin namespace already included — frontend must not append
                // /digispot-ai/v1 again. rest_url() is correct for pretty and
                // ?rest_route= permalinks.
                'apiBase' => untrailingslashit(esc_url_raw(rest_url('digispot-ai/v1/'))),
                'nonce' => wp_create_nonce('wp_rest'),
                'pluginUrl' => DIGISPOT_AI_PLUGIN_URL,
                'adminUrl' => admin_url('admin.php?page=digispot-ai'),
                // Front-end URLs (robots.txt preview) — correct for sites in a subdirectory.
                'homeUrl' => home_url('/'),
                // Shows the Technical SEO → WooCommerce tab.
                'woocommerce' => class_exists('WooCommerce'),
                // Page Generator builds Elementor pages; its route exists only with Elementor.
                'elementor' => (bool) did_action('elementor/loaded'),
                // Shows the AI Agent (MCP) section (ai_agents module).
                'aiAgents' => $this->module_enabled('ai_agents'),
                // Shows the Technical SEO → Auto links tab (auto_links module).
                'autoLinks' => $this->module_enabled('auto_links'),
                // What this user can open: the app hides sections and tabs
                // outside it (the REST routes enforce the same rules).
                'access' => Digispot_Role_Manager::access_summary(),
                // One-time "what moved" notice after an update from a pre-1.0.3 menu (per user).
                'menuNotice' => class_exists('Digispot_Menu_Notice') && Digispot_Menu_Notice::should_show(),
                // Add-ons (src/sdk/): plugin version + add-on API version the app exposes,
                // registered add-ons (slug → version) and the Pro catalog the app shows as
                // locked teaser tabs until the Pro add-on provides those modules.
                'version' => DIGISPOT_AI_VERSION,
                'addonApi' => DIGISPOT_AI_ADDON_API_VERSION,
                'addons' => Digispot_Addons::versions(),
                'proUrl' => Digispot_Addons::PRO_URL,
                // The locked Pro tabs' steps: account download page, WordPress's upload screen
                // (only for users who may install plugins) and whether the Pro zip is already here.
                'proDownloadUrl' => Digispot_Addons::DOWNLOAD_URL,
                'pluginUploadUrl' => current_user_can('install_plugins') ? admin_url('plugin-install.php?tab=upload') : '',
                'proInstalled' => file_exists(WP_PLUGIN_DIR . '/' . Digispot_Addons::PRO_FILE),
                // Active but not registered: Pro is dormant (it needs an update to match this version).
                'proDormant' => function_exists('is_plugin_active') && is_plugin_active(Digispot_Addons::PRO_FILE) && ! Digispot_Addons::is_pro_active(),
                'proTeasers' => Digispot_Addons::teasers_enabled(),
                'proCatalog' => Digispot_Addons::pro_catalog(),
            )),
            'before'
        );
    }

    /**
     * Emit a <link rel="preload"> for the self-hosted Inter woff2 so it is fetched
     * early. font-display:swap (in tokens.css) still renders the system fallback
     * immediately, so this only accelerates the swap — never blocks paint.
     */
    public function preload_inter_font()
    {
        $href = DIGISPOT_AI_PLUGIN_URL . 'admin/fonts/Inter.woff2';
        printf(
            '<link rel="preload" href="%s" as="font" type="font/woff2" crossorigin>' . "\n",
            esc_url($href)
        );
    }

    /**
     * Enqueue DigispotAI's CustomGutenberg editor assets
     */
    public function enqueue_gutenberg_editor_assets()
    {
        // First enqueue WordPress dependencies as regular scripts
        wp_enqueue_script('wp-plugins');
        wp_enqueue_script('wp-editor');
        wp_enqueue_script('wp-element');
        wp_enqueue_script('wp-data');
        wp_enqueue_script('wp-components');
        wp_enqueue_script('wp-edit-post');
        wp_enqueue_script('wp-blocks');
        wp_enqueue_script('wp-i18n');
        wp_enqueue_script('wp-compose');

        // Get file path for versioning
        $gutenberg_js_file = DIGISPOT_AI_PLUGIN_DIR . 'admin/js/digispot-ai-gutenberg-editor.js';

        // Then enqueue our script as a module with file-based versioning
        wp_enqueue_script(
            'digispot-gutenberg-editor',
            DIGISPOT_AI_PLUGIN_URL . 'admin/js/digispot-ai-gutenberg-editor.js',
            array('wp-i18n'), // Editor packages are enqueued above; wp-i18n carries the translations
            file_exists($gutenberg_js_file) ? filemtime($gutenberg_js_file) : DIGISPOT_AI_VERSION,
            true
        );
        Digispot_Script_Translations::set('digispot-gutenberg-editor');

        // Which plugin prints the SEO tags, so the SEO panel can say when values
        // set here aren't shown on the site yet (no extra request). Attached
        // to a core handle: the module-type tag filter below replaces our own.
        $coexist = array( 'headOwner' => null, 'importUrl' => null, 'imported' => false );
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/migration/class-migration-detector.php';
        $coexist_state = Digispot_Migration_Detector::coexist_state();
        if ( null !== $coexist_state ) {
            $coexist['headOwner'] = $coexist_state['owner'];
            if ( current_user_can( 'manage_options' ) ) {
                $coexist['importUrl'] = admin_url( 'admin.php?page=digispot-ai' ) . '#/settings/migration' . ( $coexist_state['source'] ? '?source=' . rawurlencode( $coexist_state['source'] ) : '' );
                $coexist['imported']  = $coexist_state['imported'];
            }
        }
        wp_add_inline_script( 'wp-plugins', 'window.digispotEditorCoexist = ' . wp_json_encode( $coexist ) . ';', 'after' );

        // Live score bootstrap: enabled flag, REST root/nonce, and the server-
        // declared instant-hint rules (Digispot_SEO_Analyzer::instant_rules()) so
        // typing feedback is 0ms without a second scoring engine. See
        // src/editors/shared/live-score/useLiveScore.ts. Same shape
        // as the Classic metabox's bootstrap (Digispot_SEO_Metabox::enqueue_assets())
        // — built once by digispot_live_score_bootstrap_data() (includes/core/module-helpers.php).
        $live_score_data = digispot_live_score_bootstrap_data( get_post() );
        wp_add_inline_script( 'wp-plugins', 'window.digispotLiveScore = ' . wp_json_encode( $live_score_data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'after' );

        // Editor-sidebar styles for the Gutenberg panel (content-update highlight
        // animation etc.). Built by Vite from src/editors/gutenberg/
        // gutenberg-editor.css, which @imports src/editors/shared/editor-panel.css
        // so this entry gets its own CSS file. Depends on digispot-tokens for the --ds-* custom
        // properties it references.
        $gutenberg_css_file = DIGISPOT_AI_PLUGIN_DIR . 'admin/css/digispot-ai-gutenberg-editor.css';
        digispot_register_design_tokens();
        wp_enqueue_style(
            'digispot-gutenberg-editor-styles',
            DIGISPOT_AI_PLUGIN_URL . 'admin/css/digispot-ai-gutenberg-editor.css',
            array('digispot-tokens'),
            file_exists($gutenberg_css_file) ? filemtime($gutenberg_css_file) : DIGISPOT_AI_VERSION
        );

        // Widen the Gutenberg editor content area inside the iframe.
        // add_editor_style() injects the CSS into the editor canvas iframe,
        // overriding the default ~580px max-width on .wp-block elements.
        $editor_css = DIGISPOT_AI_PLUGIN_DIR . 'admin/css/editor-width.css';
        add_editor_style(
            DIGISPOT_AI_PLUGIN_URL . 'admin/css/editor-width.css?v='
            . (file_exists($editor_css) ? filemtime($editor_css) : DIGISPOT_AI_VERSION)
        );
    }

    /**
     * Add type="module" to our Gutenberg Editor JS and the Classic-editor
     * live-score bundle — both are Vite ESM output, and (unlike the main SPA,
     * handled by add_module_to_script()) both entries import shared code from
     * src/lib/live-score/, which Rollup splits into a chunk loaded via a
     * static `import`. A plain <script> tag can't run that.
     */
    public function add_module_type_to_gutenberg_editor($tag, $handle, $src)
    {
        if ($handle === 'digispot-gutenberg-editor' || $handle === 'digispot-ai-classic-editor' || $handle === 'digispot-ai-builder-panel') {
            return $this->module_tag($tag);
        }
        return $tag;
    }

    /**
     * Add type="module" to our React app script
     */
    public function add_module_to_script($tag, $handle, $src)
    {
        if ('digispot-ai-app' === $handle) {
            return $this->module_tag($tag);
        }
        return $tag;
    }

    /**
     * Mark only the external (src) script tag as a module. $tag also holds the
     * handle's inline tags (translations, before/after data), which must stay
     * classic scripts in their original order so they run before the deferred
     * module. Never rebuild the whole tag: that drops the translations script.
     */
    private function module_tag(string $tag): string
    {
        return preg_replace_callback(
            '#<script\b[^>]*\ssrc=[^>]*>#',
            static function ($m) {
                // Drop any type WordPress printed (non-HTML5 contexts) before adding ours.
                $open = preg_replace('#\stype=(["\'])[^"\']*\1#', '', $m[0]);
                return preg_replace('#^<script#', '<script type="module"', $open);
            },
            $tag,
            1
        ) ?? $tag;
    }

    /**
     * Get pages for the REST API
     */
    public function get_pages()
    {
        $args = array(
            'post_type' => array('page', 'post'), // Include both pages and posts
            'post_status' => array('publish', 'draft', 'private'), // Include all relevant states
            'posts_per_page' => 50, // Paginate for performance
            'paged' => isset($_GET['page']) ? absint($_GET['page']) : 1,
            'orderby' => 'modified',
            'order' => 'DESC',
            'suppress_filters' => false, // Allow other plugins to modify query
        );

        if (isset($_GET['slug']) && !empty($_GET['slug'])) {
            $args['name'] = sanitize_title(wp_unslash($_GET['slug']));
        }

        $query = new WP_Query($args);
        $data = array();

        foreach ($query->posts as $post) {
            // Skip revisions
            if (wp_is_post_revision($post->ID)) {
                continue;
            }

            // Get post type label
            $post_type_obj = get_post_type_object($post->post_type);
            $type_label = $post_type_obj ? $post_type_obj->labels->singular_name : $post->post_type;

            $data[] = array(
                'id' => $post->ID,
                'type' => $post->post_type,
                'type_label' => $type_label,
                'title' => array('rendered' => get_the_title($post->ID)),
                'url' => get_permalink($post->ID),
                'slug' => $post->post_name,
                'post_name' => $post->post_name,
                'date' => $post->post_date,
                'modified' => $post->post_modified,
                'status' => $post->post_status,
                'edit_link' => get_edit_post_link($post->ID, ''),
                'has_revisions' => wp_get_post_revisions($post->ID) ? true : false
            );
        }

        return rest_ensure_response(array(
            'data' => $data,
            'total' => $query->found_posts,
            'pages' => $query->max_num_pages,
            'current_page' => $args['paged']
        ));
    }

    /**
     * Get page detail with SEO analysis data
     */
    public function get_page_seo_analysis($request)
    {
        $post_id = $request->get_param('id');

        // Load helper class
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/api/class-page-detail-helpers.php';

        // Get SEO analysis data
        $data = Digispot_Page_Detail_Helpers::get_page_seo_analysis($post_id);

        if (!$data) {
            return new WP_Error(
                'page_not_found',
                __( 'Page not found or not accessible', 'digispot-ai' ),
                array('status' => 404)
            );
        }

        return rest_ensure_response($data);
    }

    /**
     * Get posts for the REST API
     */
    public function get_posts()
    {
        // Get all public post types
        $post_types = get_post_types(array('public' => true), 'names');

        $args = array(
            'post_type' => $post_types,
            'post_status' => array('publish', 'draft', 'private'),
            'posts_per_page' => 50,
            'paged' => isset($_GET['page']) ? intval($_GET['page']) : 1,
            'orderby' => 'modified',
            'order' => 'DESC',
            'suppress_filters' => false,
        );

        $query = new WP_Query($args);
        $data = array();

        foreach ($query->posts as $post) {
            // Skip revisions
            if (wp_is_post_revision($post->ID)) {
                continue;
            }

            // Get post type label
            $post_type_obj = get_post_type_object($post->post_type);
            $type_label = $post_type_obj ? $post_type_obj->labels->singular_name : $post->post_type;

            $data[] = array(
                'id' => $post->ID,
                'type' => $post->post_type,
                'type_label' => $type_label,
                'title' => $post->post_title,
                'url' => get_permalink($post->ID),
                'modified' => $post->post_modified,
                'status' => $post->post_status,
                'edit_link' => get_edit_post_link($post->ID, ''),
                'has_revisions' => wp_get_post_revisions($post->ID) ? true : false
            );
        }

        return rest_ensure_response(array(
            'data' => $data,
            'total' => $query->found_posts,
            'pages' => $query->max_num_pages,
            'current_page' => $args['paged']
        ));
    }

    /**
     * Get content meta
     */
    public function get_content_meta($request)
    {
        $post_id = $request['id'];

        // Security: Verify user can edit this specific post
        if (!Digispot_Role_Manager::can_edit_post_seo((int) $post_id)) {
            return new WP_Error('forbidden', __( 'You do not have permission to edit this post', 'digispot-ai' ), array('status' => 403));
        }

        // Read the page schema from the page-schemas table (the live store), falling
        // back to legacy _digispot_schema_markup meta so pages authored before the
        // hierarchical system still populate the editor.
        $page_config   = Digispot_Page_Schema_Manager::get_page_schema_with_fallback($post_id);
        $page_schema   = '';
        $auto_generate = false;

        if ($page_config) {
            $auto_generate = !empty($page_config['auto_generate']);

            if (!empty($page_config['schema_json'])) {
                $page_schema = wp_json_encode($page_config['schema_json'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            }
        } else {
            $page_schema = get_post_meta($post_id, '_digispot_schema_markup', true);
        }

        // Get enhanced site-level schema from digispot_site_settings table
        $site_schema_raw = $this->get_site_schema();
        $enhanced_schema = $this->enhance_site_schema($site_schema_raw);
        $site_schema = $enhanced_schema ? wp_json_encode($enhanced_schema) : '';

        // Create merged schema structure
        $merged_schema = array(
            'site_level_schema' => $site_schema,
            'page_level_schema' => $page_schema,
            'auto_generate'     => $auto_generate
        );

        // Calculate fallbacks
        $fallback_canonical = get_permalink($post_id);
        $fallback_desc = '';
        if (has_excerpt($post_id)) {
            $fallback_desc = get_the_excerpt($post_id);
        } else {
            $post = get_post($post_id);
            if ($post && !empty($post->post_content)) {
                $fallback_desc = wp_trim_words($post->post_content, 30, '...');
            }
        }

        // Schema mode. The page-schemas table is what Digispot_Schema_Renderer reads,
        // so it is authoritative - letting _digispot_schema_mode post meta override it
        // would show the editor a mode different from what actually renders. The meta
        // is consulted only when the table has no row for this post.
        $schema_mode = 'site_and_page';
        if ($page_config && !empty($page_config['schema_mode'])) {
            $schema_mode = $page_config['schema_mode'];
        } else {
            $meta_mode = get_post_meta($post_id, '_digispot_schema_mode', true);
            if (in_array($meta_mode, Digispot_Page_Schema_Manager::VALID_MODES, true)) {
                $schema_mode = $meta_mode;
            }
        }

        $declared_fields = get_post_meta($post_id, '_digispot_schema_fields', true);
        $declared_fields = is_array($declared_fields) ? $declared_fields : array();
        $declared_schema_type = !empty($declared_fields['type']) ? $declared_fields['type'] : '';

        // The editor reads the mode from schema.schema_mode; the top-level
        // schema_mode below is kept for callers using that shape.
        $merged_schema['schema_mode'] = $schema_mode;

        return rest_ensure_response(array(
            'title' => get_post_meta($post_id, '_digispot_meta_title', true),
            'description' => get_post_meta($post_id, '_digispot_meta_description', true),
            'canonical' => get_post_meta($post_id, '_digispot_canonical_url', true),
            'fallback_canonical' => $fallback_canonical,
            'fallback_description' => $fallback_desc,
            'meta_robots' => get_post_meta($post_id, '_digispot_meta_robots', true),
            'focus_keyword' => get_post_meta($post_id, '_digispot_focus_keyword', true),
            'schema_mode' => $schema_mode,
            // The page's own declared type, so the editor's type dropdown can
            // reload the saved selection instead of always showing "Automatic".
            // Empty means no page override: a site template rule or the
            // post-type default decides.
            'schema_type' => $declared_schema_type,
            // Schema builder values the editor typed (auto values are resolved per type by /page-schema/{id}/resolve-type).
            'schema_fields' => (object) array_diff_key($declared_fields, array('type' => true)),
            'schema' => $merged_schema,
            // Branch location this page represents (0 = site default) and the choices.
            'local_location' => (int) get_post_meta($post_id, '_digispot_local_location', true),
            'locations' => $this->editor_locations(),
            'social_cards_image' => $this->get_social_cards_image($post_id),
            'og_title' => get_post_meta($post_id, '_digispot_og_title', true),
            'og_description' => get_post_meta($post_id, '_digispot_og_description', true),
            'og_image' => get_post_meta($post_id, '_digispot_og_image', true),
            'twitter_title' => get_post_meta($post_id, '_digispot_twitter_title', true),
            'twitter_description' => get_post_meta($post_id, '_digispot_twitter_description', true),
            'twitter_image' => get_post_meta($post_id, '_digispot_twitter_image', true)
        ));
    }

    /**
     * Location choices for the editor's Location field: the site's own entity
     * first (value 0), then every other Local SEO location.
     *
     * @return array<int, array{id:int, name:string, site:bool}>
     */
    private function editor_locations()
    {
        $loc = digispot_local_locations();
        if (empty($loc['list'])) {
            return array();
        }
        $site_name = $loc['site'] && isset($loc['list'][$loc['site']]) ? $loc['list'][$loc['site']] : get_bloginfo('name');
        $out = array(array('id' => 0, 'name' => $site_name, 'site' => true));
        foreach ($loc['list'] as $id => $name) {
            if ($id !== $loc['site']) {
                $out[] = array('id' => $id, 'name' => $name, 'site' => false);
            }
        }
        return $out;
    }

    /**
     * Update content and meta via REST API
     */
    public function update_content($request)
    {
        $params = $request->get_params();

        if (!isset($params['id']) || !isset($params['changes'])) {
            return new WP_Error('missing_params', __( 'Required parameters are missing', 'digispot-ai' ), array('status' => 400));
        }

        $post_id = intval($params['id']);
        $changes = $params['changes'];

        // Verify post exists and user can edit it
        $post = get_post($post_id);
        if (!$post || !Digispot_Role_Manager::can_edit_post_seo($post_id)) {
            return new WP_Error('permission_denied', __( 'You do not have permission to edit this post', 'digispot-ai' ), array('status' => 403));
        }

        // Prefer the real post type when the client omits or sends a stale type
        // (common for products, custom post types, and Elementor pages).
        if (empty($params['type']) || !is_string($params['type'])) {
            $params['type'] = $post->post_type;
        }

        // Update post fields if provided
        $post_data = array('ID' => $post_id);

        if (isset($changes['title'])) {
            $post_data['post_title'] = wp_slash(sanitize_text_field($changes['title']));
        }

        if (isset($changes['content'])) {
            $post_data['post_content'] = wp_slash(wp_kses_post($changes['content']));
        }

        if (isset($changes['slug'])) {
            $post_data['post_name'] = sanitize_title($changes['slug']);
        }

        if (count($post_data) > 1) { // More than just ID
            // Create a revision before updating
            wp_save_post_revision($post_id);

            $result = wp_update_post($post_data, true);

            if (is_wp_error($result)) {
                return new WP_Error('update_failed', $result->get_error_message(), array('status' => 400));
            }
        }

        // Update the rendered H1 (Elementor heading widget when present,
        // otherwise post_title). Skip if a title change already covered it.
        $h1_result = null;
        if (isset($changes['h1']) && !isset($changes['title'])) {
            require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fix-executor.php';
            $h1_result = Digispot_Fix_Executor::set_post_h1($post_id, $changes['h1']);
            if ($h1_result['status'] === 'unsupported') {
                // Read-only builder (Divi/Bricks/WPBakery, or Elementor/Beaver
                // Builder inactive) — the message is already user-readable.
                return new WP_Error('h1_update_unsupported', $h1_result['message'], array('status' => 422));
            }
            if ($h1_result['status'] !== 'applied') {
                return new WP_Error('h1_update_failed', $h1_result['message'], array('status' => 400));
            }
        }

        // Update meta fields if provided
        if (isset($changes['meta'])) {
            if (isset($changes['meta']['title'])) {
                $title = $this->sanitize_meta_title($changes['meta']['title']);
                update_post_meta($post_id, '_digispot_meta_title', wp_slash($title));
            }

            if (isset($changes['meta']['description'])) {
                $description = $this->sanitize_meta_description($changes['meta']['description']);
                update_post_meta($post_id, '_digispot_meta_description', wp_slash($description));
            }

            if (isset($changes['meta']['canonical'])) {
                $canonical = esc_url_raw($changes['meta']['canonical']);
                // Refuse storing local/dev canonicals on a live site (DB clone / migration).
                if (
                    $canonical
                    && function_exists('digispot_ai_url_is_local')
                    && digispot_ai_url_is_local($canonical)
                    && function_exists('digispot_ai_is_local_site')
                    && !digispot_ai_is_local_site()
                ) {
                    $canonical = '';
                }
                if ('' === $canonical) {
                    delete_post_meta($post_id, '_digispot_canonical_url');
                } else {
                    update_post_meta($post_id, '_digispot_canonical_url', wp_slash($canonical));
                }
            }

            if (isset($changes['meta']['meta_robots'])) {
                $meta_robots = sanitize_text_field($changes['meta']['meta_robots']);
                update_post_meta($post_id, '_digispot_meta_robots', wp_slash($meta_robots));
            }

            if (isset($changes['meta']['focus_keyword'])) {
                $focus_keyword = sanitize_text_field($changes['meta']['focus_keyword']);
                update_post_meta($post_id, '_digispot_focus_keyword', wp_slash($focus_keyword));
            }

            // Secondary (additional) focus keywords. Accepts an array or a
            // comma-separated string; stored as a clean JSON array.
            if (isset($changes['meta']['secondary_keywords'])) {
                $raw = $changes['meta']['secondary_keywords'];
                if (is_string($raw)) {
                    $raw = preg_split('/\s*,\s*/', $raw);
                }
                $clean = array();
                foreach ((array) $raw as $kw) {
                    $kw = sanitize_text_field((string) $kw);
                    if ('' !== $kw) {
                        $clean[strtolower($kw)] = $kw; // de-dupe
                    }
                }
                update_post_meta($post_id, '_digispot_secondary_keywords', wp_slash(wp_json_encode(array_values($clean))));
            }

            // OG Tags
            if (isset($changes['meta']['og_title'])) {
                $og_title = $this->sanitize_meta_title($changes['meta']['og_title']);
                update_post_meta($post_id, '_digispot_og_title', wp_slash($og_title));
            }

            if (isset($changes['meta']['og_description'])) {
                $og_description = $this->sanitize_meta_description($changes['meta']['og_description']);
                update_post_meta($post_id, '_digispot_og_description', wp_slash($og_description));
            }

            if (isset($changes['meta']['og_image'])) {
                $og_image = esc_url_raw($changes['meta']['og_image']);
                update_post_meta($post_id, '_digispot_og_image', wp_slash($og_image));
            }

            // Twitter Cards
            if (isset($changes['meta']['twitter_title'])) {
                $twitter_title = $this->sanitize_meta_title($changes['meta']['twitter_title']);
                update_post_meta($post_id, '_digispot_twitter_title', wp_slash($twitter_title));
            }

            if (isset($changes['meta']['twitter_description'])) {
                $twitter_description = $this->sanitize_meta_description($changes['meta']['twitter_description']);
                update_post_meta($post_id, '_digispot_twitter_description', wp_slash($twitter_description));
            }

            if (isset($changes['meta']['twitter_image'])) {
                $twitter_image = esc_url_raw($changes['meta']['twitter_image']);
                update_post_meta($post_id, '_digispot_twitter_image', wp_slash($twitter_image));
            }

            if (isset($changes['meta']['local_location'])) {
                digispot_set_page_location($post_id, absint($changes['meta']['local_location']));
            }

            // Handle schema markup (now with site-level and page-level)
            if (isset($changes['meta']['schema']) && is_array($changes['meta']['schema'])) {
                $site_schema = '';
                $page_schema = '';

                // Extract site and page level schemas
                if (isset($changes['meta']['schema']['site_level_schema'])) {
                    $site_schema = $this->sanitize_schema_markup($changes['meta']['schema']['site_level_schema']);
                }

                if (isset($changes['meta']['schema']['page_level_schema'])) {
                    $page_schema = $this->sanitize_schema_markup($changes['meta']['schema']['page_level_schema']);
                }

                // Validation: Check if both schemas are identical and non-empty
                if (!empty($site_schema) && !empty($page_schema) && $site_schema === $page_schema) {
                    return new WP_Error('duplicate_schema', __( 'Site-level and page-level schemas cannot be identical. Please make them different or leave one empty.', 'digispot-ai' ), array('status' => 400));
                }

                // Update site-level schema (requires manage_options capability for site-wide changes)
                // Non-admins may send back the unchanged site schema the editor
                // loaded; skip it rather than failing their whole save.
                if (isset($changes['meta']['schema']['site_level_schema'])
                    && !current_user_can('manage_options')
                    && $this->is_current_site_schema($changes['meta']['schema']['site_level_schema'])) {
                    unset($changes['meta']['schema']['site_level_schema']);
                }
                if (isset($changes['meta']['schema']['site_level_schema'])) {
                    if (!current_user_can('manage_options')) {
                        return new WP_Error('insufficient_permissions', __( 'You do not have permission to update site-level schema markup.', 'digispot-ai' ), array('status' => 403));
                    }
                    $this->update_site_schema($site_schema);
                }

                // Update page-level schema and mode in a single write. The
                // page-schemas table is what Digispot_Schema_Renderer reads, so it is
                // the write target; the legacy meta is mirrored for readers that still
                // consume it directly. The mode is accepted at either
                // meta.schema_mode or meta.schema.schema_mode - both shapes are in use.
                $has_page_schema = isset($changes['meta']['schema']['page_level_schema']);
                $has_mode        = isset($changes['meta']['schema']['schema_mode'])
                    || isset($changes['meta']['schema_mode']);

                if ($has_page_schema || $has_mode) {
                    $existing = Digispot_Page_Schema_Manager::get_page_schema_with_fallback($post_id);

                    $schema_mode = null;
                    if (isset($changes['meta']['schema']['schema_mode'])) {
                        $schema_mode = sanitize_text_field($changes['meta']['schema']['schema_mode']);
                    } elseif (isset($changes['meta']['schema_mode'])) {
                        $schema_mode = sanitize_text_field($changes['meta']['schema_mode']);
                    }

                    // Reject anything outside the whitelist rather than persisting it:
                    // fall back to the page's current mode, then the additive default.
                    if (!in_array($schema_mode, Digispot_Page_Schema_Manager::VALID_MODES, true)) {
                        $schema_mode = ($existing && !empty($existing['schema_mode']))
                            ? $existing['schema_mode']
                            : 'site_and_page';
                    }

                    $auto_generate = isset($changes['meta']['schema']['auto_generate'])
                        ? (bool) $changes['meta']['schema']['auto_generate']
                        : ($existing ? !empty($existing['auto_generate']) : false);

                    // Preserve stored JSON when the request only changes the mode.
                    if ($has_page_schema) {
                        $decoded = $page_schema !== '' ? json_decode($page_schema, true) : null;
                        if (json_last_error() !== JSON_ERROR_NONE) {
                            $decoded = null;
                        }
                    } else {
                        $decoded = ($existing && !empty($existing['schema_json'])) ? $existing['schema_json'] : null;
                    }

                    Digispot_Page_Schema_Manager::save_page_schema($post_id, array(
                        'schema_mode'   => $schema_mode,
                        'schema_type'   => (is_array($decoded) && isset($decoded['@type'])) ? $decoded['@type'] : null,
                        'schema_json'   => $decoded,
                        'auto_generate' => $auto_generate
                    ));

                    // Mirror the resolved mode into post meta so readers of that key
                    // stay consistent with the authoritative table.
                    update_post_meta($post_id, '_digispot_schema_mode', $schema_mode);

                    // Persist the editor's chosen schema type. This is the key that
                    // makes a page authoritative over site-wide template rules, so
                    // without it a Gutenberg selection would be cosmetic. Matches the
                    // Classic metabox: a known type is stored, '' clears the override
                    // while keeping any filled field values, and anything else is
                    // ignored rather than persisted.
                    if (isset($changes['meta']['schema_type'])) {
                        require_once plugin_dir_path(__FILE__) . 'page-schema/class-schema-types.php';
                        $requested_type = sanitize_text_field($changes['meta']['schema_type']);
                        $known_types    = Digispot_Schema_Types::assignable();

                        $stored_fields = get_post_meta($post_id, '_digispot_schema_fields', true);
                        $stored_fields = is_array($stored_fields) ? $stored_fields : array();

                        if ($requested_type && in_array($requested_type, $known_types, true)) {
                            $stored_fields['type'] = $requested_type;
                            update_post_meta($post_id, '_digispot_schema_fields', $stored_fields);
                        } elseif ('' === $requested_type && isset($stored_fields['type'])) {
                            unset($stored_fields['type']);
                            update_post_meta($post_id, '_digispot_schema_fields', $stored_fields);
                        }
                    }

                    if ($has_page_schema) {
                        update_post_meta($post_id, '_digispot_schema_markup', $page_schema);
                    }
                }

                // Schema builder field values for the page's type. Only what the
                // editor typed is stored; auto-mapped values are built at render.
                if (isset($changes['meta']['schema_fields']) && is_array($changes['meta']['schema_fields'])) {
                    $stored_fields = get_post_meta($post_id, '_digispot_schema_fields', true);
                    $stored_fields = is_array($stored_fields) ? $stored_fields : array();
                    $post_obj      = get_post($post_id);
                    $fields_type   = !empty($stored_fields['type']) ? $stored_fields['type'] : ($post_obj ? Digispot_Page_Schema_Manager::resolve($post_obj)['type'] : '');
                    if (Digispot_Schema_Types::is_known($fields_type)) {
                        // Values of other types are kept (switching type and back
                        // loses nothing); this type's cleared fields are removed.
                        foreach (Digispot_Schema_Types::fields_for($fields_type) as $field_def) {
                            unset($stored_fields[$field_def['key']]);
                        }
                        $stored_fields = array_merge($stored_fields, Digispot_Schema_Types::filter_fields($fields_type, $changes['meta']['schema_fields']));
                        update_post_meta($post_id, '_digispot_schema_fields', $stored_fields);
                    }
                }
            }

            if (isset($changes['meta']['social_cards_image'])) {
                $social_image_data = $changes['meta']['social_cards_image'];

                // Validate the social cards image data
                if (is_array($social_image_data) && !empty($social_image_data['url'])) {
                    $sanitized_data = array(
                        'url' => esc_url_raw($social_image_data['url']),
                        'alt' => isset($social_image_data['alt']) ? sanitize_text_field($social_image_data['alt']) : '',
                        'width' => isset($social_image_data['width']) ? intval($social_image_data['width']) : 0,
                        'height' => isset($social_image_data['height']) ? intval($social_image_data['height']) : 0
                    );
                    update_post_meta($post_id, '_digispot_social_cards_image', $sanitized_data);
                } else {
                    delete_post_meta($post_id, '_digispot_social_cards_image');
                }
            }
        }

        // Which live values this request changed (checked on the live page below).
        $verify_fields = array();
        $verify_overrides = array();
        if (isset($changes['meta']) && is_array($changes['meta'])) {
            $live_map = array('title' => 'title', 'description' => 'description', 'canonical' => 'canonical', 'meta_robots' => 'robots');
            foreach ($live_map as $change_key => $field) {
                if (isset($changes['meta'][$change_key])) {
                    $verify_fields[] = $field;
                }
            }
        }
        if (is_array($h1_result) && 'applied' === $h1_result['status'] && is_string($h1_result['after'])) {
            $verify_fields[] = 'h1';
            $verify_overrides['h1'] = $h1_result['after'];
        }

        // Clear page caches → check the live page → re-analyse.
        $verification = $this->finish_page_write($post_id, $verify_fields, $verify_overrides);

        // Return success response with updated data
        return rest_ensure_response(array(
            'success' => true,
            'data' => array(
                'id' => $post_id,
                'title' => get_the_title($post_id),
                'url' => get_permalink($post_id),
                'modified' => get_post_modified_time('c', true, $post_id),
                'h1' => $h1_result,
                'verification' => $verification,
                'meta' => array(
                    'title' => get_post_meta($post_id, '_digispot_meta_title', true),
                    'description' => get_post_meta($post_id, '_digispot_meta_description', true),
                    'canonical' => get_post_meta($post_id, '_digispot_canonical_url', true),
                    'meta_robots' => get_post_meta($post_id, '_digispot_meta_robots', true),
                    'focus_keyword' => get_post_meta($post_id, '_digispot_focus_keyword', true),
                    'schema' => array(
                        'site_level_schema' => ($enhanced = $this->enhance_site_schema($this->get_site_schema())) ? wp_json_encode($enhanced) : '',
                        'page_level_schema' => get_post_meta($post_id, '_digispot_schema_markup', true)
                    ),
                    'social_cards_image' => $this->get_social_cards_image($post_id),
                    'og_title' => get_post_meta($post_id, '_digispot_og_title', true),
                    'og_description' => get_post_meta($post_id, '_digispot_og_description', true),
                    'og_image' => get_post_meta($post_id, '_digispot_og_image', true),
                    'twitter_title' => get_post_meta($post_id, '_digispot_twitter_title', true),
                    'twitter_description' => get_post_meta($post_id, '_digispot_twitter_description', true),
                    'twitter_image' => get_post_meta($post_id, '_digispot_twitter_image', true)
                )
            )
        ));
    }

    /**
     * After a page write: clear its page cache, check the live page, then
     * re-analyse (the check seeds the rendered-HTML cache, so the analysis needs
     * no second fetch). Never fails the write.
     *
     * @param int      $post_id   Post that changed.
     * @param string[] $fields    Live fields written (title/description/canonical/robots/h1).
     * @param array    $overrides Explicit expected values (e.g. the H1 text).
     * @return array Verification result (see Digispot_Live_Verifier::verify()).
     */
    private function finish_page_write($post_id, array $fields, array $overrides = array())
    {
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-live-verifier.php';

        $vendors = array();
        try {
            $purge = Digispot_Cache_Purger::purge_post((int) $post_id);
            $vendors = $purge['vendors'];
        } catch (\Throwable $e) {
            clean_post_cache($post_id);
            delete_transient('digispot_rendered_' . $post_id);
        }

        $expected = Digispot_Live_Verifier::expected_from_meta((int) $post_id, $fields, $overrides);
        $verification = Digispot_Live_Verifier::verify((int) $post_id, $expected, $vendors);

        // Auto re-analyze page so issues & scores immediately reflect the fix in Dashboard & AI Fixes
        if (file_exists(DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-analyzer.php')) {
            require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-analyzer.php';
            if (class_exists('Digispot_SEO_Analyzer')) {
                try {
                    $analyzer = new Digispot_SEO_Analyzer();
                    $analyzer->analyze_post($post_id);
                } catch (\Throwable $e) {
                    Digispot_Logger::debug( 'Digispot AI: Auto-reanalysis after update_content: ' . $e->getMessage() );
                }
            }
        }

        return $verification;
    }

    /**
     * Validate and execute a FixPlan via REST.
     *
     * Body: a signed FixPlan payload (see Digispot_FixPlan_Validator).
     * Optional top-level "dry_run": true reports the changes without writing.
     */
    public function apply_fix_plan($request)
    {
        $payload = $request->get_json_params();

        if (!is_array($payload)) {
            return new WP_Error('invalid_data', __( 'Request body must be a JSON FixPlan', 'digispot-ai' ), array('status' => 400));
        }

        $dry_run = !empty($payload['dry_run']);
        unset($payload['dry_run']); // Not part of the signed payload.

        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fix-executor.php';

        $plan = Digispot_FixPlan::from_array($payload);
        if (is_wp_error($plan)) {
            $plan->add_data(array('status' => 422));
            return $plan;
        }

        $executor = new Digispot_Fix_Executor();
        $outcome = $executor->execute_plan($plan, $dry_run);

        $failed = count(array_filter($outcome['results'], function ($r) {
            return !in_array($r['status'], array('applied', 'unsupported', 'skipped'), true);
        }));

        return rest_ensure_response(array(
            'success' => $failed === 0,
            'fix_plan_id' => $outcome['fix_plan_id'],
            'dry_run' => $outcome['dry_run'],
            'results' => $outcome['results'],
        ));
    }

    /**
     * Trust & Fix All: accept simple {post_id, field, value} entries, mint a
     * locally-signed FixPlan from them, and execute it through the SAME
     * validate + execute pipeline as /fix/apply — the signature, operation
     * whitelist, risk floors, and _digispot_ meta-key restriction all still
     * apply. Body: { "fixes": [{post_id, field, value}], "dry_run"?: bool }.
     */
    public function bulk_apply_fixes($request)
    {
        $payload = $request->get_json_params();
        if (!is_array($payload) || empty($payload['fixes']) || !is_array($payload['fixes'])) {
            return new WP_Error('invalid_data', __( 'Body must include a fixes array', 'digispot-ai' ), array('status' => 400));
        }

        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fix-executor.php';
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fixplan-builder.php';

        $entries = array();
        $skipped = array();
        foreach ($payload['fixes'] as $i => $item) {
            $post_id = isset($item['post_id']) ? (int) $item['post_id'] : 0;
            $field   = isset($item['field']) ? sanitize_key($item['field']) : '';
            $value   = isset($item['value']) ? (string) $item['value'] : '';

            if (!$post_id || '' === $field || '' === trim($value)) {
                $skipped[] = array('index' => $i, 'reason' => 'missing post_id/field/value');
                continue;
            }
            if (!Digispot_Role_Manager::can_edit_post_seo($post_id)) {
                $skipped[] = array('index' => $i, 'reason' => 'not permitted for post ' . $post_id);
                continue;
            }

            $fix = Digispot_FixPlan_Builder::fix_for_field($post_id, $field, $value);
            if (null === $fix) {
                $skipped[] = array('index' => $i, 'reason' => 'unsupported field: ' . $field);
                continue;
            }
            $entries[] = $fix;
        }

        if (empty($entries)) {
            return new WP_Error('no_valid_fixes', __( 'No applicable fixes in request', 'digispot-ai' ), array('status' => 422));
        }

        $signed = Digispot_FixPlan_Builder::build_and_sign($entries);

        $plan = Digispot_FixPlan::from_array($signed);
        if (is_wp_error($plan)) {
            $plan->add_data(array('status' => 422));
            return $plan;
        }

        $executor = new Digispot_Fix_Executor();
        $outcome  = $executor->execute_plan($plan, !empty($payload['dry_run']));

        $failed = count(array_filter($outcome['results'], function ($r) {
            return !in_array($r['status'], array('applied', 'unsupported', 'skipped'), true);
        }));

        return rest_ensure_response(array(
            'success' => $failed === 0,
            'fix_plan_id' => $outcome['fix_plan_id'],
            'dry_run' => $outcome['dry_run'],
            'results' => $outcome['results'],
            'skipped' => $skipped,
        ));
    }

    /**
     * List images missing alt text across the site.
     *
     * Reads the stored `images` checker findings, flattens their per-image
     * data, and returns images that have no alt in the rendered tag and none in
     * the media library. Deduplicated by attachment_id (alt is attachment-level,
     * so the same image embedded on several pages is fixed once). Images without
     * an attachment_id (external/builder images we can't resolve) are skipped
     * because there is nothing to write alt to.
     *
     * @return WP_REST_Response { items: [ { attachment_id, filename, page_id,
     *   page_title, focus_keyword, current_alt } ], total }
     */
    public function get_images_without_alt($request)
    {
        global $wpdb;

        $table_issues = $wpdb->prefix . 'digispot_seo_issues';

        $items = array();
        $seen = array(); // attachment_id => true (dedupe)
        // A hand-written alt="" marks a decorative image unless the owner turned that off
        // (Titles & meta → Images); a WordPress- or builder-generated alt="" is listed like a missing alt.
        $keep_decorative = Digispot_Image_SEO::respects_decorative();

        // Issue rows carry the page's image list (LONGTEXT), so read them in
        // pages of 200 by id instead of all at once, and load each page's
        // post meta in one query (focus keyword) instead of one per row.
        $after = 0;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT i.id, i.post_id, i.data, p.post_title
                FROM {$table_issues} i
                JOIN {$wpdb->posts} p ON i.post_id = p.ID
                WHERE i.checker_id = 'images'
                  AND i.status = 'active'
                  AND p.post_status = 'publish'
                  AND i.id > %d
                ORDER BY i.id ASC
                LIMIT 200",
                $after
            ));
            if (!$rows) {
                break;
            }
            $after = (int) end($rows)->id;
            update_meta_cache('post', array_unique(array_map('intval', wp_list_pluck($rows, 'post_id'))));

            foreach ($rows as $row) {
                $data = maybe_unserialize($row->data);
                $images = is_array($data) && isset($data['images']) ? $data['images'] : array();
                $row->data = null; // Free the page's image list before the next row.

                $focus_keyword = get_post_meta($row->post_id, '_digispot_focus_keyword', true);

                foreach ($images as $img) {
                    $attachment_id = isset($img['attachment_id']) ? (int) $img['attachment_id'] : 0;
                    $html_alt = isset($img['alt']) ? trim((string) $img['alt']) : '';
                    $library_alt = isset($img['wp_alt']) ? trim((string) $img['wp_alt']) : '';

                    // Already covered, decorative, or no attachment to write alt to.
                    $decorative = $keep_decorative && Digispot_Image_SEO::is_decorative_image((array) $img, (int) $row->post_id);
                    if ('' !== $html_alt || '' !== $library_alt || $decorative || $attachment_id <= 0) {
                        continue;
                    }
                    if (isset($seen[$attachment_id])) {
                        continue;
                    }
                    $seen[$attachment_id] = true;

                    $items[] = array(
                        'attachment_id' => $attachment_id,
                        'filename' => isset($img['filename']) ? $img['filename'] : basename((string) ($img['src'] ?? '')),
                        'src' => isset($img['src']) ? $img['src'] : '',
                        'page_id' => (int) $row->post_id,
                        'page_title' => $row->post_title,
                        'focus_keyword' => $focus_keyword ?: '',
                        'current_alt' => '',
                    );
                }
            }
        } while (count($rows) === 200);

        return rest_ensure_response(array(
            'items' => $items,
            'total' => count($items),
        ));
    }

    /**
     * Batch-set alt text on media-library attachments.
     *
     * Body: { updates: [ { attachment_id: int, alt: string }, ... ],
     *         post_ids?: int[] }  // re-queue these posts' audits afterwards
     *
     * Used by the image bulk-fix UI. Alt text lives on the attachment
     * (_wp_attachment_image_alt), so each image is written once regardless of
     * how many pages embed it.
     */
    public function set_image_alt_batch($request)
    {
        $body = $request->get_json_params();

        if (!is_array($body) || empty($body['updates']) || !is_array($body['updates'])) {
            return new WP_Error('invalid_data', __( 'Body must include a non-empty updates[] array', 'digispot-ai' ), array('status' => 400));
        }

        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fix-executor.php';

        $results = array();
        $failed = 0;
        foreach ($body['updates'] as $update) {
            $attachment_id = isset($update['attachment_id']) ? (int) $update['attachment_id'] : 0;
            $alt = isset($update['alt']) ? (string) $update['alt'] : '';
            // The route only checks edit_posts; each image must be one this user can edit.
            if ($attachment_id > 0 && get_post($attachment_id) && !current_user_can('edit_post', $attachment_id)) {
                $failed++;
                $results[] = array(
                    'status'        => 'failed',
                    /* translators: %d: media library attachment ID */
                    'message'       => sprintf(__('You cannot edit attachment %d.', 'digispot-ai'), $attachment_id),
                    'attachment_id' => $attachment_id,
                    'before'        => null,
                    'after'         => null,
                );
                continue;
            }
            $result = Digispot_Fix_Executor::set_image_alt($attachment_id, $alt);
            if ('applied' !== $result['status']) {
                $failed++;
            }
            $results[] = $result;
        }

        // Re-queue affected posts so their audit reflects the new alt text.
        if (!empty($body['post_ids']) && is_array($body['post_ids'])) {
            require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-analyzer.php';
            require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-async-handler.php';
            $handler = new Digispot_SEO_Async_Handler();
            foreach (array_unique(array_map('intval', $body['post_ids'])) as $post_id) {
                $post = get_post($post_id);
                if ($post) {
                    $handler->on_post_save($post_id, $post, true);
                }
            }
        }

        return rest_ensure_response(array(
            'success' => $failed === 0,
            'updated' => count($results) - $failed,
            'failed' => $failed,
            'results' => $results,
        ));
    }

    /**
     * Get plugin settings
     */
    public function get_settings()
    {
        $api_key = get_option('digispot_ai_api_key', '');
        $psi_api_key = get_option('digispot_psi_api_key', '');

        $sitemap_configuration = array(
            'links_per_sitemap' => intval(get_option('digispot_links_per_sitemap', 1000)),
            'include_images' => filter_var(get_option('digispot_include_images', false), FILTER_VALIDATE_BOOLEAN),
            'include_featured_images' => filter_var(get_option('digispot_include_featured_images', false), FILTER_VALIDATE_BOOLEAN),
            'exclude_posts' => json_decode(get_option('digispot_exclude_posts', '[]'), true),
            'include_posts' => filter_var(get_option('digispot_include_posts', 1), FILTER_VALIDATE_BOOLEAN),
            'include_pages' => filter_var(get_option('digispot_include_pages', true), FILTER_VALIDATE_BOOLEAN),
            'include_products' => $this->is_woocommerce_active() ? filter_var(get_option('digispot_include_products', true), FILTER_VALIDATE_BOOLEAN) : false,
            'include_local_sitemap' => filter_var(get_option('digispot_include_local_sitemap', true), FILTER_VALIDATE_BOOLEAN),
            'include_news_sitemap' => filter_var(get_option('digispot_include_news_sitemap', false), FILTER_VALIDATE_BOOLEAN),
            'include_video_sitemap' => filter_var(get_option('digispot_include_video_sitemap', false), FILTER_VALIDATE_BOOLEAN),
            'news_publication_name' => get_option('digispot_news_publication_name', ''),
            // Taxonomy settings
            'include_categories' => filter_var(get_option('digispot_include_categories', true), FILTER_VALIDATE_BOOLEAN),
            'include_tags' => filter_var(get_option('digispot_include_tags', true), FILTER_VALIDATE_BOOLEAN),
            'include_product_categories' => $this->is_woocommerce_active() ? filter_var(get_option('digispot_include_product_categories', true), FILTER_VALIDATE_BOOLEAN) : false,
            'include_product_tags' => $this->is_woocommerce_active() ? filter_var(get_option('digispot_include_product_tags', true), FILTER_VALIDATE_BOOLEAN) : false,
        );

        // Google OAuth client id: a PUBLIC identifier (embedded in the consent
        // URL), so it is returned unmasked. The client secret never lives in
        // WordPress — the OAuth proxy holds it. Falls back to Digispot's shared
        // multi-tenant Client ID when the site has not set its own.
        $google_client_id = function_exists('digispot_ai_get_google_client_id')
            ? digispot_ai_get_google_client_id()
            : (defined('DIGISPOT_GOOGLE_CLIENT_ID')
                ? DIGISPOT_GOOGLE_CLIENT_ID
                : get_option('digispot_google_client_id', defined('DIGISPOT_GOOGLE_CLIENT_ID_DEFAULT') ? DIGISPOT_GOOGLE_CLIENT_ID_DEFAULT : ''));

        // SECURITY: never return raw API keys in a REST response. Return a
        // masked preview (last 4 chars) + a configured flag. A leaked HAR/network
        // log or admin-area XSS previously exfiltrated the live keys via one GET.
        return rest_ensure_response(array(
            'api_key' => $this->mask_secret($api_key),
            'api_key_configured' => '' !== $api_key,
            'psi_api_key' => $this->mask_secret($psi_api_key),
            'psi_api_key_configured' => '' !== $psi_api_key,
            // PageSpeed also works without a key when a Digispot account is connected.
            'pagespeed_available'    => function_exists( 'digispot_pagespeed_available' ) ? digispot_pagespeed_available() : ( '' !== $psi_api_key ),
            'pagespeed_source'       => function_exists( 'digispot_pagespeed_source' ) ? digispot_pagespeed_source() : ( '' !== $psi_api_key ? 'google_key' : '' ),
            'google_client_id' => $google_client_id,
            'google_client_id_configured' => '' !== $google_client_id,
            'google_client_id_from_constant' => defined('DIGISPOT_GOOGLE_CLIENT_ID'),
            'google_site_verification' => get_option('digispot_google_site_verification', ''),
            'sitemap_configuration' => $sitemap_configuration
        ));
    }

    /**
     * Mask a secret for safe display: bullets + last 4 chars, '' when unset.
     */
    private function mask_secret($secret)
    {
        $secret = (string) $secret;
        if ('' === $secret) {
            return '';
        }
        $last4 = strlen($secret) > 4 ? substr($secret, -4) : '';
        return str_repeat('•', 8) . $last4;
    }

    /**
     * Whether a submitted value is a masked placeholder (contains the bullet
     * char we emit in mask_secret), i.e. an unchanged key echoed back.
     */
    private function is_masked_secret($value)
    {
        return is_string($value) && false !== strpos($value, '•');
    }

    /**
     * Update plugin settings
     */
    public function update_settings($request)
    {
        $params = $request->get_params();
        $sitemap_settings_changed = false;
        $changed_settings = array();

        // Site SEO settings (sitemap, verification) are open to "Change
        // Digispot settings"; API keys and the Google client ID stay with
        // administrators.
        if (!current_user_can('manage_options')) {
            unset($params['api_key'], $params['psi_api_key'], $params['google_client_id']);
        }

        // Ignore masked placeholders echoed back from get_settings (•) so a
        // save that didn't change the key doesn't overwrite it with bullets.
        if (isset($params['api_key']) && !$this->is_masked_secret($params['api_key'])) {
            update_option('digispot_ai_api_key', sanitize_text_field($params['api_key']));
        }

        if (isset($params['psi_api_key']) && !$this->is_masked_secret($params['psi_api_key'])) {
            update_option('digispot_psi_api_key', sanitize_text_field($params['psi_api_key']));
        }

        if (isset($params['google_site_verification'])) {
            update_option('digispot_google_site_verification', sanitize_text_field($params['google_site_verification']));
        }

        // Google OAuth client id (public identifier; secret lives in the
        // OAuth proxy).
        //
        // With the shared Digispot proxy, custom Client IDs can break token
        // exchange. However, the UI "Reset Google OAuth Client ID" posts
        // google_client_id='' — that should ALWAYS clear the stored value so
        // the plugin can fall back to the shared Digispot Client ID.
        if (isset($params['google_client_id']) && ! defined('DIGISPOT_GOOGLE_CLIENT_ID')) {
            $value = sanitize_text_field($params['google_client_id']);

            // Empty means "clear/reset".
            if ('' === $value) {
                if (function_exists('digispot_ai_clear_proxy_client_id_cache')) {
                    digispot_ai_clear_proxy_client_id_cache();
                } elseif (function_exists('delete_option')) {
                    delete_option('digispot_google_client_id');
                } else {
                    update_option('digispot_google_client_id', '');
                }
            } else {
                // Non-empty custom Client ID: only allow it when NOT using the shared proxy.
                if (! (function_exists('digispot_ai_uses_shared_oauth_proxy') && digispot_ai_uses_shared_oauth_proxy())) {
                    update_option('digispot_google_client_id', $value);
                }
            }
        }

        if (isset($params['sitemap_configuration']) && is_array($params['sitemap_configuration'])) {
            $sitemap = $params['sitemap_configuration'];

            // Track which sitemap settings actually changed
            if (isset($sitemap['links_per_sitemap'])) {
                $old_value = get_option('digispot_links_per_sitemap', 1000);
                $new_value = intval($sitemap['links_per_sitemap']);
                if ($old_value != $new_value) {
                    update_option('digispot_links_per_sitemap', $new_value);
                    $changed_settings['links_per_sitemap'] = array('old' => $old_value, 'new' => $new_value);
                    $sitemap_settings_changed = true;
                }
            }

            if (isset($sitemap['include_images'])) {
                $old_value = filter_var(get_option('digispot_include_images', false), FILTER_VALIDATE_BOOLEAN);
                $new_value = (bool) $sitemap['include_images'];
                if ($old_value !== $new_value) {
                    update_option('digispot_include_images', $new_value);
                    $changed_settings['include_images'] = array('old' => $old_value, 'new' => $new_value);
                    $sitemap_settings_changed = true;
                }
            }

            if (isset($sitemap['include_featured_images'])) {
                $old_value = filter_var(get_option('digispot_include_featured_images', false), FILTER_VALIDATE_BOOLEAN);
                $new_value = (bool) $sitemap['include_featured_images'];
                if ($old_value !== $new_value) {
                    update_option('digispot_include_featured_images', $new_value);
                    $changed_settings['include_featured_images'] = array('old' => $old_value, 'new' => $new_value);
                    $sitemap_settings_changed = true;
                }
            }


            if (isset($sitemap['exclude_posts']) && is_array($sitemap['exclude_posts'])) {
                $old_value = json_decode(get_option('digispot_exclude_posts', '[]'), true);
                $new_value = $sitemap['exclude_posts'];

                // Compare arrays properly
                if (serialize($old_value) !== serialize($new_value)) {
                    update_option('digispot_exclude_posts', wp_json_encode($new_value));
                    $changed_settings['exclude_posts'] = array('old' => $old_value, 'new' => $new_value);
                    $sitemap_settings_changed = true;
                }
            }

            if (isset($sitemap['include_posts'])) {
                $old_value = filter_var(get_option('digispot_include_posts', true), FILTER_VALIDATE_BOOLEAN);
                // Handle empty string as false, otherwise convert to boolean
                $new_value = ($sitemap['include_posts'] === '' || $sitemap['include_posts'] === false) ? false : (bool) $sitemap['include_posts'];

                if ($old_value !== $new_value) {
                    $save_value = $new_value ? 1 : 0;
                    update_option('digispot_include_posts', $save_value); // Store as 1/0 instead of boolean

                    // Verify it was saved correctly
                    $verify_value = get_option('digispot_include_posts');

                    $changed_settings['include_posts'] = array('old' => $old_value, 'new' => $new_value);
                    $sitemap_settings_changed = true;
                }
            }

            if (isset($sitemap['include_pages'])) {
                $old_value = filter_var(get_option('digispot_include_pages', true), FILTER_VALIDATE_BOOLEAN);
                $new_value = (bool) $sitemap['include_pages'];
                if ($old_value !== $new_value) {
                    update_option('digispot_include_pages', $new_value);
                    $changed_settings['include_pages'] = array('old' => $old_value, 'new' => $new_value);
                    $sitemap_settings_changed = true;
                }
            }

            // Only handle products if WooCommerce is active
            if (isset($sitemap['include_products']) && $this->is_woocommerce_active()) {
                $old_value = filter_var(get_option('digispot_include_products', true), FILTER_VALIDATE_BOOLEAN);
                $new_value = ($sitemap['include_products'] === '' || $sitemap['include_products'] === false) ? false : (bool) $sitemap['include_products'];

                if ($old_value !== $new_value) {
                    $save_value = $new_value ? 1 : 0;
                    update_option('digispot_include_products', $save_value);

                    $changed_settings['include_products'] = array('old' => $old_value, 'new' => $new_value);
                    $sitemap_settings_changed = true;
                }
            }

            // Handle local sitemap setting
            if (isset($sitemap['include_local_sitemap'])) {
                $old_value = filter_var(get_option('digispot_include_local_sitemap', true), FILTER_VALIDATE_BOOLEAN);
                $new_value = (bool) $sitemap['include_local_sitemap'];
                if ($old_value !== $new_value) {
                    update_option('digispot_include_local_sitemap', $new_value);
                    $changed_settings['include_local_sitemap'] = array('old' => $old_value, 'new' => $new_value);
                    $sitemap_settings_changed = true;
                }
            }

            // Handle news/video sitemap settings
            foreach (array('include_news_sitemap', 'include_video_sitemap') as $flag) {
                if (isset($sitemap[$flag])) {
                    $old_value = filter_var(get_option('digispot_' . $flag, false), FILTER_VALIDATE_BOOLEAN);
                    $new_value = (bool) $sitemap[$flag];
                    if ($old_value !== $new_value) {
                        update_option('digispot_' . $flag, $new_value);
                        $changed_settings[$flag] = array('old' => $old_value, 'new' => $new_value);
                        $sitemap_settings_changed = true;
                    }
                }
            }
            if (isset($sitemap['news_publication_name'])) {
                update_option('digispot_news_publication_name', sanitize_text_field($sitemap['news_publication_name']));
            }

            // Handle taxonomy settings
            if (isset($sitemap['include_categories'])) {
                $old_value = filter_var(get_option('digispot_include_categories', true), FILTER_VALIDATE_BOOLEAN);
                $new_value = (bool) $sitemap['include_categories'];
                if ($old_value !== $new_value) {
                    update_option('digispot_include_categories', $new_value);
                    $changed_settings['include_categories'] = array('old' => $old_value, 'new' => $new_value);
                    $sitemap_settings_changed = true;
                }
            }

            if (isset($sitemap['include_tags'])) {
                $old_value = filter_var(get_option('digispot_include_tags', true), FILTER_VALIDATE_BOOLEAN);
                $new_value = (bool) $sitemap['include_tags'];
                if ($old_value !== $new_value) {
                    update_option('digispot_include_tags', $new_value);
                    $changed_settings['include_tags'] = array('old' => $old_value, 'new' => $new_value);
                    $sitemap_settings_changed = true;
                }
            }

            // Only handle product taxonomy if WooCommerce is active
            if (isset($sitemap['include_product_categories']) && $this->is_woocommerce_active()) {
                $old_value = filter_var(get_option('digispot_include_product_categories', true), FILTER_VALIDATE_BOOLEAN);
                $new_value = (bool) $sitemap['include_product_categories'];
                if ($old_value !== $new_value) {
                    update_option('digispot_include_product_categories', $new_value);
                    $changed_settings['include_product_categories'] = array('old' => $old_value, 'new' => $new_value);
                    $sitemap_settings_changed = true;
                }
            }

            if (isset($sitemap['include_product_tags']) && $this->is_woocommerce_active()) {
                $old_value = filter_var(get_option('digispot_include_product_tags', true), FILTER_VALIDATE_BOOLEAN);
                $new_value = (bool) $sitemap['include_product_tags'];
                if ($old_value !== $new_value) {
                    update_option('digispot_include_product_tags', $new_value);
                    $changed_settings['include_product_tags'] = array('old' => $old_value, 'new' => $new_value);
                    $sitemap_settings_changed = true;
                }
            }

            // Trigger custom hook for bulk sitemap settings changes
            if ($sitemap_settings_changed) {
                do_action('digispot_ai_settings_updated', $changed_settings);
                // Only clear caches when settings actually change
                $this->clear_plugin_caches();
            }
        }

        return rest_ensure_response(array(
            'success' => true,
            'changes_detected' => $sitemap_settings_changed,
            'changed_settings' => $changed_settings
        ));
    }

    /**
     * REST API: Check for competitor SEO plugins
     */
    public function check_competitor_plugins($request)
    {
        global $wpdb;

        $result = array(
            'detected' => false,
            'name' => '',
            'plugin' => null,
            'posts' => 0
        );

        // Check Yoast SEO
        if (defined('WPSEO_VERSION')) {
            $result['detected'] = true;
            $result['name'] = 'Yoast SEO';
            $result['plugin'] = 'yoast';
            $result['posts'] = (int) $wpdb->get_var(
                "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta}
                 WHERE meta_key LIKE '_yoast_wpseo_%' AND meta_value != ''"
            );
        }
        // Check Rank Math
        elseif (defined('RANK_MATH_VERSION')) {
            $result['detected'] = true;
            $result['name'] = 'Rank Math';
            $result['plugin'] = 'rankmath';
            $result['posts'] = (int) $wpdb->get_var(
                "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta}
                 WHERE meta_key LIKE 'rank_math_%' AND meta_value != ''"
            );
        }
        // Check All in One SEO
        elseif (defined('AIOSEO_VERSION')) {
            $result['detected'] = true;
            $result['name'] = 'All in One SEO';
            $result['plugin'] = 'aioseo';
            $result['posts'] = (int) $wpdb->get_var(
                "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta}
                 WHERE meta_key LIKE '_aioseo_%' AND meta_value != ''"
            );
        }

        return rest_ensure_response($result);
    }

    /**
     * REST API: Migrate data from competitor plugins
     *
     * Migrates SEO data from Yoast, Rank Math, or All in One SEO to DigiSpot AI
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function migrate_from_competitor($request)
    {
        global $wpdb;

        $plugin = $request->get_param('plugin');

        if (!in_array($plugin, array('yoast', 'rankmath', 'aioseo'))) {
            return new WP_Error('invalid_plugin', __( 'Invalid plugin specified', 'digispot-ai' ), array('status' => 400));
        }

        $stats = array(
            'total' => 0,
            'migrated' => 0,
            'failed' => 0
        );

        // Define field mappings for each plugin
        $mappings = array(
            'yoast' => array(
                'title' => '_yoast_wpseo_title',
                'description' => '_yoast_wpseo_metadesc',
                'canonical' => '_yoast_wpseo_canonical',
                'og_image' => '_yoast_wpseo_opengraph-image',
                'twitter_image' => '_yoast_wpseo_twitter-image'
            ),
            'rankmath' => array(
                'title' => 'rank_math_title',
                'description' => 'rank_math_description',
                'canonical' => 'rank_math_canonical_url',
                'og_image' => 'rank_math_facebook_image',
                'twitter_image' => 'rank_math_twitter_image'
            ),
            'aioseo' => array(
                'title' => '_aioseo_title',
                'description' => '_aioseo_description',
                'canonical' => '_aioseo_canonical_url',
                'og_image' => '_aioseo_og_image',
                'twitter_image' => '_aioseo_twitter_image'
            )
        );

        $map = $mappings[$plugin];

        // Get all posts with competitor data
        $post_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta}
             WHERE meta_key IN (%s, %s, %s, %s, %s)
             AND meta_value != ''",
            $map['title'],
            $map['description'],
            $map['canonical'],
            $map['og_image'],
            $map['twitter_image']
        ));

        $stats['total'] = count($post_ids);

        // Migrate each post
        foreach ($post_ids as $post_id) {
            try {
                // Migrate title
                $title = get_post_meta($post_id, $map['title'], true);
                if (!empty($title)) {
                    update_post_meta($post_id, '_digispot_meta_title', sanitize_text_field($title));
                }

                // Migrate description
                $description = get_post_meta($post_id, $map['description'], true);
                if (!empty($description)) {
                    update_post_meta($post_id, '_digispot_meta_description', sanitize_textarea_field($description));
                }

                // Migrate canonical
                $canonical = get_post_meta($post_id, $map['canonical'], true);
                if (!empty($canonical)) {
                    update_post_meta($post_id, '_digispot_canonical_url', esc_url_raw($canonical));
                }

                // Migrate OG image
                $og_image = get_post_meta($post_id, $map['og_image'], true);
                if (!empty($og_image)) {
                    update_post_meta($post_id, '_digispot_social_cards_image', esc_url_raw($og_image));
                }

                // Migrate Twitter image (if different from OG)
                $twitter_image = get_post_meta($post_id, $map['twitter_image'], true);
                if (!empty($twitter_image) && $twitter_image !== $og_image) {
                    update_post_meta($post_id, '_digispot_social_cards_image', esc_url_raw($twitter_image));
                }

                $stats['migrated']++;
            } catch (Exception $e) {
                $stats['failed']++;
                Digispot_Logger::error( "Digispot AI Migration Error for post {$post_id}: " . $e->getMessage() );
            }
        }

        // Log migration completion
        Digispot_Logger::error( "Digispot AI: Migration from {$plugin} completed. Total: {$stats['total']}, Migrated: {$stats['migrated']}, Failed: {$stats['failed']}" );

        return rest_ensure_response(array(
            'success' => true,
            'stats' => $stats,
            'message' => sprintf( /* translators: 1: migrated, 2: plugin */ __( 'Successfully migrated %1$s posts from %2$s', 'digispot-ai' ), $stats['migrated'], $plugin )
        ));
    }

    /**
     * REST API: Get redirects
     */
    public function get_redirects($request)
    {
        $limit = $request->get_param('limit') ? intval($request->get_param('limit')) : 50;
        $offset = $request->get_param('offset') ? intval($request->get_param('offset')) : 0;
        $filters = array(
            'group'  => (string) $request->get_param('group'),
            'state'  => in_array($request->get_param('state'), Digispot_Redirects_Manager::STATES, true) ? (string) $request->get_param('state') : '',
            'status' => (string) $request->get_param('status'),
            'type'   => (int) $request->get_param('type'),
            'search' => sanitize_text_field((string) $request->get_param('search')),
        );
        $limit  = max(1, min(500, $limit));
        $offset = max(0, $offset);

        $result = $this->redirects_manager->get_redirects($limit, $offset, $filters);

        return rest_ensure_response($result);
    }

    /**
     * REST API: Create redirect
     */
    public function create_redirect($request)
    {
        $params = $request->get_params();

        // old_url is always required; new_url is required except for 410/451
        // (content-gone) which the manager validates per redirect_type.
        if (!isset($params['old_url'])) {
            return new WP_Error('missing_params', __( 'old_url is required', 'digispot-ai' ), array('status' => 400));
        }

        $redirect_type = isset($params['redirect_type']) ? intval($params['redirect_type']) : 301;
        $match_type = isset($params['match_type']) ? $params['match_type'] : 'exact';

        // 1.0.1 optional fields: validate the window before creating anything.
        $extras = self::redirect_extras($params);
        if (isset($extras['starts_at']) || isset($extras['ends_at'])) {
            $window = Digispot_Redirects_Manager::validate_window($extras['starts_at'] ?? '', $extras['ends_at'] ?? '', true);
            if (is_wp_error($window)) {
                return $window;
            }
        }

        $result = $this->redirects_manager->create_redirect(
            $params['old_url'],
            isset($params['new_url']) ? $params['new_url'] : '',
            $redirect_type,
            $match_type
        );

        if (is_wp_error($result)) {
            return $result;
        }
        if ($extras) {
            $saved = $this->redirects_manager->set_extras((int) $result['id'], $extras, true);
            if (is_wp_error($saved)) {
                return $saved;
            }
            $row    = $this->redirects_manager->get_row((int) $result['id']);
            $result = $row ? $this->redirects_manager->format_row($row) : $result;
        }

        return rest_ensure_response(array(
            'success' => true,
            'data' => $result
        ));
    }

    /**
     * REST API: Update redirect
     */
    public function update_redirect($request)
    {
        $id = $request['id'];
        $params = $request->get_params();

        if (!isset($params['old_url'])) {
            return new WP_Error('missing_params', __( 'old_url is required', 'digispot-ai' ), array('status' => 400));
        }

        $redirect_type = isset($params['redirect_type']) ? intval($params['redirect_type']) : 301;
        $match_type = isset($params['match_type']) ? $params['match_type'] : 'exact';

        $extras = self::redirect_extras($params);
        if (isset($extras['starts_at']) || isset($extras['ends_at'])) {
            $window = Digispot_Redirects_Manager::validate_window($extras['starts_at'] ?? '', $extras['ends_at'] ?? '', false);
            if (is_wp_error($window)) {
                return $window;
            }
        }

        $result = $this->redirects_manager->update_redirect(
            $id,
            $params['old_url'],
            isset($params['new_url']) ? $params['new_url'] : '',
            $redirect_type,
            $match_type
        );

        if (is_wp_error($result)) {
            return $result;
        }
        if ($extras) {
            $saved = $this->redirects_manager->set_extras((int) $id, $extras);
            if (is_wp_error($saved)) {
                return $saved;
            }
            $row    = $this->redirects_manager->get_row((int) $id);
            $result = $row ? $this->redirects_manager->format_row($row) : $result;
        }

        return rest_ensure_response(array(
            'success' => true,
            'data' => $result
        ));
    }

    /**
     * The optional 1.0.1 redirect fields present in a request (screens from
     * 1.0.0 send none of them, which leaves the redirect as it was).
     *
     * @return array<string,string>
     */
    private static function redirect_extras(array $params) {
        $out = array();
        foreach (array('starts_at', 'ends_at', 'group', 'note') as $key) {
            if (array_key_exists($key, $params)) {
                $out[$key] = null === $params[$key] ? '' : (string) $params[$key];
            }
        }
        return $out;
    }

    /**
     * REST API: Delete redirect
     */
    public function delete_redirect($request)
    {
        $id = $request['id'];

        $result = $this->redirects_manager->delete_redirect($id);

        if (!$result) {
            return new WP_Error('delete_failed', __( 'Failed to delete redirect', 'digispot-ai' ), array('status' => 400));
        }

        return rest_ensure_response(array(
            'success' => true,
            'message' => __( 'Redirect deleted successfully', 'digispot-ai' )
        ));
    }

    /**
     * REST API: Get redirect statistics
     */
    public function get_redirect_stats()
    {
        $stats = $this->redirects_manager->get_stats();

        return rest_ensure_response($stats);
    }

    /**
     * REST API: Toggle redirect status
     */
    public function toggle_redirect_status($request)
    {
        $id = $request['id'];

        $result = $this->redirects_manager->toggle_redirect_status($id);

        if (is_wp_error($result)) {
            return $result;
        }

        return rest_ensure_response(array(
            'success' => true,
            'data' => $result
        ));
    }

    /**
     * REST API: List 404 log entries
     */
    public function get_404_logs($request)
    {
        $page = (int) ($request->get_param('page') ?: 1);
        $per_page = (int) ($request->get_param('per_page') ?: 50);
        $include_redirected = filter_var($request->get_param('include_redirected'), FILTER_VALIDATE_BOOLEAN);
        $filter = sanitize_text_field($request->get_param('filter') ?: 'all');

        return rest_ensure_response($this->monitor_404->get_logs($page, $per_page, $include_redirected, $filter));
    }

    /**
     * REST API: 404 monitor stats
     */
    public function get_404_stats()
    {
        return rest_ensure_response($this->monitor_404->stats());
    }

    /**
     * REST API: Delete a 404 log entry
     */
    public function delete_404_log($request)
    {
        $ok = $this->monitor_404->delete_log((int) $request['id']);
        return rest_ensure_response(array('success' => $ok));
    }

    /**
     * REST API: Clear all bot and protocol probe 404 logs.
     */
    public function clear_404_bot_logs()
    {
        $deleted = $this->monitor_404->clear_bot_logs();
        return rest_ensure_response(array(
            'success' => true,
            'deleted' => $deleted,
        ));
    }

    /**
     * REST API: Create a redirect from a logged 404, then mark it resolved.
     *
     * Body: { new_url: string, redirect_type?: int }. The source URL comes from
     * the logged 404 row so it can't be tampered with.
     */
    public function create_redirect_from_404($request)
    {
        $id = (int) $request['id'];
        $params = $request->get_json_params() ?: $request->get_params();

        $source = $this->monitor_404->get_url($id);
        if (!$source) {
            return new WP_Error('not_found', __( '404 log entry not found', 'digispot-ai' ), array('status' => 404));
        }
        if (empty($params['new_url'])) {
            return new WP_Error('missing_params', __( 'new_url is required', 'digispot-ai' ), array('status' => 400));
        }

        $redirect_type = isset($params['redirect_type']) ? (int) $params['redirect_type'] : 301;
        $result = $this->redirects_manager->create_redirect($source, $params['new_url'], $redirect_type);

        if (is_wp_error($result)) {
            return $result;
        }

        // Mark the 404 as resolved so it drops out of the active list.
        $this->monitor_404->mark_redirected($id);

        return rest_ensure_response(array(
            'success' => true,
            'redirect' => $result,
            'source' => $source,
        ));
    }

    /**
     * REST API: Force full Digispot sitemap regeneration.
     */
    public function regenerate_sitemap()
    {
        if (!$this->module_enabled('sitemap')) {
            return new WP_Error(
                'sitemap_disabled',
                __('Sitemap module is disabled.', 'digispot-ai'),
                array('status' => 400)
            );
        }

        try {
            delete_transient('digispot_sitemap_config');
            delete_transient('digispot_sitemap_regeneration_lock');

            $generator = new Digispot_Sitemap_Generator();
            $generator->digispot_generate_custom_sitemaps(null);

            $dir    = digispot_ai_sitemap_dir();
            $url    = digispot_ai_sitemap_url();
            $files  = array();
            foreach ((array) glob($dir . '*-sitemap*.xml') as $path) {
                $name = basename($path);
                if ('sitemap.xml' === $name) {
                    continue;
                }
                $files[] = array(
                    'filename' => $name,
                    // Pretty rewrite (/posts-sitemap.xml) → uploads/digispot-ai/sitemap/ file.
                    'url'      => home_url('/' . $name),
                );
            }

            return rest_ensure_response(array(
                'success'     => true,
                'message'     => __('Sitemap regenerated successfully.', 'digispot-ai'),
                'sitemap_url' => home_url('/sitemap.xml'),
                'index_url'   => $url . 'sitemap.xml',
                'children'    => $files,
            ));
        } catch (Exception $e) {
            Digispot_Logger::error('Digispot AI: Manual sitemap regenerate failed: ' . $e->getMessage());
            return new WP_Error(
                'sitemap_regenerate_failed',
                $e->getMessage(),
                array('status' => 500)
            );
        }
    }

    /**
     * REST API: IndexNow config (key, key-file URL, enabled state)
     */
    public function get_indexnow_config()
    {
        $indexnow = new Digispot_IndexNow();
        return rest_ensure_response(array(
            'enabled' => (bool) get_option(Digispot_IndexNow::OPT_ENABLED, false),
            'key' => $indexnow->get_key(),
            'key_file_url' => home_url($indexnow->key_file_path()),
        ));
    }

    /**
     * REST API: Save IndexNow config (currently the enabled toggle)
     */
    public function save_indexnow_config($request)
    {
        $body = $request->get_json_params() ?: $request->get_params();
        if (isset($body['enabled'])) {
            update_option(Digispot_IndexNow::OPT_ENABLED, (bool) filter_var($body['enabled'], FILTER_VALIDATE_BOOLEAN), false);
        }
        return $this->get_indexnow_config();
    }

    /**
     * REST API: Manually submit URLs to IndexNow.
     * Body: { urls: string[] | string, dry_run?: bool }
     */
    public function submit_indexnow($request)
    {
        $body = $request->get_json_params() ?: $request->get_params();
        $urls = isset($body['urls']) ? $body['urls'] : array();
        if (is_string($urls)) {
            $urls = array_filter(array_map('trim', preg_split('/[\r\n,]+/', $urls)));
        }
        if (empty($urls)) {
            return new WP_Error('missing_urls', __( 'Provide one or more urls to submit', 'digispot-ai' ), array('status' => 400));
        }
        $dry_run = isset($body['dry_run']) && filter_var($body['dry_run'], FILTER_VALIDATE_BOOLEAN);

        $result = (new Digispot_IndexNow())->submit((array) $urls, $dry_run);
        return rest_ensure_response($result);
    }

    /**
     * REST API: Export SEO meta as a downloadable CSV.
     */
    public function export_seo_csv($request)
    {
        $args = array();
        if ($request->get_param('post_type')) {
            $args['post_type'] = array_map('sanitize_key', (array) explode(',', $request->get_param('post_type')));
        }
        if ($request->get_param('per_page')) {
            $args['per_page'] = (int) $request->get_param('per_page');
        }
        if ($request->get_param('page')) {
            $args['page'] = (int) $request->get_param('page');
        }

        $csv = (new Digispot_SEO_CSV())->export($args);

        // Stream as a file download.
        $response = new WP_REST_Response($csv);
        $response->header('Content-Type', 'text/csv; charset=utf-8');
        $response->header('Content-Disposition', 'attachment; filename="digispot-seo-meta.csv"');
        return $response;
    }

    /**
     * REST API: Import SEO meta from CSV.
     * Body: { csv: "<raw csv text>" } or raw text/csv body.
     */
    public function import_seo_csv($request)
    {
        $body = $request->get_json_params();
        if (is_array($body) && isset($body['csv'])) {
            $csv = (string) $body['csv'];
        } else {
            $csv = $request->get_body();
        }
        if ('' === trim((string) $csv)) {
            return new WP_Error('missing_csv', __( 'Provide CSV content to import', 'digispot-ai' ), array('status' => 400));
        }

        $result = (new Digispot_SEO_CSV())->import($csv);
        return rest_ensure_response($result);
    }

    /**
     * REST API: Site-wide link-count summary.
     */
    public function get_link_counts_summary()
    {
        return rest_ensure_response((new Digispot_Link_Counter())->get_summary());
    }

    /**
     * REST API: Per-post link counts (internal/external/incoming).
     */
    public function get_post_link_counts($request)
    {
        $id = (int) $request['id'];
        if (!get_post($id)) {
            return new WP_Error('not_found', __( 'Post not found', 'digispot-ai' ), array('status' => 404));
        }
        return rest_ensure_response((new Digispot_Link_Counter())->get_counts($id));
    }

    /**
     * REST API: Get the role → capability matrix.
     */
    public function get_roles_matrix()
    {
        return rest_ensure_response($this->role_manager->get_matrix());
    }

    /**
     * REST API: Update the role → capability matrix.
     * Body: { restricted?: bool, roles?: [{slug, manage_seo, manage_settings}] }
     */
    public function save_roles_matrix($request)
    {
        $body = $request->get_json_params() ?: $request->get_params();
        if (!is_array($body)) {
            return new WP_Error('invalid_data', __( 'Invalid payload', 'digispot-ai' ), array('status' => 400));
        }
        return rest_ensure_response($this->role_manager->apply_settings($body));
    }

    /**
     * Check if WooCommerce is active
     */
    private function is_woocommerce_active()
    {
        return class_exists('WooCommerce');
    }

    /**
     * REST API: Get WooCommerce status
     */
    public function get_woocommerce_status()
    {
        return rest_ensure_response(array(
            'is_active' => $this->is_woocommerce_active(),
            'version' => $this->is_woocommerce_active() ? WC()->version : null,
            'product_count' => $this->is_woocommerce_active() ? wp_count_posts('product')->publish : 0
        ));
    }

    /**
     * Get site schema from digispot_site_settings table
     */
    private function get_site_schema()
    {
        global $wpdb;

        $table_name = $wpdb->prefix . 'digispot_site_settings';

        // Get the latest site settings record
        $result = Digispot_Database_Helper::safe_get_var(
            "SELECT site_level_schema FROM %i ORDER BY id DESC LIMIT 1",
            $table_name
        );

        return $result ? $result : '';
    }

    /**
     * Get complete site settings data (for dynamic schema injection)
     */
    public static function get_site_settings_data()
    {
        static $cached = null;

        if ($cached !== null) {
            return $cached;
        }

        global $wpdb;

        $table_name = $wpdb->prefix . 'digispot_site_settings';
        $read_row   = static function () use ($wpdb, $table_name) {
            // Get the latest site settings record
            $result = Digispot_Database_Helper::safe_get_row(
                "SELECT * FROM %i ORDER BY id DESC LIMIT 1",
                $table_name,
                array(),
                ARRAY_A
            );
            if (is_wp_error($result) || '' !== (string) $wpdb->last_error) {
                return null;
            }
            return $result ? $result : array();
        };

        // Read on every front-end request (site title/tagline filters): an
        // autoloaded mirror of the row, cleared whenever the table is written.
        $result = Digispot_Database_Helper::mirrored('digispot_site_settings_row', 12 * HOUR_IN_SECONDS, $read_row);

        $cached = is_array($result) ? $result : array();

        return $cached;
    }

    /**
     * Get site logo URL from site settings
     */
    public function get_site_logo()
    {
        $site_data = $this->get_site_settings_data();
        return !empty($site_data['site_logo']) ? $site_data['site_logo'] : '';
    }

    /**
     * Get favicon URL from site settings
     */
    public function get_site_favicon()
    {
        $site_data = $this->get_site_settings_data();
        return !empty($site_data['favicon_logo']) ? $site_data['favicon_logo'] : '';
    }

    /**
     * Enhance site schema with dynamic sameAs and logo data
     */
    private function enhance_site_schema($schema_raw)
    {
        if (empty($schema_raw)) {
            return false;
        }

        // Parse the stored schema. Rows saved through a GET → POST round trip before 1.0.3 hold it
        // JSON-encoded twice; decode once more rather than fatal on a string.
        $schema = json_decode($schema_raw, true);
        if (is_string($schema)) {
            $schema = json_decode($schema, true);
        }
        if (!is_array($schema) || !$schema) {
            return false;
        }

        // Get site settings data for dynamic injection
        $site_data = $this->get_site_settings_data();
        if (empty($site_data)) {
            return $schema; // Return as-is if no site data
        }

        // Ensure clean slate for dynamic fields
        unset($schema['sameAs']); // Ensure clean slate
        unset($schema['same_as']); // Ensure clean slate
        unset($schema['logo']); // Remove any existing logo

        // Add dynamic logo as ImageObject from site_logo field
        if (!empty($site_data['site_logo'])) {
            $logo_object = array(
                '@type' => 'ImageObject',
                'url' => $site_data['site_logo']
            );

            // Try to get logo dimensions from WordPress attachment
            $attachment_id = attachment_url_to_postid($site_data['site_logo']);
            if ($attachment_id) {
                $image_data = wp_get_attachment_image_src($attachment_id, 'full');
                if ($image_data) {
                    $logo_object['width'] = $image_data[1];
                    $logo_object['height'] = $image_data[2];
                }
            }

            $schema['logo'] = $logo_object;
        }

        // Add dynamic sameAs from social_media_platforms
        if (!empty($site_data['social_media_platforms'])) {
            $social_media = json_decode($site_data['social_media_platforms'], true);
            if ($social_media && is_array($social_media)) {
                $sameAs = array();

                // Add fixed platform URLs
                $fixed_platforms = array('facebook_url', 'twitter_url', 'linkedin_url', 'instagram_url', 'youtube_url', 'crunchbase_url');
                foreach ($fixed_platforms as $platform) {
                    if (!empty($social_media[$platform])) {
                        $sameAs[] = $social_media[$platform];
                    }
                }

                // Add custom platform URLs
                if (!empty($social_media['custom_social_platforms']) && is_array($social_media['custom_social_platforms'])) {
                    foreach ($social_media['custom_social_platforms'] as $custom_platform) {
                        if (!empty($custom_platform['url'])) {
                            $sameAs[] = $custom_platform['url'];
                        }
                    }
                }

                // Only add sameAs if we have URLs
                if (!empty($sameAs)) {
                    $schema['sameAs'] = array_filter($sameAs); // Remove empty values
                }
            }
        }

        return $schema;
    }

    /**
     * Update site schema in digispot_site_settings table
     */
    private function update_site_schema($schema_data)
    {
        global $wpdb;

        $table_name = $wpdb->prefix . 'digispot_site_settings';

        // Handle both JSON strings and arrays/objects
        $schema_json = is_string($schema_data) ? $schema_data : wp_json_encode($schema_data);

        // Check if we have existing data
        $existing = Digispot_Database_Helper::safe_get_row(
            "SELECT id FROM %i ORDER BY id DESC LIMIT 1",
            $table_name
        );

        if ($existing) {
            // Update existing record
            $result = $wpdb->update(
                $table_name,
                array('site_level_schema' => $schema_json),
                array('id' => $existing->id),
                array('%s'),
                array('%d')
            );
        } else {
            // Insert new record with minimal data
            $result = $wpdb->insert(
                $table_name,
                array(
                    'site_title' => '',
                    'site_url' => '',
                    'meta_description' => '',
                    'site_logo' => '',
                    'favicon_logo' => '',
                    'social_media_platforms' => wp_json_encode(array()),
                    'site_level_schema' => $schema_json
                ),
                array('%s', '%s', '%s', '%s', '%s', '%s', '%s')
            );
        }

        return $result !== false;
    }

    /**
     * Create site settings table
     */
    public function create_site_settings_table()
    {
        global $wpdb;

        $table_name = $wpdb->prefix . 'digispot_site_settings';

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            site_title varchar(255) NOT NULL DEFAULT '',
            site_url varchar(255) NOT NULL DEFAULT '',
            meta_description text NOT NULL,
            site_logo varchar(500) NOT NULL DEFAULT '',
            favicon_logo varchar(500) NOT NULL DEFAULT '',
            social_media_platforms longtext NOT NULL,
            site_level_schema longtext NOT NULL,
            llms_txt_enabled tinyint(1) NOT NULL DEFAULT 1,
            llms_txt_include_all_posts tinyint(1) NOT NULL DEFAULT 1,
            llms_txt_include_custom_types tinyint(1) NOT NULL DEFAULT 1,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);

        // Insert default settings row if table is empty
        $row_count = Digispot_Database_Helper::safe_get_var(
            "SELECT COUNT(*) FROM %i",
            $table_name
        );
        if ($row_count == 0) {
            // Insert default row (open defaults - LLMs can access all content)
            // TEXT columns cannot carry a DEFAULT in MySQL, so supply them explicitly
            // (strict-mode hosts reject the insert otherwise).
            $wpdb->insert($table_name, array(
                'meta_description' => '',
                'social_media_platforms' => '',
                'site_level_schema' => '',
                'llms_txt_enabled' => 1,
                'llms_txt_include_all_posts' => 1,
                'llms_txt_include_custom_types' => 1,
            ));
        }
    }

    /**
     * Get site settings data
     */
    public function get_site_settings($request)
    {
        global $wpdb;

        $table_name = $wpdb->prefix . 'digispot_site_settings';

        // Get the latest site settings record
        $result = Digispot_Database_Helper::safe_get_row(
            "SELECT * FROM %i ORDER BY id DESC LIMIT 1",
            $table_name,
            array(),
            ARRAY_A
        );

        if ($result) {
            return rest_ensure_response(array(
                'success' => true,
                'data' => $result
            ));
        } else {
            return rest_ensure_response(array(
                'success' => true,
                'data' => array(
                    'site_title' => '',
                    'site_url' => '',
                    'meta_description' => '',
                    'site_logo' => '',
                    'favicon_logo' => '',
                    'social_media_platforms' => '',
                    'site_level_schema' => ''
                )
            ));
        }
    }

    /**
     * Save site settings data
     */
    public function save_site_settings($request)
    {
        global $wpdb;

        $data = $request->get_json_params();

        if (!$data) {
            return new WP_Error('invalid_data', __( 'Invalid data provided', 'digispot-ai' ), array('status' => 400));
        }

        $table_name = $wpdb->prefix . 'digispot_site_settings';

        // Check if we have existing data
        $existing = Digispot_Database_Helper::safe_get_row(
            "SELECT id, site_title, site_url, meta_description, site_logo, favicon_logo, social_media_platforms, site_level_schema FROM %i ORDER BY id DESC LIMIT 1",
            $table_name
        );
        $has_row = $existing && ! is_wp_error($existing);

        // Only overwrite social/schema when the client sent those keys.
        // submitBasicInfo used to omit social_media_platforms → PHP wrote []
        // and wiped every saved social URL.
        $social = array_key_exists('social_media_platforms', $data)
            ? wp_json_encode($data['social_media_platforms'] ?? array())
            : ( $existing && ! is_wp_error($existing) && isset($existing->social_media_platforms)
                ? $existing->social_media_platforms
                : wp_json_encode(array()) );

        // GET answers the schema as a JSON string; a client that sends it back must not get it
        // encoded a second time (that row then fatals enhance_site_schema()).
        $schema_in = $data['site_level_schema'] ?? array();
        if (is_string($schema_in)) {
            $decoded   = json_decode($schema_in, true);
            $schema_in = is_array($decoded) ? $decoded : array();
        }
        $schema = array_key_exists('site_level_schema', $data)
            ? wp_json_encode($schema_in)
            : ( $has_row && isset($existing->site_level_schema)
                ? $existing->site_level_schema
                : wp_json_encode(array()) );

        // A field the client did not send keeps its stored value (a title-only save must not wipe the description).
        $keep = function ($key, $clean) use ($data, $has_row, $existing) {
            if (array_key_exists($key, $data)) {
                return $clean((string) ($data[$key] ?? ''));
            }
            return $has_row && isset($existing->$key) ? (string) $existing->$key : '';
        };

        $site_data = array(
            'site_title' => $keep('site_title', 'sanitize_text_field'),
            'site_url' => $keep('site_url', 'esc_url_raw'),
            'meta_description' => $keep('meta_description', 'sanitize_textarea_field'),
            'site_logo' => $keep('site_logo', 'esc_url_raw'),
            'favicon_logo' => $keep('favicon_logo', 'esc_url_raw'),
            'social_media_platforms' => $social,
            'site_level_schema' => $schema,
        );

        if ($existing && ! is_wp_error($existing)) {
            // Update existing record
            $result = $wpdb->update(
                $table_name,
                $site_data,
                array('id' => $existing->id),
                array('%s', '%s', '%s', '%s', '%s', '%s', '%s'),
                array('%d')
            );
        } else {
            // Insert new record
            $result = $wpdb->insert(
                $table_name,
                $site_data,
                array('%s', '%s', '%s', '%s', '%s', '%s', '%s')
            );
        }

        if ($result !== false) {
            // Sync plugin settings to WordPress settings
            if (isset($site_data['site_title'])) {
                $this->sync_plugin_to_wp('site_title', $site_data['site_title']);
            }
            if (isset($site_data['meta_description'])) {
                $this->sync_plugin_to_wp('meta_description', $site_data['meta_description']);
            }
            if (isset($site_data['favicon_logo'])) {
                $this->sync_plugin_to_wp('favicon_logo', $site_data['favicon_logo']);
            }

            // Clear caches when site settings are updated
            $this->clear_plugin_caches();
            // Logo and social profiles feed the site schema (cached for 6 hours).
            if (class_exists('Digispot_Schema_Renderer')) {
                Digispot_Schema_Renderer::clear_site_schema_cache();
            }

            return rest_ensure_response(array(
                'success' => true,
                'message' => __( 'Site settings saved successfully', 'digispot-ai' ),
                'data' => $site_data
            ));
        } else {
            return new WP_Error('save_failed', __( 'Failed to save site settings', 'digispot-ai' ), array('status' => 400));
        }
    }

    /**
     * Get robots.txt information via REST API
     */
    public function get_robots_info()
    {
        if (!$this->robots_manager) {
            return new WP_Error('robots_manager_not_initialized', __( 'Robots manager not initialized', 'digispot-ai' ), array('status' => 400));
        }

        $info = $this->robots_manager->get_robots_info();

        return rest_ensure_response(array(
            'success' => true,
            'data' => $info
        ));
    }

    /**
     * Get robots configuration via REST API
     */
    public function get_robots_config_api()
    {
        if (!$this->robots_manager) {
            return new WP_Error('robots_manager_not_initialized', __( 'Robots manager not initialized', 'digispot-ai' ), array('status' => 400));
        }

        // Get saved configuration
        $saved_config = $this->robots_manager->get_robots_config();

        // If no configuration exists, return default
        if (!$saved_config) {
            $saved_config = $this->robots_manager->get_default_config();
        }

        return rest_ensure_response($saved_config);
    }

    /**
     * Save robots configuration via REST API
     */
    public function save_robots_config_api($request)
    {
        if (!$this->robots_manager) {
            return new WP_Error('robots_manager_not_initialized', __( 'Robots manager not initialized', 'digispot-ai' ), array('status' => 400));
        }

        $data = $request->get_json_params();

        if (!$data) {
            return new WP_Error('invalid_data', __( 'Invalid configuration data provided', 'digispot-ai' ), array('status' => 400));
        }

        // Save configuration
        $result = $this->robots_manager->save_robots_config($data);

        if ($result) {
            // Clear all caches when robots config is updated
            $this->clear_plugin_caches();

            return rest_ensure_response(array(
                'success' => true,
                'message' => __( 'Robots configuration saved successfully', 'digispot-ai' )
            ));
        } else {
            return new WP_Error('save_failed', __( 'Failed to save robots configuration', 'digispot-ai' ), array('status' => 400));
        }
    }

    /**
     * Write generated robots.txt over a physical ABSPATH/robots.txt when it exists
     * and is writable. Prefer removing the physical file so WordPress can serve
     * the virtual robots.txt.
     */
    public function update_physical_robots_file_api()
    {
        if (!$this->robots_manager) {
            return new WP_Error('robots_manager_not_initialized', __( 'Robots manager not initialized', 'digispot-ai' ), array('status' => 400));
        }

        $info = $this->robots_manager->get_robots_info();
        $path = ABSPATH . 'robots.txt';
        $content = isset($info['virtual_content']) ? (string) $info['virtual_content'] : '';

        if (empty($info['physical_file_exists'])) {
            return rest_ensure_response(array(
                'success' => true,
                'message' => __( 'No physical robots.txt file. WordPress is serving the virtual robots.txt.', 'digispot-ai' ),
                'updated_count' => 0,
                'results' => array(),
            ));
        }

        if (!is_writable($path)) {
            return rest_ensure_response(array(
                'success' => false,
                'message' => __( 'Physical robots.txt exists but is not writable. Remove it or make it writable so the plugin can update it.', 'digispot-ai' ),
                'updated_count' => 0,
                'results' => array(
                    array(
                        'path' => $path,
                        'success' => false,
                        'message' => __( 'Not writable', 'digispot-ai' ),
                    ),
                ),
            ));
        }

        // Keep the previous content in the DB (no extra files in the site root).
        if (!get_option('digispot_robots_physical_backup')) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file the user asked us to rewrite.
            $previous = @file_get_contents($path);
            if (false !== $previous) {
                update_option('digispot_robots_physical_backup', $previous, false);
            }
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        $written = file_put_contents($path, $content);
        $ok = false !== $written;

        return rest_ensure_response(array(
            'success' => $ok,
            'message' => $ok
                ? __( 'Physical robots.txt updated from the plugin configuration.', 'digispot-ai' )
                : __( 'Failed to write physical robots.txt.', 'digispot-ai' ),
            'updated_count' => $ok ? 1 : 0,
            'results' => array(
                array(
                    'path' => $path,
                    'success' => $ok,
                    'message' => $ok ? __( 'Updated', 'digispot-ai' ) : __( 'Write failed', 'digispot-ai' ),
                ),
            ),
        ));
    }

    /**
     * Restore default robots crawler config and attempt a physical file update.
     */
    public function reset_robots_config_api()
    {
        if (!$this->robots_manager) {
            return new WP_Error('robots_manager_not_initialized', __( 'Robots manager not initialized', 'digispot-ai' ), array('status' => 400));
        }

        $default = $this->robots_manager->get_default_config();
        $saved = $this->robots_manager->save_robots_config($default);

        if (!$saved) {
            return new WP_Error('save_failed', __( 'Failed to reset robots configuration', 'digispot-ai' ), array('status' => 400));
        }

        $this->clear_plugin_caches();
        $physical = $this->update_physical_robots_file_api();
        $physical_payload = ($physical instanceof WP_REST_Response) ? $physical->get_data() : $physical;

        return rest_ensure_response(array(
            'success' => true,
            'message' => __( 'Robots configuration reset to defaults', 'digispot-ai' ),
            'new_config' => $default,
            'physical_file_update' => $physical_payload,
        ));
    }

    /**
     * Get llms.txt settings via REST API
     */
    public function get_llms_txt_settings_api($request)
    {
        $config = digispot_get_llms_txt_config();

        // Format response to match frontend expectations
        $response = array(
            'llms_txt_enabled' => $config['enabled'],
            'llms_txt_include_all_posts' => $config['include_all_posts'],
            'llms_txt_include_custom_types' => $config['include_custom_post_types'],
        );

        return rest_ensure_response($response);
    }

    /**
     * Save llms.txt settings via REST API
     * Simplified - only 3 toggles
     */
    public function save_llms_txt_settings_api($request)
    {
        global $wpdb;

        $data = $request->get_json_params();

        if (!$data) {
            return new WP_Error('invalid_data', __( 'Invalid configuration data provided', 'digispot-ai' ), array('status' => 400));
        }

        $table_name = $wpdb->prefix . 'digispot_site_settings';

        // Simplified data - only 3 toggles.
        // Read the exact keys the frontend sends (LlmsTxtSettings.tsx):
        // llms_txt_enabled / llms_txt_include_all_posts / llms_txt_include_custom_types.
        // A prior key mismatch (reading 'enabled'/'include_custom_post_types')
        // made every save fall through to 0,0,0 and silently disable llms.txt.
        $update_data = array(
            'llms_txt_enabled' => isset($data['llms_txt_enabled']) ? (int) (bool) $data['llms_txt_enabled'] : 0,
            'llms_txt_include_all_posts' => isset($data['llms_txt_include_all_posts']) ? (int) (bool) $data['llms_txt_include_all_posts'] : 0,
            'llms_txt_include_custom_types' => isset($data['llms_txt_include_custom_types']) ? (int) (bool) $data['llms_txt_include_custom_types'] : 0,
        );

        // The settings row, picked the way every other writer of this table picks it.
        // Its id is not always 1 (a deleted and re-created row gets a new one), and
        // updating id 1 then matched nothing yet still reported success.
        $existing_id = Digispot_Database_Helper::safe_get_var(
            "SELECT id FROM %i ORDER BY id DESC LIMIT 1",
            $table_name
        );
        $existing_id = is_wp_error($existing_id) ? 0 : (int) $existing_id;

        if ($existing_id > 0) {
            // Update existing row
            $result = $wpdb->update($table_name, $update_data, array('id' => $existing_id));
        } else {
            // Insert new row
            // TEXT columns have no DEFAULT; supply them so strict-mode hosts accept the insert.
            $result = $wpdb->insert($table_name, array_merge(array(
                'meta_description' => '',
                'social_media_platforms' => '',
                'site_level_schema' => '',
            ), $update_data));
        }

        if ($result !== false) {
            // Rebuild llms.txt with the new settings (old copies dropped)
            digispot_clear_llms_txt_cache(true);

            return rest_ensure_response(array(
                'success' => true,
                'message' => __( 'LLMs.txt settings saved successfully', 'digispot-ai' )
            ));
        } else {
            return new WP_Error('save_failed', __( 'Failed to save llms.txt settings', 'digispot-ai' ), array('status' => 400));
        }
    }

    /**
     * Preview llms.txt content via REST API
     */
    public function preview_llms_txt_api($request)
    {
        $config = digispot_get_llms_txt_config();

        if (!isset($config['enabled']) || !$config['enabled']) {
            return new WP_Error('not_enabled', __( 'LLMs.txt is not enabled', 'digispot-ai' ), array('status' => 400));
        }

        // Generate content without using cache
        $content = digispot_generate_llms_txt_content($config);

        return rest_ensure_response(array(
            'content' => $content
        ));
    }

    /**
     * Clear cached llms.txt transients.
     */
    public function clear_llms_txt_cache_api()
    {
        if (function_exists('digispot_clear_llms_txt_cache')) {
            digispot_clear_llms_txt_cache(true); // "Clear cache" means the next request is built fresh.
        }

        return rest_ensure_response(array(
            'success' => true,
            'message' => __( 'LLMs.txt cache cleared', 'digispot-ai' ),
        ));
    }

    /**
     * REST API permission check with detailed logging
     */
    public function rest_permission_check($request)
    {
        // Check if user is logged in
        if (!is_user_logged_in()) {
            Digispot_Logger::debug( 'Digispot REST API: User not logged in' );
            return new WP_Error(
                'rest_forbidden',
                __('You must be logged in to access this endpoint.', 'digispot-ai'),
                array('status' => 401)
            );
        }

        // Delegate to the role manager: admins, roles granted the SEO
        // capability, or (unless restricted) anyone who can edit a managed post type.
        if (!$this->role_manager || !$this->role_manager->can_manage_seo()) {
            return new WP_Error(
                'rest_forbidden',
                __('Sorry, you do not have permission to access this endpoint.', 'digispot-ai'),
                array('status' => 403)
            );
        }

        // All checks passed
        return true;
    }

    /**
     * REST API permission check for admin-level operations (manage_options)
     */
    public function rest_admin_permission_check($request)
    {
        // Check if user is logged in
        if (!is_user_logged_in()) {
            Digispot_Logger::debug( 'Digispot REST API: User not logged in (admin check)' );
            return new WP_Error(
                'rest_forbidden',
                __('You must be logged in to access this endpoint.', 'digispot-ai'),
                array('status' => 401)
            );
        }

        // Admins, or roles granted the settings capability.
        if (!$this->role_manager || !$this->role_manager->can_manage_settings()) {
            return new WP_Error(
                'rest_forbidden',
                __('Sorry, you need administrator privileges to access this endpoint.', 'digispot-ai'),
                array('status' => 403)
            );
        }

        // All checks passed
        return true;
    }

    /**
     * Get SEO analysis for a post
     */
    public function get_seo_analysis($request)
    {
        $post_id = (int) $request->get_param('id');

        $post = get_post($post_id);
        if (!$post) {
            return new WP_Error('invalid_post', __( 'Post does not exist', 'digispot-ai' ), array('status' => 404));
        }

        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-analyzer.php';
        $analyzer = new Digispot_SEO_Analyzer();
        $analysis = $analyzer->get_analysis($post_id);

        if (!$analysis) {
            // Auto-analyze on the fly if not analyzed yet!
            $analyzer->analyze_post($post_id);
            $analysis = $analyzer->get_analysis($post_id);
        }

        if (!$analysis) {
            return new WP_Error('no_analysis', __( 'No SEO analysis found for this post', 'digispot-ai' ), array('status' => 404));
        }

        // Additive (1.0.1): which builder owns this page and whether its
        // heading/text can be fixed here, so the SPA can show read-only
        // guidance instead of an AI-fix button that would just fail.
        $builder_adapter = Digispot_Builder_Registry::instance()->for_post($post);
        $analysis['builder'] = array(
            'id'             => $builder_adapter->id(),
            'label'          => $builder_adapter->label(),
            'can_write'      => $builder_adapter->can_write(),
            'readonly_reason' => $builder_adapter->readonly_reason(),
        );
        // last_analyzed is site time; clients comparing with Date.now() need UTC.
        if (!empty($analysis['last_analyzed'])) {
            $analysis['last_analyzed_gmt'] = get_gmt_from_date((string) $analysis['last_analyzed']);
        }

        return rest_ensure_response($analysis);
    }

    /**
     * Get list of pages with SEO scores
     */
    public function get_seo_pages_list($request)
    {
        global $wpdb;

        $page = max(1, $request->get_param('page') ?: 1);
        $per_page = min(100, max(10, $request->get_param('per_page') ?: 50));
        $offset = ($page - 1) * $per_page;

        // Get filters
        $post_type = $request->get_param('post_type') ?: 'any';
        $min_score = $request->get_param('min_score');
        $max_score = $request->get_param('max_score');
        $grade = $request->get_param('grade');
        $search = trim((string) $request->get_param('search'));
        $post_status = $request->get_param('post_status'); // optional override
        $pack = sanitize_key((string) $request->get_param('pack')); // optional (1.0.1): sort by a pack's score
        if ('' !== $pack) {
            require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/packs.php';
            if (!Digispot_Audit_Packs::get($pack)) {
                return new WP_Error('digispot_unknown_pack', __('Unknown audit pack.', 'digispot-ai'), array('status' => 400));
            }
        }

        $table_analysis = $wpdb->prefix . 'digispot_seo_analysis';

        // Check if table exists
        $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$table_analysis'") === $table_analysis;

        if (!$table_exists) {
            return rest_ensure_response(array(
                'items' => array(),
                'total' => 0,
                'page' => 1,
                'per_page' => $per_page,
                'pages' => 0,
                'message' => __( 'SEO analysis table does not exist. Please reactivate the plugin.', 'digispot-ai' )
            ));
        }

        // Build WHERE clause - WordPress best practice: use wp_posts.post_type for source of truth
        $where = array(
            "p.post_status = 'publish'",  // WordPress standard: only show published content
            "p.ID IS NOT NULL"             // Ensure post still exists in wp_posts
        );

        if ($post_type !== 'any') {
            $where[] = $wpdb->prepare('p.post_type = %s', $post_type);  // Use wp_posts as source of truth
        }
        if ($min_score !== null) {
            $where[] = $wpdb->prepare('a.overall_score >= %d', $min_score);
        }
        if ($max_score !== null) {
            $where[] = $wpdb->prepare('a.overall_score <= %d', $max_score);
        }
        if ($grade) {
            $where[] = $wpdb->prepare('a.grade = %s', $grade);
        }
        // Server-side search over title/slug so search works across the whole
        // site, not just the rows already fetched into the browser.
        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $where[] = $wpdb->prepare('(p.post_title LIKE %s OR p.post_name LIKE %s)', $like, $like);
        }
        // Optional (1.0.1): only pages with an open issue from one checker, so
        // an issue deep-link filters the list server-side. Same conditions as
        // get_pages_by_issue() so both lists agree on which pages match.
        $checker_id = sanitize_key((string) $request->get_param('checker_id'));
        if ('' !== $checker_id) {
            $issue_severity = (string) $request->get_param('severity');
            $table_issues = $wpdb->prefix . 'digispot_seo_issues';
            $severity_sql = in_array($issue_severity, array('critical', 'warning', 'info'), true)
                ? $wpdb->prepare('i.severity = %s', $issue_severity)
                : "i.severity IN ('critical', 'warning', 'info')";
            $where[] = $wpdb->prepare(
                "EXISTS (SELECT 1 FROM {$table_issues} i WHERE i.post_id = a.post_id AND i.checker_id = %s AND i.score < 90 AND (i.status = 'active' OR i.status IS NULL OR i.status = '') AND {$severity_sql})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name and $severity_sql are prepared/literal.
                $checker_id
            );
        }
        $where_sql = implode(' AND ', $where);

        // Get total count
        $total = $wpdb->get_var("SELECT COUNT(*) FROM $table_analysis a LEFT JOIN {$wpdb->posts} p ON a.post_id = p.ID WHERE $where_sql"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where_sql is implode()'d from $wpdb->prepare() fragments and hardcoded literals only.

        // Get paginated results - WordPress best practice: always filter by post_status
        // 30-day Search Console totals per post (one row per post: several
        // addresses can map to the same post), named as the list reads them.
        $metrics_table = $wpdb->prefix . 'digispot_page_metrics';

        // 1.0.1: optional pack filter -- LEFT JOIN the latest pack score so a
        // caller can sort the list by one pack (e.g. worst readability first).
        // A page never re-audited since the pack-scores table existed simply
        // has no row here (pack_score comes back null), same "not measured"
        // convention as the 4 legacy score columns.
        $pack_table = $wpdb->prefix . 'digispot_seo_pack_scores';
        $pack_join = '';
        $pack_select = '';
        $order_by = 'a.last_analyzed DESC';
        if ('' !== $pack) {
            $pack_join = $wpdb->prepare("LEFT JOIN $pack_table ps ON ps.post_id = a.post_id AND ps.pack = %s", $pack);
            $pack_select = ', ps.score AS pack_score';
            // NULLs (not yet re-audited under the pack model) sort last regardless of engine default.
            $order_by = '(ps.score IS NULL) ASC, ps.score ASC, a.post_id ASC';
        }

        $results = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where_sql/$pack_join are implode()'d from $wpdb->prepare() fragments and hardcoded literals only.
            "SELECT a.*, p.post_title, p.post_status, p.post_date, p.post_name as post_slug, p.post_type,
                    m.gsc_clicks, m.gsc_impressions, m.gsc_clicks / NULLIF(m.gsc_impressions, 0) AS gsc_ctr{$pack_select}
            FROM $table_analysis a
            LEFT JOIN {$wpdb->posts} p ON a.post_id = p.ID
            LEFT JOIN (
                SELECT post_id, SUM(gsc_clicks_30d) AS gsc_clicks, SUM(gsc_impressions_30d) AS gsc_impressions
                FROM $metrics_table GROUP BY post_id
            ) m ON a.post_id = m.post_id
            {$pack_join}
            WHERE $where_sql
            ORDER BY {$order_by}
            LIMIT %d OFFSET %d",
            $per_page,
            $offset
        ), ARRAY_A);

        // Add proper permalink for each result
        foreach ($results as &$result) {
            $result['post_url'] = get_permalink($result['post_id']);
            $result['post_slug'] = $result['post_slug'];
            if ('' !== $pack) {
                $result['pack_score'] = isset($result['pack_score']) && null !== $result['pack_score'] ? (int) $result['pack_score'] : null;
            }
        }

        return rest_ensure_response(array(
            'items' => $results,
            'total' => (int) $total,
            'page' => $page,
            'per_page' => $per_page,
            'pages' => ceil($total / $per_page)
        ));
    }

    /**
     * Aggregate site-wide SEO stats in a single indexed query.
     *
     * Returns the site score (avg), total issues, analyzed/total page counts,
     * and grade buckets (excellent/good/needs-improvement/poor) plus a
     * not-analyzed count. Replaces the client-side reductions in Dashboard.tsx
     * (which were computed over only the first 100 fetched pages and were
     * therefore wrong on large sites). Pages.tsx still reduces client-side and
     * is migrated separately. Uses the existing idx_grade /
     * idx_overall_score / idx_post_type indexes on wp_digispot_seo_analysis.
     *
     * Grade buckets mirror the frontend: score >= 80 excellent, 60-79 good,
     * 40-59 needs-improvement, < 40 poor. not_analyzed = published posts of the
     * requested type that have no analysis row yet.
     */
    public function get_seo_stats($request)
    {
        global $wpdb;

        $post_type = $request->get_param('post_type') ?: 'any';
        $table_analysis = $wpdb->prefix . 'digispot_seo_analysis';

        $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$table_analysis'") === $table_analysis;
        if (!$table_exists) {
            return rest_ensure_response(array(
                'total' => 0, 'analyzed' => 0, 'not_analyzed' => 0,
                'avg_score' => 0, 'total_issues' => 0,
                'excellent' => 0, 'good' => 0, 'needs_improvement' => 0, 'poor' => 0,
            ));
        }

        // The analyzer only handles these types; use the same universe for both
        // the analyzed aggregate and the total below so not_analyzed is exact.
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-async-handler.php';
        $supported_types = Digispot_SEO_Async_Handler::audited_post_types();

        // Analyzed-row aggregates. post_status=publish + post_type constrained to
        // the supported (or requested) types, joined to wp_posts as source of truth.
        $where = array("p.post_status = 'publish'", "p.ID IS NOT NULL");
        if ($post_type !== 'any') {
            $where[] = $wpdb->prepare('p.post_type = %s', $post_type);
        } elseif (!empty($supported_types)) {
            $placeholders = implode(',', array_fill(0, count($supported_types), '%s'));
            $where[] = $wpdb->prepare("p.post_type IN ($placeholders)", array_values($supported_types));
        }
        $where_sql = implode(' AND ', $where);

        $row = $wpdb->get_row( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where_sql is implode()'d from $wpdb->prepare() fragments and hardcoded literals only.
            "SELECT
                COUNT(*) AS analyzed,
                COALESCE(ROUND(AVG(a.overall_score)), 0) AS avg_score,
                COALESCE(SUM(a.total_issues), 0) AS total_issues,
                COALESCE(SUM(a.critical_issues), 0) AS critical_issues,
                SUM(CASE WHEN a.overall_score >= 80 THEN 1 ELSE 0 END) AS excellent,
                SUM(CASE WHEN a.overall_score >= 60 AND a.overall_score < 80 THEN 1 ELSE 0 END) AS good,
                SUM(CASE WHEN a.overall_score >= 40 AND a.overall_score < 60 THEN 1 ELSE 0 END) AS needs_improvement,
                SUM(CASE WHEN a.overall_score < 40 THEN 1 ELSE 0 END) AS poor
             FROM $table_analysis a
             LEFT JOIN {$wpdb->posts} p ON a.post_id = p.ID
             WHERE $where_sql",
            ARRAY_A
        );

        // Total published posts (for not-analyzed = total - analyzed), over the
        // SAME supported-type universe as the analyzed aggregate above — else
        // CPTs the plugin never analyzes (e.g. WooCommerce products) would
        // inflate not_analyzed with an uncleanable count.
        if ($post_type !== 'any') {
            // Only count the requested type if it's one the analyzer supports.
            $types = in_array($post_type, $supported_types, true) ? array($post_type) : array();
        } else {
            $types = array_values($supported_types);
        }
        if (empty($types)) {
            $total_posts = 0;
        } else {
            $placeholders = implode(',', array_fill(0, count($types), '%s'));
            $total_posts = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($placeholders)",
                $types
            ));
        }

        $analyzed = (int) ($row['analyzed'] ?? 0);
        $not_analyzed = max(0, $total_posts - $analyzed);

        return rest_ensure_response(array(
            'total' => $total_posts,
            'analyzed' => $analyzed,
            'not_analyzed' => $not_analyzed,
            'avg_score' => (int) ($row['avg_score'] ?? 0),
            'total_issues' => (int) ($row['total_issues'] ?? 0),
            'critical_issues' => (int) ($row['critical_issues'] ?? 0),
            'excellent' => (int) ($row['excellent'] ?? 0),
            'good' => (int) ($row['good'] ?? 0),
            'needs_improvement' => (int) ($row['needs_improvement'] ?? 0),
            'poor' => (int) ($row['poor'] ?? 0),
        ));
    }

    /**
     * Get SEO queue statistics
     */
    public function get_seo_queue_stats($request)
    {
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-async-handler.php';
        $handler = new Digispot_SEO_Async_Handler();
        $stats = $handler->get_queue_stats();

        return rest_ensure_response($stats);
    }

    /**
     * Process a small batch of queued SEO audit items synchronously.
     *
     * Called by the React frontend on a 3-second polling interval so the admin
     * browser drives queue processing directly.  This makes the audit progress
     * bar move immediately, even on localhost where WP-Cron's loopback HTTP
     * request deadlocks on a single-threaded dev server.
     *
     * On live sites WP-Cron continues to run in parallel; the existing atomic
     * claim SQL prevents double-processing.
     */
    public function process_seo_queue_batch($request)
    {
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-async-handler.php';
        $handler = new Digispot_SEO_Async_Handler();
        $result = $handler->process_batch_sync(3);

        return rest_ensure_response($result);
    }

    /**
     * Stop a running audit: remove the pages still waiting in the queue and
     * return the updated queue stats.
     */
    public function cancel_seo_queue($request)
    {
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-async-handler.php';
        $handler = new Digispot_SEO_Async_Handler();
        $cancelled = $handler->cancel_pending();

        return rest_ensure_response(array(
            'cancelled' => $cancelled,
            'stats'     => $handler->get_queue_stats(),
        ));
    }

    /**
     * Trigger SEO analysis for a post
     */
    public function trigger_seo_analysis($request)
    {
        $post_id = $request->get_param('id');

        if (!get_post($post_id)) {
            return new WP_Error('invalid_post', __( 'Invalid post ID', 'digispot-ai' ), array('status' => 404));
        }

        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-async-handler.php';
        $handler = new Digispot_SEO_Async_Handler();

        // A manual re-audit must run even when the content hash is unchanged
        // (pack toggles, head settings and site changes don't alter it).
        $handler->queue_analysis_from_hook((int) $post_id);

        // Drain promptly rather than waiting for the next visitor's WP-Cron tick.
        if (function_exists('spawn_cron')) {
            spawn_cron();
        }

        return rest_ensure_response(array(
            'success' => true,
            'message' => __( 'SEO analysis queued successfully', 'digispot-ai' )
        ));
    }

    /**
     * Trigger site-wide SEO audit for all posts and pages
     */
    public function trigger_site_audit($request)
    {
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-async-handler.php';

        // "Run site audit" re-scores every page, changed or not (settings,
        // packs and site changes don't alter a page's content). One SQL
        // statement: nothing is loaded per page, so large sites don't run out
        // of memory half-way through.
        $queued_count = Digispot_SEO_Async_Handler::queue_all_published(5);

        // Kick a Site health refresh alongside the per-page queue — a single
        // event so it runs once shortly after this request, not once per
        // queued post. Also covers the "never audited" empty-state case.
        wp_schedule_single_event(time(), 'digispot_site_audit_run', array('site_audit'));

        // Start draining the queue (and the Site health event just scheduled)
        // now instead of waiting for the next visitor to fire WP-Cron. On a
        // low-traffic site this is the difference between "clicked Run Audit
        // and nothing happened" and scores appearing promptly.
        if (function_exists('spawn_cron')) {
            spawn_cron();
        }

        return rest_ensure_response(array(
            'success' => true,
            'message' => __( 'Site-wide SEO audit triggered successfully', 'digispot-ai' ),
            'queued_count' => $queued_count,
            'total_posts' => $queued_count
        ));
    }

    /**
     * Get issues summary - top issues across the site
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response Response object
     */
    public function get_issues_summary($request)
    {
        global $wpdb;

        $table_issues = $wpdb->prefix . 'digispot_seo_issues';

        // Check if table exists
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_issues'") !== $table_issues) {
            return rest_ensure_response(array(
                'issues' => array(),
                'total_affected_pages' => 0
            ));
        }

        // Get summary of issues grouped by checker. Every column it reads is
        // in idx_issue_summary (post_id, status, severity, score, checker_id),
        // so the issue rows themselves (with their LONGTEXT data) are not read.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + fixed identifier; literals only in WHERE.
        $results = $wpdb->get_results("
            SELECT
                i.checker_id,
                SUM(i.severity = 'critical') as critical_rows,
                COUNT(DISTINCT i.post_id) as affected_pages,
                COUNT(DISTINCT IF(i.severity = 'critical', i.post_id, NULL)) as critical_pages,
                MIN(i.score) as min_score,
                AVG(i.score) as avg_score
            FROM {$table_issues} i
            JOIN {$wpdb->posts} p ON i.post_id = p.ID
            WHERE p.post_status = 'publish'
              AND i.severity IN ('critical', 'warning')
              AND i.score < 90
              AND (i.status = 'active' OR i.status IS NULL OR i.status = '')
            GROUP BY i.checker_id
            ORDER BY
                IF(critical_rows > 0, 1, 2),
                affected_pages DESC
            LIMIT 50
        ");

        // Stored name and category per checker: one indexed row each (newest).
        $labels = array();
        if ($results) {
            $parts = array();
            $args = array();
            foreach ($results as $row) {
                $parts[] = "(SELECT checker_id, checker_name, category FROM {$table_issues} WHERE checker_id = %s ORDER BY id DESC LIMIT 1)";
                $args[] = $row->checker_id;
            }
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- prefixed table; values bound below.
            foreach ((array) $wpdb->get_results($wpdb->prepare(implode(' UNION ALL ', $parts), $args)) as $label) {
                $labels[$label->checker_id] = $label;
            }
        }
        foreach ($results as $row) {
            $row->severity = (int) $row->critical_rows > 0 ? 'critical' : 'warning';
            $row->checker_name = isset($labels[$row->checker_id]) ? $labels[$row->checker_id]->checker_name : '';
            $row->category = isset($labels[$row->checker_id]) ? $labels[$row->checker_id]->category : '';
        }

        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-checker-registry.php';
        $registry = Digispot_Checker_Registry::instance();

        $issues = array();
        foreach ($results as $row) {
            $issues[] = array(
                'checker_id' => $row->checker_id,
                'checker_name' => $registry->name_of( $row->checker_id, $row->checker_name ),
                'category' => $row->category,
                'pack' => $registry->pack_of($row->checker_id),
                'severity' => $row->severity,
                'affected_pages' => (int) $row->affected_pages,
                'critical_pages' => (int) $row->critical_pages,
                'min_score' => (int) $row->min_score,
                'avg_score' => round((float) $row->avg_score, 1)
            );
        }

        // Get total affected pages (actionable only — exclude info tips and dismissed issues)
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + fixed identifier; literals only in WHERE.
        $total_affected = $wpdb->get_var("
            SELECT COUNT(DISTINCT i.post_id)
            FROM {$table_issues} i
            JOIN {$wpdb->posts} p ON i.post_id = p.ID
            WHERE p.post_status = 'publish'
              AND i.severity IN ('critical', 'warning')
              AND i.score < 90
              AND (i.status = 'active' OR i.status IS NULL OR i.status = '')
        ");

        return rest_ensure_response(array(
            'issues' => $issues,
            'total_affected_pages' => (int) $total_affected
        ));
    }

    /**
     * Get pages filtered by specific issue
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response Response object
     */
    public function get_pages_by_issue($request)
    {
        global $wpdb;

        $checker_id = $request->get_param('checker_id');
        $severity = $request->get_param('severity');
        $page = max(1, $request->get_param('page') ?: 1);
        $per_page = min(100, max(10, $request->get_param('per_page') ?: 50));
        $offset = ($page - 1) * $per_page;

        if (!$checker_id) {
            return new WP_Error('missing_param', __( 'checker_id parameter is required', 'digispot-ai' ), array('status' => 400));
        }

        $table_issues = $wpdb->prefix . 'digispot_seo_issues';
        $table_analysis = $wpdb->prefix . 'digispot_seo_analysis';

        // Build WHERE clause: only include genuine non-success issues (score < 90) on published posts.
        // Exclude fixed/ignored — those are handled and must not inflate dashboards.
        $where = array(
            $wpdb->prepare('i.checker_id = %s', $checker_id),
            "p.post_status = 'publish'",
            "i.score < 90",
            "(i.status = 'active' OR i.status IS NULL OR i.status = '')"
        );

        if ($severity && in_array($severity, array('critical', 'warning', 'info'), true)) {
            $where[] = $wpdb->prepare('i.severity = %s', $severity);
        } else {
            $where[] = "i.severity IN ('critical', 'warning', 'info')";
        }

        $where_sql = implode(' AND ', $where);

        // Get total count
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where_sql is implode()'d from $wpdb->prepare() fragments and hardcoded literals only.
        $total = $wpdb->get_var("
            SELECT COUNT(DISTINCT i.post_id)
            FROM {$table_issues} i
            JOIN {$wpdb->posts} p ON i.post_id = p.ID
            WHERE {$where_sql}
        ");

        // Get paginated results
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where_sql is implode()'d from $wpdb->prepare() fragments and hardcoded literals only.
        $results = $wpdb->get_results($wpdb->prepare("
            SELECT DISTINCT
                i.post_id,
                i.score as issue_score,
                i.severity,
                i.message,
                i.recommendation,
                i.data as issue_data,
                p.post_title,
                p.post_type,
                p.post_status,
                p.post_date,
                p.post_name as post_slug,
                a.overall_score,
                a.grade
            FROM {$table_issues} i
            JOIN {$wpdb->posts} p ON i.post_id = p.ID
            LEFT JOIN {$table_analysis} a ON i.post_id = a.post_id
            WHERE {$where_sql}
            ORDER BY
                CASE i.severity
                    WHEN 'critical' THEN 1
                    WHEN 'warning' THEN 2
                    ELSE 3
                END,
                i.score ASC
            LIMIT %d OFFSET %d
        ", $per_page, $offset));

        // Additive (1.0.1): so the bulk-fix UI can list a read-only
        // builder page as skipped before ever opening the AI fix modal for
        // it, instead of firing a request that comes back 422.
        $builder_registry = Digispot_Builder_Registry::instance();

        // Prime the post/meta object cache once for the whole page of
        // results (1.0.1) — get_permalink() and for_post()'s meta
        // reads below were each a fresh query per row (N+1 on both posts
        // and postmeta) before this.
        $ids = array_map('intval', wp_list_pluck($results, 'post_id'));
        if ($ids) {
            _prime_post_caches($ids, false, false);
            update_meta_cache('post', $ids);
        }

        $items = array();
        foreach ($results as $row) {
            $issue_data = maybe_unserialize($row->issue_data);
            if (!is_array($issue_data)) {
                $issue_data = array();
            }
            $row_builder = $builder_registry->for_post((int) $row->post_id);
            $items[] = array(
                'id' => (int) $row->post_id,
                'post_id' => (int) $row->post_id,
                'title' => $row->post_title,
                'post_type' => $row->post_type,
                'post_status' => $row->post_status,
                'post_slug' => $row->post_slug,
                'url' => get_permalink($row->post_id),
                'edit_url' => get_edit_post_link($row->post_id, 'raw'),
                'overall_score' => $row->overall_score ? (int) $row->overall_score : 0,
                'grade' => $row->grade ?: 'unanalyzed',
                'issue_score' => (int) $row->issue_score,
                'severity' => $row->severity,
                'message' => $row->message,
                'recommendation' => $row->recommendation,
                'data' => $issue_data,
                'post_date' => $row->post_date,
                'builder' => array(
                    'id' => $row_builder->id(),
                    'label' => $row_builder->label(),
                    'can_write' => $row_builder->can_write(),
                    'readonly_reason' => $row_builder->readonly_reason(),
                ),
            );
        }

        return rest_ensure_response(array(
            'items' => $items,
            'total' => (int) $total,
            'page' => $page,
            'per_page' => $per_page,
            'pages' => ceil($total / $per_page)
        ));
    }

    /**
     * Export SEO data as CSV
     *
     * @param WP_REST_Request $request Request object
     */
    public function export_seo_data($request)
    {
        global $wpdb;

        $filter = $request->get_param('filter') ?: 'all';
        $post_type = $request->get_param('post_type') ?: 'any';

        $table_analysis = $wpdb->prefix . 'digispot_seo_analysis';

        // Build WHERE clause
        $where = array("p.post_status = 'publish'");

        if ($post_type !== 'any') {
            $where[] = $wpdb->prepare('p.post_type = %s', $post_type);
        }

        if ($filter === 'poor') {
            // Include legacy grade labels (average/critical) from older analyzer versions.
            $where[] = "a.grade IN ('poor', 'critical', 'needs_improvement', 'average')";
        } elseif ($filter === 'critical_issues') {
            $where[] = 'a.critical_issues > 0';
        }

        $where_sql = implode(' AND ', $where);

        // Query data
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where_sql is implode()'d from $wpdb->prepare() fragments and hardcoded literals only.
        $results = $wpdb->get_results("
            SELECT
                a.post_id,
                p.post_title,
                p.post_type,
                p.guid as url,
                a.overall_score,
                a.meta_score,
                a.content_score,
                a.technical_score,
                a.readability_score,
                a.grade,
                a.total_issues,
                a.critical_issues,
                a.warning_issues,
                pm1.meta_value as meta_title,
                pm2.meta_value as meta_description,
                pm3.meta_value as focus_keyword
            FROM {$wpdb->posts} p
            LEFT JOIN {$table_analysis} a ON p.ID = a.post_id
            LEFT JOIN {$wpdb->postmeta} pm1 ON p.ID = pm1.post_id AND pm1.meta_key = '_digispot_meta_title'
            LEFT JOIN {$wpdb->postmeta} pm2 ON p.ID = pm2.post_id AND pm2.meta_key = '_digispot_meta_description'
            LEFT JOIN {$wpdb->postmeta} pm3 ON p.ID = pm3.post_id AND pm3.meta_key = '_digispot_focus_keyword'
            WHERE {$where_sql}
            ORDER BY a.overall_score ASC
        ");

        // Set CSV headers
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="digispot-seo-export-' . date('Y-m-d') . '.csv"');
        header('Pragma: no-cache');
        header('Expires: 0');

        // Output CSV
        $output = fopen('php://output', 'w');

        // CSV headers
        fputcsv($output, array(
            'Post ID',
            'Title',
            'Post Type',
            'URL',
            'SEO Score',
            'Meta Score',
            'Content Score',
            'Technical Score',
            'Readability Score',
            'Grade',
            'Total Issues',
            'Critical Issues',
            'Warning Issues',
            'Meta Title',
            'Meta Description',
            'Focus Keyword'
        ));

        // CSV rows
        foreach ($results as $row) {
            fputcsv($output, array(
                $row->post_id,
                $row->post_title,
                $row->post_type,
                $row->url,
                $row->overall_score ?: '—',
                $row->meta_score ?: '—',
                $row->content_score ?: '—',
                $row->technical_score ?: '—',
                $row->readability_score ?: '—',
                $row->grade ?: 'unanalyzed',
                $row->total_issues ?: 0,
                $row->critical_issues ?: 0,
                $row->warning_issues ?: 0,
                $row->meta_title ?: '',
                $row->meta_description ?: '',
                $row->focus_keyword ?: ''
            ));
        }

        fclose($output);
        exit;
    }

    /**
     * Get analysis runs list
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response Response object
     */
    public function get_analysis_runs($request)
    {
        $page = $request->get_param('page') ?: 1;
        $per_page = $request->get_param('per_page') ?: 20;

        $runs = Digispot_SEO_Run_Manager::get_runs($page, $per_page);
        $total = Digispot_SEO_Run_Manager::get_run_count();

        return rest_ensure_response(array(
            'runs' => $runs,
            'total' => $total,
            'page' => $page,
            'per_page' => $per_page,
            'total_pages' => ceil($total / $per_page)
        ));
    }

    /**
     * Get run details
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response Response object
     */
    public function get_run_details($request)
    {
        $run_id = $request['run_id'];

        $run = Digispot_SEO_Run_Manager::get_run($run_id);

        if (!$run) {
            return new WP_Error('run_not_found', __( 'Run not found', 'digispot-ai' ), array('status' => 404));
        }

        // Get history for this run
        $history = Digispot_SEO_History_Manager::get_run_history($run_id);

        return rest_ensure_response(array(
            'run' => $run,
            'history' => $history
        ));
    }

    /**
     * Get post history/trends
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response Response object
     */
    public function get_post_history($request)
    {
        $post_id = $request['post_id'];
        $days = $request->get_param('days') ?: 30;
        $limit = $request->get_param('limit') ?: 10;

        $trends = Digispot_SEO_History_Manager::get_post_trends($post_id, $days);
        $history = Digispot_SEO_History_Manager::get_post_history($post_id, $limit);

        return rest_ensure_response(array(
            'post_id' => $post_id,
            'trends' => $trends,
            'history' => $history
        ));
    }

    /**
     * Mark issue as fixed manually
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response Response object
     */
    public function mark_issue_fixed($request)
    {
        global $wpdb;

        $issue_id = $request['issue_id'];
        $user_id = get_current_user_id();

        $table = $wpdb->prefix . 'digispot_seo_issues';

        $result = $wpdb->update(
            $table,
            array(
                'fixed_manually' => 1,
                'fixed_by' => $user_id,
                'fixed_at' => current_time('mysql'),
                'status' => 'fixed'
            ),
            array('id' => $issue_id),
            array('%d', '%d', '%s', '%s'),
            array('%d')
        );

        if ($result === false) {
            return new WP_Error('update_failed', __( 'Failed to mark issue as fixed', 'digispot-ai' ), array('status' => 400));
        }

        // Bust analysis cache so the next fetch reflects the new status.
        $post_id = (int) $wpdb->get_var($wpdb->prepare("SELECT post_id FROM $table WHERE id = %d", $issue_id));
        if ($post_id) {
            $analyzer_file = DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-analyzer.php';
            if (file_exists($analyzer_file)) {
                require_once $analyzer_file;
            }
            if (class_exists('Digispot_SEO_Analyzer')) {
                Digispot_SEO_Analyzer::recount_post_issue_counts($post_id);
            } else {
                delete_transient("digispot_seo_{$post_id}");
            }
        }

        return rest_ensure_response(array(
            'success' => true,
            'message' => __( 'Issue marked as fixed', 'digispot-ai' )
        ));
    }

    /**
     * Mark issue as ignored
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response Response object
     */
    public function ignore_issue($request)
    {
        global $wpdb;

        $issue_id = $request['issue_id'];
        $reason = $request->get_param('reason') ?: '';
        $user_id = get_current_user_id();

        $table = $wpdb->prefix . 'digispot_seo_issues';

        $result = $wpdb->update(
            $table,
            array(
                'ignored' => 1,
                'ignore_reason' => $reason,
                'fixed_by' => $user_id,
                'fixed_at' => current_time('mysql'),
                'status' => 'ignored'
            ),
            array('id' => $issue_id),
            array('%d', '%s', '%d', '%s', '%s'),
            array('%d')
        );

        if ($result === false) {
            return new WP_Error('update_failed', __( 'Failed to ignore issue', 'digispot-ai' ), array('status' => 400));
        }

        // Bust analysis cache so the next fetch reflects the new status.
        $post_id = (int) $wpdb->get_var($wpdb->prepare("SELECT post_id FROM $table WHERE id = %d", $issue_id));
        if ($post_id) {
            $analyzer_file = DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-analyzer.php';
            if (file_exists($analyzer_file)) {
                require_once $analyzer_file;
            }
            if (class_exists('Digispot_SEO_Analyzer')) {
                Digispot_SEO_Analyzer::recount_post_issue_counts($post_id);
            } else {
                delete_transient("digispot_seo_{$post_id}");
            }
        }

        return rest_ensure_response(array(
            'success' => true,
            'message' => __( 'Issue ignored', 'digispot-ai' )
        ));
    }

    /**
     * Get recently fixed issues
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response Response object
     */
    public function get_recently_fixed_issues($request)
    {
        global $wpdb;

        $days = $request->get_param('days') ?: 7;
        $limit = $request->get_param('limit') ?: 50;

        $table_issues = $wpdb->prefix . 'digispot_seo_issues';
        $table_posts = $wpdb->posts;

        $results = $wpdb->get_results(
            $wpdb->prepare("
                SELECT
                    i.*,
                    p.post_title,
                    p.post_type,
                    u.display_name as fixed_by_name
                FROM {$table_issues} i
                INNER JOIN {$table_posts} p ON i.post_id = p.ID
                LEFT JOIN {$wpdb->users} u ON i.fixed_by = u.ID
                WHERE (i.status = 'fixed' OR i.fixed_manually = 1)
                  AND p.post_status NOT IN ('trash', 'auto-draft')
                  AND (i.fixed_at IS NULL OR i.fixed_at >= %s)
                ORDER BY COALESCE(i.fixed_at, i.updated_at, i.created_at) DESC
                LIMIT %d
            ", wp_date('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS), $limit), // fixed_at is site time, not the database clock.
            ARRAY_A
        );

        // Unserialize data field
        foreach ($results as &$result) {
            if (!empty($result['data'])) {
                $result['data'] = maybe_unserialize($result['data']);
            }
        }

        return rest_ensure_response(array(
            'issues' => $results,
            'count' => count($results)
        ));
    }

    /**
     * AI content generation endpoint
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response Response object
     */
    public function ai_generate_content($request)
    {
        $post_id = $request->get_param('post_id');
        $field = $request->get_param('field');
        $context = $request->get_param('context') ?: array();

        if (!$post_id || !$field) {
            return new WP_Error('missing_params', __( 'post_id and field are required', 'digispot-ai' ), array('status' => 400));
        }

        if (!get_post($post_id)) {
            return new WP_Error('invalid_post', __( 'Invalid post ID', 'digispot-ai' ), array('status' => 404));
        }

        // Output is written to this post's meta and may quote its content.
        if (!Digispot_Role_Manager::can_edit_post_seo((int) $post_id)) {
            return new WP_Error('forbidden', __( 'You are not allowed to edit this post.', 'digispot-ai' ), array('status' => 403));
        }

        // Load AI generator
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-ai-generator.php';
        $generator = new Digispot_AI_Generator();

        // Generate content
        $result = $generator->generate($post_id, $field, $context);

        if (!$result['success']) {
            return new WP_Error('generation_failed', $result['error'], array('status' => 400));
        }

        return rest_ensure_response(array(
            'success' => true,
            'generated_value' => $result['value'],
            'method' => $result['method']
        ));
    }

    /**
     * Google OAuth REST API Callbacks
     */

    /**
     * Get Google OAuth authorization URL
     */
    public function get_google_auth_url($request)
    {
        $service = $request['service'];
        $google_oauth = digispot_init_google_oauth();

        $auth_url = $google_oauth->get_auth_url($service);

        if (is_wp_error($auth_url)) {
            return new WP_Error('auth_url_failed', $auth_url->get_error_message(), array('status' => 400));
        }

        return rest_ensure_response(array(
            'success' => true,
            'auth_url' => $auth_url
        ));
    }

    /**
     * Handle OAuth callback
     */
    public function handle_google_callback($request)
    {
        $code = $request->get_param('code');
        $state = $request->get_param('state');
        $service = $request->get_param('service');

        if ((!$code || !$state || !$service) && $request->get_json_params()) {
            $json = $request->get_json_params();
            $code = $code ?: ($json['code'] ?? null);
            $state = $state ?: ($json['state'] ?? null);
            $service = $service ?: ($json['service'] ?? null);
        }

        if (!$code || !$state || !$service) {
            return new WP_Error('missing_params', __( 'Missing required parameters', 'digispot-ai' ), array('status' => 400));
        }

        $google_oauth = digispot_init_google_oauth();
        $result = $google_oauth->handle_callback($service, $code, $state);

        if (is_wp_error($result)) {
            return new WP_Error('callback_failed', $result->get_error_message(), array('status' => 400));
        }

        return rest_ensure_response(array(
            'success' => true,
            'message' => __( 'Connected successfully', 'digispot-ai' )
        ));
    }

    /**
     * Get Google service connection status
     */
    public function get_google_connection_status($request)
    {
        $service = $request['service'];
        $google_oauth = digispot_init_google_oauth();

        $status = $google_oauth->get_connection_status($service);

        return rest_ensure_response(array(
            'connected' => !empty($status),
            // A connection can exist but have a dead refresh_token (revoked
            // in the user's Google Account, or expired from disuse) — the
            // admin UI shows Reconnect instead of treating this as healthy.
            'needs_reconnect' => !empty($status) && !empty($status['needs_reconnect']),
            'status' => $status
        ));
    }

    /**
     * Get all Google services connection status
     */
    public function get_all_google_connection_status($request)
    {
        $google_oauth = digispot_init_google_oauth();

        $gsc_status = $google_oauth->get_connection_status('gsc');
        $analytics_status = $google_oauth->get_connection_status('analytics');
        $gbp_status = $google_oauth->get_connection_status('gbp');

        return rest_ensure_response(array(
            // Header / dashboard / Connections: green only after a matching
            // property is selected. OAuth-without-property is setup on Performance.
            'gsc' => $this->google_metrics_ready($gsc_status),
            'analytics' => $this->google_metrics_ready($analytics_status),
            'gbp' => $this->google_metrics_ready($gbp_status),
            'gsc_oauth' => !empty($gsc_status),
            'analytics_oauth' => !empty($analytics_status),
            'gbp_oauth' => !empty($gbp_status),
            'gsc_needs_reconnect' => !empty($gsc_status) && !empty($gsc_status['needs_reconnect']),
            'analytics_needs_reconnect' => !empty($analytics_status) && !empty($analytics_status['needs_reconnect']),
            'gbp_needs_reconnect' => !empty($gbp_status) && !empty($gbp_status['needs_reconnect'])
        ));
    }

    /**
     * True when Google OAuth is healthy and a property/location is selected
     * for this WordPress site. Used by header/dashboard — not the picker.
     */
    private function google_metrics_ready($status)
    {
        if (empty($status) || !is_array($status)) {
            return false;
        }
        if (!empty($status['needs_reconnect'])) {
            return false;
        }
        $property = isset($status['selected_property']) ? trim((string) $status['selected_property']) : '';
        return $property !== '';
    }

    /**
     * Disconnect Google service
     */
    public function disconnect_google_service($request)
    {
        $service = $request['service'];
        $allowed = array('gsc', 'analytics', 'gbp');
        if (! in_array($service, $allowed, true)) {
            return new WP_Error('invalid_service', __( 'Unknown Google service', 'digispot-ai' ), array('status' => 400));
        }

        $google_oauth = digispot_init_google_oauth();
        $google_oauth->disconnect($service);

        return rest_ensure_response(array(
            'success' => true,
            'message' => __( 'Disconnected successfully', 'digispot-ai' )
        ));
    }

    /**
     * Get GSC properties
     */
    public function get_gsc_properties($request)
    {
        $google_oauth = digispot_init_google_oauth();
        $result = $google_oauth->get_gsc_properties_for_this_site();

        if (is_wp_error($result)) {
            return new WP_Error('gsc_failed', $result->get_error_message(), array('status' => 400));
        }

        return rest_ensure_response(array(
            'success'            => true,
            'properties'         => $result['properties'],
            'unmatched_count'    => $result['unmatched_count'],
            'unverified'         => $result['unverified'],
            'site_host'          => $result['site_host'],
            'selected_property'  => $result['selected_property'],
        ));
    }

    /**
     * Get GSC data
     */
    public function get_gsc_data($request)
    {
        $start_date = $request->get_param('start_date');
        $end_date = $request->get_param('end_date');
        $dimensions = $request->get_param('dimensions') ?: ['page'];

        $google_oauth = digispot_init_google_oauth();
        $data = $google_oauth->get_search_console_data($start_date, $end_date, $dimensions);

        if (is_wp_error($data)) {
            return new WP_Error('gsc_data_failed', $data->get_error_message(), array('status' => 400));
        }

        return rest_ensure_response(array(
            'success' => true,
            'data' => $data
        ));
    }

    /**
     * Save selected GSC property
     */
    public function save_gsc_property($request)
    {
        $property = $request->get_param('property');

        if (!$property) {
            return new WP_Error('missing_property', __( 'Property URL is required', 'digispot-ai' ), array('status' => 400));
        }

        $google_oauth = digispot_init_google_oauth();
        if (! $google_oauth->gsc_property_matches_this_site($property)) {
            $host = Digispot_Google_OAuth::wordpress_site_host_label();
            return new WP_Error(
                'property_site_mismatch',
                sprintf(
                    'That Search Console property is not this WordPress site (%s). Connect a Google account that has access to this site in Search Console.',
                    $host
                ),
                array('status' => 400)
            );
        }

        $google_oauth->save_selected_property('gsc', $property);

        // Property selection is the real "connect" moment — fire a full sync
        // in the background now instead of waiting for the next staggered
        // cron window (today: 6h, 30d/countries: next 3am).
        if (!wp_next_scheduled('digispot_full_sync_gsc')) {
            wp_schedule_single_event(time(), 'digispot_full_sync_gsc');
        }

        return rest_ensure_response(array(
            'success' => true,
            'message' => __( 'Property saved successfully', 'digispot-ai' )
        ));
    }

    /**
     * Get Analytics properties
     */
    public function get_analytics_properties($request)
    {
        $google_oauth = digispot_init_google_oauth();
        $result = $google_oauth->get_analytics_properties_for_this_site();

        if (is_wp_error($result)) {
            return new WP_Error('analytics_failed', $result->get_error_message(), array('status' => 400));
        }

        return rest_ensure_response(array(
            'success'           => true,
            'properties'        => $result['properties'],
            'unmatched_count'   => $result['unmatched_count'],
            'site_host'         => $result['site_host'],
            'selected_property' => $result['selected_property'],
        ));
    }

    /**
     * Get Analytics data
     */
    public function get_analytics_data($request)
    {
        $property_id = $request->get_param('property_id');
        $start_date = $request->get_param('start_date');
        $end_date = $request->get_param('end_date');

        $google_oauth = digispot_init_google_oauth();
        $data = $google_oauth->get_analytics_data($property_id, null, null, $start_date, $end_date);

        if (is_wp_error($data)) {
            return new WP_Error('analytics_data_failed', $data->get_error_message(), array('status' => 400));
        }

        return rest_ensure_response($data);
    }

    /**
     * Save selected Analytics property
     */
    public function save_analytics_property($request)
    {
        $property = $request->get_param('property');

        if (!$property) {
            return new WP_Error('missing_property', __( 'Property ID is required', 'digispot-ai' ), array('status' => 400));
        }

        $google_oauth = digispot_init_google_oauth();
        if (! $google_oauth->ga4_property_matches_this_site($property)) {
            $host = Digispot_Google_OAuth::wordpress_site_host_label();
            return new WP_Error(
                'property_site_mismatch',
                sprintf(
                    'That Analytics property is not this WordPress site (%s). Connect a Google account that has access to this site in Google Analytics.',
                    $host
                ),
                array('status' => 400)
            );
        }

        $google_oauth->save_selected_property('analytics', $property);

        // Property selection is the real "connect" moment — fire a full sync
        // in the background now instead of waiting for the next staggered
        // cron window.
        if (!wp_next_scheduled('digispot_full_sync_ga4')) {
            wp_schedule_single_event(time(), 'digispot_full_sync_ga4');
        }

        return rest_ensure_response(array(
            'success' => true,
            'message' => __( 'Property saved successfully', 'digispot-ai' )
        ));
    }

    /**
     * Get GBP accounts
     */
    public function get_gbp_accounts($request)
    {
        $google_oauth = digispot_init_google_oauth();
        $accounts = $google_oauth->get_gbp_accounts();

        if (is_wp_error($accounts)) {
            return new WP_Error('gbp_failed', $accounts->get_error_message(), array('status' => 400));
        }

        return rest_ensure_response(array(
            'success' => true,
            'accounts' => $accounts
        ));
    }

    /**
     * Get GBP locations
     */
    public function get_gbp_locations($request)
    {
        $account_name = $request->get_param('account_name');

        if (!$account_name) {
            return new WP_Error('missing_account', __( 'Account name is required', 'digispot-ai' ), array('status' => 400));
        }

        $google_oauth = digispot_init_google_oauth();
        $locations = $google_oauth->get_gbp_locations($account_name);

        if (is_wp_error($locations)) {
            return new WP_Error('gbp_locations_failed', $locations->get_error_message(), array('status' => 400));
        }

        return rest_ensure_response(array(
            'success' => true,
            'locations' => $locations
        ));
    }

    /**
     * Get GBP insights
     */
    public function get_gbp_insights($request)
    {
        $location_name = $request->get_param('location_name');
        $start_date = $request->get_param('start_date');
        $end_date = $request->get_param('end_date');

        if (!$location_name) {
            return new WP_Error('missing_location', __( 'Location name is required', 'digispot-ai' ), array('status' => 400));
        }

        $google_oauth = digispot_init_google_oauth();
        $insights = $google_oauth->get_gbp_insights($location_name, null, $start_date, $end_date);

        if (is_wp_error($insights)) {
            return new WP_Error('gbp_insights_failed', $insights->get_error_message(), array('status' => 400));
        }

        return rest_ensure_response(array(
            'success' => true,
            'insights' => $insights
        ));
    }

    /**
     * Save selected GBP location
     */
    public function save_gbp_location($request)
    {
        $location = $request->get_param('location');

        if (!$location) {
            return new WP_Error('missing_location', __( 'Location name is required', 'digispot-ai' ), array('status' => 400));
        }

        $google_oauth = digispot_init_google_oauth();
        $google_oauth->save_selected_property('gbp', $location);

        return rest_ensure_response(array(
            'success' => true,
            'message' => __( 'Location saved successfully', 'digispot-ai' )
        ));
    }

    /**
     * Initialize SEO audit system
     */
    private function init_seo_audit()
    {
        // Load audit classes
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-database-installer.php';
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-async-handler.php';
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-checker-base.php';
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-analyzer.php';
        // Content tab facts, recorded by analyze_post() and backfilled by cron.
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/content/class-content-facts.php';

        // Version-gated ensure-schema: activation doesn't fire on a
        // WordPress.org auto-update, so this is what actually brings an
        // updating site's schema current (dbDelta is idempotent — a fast
        // no-op once digispot_seo_db_version matches).
        Digispot_SEO_Database_Installer::ensure_schema();

        // Initialize async handler
        new Digispot_SEO_Async_Handler();

        Digispot_Content_Facts::init();

        // Optional email alert on a new critical Site health finding (off by default).
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-site-alerts.php';
        Digispot_Site_Alerts::init();

        // Posts/Pages list columns, dialogs, bulk actions and the bulk SEO editor
        Digispot_List_Table::boot_bulk_editor();

        // Initialize SEO metabox for post edit screen
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-seo-metabox.php';
        new Digispot_SEO_Metabox();

        // Add custom cron interval for queue processing
        add_filter('cron_schedules', array($this, 'add_seo_cron_interval'));
    }

    /**
     * Add custom cron interval for SEO queue processing
     */
    public function add_seo_cron_interval($schedules)
    {
        $schedules['every_minute'] = array(
            'interval' => 60,
            'display' => did_action('after_setup_theme') ? __('Every Minute', 'digispot-ai') : 'Every Minute',
        );
        return $schedules;
    }

    private function setup_cleanup_hooks()
    {
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-database-manager.php';

        // Wire up cleanup actions to cron jobs
        add_action('digispot_cleanup_seo_queue', array('Digispot_Database_Manager', 'cleanup_seo_queue'));
        add_action('digispot_cleanup_api_logs', array('Digispot_Database_Manager', 'cleanup_api_logs'));
        add_action('digispot_cleanup_sync_jobs', array('Digispot_Database_Manager', 'cleanup_sync_jobs'));
        add_action('digispot_cleanup_old_snapshots', array('Digispot_Database_Manager', 'cleanup_old_snapshots'));
        add_action('digispot_cleanup_caches', array('Digispot_Database_Manager', 'cleanup_caches'));
    }
}