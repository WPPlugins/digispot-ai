<?php
if (!defined('ABSPATH')) exit;

class Digispot_Quick_SEO_Edit {

    private $hooks;

    public function __construct() {
        // Debug: Log that the class is being initialized
        Digispot_Logger::debug( 'Digispot Quick Edit: Class Digispot_Quick_SEO_Edit initialized' );
        
        // Hooks
        include_once plugin_dir_path(__FILE__) . 'hooks.php';
        include_once plugin_dir_path(__FILE__) . 'save.php';
        
        $this->hooks = new Digispot_Quick_SEO_Hooks();
        // Note: save.php contains functions, not a class

        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        
        Digispot_Logger::info( 'Digispot Quick Edit: Hooks registered and assets enqueued' );
    }

    public function enqueue_assets($hook) {
        Digispot_Logger::debug( 'Digispot Quick Edit: enqueue_assets called with hook: ' . $hook );
        
        if($hook === 'edit.php'){ // Only posts/pages list
            Digispot_Logger::debug( 'Digispot Quick Edit: Enqueuing assets for edit.php' );
            
            // Enqueue WordPress Media Library
            wp_enqueue_media();
            
            $plugin_url = plugin_dir_url(dirname(dirname(__FILE__)));
            wp_enqueue_script('quick-seo-edit-js', $plugin_url . 'includes/digispot-quick-seo-edit/js/quick-edit.js', ['jquery','inline-edit-post', 'media-editor'], '1.0.2', true);
            wp_localize_script('quick-seo-edit-js', 'digispotQuickEditData', [
                'nonce' => wp_create_nonce('digispot_quick_edit_nonce'),
                'ajaxUrl' => admin_url('admin-ajax.php')
            ]);
            wp_enqueue_script('digispot-ai-bulk-seo-edit', $plugin_url . 'includes/digispot-quick-seo-edit/js/bulk-edit.js', ['jquery','inline-edit-post'], '1.0', true);
            digispot_register_design_tokens();
            wp_enqueue_style('quick-seo-edit-css', $plugin_url . 'includes/digispot-quick-seo-edit/css/quick-edit.css', array('digispot-tokens'), '1.0.3');

            // Add WordPress Media Library styles
            wp_enqueue_style('media-views');
            wp_enqueue_style('media');
        } else {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Digispot_Logger::debug( 'Digispot Quick Edit: Not enqueuing assets - hook is: ' . $hook );
            }
        }
    }
}

// Initialize only in admin area
if (is_admin()) {
    new Digispot_Quick_SEO_Edit();
}