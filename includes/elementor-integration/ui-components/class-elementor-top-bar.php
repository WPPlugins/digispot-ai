<?php
/**
 * Elementor Top Bar Integration
 *
 * Adds "AI Generate Page" button to Elementor's top bar
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/elementor-integration/ui-components
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Elementor_Top_Bar {

    public function __construct() {
        add_action('elementor/editor/after_enqueue_scripts', array($this, 'enqueue_assets'));
    }

    /**
     * Enqueue assets. The button JS/CSS are small, so they ride on src-less
     * handles via wp_add_inline_script() / wp_add_inline_style().
     */
    public function enqueue_assets() {
        wp_register_script('digispot-ai-top-bar', false, array('jquery', 'elementor-editor'), DIGISPOT_AI_VERSION, true);
        wp_enqueue_script('digispot-ai-top-bar');
        // The label is passed in as data; the script builds the button with .text() so it is never parsed as HTML.
        wp_add_inline_script('digispot-ai-top-bar', 'window.digispotAiTopBarLabel = ' . wp_json_encode(__('AI Generate Page', 'digispot-ai')) . ';', 'before');
        wp_add_inline_script('digispot-ai-top-bar', $this->button_js());

        wp_register_style('digispot-ai-top-bar', false, array(), DIGISPOT_AI_VERSION);
        wp_enqueue_style('digispot-ai-top-bar');
        wp_add_inline_style('digispot-ai-top-bar', $this->button_css());
    }

    private function button_js() {
        return <<<'JS'
jQuery(window).on('elementor:init', function() {
    // Add button to top bar
    elementor.once('preview:loaded', function() {
        var $topBar = jQuery('#elementor-panel-header-menu-button');

        var label = window.digispotAiTopBarLabel || 'AI Generate Page';
        var $aiButton = jQuery('<div>', {
            id: 'digispot-ai-top-bar-button',
            class: 'elementor-panel-footer-tool tooltip-target',
            'data-tooltip': label
        }).append('<i class="eicon-magic-wand"></i>', jQuery('<span>').text(label));

        $aiButton.on('click', function(e) {
            e.preventDefault();
            // Trigger page generator modal
            window.dispatchEvent(new CustomEvent('digispot-ai-open-page-generator'));
        });

        // Insert before preview button
        $topBar.before($aiButton);
    });
});
JS;
    }

    private function button_css() {
        return <<<'CSS'
#digispot-ai-top-bar-button {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 0 15px;
    height: 40px;
    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    color: #fff;
    border-radius: 3px;
    cursor: pointer;
    transition: all 0.3s ease;
    margin-right: 10px;
}
#digispot-ai-top-bar-button:hover {
    background: linear-gradient(135deg, #764ba2 0%, #667eea 100%);
    transform: translateY(-1px);
    box-shadow: 0 4px 12px rgba(102, 126, 234, 0.4);
}
#digispot-ai-top-bar-button i {
    font-size: 16px;
}
#digispot-ai-top-bar-button span {
    font-weight: 500;
    font-size: 13px;
}
CSS;
    }
}

if (did_action('elementor/loaded')) {
    new Digispot_Elementor_Top_Bar();
}
