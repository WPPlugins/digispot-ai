<?php
if (!defined('ABSPATH')) exit;

class Digispot_Quick_SEO_Edit {

    private $hooks;

    public function __construct() {
        // Hooks
        include_once plugin_dir_path(__FILE__) . 'hooks.php';
        include_once plugin_dir_path(__FILE__) . 'save.php';
        $this->hooks = new Digispot_Quick_SEO_Hooks();
        // Note: save.php contains functions, not a class.
        // Assets are enqueued by Digispot_List_Table::enqueue_assets().
    }

    public function enqueue_assets($hook) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if($hook === 'edit.php' && $screen && in_array($screen->post_type, array('post', 'page'), true)){ // Only posts/pages list, not products or other CPTs
            // Enqueue WordPress Media Library
            wp_enqueue_media();
            $base = plugin_dir_url(__FILE__);
            wp_enqueue_script('quick-seo-edit-js', $base . 'js/quick-edit.js', ['jquery','inline-edit-post', 'media-editor'], '1.1.0', true);
            wp_localize_script('quick-seo-edit-js', 'digispotQuickEditData', [
                'nonce'      => wp_create_nonce('digispot_quick_edit_nonce'),
                'scoreNonce' => wp_create_nonce('digispot_quick_seo'),
                'ajaxUrl'    => admin_url('admin-ajax.php'),
                'reportUrl'  => admin_url('admin.php?page=digispot-ai#/seo-audit/'),
                'i18n'       => [
                    'loadFailed'     => __('Couldn’t load the SEO settings. Saving updates the post only; reopen Quick Edit to try again.', 'digispot-ai'),
                    'gradeExcellent' => __('SEO grade: Excellent', 'digispot-ai'),
                    'gradeFair'      => __('SEO grade: Fair', 'digispot-ai'),
                    'gradePoor'      => __('SEO grade: Poor', 'digispot-ai'),
                    'noCritical'     => __('No critical issues', 'digispot-ai'),
                    'noFeatured'     => __('This post has no featured image.', 'digispot-ai'),
                    'featuredFailed' => __('Couldn’t load the featured image. Try again.', 'digispot-ai'),
                    'mediaMissing'   => __('The media library isn’t available. Reload the page and try again.', 'digispot-ai'),
                    'mediaTitle'     => __('Select social cards image', 'digispot-ai'),
                    'mediaButton'    => __('Use this image', 'digispot-ai'),
                ],
            ]);
            digispot_register_design_tokens();
            wp_enqueue_style('quick-seo-edit-css', $base . 'css/quick-edit.css', array('digispot-tokens'), '1.1.0');

            // Add WordPress Media Library styles
            wp_enqueue_style('media-views');
            wp_enqueue_style('media');
        }
    }
}

// Booted by Digispot_List_Table::boot() (wp-admin only).