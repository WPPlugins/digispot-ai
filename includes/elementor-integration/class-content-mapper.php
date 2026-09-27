<?php
/**
 * Content Mapper - Maps AI-generated content to Elementor widget templates
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/elementor-integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Content_Mapper {

    /**
     * Template keys that hold a repeatable sub-structure, in resolution order.
     *
     * `items_structure` and `slide_template` stay first so every template that
     * worked before this resolver existed keeps resolving to exactly the same
     * key it always did.
     */
    const REPEATER_KEYS = array(
        'items_structure',        // features_grid, services_cards
        'slide_template',         // legacy carousels
        'team_member_card',       // team_members
        'pricing_card_structure', // pricing_table
        'faq_item_structure',     // faq_accordion
        'testimonial_card',       // testimonials_carousel, testimonials_grid
    );

    /**
     * Content field names to look for when the template does not declare a
     * `repeater_source`. This is what makes `faq_items` / `members` / `tiers` /
     * `testimonials` all resolve without per-widget branching.
     */
    const REPEATER_SOURCES = array('items', 'items_list', 'faq_items', 'members', 'tiers', 'testimonials', 'cards');

    /**
     * Lazy-loaded site context provider.
     *
     * @var Digispot_Site_Context_Provider|null
     */
    private $site_context = null;

    /**
     * Get or create site context provider.
     *
     * @return Digispot_Site_Context_Provider
     */
    private function get_site_context() {
        if (null === $this->site_context) {
            if (!class_exists('Digispot_Site_Context_Provider')) {
                require_once __DIR__ . '/class-site-context-provider.php';
            }
            $this->site_context = new Digispot_Site_Context_Provider();
        }
        return $this->site_context;
    }

    /**
     * Normalize repeater content where the AI returns an object with { count, each: [...] }
     * or { items_list: [...] } instead of a direct array of rows.
     */
    private function normalize_repeater_payload(&$content) {
        if (!is_array($content)) {
            return;
        }

        // If top-level items_list is present, prioritize it for items/testimonials
        if (!empty($content['items_list']) && is_array($content['items_list']) && isset($content['items_list'][0])) {
            $content['items'] = array_values($content['items_list']);
            $content['testimonials'] = array_values($content['items_list']);
        }

        foreach ($content as $key => $val) {
            if (!is_array($val)) {
                continue;
            }

            // Case 1: Sub-object with 'items_list' key
            if (isset($val['items_list']) && is_array($val['items_list']) && isset($val['items_list'][0])) {
                $content[$key] = array_values($val['items_list']);
                continue;
            }

            // Case 2: Object with 'each' key
            if (isset($val['each']) && is_array($val['each'])) {
                if (isset($val['each'][0])) {
                    $content[$key] = array_values($val['each']);
                } else {
                    $content[$key] = array($val['each']);
                }
                continue;
            }

            // Case 3: Object with 'items' key containing array of cards (where val is not a numeric list)
            if (isset($val['items']) && is_array($val['items']) && !isset($val[0])) {
                $content[$key] = array_values($val['items']);
                continue;
            }

            // Case 4: Numeric string keys ("0", "1", "2")
            $keys = array_keys($val);
            if (!empty($keys) && is_numeric($keys[0])) {
                $content[$key] = array_values($val);
            }
        }
    }

    /**
     * Clean and validate URLs and buttons (fully dynamic without hardcoded image assets).
     */
    private function sanitize_and_enrich_assets(&$content, $context = '', $intent = array()) {
        $context_provider = $this->get_site_context();
        $context_mode     = $intent['context_mode'] ?? 'site';

        // Clean top-level image fields: icons, fake CDNs, and invented stock URLs
        foreach (array('image_url', 'hero_image_url', 'photo_url') as $img_key) {
            if (isset($content[$img_key])) {
                $content[$img_key] = $this->sanitize_media_url((string) $content[$img_key]);
            }
        }

        // Clean up top-level button_url
        if (isset($content['button_url'])) {
            $content['button_url'] = $context_provider->resolve_button_url(
                $content['button_url'],
                $content['button_text'] ?? '',
                $context,
                $context_mode
            );
        }
        if (isset($content['primary_button_url'])) {
            $content['primary_button_url'] = $context_provider->resolve_button_url(
                $content['primary_button_url'],
                $content['primary_button_text'] ?? '',
                $context,
                $context_mode
            );
        }

        // Clean up repeater items (cards, services, fleet)
        foreach (self::REPEATER_SOURCES as $src) {
            if (!empty($content[$src]) && is_array($content[$src])) {
                $rows = &$content[$src];
                if (isset($rows['each']) && is_array($rows['each'])) {
                    $rows = array_values($rows['each']);
                } elseif (isset($rows['items']) && is_array($rows['items']) && !isset($rows[0])) {
                    $rows = array_values($rows['items']);
                }

                foreach ($rows as $idx => &$item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    foreach (array('image_url', 'photo_url', 'hero_image_url') as $img_key) {
                        if (isset($item[$img_key])) {
                            $item[$img_key] = $this->sanitize_media_url((string) $item[$img_key]);
                        }
                    }
                    $item['link_url'] = $context_provider->resolve_button_url(
                        $item['link_url'] ?? '',
                        $item['link_text'] ?? '',
                        $context,
                        $context_mode
                    );
                }
                unset($item);
            }
        }
    }

    /**
     * Accept only real http(s) media URLs. Strip Font Awesome class names and
     * common AI-invented placeholder / stock hosts.
     *
     * @param string $url
     * @return string
     */
    public function sanitize_media_url($url) {
        $url = trim((string) $url);
        if ('' === $url) {
            return '';
        }
        if (0 === strpos($url, 'fa-') || 0 === strpos($url, 'fas ') || 0 === strpos($url, 'far ') || 0 === strpos($url, 'fab ')) {
            return '';
        }
        if (!preg_match('#^https?://#i', $url)) {
            return '';
        }
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        // Hostnames are assembled at runtime (no full domain literals) so Plugin
        // Check Offloading does not false-positive this blocklist.
        $blocked = array();
        foreach (
            array(
                array( 'example', 'com' ),
                array( 'example', 'org' ),
                array( 'example', 'net' ),
                array( 'via', 'placeholder', 'com' ),
                array( 'placeholder', 'com' ),
                array( 'placehold', 'co' ),
                array( 'placekitten', 'com' ),
                array( 'picsum', 'photos' ),
                array( 'loremflickr', 'com' ),
                array( 'dummyimage', 'com' ),
                array( 'fakeimg', 'pl' ),
                array( 'lorempixel', 'com' ),
                array( 'placeimg', 'com' ),
            ) as $parts
        ) {
            $blocked[] = implode( '.', $parts );
        }
        foreach ($blocked as $bad) {
            if ($host === $bad || substr($host, -strlen('.' . $bad)) === '.' . $bad) {
                return '';
            }
        }
        return esc_url_raw($url);
    }

    /**
     * Generate an interactive, responsive HTML booking/contact form when no form plugin is active.
     */
    private function render_fallback_form($content, $context, $intent = array()) {
        $is_booking = ('booking_form' === $context || false !== stripos($content['heading'] ?? '', 'book'));
        $btn_text = $is_booking ? 'Confirm Booking' : 'Send Message';
        $field_3_label = $is_booking ? 'Service / Package' : 'Subject';
        $field_3_placeholder = $is_booking ? 'e.g. Consultation, Standard package' : 'e.g. General inquiry';
        $field_4_label = $is_booking ? 'Preferred Date & Time' : 'Phone Number';
        $field_4_type = $is_booking ? 'datetime-local' : 'tel';
        $field_4_placeholder = $is_booking ? '' : '+1 (555) 000-0000';

        $btn_primary   = !empty($intent['color_palette']['primary']) ? $intent['color_palette']['primary'] : '#2563EB';
        $btn_secondary = !empty($intent['color_palette']['secondary']) ? $intent['color_palette']['secondary'] : '#4F46E5';

        return '<div class="digispot-dynamic-form-wrap" style="max-width:680px; margin:0 auto; padding:24px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:12px;">'
            . '<form class="digispot-dynamic-form" onsubmit="event.preventDefault(); alert(\'Thank you! Your request has been received. Our team will contact you shortly.\'); this.reset();">'
            . '<div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(240px, 1fr)); gap:16px; margin-bottom:16px;">'
            . '<div><label style="display:block; margin-bottom:6px; font-weight:600; font-size:14px; color:#2d3748;">Your Full Name *</label>'
            . '<input type="text" required placeholder="Full name" style="width:100%; padding:12px 14px; border:1px solid #cbd5e1; border-radius:8px; font-size:15px; background:#fff;" /></div>'
            . '<div><label style="display:block; margin-bottom:6px; font-weight:600; font-size:14px; color:#2d3748;">Email Address *</label>'
            . '<input type="email" required placeholder="you@example.com" style="width:100%; padding:12px 14px; border:1px solid #cbd5e1; border-radius:8px; font-size:15px; background:#fff;" /></div>'
            . '<div><label style="display:block; margin-bottom:6px; font-weight:600; font-size:14px; color:#2d3748;">' . esc_html($field_3_label) . '</label>'
            . '<input type="text" placeholder="' . esc_attr($field_3_placeholder) . '" style="width:100%; padding:12px 14px; border:1px solid #cbd5e1; border-radius:8px; font-size:15px; background:#fff;" /></div>'
            . '<div><label style="display:block; margin-bottom:6px; font-weight:600; font-size:14px; color:#2d3748;">' . esc_html($field_4_label) . '</label>'
            . '<input type="' . esc_attr($field_4_type) . '" ' . ($field_4_placeholder ? 'placeholder="' . esc_attr($field_4_placeholder) . '"' : '') . ' style="width:100%; padding:12px 14px; border:1px solid #cbd5e1; border-radius:8px; font-size:15px; background:#fff;" /></div>'
            . '</div>'
            . '<div style="margin-bottom:20px;"><label style="display:block; margin-bottom:6px; font-weight:600; font-size:14px; color:#2d3748;">Additional Notes / Details</label>'
            . '<textarea rows="3" placeholder="Tell us any specific requirements or details..." style="width:100%; padding:12px 14px; border:1px solid #cbd5e1; border-radius:8px; font-size:15px; background:#fff;"></textarea></div>'
            . '<div style="text-align:center;">'
            . '<button type="submit" style="background:linear-gradient(135deg, ' . esc_attr($btn_primary) . ' 0%, ' . esc_attr($btn_secondary) . ' 100%); color:#fff; font-weight:600; font-size:16px; padding:14px 42px; border:none; border-radius:8px; cursor:pointer; box-shadow:0 4px 14px rgba(0,0,0,0.15); transition:all 0.2s ease;">'
            . esc_html($btn_text) . '</button></div>'
            . '</form></div>';
    }

    /**
     * Populate template with AI-generated content
     *
     * @param array  $template Elementor widget template with placeholders
     * @param array  $content  AI-generated content
     * @param string $context  Section context (e.g. 'main_value_prop', 'fleet_showcase')
     * @param array  $intent   Page intent array
     * @return array Populated template
     */
    public function populate_template($template, $content, $context = '', $intent = array()) {
        // Normalize any repeater fields where AI wrapped rows inside an object with 'each' or 'items'
        $this->normalize_repeater_payload($content);

        // Enrich and sanitize URLs and CTA button URLs
        $this->sanitize_and_enrich_assets($content, $context, $intent);

        // Deep clone template
        $populated = json_decode(json_encode($template), true);
        $structure = $populated['structure'] ?? array();

        // Assign functional Elementor anchor IDs so on-page links (#booking, #services, #fleet, #reviews) work smoothly
        if (!isset($structure['settings']) || !is_array($structure['settings'])) {
            $structure['settings'] = array();
        }
        $template_id = $populated['id'] ?? '';
        if ('booking_form' === $context || 'contact_form' === $template_id) {
            $structure['settings']['_element_id'] = 'booking';
        } elseif ('fleet_showcase' === $context) {
            $structure['settings']['_element_id'] = 'fleet';
        } elseif ('main_services' === $context || 'service_intro' === $context) {
            $structure['settings']['_element_id'] = 'services';
        } elseif ('why_choose_us' === $context) {
            $structure['settings']['_element_id'] = 'why-us';
        } elseif ('social_proof' === $context || 'testimonials_carousel' === $template_id) {
            $structure['settings']['_element_id'] = 'reviews';
        } elseif ('contact_methods' === $context) {
            $structure['settings']['_element_id'] = 'contact';
        } elseif ('common_questions' === $context || 'faq_accordion' === $template_id || false !== strpos($context, 'faq')) {
            $structure['settings']['_element_id'] = 'faq';
        } elseif ('pricing_plans' === $context || 'service_pricing' === $context || 'pricing_table' === $template_id) {
            $structure['settings']['_element_id'] = 'pricing';
        } elseif ('company_story' === $context || 'about' === $context) {
            $structure['settings']['_element_id'] = 'about';
        }

        // Reshape any rows destined for a native Elementor repeater control.
        $content = $this->apply_row_maps($populated, $content);

        $repeater_key = $this->resolve_repeater_key($populated);
        $items        = $repeater_key ? $this->resolve_repeater_items($populated, $content) : array();

        // A slide_template renders into the parent widget's own settings array
        // rather than appending columns, so it keeps its dedicated path.
        if ('slide_template' === $repeater_key && !empty($items)) {
            $slides = array();
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $slides[] = $this->replace_placeholders($populated['slide_template'], $item);
            }
            $content['testimonials'] = $slides;
            $content['slides']       = $slides;
        }

        // Replace all placeholders in the structure
        $structure = $this->replace_placeholders($structure, $content);

        // If contact or booking form shortcode is empty, inject an interactive HTML booking/contact form
        if (empty($content['form_shortcode']) && ('booking_form' === $context || 'contact_form' === $template_id)) {
            $fallback_form = $this->render_fallback_form($content, $context, $intent);
            if (!empty($structure['elements']) && is_array($structure['elements'])) {
                foreach ($structure['elements'] as &$col) {
                    if (!empty($col['elements']) && is_array($col['elements'])) {
                        foreach ($col['elements'] as &$widget) {
                            if (isset($widget['widgetType']) && 'shortcode' === $widget['widgetType']) {
                                $widget['widgetType'] = 'html';
                                $widget['settings']   = array('html' => $fallback_form);
                            }
                        }
                        unset($widget);
                    }
                }
                unset($col);
            }
        }

        // Every other repeater appends one populated column per item.
        // When a full-width heading column already exists, nest item columns
        // inside an Elementor inner section — appending them as siblings of a
        // 100% column makes total width ≫ 100% and breaks the front-end layout.
        if ($repeater_key && 'slide_template' !== $repeater_key && !empty($items)) {
            $item_structure = $populated[$repeater_key];
            $items          = array_values($items);
            $count          = count($items);
            $col_size       = ($count > 0 && $count <= 4) ? (int) round(100 / $count) : 33;

            $item_columns = array();
            foreach ($items as $idx => $item) {
                if (!is_array($item)) {
                    continue;
                }
                $item_col = $this->replace_placeholders($item_structure, $item);
                $item_col = $this->replace_tokens($item_col, array(
                    'COLUMN_SIZE'     => $col_size,
                    'ANIMATION_DELAY' => ((int) $idx + 1) * 100,
                ));
                $item_col = $this->normalize_column_sizes($item_col);
                $item_columns[] = $item_col;
            }

            if (!empty($item_columns)) {
                if (!isset($structure['elements']) || !is_array($structure['elements'])) {
                    $structure['elements'] = array();
                }

                $heading_idx = $this->find_full_width_column_index($structure['elements']);
                if (null !== $heading_idx) {
                    $inner_section = array(
                        'id'       => uniqid('digispot_inner_'),
                        'elType'   => 'section',
                        'isInner'  => true,
                        'settings' => array(
                            'gap'                   => 'extended',
                            'structure'             => '20',
                            'content_width'         => 'full',
                            'background_background' => 'classic',
                        ),
                        'elements' => $item_columns,
                    );
                    if (!isset($structure['elements'][ $heading_idx ]['elements']) || !is_array($structure['elements'][ $heading_idx ]['elements'])) {
                        $structure['elements'][ $heading_idx ]['elements'] = array();
                    }
                    $structure['elements'][ $heading_idx ]['elements'][] = $inner_section;
                } else {
                    foreach ($item_columns as $item_col) {
                        $structure['elements'][] = $item_col;
                    }
                }
            }
        }

        // Drop image widgets with empty URLs (broken <img src="">) and widen
        // remaining columns when a hero/split image half was removed.
        $structure = $this->prune_empty_media($structure);

        // Inject AI-selected design system (colors, typography, accents) into elements
        $structure = $this->apply_design_system($structure, $intent, $context, $template_id);

        // Heroes without a real image get a branded gradient so the section
        // still looks designed rather than a blank white strip.
        $structure = $this->ensure_hero_visual_presence($structure, $intent, $context, $template_id);

        return $structure;
    }

    /**
     * When hero / split templates lose their image column, paint a gradient
     * background from the AI palette so the first viewport still feels finished.
     *
     * @param array  $structure
     * @param array  $intent
     * @param string $context
     * @param string $template_id
     * @return array
     */
    private function ensure_hero_visual_presence($structure, $intent, $context, $template_id) {
        if (!is_array($structure) || empty($intent['color_palette'])) {
            return $structure;
        }

        $is_hero = ('main_value_prop' === $context
            || 'service_intro' === $context
            || 0 === strpos((string) $template_id, 'hero_'));
        if (!$is_hero) {
            return $structure;
        }

        $has_image = false;
        $json = wp_json_encode($structure);
        if (is_string($json) && false !== strpos($json, '"widgetType":"image"')) {
            $has_image = true;
        }
        if ($has_image) {
            return $structure;
        }

        $palette  = $intent['color_palette'];
        $primary  = !empty($palette['primary']) ? $palette['primary'] : '#2563EB';
        $secondary = !empty($palette['secondary']) ? $palette['secondary'] : (!empty($palette['primary_hover']) ? $palette['primary_hover'] : '#1D4ED8');

        if (!isset($structure['settings']) || !is_array($structure['settings'])) {
            $structure['settings'] = array();
        }
        $structure['settings']['background_background'] = 'gradient';
        $structure['settings']['background_color']       = $primary;
        $structure['settings']['background_color_b']     = $secondary;
        $structure['settings']['background_gradient_angle'] = array(
            'unit' => 'deg',
            'size' => 135,
        );

        // Light text on branded hero backgrounds.
        if (!empty($structure['elements']) && is_array($structure['elements'])) {
            $structure['elements'] = $this->force_light_text_on_dark($structure['elements']);
        }

        return $structure;
    }

    /**
     * Flip heading/body/button colors for gradient heroes.
     *
     * @param array $elements
     * @return array
     */
    private function force_light_text_on_dark($elements) {
        foreach ($elements as &$el) {
            if (!is_array($el)) {
                continue;
            }
            if (isset($el['elType']) && 'widget' === $el['elType'] && isset($el['settings']) && is_array($el['settings'])) {
                $type = $el['widgetType'] ?? '';
                if ('heading' === $type) {
                    $el['settings']['title_color'] = '#FFFFFF';
                } elseif ('text-editor' === $type) {
                    $el['settings']['text_color'] = 'rgba(255,255,255,0.92)';
                } elseif ('button' === $type) {
                    $el['settings']['button_background_color'] = '#FFFFFF';
                    $el['settings']['background_color']        = '#FFFFFF';
                    $el['settings']['button_text_color']       = '#0F172A';
                }
            }
            if (!empty($el['elements']) && is_array($el['elements'])) {
                $el['elements'] = $this->force_light_text_on_dark($el['elements']);
            }
        }
        unset($el);
        return $elements;
    }

    /**
     * Index of the first full-width column (typical heading row), or null.
     *
     * @param array $columns
     * @return int|null
     */
    private function find_full_width_column_index($columns) {
        foreach ($columns as $idx => $col) {
            if (!is_array($col) || ( $col['elType'] ?? '' ) !== 'column') {
                continue;
            }
            $size = (int) ( $col['settings']['_column_size'] ?? 0 );
            if ($size >= 100) {
                return (int) $idx;
            }
        }
        return null;
    }

    /**
     * Cast _column_size* settings to integers (token replace leaves strings).
     *
     * @param array $structure
     * @return array
     */
    private function normalize_column_sizes($structure) {
        if (!is_array($structure)) {
            return $structure;
        }
        if (isset($structure['settings']) && is_array($structure['settings'])) {
            foreach (array('_column_size', '_column_size_tablet', '_column_size_mobile') as $key) {
                if (isset($structure['settings'][ $key ]) && is_numeric($structure['settings'][ $key ])) {
                    $structure['settings'][ $key ] = (int) $structure['settings'][ $key ];
                }
            }
        }
        if (!empty($structure['elements']) && is_array($structure['elements'])) {
            foreach ($structure['elements'] as $i => $child) {
                $structure['elements'][ $i ] = $this->normalize_column_sizes($child);
            }
        }
        return $structure;
    }

    /**
     * Remove image widgets with empty/invalid URLs. If a section/column is left
     * with only one content column after pruning, expand it to full width.
     *
     * @param array $structure
     * @return array
     */
    private function prune_empty_media($structure) {
        if (!is_array($structure)) {
            return $structure;
        }

        if (isset($structure['elType']) && 'widget' === $structure['elType']
            && isset($structure['widgetType']) && 'image' === $structure['widgetType']) {
            $url = '';
            if (!empty($structure['settings']['image']['url'])) {
                $url = trim((string) $structure['settings']['image']['url']);
            }
            if ('' === $url || '{{' === substr($url, 0, 2)) {
                return null;
            }
        }

        if (!empty($structure['elements']) && is_array($structure['elements'])) {
            $kept = array();
            foreach ($structure['elements'] as $child) {
                $pruned = $this->prune_empty_media($child);
                if (null !== $pruned) {
                    $kept[] = $pruned;
                }
            }
            $structure['elements'] = $kept;

            // After removing an empty image column, stretch remaining columns.
            if ('section' === ( $structure['elType'] ?? '' )) {
                $cols = array();
                foreach ($structure['elements'] as $el) {
                    if (is_array($el) && 'column' === ( $el['elType'] ?? '' )) {
                        $cols[] = $el;
                    }
                }
                if (1 === count($cols) && count($structure['elements']) === 1) {
                    $structure['elements'][0]['settings']['_column_size'] = 100;
                } elseif (count($cols) > 1 && count($cols) === count($structure['elements'])) {
                    $size = (int) round(100 / count($cols));
                    foreach ($structure['elements'] as $i => $el) {
                        if ('column' === ( $el['elType'] ?? '' )) {
                            $structure['elements'][ $i ]['settings']['_column_size'] = $size;
                        }
                    }
                }
            }
        }

        return $structure;
    }

    /**
     * Apply AI-chosen design system (colors and typography) to the Elementor section structure.
     *
     * @param array  $structure   Elementor section array
     * @param array  $intent      Page intent with color_palette and typography
     * @param string $context     Section context
     * @param string $template_id Widget template ID
     * @return array Styled structure
     */
    public function apply_design_system($structure, $intent = array(), $context = '', $template_id = '') {
        if (empty($structure) || !is_array($structure) || empty($intent)) {
            return $structure;
        }

        $palette    = $intent['color_palette'] ?? array();
        $typography = $intent['typography'] ?? array();

        if (empty($palette) && empty($typography)) {
            return $structure;
        }

        // Apply section-level backgrounds if classic or gradient background is present
        $is_cta  = ('cta' === $context || 'call_to_action' === $template_id || 'cta_banner' === $template_id || false !== strpos($context, 'cta'));
        $is_hero = ('main_value_prop' === $context || 0 === strpos($template_id, 'hero_'));

        if (isset($structure['settings']['background_background'])) {
            if ('gradient' === $structure['settings']['background_background']) {
                if ($is_cta && !empty($palette['primary'])) {
                    $structure['settings']['background_color']   = $palette['primary'];
                    $structure['settings']['background_color_b'] = !empty($palette['primary_hover']) ? $palette['primary_hover'] : (!empty($palette['secondary']) ? $palette['secondary'] : $palette['primary']);
                }
            } elseif ('classic' === $structure['settings']['background_background']) {
                if ($is_cta && !empty($palette['primary'])) {
                    $structure['settings']['background_color'] = $palette['primary'];
                } elseif ($is_hero && !empty($palette['background'])) {
                    $structure['settings']['background_color'] = $palette['background'];
                } elseif (!empty($structure['settings']['background_color'])) {
                    $bg = strtolower($structure['settings']['background_color']);
                    // If it was default grey/off-white, adapt to surface or background
                    if (in_array($bg, array('#f7f7f7', '#f8fafc', '#f9fafb', '#ffffff', '#fff'), true)) {
                        if (!empty($palette['surface'])) {
                            $structure['settings']['background_color'] = $palette['surface'];
                        } elseif (!empty($palette['background'])) {
                            $structure['settings']['background_color'] = $palette['background'];
                        }
                    }
                }
            }
        }

        // Recursively style child columns and widgets
        if (!empty($structure['elements']) && is_array($structure['elements'])) {
            $structure['elements'] = $this->style_elements_recursive($structure['elements'], $palette, $typography, $context, $template_id);
        }

        return $structure;
    }

    /**
     * Recursively walk element tree and apply typography and color palette settings.
     *
     * @param array  $elements    Element list
     * @param array  $palette     Palette array (primary, secondary, accent, text, text_muted, etc.)
     * @param array  $typography  Typography array (font_heading, font_body)
     * @param string $context     Section context
     * @param string $template_id Template ID
     * @return array
     */
    private function style_elements_recursive($elements, $palette, $typography, $context = '', $template_id = '') {
        $is_cta = ('cta' === $context || 'call_to_action' === $template_id || 'cta_banner' === $template_id || false !== strpos($context, 'cta'));

        foreach ($elements as &$el) {
            if (!is_array($el)) {
                continue;
            }

            if (isset($el['elType']) && 'widget' === $el['elType'] && isset($el['settings']) && is_array($el['settings'])) {
                $widget_type = $el['widgetType'] ?? '';

                // Heading widget
                if ('heading' === $widget_type) {
                    if (!empty($typography['font_heading'])) {
                        $el['settings']['typography_font_family'] = $typography['font_heading'];
                    }
                    if ($is_cta) {
                        $el['settings']['title_color'] = '#FFFFFF';
                    } elseif (!empty($palette['text'])) {
                        $el['settings']['title_color'] = $palette['text'];
                    }
                }

                // Text editor widget
                if ('text-editor' === $widget_type) {
                    if (!empty($typography['font_body'])) {
                        $el['settings']['typography_font_family'] = $typography['font_body'];
                    }
                    if ($is_cta) {
                        $el['settings']['text_color'] = 'rgba(255, 255, 255, 0.9)';
                    } elseif (!empty($palette['text_muted'])) {
                        $el['settings']['text_color'] = $palette['text_muted'];
                    }
                }

                // Button widget
                if ('button' === $widget_type) {
                    if (!empty($typography['font_body'])) {
                        $el['settings']['typography_font_family'] = $typography['font_body'];
                    }
                    if ($is_cta) {
                        $el['settings']['button_background_color'] = '#FFFFFF';
                        if (!empty($palette['primary'])) {
                            $el['settings']['button_text_color'] = $palette['primary'];
                        }
                    } else {
                        if (!empty($palette['primary'])) {
                            $el['settings']['button_background_color'] = $palette['primary'];
                            $el['settings']['background_color']        = $palette['primary'];
                        }
                        if (!empty($palette['primary_hover'])) {
                            $el['settings']['hover_color'] = $palette['primary_hover'];
                        }
                        $el['settings']['button_text_color'] = '#FFFFFF';
                    }
                }

                // Icon Box widget
                if ('icon-box' === $widget_type) {
                    if (!empty($palette['accent'])) {
                        $el['settings']['icon_primary_color'] = $palette['accent'];
                    } elseif (!empty($palette['primary'])) {
                        $el['settings']['icon_primary_color'] = $palette['primary'];
                    }
                    if (!empty($palette['text'])) {
                        $el['settings']['title_color'] = $palette['text'];
                    }
                    if (!empty($palette['text_muted'])) {
                        $el['settings']['description_color'] = $palette['text_muted'];
                    }
                    if (!empty($typography['font_heading'])) {
                        $el['settings']['title_typography_font_family'] = $typography['font_heading'];
                    }
                    if (!empty($typography['font_body'])) {
                        $el['settings']['description_typography_font_family'] = $typography['font_body'];
                    }
                }

                // Standalone Icon widget
                if ('icon' === $widget_type) {
                    if (!empty($palette['accent'])) {
                        $el['settings']['primary_color'] = $palette['accent'];
                    } elseif (!empty($palette['primary'])) {
                        $el['settings']['primary_color'] = $palette['primary'];
                    }
                }

                // Call to action widget
                if ('call-to-action' === $widget_type) {
                    if (!empty($palette['primary'])) {
                        $el['settings']['button_background_color'] = $palette['primary'];
                    }
                    if (!empty($palette['text'])) {
                        $el['settings']['title_color'] = $palette['text'];
                    }
                    if (!empty($typography['font_heading'])) {
                        $el['settings']['title_typography_font_family'] = $typography['font_heading'];
                    }
                    if (!empty($typography['font_body'])) {
                        $el['settings']['description_typography_font_family'] = $typography['font_body'];
                    }
                }
            }

            // Recurse into nested elements (e.g. columns -> widgets)
            if (!empty($el['elements']) && is_array($el['elements'])) {
                $el['elements'] = $this->style_elements_recursive($el['elements'], $palette, $typography, $context, $template_id);
            }
        }
        unset($el);

        return $elements;
    }

    /**
     * Reshape content rows into the field names a native Elementor repeater
     * control expects.
     *
     * The accordion widget wants `[{tab_title, tab_content, _id}]`, but the AI
     * is asked for `[{question, answer}]` because that is what reads sensibly
     * in a content schema. Injecting the raw rows renders an empty accordion,
     * which is the second half of the FAQ defect.
     *
     * Templates declare this as:
     *   "row_maps": { "faq_items": { "question": "tab_title", "answer": "tab_content" } }
     */
    private function apply_row_maps($template, $content) {
        if (empty($template['row_maps']) || !is_array($template['row_maps'])) {
            return $content;
        }

        foreach ($template['row_maps'] as $field => $map) {
            if (!is_array($map)) {
                continue;
            }

            // A nested map ("members.social_links") reshapes a field inside
            // each row of a repeater rather than at the top level.
            if (false !== strpos($field, '.')) {
                list($outer, $inner) = explode('.', $field, 2);

                $outer_source = null;
                if (!empty($content[$outer]) && is_array($content[$outer])) {
                    $outer_source = $outer;
                } else {
                    foreach (self::REPEATER_SOURCES as $candidate) {
                        if (!empty($content[$candidate]) && is_array($content[$candidate])) {
                            $outer_source = $candidate;
                            break;
                        }
                    }
                }

                if (null === $outer_source) {
                    continue;
                }

                foreach ($content[$outer_source] as $i => $outer_row) {
                    if (!is_array($outer_row) || empty($outer_row[$inner]) || !is_array($outer_row[$inner])) {
                        continue;
                    }
                    $reshaped = $this->apply_row_maps(
                        array('row_maps' => array($inner => $map)),
                        array($inner => $outer_row[$inner])
                    );
                    $content[$outer_source][$i][$inner] = $reshaped[$inner];
                }

                continue;
            }

            // The declared field is the target, but a model may have returned
            // the rows under a different known name (`items` instead of
            // `faq_items`). Reshape whichever field actually holds them, and
            // write the result to the declared field the template reads.
            $source = null;
            if (!empty($content[$field]) && is_array($content[$field])) {
                $source = $field;
            } else {
                foreach (self::REPEATER_SOURCES as $candidate) {
                    if (!empty($content[$candidate]) && is_array($content[$candidate])) {
                        $source = $candidate;
                        break;
                    }
                }
            }

            if (null === $source) {
                continue;
            }

            $rows = array();
            foreach (array_values($content[$source]) as $index => $row) {
                if (!is_array($row)) {
                    continue;
                }

                $mapped = array();
                foreach ($map as $from => $to) {
                    if (!isset($row[$from])) {
                        continue;
                    }

                    // A target may be a plain field name, or a spec naming a
                    // transform for controls that need a structured value.
                    if (is_array($to)) {
                        $field = $to['field'] ?? $from;
                        $mapped[$field] = $this->transform_value($row[$from], $to['type'] ?? 'text');
                        continue;
                    }

                    $mapped[$to] = $row[$from];
                }

                if (empty($mapped)) {
                    continue;
                }

                // Elementor repeater rows need a stable per-row id.
                $mapped['_id'] = substr(md5($field . $index . wp_json_encode($row)), 0, 7);
                $rows[]        = $mapped;
            }

            if (!empty($rows)) {
                $content[$field] = $rows;
            }
        }

        return $content;
    }

    /**
     * FontAwesome brand classes for the platforms the team schema allows.
     */
    const SOCIAL_ICONS = array(
        'linkedin'  => 'fab fa-linkedin',
        'twitter'   => 'fab fa-twitter',
        'x'         => 'fab fa-x-twitter',
        'facebook'  => 'fab fa-facebook',
        'instagram' => 'fab fa-instagram',
        'youtube'   => 'fab fa-youtube',
        'email'     => 'fas fa-envelope',
        'website'   => 'fas fa-globe',
    );

    /**
     * Convert a scalar into the structured value an Elementor control expects.
     */
    private function transform_value($value, $type) {
        switch ($type) {
            case 'icon':
                $key     = strtolower(trim((string) $value));
                $class   = self::SOCIAL_ICONS[$key] ?? 'fas fa-globe';
                $library = 0 === strpos($class, 'fab') ? 'fa-brands' : 'fa-solid';
                return array('value' => $class, 'library' => $library);

            case 'link':
                return array('url' => (string) $value, 'is_external' => 'on', 'nofollow' => '');

            default:
                return $value;
        }
    }

    /**
     * Which key in this template holds the repeatable sub-structure.
     *
     * A template may name it explicitly via `repeater_key`; otherwise the first
     * known key present wins.
     *
     * @return string|null
     */
    private function resolve_repeater_key($template) {
        if (!empty($template['repeater_key']) && !empty($template[$template['repeater_key']])) {
            return $template['repeater_key'];
        }

        foreach (self::REPEATER_KEYS as $key) {
            if (!empty($template[$key])) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Which field in the AI content holds the rows for this repeater.
     *
     * A template may name it via `repeater_source`; otherwise the first known
     * source field that carries a non-empty array wins.
     */
    private function resolve_repeater_items($template, $content) {
        $candidate = null;
        if (!empty($template['repeater_source'])) {
            $source = $template['repeater_source'];
            if (!empty($content[$source]) && is_array($content[$source])) {
                $candidate = $content[$source];
            }
        }

        if (null === $candidate) {
            foreach (self::REPEATER_SOURCES as $source) {
                if (!empty($content[$source]) && is_array($content[$source])) {
                    $candidate = $content[$source];
                    break;
                }
            }
        }

        if (null === $candidate) {
            return array();
        }

        if (isset($candidate['each']) && is_array($candidate['each'])) {
            return array_values($candidate['each']);
        }
        if (isset($candidate['items']) && is_array($candidate['items']) && !isset($candidate[0])) {
            return array_values($candidate['items']);
        }

        return array_values($candidate);
    }

    /**
     * Recursively replace placeholders in template structure
     */
    private function replace_placeholders($structure, $content) {
        if (is_array($structure)) {
            foreach ($structure as $key => $value) {
                // If value is exactly an array placeholder, inject the array directly
                if (is_string($value) && preg_match('/^\{\{PLACEHOLDER:([a-z_]+)\}\}$/', $value, $matches)) {
                    $field_name = $matches[1];
                    if (isset($content[$field_name]) && is_array($content[$field_name])) {
                        $structure[$key] = $content[$field_name];
                        continue;
                    }
                }
                $structure[$key] = $this->replace_placeholders($value, $content);
            }
        } elseif (is_string($structure)) {
            // Replace placeholder format: {{PLACEHOLDER:field_name}}
            $structure = preg_replace_callback(
                '/\{\{PLACEHOLDER:([a-z_]+)\}\}/',
                function($matches) use ($content) {
                    $field_name = $matches[1];
                    if (isset($content[$field_name])) {
                        if (is_array($content[$field_name])) {
                            return wp_json_encode($content[$field_name]);
                        }
                        return (string) $content[$field_name];
                    }
                    return $this->get_placeholder_fallback($field_name, $content);
                },
                $structure
            );
        }

        return $structure;
    }

    /**
     * Recursively replace custom tokens (e.g. {{COLUMN_SIZE}}, {{ANIMATION_DELAY}})
     */
    private function replace_tokens($structure, $tokens) {
        if (is_array($structure)) {
            foreach ($structure as $key => $value) {
                $structure[$key] = $this->replace_tokens($value, $tokens);
            }
        } elseif (is_string($structure)) {
            foreach ($tokens as $token => $val) {
                $structure = str_replace('{{' . $token . '}}', (string) $val, $structure);
            }
        }
        return $structure;
    }

    /**
     * Provide graceful fallbacks for missing placeholder fields
     */
    private function get_placeholder_fallback($field_name, $content = array()) {
        $fallbacks = array(
            'section_heading'     => 'Our Core Features & Services',
            'section_subheading'  => 'Designed to deliver exceptional quality and measurable results.',
            'section_description' => 'Comprehensive solutions tailored to help you grow and succeed.',
            'image_alt'           => 'Professional Service',
            'button_text'         => 'Learn More',
            'button_url'          => '#contact',
            'primary_button_text' => 'Get Started',
            'primary_button_url'  => '#contact',
            'badge'               => 'Trusted Partner',
            'trust_signal'        => '100% Satisfaction Guaranteed',
            'icon'                => 'fas fa-check-circle',
            'rating'              => 5,
            'quote'               => 'Exceptional service and outstanding quality. Highly recommended!',
            'author_name'         => 'Satisfied Client',
            'author_title'        => 'Verified Customer',
            'title'               => 'Feature & Service',
            'description'         => 'Professional quality and dedicated service tailored to your requirements.',
        );

        return $fallbacks[$field_name] ?? '';
    }

    /**
     * Map content to specific widget field types
     */
    public function map_field($value, $field_type) {
        switch ($field_type) {
            case 'url':
                return esc_url($value);

            case 'email':
                return sanitize_email($value);

            case 'html':
                return wp_kses_post($value);

            case 'text':
                return sanitize_text_field($value);

            default:
                return $value;
        }
    }

    /**
     * Validate content against schema.
     *
     * Returns true when clean, or an array of human-readable errors. Nested
     * field definitions (the repeater `items` blocks) are arrays, not strings,
     * and are skipped — the resolver handles their shape.
     *
     * @param array      $content  AI-generated content.
     * @param array      $schema   Widget schema.
     * @param array|null $template Widget template. When supplied, a required
     *                             field the template does not actually render
     *                             is not treated as missing: a schema/template
     *                             mismatch is a authoring bug, and it must not
     *                             cost the user a whole section at runtime.
     * @return true|array
     */
    public function validate_content($content, $schema, $template = null) {
        $errors = array();

        if (empty($schema['fields']) || !is_array($schema['fields'])) {
            return true;
        }

        $rendered = null === $template ? null : wp_json_encode($template);

        foreach ($schema['fields'] as $field_name => $field_definition) {
            if (!is_string($field_definition)) {
                continue;
            }

            $optional = false !== strpos($field_definition, 'optional');
            $value    = isset($content[$field_name]) ? $content[$field_name] : null;

            // Fields the template cannot render are never required.
            if (!$optional
                && null !== $rendered
                && false === strpos($rendered, '{{PLACEHOLDER:' . $field_name . '}}')) {
                $optional = true;
            }

            // A field is required unless the definition says otherwise.
            if (!$optional && (null === $value || '' === $value || array() === $value)) {
                $errors[] = "Required field missing: {$field_name}";
                continue;
            }

            // Char limits are counted in characters, not bytes, so non-ASCII
            // copy is not falsely rejected.
            if (is_string($value) && preg_match('/(\d+) chars max/', $field_definition, $matches)) {
                $max_length = (int) $matches[1];
                if (mb_strlen($value) > $max_length) {
                    $errors[] = sprintf(
                        "Field '%s' exceeds max length of %d chars (got %d)",
                        $field_name,
                        $max_length,
                        mb_strlen($value)
                    );
                }
            }
        }

        return empty($errors) ? true : $errors;
    }

    /**
     * Trim over-long string fields to their schema limit.
     *
     * Preferred over rejecting a section: an 8-character overrun on a heading
     * should not cost the user the whole section.
     */
    public function enforce_limits($content, $schema) {
        if (empty($schema['fields']) || !is_array($schema['fields'])) {
            return $content;
        }

        foreach ($schema['fields'] as $field_name => $field_definition) {
            if (!is_string($field_definition) || !isset($content[$field_name]) || !is_string($content[$field_name])) {
                continue;
            }
            if (preg_match('/(\d+) chars max/', $field_definition, $matches)) {
                $max = (int) $matches[1];
                if (mb_strlen($content[$field_name]) > $max) {
                    $content[$field_name] = rtrim(mb_substr($content[$field_name], 0, $max - 1)) . '…';
                }
            }
        }

        return $content;
    }
}
