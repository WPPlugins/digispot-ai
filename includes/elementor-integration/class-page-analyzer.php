<?php
/**
 * Page Analyzer - Analyzes user description to determine intent
 *
 * Location is never guessed from the description (defect 11 — "Affordable
 * Dental Care" used to become the location "Affordable"). Business type is
 * different: the *current request* wins when the description names an
 * industry, otherwise the Local SEO / schema profile is the default. Profile-
 * first resolution made every generated page inherit setup (e.g. a dental
 * clinic) even when the owner asked for a taxi homepage.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/elementor-integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Page_Analyzer {

    /**
     * Location scope values.
     *
     * SCOPE_NONE is first-class: an online-only business must have location
     * removed from the prompt entirely, not replaced with "your area" filler.
     */
    const SCOPE_NONE            = 'none';
    const SCOPE_SINGLE_LOCATION = 'single_location';
    const SCOPE_SERVICE_AREA    = 'service_area';

    /** Confidence in the resolved business profile. */
    const CONFIDENCE_EXPLICIT = 'explicit'; // user typed it into this request
    const CONFIDENCE_PROFILE  = 'profile';  // saved during setup
    const CONFIDENCE_INFERRED = 'inferred'; // matched from the description
    const CONFIDENCE_FALLBACK = 'fallback'; // nothing known

    /** Cached site business profile for this request. */
    private static $profile_cache = null;

    /**
     * Analyze user description and extract intent, design style, color palette, and structure.
     *
     * @param string $description User's page description
     * @param array $options      Additional options
     * @param object|null $invoker Optional Digispot_AI_Invoker
     * @return array Intent data including design_style, color_palette, typography, and sections
     */
    public function analyze($description, $options = array(), $invoker = null) {
        if (is_array($description)) {
            $options     = $description;
            $description = $options['description'] ?? '';
        }
        $page_type     = $options['page_type'] ?? $this->detect_page_type($description);
        $business_info = isset($options['business_info']) && is_array($options['business_info'])
            ? $options['business_info']
            : array();
        $context_mode  = $options['context_mode'] ?? 'site';

        $profile = ('fresh' === $context_mode)
            ? array('brand_name' => '', 'business_type' => '', 'city' => '', 'region' => '', 'country' => '', 'source' => 'fresh')
            : $this->get_site_profile();

        // 1. Initial heuristic extraction
        $business_type = $this->resolve_business_type($description, $business_info, $profile);
        $location      = $this->resolve_location($business_info, $profile);
        $keywords      = $this->extract_keywords($description);
        $page_title    = $this->generate_page_title($description, $business_type['label'], $page_type);

        $explicit_brand = !empty($business_info['name']) ? sanitize_text_field((string) $business_info['name']) : '';
        $brand_name     = $explicit_brand !== '' ? $explicit_brand : (string) ($profile['brand_name'] ?? '');

        if (empty($explicit_brand)
            && self::CONFIDENCE_INFERRED === $business_type['confidence']
            && !$this->same_industry($business_type['label'], $profile['business_type'] ?: $brand_name)
        ) {
            $brand_name = '';
        }

        $keywords = $this->prefer_topic_keyword($keywords, $business_type['label']);

        // 2. AI-driven analysis: Understand what website to build, what design & colors to use
        $ai_analysis = null;
        if ($invoker instanceof Digispot_AI_Invoker) {
            $ai_analysis = $this->analyze_with_ai($description, $options, $invoker);
        }

        if (is_array($ai_analysis) && !empty($ai_analysis['business_type'])) {
            $business_type['label']      = sanitize_text_field($ai_analysis['business_type']);
            $business_type['confidence'] = self::CONFIDENCE_EXPLICIT;

            if (empty($explicit_brand) && !empty($ai_analysis['brand_name'])) {
                $brand_name = sanitize_text_field($ai_analysis['brand_name']);
            }

            $website_purpose = !empty($ai_analysis['website_purpose']) ? sanitize_text_field($ai_analysis['website_purpose']) : '';
            $design_style    = !empty($ai_analysis['design_style']) ? sanitize_text_field($ai_analysis['design_style']) : 'modern_minimal';
            $color_palette   = !empty($ai_analysis['color_palette']) && is_array($ai_analysis['color_palette'])
                ? $this->sanitize_palette($ai_analysis['color_palette'])
                : null;
            $typography      = !empty($ai_analysis['typography']) && is_array($ai_analysis['typography'])
                ? $this->sanitize_typography($ai_analysis['typography'])
                : null;
            $sections        = !empty($ai_analysis['sections']) && is_array($ai_analysis['sections'])
                ? $this->validate_ai_sections($ai_analysis['sections'], $page_type)
                : null;

            if (!empty($ai_analysis['keywords']) && is_array($ai_analysis['keywords'])) {
                $keywords = array_slice(array_map('sanitize_text_field', $ai_analysis['keywords']), 0, 5);
            }

            // Prefer an AI-written WordPress/SEO title over "{Industry}" stubs.
            if (!empty($ai_analysis['page_title'])) {
                $ai_title = sanitize_text_field($ai_analysis['page_title']);
                if (mb_strlen($ai_title) >= 8 && mb_strlen($ai_title) <= 70) {
                    $page_title = $ai_title;
                }
            } elseif (!empty($brand_name) && $brand_name !== $business_type['label']) {
                $page_title = $this->generate_page_title($description, $brand_name, $page_type);
            }
        } else {
            // Deterministic, industry-aware design and palette engine fallback
            $preset          = $this->resolve_design_and_palette($business_type['label'], $description);
            $website_purpose = 'Professional online presence for ' . $business_type['label'];
            $design_style    = $preset['design_style'];
            $color_palette   = $preset['color_palette'];
            $typography      = $preset['typography'];
            $sections        = null;
            if (!empty($brand_name) && $brand_name !== $business_type['label']) {
                $page_title = $this->generate_page_title($description, $brand_name, $page_type);
            }
        }

        return array(
            'page_type'       => $page_type,
            'business_type'   => $business_type['label'],
            'location'        => $location['label'],
            'location_scope'  => $location['scope'],
            'location_parts'  => $location['parts'],
            'brand_name'      => $brand_name,
            'confidence'      => $business_type['confidence'],
            'keywords'        => $keywords,
            'primary_keyword' => $keywords[0] ?? '',
            'page_title'      => $page_title,
            'description'     => $description,
            'context_mode'    => $context_mode,
            'website_purpose' => $website_purpose,
            'design_style'    => $design_style,
            'color_palette'   => $color_palette,
            'typography'      => $typography,
            'sections'        => $sections,
        );
    }

    /**
     * AI Analysis step: ask the model to analyze what website to build,
     * what design style to use, what colors to use, and what sections to include.
     *
     * @param string $description
     * @param array  $options
     * @param Digispot_AI_Invoker $invoker
     * @return array|null
     */
    public function analyze_with_ai($description, $options, $invoker) {
        if (!($invoker instanceof Digispot_AI_Invoker) || !$invoker->has_budget()) {
            return null;
        }

        $page_type     = $options['page_type'] ?? 'homepage';
        $business_info = $options['business_info'] ?? array();

        $prompt = "You are an elite creative director and digital brand strategist analyzing a website brief.\n\n"
            . "USER BRIEF:\n\"" . str_replace(array('\\', '"'), array('\\\\', '\\"'), wp_strip_all_tags((string) $description)) . "\"\n\n"
            . "PAGE TYPE: " . $page_type . "\n";

        if (!empty($business_info)) {
            $prompt .= "BUSINESS INFO: " . wp_json_encode($business_info) . "\n";
        }

        $prompt .= "\nDecide the following based on the user's brief:\n"
            . "1. What website to build: exact industry, brand name, and core purpose.\n"
            . "2. What design style to use: choose one (e.g. 'warm_artisan', 'luxury_sleek', 'modern_minimal', 'bold_vibrant', 'corporate_trust', 'playful_creative', 'eco_natural').\n"
            . "3. What typography to use: select high-converting Google Font heading and body font pairing (e.g. 'Playfair Display' & 'Inter', 'Outfit' & 'Plus Jakarta Sans', 'Montserrat' & 'Inter', 'Merriweather' & 'Open Sans').\n"
            . "4. What colors to use: choose a cohesive 6-color palette (hex codes):\n"
            . "   - primary: Core brand color (tailored to the industry, e.g. #C2410C for Italian/pizza, #0F172A for luxury travel, #0D9488 for healthcare, #6366F1 for tech)\n"
            . "   - primary_hover: Complementary hover tone\n"
            . "   - secondary: Supporting brand tone\n"
            . "   - accent: Contrast highlight color for badges and CTAs\n"
            . "   - background: Main background color (#FFFFFF or #0F172A)\n"
            . "   - surface: Subtle alternating card/section background (#F8FAFC, #FFFDF7, #1E293B)\n"
            . "   - text: Main text color (#1E293B, #F8FAFC for dark mode)\n"
            . "   - text_muted: Subtitle text color (#64748B, #94A3B8)\n"
            . "5. What sections to build in order (4–9 sections). Rules:\n"
            . "   - First section MUST be a hero (hero_image_text or hero_split_screen).\n"
            . "   - End with a CTA (cta_banner or cta_box) unless this is a contact_page.\n"
            . "   - Match the brief (booking → contact_form, pricing → pricing_table, FAQ → faq_accordion, team → team_members).\n"
            . "   - Do not repeat the same widget_type back-to-back.\n"
            . "   Available widgets: hero_image_text, hero_split_screen, services_cards, features_grid, icon_boxes, text_image_split, pricing_table, testimonials_carousel, testimonials_grid, team_members, faq_accordion, contact_form, google_maps, cta_banner, cta_box.\n"
            . "6. page_title: a human WordPress page title (8–60 chars), brand-led when possible — not a bare industry label.\n\n"
            . "Return ONLY valid JSON matching this schema:\n"
            . "{\n"
            . "  \"business_type\": \"string\",\n"
            . "  \"brand_name\": \"string\",\n"
            . "  \"page_title\": \"string\",\n"
            . "  \"website_purpose\": \"string\",\n"
            . "  \"design_style\": \"string\",\n"
            . "  \"color_palette\": {\n"
            . "    \"primary\": \"#HEX\",\n"
            . "    \"primary_hover\": \"#HEX\",\n"
            . "    \"secondary\": \"#HEX\",\n"
            . "    \"accent\": \"#HEX\",\n"
            . "    \"background\": \"#HEX\",\n"
            . "    \"surface\": \"#HEX\",\n"
            . "    \"text\": \"#HEX\",\n"
            . "    \"text_muted\": \"#HEX\"\n"
            . "  },\n"
            . "  \"typography\": {\n"
            . "    \"font_heading\": \"string\",\n"
            . "    \"font_body\": \"string\"\n"
            . "  },\n"
            . "  \"sections\": [\n"
            . "    { \"widget_type\": \"string\", \"context\": \"string\" }\n"
            . "  ],\n"
            . "  \"keywords\": [\"string\"]\n"
            . "}";

        try {
            $res = $invoker->invoke_json(
                Digispot_Generation_Exception::STAGE_INTENT,
                $prompt,
                array(
                    'business_type' => 'string',
                    'design_style'  => 'string',
                    'color_palette' => 'object',
                    'typography'    => 'object',
                ),
                array(
                    'timeout'   => 15,
                    'cache_key' => 'analyzer_ai_' . md5($description . '|' . $page_type),
                )
            );

            if (is_array($res) && !empty($res['business_type'])) {
                return $res;
            }
        } catch (\Throwable $e) {
            Digispot_Logger::warning('PageAnalyzer: AI analysis fallback to heuristic', array(
                'error' => $e->getMessage(),
            ));
        }

        return null;
    }

    /**
     * Sanitize color palette hex codes
     */
    private function sanitize_palette($palette) {
        $clean = array(
            'primary'       => '#2563EB',
            'primary_hover' => '#1D4ED8',
            'secondary'     => '#4F46E5',
            'accent'        => '#F59E0B',
            'background'    => '#FFFFFF',
            'surface'       => '#F8FAFC',
            'text'          => '#1E293B',
            'text_muted'    => '#64748B',
        );

        foreach ($clean as $k => $default) {
            if (!empty($palette[$k]) && is_string($palette[$k])) {
                $val = trim($palette[$k]);
                if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $val)) {
                    $clean[$k] = $val;
                }
            }
        }

        return $clean;
    }

    /**
     * Sanitize typography font selections
     */
    private function sanitize_typography($typo) {
        return array(
            'font_heading' => !empty($typo['font_heading']) ? sanitize_text_field($typo['font_heading']) : 'Plus Jakarta Sans',
            'font_body'    => !empty($typo['font_body']) ? sanitize_text_field($typo['font_body']) : 'Inter',
        );
    }

    /**
     * Validate AI-suggested sections against available widget templates.
     * Ensures a hero leads, drops consecutive duplicates, caps length, and
     * appends a CTA when the plan forgot one (except contact pages).
     *
     * @param array  $sections
     * @param string $page_type
     * @return array|null
     */
    public function validate_ai_sections($sections, $page_type = 'homepage') {
        if (!is_array($sections) || count($sections) < 3) {
            return null;
        }

        $valid_widgets = array(
            'hero_image_text', 'hero_split_screen', 'services_cards', 'features_grid',
            'icon_boxes', 'text_image_split', 'pricing_table', 'testimonials_carousel',
            'testimonials_grid', 'team_members', 'faq_accordion', 'contact_form',
            'google_maps', 'cta_banner', 'cta_box',
        );
        $heroes = array('hero_image_text', 'hero_split_screen');
        $ctas   = array('cta_banner', 'cta_box');

        $out      = array();
        $prev     = '';
        foreach ($sections as $s) {
            if (!is_array($s) || empty($s['widget_type'])) {
                continue;
            }
            $w = sanitize_text_field($s['widget_type']);
            if (!in_array($w, $valid_widgets, true)) {
                continue;
            }
            // Skip consecutive duplicates (e.g. two services_cards in a row).
            if ($w === $prev) {
                continue;
            }
            $out[] = array(
                'widget_type' => $w,
                'context'     => !empty($s['context']) ? sanitize_text_field($s['context']) : 'section_' . count($out),
            );
            $prev = $w;
            if (count($out) >= 9) {
                break;
            }
        }

        if (count($out) < 3) {
            return null;
        }

        // Hero must lead — prepend a default hero if the model skipped it.
        if (!in_array($out[0]['widget_type'], $heroes, true)) {
            array_unshift($out, array(
                'widget_type' => 'homepage' === $page_type ? 'hero_image_text' : 'hero_split_screen',
                'context'     => 'main_value_prop',
            ));
            // Re-cap after prepend.
            $out = array_slice($out, 0, 9);
        }

        $types = array_column($out, 'widget_type');
        $needs_cta = 'contact_page' !== $page_type
            && empty(array_intersect($types, $ctas));
        if ($needs_cta) {
            if (count($out) >= 9) {
                array_pop($out);
            }
            $out[] = array(
                'widget_type' => 'cta_banner',
                'context'     => 'primary_cta',
            );
        }

        return $out;
    }

    /**
     * Deterministic design & color engine fallback based on business type and brief.
     *
     * @param string $business_type
     * @param string $description
     * @return array{design_style:string, color_palette:array, typography:array}
     */
    public function resolve_design_and_palette($business_type, $description = '') {
        $text = strtolower($business_type . ' ' . $description);

        if (preg_match('/(food|restaurant|cafe|bistro|pizza|pizzeria|bakery|italian|culinary|chef|dining|coffee)/', $text)) {
            return array(
                'design_style' => 'warm_artisan',
                'color_palette' => array(
                    'primary'       => '#C2410C', // Warm terracotta
                    'primary_hover' => '#9A3412',
                    'secondary'     => '#D97706', // Amber gold
                    'accent'        => '#EA580C',
                    'background'    => '#FFFFFF',
                    'surface'       => '#FFFDF7', // Warm ivory
                    'text'          => '#1C1917',
                    'text_muted'    => '#78716C',
                ),
                'typography' => array(
                    'font_heading' => 'Playfair Display',
                    'font_body'    => 'Inter',
                ),
            );
        }

        if (preg_match('/(taxi|cab|car rental|car travel|chauffeur|limousine|airport transfer|rideshare|fleet)/', $text)) {
            return array(
                'design_style' => 'luxury_sleek',
                'color_palette' => array(
                    'primary'       => '#0F172A', // Obsidian slate
                    'primary_hover' => '#1E293B',
                    'secondary'     => '#F59E0B', // Luxury gold
                    'accent'        => '#D97706',
                    'background'    => '#FFFFFF',
                    'surface'       => '#F8FAFC',
                    'text'          => '#0F172A',
                    'text_muted'    => '#64748B',
                ),
                'typography' => array(
                    'font_heading' => 'Outfit',
                    'font_body'    => 'Plus Jakarta Sans',
                ),
            );
        }

        if (preg_match('/(health|dental|dentist|clinic|medical|doctor|physician|care|wellness|pharma)/', $text)) {
            return array(
                'design_style' => 'fresh_trust',
                'color_palette' => array(
                    'primary'       => '#0D9488', // Medical teal
                    'primary_hover' => '#0F766E',
                    'secondary'     => '#0284C7', // Sky blue
                    'accent'        => '#14B8A6',
                    'background'    => '#FFFFFF',
                    'surface'       => '#F0FDFA', // Soft mint ice
                    'text'          => '#0F172A',
                    'text_muted'    => '#64748B',
                ),
                'typography' => array(
                    'font_heading' => 'Inter',
                    'font_body'    => 'Roboto',
                ),
            );
        }

        if (preg_match('/(saas|tech|software|app|cloud|startup|agency|digital|ai|marketing|developer)/', $text)) {
            return array(
                'design_style' => 'modern_minimal',
                'color_palette' => array(
                    'primary'       => '#6366F1', // Electric indigo
                    'primary_hover' => '#4F46E5',
                    'secondary'     => '#8B5CF6', // Purple violet
                    'accent'        => '#EC4899',
                    'background'    => '#FFFFFF',
                    'surface'       => '#F8FAFC',
                    'text'          => '#0F172A',
                    'text_muted'    => '#64748B',
                ),
                'typography' => array(
                    'font_heading' => 'Plus Jakarta Sans',
                    'font_body'    => 'Inter',
                ),
            );
        }

        if (preg_match('/(law|attorney|lawyer|legal|finance|accounting|accountant|consulting|invest|bank)/', $text)) {
            return array(
                'design_style' => 'corporate_trust',
                'color_palette' => array(
                    'primary'       => '#1E3A8A', // Deep navy
                    'primary_hover' => '#172554',
                    'secondary'     => '#B45309', // Classic bronze
                    'accent'        => '#2563EB',
                    'background'    => '#FFFFFF',
                    'surface'       => '#F8FAFC',
                    'text'          => '#0F172A',
                    'text_muted'    => '#475569',
                ),
                'typography' => array(
                    'font_heading' => 'Merriweather',
                    'font_body'    => 'Open Sans',
                ),
            );
        }

        if (preg_match('/(green|eco|organic|farm|garden|plant|nature|solar|sustainability|energy)/', $text)) {
            return array(
                'design_style' => 'eco_natural',
                'color_palette' => array(
                    'primary'       => '#15803D', // Forest green
                    'primary_hover' => '#166534',
                    'secondary'     => '#16A34A', // Leaf
                    'accent'        => '#EAB308',
                    'background'    => '#FFFFFF',
                    'surface'       => '#F0FDF4',
                    'text'          => '#14532D',
                    'text_muted'    => '#4B5563',
                ),
                'typography' => array(
                    'font_heading' => 'Outfit',
                    'font_body'    => 'Open Sans',
                ),
            );
        }

        if (preg_match('/(gym|fitness|workout|martial|sport|trainer|crossfit|boxing|yoga|pilates)/', $text)) {
            return array(
                'design_style' => 'bold_vibrant',
                'color_palette' => array(
                    'primary'       => '#DC2626', // Crimson red
                    'primary_hover' => '#B91C1C',
                    'secondary'     => '#EA580C', // Orange flame
                    'accent'        => '#F59E0B',
                    'background'    => '#FFFFFF',
                    'surface'       => '#FAFAFA',
                    'text'          => '#18181B',
                    'text_muted'    => '#71717A',
                ),
                'typography' => array(
                    'font_heading' => 'Montserrat',
                    'font_body'    => 'Inter',
                ),
            );
        }

        // Default high-converting modern palette
        return array(
            'design_style' => 'modern_minimal',
            'color_palette' => array(
                'primary'       => '#2563EB', // Royal blue
                'primary_hover' => '#1D4ED8',
                'secondary'     => '#4F46E5',
                'accent'        => '#F59E0B',
                'background'    => '#FFFFFF',
                'surface'       => '#F8FAFC',
                'text'          => '#1E293B',
                'text_muted'    => '#64748B',
            ),
            'typography' => array(
                'font_heading' => 'Plus Jakarta Sans',
                'font_body'    => 'Inter',
            ),
        );
    }

    /** Tests and callers that mutate local SEO data between analyzes. */
    public static function reset_profile_cache() {
        self::$profile_cache = null;
    }

    /**
     * Whether location should enter prompts and meta titles at all.
     */
    public function has_location($intent) {
        return !empty($intent['location']) && self::SCOPE_NONE !== ($intent['location_scope'] ?? self::SCOPE_NONE);
    }

    // ---- Site business profile --------------------------------------------

    /**
     * Read the business profile the owner saved during setup.
     *
     * Source order:
     *  1. wp_digispot_local_seo_data — the record explicitly designated as the
     *     site schema (_digispot_site_schema_record_id), else the newest record.
     *     This is site-wide on purpose: an editor who did not run setup must
     *     still get the business profile.
     *  2. _digispot_site_schema — the rendered LocalBusiness JSON-LD.
     *  3. wp_digispot_site_settings.site_level_schema — site-wide schema.
     *
     * @return array{brand_name:string,business_type:string,city:string,region:string,country:string,source:string}
     */
    public function get_site_profile() {
        if (null !== self::$profile_cache) {
            return self::$profile_cache;
        }

        $profile = array(
            'brand_name'    => '',
            'business_type' => '',
            'city'          => '',
            'region'        => '',
            'country'       => '',
            'source'        => '',
        );

        $row = $this->get_local_seo_record();
        if ($row) {
            $profile['brand_name']    = (string) ($row['business_name'] ?? '');
            $profile['business_type'] = (string) ($row['business_type'] ?? '');
            $profile['city']          = (string) ($row['city'] ?? '');
            $profile['region']        = (string) ($row['state_province'] ?? '');
            $profile['country']       = (string) ($row['country'] ?? '');
            $profile['source']        = 'local_seo';
        }

        // Fill any gaps from the stored JSON-LD.
        if ('' === $profile['city'] || '' === $profile['brand_name']) {
            foreach (array($this->get_site_schema_option(), $this->get_site_settings_schema()) as $schema) {
                if (!is_array($schema)) {
                    continue;
                }
                if ('' === $profile['brand_name'] && !empty($schema['name'])) {
                    $profile['brand_name'] = (string) $schema['name'];
                    $profile['source']     = $profile['source'] ?: 'site_schema';
                }
                if ('' === $profile['business_type'] && !empty($schema['@type']) && is_string($schema['@type'])) {
                    $type = $schema['@type'];
                    // Organization/WebSite say nothing about the industry.
                    if (!in_array($type, array('Organization', 'WebSite', 'WebPage', 'LocalBusiness'), true)) {
                        $profile['business_type'] = $type;
                        $profile['source']        = $profile['source'] ?: 'site_schema';
                    }
                }
                if (!empty($schema['address']) && is_array($schema['address'])) {
                    $addr = $schema['address'];
                    if ('' === $profile['city'] && !empty($addr['addressLocality'])) {
                        $profile['city']   = (string) $addr['addressLocality'];
                        $profile['source'] = $profile['source'] ?: 'site_schema';
                    }
                    if ('' === $profile['region'] && !empty($addr['addressRegion'])) {
                        $profile['region'] = (string) $addr['addressRegion'];
                    }
                    if ('' === $profile['country'] && !empty($addr['addressCountry'])) {
                        $profile['country'] = (string) $addr['addressCountry'];
                    }
                }
            }
        }

        /**
         * Allow tests (and a future business-context service) to substitute the
         * resolved profile without writing Local SEO rows.
         */
        $filtered = apply_filters('digispot_page_analyzer_profile', $profile);
        if (is_array($filtered)) {
            $profile = array_merge($profile, $filtered);
        }

        self::$profile_cache = $profile;

        return $profile;
    }

    /**
     * The Local SEO record that represents this site.
     *
     * @return array|null
     */
    private function get_local_seo_record() {
        global $wpdb;

        $table = $wpdb->prefix . 'digispot_local_seo_data';

        // Guard: the table only exists once the Local SEO module has run.
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if (!$exists) {
            return null;
        }

        // The record the owner designated as the site schema wins.
        $record_id = function_exists('digispot_local_seo_primary_id') ? digispot_local_seo_primary_id() : (int) get_option('_digispot_site_schema_record_id', 0);
        if ($record_id > 0) {
            $row = $wpdb->get_row(
                $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $record_id),
                ARRAY_A
            );
            if ($row) {
                return $row;
            }
        }

        // Otherwise the most recently created profile, regardless of author.
        return $wpdb->get_row("SELECT * FROM {$table} ORDER BY created_at DESC LIMIT 1", ARRAY_A);
    }

    /** Decoded _digispot_site_schema option. */
    private function get_site_schema_option() {
        $raw = get_option('_digispot_site_schema', '');
        if (empty($raw)) {
            return null;
        }
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
        return is_array($decoded) ? $decoded : null;
    }

    /** Decoded wp_digispot_site_settings.site_level_schema. */
    private function get_site_settings_schema() {
        global $wpdb;

        $table  = $wpdb->prefix . 'digispot_site_settings';
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if (!$exists) {
            return null;
        }

        $raw = $wpdb->get_var("SELECT site_level_schema FROM {$table} ORDER BY id DESC LIMIT 1");
        if (empty($raw)) {
            return null;
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    // ---- Resolution --------------------------------------------------------

    /**
     * Resolve the business type.
     *
     * Order: explicit request input -> keyword match on THIS description ->
     * saved setup profile -> generic fallback.
     *
     * The description is checked before the profile so a taxi brief on a site
     * whose Local SEO record is still "Dental Clinic" generates taxi copy. The
     * profile remains the default when the brief does not name an industry.
     *
     * @return array{label:string,confidence:string}
     */
    private function resolve_business_type($description, $business_info, $profile) {
        foreach (array('industry', 'business_type', 'name') as $key) {
            if (!empty($business_info[$key])) {
                return array(
                    'label'      => sanitize_text_field((string) $business_info[$key]),
                    'confidence' => self::CONFIDENCE_EXPLICIT,
                );
            }
        }

        $matched = $this->extract_business_type($description);
        if ('' !== $matched) {
            return array('label' => $matched, 'confidence' => self::CONFIDENCE_INFERRED);
        }

        // The Local SEO profile carries a curated type such as "Dental Clinic"
        // or "Marketing Agency", chosen by the owner at setup. Used only when
        // this request did not name a different industry.
        if (!empty($profile['business_type'])) {
            return array(
                'label'      => $this->humanize_type($profile['business_type']),
                'confidence' => self::CONFIDENCE_PROFILE,
            );
        }

        if (!empty($profile['brand_name'])) {
            return array(
                'label'      => $profile['brand_name'],
                'confidence' => self::CONFIDENCE_PROFILE,
            );
        }

        // Smart fallback from prompt keywords if available
        $kw = $this->extract_keywords($description);
        if (!empty($kw[0]) && strlen($kw[0]) > 3) {
            return array('label' => ucwords($kw[0]), 'confidence' => self::CONFIDENCE_INFERRED);
        }

        return array('label' => 'Business', 'confidence' => self::CONFIDENCE_FALLBACK);
    }

    /**
     * Whether two industry labels refer to the same kind of business.
     */
    private function same_industry($a, $b) {
        $a = strtolower(trim((string) $a));
        $b = strtolower(trim((string) $b));
        if ('' === $a || '' === $b) {
            return true;
        }
        if ($a === $b || false !== strpos($a, $b) || false !== strpos($b, $a)) {
            return true;
        }

        $stop = array('and', 'the', 'for', 'clinic', 'center', 'service', 'services', 'company', 'practice', 'group');
        $tokens_a = array_values(array_filter(preg_split('/\W+/', $a), function ($t) use ($stop) {
            return strlen($t) > 2 && !in_array($t, $stop, true);
        }));
        $tokens_b = array_values(array_filter(preg_split('/\W+/', $b), function ($t) use ($stop) {
            return strlen($t) > 2 && !in_array($t, $stop, true);
        }));

        return !empty(array_intersect($tokens_a, $tokens_b));
    }

    /**
     * Put the resolved industry ahead of bag-of-words keywords so the focus
     * keyword is "taxi" rather than "modern" or "premium".
     */
    private function prefer_topic_keyword($keywords, $business_type) {
        $keywords = is_array($keywords) ? $keywords : array();
        $lead = strtolower(trim((string) $business_type));
        if ('' === $lead || 'business' === $lead) {
            return $keywords;
        }

        $keywords = array_values(array_filter($keywords, function ($k) use ($lead) {
            return strtolower((string) $k) !== $lead;
        }));
        array_unshift($keywords, $lead);

        return array_slice($keywords, 0, 5);
    }

    /**
     * Turn a stored type into prompt-ready prose.
     *
     * The Local SEO picker stores labels like "Attorney / Lawyer"; schema types
     * arrive as "DentalClinic".
     */
    private function humanize_type($type) {
        $type = trim((string) $type);

        // "Attorney / Lawyer" -> "Attorney"
        if (false !== strpos($type, '/')) {
            $parts = array_map('trim', explode('/', $type));
            $type  = $parts[0];
        }

        // "DentalClinic" -> "Dental Clinic"
        if (preg_match('/^[A-Z][a-z]+(?:[A-Z][a-z]+)+$/', $type)) {
            $type = trim(preg_replace('/(?<!^)([A-Z])/', ' $1', $type));
        }

        return $type;
    }

    /**
     * Resolve location.
     *
     * There is deliberately no regex over the description: any capitalized word
     * used to qualify, which is how "Affordable" became a location.
     *
     * @return array{label:string,scope:string,parts:array}
     */
    private function resolve_location($business_info, $profile) {
        $none = array('label' => '', 'scope' => self::SCOPE_NONE, 'parts' => array());

        // An explicit opt-out beats everything.
        foreach (array('location_scope', 'scope') as $key) {
            if (!empty($business_info[$key]) && self::SCOPE_NONE === $business_info[$key]) {
                return $none;
            }
        }
        if (isset($business_info['online_only']) && $business_info['online_only']) {
            return $none;
        }

        // Explicit location typed into this request.
        if (!empty($business_info['location'])) {
            $label = sanitize_text_field((string) $business_info['location']);
            return array(
                'label' => $label,
                'scope' => $business_info['location_scope'] ?? self::SCOPE_SINGLE_LOCATION,
                'parts' => array('city' => $label, 'region' => '', 'country' => ''),
            );
        }

        if (!empty($business_info['city'])) {
            $parts = array(
                'city'    => sanitize_text_field((string) $business_info['city']),
                'region'  => sanitize_text_field((string) ($business_info['state'] ?? $business_info['region'] ?? '')),
                'country' => sanitize_text_field((string) ($business_info['country'] ?? '')),
            );
            return array(
                'label' => $this->format_location($parts),
                'scope' => self::SCOPE_SINGLE_LOCATION,
                'parts' => $parts,
            );
        }

        // The address saved at setup.
        if (!empty($profile['city'])) {
            $parts = array(
                'city'    => $profile['city'],
                'region'  => $profile['region'],
                'country' => $profile['country'],
            );
            return array(
                'label' => $this->format_location($parts),
                'scope' => self::SCOPE_SINGLE_LOCATION,
                'parts' => $parts,
            );
        }

        // Nothing known. Say so, rather than inventing "your area".
        return $none;
    }

    /** "Bengaluru, Karnataka" — country is left out of prose. */
    private function format_location($parts) {
        $city   = trim((string) ($parts['city'] ?? ''));
        $region = trim((string) ($parts['region'] ?? ''));

        if ('' === $city) {
            return $region;
        }

        return $region ? $city . ', ' . $region : $city;
    }

    /**
     * Detect page type from description
     */
    private function detect_page_type($description) {
        $description_lower = strtolower($description);

        // Check for common page type indicators
        $indicators = array(
            'homepage'     => array('homepage', 'home page', 'landing page', 'main page'),
            'service_page' => array('service', 'offering', 'what we do', 'our services'),
            'about_page'   => array('about us', 'about', 'our story', 'who we are'),
            'contact_page' => array('contact', 'get in touch', 'reach us'),
        );

        foreach ($indicators as $type => $keywords) {
            foreach ($keywords as $keyword) {
                if (strpos($description_lower, $keyword) !== false) {
                    return $type;
                }
            }
        }

        // Default to homepage if not detected
        return 'homepage';
    }

    /**
     * Match a business type in the description.
     *
     * Last-resort inference only — the saved profile is preferred. Returns an
     * empty string when nothing matches, so the caller decides the fallback.
     *
     * Public because Phase 2's business-context service will delegate here.
     */
    public function extract_business_type($description) {
        // Longest first, so "dental clinic" wins over "dentist".
        $business_types = array(
            'airport transfer', 'car rental', 'taxi service', 'cab service',
            'car travel', 'ride share', 'rideshare', 'limousine', 'chauffeur',
            'taxi', 'cab',
            'dental practice', 'dental clinic', 'dental care', 'dental implants', 'dentistry', 'dentist', 'dental',
            'law firm', 'attorney', 'lawyer',
            'restaurant', 'cafe', 'bistro',
            'hair salon', 'beauty salon', 'salon',
            'fitness center', 'gym',
            'real estate', 'realtor',
            'accounting', 'accountant',
            'consulting', 'consultant',
            'medical practice', 'physician', 'doctor',
            'marketing agency', 'design agency', 'agency',
            'ecommerce', 'e-commerce', 'online store',
            'software platform', 'software company', 'software', 'saas', 'tech platform', 'tech startup', 'analytics', 'startup',
            'nonprofit', 'charity',
            'plumber', 'electrician', 'roofing', 'landscaping',
            'veterinarian', 'chiropractor', 'physiotherapy',
        );

        $description_lower = strtolower($description);

        foreach ($business_types as $type) {
            if (strpos($description_lower, $type) !== false) {
                return ucwords($type);
            }
        }

        return '';
    }

    /**
     * Extract keywords from description, most frequent first.
     */
    private function extract_keywords($description) {
        $stop_words = array(
            'the', 'a', 'an', 'and', 'or', 'but', 'in', 'on', 'at', 'to', 'for', 'of', 'with', 'by',
            'page', 'website', 'site', 'create', 'build', 'make', 'need', 'want', 'this', 'that',
            'our', 'we', 'us', 'your', 'you', 'about', 'from', 'into', 'their', 'have', 'has',
        );

        // Unicode-aware: str_word_count() drops non-ASCII words entirely.
        preg_match_all('/[\p{L}\p{N}\'-]+/u', mb_strtolower($description), $matches);
        $words = $matches[0] ?? array();

        $words = array_filter($words, function ($word) use ($stop_words) {
            return mb_strlen($word) > 3 && !in_array($word, $stop_words, true);
        });

        if (empty($words)) {
            return array();
        }

        // Count first, then take the top terms. Counting a de-duplicated list
        // (defect 10) made every frequency 1 and the sort a no-op.
        $counts = array_count_values($words);
        arsort($counts);

        return array_slice(array_keys($counts), 0, 5);
    }

    /**
     * Generate page title
     */
    private function generate_page_title($description, $business_type, $page_type) {
        $titles = array(
            'homepage'     => $business_type,
            'service_page' => $business_type . ' Services',
            'about_page'   => 'About ' . $business_type,
            'contact_page' => 'Contact ' . $business_type,
        );

        return $titles[$page_type] ?? 'New Page';
    }

    /**
     * Homepage widgets implied by the brief, so "booking form" and "fleet"
     * become real sections instead of a fixed dental-style 5-block layout.
     *
     * @return array<int, array{widget_type:string, context:string}>
     */
    public function homepage_sections($description) {
        $d = strtolower((string) $description);

        $has = function ($needles) use ($d) {
            foreach ((array) $needles as $needle) {
                if (false !== strpos($d, $needle)) {
                    return true;
                }
            }
            return false;
        };

        $sections = array(
            array('widget_type' => 'hero_image_text', 'context' => 'main_value_prop'),
        );

        if ($has(array('book', 'booking', 'reservation', 'reserve', 'enquiry', 'inquiry'))) {
            $sections[] = array('widget_type' => 'contact_form', 'context' => 'booking_form');
        }

        if ($has(array('fleet', 'vehicles', 'our cars'))) {
            $sections[] = array('widget_type' => 'services_cards', 'context' => 'fleet_showcase');
        }

        $sections[] = array('widget_type' => 'services_cards', 'context' => 'main_services');

        $sections[] = array(
            'widget_type' => 'features_grid',
            'context'     => $has(array('why choose', 'why us')) ? 'why_choose_us' : 'key_features',
        );

        if ($has(array('pricing', 'price', 'rates', 'plans', 'packages', 'tier', 'cost'))) {
            $sections[] = array('widget_type' => 'pricing_table', 'context' => 'pricing_plans');
        }

        $sections[] = array('widget_type' => 'testimonials_carousel', 'context' => 'social_proof');

        if ($has(array('faq', 'questions and answers', 'frequently asked', 'q&a'))) {
            $sections[] = array('widget_type' => 'faq_accordion', 'context' => 'common_questions');
        }

        $sections[] = array('widget_type' => 'cta_banner', 'context' => 'primary_cta');

        return $sections;
    }

    /**
     * Structure for service pages based on description
     *
     * @param string $description
     * @return array<int, array{widget_type:string, context:string}>
     */
    public function service_page_sections($description) {
        $d = strtolower((string) $description);
        $has = function ($needles) use ($d) {
            foreach ((array) $needles as $needle) {
                if (false !== strpos($d, $needle)) {
                    return true;
                }
            }
            return false;
        };

        $sections = array(
            array('widget_type' => 'hero_split_screen', 'context' => 'service_intro'),
            array('widget_type' => 'text_image_split', 'context' => 'service_benefits'),
            array('widget_type' => 'features_grid', 'context' => 'service_features'),
        );

        if ($has(array('pricing', 'price', 'rates', 'plans', 'packages', 'cost', 'tier'))) {
            $sections[] = array('widget_type' => 'pricing_table', 'context' => 'service_pricing');
        }

        $sections[] = array('widget_type' => 'testimonials_carousel', 'context' => 'service_testimonials');

        if ($has(array('faq', 'questions and answers', 'frequently asked', 'q&a'))) {
            $sections[] = array('widget_type' => 'faq_accordion', 'context' => 'service_faq');
        }

        if ($has(array('book', 'booking', 'reserve', 'reservation', 'contact', 'inquire', 'form'))) {
            $sections[] = array('widget_type' => 'contact_form', 'context' => 'service_inquiry');
        }

        $sections[] = array('widget_type' => 'cta_banner', 'context' => 'booking_cta');

        return $sections;
    }

    /**
     * Structure for about pages based on description
     *
     * @param string $description
     * @return array<int, array{widget_type:string, context:string}>
     */
    public function about_page_sections($description) {
        $d = strtolower((string) $description);
        $has = function ($needles) use ($d) {
            foreach ((array) $needles as $needle) {
                if (false !== strpos($d, $needle)) {
                    return true;
                }
            }
            return false;
        };

        $sections = array(
            array('widget_type' => 'hero_image_text', 'context' => 'company_story'),
            array('widget_type' => 'text_image_split', 'context' => 'mission_vision'),
            array('widget_type' => 'team_members', 'context' => 'team'),
            array('widget_type' => 'features_grid', 'context' => 'company_values'),
        );

        if ($has(array('review', 'reviews', 'testimonial', 'testimonials', 'story', 'stories'))) {
            $sections[] = array('widget_type' => 'testimonials_carousel', 'context' => 'company_social_proof');
        }

        if ($has(array('faq', 'questions', 'frequently asked'))) {
            $sections[] = array('widget_type' => 'faq_accordion', 'context' => 'about_faq');
        }

        $sections[] = array('widget_type' => 'cta_banner', 'context' => 'join_us_cta');

        return $sections;
    }

    /**
     * Structure for contact pages based on description
     *
     * @param string $description
     * @param bool $has_location
     * @return array<int, array{widget_type:string, context:string}>
     */
    public function contact_page_sections($description, $has_location = false) {
        $d = strtolower((string) $description);
        $has = function ($needles) use ($d) {
            foreach ((array) $needles as $needle) {
                if (false !== strpos($d, $needle)) {
                    return true;
                }
            }
            return false;
        };

        $sections = array(
            array('widget_type' => 'hero_image_text', 'context' => 'contact_intro'),
            array('widget_type' => 'contact_form', 'context' => 'contact_form'),
            array('widget_type' => 'features_grid', 'context' => 'contact_methods'),
            array('widget_type' => 'text_image_split', 'context' => 'location_and_hours'),
        );

        if ($has_location || $has(array('map', 'directions', 'location', 'find us', 'visit us'))) {
            $sections[] = array('widget_type' => 'google_maps', 'context' => 'location_map');
        }

        if ($has(array('faq', 'questions', 'frequently asked'))) {
            $sections[] = array('widget_type' => 'faq_accordion', 'context' => 'contact_faq');
        }

        $sections[] = array('widget_type' => 'cta_banner', 'context' => 'reach_out_cta');

        return $sections;
    }
}
