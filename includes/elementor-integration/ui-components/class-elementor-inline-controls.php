<?php
/**
 * Elementor Inline AI Controls
 *
 * Adds inline AI buttons directly into widget control panels
 * Inline SEO controls shown next to the Elementor widget being edited.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/elementor-integration/ui-components
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Elementor_Inline_Controls {

    private $config;

    public function __construct() {
        // Check if API is configured
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai-services/class-ai-config-manager.php';
        $this->config = new Digispot_AI_Config_Manager();

        // Add inline controls to widgets
        add_action('elementor/element/after_section_end', array($this, 'add_ai_controls'), 10, 3);

        // Enqueue inline control assets
        add_action('elementor/editor/after_enqueue_scripts', array($this, 'enqueue_inline_assets'));
    }

    /**
     * Enqueue inline control assets
     */
    public function enqueue_inline_assets() {
        wp_enqueue_script(
            'digispot-ai-inline-controls',
            DIGISPOT_AI_PLUGIN_URL . 'includes/elementor-integration/assets/js/inline-controls.js',
            array('jquery', 'elementor-editor'),
            DIGISPOT_AI_VERSION,
            true
        );

        digispot_register_design_tokens();
        wp_enqueue_style(
            'digispot-ai-inline-controls',
            DIGISPOT_AI_PLUGIN_URL . 'includes/elementor-integration/assets/css/inline-controls.css',
            array('digispot-tokens'),
            DIGISPOT_AI_VERSION
        );

        // Localize data
        wp_localize_script('digispot-ai-inline-controls', 'digispotAIInline', array(
            'nonce'      => wp_create_nonce('wp_rest'),
            'restUrl'    => rest_url('digispot-ai/v1/'),
            'hasApiKey'  => $this->config->is_configured(),
            'settingsUrl' => admin_url('admin.php?page=digispot-ai-settings'),
        ));
    }

    /**
     * Add AI controls to specific widgets
     *
     * @param \Elementor\Widget_Base $element The widget instance
     * @param string $section_id Section ID
     * @param array $args Section arguments
     */
    public function add_ai_controls($element, $section_id, $args) {
        if (!$this->config->is_configured()) {
            return; // Don't add controls if API key not configured
        }

        $widget_type = $element->get_name();

        // Add controls based on widget type
        switch ($widget_type) {
            case 'heading':
                $this->add_heading_ai_controls($element, $section_id);
                break;

            case 'text-editor':
                $this->add_text_editor_ai_controls($element, $section_id);
                break;

            case 'image':
                $this->add_image_ai_controls($element, $section_id);
                break;

            case 'button':
                $this->add_button_ai_controls($element, $section_id);
                break;
        }
    }

    /**
     * Add AI controls to heading widget
     */
    private function add_heading_ai_controls($element, $section_id) {
        if ($section_id !== 'section_title') {
            return;
        }

        $element->start_controls_section(
            'digispot_ai_heading_section',
            array(
                'label' => '<i class="eicon-magic-wand"></i> DigiSpot AI',
                'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
            )
        );

        $element->add_control(
            'digispot_ai_heading_description',
            array(
                'type'            => \Elementor\Controls_Manager::RAW_HTML,
                'raw'             => '<div class="digispot-ai-inline-description">
                    <p>Use AI to generate SEO-optimized heading variations.</p>
                </div>',
                'content_classes' => 'digispot-ai-inline-info',
            )
        );

        $element->add_control(
            'digispot_ai_rewrite_heading',
            array(
                'label'       => 'Rewrite Heading',
                'type'        => \Elementor\Controls_Manager::BUTTON,
                'text'        => '<i class="eicon-magic-wand"></i> Generate Variations',
                'button_type' => 'default',
                'event'       => 'digispot:ai:rewrite-heading',
            )
        );

        $element->add_control(
            'digispot_ai_heading_style',
            array(
                'label'   => 'Writing Style',
                'type'    => \Elementor\Controls_Manager::SELECT,
                'default' => 'professional',
                'options' => array(
                    'professional' => 'Professional',
                    'casual'       => 'Casual',
                    'creative'     => 'Creative',
                    'persuasive'   => 'Persuasive',
                    'seo'          => 'SEO Optimized',
                ),
            )
        );

        $element->add_control(
            'digispot_ai_heading_variations',
            array(
                'label'   => 'Number of Variations',
                'type'    => \Elementor\Controls_Manager::NUMBER,
                'default' => 5,
                'min'     => 3,
                'max'     => 10,
            )
        );

        $element->end_controls_section();
    }

    /**
     * Add AI controls to text editor widget
     */
    private function add_text_editor_ai_controls($element, $section_id) {
        if ($section_id !== 'section_editor') {
            return;
        }

        $element->start_controls_section(
            'digispot_ai_text_section',
            array(
                'label' => '<i class="eicon-magic-wand"></i> DigiSpot AI',
                'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
            )
        );

        $element->add_control(
            'digispot_ai_text_description',
            array(
                'type'            => \Elementor\Controls_Manager::RAW_HTML,
                'raw'             => '<div class="digispot-ai-inline-description">
                    <p>AI-powered content transformation tools.</p>
                </div>',
                'content_classes' => 'digispot-ai-inline-info',
            )
        );

        $element->add_control(
            'digispot_ai_rephrase',
            array(
                'label'       => 'Rephrase Text',
                'type'        => \Elementor\Controls_Manager::BUTTON,
                'text'        => '<i class="eicon-text"></i> Rephrase',
                'button_type' => 'default',
                'event'       => 'digispot:ai:rephrase',
                'separator'   => 'before',
            )
        );

        $element->add_control(
            'digispot_ai_expand',
            array(
                'label'       => 'Expand Content',
                'type'        => \Elementor\Controls_Manager::BUTTON,
                'text'        => '<i class="eicon-plus-circle"></i> Expand',
                'button_type' => 'default',
                'event'       => 'digispot:ai:expand',
            )
        );

        $element->add_control(
            'digispot_ai_summarize',
            array(
                'label'       => 'Summarize Content',
                'type'        => \Elementor\Controls_Manager::BUTTON,
                'text'        => '<i class="eicon-minus-circle"></i> Summarize',
                'button_type' => 'default',
                'event'       => 'digispot:ai:summarize',
            )
        );

        $element->add_control(
            'digispot_ai_text_style',
            array(
                'label'     => 'Writing Style',
                'type'      => \Elementor\Controls_Manager::SELECT,
                'default'   => 'professional',
                'options'   => array(
                    'professional' => 'Professional',
                    'casual'       => 'Casual',
                    'technical'    => 'Technical',
                    'creative'     => 'Creative',
                    'simple'       => 'Simple',
                ),
                'separator' => 'before',
            )
        );

        $element->add_control(
            'digispot_ai_text_tone',
            array(
                'label'   => 'Tone',
                'type'    => \Elementor\Controls_Manager::SELECT,
                'default' => 'neutral',
                'options' => array(
                    'neutral'     => 'Neutral',
                    'friendly'    => 'Friendly',
                    'authoritative' => 'Authoritative',
                    'empathetic'  => 'Empathetic',
                    'enthusiastic' => 'Enthusiastic',
                ),
            )
        );

        $element->end_controls_section();
    }

    /**
     * Add AI controls to image widget
     */
    private function add_image_ai_controls($element, $section_id) {
        if ($section_id !== 'section_image') {
            return;
        }

        $element->start_controls_section(
            'digispot_ai_image_section',
            array(
                'label' => '<i class="eicon-magic-wand"></i> DigiSpot AI',
                'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
            )
        );

        $element->add_control(
            'digispot_ai_image_description',
            array(
                'type'            => \Elementor\Controls_Manager::RAW_HTML,
                'raw'             => '<div class="digispot-ai-inline-description">
                    <p>Generate SEO-optimized alt text for better accessibility and rankings.</p>
                </div>',
                'content_classes' => 'digispot-ai-inline-info',
            )
        );

        $element->add_control(
            'digispot_ai_generate_alt',
            array(
                'label'       => 'Generate Alt Text',
                'type'        => \Elementor\Controls_Manager::BUTTON,
                'text'        => '<i class="eicon-image"></i> Generate Alt Text',
                'button_type' => 'default',
                'event'       => 'digispot:ai:generate-alt',
            )
        );

        $element->add_control(
            'digispot_ai_alt_context',
            array(
                'label'       => 'Page Context (Optional)',
                'type'        => \Elementor\Controls_Manager::TEXTAREA,
                'placeholder' => 'e.g., "Homepage hero section for digital marketing agency"',
                'description' => 'Provide context to generate more relevant alt text.',
            )
        );

        $element->end_controls_section();
    }

    /**
     * Add AI controls to button widget
     */
    private function add_button_ai_controls($element, $section_id) {
        if ($section_id !== 'section_button') {
            return;
        }

        $element->start_controls_section(
            'digispot_ai_button_section',
            array(
                'label' => '<i class="eicon-magic-wand"></i> DigiSpot AI',
                'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
            )
        );

        $element->add_control(
            'digispot_ai_button_description',
            array(
                'type'            => \Elementor\Controls_Manager::RAW_HTML,
                'raw'             => '<div class="digispot-ai-inline-description">
                    <p>Generate compelling call-to-action text.</p>
                </div>',
                'content_classes' => 'digispot-ai-inline-info',
            )
        );

        $element->add_control(
            'digispot_ai_optimize_cta',
            array(
                'label'       => 'Optimize CTA',
                'type'        => \Elementor\Controls_Manager::BUTTON,
                'text'        => '<i class="eicon-magic-wand"></i> Optimize Button Text',
                'button_type' => 'default',
                'event'       => 'digispot:ai:optimize-cta',
            )
        );

        $element->add_control(
            'digispot_ai_cta_goal',
            array(
                'label'       => 'Button Goal',
                'type'        => \Elementor\Controls_Manager::SELECT,
                'default'     => 'generic',
                'options'     => array(
                    'generic'     => 'Generic CTA',
                    'purchase'    => 'Purchase / Buy',
                    'signup'      => 'Sign Up / Register',
                    'download'    => 'Download',
                    'contact'     => 'Contact / Inquiry',
                    'learn_more'  => 'Learn More / Info',
                ),
            )
        );

        $element->end_controls_section();
    }
}

// Initialize only if Elementor is active
if (did_action('elementor/loaded')) {
    new Digispot_Elementor_Inline_Controls();
}
