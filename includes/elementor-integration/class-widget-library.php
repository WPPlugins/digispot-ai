<?php
/**
 * Widget Library - Registry of Elementor widgets we can generate
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/elementor-integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Widget_Library {

    /**
     * Widget registry
     */
    private $widgets = array(
        // Hero Sections
        'hero_image_text' => array(
            'name'     => 'Hero with Image + Text',
            'category' => 'hero',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'hero',
                'heading_level' => 'h1',
                'word_budget'   => array(60, 140),
                'repeatable'    => false,
            ),
        ),
        'hero_video_background' => array(
            'name'     => 'Hero with Video Background',
            'category' => 'hero',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'hero',
                'heading_level' => 'h1',
                'word_budget'   => array(60, 140),
                'repeatable'    => false,
            ),
        ),
        'hero_split_screen' => array(
            'name'     => 'Hero Split Screen',
            'category' => 'hero',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'hero',
                'heading_level' => 'h1',
                'word_budget'   => array(60, 180),
                'repeatable'    => false,
            ),
        ),

        // Content Sections
        'features_grid' => array(
            'name'     => 'Features Grid (Icon + Text)',
            'category' => 'content',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'features',
                'heading_level' => 'h2',
                'item_heading'  => 'h3',
                'word_budget'   => array(120, 400),
                'repeatable'    => true,
            ),
        ),
        'services_cards' => array(
            'name'     => 'Services Card Layout',
            'category' => 'content',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'services',
                'heading_level' => 'h2',
                'item_heading'  => 'h3',
                'word_budget'   => array(150, 500),
                'schema'        => 'Service',
                'repeatable'    => true,
            ),
        ),
        'text_image_split' => array(
            'name'     => 'Text + Image Split',
            'category' => 'content',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'narrative',
                'heading_level' => 'h2',
                'word_budget'   => array(150, 450),
                'repeatable'    => false,
            ),
        ),
        'icon_boxes' => array(
            'name'     => 'Icon Box Grid',
            'category' => 'content',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'features',
                'heading_level' => 'h2',
                'item_heading'  => 'h3',
                'word_budget'   => array(100, 350),
                'repeatable'    => true,
            ),
        ),
        'faq_accordion' => array(
            'name'     => 'FAQ Accordion',
            'category' => 'content',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'faq',
                'heading_level' => 'h2',
                'item_heading'  => 'h3',
                'word_budget'   => array(150, 600),
                'schema'        => 'FAQPage',
                'repeatable'    => true,
            ),
        ),

        // Social Proof
        'testimonials_carousel' => array(
            'name'     => 'Testimonials Carousel',
            'category' => 'testimonials',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'proof',
                'heading_level' => 'h2',
                'word_budget'   => array(120, 400),
                'schema'        => 'Review',
                'repeatable'    => true,
            ),
        ),
        'testimonials_grid' => array(
            'name'     => 'Testimonials Grid',
            'category' => 'testimonials',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'proof',
                'heading_level' => 'h2',
                'word_budget'   => array(120, 400),
                'schema'        => 'Review',
                'repeatable'    => true,
            ),
        ),
        'reviews_showcase' => array(
            'name'     => 'Reviews Showcase',
            'category' => 'testimonials',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'proof',
                'heading_level' => 'h2',
                'word_budget'   => array(120, 400),
                'schema'        => 'Review',
                'repeatable'    => true,
            ),
        ),

        // Business
        'pricing_table' => array(
            'name'     => 'Pricing Table',
            'category' => 'business',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'pricing',
                'heading_level' => 'h2',
                'item_heading'  => 'h3',
                'word_budget'   => array(150, 500),
                'schema'        => 'Offer',
                'repeatable'    => true,
            ),
        ),
        'team_members' => array(
            'name'     => 'Team Members Grid',
            'category' => 'business',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'team',
                'heading_level' => 'h2',
                'item_heading'  => 'h3',
                'word_budget'   => array(150, 500),
                'schema'        => 'Person',
                'repeatable'    => true,
            ),
        ),
        'contact_form' => array(
            'name'     => 'Contact Form',
            'category' => 'business',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'contact',
                'heading_level' => 'h2',
                'word_budget'   => array(40, 150),
                'schema'        => 'ContactPoint',
                'repeatable'    => false,
            ),
        ),
        'google_maps' => array(
            'name'     => 'Google Maps Embed',
            'category' => 'business',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'location',
                'heading_level' => 'h2',
                'word_budget'   => array(0, 60),
                'schema'        => 'Place',
                'repeatable'    => false,
            ),
        ),

        // Media
        'image_gallery' => array(
            'name'     => 'Image Gallery',
            'category' => 'media',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'media',
                'heading_level' => 'h2',
                'word_budget'   => array(0, 120),
                'repeatable'    => true,
            ),
        ),
        'video_showcase' => array(
            'name'     => 'Video Showcase',
            'category' => 'media',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'media',
                'heading_level' => 'h2',
                'word_budget'   => array(40, 200),
                'schema'        => 'VideoObject',
                'repeatable'    => false,
            ),
        ),

        // CTAs
        'cta_banner' => array(
            'name'     => 'Call-to-Action Banner',
            'category' => 'cta',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'cta',
                'heading_level' => 'h2',
                'word_budget'   => array(30, 120),
                'repeatable'    => false,
            ),
        ),
        'cta_box' => array(
            'name'     => 'CTA Box',
            'category' => 'cta',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'cta',
                'heading_level' => 'h2',
                'word_budget'   => array(30, 120),
                'repeatable'    => false,
            ),
        ),
        'newsletter_signup' => array(
            'name'     => 'Newsletter Signup',
            'category' => 'cta',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'cta',
                'heading_level' => 'h2',
                'word_budget'   => array(30, 120),
                'repeatable'    => false,
            ),
        ),

        // Navigation
        'footer_columns' => array(
            'name'     => 'Footer with Columns',
            'category' => 'footer',
            'preview'  => '',
            'capabilities' => array(
                'role'          => 'footer',
                'heading_level' => 'h2',
                'word_budget'   => array(50, 250),
                'repeatable'    => true,
            ),
        ),
    );

    /**
     * Widgets with no JSON layout template.
     *
     * They stay in the registry because the UI lists them, but the generator
     * must never select one — get_widget_template() would WP_Error and, before
     * this flag existed, that killed the whole page (defect 3).
     *
     * Computed once against the widgets/ directory, then cached per request.
     *
     * @var array<string,bool>|null
     */
    private static $template_map = null;

    /**
     * Directory holding the widget layout templates.
     */
    private function templates_dir() {
        return DIGISPOT_AI_PLUGIN_DIR . 'includes/elementor-integration/widgets/';
    }

    /**
     * Whether this widget has a JSON layout template on disk.
     */
    public function has_template($widget_id) {
        if (null === self::$template_map) {
            self::$template_map = array();
            foreach (array_keys($this->widgets) as $id) {
                self::$template_map[$id] = file_exists($this->templates_dir() . $id . '.json');
            }
        }

        return !empty(self::$template_map[$widget_id]);
    }

    /**
     * Widget ids the generator is allowed to select: registered, with a
     * template on disk and a content schema.
     */
    public function get_generatable_widgets() {
        $ids = array();

        foreach (array_keys($this->widgets) as $id) {
            if ($this->has_template($id) && $this->get_widget_schema($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Capability metadata for a widget (role, heading levels, word budget,
     * schema type, repeatability). Used by the planner to select widgets.
     */
    public function get_widget_capabilities($widget_id) {
        return $this->widgets[$widget_id]['capabilities'] ?? null;
    }

    /**
     * Get all widgets
     *
     * Additive only: every field the /elementor/widgets response carried before
     * is still present, with `has_template` and `capabilities` added.
     */
    public function get_all_widgets() {
        $result = array();

        foreach ($this->widgets as $id => $widget) {
            $result[] = array_merge(
                array('id' => $id),
                $widget,
                array(
                    'fields_count' => count($this->get_widget_schema($id)['fields'] ?? array()),
                    'has_template' => $this->has_template($id),
                )
            );
        }

        return $result;
    }

    /**
     * Get widget template from JSON file
     */
    public function get_widget_template($widget_id) {
        $template_file = $this->templates_dir() . $widget_id . '.json';

        if (!file_exists($template_file)) {
            return new WP_Error('template_not_found', "Widget template not found: {$widget_id}");
        }

        $template = json_decode(file_get_contents($template_file), true);

        if (!is_array($template)) {
            return new WP_Error('template_invalid', "Widget template is not valid JSON: {$widget_id}");
        }

        return $template;
    }

    /**
     * Get widget schema (defines what data AI needs to provide)
     */
    public function get_widget_schema($widget_id) {
        $schemas = array(
            // subheading and alignment were removed: hero_image_text.json has
            // no placeholder for either, so the model was being charged for
            // fields that could never render (defect 14). The meta-description
            // fallback reads body_text, which the template does render.
            'hero_image_text' => array(
                'fields' => array(
                    'heading'     => 'string (60 chars max)',
                    'body_text'   => 'string (200 chars max)',
                    'button_text' => 'string (20 chars max)',
                    'button_url'  => 'url',
                    'image_url'   => 'url (optional)',
                ),
                'settings' => array(
                    'height'    => '600px',
                    'overlay'   => true,
                    'animation' => 'fadeInUp',
                ),
            ),

            'features_grid' => array(
                'fields' => array(
                    'section_heading'     => 'string (60 chars max)',
                    'section_subheading'  => 'string (120 chars max, optional)',
                    'items' => array(
                        'count' => 'int (3, 4, or 6)',
                        'each' => array(
                            'icon'        => 'string (FontAwesome class)',
                            'title'       => 'string (40 chars max)',
                            'description' => 'string (100 chars max)',
                        ),
                    ),
                ),
                'settings' => array(
                    'columns' => 3,
                    'gap'     => '30px',
                ),
            ),

            'services_cards' => array(
                'fields' => array(
                    'section_heading'     => 'string (60 chars max)',
                    'section_description' => 'string (150 chars max, optional)',
                    'items' => array(
                        'count' => 'int (3 or 4)',
                        'each' => array(
                            'title'       => 'string (50 chars max)',
                            'description' => 'string (150 chars max)',
                            'link_text'   => 'string (20 chars max)',
                            'link_url'    => 'url',
                            'image_url'   => 'url (optional)',
                        ),
                    ),
                ),
                'settings' => array(
                    'columns' => 3,
                ),
            ),

            'testimonials_carousel' => array(
                'fields' => array(
                    'section_heading'    => 'string (60 chars max)',
                    'section_subheading' => 'string (120 chars max, optional)',
                    'items' => array(
                        'count' => 'int (3-6)',
                        'each' => array(
                            'quote'        => 'string (200 chars max)',
                            'author_name'  => 'string (50 chars max)',
                            'author_title' => 'string (50 chars max)',
                            'author_image' => 'url (optional)',
                            'rating'       => 'int (1-5)',
                        ),
                    ),
                ),
                'settings' => array(
                    'autoplay' => true,
                    'speed'    => 5000,
                ),
            ),

            'cta_banner' => array(
                'fields' => array(
                    'heading'     => 'string (60 chars max)',
                    'subheading'  => 'string (120 chars max)',
                    'button_text' => 'string (20 chars max)',
                    'button_url'  => 'url',
                ),
                'settings' => array(
                    'background_color' => '#007BFF',
                    'text_color'       => '#FFFFFF',
                ),
            ),

            'text_image_split' => array(
                'fields' => array(
                    'eyebrow'      => 'string (30 chars max, optional)',
                    'heading'      => 'string (70 chars max)',
                    'body_text'    => 'string (400 chars max)',
                    'button_text'  => 'string (20 chars max, optional)',
                    'button_url'   => 'url (optional)',
                    'image_url'    => 'url (optional, resolved by the plugin)',
                    'image_alt'    => 'string (125 chars max)',
                    'text_position' => 'enum (left, right)',
                    'benefits_list' => array(
                        'count' => 'int (3-6, optional)',
                        'each' => array(
                            'icon' => 'string (FontAwesome class)',
                            'text' => 'string (60 chars max)',
                        ),
                    ),
                ),
            ),

            'faq_accordion' => array(
                'fields' => array(
                    'section_heading'     => 'string (60 chars max)',
                    'section_description' => 'string (150 chars max, optional)',
                    'footer_text'         => 'string (150 chars max, optional)',
                    // Named faq_items to match the template placeholder
                    // {{PLACEHOLDER:faq_items}}. The mapper also accepts
                    // `items` via REPEATER_SOURCES if a model ignores this.
                    'faq_items' => array(
                        'count' => 'int (5-12)',
                        'each' => array(
                            'question' => 'string (100 chars max)',
                            'answer'   => 'string (500 chars max)',
                        ),
                    ),
                ),
                'settings' => array(
                    'schema_markup' => 'FAQPage',
                ),
            ),

            'pricing_table' => array(
                'fields' => array(
                    'section_heading'    => 'string (60 chars max)',
                    'section_subheading' => 'string (150 chars max, optional)',
                    'tiers' => array(
                        'count' => 'int (3)',
                        'each' => array(
                            'plan_name'        => 'string (30 chars max)',
                            'plan_description' => 'string (80 chars max)',
                            'badge'            => 'string (15 chars max, optional)',
                            'price'            => 'string (10 chars max)',
                            'billing_period'   => 'string (20 chars max)',
                            'price_note'       => 'string (50 chars max, optional)',
                            'button_text'      => 'string (20 chars max)',
                            'button_url'       => 'url',
                            'features' => array(
                                'count' => 'int (5-12)',
                                'each' => array(
                                    'icon' => 'string (FontAwesome class)',
                                    'text' => 'string (60 chars max)',
                                ),
                            ),
                        ),
                    ),
                ),
                'settings' => array(
                    'columns' => 3,
                ),
            ),

            'hero_split_screen' => array(
                'fields' => array(
                    'badge'                  => 'string (30 chars max, optional)',
                    'heading'                => 'string (80 chars max)',
                    'subheading'             => 'string (200 chars max)',
                    'primary_button_text'    => 'string (25 chars max)',
                    'primary_button_url'     => 'url',
                    'secondary_button_text'  => 'string (25 chars max, optional)',
                    'secondary_button_url'   => 'url (optional)',
                    'trust_signal'           => 'string (100 chars max, optional)',
                    'hero_image_url'         => 'url (optional)',
                ),
                'settings' => array(
                    'height'    => '85vh',
                    'animation' => 'fadeInLeft',
                ),
            ),

            'testimonials_grid' => array(
                'fields' => array(
                    'section_heading' => 'string (60 chars max)',
                    'items' => array(
                        'count' => 'int (3, 6, or 9)',
                        'each' => array(
                            'quote'        => 'string (150 chars max)',
                            'author_name'  => 'string (50 chars max)',
                            'author_title' => 'string (50 chars max)',
                            'author_image' => 'url (optional)',
                            'rating'       => 'int (1-5)',
                        ),
                    ),
                ),
                'settings' => array(
                    'columns' => 3,
                ),
            ),

            'icon_boxes' => array(
                'fields' => array(
                    'section_heading' => 'string (60 chars max, optional)',
                    'items' => array(
                        'count' => 'int (3, 4, or 6)',
                        'each' => array(
                            'icon'        => 'string (FontAwesome class)',
                            'title'       => 'string (40 chars max)',
                            'description' => 'string (100 chars max)',
                        ),
                    ),
                ),
                'settings' => array(
                    'columns' => 3,
                ),
            ),

            'cta_box' => array(
                'fields' => array(
                    'heading'     => 'string (60 chars max)',
                    'description' => 'string (150 chars max)',
                    'button_text' => 'string (20 chars max)',
                    'button_url'  => 'url',
                ),
            ),

            'team_members' => array(
                'fields' => array(
                    'section_heading'    => 'string (60 chars max)',
                    'section_subheading' => 'string (150 chars max, optional)',
                    'members' => array(
                        'count' => 'int (3-8)',
                        'each' => array(
                            'name'         => 'string (50 chars max)',
                            'job_title'    => 'string (60 chars max)',
                            'bio'          => 'string (200 chars max)',
                            'photo_url'    => 'url (optional, resolved by the plugin)',
                            'photo_alt'    => 'string (125 chars max)',
                            'social_links' => array(
                                'count' => 'int (0-4, optional)',
                                'each' => array(
                                    'platform' => 'enum (linkedin, twitter, facebook, instagram, email, website)',
                                    'url'      => 'url',
                                ),
                            ),
                        ),
                    ),
                ),
                'settings' => array(
                    'columns'       => 3,
                    'schema_markup' => 'Person',
                ),
            ),

            // form_shortcode is resolved by the generator from the site's
            // installed form plugin — the AI is never asked for an ID it
            // cannot know.
            'contact_form' => array(
                'fields' => array(
                    'heading'     => 'string (60 chars max)',
                    'description' => 'string (150 chars max)',
                ),
            ),

            // address comes from the Local SEO profile, not from the model.
            'google_maps' => array(
                'fields' => array(
                    'section_heading' => 'string (60 chars max, optional)',
                ),
            ),
        );

        return $schemas[$widget_id] ?? null;
    }

    /**
     * Check if widget exists
     */
    public function widget_exists($widget_id) {
        return isset($this->widgets[$widget_id]);
    }

    /**
     * Get widgets by category
     */
    public function get_widgets_by_category($category) {
        $result = array();

        foreach ($this->widgets as $id => $widget) {
            if ($widget['category'] === $category) {
                $result[$id] = $widget;
            }
        }

        return $result;
    }
}
