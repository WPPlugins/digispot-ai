<?php
/**
 * Template Patterns - Pre-built section templates (like Kadence patterns)
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/elementor-integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Template_Patterns {

    /**
     * Get all available patterns by category
     */
    public function get_patterns_catalog() {
        return array(
            'hero' => array(
                'hero_1' => array(
                    'name' => 'Image Left, Text Right',
                    'preview' => '',
                ),
                'hero_2' => array(
                    'name' => 'Centered with Background',
                    'preview' => '',
                ),
                'hero_3' => array(
                    'name' => 'Video Background',
                    'preview' => '',
                ),
            ),
            'features' => array(
                'features_1' => array(
                    'name' => '3-Column Icon Grid',
                    'preview' => '',
                ),
                'features_2' => array(
                    'name' => '4-Column Card Grid',
                    'preview' => '',
                ),
            ),
            'services' => array(
                'services_1' => array(
                    'name' => 'Card Grid with Hover',
                    'preview' => '',
                ),
            ),
            'testimonials' => array(
                'testimonials_1' => array(
                    'name' => 'Carousel',
                    'preview' => '',
                ),
            ),
            'cta' => array(
                'cta_1' => array(
                    'name' => 'Full Width Banner',
                    'preview' => '',
                ),
            ),
        );
    }

    /**
     * Get specific pattern template
     */
    public function get_pattern($pattern_id) {
        // TODO: Load pattern from JSON file or database
        return null;
    }

    /**
     * Suggest pattern combination for page type and business
     */
    public function suggest_pattern_combination($page_type, $business_type) {
        $combinations = array(
            'homepage' => array(
                'dentist'    => array('hero_2', 'services_1', 'testimonials_1', 'cta_1'),
                'restaurant' => array('hero_3', 'features_2', 'testimonials_1', 'cta_1'),
                'lawyer'     => array('hero_1', 'services_1', 'testimonials_1', 'cta_1'),
                'default'    => array('hero_1', 'features_1', 'testimonials_1', 'cta_1'),
            ),
        );

        $business_lower = strtolower($business_type);
        return $combinations[$page_type][$business_lower] ??
               $combinations[$page_type]['default'] ??
               array();
    }
}
