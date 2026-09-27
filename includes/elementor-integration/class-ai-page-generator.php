<?php
/**
 * AI Page Generator - Orchestrates AI content generation for Elementor pages
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/elementor-integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_AI_Page_Generator {

    private $ai_client;
    private $config;
    private $widget_library;
    private $page_analyzer;
    private $content_mapper;
    private $invoker;

    /** Warnings collected during the run, surfaced to the caller. */
    private $warnings = array();

    public function __construct($invoker = null) {
        // Load DigiSpot AI services
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai-services/class-ai-client.php';
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai-services/class-ai-config-manager.php';
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai/class-ai-manager.php';

        $this->ai_client = new Digispot_AI_Client();
        $this->config = new Digispot_AI_Config_Manager();
        $this->widget_library = new Digispot_Widget_Library();
        $this->page_analyzer = new Digispot_Page_Analyzer();
        $this->content_mapper = new Digispot_Content_Mapper();
        $this->invoker = $invoker instanceof Digispot_AI_Invoker ? $invoker : new Digispot_AI_Invoker();
    }

    /**
     * Main entry point: Generate a complete page
     *
     * @param string $description User's page description
     * @param array $options      Additional options
     * @return array Generated page data
     */
    public function generate_page($description, $options = array()) {
        if (is_array($description)) {
            $options     = $description;
            $description = $options['description'] ?? '';
        }
        // Pre-flight. Message must keep matching /not configured|api key/i,
        // which src/pages/PageGenerator.tsx uses to show the "add your key" CTA.
        if (!Digispot_AI_Manager::instance()->is_configured()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is escaped in Digispot_Generation_Exception::__construct().
            throw Digispot_Generation_Exception::not_configured();
        }

        $this->warnings = array();

        // Step 1: Analyze intent & design with AI
        $intent = $this->page_analyzer->analyze($description, $options, $this->invoker);

        // Step 2: Determine page structure (which widgets to use)
        // If the AI analyzer already planned tailored sections for this website, use them
        $structure = !empty($intent['sections']) && is_array($intent['sections'])
            ? array('sections' => $intent['sections'])
            : $this->determine_structure($intent);

        // Step 3: Generate content for each section.
        //
        // Each section is isolated: a section that fails is skipped and
        // recorded as a warning. Before this, one malformed AI response threw
        // and destroyed the whole page (defect 6).
        $sections = array();
        foreach ($structure['sections'] as $section_def) {
            $widget_type = $section_def['widget_type'];

            // Never select a widget with no layout template — that used to
            // WP_Error and abort the run (defect 3).
            if (!$this->widget_library->has_template($widget_type)) {
                $this->add_warning($widget_type, Digispot_Generation_Exception::no_template($widget_type));
                continue;
            }

            if (!$this->invoker->has_budget()) {
                $this->add_warning(
                    $widget_type,
                    Digispot_Generation_Exception::budget_exhausted(
                        Digispot_Generation_Exception::STAGE_CONTENT,
                        $this->invoker->elapsed_ms(),
                        $this->invoker->remaining_ms() + $this->invoker->elapsed_ms()
                    )
                );
                break;
            }

            try {
                $sections[] = $this->generate_section_content(
                    $widget_type,
                    $intent,
                    $section_def['context']
                );
            } catch (Digispot_Generation_Exception $e) {
                $this->add_warning($widget_type, $e);
            } catch (Exception $e) {
                Digispot_Logger::error('PageGen: unexpected section failure', array(
                    'widget' => $widget_type,
                    'error'  => $e->getMessage(),
                ));
                $this->warnings[] = array(
                    'widget'  => $widget_type,
                    'code'    => 'unexpected_error',
                    'message' => sprintf(
                        'The %s section could not be generated and was skipped. Open the draft in Elementor to add it.',
                        $widget_type
                    ),
                );
            }
        }

        // Every section failing means there is no page worth saving.
        if (empty($sections)) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is escaped in Digispot_Generation_Exception::__construct().
            throw new Digispot_Generation_Exception(
                Digispot_Generation_Exception::STAGE_CONTENT,
                Digispot_Generation_Exception::CODE_EMPTY_RESPONSE,
                'No sections could be generated. Check your AI provider in Settings, then try again.',
                'all sections failed: ' . wp_json_encode($this->warnings),
                true
            );
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        // Step 4: Assemble Elementor data structure
        $elementor_data = $this->assemble_elementor_data($sections);

        // Step 5: Generate SEO meta tags
        $seo_meta = $this->generate_seo_meta($intent, $sections);

        Digispot_Logger::info('PageGen: run complete', array(
            'sections_requested' => count($structure['sections']),
            'sections_generated' => count($sections),
            'warnings'           => count($this->warnings),
            'elapsed_ms'         => $this->invoker->elapsed_ms(),
        ));

        return array(
            'title'           => $intent['page_title'],
            'elementor_data'  => $elementor_data,
            'seo_meta'        => $seo_meta,
            'sections_count'  => count($sections),
            'estimated_words' => $this->count_words($sections),
            'warnings'        => $this->warnings,
            'page_template'   => $options['page_template'] ?? '',
            // Hint Elementor which Google Fonts the AI design system uses.
            'page_settings'   => array(
                'digispot_font_heading' => $intent['typography']['font_heading'] ?? '',
                'digispot_font_body'    => $intent['typography']['font_body'] ?? '',
            ),
        );
    }

    /**
     * Record a skipped section as a user-facing warning.
     */
    private function add_warning($widget_type, Digispot_Generation_Exception $e) {
        Digispot_Logger::warning('PageGen: section skipped', array_merge(
            array('widget' => $widget_type),
            $e->to_log_context()
        ));

        $this->warnings[] = array(
            'widget'  => $widget_type,
            'code'    => $e->get_failure_code(),
            'message' => $e->get_user_message(),
        );
    }

    /**
     * Warnings from the last run.
     */
    public function get_warnings() {
        return $this->warnings;
    }

    /**
     * Determine which sections to include based on page type
     */
    private function determine_structure($intent) {
        $page_type    = $intent['page_type'];
        $description  = $intent['description'] ?? '';
        $has_location = $this->page_analyzer->has_location($intent);

        // Structure definitions for different page types
        $structures = array(
            'homepage' => array(
                'sections' => $this->page_analyzer->homepage_sections($description),
            ),
            'service_page' => array(
                'sections' => $this->page_analyzer->service_page_sections($description),
            ),
            'about_page' => array(
                'sections' => $this->page_analyzer->about_page_sections($description),
            ),
            'contact_page' => array(
                'sections' => $this->page_analyzer->contact_page_sections($description, $has_location),
            ),
        );

        return $structures[$page_type] ?? $structures['homepage'];
    }

    /**
     * Generate content for a single section using AI
     */
    private function generate_section_content($widget_type, $intent, $context) {
        // Get widget schema (defines what fields AI needs to fill)
        $schema = $this->widget_library->get_widget_schema($widget_type);

        if (!$schema) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is escaped in Digispot_Generation_Exception::__construct().
            throw Digispot_Generation_Exception::no_schema($widget_type);
        }

        // Build AI prompt
        $prompt = $this->build_ai_prompt($widget_type, $intent, $context, $schema);

        // One hardened call: timeout budget, retry, JSON repair, typed throw.
        $content = $this->invoker->invoke_json(
            Digispot_Generation_Exception::STAGE_CONTENT,
            $prompt,
            $schema['fields'] ?? array(),
            array(
                'widget'    => $widget_type,
                'timeout'   => Digispot_AI_Invoker::TIMEOUT_SECTION,
                // Scope the cache to this page's intent so two different pages
                // never share a cached section.
                'cache_key' => $this->intent_hash($intent) . '|' . $context,
            )
        );

        // Fields the plugin owns — the model must never invent a form ID or a
        // postal address (defect 4's class of problem).
        $content = $this->apply_site_data($widget_type, $content, $intent);

        // Get widget template. Fetched before validation so validation can tell
        // which fields the template actually renders.
        $template = $this->widget_library->get_widget_template($widget_type);

        if (is_wp_error($template)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is escaped in Digispot_Generation_Exception::__construct().
            throw Digispot_Generation_Exception::no_template($widget_type);
        }

        // Trim overlong copy, then validate. Validation was written but never
        // called (defect 5).
        $content = $this->content_mapper->enforce_limits($content, $schema);

        $validation = $this->content_mapper->validate_content($content, $schema, $template);
        if (true !== $validation) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is escaped in Digispot_Generation_Exception::__construct().
            throw Digispot_Generation_Exception::validation_failed($widget_type, $validation);
        }

        // Map AI content to template
        $populated = $this->content_mapper->populate_template($template, $content, $context, $intent);

        return array(
            'widget_type' => $widget_type,
            'content'     => $content,
            'structure'   => $populated,
            'widgets'     => $populated['elements'] ?? array(),
            'settings'    => $populated['settings'] ?? array(),
        );
    }

    /**
     * Inject values the site already knows, so the model is never asked for
     * facts it cannot have.
     */
    private function apply_site_data($widget_type, $content, $intent) {
        if ('google_maps' === $widget_type) {
            $profile = $this->page_analyzer->get_site_profile();
            $address = $this->page_analyzer->has_location($intent)
                ? trim(implode(', ', array_filter(array(
                    $profile['city'],
                    $profile['region'],
                    $profile['country'],
                ))))
                : '';
            $content['address'] = $address;
        }

        if ('contact_form' === $widget_type) {
            $content['form_shortcode'] = $this->resolve_contact_form_shortcode();
        }

        return $content;
    }

    /**
     * Shortcode for the site's installed form plugin.
     *
     * Falls back to a plain paragraph rather than rendering a broken shortcode
     * when no form plugin is present.
     */
    private function resolve_contact_form_shortcode() {
        if (shortcode_exists('contact-form-7')) {
            $form = get_posts(array(
                'post_type'      => 'wpcf7_contact_form',
                'posts_per_page' => 1,
                'fields'         => 'ids',
            ));
            if (!empty($form[0])) {
                return '[contact-form-7 id="' . (int) $form[0] . '"]';
            }
        }

        if (shortcode_exists('wpforms')) {
            $form = get_posts(array(
                'post_type'      => 'wpforms',
                'posts_per_page' => 1,
                'fields'         => 'ids',
            ));
            if (!empty($form[0])) {
                return '[wpforms id="' . (int) $form[0] . '"]';
            }
        }

        if (shortcode_exists('gravityform')) {
            return '[gravityform id="1" title="false"]';
        }

        return '';
    }

    /**
     * Stable hash of the intent, used to scope cached AI responses.
     */
    private function intent_hash($intent) {
        return md5(wp_json_encode(array(
            $intent['page_type'] ?? '',
            $intent['business_type'] ?? '',
            $intent['location'] ?? '',
            $intent['primary_keyword'] ?? '',
            $intent['description'] ?? '',
        )));
    }

    /**
     * Section copy prompt. Constant, not inline concatenation.
     *
     * Tokens: 1 page_type, 2 business block, 3 widget_type, 4 context,
     * 5 JSON schema, 6 local-SEO rules.
     */
    const PROMPT_SECTION_COPY = "You are an expert SEO copywriter and conversion strategist creating content for a %1\$s.\n\n%2\$sWidget Type: %3\$s\nSection Purpose: %4\$s\n\nGenerate content following this exact JSON structure:\n%5\$s\n\n%6\$s\nReturn ONLY valid JSON matching the structure above, no other text.";

    /** Copy rules applied to every section. */
    const RULES_SEO = "SEO & Copywriting Rules:\n- Follow THIS PAGE'S BRIEF as the only topic. Every heading, service, testimonial and CTA must match that brief's industry and offer.\n- Never substitute a different industry (for example dental or healthcare copy when the brief is car travel, taxi, or any other business).\n- Write persuasive, conversion-driven copy matching search intent\n- Naturally include the focus keyword in headings and body text where appropriate\n- Use clear, benefit-driven subheadings and active voice calls-to-action (CTAs)\n- For button URLs, use the internal link suggestions or clean anchors (e.g. '#booking', '#contact', '#services'); never output fake example.com URLs\n- Leave image_url / hero_image_url / photo_url empty (\"\"). Never invent Unsplash, stock-placeholder, lorem-image, or example image URLs — the plugin styles image-less sections.\n- Strictly respect character limits\n- Provide professional, authentic copy without generic filler\n- Never invent statistics, awards, review counts, prices or credentials\n- For icons, use FontAwesome 5 solid class names (e.g., 'fas fa-check-circle', 'fas fa-star', 'fas fa-shield-alt', 'fas fa-award')\n";

    /** Appended only when the business actually has a location. */
    const RULES_LOCAL_SEO = "- Reference the stated location naturally where it helps a local searcher; never repeat it in every heading\n";

    /**
     * Appended when there is no location.
     *
     * Without this the model fills the gap with "serving customers in your
     * area" filler, which is what the old 'your area' placeholder produced.
     */
    const RULES_NO_LOCATION = "- This business has no physical service area. Do not mention any city, region or 'your area'. Write for a national or online audience.\n";

    /**
     * Build prompt for DigiSpot AI
     */
    private function build_ai_prompt($widget_type, $intent, $context, $schema) {
        $business = '';

        // The brief must lead. Putting "Business / Brand: Dental Clinic" first
        // is what made the model ignore a taxi homepage request.
        if (!empty($intent['description'])) {
            $business .= "THIS PAGE'S BRIEF (source of truth):\n" . $intent['description'] . "\n\n";
        }

        $business .= 'Industry for this page: ' . $intent['business_type'] . "\n";

        if (!empty($intent['brand_name']) && $intent['brand_name'] !== $intent['business_type']) {
            $business .= 'Brand Name: ' . $intent['brand_name'] . "\n";
        }

        if (!empty($intent['website_purpose'])) {
            $business .= 'Website Goal: ' . $intent['website_purpose'] . "\n";
        }

        if (!empty($intent['design_style'])) {
            $business .= 'Design Style & Mood: ' . $intent['design_style'] . "\n";
        }

        if (class_exists('Digispot_Site_Context_Provider')) {
            $context_provider = new Digispot_Site_Context_Provider();
            $context_mode     = $intent['context_mode'] ?? 'site';
            $link_map         = $context_provider->get_action_link_map($context_mode);
            if (!empty($link_map)) {
                $business .= "Recommended Link Targets for Buttons & CTAs:\n";
                foreach ($link_map as $act => $link_target) {
                    $business .= "- {$act}: {$link_target}\n";
                }
                $business .= "\n";
            }
        }

        // Location is omitted entirely when unknown, rather than passed as a
        // 'your area' placeholder (defect 11 follow-through).
        $has_location = $this->page_analyzer->has_location($intent);
        if ($has_location) {
            $business .= 'Location / Market: ' . $intent['location'] . "\n";
        }

        if (!empty($intent['primary_keyword'])) {
            $business .= 'Primary Focus Keyword: ' . $intent['primary_keyword'] . "\n";
        }

        $rules = self::RULES_SEO . ($has_location ? self::RULES_LOCAL_SEO : self::RULES_NO_LOCATION);

        return sprintf(
            self::PROMPT_SECTION_COPY,
            $intent['page_type'],
            $business . "\n",
            $widget_type,
            $context,
            wp_json_encode($schema['fields'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            $rules . "\n"
        );
    }

    /**
     * Assemble final Elementor JSON data
     */
    private function assemble_elementor_data($sections) {
        $elementor_data = array();

        foreach ($sections as $index => $section) {
            if (isset($section['structure']) && is_array($section['structure'])) {
                $sec = $section['structure'];
                if (empty($sec['id'])) {
                    $sec['id'] = $this->generate_element_id('section_');
                }
                $this->assign_element_ids($sec);
                $elementor_data[] = $sec;
            } else {
                $sec = array(
                    'id'       => $this->generate_element_id('section_'),
                    'elType'   => 'section',
                    'isInner'  => false,
                    'settings' => $section['settings'] ?? array(),
                    'elements' => $section['widgets'],
                );
                $this->assign_element_ids($sec);
                $elementor_data[] = $sec;
            }
        }

        return $elementor_data;
    }

    /**
     * Recursively assign unique IDs to all Elementor elements
     */
    private function assign_element_ids(&$el) {
        if (!is_array($el)) {
            return;
        }
        if (isset($el['elType']) && empty($el['id'])) {
            $prefix = $el['elType'] === 'section' ? 'section_' : ($el['elType'] === 'column' ? 'column_' : '');
            $el['id'] = $this->generate_element_id($prefix);
        }
        if (isset($el['elements']) && is_array($el['elements'])) {
            foreach ($el['elements'] as &$child) {
                $this->assign_element_ids($child);
            }
        }
    }

    /**
     * Generate a 7-character unique element ID (standard Elementor format)
     */
    private function generate_element_id($prefix = '') {
        return $prefix . substr(md5(uniqid((string) wp_rand(), true)), 0, 7);
    }

    /**
     * Generate SEO meta tags
     */
    private function generate_seo_meta($intent, $sections) {
        $hero = $sections[0] ?? array();
        $h1   = $hero['content']['heading'] ?? '';

        // Extract primary keyword from intent
        $focus_keyword = $intent['primary_keyword'] ?? '';

        // Determine schema type based on page intent
        $page_type = $intent['page_type'] ?? 'homepage';
        $schema_type = 'WebPage';
        if ($page_type === 'homepage') {
            $schema_type = 'LocalBusiness';
        } elseif ($page_type === 'service_page') {
            $schema_type = 'Service';
        } elseif ($page_type === 'about_page') {
            $schema_type = 'AboutPage';
        } elseif ($page_type === 'contact_page') {
            $schema_type = 'ContactPage';
        }

        // Meta Title (Target optimal SERP length: 50-60 chars)
        //
        // The location append is gated on a real, known location. It used to
        // run on whatever the description regex matched, which is how words
        // like "Affordable" reached live meta titles (defect 11).
        $meta_title = $intent['page_title'];
        if ($this->page_analyzer->has_location($intent)
            && strpos(strtolower($meta_title), strtolower($intent['location'])) === false) {
            $candidate = $meta_title . ' in ' . $intent['location'];
            if (mb_strlen($candidate) <= 60) {
                $meta_title = $candidate;
            }
        }
        if (mb_strlen($meta_title) > 60) {
            $meta_title = mb_substr($meta_title, 0, 57) . '...';
        }

        // Meta Description (Target optimal SERP length: 140-158 chars)
        $meta_desc = '';
        if (!empty($hero['content']['body_text'])) {
            $meta_desc = trim(wp_strip_all_tags((string) $hero['content']['body_text']));
        } elseif (!empty($hero['content']['subheading'])) {
            $meta_desc = trim(wp_strip_all_tags((string) $hero['content']['subheading']));
        }
        if (empty($meta_desc) && !empty($intent['description'])) {
            $meta_desc = trim((string) $intent['description']);
        }
        if (mb_strlen($meta_desc) > 158) {
            $meta_desc = mb_substr($meta_desc, 0, 155) . '...';
        }

        // Extract social/OG image from hero section if available
        // Only accept an OG image that actually resolves to this site's media
        // library. The model is still asked for image_url by some schemas, and
        // those URLs are invented (defect 4); a fabricated absolute URL in
        // _digispot_og_image would ship a broken social card. Full media
        // resolution lands in Phase 4.
        $og_candidate = $hero['content']['image_url'] ?? $hero['content']['hero_image_url'] ?? '';
        $og_image     = $this->sanitize_og_image($og_candidate);

        return array(
            'meta_title'       => $meta_title,
            'meta_description' => $meta_desc,
            'focus_keyword'    => $focus_keyword,
            'h1_tag'           => $h1,
            'schema_type'      => $schema_type,
            'og_image'         => $og_image,
            // No score here. The REST layer runs the real Digispot_SEO_Analyzer
            // against the saved page; null makes the UI render an em dash
            // rather than a fabricated 88 (defect 7).
            'estimated_score'  => null,
        );
    }

    /**
     * Accept an OG image only when it belongs to this site's media library.
     *
     * @return string Empty string when the URL cannot be trusted.
     */
    private function sanitize_og_image($url) {
        $url = trim((string) $url);

        if ('' === $url || !filter_var($url, FILTER_VALIDATE_URL)) {
            return '';
        }

        // Must be on this site.
        $home = wp_parse_url(home_url(), PHP_URL_HOST);
        $host = wp_parse_url($url, PHP_URL_HOST);
        if (!$host || !$home || strtolower($host) !== strtolower($home)) {
            return '';
        }

        // Must correspond to a real attachment.
        if (!attachment_url_to_postid($url)) {
            return '';
        }

        return esc_url_raw($url);
    }

    /**
     * Count total words in all sections
     */
    private function count_words($sections) {
        $total_words = 0;

        foreach ($sections as $section) {
            $total_words += $this->count_words_deep($section['content'] ?? '');
        }

        return $total_words;
    }

    /**
     * Count words in a nested content array.
     *
     * Recurses so repeater rows (FAQ answers, team bios, service cards) are
     * counted; the old version only saw top-level strings, so a page that was
     * mostly repeater copy reported almost no words.
     */
    private function count_words_deep($value) {
        if (is_array($value)) {
            $total = 0;
            foreach ($value as $item) {
                $total += $this->count_words_deep($item);
            }
            return $total;
        }

        if (!is_string($value)) {
            return 0;
        }

        // str_word_count() is byte-based and drops non-ASCII words entirely,
        // so a Hindi or German page counted near zero (defect 8).
        $text = trim(wp_strip_all_tags($value));
        if ('' === $text) {
            return 0;
        }

        return preg_match_all('/[\p{L}\p{N}]+/u', $text);
    }
}
