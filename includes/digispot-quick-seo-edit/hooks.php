<?php
if (!defined('ABSPATH')) exit;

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
        
        // Add admin footer script for JavaScript injection
        add_action('admin_footer', [$this, 'add_simple_quick_edit_script']);
    }

    public function render_quick_edit_fields($column_name, $post_type) {
        // Check if this is a post or page
        if (!in_array($post_type, ['post', 'page'])) {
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
                // For pages, check for specific columns
                if (!in_array($column_name, ['title', 'digispot_seo_audit'])) {
                    return;
                }
            }
        } else {
            // For other post types, only allow title column
            if ($column_name !== 'title') {
                return;
            }
        }

        // Use compact version for better UX
        $rendered = true;
        include plugin_dir_path(__FILE__) . 'render-fields-compact.php';
        digispot_render_compact_quick_seo_fields($post_type);
    }

    // Bulk edit SEO fields function removed as requested

    public function add_simple_quick_edit_script() {
        // Only add script on edit pages
        $screen = get_current_screen();

        if ($screen && in_array($screen->id, ['edit-post', 'edit-page'])) {
            ?>
            <?php ob_start(); ?>
            jQuery(document).ready(function($) {
                // The SEO fields are already rendered by PHP hook (render_quick_edit_fields)
                // We only need to populate them with data when Quick Edit opens
                $(document).on('click', '.editinline', function() {

                    var $row = $(this).closest('tr');
                    var postId = $row.attr('id').replace('post-', '');

                    var $editRow = $('#edit-' + postId);

                    if ($editRow.length) {
                        // Wait for WordPress to finish rendering Quick Edit
                        setTimeout(function() {
                            // Initialize tabbed UI
                            var $tabbedUI = $editRow.find('.digispot-tabbed-ui');
                            if ($tabbedUI.length) {
                                console.log('Digispot Quick Edit: Initializing tabbed UI for post ' + postId);

                                // Handle tab button clicks
                                $tabbedUI.find('.digispot-tab-btn').on('click', function() {
                                    var $btn = $(this);
                                    var tabId = $btn.data('tab');

                                    // Remove active class from all buttons and panels
                                    $tabbedUI.find('.digispot-tab-btn').removeClass('active');
                                    $tabbedUI.find('.digispot-tab-panel').removeClass('active');

                                    // Add active class to clicked button and corresponding panel
                                    $btn.addClass('active');
                                    $tabbedUI.find('#' + tabId).addClass('active');

                                    console.log('Digispot Quick Edit: Switched to tab:', tabId);
                                });
                            }

                            // Fetch and populate existing values
                            $.ajax({
                                url: <?php echo wp_json_encode( admin_url('admin-ajax.php') ); ?>,
                                type: 'POST',
                                data: {
                                    action: 'digispot_get_post_seo_meta',
                                    post_id: postId,
                                    nonce: '<?php echo esc_js( wp_create_nonce('digispot_quick_edit_nonce') ); ?>'
                                },
                                success: function(metaResponse) {
                                    if (metaResponse.success) {
                                        console.log('Digispot Quick Edit: Populating existing values for post ' + postId);
                                        var data = metaResponse.data;
                                                    
                                                    // Populate form fields — compact UI uses input for title;
                                                    // legacy UI uses textarea. Match both.
                                                    var $metaTitle = $editRow.find('input[name="seo_meta_title"], textarea[name="seo_meta_title"]');
                                                    var $metaDesc = $editRow.find('textarea[name="seo_meta_desc"], input[name="seo_meta_desc"]');
                                                    var $focusKw = $editRow.find('input[name="seo_focus_keyword"]');
                                                    var $canonical = $editRow.find('input[name="seo_canonical"]');

                                                    if (data.meta_title && String(data.meta_title).trim() !== '') {
                                                        var decodedTitle = jQuery('<textarea/>').html(data.meta_title).val();
                                                        $metaTitle.val(decodedTitle);
                                                    } else {
                                                        var postTitle = $editRow.find('input[name="post_title"]').val() || '';
                                                        if (postTitle) {
                                                            $metaTitle.val(postTitle.trim());
                                                        }
                                                    }
                                                    if (data.meta_desc) {
                                                        var decodedDesc = jQuery('<textarea/>').html(data.meta_desc).val();
                                                        $metaDesc.val(decodedDesc);
                                                    }
                                                    if (data.focus_keyword) {
                                                        $focusKw.val(jQuery('<textarea/>').html(data.focus_keyword).val());
                                                    }
                                                    if (data.canonical) {
                                                        $canonical.val(data.canonical);
                                                    }
                                                    if (data.permalink) {
                                                        $canonical.attr('placeholder', 'Auto-fallback: ' + data.permalink);
                                                    }
                                                    if (data.robots) {
                                                        // Convert robots directive to dropdown value
                                                        var robotsValue = data.robots;
                                                        var dropdownValue = 'default'; // Default fallback

                                                        if (robotsValue === 'index,follow') {
                                                            dropdownValue = 'default';
                                                        } else if (robotsValue === 'noindex,follow') {
                                                            dropdownValue = 'noindex';
                                                        } else if (robotsValue === 'index,nofollow') {
                                                            dropdownValue = 'nofollow';
                                                        } else if (robotsValue === 'noindex,nofollow') {
                                                            dropdownValue = 'noindex_nofollow';
                                                        } else if (robotsValue === 'index,follow,noarchive') {
                                                            dropdownValue = 'noarchive';
                                                        } else if (robotsValue === 'index,follow,nosnippet') {
                                                            dropdownValue = 'nosnippet';
                                                        } else if (robotsValue === 'index,follow,noimageindex') {
                                                            dropdownValue = 'noimageindex';
                                                        }

                                                        $editRow.find('select[name="seo_robots_preset"]').val(dropdownValue);
                                                    }
                                                    if (data.schema_mode) {
                                                        $editRow.find('select[name="seo_schema_mode"]').val(data.schema_mode);
                                                    }

                                                    // Populate social image if exists
                                                    if (data.social_cards_image && data.social_cards_image.url) {
                                                        $editRow.find('input[name="social_image_url"]').val(data.social_cards_image.url);
                                                        $editRow.find('input[name="social_image_alt"]').val(data.social_cards_image.alt || '');
                                                        $editRow.find('input[name="social_image_width"]').val(data.social_cards_image.width || '');
                                                        $editRow.find('input[name="social_image_height"]').val(data.social_cards_image.height || '');
                                                        $editRow.find('input[name="social_image_source_type"]').val(data.social_cards_source || 'custom');
                                                        $editRow.find('.social-image-preview img').attr('src', data.social_cards_image.url);
                                                        $editRow.find('.social-image-preview').show();
                                                    }

                                                    // Sync compact char counters (and legacy .char-counter)
                                                    $metaTitle.trigger('input');
                                                    $metaDesc.trigger('input');
                                                    setTimeout(function() {
                                                        var $metaDescField = $metaDesc;
                                                        var $metaTitleField = $metaTitle;
                                                        
                                                        if ($metaDescField.length) {
                                                            var $counter = $metaDescField.siblings('.char-counter');
                                                            if ($counter.length) {
                                                                var length = ($metaDescField.val() || '').length;
                                                                var color = length > 160 ? 'red' : (length > 140 ? 'orange' : 'green');
                                                                $counter.html('<span style="color: ' + color + '">' + length + '/160 characters</span>');
                                                            }
                                                        }
                                                        
                                                        if ($metaTitleField.length) {
                                                            var $counter = $metaTitleField.siblings('.char-counter');
                                                            if ($counter.length) {
                                                                var length = ($metaTitleField.val() || '').length;
                                                                var color = length > 60 ? 'red' : (length > 50 ? 'orange' : 'green');
                                                                $counter.html('<span style="color: ' + color + '">' + length + '/60 characters</span>');
                                                            }
                                                        }
                                                    }, 50);
                                                }
                                            },
                                            error: function() {
                                                console.error('Failed to load existing meta data');
                                            }
                                        });
                        }, 100); // Wait 100ms for WordPress to render Quick Edit
                    }
                });
            });
            <?php digispot_ai_add_inline_script( 'quick-edit', ob_get_clean() ); ?>
            <?php
        } else {
            Digispot_Logger::debug( 'Digispot Quick Edit: NOT adding script - screen not edit-post or edit-page: ' . ($screen ? $screen->id : 'null') );
        }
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

        if (!$valid_nonce) {
            wp_send_json_error('Invalid nonce');
            return;
        }

        if (!current_user_can('edit_posts')) {
            wp_send_json_error('Insufficient permissions');
            return;
        }
        
        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        if (!$post_id) {
            wp_die('Invalid post ID');
        }

        if (!current_user_can('edit_post', $post_id)) {
            wp_send_json_error('Insufficient permissions');
            return;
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
            'schema_mode' => $schema_mode,
            'social_cards_image' => $social_cards_image,
            'social_cards_source' => $social_cards_source
        );

        wp_send_json_success($data);
    }
    
    public function ajax_get_featured_image() {
        // Require a valid nonce AND capability — never fail open for Authors.
        $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
        $valid_nonce = wp_verify_nonce($nonce, 'digispot_quick_edit_nonce')
                    || wp_verify_nonce($nonce, 'inlineeditnonce')
                    || wp_verify_nonce($nonce, 'wp_rest');

        if (!$valid_nonce) {
            wp_send_json_error('Invalid nonce');
            return;
        }

        if (!current_user_can('edit_posts')) {
            wp_send_json_error('Insufficient permissions');
            return;
        }
        
        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        if (!$post_id) {
            wp_die('Invalid post ID');
        }

        if (!current_user_can('edit_post', $post_id)) {
            wp_send_json_error('Insufficient permissions');
            return;
        }
        
        // Get featured image
        $featured_image_id = get_post_thumbnail_id($post_id);
        
        if (!$featured_image_id) {
            wp_send_json_error('No featured image found');
            return;
        }
        
        // Get image data
        $image_url = wp_get_attachment_image_url($featured_image_id, 'full');
        $image_meta = wp_get_attachment_metadata($featured_image_id);
        $image_alt = get_post_meta($featured_image_id, '_wp_attachment_image_alt', true);
        
        $data = array(
            'url' => $image_url,
            'alt' => $image_alt ?: '',
            'width' => isset($image_meta['width']) ? $image_meta['width'] : 0,
            'height' => isset($image_meta['height']) ? $image_meta['height'] : 0
        );
        
        wp_send_json_success($data);
    }
    
    public function ajax_get_quick_seo_score() {
        // Check user permissions
        if (!current_user_can('edit_posts')) {
            wp_die('Insufficient permissions');
        }

        // Verify nonce
        if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'digispot_quick_seo')) {
            wp_send_json_error('Invalid nonce');
        }

        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;

        if (!$post_id) {
            wp_send_json_error('Invalid post ID');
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
        $top_issue = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT checker_name, score, message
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
            'top_issue' => isset($top_issue['checker_name']) ? $top_issue['checker_name'] : null,
        );

        wp_send_json_success($response);
    }

}
}

// Standalone function for Featured Image AJAX handler
if (!function_exists('digispot_ajax_get_featured_image')) {
    function digispot_ajax_get_featured_image() {
        // Check user permissions
        if (!current_user_can('edit_posts')) {
            wp_die('Insufficient permissions');
        }
        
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