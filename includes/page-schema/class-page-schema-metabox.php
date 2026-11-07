<?php
/**
 * Page Schema Meta Box
 *
 * Adds a meta box to the post editor for configuring page-level schemas.
 *
 * @package DigiSpot_AI
 * @subpackage Page_Schema
 * @since 1.0.0
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Class Digispot_Page_Schema_Metabox
 *
 * Manages the page schema configuration meta box in post editor.
 */
class Digispot_Page_Schema_Metabox {

    /**
     * Initialize the meta box.
     */
    public static function init() {
        add_action('add_meta_boxes', array(__CLASS__, 'add_meta_box'), 10, 2);
        add_action('save_post', array(__CLASS__, 'save_meta_box'), 10, 2);
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue_scripts'));

        // Cleanup orphaned schema records when posts are deleted
        add_action('before_delete_post', array(__CLASS__, 'cleanup_on_post_delete'));
    }

    /**
     * Cleanup page schema when post is deleted.
     *
     * @param int $post_id Post ID being deleted
     */
    public static function cleanup_on_post_delete($post_id) {
        // Only cleanup for supported post types
        $post_type = get_post_type($post_id);
        $supported_types = array('post', 'page');

        if (class_exists('WooCommerce')) {
            $supported_types[] = 'product';
        }

        $supported_types = apply_filters('digispot_page_schema_post_types', $supported_types);

        if (in_array($post_type, $supported_types)) {
            $result = Digispot_Page_Schema_Manager::delete_page_schema($post_id);
            if ($result) {
                Digispot_Logger::info( "Digispot AI: Cleaned up page schema for deleted post ID {$post_id}" );
            }
        }
    }

    /**
     * Add meta box to post editor.
     */
    public static function add_meta_box($post_type, $post = null) {
        // Skip when Gutenberg is active — schema editing is in the sidebar's
        // SEO Meta panel; no need for a duplicate side metabox.
        if ( ! $post ) {
            global $post;
        }
        if ( $post && function_exists( 'use_block_editor_for_post' ) && use_block_editor_for_post( $post ) ) {
            return;
        }

        // Users who may not change this post's SEO don't get the fields.
        if ( $post && ! Digispot_Role_Manager::can_edit_post_seo( $post->ID ) ) {
            return;
        }

        $post_types = array('post', 'page');

        // Add WooCommerce product if available
        if (class_exists('WooCommerce')) {
            $post_types[] = 'product';
        }

        // Allow filtering of post types
        $post_types = apply_filters('digispot_page_schema_post_types', $post_types);

        foreach ($post_types as $post_type) {
            add_meta_box(
                'digispot_page_schema',
                esc_html__( 'Page Schema Configuration', 'digispot-ai' ),
                array(__CLASS__, 'render_meta_box'),
                $post_type,
                'side',
                'default'
            );
        }
    }

    /**
     * Render the meta box content.
     *
     * @param WP_Post $post Current post object
     */
    public static function render_meta_box($post) {
        // Add nonce for security
        wp_nonce_field('digispot_page_schema_metabox', 'digispot_page_schema_nonce');

        // Get current configuration
        $config = Digispot_Page_Schema_Manager::get_page_schema($post->ID);
        // Default to 'site_and_page' (append mode) for proper SEO hierarchy
        $schema_mode = $config ? $config['schema_mode'] : 'site_and_page';
        $schema_type = $config ? $config['schema_type'] : '';
        $schema_json = $config && !empty($config['schema_json']) ? wp_json_encode($config['schema_json'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : '';
        $auto_generate = $config ? (bool) $config['auto_generate'] : false;

        // Check if site schema is configured
        $site_schema_config = get_option('digispot_schema_config');
        $site_schema_exists = !empty($site_schema_config['schema_source']);

        ?>
        <div class="digispot-page-schema-metabox">
            <div class="digispot-schema-modes">
                <p><strong>Schema Mode:</strong></p>

                <label style="display: block; margin-bottom: 10px;">
                    <input type="radio" name="digispot_schema_mode" value="site_only" <?php checked($schema_mode, 'site_only'); ?> />
                    Use Site Schema Only
                    <?php if (!$site_schema_exists): ?>
                        <span style="color: #dc3232; font-size: 11px;">(No site schema configured)</span>
                    <?php endif; ?>
                </label>

                <label style="display: block; margin-bottom: 10px;">
                    <input type="radio" name="digispot_schema_mode" value="site_and_page" <?php checked($schema_mode, 'site_and_page'); ?> />
                    Site Schema + Page Schema
                    <?php if (!$site_schema_exists): ?>
                        <span style="color: #dc3232; font-size: 11px;">(No site schema configured)</span>
                    <?php endif; ?>
                </label>

                <label style="display: block; margin-bottom: 10px;">
                    <input type="radio" name="digispot_schema_mode" value="page_only" <?php checked($schema_mode, 'page_only'); ?> />
                    Page Schema Only (Override)
                </label>
            </div>

            <div class="digispot-page-schema-config" style="<?php echo esc_attr( $schema_mode === 'site_only' ? 'display:none;' : '' ); ?>">
                <hr style="margin: 15px 0;">

                <div style="margin-bottom: 15px;">
                    <label style="display: block; margin-bottom: 5px;">
                        <input type="checkbox" name="digispot_auto_generate" value="1" <?php checked($auto_generate); ?> />
                        <strong>Auto-generate from content</strong>
                    </label>
                    <p class="description" style="margin: 5px 0 0 0; font-size: 11px;">
                        Automatically generate <?php echo esc_html( self::get_schema_type_for_post_type($post->post_type) ); ?> schema from post content.
                    </p>
                </div>

                <div class="digispot-manual-schema" style="<?php echo esc_attr( $auto_generate ? 'display:none;' : '' ); ?>">
                    <p><strong>Custom Schema (JSON-LD):</strong></p>
                    <textarea
                        name="digispot_schema_json"
                        rows="10"
                        style="width: 100%; font-family: monospace; font-size: 12px;"
                        placeholder='{"@context":"https://schema.org","@type":"Article",...}'
                    ><?php echo esc_textarea($schema_json); ?></textarea>

                    <button type="button" class="button button-secondary" id="digispot-generate-preview" style="margin-top: 10px; width: 100%;">
                        Generate Schema Preview
                    </button>

                    <div id="digispot-schema-preview" style="margin-top: 10px; display: none;">
                        <p><strong>Generated Preview:</strong></p>
                        <pre id="digispot-schema-preview-content" style="background: #f5f5f5; padding: 10px; font-size: 11px; max-height: 200px; overflow: auto;"></pre>
                    </div>
                </div>
            </div>

            <?php if ($config): ?>
                <hr style="margin: 15px 0;">
                <p style="font-size: 11px; color: #666;">
                    <strong>Last updated:</strong> <?php echo esc_html($config['updated_at']); ?>
                </p>
            <?php endif; ?>

            <?php if (!$site_schema_exists): ?>
                <hr style="margin: 15px 0;">
                <div style="background: #fff3cd; border: 1px solid #ffc107; padding: 10px; border-radius: 4px;">
                    <p style="margin: 0; font-size: 12px;">
                        <strong>Note:</strong> No site-level schema is configured.
                        <a href="<?php echo esc_url( admin_url('admin.php?page=digispot-ai-appearance#/appearance/schema') ); ?>">Configure site schema</a>
                        for better SEO.
                    </p>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Save meta box data.
     *
     * @param int $post_id Post ID
     * @param WP_Post $post Post object
     */
    public static function save_meta_box($post_id, $post) {
        // Check nonce
        if (!isset($_POST['digispot_page_schema_nonce']) ||
            !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['digispot_page_schema_nonce'])), 'digispot_page_schema_metabox')) {
            return;
        }

        // Check autosave
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        // Check permissions
        if (!Digispot_Role_Manager::can_edit_post_seo($post_id)) {
            return;
        }

        // Get values
        $schema_mode = isset($_POST['digispot_schema_mode']) ? sanitize_text_field(wp_unslash($_POST['digispot_schema_mode'])) : 'site_only';
        $auto_generate = isset($_POST['digispot_auto_generate']) ? true : false;
        // JSON text: strip tags/NULs here, then json_decode() + sanitize_schema_json() validate the structure and values.
        $schema_json = isset($_POST['digispot_schema_json']) ? sanitize_textarea_field(wp_unslash($_POST['digispot_schema_json'])) : '';

        // Validate schema mode
        if (!in_array($schema_mode, Digispot_Page_Schema_Manager::VALID_MODES, true)) {
            Digispot_Logger::warning( "Digispot AI: Invalid schema mode '{$schema_mode}' for post {$post_id}, defaulting to site_only" );
            $schema_mode = 'site_only';
        }

        // Prepare data
        $data = array(
            'schema_mode' => $schema_mode,
            'auto_generate' => $auto_generate
        );

        // Validate and parse JSON if provided
        if (!empty($schema_json) && !$auto_generate) {
            $decoded = json_decode($schema_json, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $decoded = Digispot_Page_Schema_Manager::sanitize_schema_json($decoded);
                $data['schema_json'] = $decoded;
                $data['schema_type'] = isset($decoded['@type']) ? $decoded['@type'] : null;
            } else {
                // Invalid JSON, store error
                add_post_meta($post_id, '_digispot_schema_error', 'Invalid JSON: ' . json_last_error_msg(), true) ||
                    update_post_meta($post_id, '_digispot_schema_error', 'Invalid JSON: ' . json_last_error_msg());
                return;
            }
        } else {
            // Auto-generate or empty
            $data['schema_json'] = null;
            $data['schema_type'] = self::get_schema_type_for_post_type($post->post_type);
        }

        // Clear error
        delete_post_meta($post_id, '_digispot_schema_error');

        // Save to database
        Digispot_Page_Schema_Manager::save_page_schema($post_id, $data);
    }

    /**
     * Enqueue scripts for meta box.
     *
     * @param string $hook Current admin page hook
     */
    public static function enqueue_scripts($hook) {
        // Only load on post editor
        if (!in_array($hook, array('post.php', 'post-new.php'))) {
            return;
        }

        wp_enqueue_script(
            'digispot-page-schema-metabox',
            plugin_dir_url(dirname(dirname(__FILE__))) . 'admin/js/page-schema-metabox.js',
            array('jquery'),
            '1.0.0',
            true
        );

        wp_localize_script('digispot-page-schema-metabox', 'digispotPageSchema', array(
            'nonce' => wp_create_nonce('wp_rest'),
            'apiUrl' => rest_url('digispot-ai/v1/'),
            'postId' => get_the_ID(),
            'i18n'   => array(
                'previewFailed' => __('Failed to generate schema preview.', 'digispot-ai'),
            ),
        ));

        digispot_register_design_tokens();
        wp_enqueue_style(
            'digispot-page-schema-metabox',
            plugin_dir_url(dirname(dirname(__FILE__))) . 'admin/css/page-schema-metabox.css',
            array('digispot-tokens'),
            '1.0.0'
        );
    }

    /**
     * Get schema type for post type.
     *
     * @param string $post_type Post type
     * @return string Schema type
     */
    private static function get_schema_type_for_post_type($post_type) {
        $types = array(
            'post' => 'Article',
            'page' => 'WebPage',
            'product' => 'Product'
        );

        return isset($types[$post_type]) ? $types[$post_type] : 'WebPage';
    }
}

// Page Schema Metabox has been merged into the main SEO Metabox (Schema tab)
// to provide a unified, less confusing experience for WordPress developers.
// The hierarchical schema system (site_only, site_and_page, page_only) is now
// available in the main SEO Metabox, Quick Edit, and Gutenberg sidebar.
// Leaving this class here for reference but not initializing it.
//
// Digispot_Page_Schema_Metabox::init();
