<?php
/**
 * Elementor API - Interface with Elementor to create/update pages
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/elementor-integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Elementor_API {

    /**
     * Create a new page with Elementor enabled
     *
     * @param array $page_data Generated page data
     * @return array|WP_Error Page creation result
     */
    public function create_elementor_page($page_data) {
        // Validate Elementor is active
        if (!did_action('elementor/loaded')) {
            return new WP_Error('elementor_not_loaded', __( 'Elementor is not active', 'digispot-ai' ));
        }

        // Create WordPress page
        $page_id = wp_insert_post(array(
            'post_title'   => $page_data['title'],
            'post_status'  => 'draft', // Start as draft for review
            'post_type'    => 'page',
            'post_content' => '', // Elementor handles content
        ));

        if (is_wp_error($page_id)) {
            return $page_id;
        }

        // Enable Elementor for this page
        update_post_meta($page_id, '_elementor_edit_mode', 'builder');
        update_post_meta($page_id, '_elementor_template_type', 'wp-page');

        // Keep the theme header and footer by default. elementor_canvas strips
        // the site nav and footer from every generated page, which broke
        // homepages and left generated pages with no navigation at all
        // (defect 9). Landing pages can still opt into canvas explicitly.
        $allowed_templates = array('elementor_header_footer', 'elementor_canvas', 'elementor_theme', 'default');
        $page_template     = !empty($page_data['page_template']) ? $page_data['page_template'] : 'elementor_header_footer';
        if (!in_array($page_template, $allowed_templates, true)) {
            $page_template = 'elementor_header_footer';
        }
        update_post_meta($page_id, '_wp_page_template', $page_template);

        // Save Elementor data
        $page_settings = !empty($page_data['page_settings']) && is_array($page_data['page_settings'])
            ? $page_data['page_settings']
            : array();
        $save_result = $this->save_elementor_data($page_id, $page_data['elementor_data'], $page_settings);

        if (is_wp_error($save_result)) {
            // Clean up page if Elementor data save failed
            wp_delete_post($page_id, true);
            return $save_result;
        }

        // Save SEO meta
        if (!empty($page_data['seo_meta'])) {
            $this->save_seo_meta($page_id, $page_data['seo_meta']);
        }

        // Trigger Elementor CSS generation
        $this->generate_elementor_css($page_id);

        return array(
            'page_id'  => $page_id,
            'edit_url' => admin_url('post.php?post=' . $page_id . '&action=elementor'),
            'view_url' => add_query_arg('preview', 'true', get_permalink($page_id)),
            'status'   => 'draft',
        );
    }

    /**
     * Save Elementor data to page meta
     *
     * @param int   $page_id
     * @param array $elementor_data
     * @param array $page_settings Optional Elementor page settings (fonts, etc.)
     */
    private function save_elementor_data($page_id, $elementor_data, $page_settings = array()) {
        // Validate structure
        if (!$this->validate_elementor_structure($elementor_data)) {
            return new WP_Error('invalid_structure', __( 'Invalid Elementor data structure', 'digispot-ai' ));
        }

        // Save to Elementor meta
        update_post_meta($page_id, '_elementor_data', wp_slash(json_encode($elementor_data)));
        update_post_meta($page_id, '_elementor_version', ELEMENTOR_VERSION);
        update_post_meta($page_id, '_elementor_page_settings', is_array($page_settings) ? $page_settings : array());

        // Clear cached CSS
        update_post_meta($page_id, '_elementor_css', '');

        // Ask Elementor / theme to load the AI-chosen Google Fonts when present.
        $this->enqueue_design_fonts($page_id, $page_settings);

        return true;
    }

    /**
     * Persist chosen heading/body fonts so Elementor can resolve them on render.
     *
     * @param int   $page_id
     * @param array $page_settings
     */
    private function enqueue_design_fonts($page_id, $page_settings) {
        $heading = !empty($page_settings['digispot_font_heading']) ? sanitize_text_field($page_settings['digispot_font_heading']) : '';
        $body    = !empty($page_settings['digispot_font_body']) ? sanitize_text_field($page_settings['digispot_font_body']) : '';
        if ('' === $heading && '' === $body) {
            return;
        }

        $families = array_unique(array_filter(array($heading, $body)));
        $query    = array();
        foreach ($families as $family) {
            $query[] = 'family=' . rawurlencode($family) . ':wght@400;500;600;700';
        }
        if (empty($query)) {
            return;
        }

        $href = 'https://fonts.googleapis.com/css2?' . implode('&', $query) . '&display=swap';
        update_post_meta($page_id, '_digispot_ai_google_fonts', $href);
    }

    /**
     * Validate Elementor data structure
     */
    private function validate_elementor_structure($data) {
        if (!is_array($data)) {
            return false;
        }

        // Each section must have required fields
        foreach ($data as $section) {
            if (!isset($section['elType']) || $section['elType'] !== 'section') {
                return false;
            }
            if (!isset($section['elements']) || !is_array($section['elements'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Save SEO meta data
     */
    private function save_seo_meta($page_id, $seo_meta) {
        if (!empty($seo_meta['meta_title'])) {
            $title = sanitize_text_field($seo_meta['meta_title']);
            update_post_meta($page_id, '_digispot_meta_title', $title);
            update_post_meta($page_id, '_digispot_og_title', $title);
            update_post_meta($page_id, '_digispot_twitter_title', $title);
        }

        if (!empty($seo_meta['meta_description'])) {
            $desc = sanitize_textarea_field($seo_meta['meta_description']);
            update_post_meta($page_id, '_digispot_meta_description', $desc);
            update_post_meta($page_id, '_digispot_og_description', $desc);
            update_post_meta($page_id, '_digispot_twitter_description', $desc);
        }

        if (!empty($seo_meta['focus_keyword'])) {
            update_post_meta($page_id, '_digispot_focus_keyword', sanitize_text_field($seo_meta['focus_keyword']));
        }

        // Canonical: only an explicit one. The page is still a draft here, so
        // get_permalink() is "?page_id=N", which would stay the canonical after
        // publishing; with none stored the head uses the real permalink.
        if (!empty($seo_meta['canonical_url']) && false === strpos((string) $seo_meta['canonical_url'], '?')) {
            update_post_meta($page_id, '_digispot_canonical_url', esc_url_raw($seo_meta['canonical_url']));
        }

        // Robots: nothing stored, so the page follows the site's Titles & meta
        // settings for its type (index, follow by default).

        // Social OpenGraph Image
        if (!empty($seo_meta['og_image'])) {
            update_post_meta($page_id, '_digispot_og_image', esc_url_raw($seo_meta['og_image']));
        }

        // Save structured Schema into wp_digispot_page_schemas
        if (class_exists('Digispot_Page_Schema_Manager')) {
            $schema_type = !empty($seo_meta['schema_type']) ? $seo_meta['schema_type'] : 'WebPage';
            Digispot_Page_Schema_Manager::save_page_schema($page_id, array(
                'schema_mode'   => 'site_and_page',
                'schema_type'   => $schema_type,
                'auto_generate' => true,
            ));
            // The renderer reads the page's type from _digispot_schema_fields;
            // set it when the generator picked an assignable type (Service,
            // FAQPage…). WebPage stays automatic.
            $types = class_exists('Digispot_Schema_Types') ? Digispot_Schema_Types::definitions() : array();
            if ('WebPage' !== $schema_type && isset($types[$schema_type])) {
                $fields = get_post_meta($page_id, '_digispot_schema_fields', true);
                $fields = is_array($fields) ? $fields : array();
                $fields['type'] = $schema_type;
                update_post_meta($page_id, '_digispot_schema_fields', $fields);
            }
        }
    }

    /**
     * Trigger Elementor CSS generation
     */
    private function generate_elementor_css($page_id) {
        if (class_exists('\Elementor\Plugin')) {
            \Elementor\Plugin::$instance->files_manager->clear_cache();
        }
    }

    /**
     * Update existing Elementor page
     */
    public function update_elementor_page($page_id, $elementor_data) {
        // Check if page is built with Elementor
        if (!get_post_meta($page_id, '_elementor_edit_mode', true)) {
            return new WP_Error('not_elementor_page', __( 'This page is not built with Elementor', 'digispot-ai' ));
        }

        return $this->save_elementor_data($page_id, $elementor_data);
    }
}
