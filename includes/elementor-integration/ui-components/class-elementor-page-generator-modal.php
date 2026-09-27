<?php
/**
 * Elementor Page Generator Modal
 *
 * Full-screen modal for AI-powered page generation
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/elementor-integration/ui-components
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Elementor_Page_Generator_Modal {

    public function __construct() {
        // Enqueue modal assets
        add_action('elementor/editor/after_enqueue_scripts', array($this, 'enqueue_modal_assets'));
    }

    /**
     * Enqueue modal assets
     */
    public function enqueue_modal_assets() {
        // Modal JavaScript
        wp_enqueue_script(
            'digispot-ai-page-generator-modal',
            DIGISPOT_AI_PLUGIN_URL . 'includes/elementor-integration/assets/js/page-generator-modal.js',
            array('jquery', 'elementor-editor', 'elementor-common'),
            DIGISPOT_AI_VERSION,
            true
        );

        // Modal CSS
        digispot_register_design_tokens();
        wp_enqueue_style(
            'digispot-ai-page-generator-modal',
            DIGISPOT_AI_PLUGIN_URL . 'includes/elementor-integration/assets/css/page-generator-modal.css',
            array('digispot-tokens'),
            DIGISPOT_AI_VERSION
        );
    }
}

// Initialize only if Elementor is active
if (did_action('elementor/loaded')) {
    new Digispot_Elementor_Page_Generator_Modal();
}
