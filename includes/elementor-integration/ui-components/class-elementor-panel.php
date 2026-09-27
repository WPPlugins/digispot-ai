<?php
/**
 * Elementor Panel Integration
 *
 * Adds DigiSpot AI panel to Elementor's left sidebar (like Rank Math)
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/elementor-integration/ui-components
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Elementor_Panel {

    public function __construct() {
        // Register panel after Elementor loads
        add_action('elementor/editor/after_enqueue_scripts', array($this, 'enqueue_panel_assets'));
        add_action('elementor/editor/footer', array($this, 'render_panel_template'));
    }

    /**
     * Enqueue panel assets
     */
    public function enqueue_panel_assets() {
        // Panel JS
        wp_enqueue_script(
            'digispot-ai-panel',
            DIGISPOT_AI_PLUGIN_URL . 'includes/elementor-integration/assets/js/panel.js',
            array('jquery', 'elementor-editor'),
            DIGISPOT_AI_VERSION,
            true
        );

        // Shared design tokens so the panel resolves the same --ds-* palette/fonts.
        digispot_register_design_tokens();

        // Panel CSS (depends on tokens so the variables load first)
        wp_enqueue_style(
            'digispot-ai-panel',
            DIGISPOT_AI_PLUGIN_URL . 'includes/elementor-integration/assets/css/panel.css',
            array('digispot-tokens'),
            DIGISPOT_AI_VERSION
        );

        // Check if API key is configured
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai-services/class-ai-config-manager.php';
        $config = new Digispot_AI_Config_Manager();

        // Localize data
        wp_localize_script('digispot-ai-panel', 'digispotAIPanel', array(
            'nonce'         => wp_create_nonce('wp_rest'),
            'restUrl'       => rest_url('digispot-ai/v1/'),
            'actions'       => $this->get_available_actions(),
            'hasApiKey'     => $config->is_configured(),
            'settingsUrl'   => admin_url('admin.php?page=digispot-ai-settings'),
        ));
    }

    /**
     * Get available AI actions
     */
    private function get_available_actions() {
        return array(
            array(
                'id'          => 'generate_page',
                'label'       => 'Generate Full Page',
                'description' => 'Create entire page with AI',
                'icon'        => 'eicon-magic-wand',
                'context'     => 'global',
            ),
            array(
                'id'          => 'rephrase_text',
                'label'       => 'Rephrase Text',
                'description' => 'Rewrite selected text',
                'icon'        => 'eicon-text',
                'context'     => 'widget',
                'widgetTypes' => array('text-editor', 'heading'),
            ),
            array(
                'id'          => 'rewrite_heading',
                'label'       => 'Rewrite Heading',
                'description' => 'SEO-optimized heading',
                'icon'        => 'eicon-heading',
                'context'     => 'widget',
                'widgetTypes' => array('heading'),
            ),
            array(
                'id'          => 'optimize_section',
                'label'       => 'Optimize Section',
                'description' => 'Improve section content',
                'icon'        => 'eicon-settings',
                'context'     => 'section',
            ),
            array(
                'id'          => 'expand_content',
                'label'       => 'Expand Content',
                'description' => 'Add more details',
                'icon'        => 'eicon-plus-circle',
                'context'     => 'widget',
                'widgetTypes' => array('text-editor'),
            ),
            array(
                'id'          => 'generate_alt_text',
                'label'       => 'Generate Alt Text',
                'description' => 'SEO alt text for images',
                'icon'        => 'eicon-image',
                'context'     => 'widget',
                'widgetTypes' => array('image'),
            ),
        );
    }

    /**
     * Render panel template (injected into Elementor)
     */
    public function render_panel_template() {
        ?>
        <script type="text/template" id="tmpl-digispot-ai-panel">
            <div id="digispot-ai-panel" class="elementor-panel-category">
                <div class="digispot-ai-panel-header">
                    <div class="digispot-ai-logo">
                        <img src="<?php echo esc_url(DIGISPOT_AI_PLUGIN_URL . 'includes/assets/images/digispot-ai-logo.svg'); ?>" alt="DigiSpot AI Logo" style="width:24px; height:24px;" />
                    </div>
                    <h3>DigiSpot AI</h3>
                </div>

                <div class="digispot-ai-panel-body">
                    <# if (!digispotAIPanel.hasApiKey) { #>
                        <div class="digispot-ai-no-key">
                            <i class="eicon-info-circle-o"></i>
                            <p>API key not configured</p>
                            <a href="{{ digispotAIPanel.settingsUrl }}" target="_blank" class="elementor-button elementor-button-success">
                                <i class="eicon-settings"></i>
                                Configure API Key
                            </a>
                        </div>
                    <# } else { #>
                        <div class="digispot-ai-actions">
                            <# _.each(digispotAIPanel.actions, function(action) { #>
                                <div class="digispot-ai-action" data-action="{{ action.id }}" data-context="{{ action.context }}">
                                    <div class="action-icon">
                                        <i class="{{ action.icon }}"></i>
                                    </div>
                                    <div class="action-content">
                                        <h4>{{ action.label }}</h4>
                                        <p>{{ action.description }}</p>
                                    </div>
                                    <button class="elementor-button digispot-ai-trigger" data-action="{{ action.id }}">
                                        <i class="eicon-magic-wand"></i>
                                    </button>
                                </div>
                            <# }); #>
                        </div>

                        <div class="digispot-ai-current-context">
                            <h4><i class="eicon-info-circle"></i> Current Selection</h4>
                            <div id="digispot-ai-context-info">
                                <p class="no-selection">Select an element to see available AI actions</p>
                            </div>
                        </div>

                        <div class="digispot-ai-tips">
                            <h4><i class="eicon-lightbulb"></i> Quick Tips</h4>
                            <ul>
                                <li>Select a heading to generate SEO-optimized versions</li>
                                <li>Select text to rephrase or expand content</li>
                                <li>Use "Generate Full Page" to create complete layouts</li>
                            </ul>
                        </div>
                    <# } #>
                </div>
            </div>
        </script>
        <?php
    }
}

// Initialize only if Elementor is active
if (did_action('elementor/loaded')) {
    new Digispot_Elementor_Panel();
}
