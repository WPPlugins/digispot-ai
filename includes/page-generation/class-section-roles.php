<?php
/**
 * Section roles — the renderer-neutral vocabulary.
 *
 * The outline stage speaks roles ("hero", "faq", "proof"), never widget ids
 * ("hero_split_screen"). Each renderer maps roles onto its own primitives:
 * Elementor onto widget templates, Gutenberg onto core blocks. This is what
 * lets one planning pipeline serve every builder.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/page-generation
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Section_Roles {

    const HERO        = 'hero';
    const NARRATIVE   = 'narrative';
    const FEATURES    = 'features';
    const SERVICES    = 'services';
    const PROOF       = 'proof';
    const FAQ         = 'faq';
    const TEAM        = 'team';
    const PRICING     = 'pricing';
    const CTA         = 'cta';
    const CONTACT     = 'contact';
    const LOCATION    = 'location';
    const MEDIA       = 'media';

    /**
     * Role definitions. Renderer-independent: heading levels, word budgets and
     * whether the role repeats are properties of the *content*, not the builder.
     *
     * `content_shape` tells a renderer what data to expect:
     *   'prose'    — heading + body + optional CTA
     *   'cards'    — heading + repeated {title, description, icon}
     *   'qa'       — heading + repeated {question, answer}
     *   'quotes'   — heading + repeated {quote, author_name, author_title, rating}
     *   'people'   — heading + repeated {name, job_title, bio}
     *   'tiers'    — heading + repeated {plan_name, price, features[]}
     *   'action'   — heading + description + single button
     *   'embed'    — heading + plugin-supplied payload (map, form)
     */
    private static $roles = array(
        self::HERO => array(
            'label'         => 'Hero',
            'heading_level' => 'h1',
            'content_shape' => 'prose',
            'word_budget'   => array(60, 180),
            'repeatable'    => false,
            'schema'        => '',
        ),
        self::NARRATIVE => array(
            'label'         => 'Narrative / explainer',
            'heading_level' => 'h2',
            'content_shape' => 'prose',
            'word_budget'   => array(150, 450),
            'repeatable'    => false,
            'schema'        => '',
        ),
        self::FEATURES => array(
            'label'         => 'Features / benefits',
            'heading_level' => 'h2',
            'item_heading'  => 'h3',
            'content_shape' => 'cards',
            'word_budget'   => array(100, 400),
            'repeatable'    => true,
            'schema'        => '',
        ),
        self::SERVICES => array(
            'label'         => 'Services',
            'heading_level' => 'h2',
            'item_heading'  => 'h3',
            'content_shape' => 'cards',
            'word_budget'   => array(150, 500),
            'repeatable'    => true,
            'schema'        => 'Service',
        ),
        self::PROOF => array(
            'label'         => 'Social proof',
            'heading_level' => 'h2',
            'content_shape' => 'quotes',
            'word_budget'   => array(120, 400),
            'repeatable'    => true,
            'schema'        => 'Review',
        ),
        self::FAQ => array(
            'label'         => 'FAQ',
            'heading_level' => 'h2',
            'item_heading'  => 'h3',
            'content_shape' => 'qa',
            'word_budget'   => array(150, 600),
            'repeatable'    => true,
            'schema'        => 'FAQPage',
        ),
        self::TEAM => array(
            'label'         => 'Team',
            'heading_level' => 'h2',
            'item_heading'  => 'h3',
            'content_shape' => 'people',
            'word_budget'   => array(150, 500),
            'repeatable'    => true,
            'schema'        => 'Person',
        ),
        self::PRICING => array(
            'label'         => 'Pricing',
            'heading_level' => 'h2',
            'item_heading'  => 'h3',
            'content_shape' => 'tiers',
            'word_budget'   => array(150, 500),
            'repeatable'    => true,
            'schema'        => 'Offer',
        ),
        self::CTA => array(
            'label'         => 'Call to action',
            'heading_level' => 'h2',
            'content_shape' => 'action',
            'word_budget'   => array(30, 120),
            'repeatable'    => false,
            'schema'        => '',
        ),
        self::CONTACT => array(
            'label'         => 'Contact',
            'heading_level' => 'h2',
            'content_shape' => 'embed',
            'word_budget'   => array(40, 150),
            'repeatable'    => false,
            'schema'        => 'ContactPoint',
        ),
        self::LOCATION => array(
            'label'         => 'Location / map',
            'heading_level' => 'h2',
            'content_shape' => 'embed',
            'word_budget'   => array(0, 60),
            'repeatable'    => false,
            'schema'        => 'Place',
        ),
        self::MEDIA => array(
            'label'         => 'Media',
            'heading_level' => 'h2',
            'content_shape' => 'prose',
            'word_budget'   => array(0, 120),
            'repeatable'    => true,
            'schema'        => '',
        ),
    );

    /** All role slugs. */
    public static function all() {
        return array_keys(self::$roles);
    }

    /** Definition for one role, or null. */
    public static function get($role) {
        return self::$roles[$role] ?? null;
    }

    public static function exists($role) {
        return isset(self::$roles[$role]);
    }

    /** Full map, for the capabilities endpoint. */
    public static function all_definitions() {
        return self::$roles;
    }

    /** The content shape a role produces. */
    public static function shape($role) {
        return self::$roles[$role]['content_shape'] ?? 'prose';
    }

    /** Schema.org type a role implies, or ''. */
    public static function schema($role) {
        return self::$roles[$role]['schema'] ?? '';
    }

    /**
     * Content schema for a role: the fields the AI is asked to fill.
     *
     * Renderer-independent by design — the same copy feeds Elementor widgets
     * or Gutenberg blocks. Format matches the existing widget-library schema
     * strings so Digispot_Content_Mapper::validate_content() applies unchanged.
     */
    public static function content_schema($role) {
        $shapes = array(
            'prose' => array(
                'fields' => array(
                    'heading'     => 'string (70 chars max)',
                    'body_text'   => 'string (400 chars max)',
                    'button_text' => 'string (25 chars max, optional)',
                    'button_url'  => 'url (optional)',
                ),
            ),
            'cards' => array(
                'fields' => array(
                    'section_heading'    => 'string (60 chars max)',
                    'section_subheading' => 'string (150 chars max, optional)',
                    'items' => array(
                        'count' => 'int (3-6)',
                        'each'  => array(
                            'icon'        => 'string (FontAwesome 5 solid class)',
                            'title'       => 'string (50 chars max)',
                            'description' => 'string (150 chars max)',
                        ),
                    ),
                ),
            ),
            'qa' => array(
                'fields' => array(
                    'section_heading' => 'string (60 chars max)',
                    'faq_items' => array(
                        'count' => 'int (5-10)',
                        'each'  => array(
                            'question' => 'string (100 chars max)',
                            'answer'   => 'string (500 chars max)',
                        ),
                    ),
                ),
            ),
            'quotes' => array(
                'fields' => array(
                    'section_heading' => 'string (60 chars max)',
                    'testimonials' => array(
                        'count' => 'int (3-6)',
                        'each'  => array(
                            'quote'        => 'string (200 chars max)',
                            'author_name'  => 'string (50 chars max)',
                            'author_title' => 'string (60 chars max)',
                            'rating'       => 'int (1-5)',
                        ),
                    ),
                ),
            ),
            'people' => array(
                'fields' => array(
                    'section_heading' => 'string (60 chars max)',
                    'members' => array(
                        'count' => 'int (3-8)',
                        'each'  => array(
                            'name'      => 'string (50 chars max)',
                            'job_title' => 'string (60 chars max)',
                            'bio'       => 'string (200 chars max)',
                        ),
                    ),
                ),
            ),
            'tiers' => array(
                'fields' => array(
                    'section_heading' => 'string (60 chars max)',
                    'tiers' => array(
                        'count' => 'int (3)',
                        'each'  => array(
                            'plan_name'        => 'string (30 chars max)',
                            'plan_description' => 'string (80 chars max)',
                            'price'            => 'string (10 chars max)',
                            'billing_period'   => 'string (20 chars max)',
                            'button_text'      => 'string (20 chars max)',
                            'button_url'       => 'url',
                            'features'         => array(
                                'count' => 'int (4-8)',
                                'each'  => array('text' => 'string (60 chars max)'),
                            ),
                        ),
                    ),
                ),
            ),
            'action' => array(
                'fields' => array(
                    'heading'     => 'string (60 chars max)',
                    'description' => 'string (150 chars max)',
                    'button_text' => 'string (20 chars max)',
                    'button_url'  => 'url',
                ),
            ),
            'embed' => array(
                'fields' => array(
                    'heading'     => 'string (60 chars max)',
                    'description' => 'string (150 chars max, optional)',
                ),
            ),
        );

        return $shapes[self::shape($role)] ?? $shapes['prose'];
    }
}
