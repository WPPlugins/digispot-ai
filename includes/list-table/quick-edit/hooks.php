<?php
if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/save.php'; // digispot_quick_seo_robots_preset()

if (!class_exists('Digispot_Quick_SEO_Hooks')) {
class Digispot_Quick_SEO_Hooks {

    public function __construct() {
        // Try multiple hook variations to ensure we catch the Quick Edit
        add_action('quick_edit_custom_box', [$this, 'render_quick_edit_fields'], 10, 2);
        // Bulk edit SEO fields removed as requested
        add_action('save_post', [$this, 'save_quick_edit_fields']);
        
        // Also try the alternative hook names
        add_action('inline_edit_custom_box', [$this, 'render_quick_edit_fields'], 10, 2);
        
        // AJAX handler for getting post SEO meta data
        add_action('wp_ajax_digispot_get_post_seo_meta', [$this, 'ajax_get_post_seo_meta']);
        add_action('wp_ajax_digispot_get_featured_image', 'digispot_ajax_get_featured_image');
        add_action('wp_ajax_digispot_get_quick_seo_score', [$this, 'ajax_get_quick_seo_score']);

    }

    public function render_quick_edit_fields($column_name, $post_type) {
        // Check if this is a post or page, and that this user may edit SEO at all
        if (!in_array($post_type, ['post', 'page']) || !Digispot_Role_Manager::can_use_seo_tools()) {
            return;
        }

        // WordPress fires quick_edit_custom_box once per custom column; the
        // SEO panel must only be printed once per list table.
        static $rendered = false;
        if ($rendered) {
            return;
        }
        
        // For posts and pages, allow standard columns
        if ($post_type === 'post' || $post_type === 'page') {
            if ($post_type === 'page') {
                // For pages, anchor the panel on the SEO Score column
                if (!in_array($column_name, ['title', 'digispot_seo_score'])) {
                    return;
                }
            }
        } else {
            // For other post types, only allow title column
            if ($column_name !== 'title') {
                return;
            }
        }

        $rendered = true;
        include plugin_dir_path(__FILE__) . 'render-fields.php';
        digispot_render_compact_quick_seo_fields($post_type);
    }

    public function save_quick_edit_fields($post_id) {
        // Only process for posts and pages
        $post_type = get_post_type($post_id);
        if (!in_array($post_type, ['post', 'page'])) {
            return;
        }
        
        include plugin_dir_path(__FILE__) . 'save.php';
        digispot_save_quick_seo_fields($post_id);
    }

    public function ajax_get_post_seo_meta() {
        // Require a valid nonce AND capability — never fail open for Authors.
        $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
        $valid_nonce = wp_verify_nonce($nonce, 'digispot_quick_edit_nonce')
                    || wp_verify_nonce($nonce, 'inlineeditnonce')
                    || wp_verify_nonce($nonce, 'wp_rest');

        // Errors carry a real status and a message the panel shows (see digispotQuickSeoNote).
        if (!$valid_nonce) {
            wp_send_json_error(array('message' => __('Your session has expired. Reload the page to edit SEO here; saving now updates the post only.', 'digispot-ai')), 403);
        }

        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        if (!$post_id) {
            wp_send_json_error(array('message' => __('Couldn’t tell which page this is. Reload the page and try again.', 'digispot-ai')), 400);
        }

        // Same rule as the save: if the SEO can't be saved, don't offer it for editing.
        if (!Digispot_Role_Manager::can_edit_post_seo($post_id)) {
            wp_send_json_error(array('message' => __('You can’t change this page’s SEO. Saving updates the post only.', 'digispot-ai')), 403);
        }
        
        // Get meta values
        $social_cards_image = get_post_meta($post_id, '_digispot_social_cards_image', true);
        $social_cards_source = get_post_meta($post_id, '_digispot_social_cards_source', true);

        // Get schema mode from hierarchical system
        $page_config = Digispot_Page_Schema_Manager::get_page_schema($post_id);
        $schema_mode = $page_config ? $page_config['schema_mode'] : 'site_and_page';

        $data = array(
            'meta_title' => get_post_meta($post_id, '_digispot_meta_title', true),
            'meta_desc' => get_post_meta($post_id, '_digispot_meta_description', true),
            'focus_keyword' => get_post_meta($post_id, '_digispot_focus_keyword', true),
            'canonical' => get_post_meta($post_id, '_digispot_canonical_url', true),
            'permalink' => get_permalink($post_id),
            'robots' => get_post_meta($post_id, '_digispot_meta_robots', true),
            'robots_preset' => digispot_quick_seo_robots_preset(get_post_meta($post_id, '_digispot_meta_robots', true)),
            'schema_mode' => $schema_mode,
            'social_cards_image' => $social_cards_image,
            'social_cards_source' => $social_cards_source
        );

        wp_send_json_success($data);
    }
    
    public function ajax_get_quick_seo_score() {
        // Per-post edit_post is checked below (a pages-only role has no edit_posts).
        // Verify nonce
        if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'digispot_quick_seo')) {
            wp_send_json_error('Invalid nonce');
        }

        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;

        if (!$post_id) {
            wp_send_json_error('Invalid post ID');
        }
        if (!current_user_can('edit_post', $post_id)) {
            wp_send_json_error('Insufficient permissions', 403);
        }

        global $wpdb;

        // Get SEO score and top issue
        $table_analysis = $wpdb->prefix . 'digispot_seo_analysis';
        $table_issues = $wpdb->prefix . 'digispot_seo_issues';

        $analysis = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT overall_score, grade FROM $table_analysis WHERE post_id = %d",
                $post_id
            ),
            ARRAY_A
        );

        // Get top critical issue
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table_issues is the plugin's prefixed table name.
        $top_issue = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT checker_id, checker_name, score, message
                 FROM $table_issues
                 WHERE post_id = %d
                   AND severity = 'critical'
                   AND score < 90
                 ORDER BY score ASC
                 LIMIT 1",
                $post_id
            ),
            ARRAY_A
        );

        $response = array(
            'score' => isset($analysis['overall_score']) ? $analysis['overall_score'] : 0,
            'grade' => isset($analysis['grade']) ? $analysis['grade'] : 'Not analyzed',
            'top_issue' => isset($top_issue['checker_name'])
                ? ( class_exists('Digispot_Checker_Registry') ? Digispot_Checker_Registry::instance()->name_of($top_issue['checker_id'], $top_issue['checker_name']) : $top_issue['checker_name'] )
                : null,
        );

        wp_send_json_success($response);
    }

}
}

// Standalone function for Featured Image AJAX handler
if (!function_exists('digispot_ajax_get_featured_image')) {
    function digispot_ajax_get_featured_image() {
        // Per-post edit_post is checked below (a pages-only role has no edit_posts).
        
        // Enhanced nonce validation with multiple fallbacks
        $nonce_valid = false;
        $nonce_value = '';
        
        // Try different nonce sources
        if (isset($_POST['nonce'])) {
            $nonce_value = sanitize_text_field(wp_unslash($_POST['nonce']));
        } elseif (isset($_POST['digispot_quick_edit_nonce'])) {
            $nonce_value = sanitize_text_field(wp_unslash($_POST['digispot_quick_edit_nonce']));
        } elseif (isset($_REQUEST['nonce'])) {
            $nonce_value = sanitize_text_field(wp_unslash($_REQUEST['nonce']));
        }
        
        // Try multiple nonce verification methods
        if ($nonce_value) {
            if (wp_verify_nonce($nonce_value, 'digispot_quick_edit_nonce')) {
                $nonce_valid = true;
            } elseif (wp_verify_nonce($nonce_value, 'digispot_quick_edit')) {
                $nonce_valid = true;
            } elseif (wp_verify_nonce($nonce_value, 'wp_rest')) {
                $nonce_valid = true;
            }
        }
        
        // If nonce validation fails, reject the request (CSRF protection)
        if (!$nonce_valid) {
            wp_send_json_error('Invalid nonce - CSRF protection');
            return;
        }
        
        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        
        if (!$post_id) {
            wp_send_json_error('Invalid post ID');
        }
        // Only for rows the user can open: the title fallback below would
        // otherwise reveal other authors' private posts.
        if (!current_user_can('edit_post', $post_id)) {
            wp_send_json_error('Insufficient permissions', 403);
        }
        
        // Get featured image
        $featured_image_id = get_post_thumbnail_id($post_id);
        
        if (!$featured_image_id) {
            wp_send_json_success(array('featured_image' => null));
        }
        
        // Get image data
        $image_url = wp_get_attachment_image_url($featured_image_id, 'full');
        $image_alt = get_post_meta($featured_image_id, '_wp_attachment_image_alt', true);
        $image_meta = wp_get_attachment_metadata($featured_image_id);
        
        $featured_image = array(
            'url' => $image_url,
            'alt' => $image_alt ?: get_the_title($post_id),
            'width' => isset($image_meta['width']) ? $image_meta['width'] : 0,
            'height' => isset($image_meta['height']) ? $image_meta['height'] : 0
        );
        
        wp_send_json_success(array('featured_image' => $featured_image));
    }
}