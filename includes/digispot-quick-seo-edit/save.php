<?php
if (!defined('ABSPATH')) exit;

if (!function_exists('digispot_save_quick_seo_fields')) {
function digispot_save_quick_seo_fields($post_id) {
    if(defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    if(wp_is_post_revision($post_id)) return;
    
    // Only act on OUR quick-edit submissions, and verify CSRF nonce for them.
    // Action must match wp_create_nonce('digispot_quick_edit_nonce') emitted by
    // render-fields.php / render-fields-compact.php. Full post-editor save_post
    // has no digispot_quick_edit_nonce field — return early so the metabox path
    // handles that save. When our field IS present, the nonce must be valid.
    if ( isset( $_POST['digispot_quick_edit_nonce'] ) ) {
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['digispot_quick_edit_nonce'] ) ), 'digispot_quick_edit_nonce' ) ) {
            return;
        }
    } else {
        return;
    }

    // Check user permissions
    if(!current_user_can('edit_post', $post_id)) {
        return;
    }

    // Meta Data Tab Fields (Quick Edit) — meta title/description are plain text
    // (rendered inside <title>/<meta>), never HTML
    if(isset($_POST['seo_meta_title'])) {
        update_post_meta($post_id, '_digispot_meta_title', sanitize_text_field(wp_unslash($_POST['seo_meta_title'])));
    }
    if(isset($_POST['seo_meta_desc'])) {
        update_post_meta($post_id, '_digispot_meta_description', sanitize_textarea_field(wp_unslash($_POST['seo_meta_desc'])));
    }
    if(isset($_POST['seo_focus_keyword'])) {
        update_post_meta($post_id, '_digispot_focus_keyword', sanitize_text_field(wp_unslash($_POST['seo_focus_keyword'])));
    }
    if(isset($_POST['seo_canonical'])) {
        update_post_meta($post_id, '_digispot_canonical_url', esc_url_raw(wp_unslash($_POST['seo_canonical'])));
    }
    // Handle meta robots dropdown
    if(isset($_POST['seo_robots_preset'])) {
        $robots_preset = sanitize_text_field(wp_unslash($_POST['seo_robots_preset']));
        
        // Convert preset to directive string
        $robots_directives = '';
        switch($robots_preset) {
            case 'default':
                $robots_directives = 'index,follow';
                break;
            case 'noindex':
                $robots_directives = 'noindex,follow';
                break;
            case 'nofollow':
                $robots_directives = 'index,nofollow';
                break;
            case 'noindex_nofollow':
                $robots_directives = 'noindex,nofollow';
                break;
            case 'noarchive':
                $robots_directives = 'index,follow,noarchive';
                break;
            case 'nosnippet':
                $robots_directives = 'index,follow,nosnippet';
                break;
            case 'noimageindex':
                $robots_directives = 'index,follow,noimageindex';
                break;
            default:
                $robots_directives = 'index,follow';
                break;
        }
        
        update_post_meta($post_id, '_digispot_meta_robots', $robots_directives);
    }

    // Handle schema mode (hierarchical system)
    if (isset($_POST['seo_schema_mode']) && !empty($_POST['seo_schema_mode'])) {
        $schema_mode = sanitize_text_field(wp_unslash($_POST['seo_schema_mode']));

        // Only update if a valid mode is selected (not "— No Change —")
        if (in_array($schema_mode, array('site_only', 'site_and_page', 'page_only'))) {
            // Get current schema config
            $current_config = Digispot_Page_Schema_Manager::get_page_schema($post_id);

            // Prepare data for update
            $schema_data = array(
                'schema_mode' => $schema_mode,
                'auto_generate' => $current_config ? $current_config['auto_generate'] : false,
                'schema_json' => $current_config ? $current_config['schema_json'] : null,
                'schema_type' => $current_config ? $current_config['schema_type'] : null,
            );

            // Save to hierarchical system
            Digispot_Page_Schema_Manager::save_page_schema($post_id, $schema_data);
        }
    }

        // Handle social cards image
        $social_image_data = array();
        
        if(isset($_POST['social_image_url']) && !empty($_POST['social_image_url'])) {
            $social_image_data['url'] = esc_url_raw(wp_unslash($_POST['social_image_url']));
            $social_image_data['alt'] = isset($_POST['social_image_alt']) ? sanitize_text_field(wp_unslash($_POST['social_image_alt'])) : '';
            $social_image_data['width'] = isset($_POST['social_image_width']) ? absint($_POST['social_image_width']) : 0;
            $social_image_data['height'] = isset($_POST['social_image_height']) ? absint($_POST['social_image_height']) : 0;
            
            update_post_meta($post_id, '_digispot_social_cards_image', $social_image_data);
            
            // Save source type (featured or custom)
            $source_type = isset($_POST['social_image_source_type']) ? sanitize_text_field(wp_unslash($_POST['social_image_source_type'])) : 'custom';
            update_post_meta($post_id, '_digispot_social_cards_source', $source_type);
        } else {
            delete_post_meta($post_id, '_digispot_social_cards_image');
            delete_post_meta($post_id, '_digispot_social_cards_source');
        }
}
} // End function_exists check
