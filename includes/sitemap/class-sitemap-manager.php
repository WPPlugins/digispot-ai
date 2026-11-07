<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Digispot Sitemap Manager
 * 
 * Handles all sitemap generation hooks and logic to decouple from the core class.
 */

class Digispot_Sitemap_Manager {

    /**
     * Initialize the sitemap manager hooks.
     */
    public function init() {
        // Disable WordPress default sitemap when our sitemap module is active.
        add_filter('wp_sitemaps_enabled', array($this, 'disable_wp_sitemaps'));
        add_action('init', array($this, 'digispot_redirect_sitemap'), 1);

        // One-time sitemap generation after activation
        add_action('wp_loaded', array($this, 'check_and_generate_sitemap'), 10);

        // Debounced rebuild (scheduled by schedule_sitemap_regeneration()).
        add_action(self::CRON_HOOK, array($this, 'execute_sitemap_regeneration'));

        // Content change hooks
        add_action('save_post', array($this, 'regenerate_sitemap_on_content_change'), 10, 1);
        add_action('before_delete_post', array($this, 'regenerate_sitemap_on_delete'), 10, 2);
        add_action('wp_trash_post', array($this, 'regenerate_sitemap_on_content_change'), 10, 1);
        add_action('untrash_post', array($this, 'regenerate_sitemap_on_content_change'), 10, 1);
        add_action('post_updated', array($this, 'regenerate_sitemap_on_content_change'), 10, 1);
        // Noindex or a canonical set without saving the post (SEO panel, Quick/Bulk edit, agents).
        add_action('added_post_meta', array($this, 'regenerate_sitemap_on_indexing_meta'), 10, 3);
        add_action('updated_post_meta', array($this, 'regenerate_sitemap_on_indexing_meta'), 10, 3);
        add_action('deleted_post_meta', array($this, 'regenerate_sitemap_on_indexing_meta'), 10, 3);

        // Settings change hooks
        add_action('update_option_digispot_links_per_sitemap', array($this, 'regenerate_sitemap_on_settings_change'), 10, 3);
        add_action('update_option_digispot_include_images', array($this, 'regenerate_sitemap_on_settings_change'), 10, 3);
        add_action('update_option_digispot_include_featured_images', array($this, 'regenerate_sitemap_on_settings_change'), 10, 3);
        add_action('update_option_digispot_exclude_posts', array($this, 'regenerate_sitemap_on_settings_change'), 10, 3);
        add_action('update_option_digispot_include_posts', array($this, 'regenerate_sitemap_on_settings_change'), 10, 3);
        add_action('update_option_digispot_include_pages', array($this, 'regenerate_sitemap_on_settings_change'), 10, 3);
        add_action('update_option_digispot_include_products', array($this, 'regenerate_sitemap_on_settings_change'), 10, 3);
        add_action('update_option_digispot_include_local_sitemap', array($this, 'regenerate_sitemap_on_settings_change'), 10, 3);
        add_action('update_option_digispot_include_categories', array($this, 'regenerate_sitemap_on_settings_change'), 10, 3);
        add_action('update_option_digispot_include_tags', array($this, 'regenerate_sitemap_on_settings_change'), 10, 3);
        add_action('update_option_digispot_include_product_categories', array($this, 'regenerate_sitemap_on_settings_change'), 10, 3);
        add_action('update_option_digispot_include_product_tags', array($this, 'regenerate_sitemap_on_settings_change'), 10, 3);

        // Custom hook for bulk settings updates (triggered from our REST API)
        add_action('digispot_ai_settings_updated', array($this, 'regenerate_sitemap_on_bulk_settings_change'), 10, 1);

        // Local SEO data change hook
        add_action('digispot_local_seo_data_updated', array($this, 'regenerate_sitemap_on_local_seo_change'), 10);

        // Taxonomy term change hooks
        add_action('created_term', array($this, 'regenerate_sitemap_on_taxonomy_change'), 10, 3);
        add_action('edited_term', array($this, 'regenerate_sitemap_on_taxonomy_change'), 10, 3);
        add_action('delete_term', array($this, 'regenerate_sitemap_on_taxonomy_change'), 10, 4);
    }

    /**
     * Check if WooCommerce is active
     */
    private function is_woocommerce_active() {
        return class_exists('WooCommerce');
    }

    /**
     * Check if sitemap needs to be generated and do it after WordPress is fully loaded
     */
    public function check_and_generate_sitemap()
    {
        // Background work only: front-end page views never read these flags.
        if (!is_admin() && !wp_doing_cron()) {
            return;
        }

        // Only generate if the flag is set (i.e., after plugin activation)
        if (get_option('digispot_ai_generate_sitemap_on_load', false)) {
            // Remove the flag to prevent running again
            delete_option('digispot_ai_generate_sitemap_on_load');

            // Now generate the sitemap when WordPress and REST API are ready
            $sitemap_generator = new Digispot_Sitemap_Generator();
            $sitemap_generator->digispot_generate_custom_sitemaps();
        }

        // Sitemaps written before the stylesheet existed (1.0.0) or with an
        // older one get rebuilt, off the front end. The generator records the
        // version only after a clean full rebuild; a failed one retries at most hourly.
        if (get_option('digispot_sitemap_style_version') !== Digispot_Sitemap_Stylesheet::VERSION
            && !get_transient('digispot_sitemap_style_retry')) {
            set_transient('digispot_sitemap_style_retry', 1, HOUR_IN_SECONDS);
            $this->schedule_sitemap_regeneration('stylesheet', null);
        }

        // WP-Cron not running (DISABLE_WP_CRON without a system cron): a rebuild
        // overdue by 10 minutes runs after an admin page has been sent instead.
        $due = wp_next_scheduled(self::CRON_HOOK);
        if (is_admin() && !wp_doing_ajax() && $due && $due < time() - 10 * MINUTE_IN_SECONDS) {
            wp_unschedule_event($due, self::CRON_HOOK);
            add_action('shutdown', array($this, 'execute_sitemap_regeneration'), 5);
        }
    }

    public function disable_wp_sitemaps()
    {
        return false;
    }

    public function digispot_redirect_sitemap()
    {
        // Another SEO plugin owns the head: /sitemap.xml and the index stay its own.
        if (class_exists('Digispot_Head_Manager') && !Digispot_Head_Manager::owns_head()) {
            return;
        }
        $request_uri  = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        $current_path = wp_parse_url($request_uri, PHP_URL_PATH);
        if (!is_string($current_path)) {
            return;
        }

        $upload_base = digispot_ai_sitemap_url();

        // Canonical pretty paths → generated files in uploads/digispot-ai/sitemap/.
        $map = array(
            '/sitemap.xml'       => 'sitemap.xml',
            '/sitemap_index.xml' => 'sitemap.xml',
            '/sitemap-index.xml' => 'sitemap.xml',
        );

        if (isset($map[$current_path])) {
            // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- target is this site's uploads URL, which may live on an offload/CDN host.
            wp_redirect($upload_base . $map[$current_path], 301);
            exit;
        }

        // /posts-sitemap.xml, /pages-sitemap.xml, etc. → matching upload file if present.
        if (preg_match('#^/([a-z0-9-]+-sitemap(?:-\d+)?\.xml)$#', $current_path, $m)) {
            $candidate = digispot_ai_sitemap_dir() . $m[1];
            if (is_readable($candidate)) {
                // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- target is this site's uploads URL, which may live on an offload/CDN host.
                wp_redirect($upload_base . $m[1], 301);
                exit;
            }
        }
    }

    /**
     * Regenerate sitemap when content changes
     */
    public function regenerate_sitemap_on_content_change($post_id)
    {
        // Skip if this is an autosave or revision
        if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
            return;
        }

        // Skip if post type is not public
        $post_type = get_post_type($post_id);
        if (!$post_type || !is_post_type_viewable($post_type)) {
            return;
        }

        // Check if this post type is enabled in sitemap settings
        $is_relevant_for_sitemap = false;

        switch ($post_type) {
            case 'post':
                $is_relevant_for_sitemap = filter_var(get_option('digispot_include_posts', true), FILTER_VALIDATE_BOOLEAN);
                break;
            case 'page':
                $is_relevant_for_sitemap = filter_var(get_option('digispot_include_pages', true), FILTER_VALIDATE_BOOLEAN);
                break;
            case 'product':
                $is_relevant_for_sitemap = $this->is_woocommerce_active() && filter_var(get_option('digispot_include_products', true), FILTER_VALIDATE_BOOLEAN);
                break;
            default:
                // Custom post types are listed with posts.
                $is_relevant_for_sitemap = in_array($post_type, Digispot_Sitemap_Generator::custom_post_types(), true)
                    && filter_var(get_option('digispot_include_posts', true), FILTER_VALIDATE_BOOLEAN);
                break;
        }

        if (!$is_relevant_for_sitemap) {
            Digispot_Logger::debug( "Digispot AI: Post type '{$post_type}' not enabled in sitemap settings, skipping regeneration" );
            return;
        }

        // Get current and previous post status
        $current_status = get_post_status($post_id);
        $previous_status = get_post_meta($post_id, '_previous_status', true);

        // Update the previous status for next time
        update_post_meta($post_id, '_previous_status', $current_status);

        // Regenerate if:
        // 1. Post is currently published
        // 2. Post was previously published (to remove from sitemap)
        // 3. Post status changed from published to unpublished or vice versa
        if (
            $current_status === 'publish' ||
            $previous_status === 'publish' ||
            ($current_status !== $previous_status && ($current_status === 'publish' || $previous_status === 'publish'))
        ) {

            Digispot_Logger::debug( "Digispot AI: Content change detected for {$post_type} ID {$post_id} (status: {$current_status}, previous: {$previous_status}). Regenerating sitemap..." );
            // Full regeneration — selective index rebuild previously dropped other
            // child sitemaps (e.g. posts) when only a page was saved.
            $this->schedule_sitemap_regeneration('content_change', null);
        }
    }

    /**
     * A page's robots or canonical meta changed: whether it belongs in the
     * sitemap may have changed too.
     *
     * @param int|int[] $meta_id   Meta id(s).
     * @param int       $object_id Post id.
     * @param string    $meta_key  Meta key.
     */
    public function regenerate_sitemap_on_indexing_meta($meta_id, $object_id, $meta_key)
    {
        if (in_array($meta_key, array('_digispot_meta_robots', '_digispot_canonical_url'), true)) {
            $this->regenerate_sitemap_on_content_change((int) $object_id);
        }
    }

    /**
     * Regenerate sitemap when post is permanently deleted
     * Uses before_delete_post hook to access post data before deletion
     *
     * @param int $post_id Post ID
     * @param WP_Post $post Post object (available before deletion)
     */
    public function regenerate_sitemap_on_delete($post_id, $post)
    {
        // Skip if this is an autosave or revision
        if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
            return;
        }

        // Get post type and status from the post object (still available before deletion)
        $post_type = $post->post_type;
        $post_status = $post->post_status;

        // Skip if post type is not public
        if (!is_post_type_viewable($post_type)) {
            return;
        }

        // Check if this post type is enabled in sitemap settings
        $is_relevant_for_sitemap = false;

        switch ($post_type) {
            case 'post':
                $is_relevant_for_sitemap = filter_var(get_option('digispot_include_posts', true), FILTER_VALIDATE_BOOLEAN);
                break;
            case 'page':
                $is_relevant_for_sitemap = filter_var(get_option('digispot_include_pages', true), FILTER_VALIDATE_BOOLEAN);
                break;
            case 'product':
                $is_relevant_for_sitemap = $this->is_woocommerce_active() && filter_var(get_option('digispot_include_products', true), FILTER_VALIDATE_BOOLEAN);
                break;
            default:
                // Custom post types are listed with posts.
                $is_relevant_for_sitemap = in_array($post_type, Digispot_Sitemap_Generator::custom_post_types(), true)
                    && filter_var(get_option('digispot_include_posts', true), FILTER_VALIDATE_BOOLEAN);
                break;
        }

        if (!$is_relevant_for_sitemap) {
            Digispot_Logger::debug( "Digispot AI: Post type '{$post_type}' not enabled in sitemap settings, skipping regeneration on delete" );
            return;
        }

        // Only regenerate if the post was published (needs to be removed from sitemap)
        if ($post_status === 'publish') {
            Digispot_Logger::info( "Digispot AI: Published {$post_type} ID {$post_id} being deleted. Regenerating sitemap to remove it..." );
            $this->schedule_sitemap_regeneration('post_delete', null);
        } else {
            Digispot_Logger::info( "Digispot AI: Non-published {$post_type} ID {$post_id} (status: {$post_status}) being deleted. No sitemap regeneration needed." );
        }
    }

    /**
     * Regenerate sitemap when individual settings change
     */
    public function regenerate_sitemap_on_settings_change($old_value, $new_value, $option_name)
    {
        // Only regenerate if the value actually changed
        if ($old_value !== $new_value) {
            // Full rebuild: an option name is not a sitemap type, so a selective
            // run would regenerate nothing and keep disabled children in the index.
            $this->schedule_sitemap_regeneration('settings_change', null);
        }
    }

    /**
     * Regenerate sitemap when bulk settings are updated
     */
    public function regenerate_sitemap_on_bulk_settings_change($changed_settings)
    {
        // Full rebuild — $changed_settings is keyed by setting name, not sitemap type.
        $this->schedule_sitemap_regeneration('bulk_settings_change', null);
    }

    /**
     * Regenerate sitemap when local SEO data changes
     */
    public function regenerate_sitemap_on_local_seo_change()
    {
        Digispot_Logger::debug( "Digispot AI: Local SEO data change detected. Regenerating sitemap..." );
        $this->schedule_sitemap_regeneration('local_seo_change');
    }

    /**
     * Regenerate sitemap when taxonomy terms change
     */
    public function regenerate_sitemap_on_taxonomy_change($term_id, $tt_id, $taxonomy, $deleted_term = null)
    {
        // Only regenerate for taxonomies that are enabled in sitemap settings
        $should_regenerate = false;

        switch ($taxonomy) {
            case 'category':
                $should_regenerate = filter_var(get_option('digispot_include_categories', true), FILTER_VALIDATE_BOOLEAN);
                break;
            case 'post_tag':
                $should_regenerate = filter_var(get_option('digispot_include_tags', true), FILTER_VALIDATE_BOOLEAN);
                break;
            case 'product_cat':
                $should_regenerate = $this->is_woocommerce_active() && filter_var(get_option('digispot_include_product_categories', true), FILTER_VALIDATE_BOOLEAN);
                break;
            case 'product_tag':
                $should_regenerate = $this->is_woocommerce_active() && filter_var(get_option('digispot_include_product_tags', true), FILTER_VALIDATE_BOOLEAN);
                break;
        }

        if ($should_regenerate) {
            Digispot_Logger::debug( "Digispot AI: Taxonomy change detected for {$taxonomy} (term ID: {$term_id}). Regenerating sitemap..." );
            // Map WordPress taxonomy names to sitemap generator names
            $taxonomy_map = array(
                'post_tag' => 'tag',
                'product_cat' => 'product_category',
            );
            $sitemap_taxonomy = isset($taxonomy_map[$taxonomy]) ? $taxonomy_map[$taxonomy] : $taxonomy;
            // Pass taxonomy as context for selective regeneration
            $this->schedule_sitemap_regeneration('taxonomy_change', $sitemap_taxonomy);
        } else {
            Digispot_Logger::debug( "Digispot AI: Taxonomy {$taxonomy} not enabled in sitemap settings, skipping regeneration" );
        }
    }

    /** Cron hook that runs one debounced rebuild. */
    const CRON_HOOK = 'digispot_sitemap_regenerate';

    /** Changes within this many seconds share one rebuild. */
    const DEBOUNCE = 60;

    /** Pending rebuild context (transient; key kept from 1.0.0). */
    const PENDING = 'digispot_sitemap_regeneration_lock';

    /**
     * Queue a rebuild: changes are merged into one pending rebuild that runs
     * in WP-Cron about a minute later, never in the request that saved the post.
     *
     * @param string $trigger_type Type of trigger (post_save, term_change, etc.)
     * @param string|array|null $context Post type or taxonomy to regenerate (null = full regeneration)
     */
    private function schedule_sitemap_regeneration($trigger_type, $context = null)
    {
        $pending = get_transient(self::PENDING);

        if (is_array($pending) && array_key_exists('context', $pending)) {
            // If either is null (full regeneration), keep it as full.
            $existing_context = $pending['context'];
            if ($existing_context === null || $context === null) {
                $context = null;
            } else {
                $existing_array = is_array($existing_context) ? $existing_context : array($existing_context);
                $new_array = is_array($context) ? $context : array($context);
                $context = array_values(array_unique(array_merge($existing_array, $new_array)));
            }
        }

        // The pending record outlives the event by far: if it is lost (object
        // cache eviction) the event still runs, as a full rebuild.
        set_transient(self::PENDING, array(
            'trigger_type' => $trigger_type,
            'context' => $context,
            'timestamp' => time()
        ), DAY_IN_SECONDS);

        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_single_event(time() + self::DEBOUNCE, self::CRON_HOOK);
        }
        Digispot_Logger::debug( "Digispot AI: Sitemap regeneration queued for: " . wp_json_encode($context ?: 'full') );
    }

    /**
     * Execute the actual sitemap regeneration
     */
    public function execute_sitemap_regeneration()
    {
        $lock_data = get_transient(self::PENDING);
        if (!is_array($lock_data)) {
            // Pending record lost: rebuild everything rather than miss a change.
            $lock_data = array('trigger_type' => 'cron', 'context' => null);
        }
        // Cleared first: a change saved while this runs queues the next rebuild.
        delete_transient(self::PENDING);

        try {
            Digispot_Logger::debug( "Digispot AI: Executing sitemap regeneration triggered by: " . $lock_data['trigger_type'] );

            // Clear the sitemap configuration cache to ensure fresh settings are used
            delete_transient('digispot_sitemap_config');

            // Extract context for selective regeneration
            $selective_types = isset($lock_data['context']) ? $lock_data['context'] : null;

            // Log what we're regenerating
            if ($selective_types === null) {
                Digispot_Logger::debug( "Digispot AI: Performing full sitemap regeneration" );
            } else {
                Digispot_Logger::debug( "Digispot AI: Performing selective regeneration for: " . wp_json_encode($selective_types) );
            }

            // Generate the sitemap (with context for selective regeneration)
            $sitemap_generator = new Digispot_Sitemap_Generator();
            $sitemap_generator->digispot_generate_custom_sitemaps($selective_types);

            Digispot_Logger::info( "Digispot AI: Sitemap regeneration completed successfully" );

        } catch (\Throwable $e) {
            Digispot_Logger::error( "Digispot AI: Sitemap regeneration failed: " . $e->getMessage() );
        }
    }
}
