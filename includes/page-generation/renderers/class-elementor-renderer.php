<?php
/**
 * Elementor renderer strategy.
 *
 * Wraps the existing widget-template pipeline (Digispot_Widget_Library +
 * Digispot_Content_Mapper) behind the renderer interface, and maps neutral
 * section roles onto concrete widget ids.
 *
 * Available only when Elementor is active and a supported version, so a site
 * without it falls through to the blocks renderer rather than failing.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/page-generation
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Elementor_Renderer implements Digispot_Page_Renderer {

    const MIN_VERSION = '3.0.0';

    /**
     * Preferred widget per role, best first. The first entry that has a
     * template, a schema and a registered Elementor widget type wins, so a
     * site with a widget disabled degrades to the next choice instead of
     * rendering nothing.
     */
    const ROLE_WIDGETS = array(
        Digispot_Section_Roles::HERO      => array('hero_split_screen', 'hero_image_text'),
        Digispot_Section_Roles::NARRATIVE => array('text_image_split'),
        Digispot_Section_Roles::FEATURES  => array('features_grid', 'icon_boxes'),
        Digispot_Section_Roles::SERVICES  => array('services_cards', 'features_grid'),
        Digispot_Section_Roles::PROOF     => array('testimonials_grid', 'testimonials_carousel'),
        Digispot_Section_Roles::FAQ       => array('faq_accordion'),
        Digispot_Section_Roles::TEAM      => array('team_members'),
        Digispot_Section_Roles::PRICING   => array('pricing_table'),
        Digispot_Section_Roles::CTA       => array('cta_banner', 'cta_box'),
        Digispot_Section_Roles::CONTACT   => array('contact_form'),
        Digispot_Section_Roles::LOCATION  => array('google_maps'),
        Digispot_Section_Roles::MEDIA     => array('text_image_split'),
    );

    private $library;
    private $mapper;

    public function __construct($library = null, $mapper = null) {
        $this->library = $library instanceof Digispot_Widget_Library ? $library : new Digispot_Widget_Library();
        $this->mapper  = $mapper instanceof Digispot_Content_Mapper ? $mapper : new Digispot_Content_Mapper();
    }

    public function id() {
        return 'elementor';
    }

    public function label() {
        return 'Elementor';
    }

    public function is_available() {
        return did_action('elementor/loaded')
            && defined('ELEMENTOR_VERSION')
            && version_compare(ELEMENTOR_VERSION, self::MIN_VERSION, '>=');
    }

    /** Preferred over blocks when Elementor is actually present. */
    public function priority() {
        return 100;
    }

    public function supports_role($role) {
        return '' !== $this->widget_for_role($role);
    }

    /**
     * Best widget for a role on this site, or '' when none can render.
     *
     * Checks the JSON template, the content schema, and — this is the
     * pre-flight the module previously lacked — that Elementor actually has
     * every widget type the template uses.
     */
    public function widget_for_role($role) {
        // Templates live on disk whether or not Elementor is installed, so the
        // availability check must come first — otherwise this renderer claims
        // roles it cannot possibly render on an Elementor-less site.
        if (!$this->is_available()) {
            return '';
        }

        foreach (self::ROLE_WIDGETS[$role] ?? array() as $widget_id) {
            if (!$this->library->has_template($widget_id)) {
                continue;
            }
            if (!$this->library->get_widget_schema($widget_id)) {
                continue;
            }
            if (!$this->template_widgets_registered($widget_id)) {
                continue;
            }
            return $widget_id;
        }

        return '';
    }

    /**
     * Every Elementor widget type a template references must be registered on
     * this site. Elementor Experiments and Pro-only widgets can remove them.
     */
    private function template_widgets_registered($widget_id) {
        static $registered = null;

        if (null === $registered) {
            $registered = array();
            if (class_exists('\Elementor\Plugin')
                && isset(\Elementor\Plugin::$instance->widgets_manager)) {
                $types = \Elementor\Plugin::$instance->widgets_manager->get_widget_types();
                $registered = is_array($types) ? $types : array();
            }
        }

        // Elementor not booted enough to ask: assume fine rather than block.
        if (empty($registered)) {
            return true;
        }

        foreach ($this->template_widget_types($widget_id) as $type) {
            if (!isset($registered[$type])) {
                return false;
            }
        }

        return true;
    }

    /** Elementor widget types used by a template, cached per request. */
    private function template_widget_types($widget_id) {
        static $cache = array();

        if (isset($cache[$widget_id])) {
            return $cache[$widget_id];
        }

        $template = $this->library->get_widget_template($widget_id);
        $types    = array();

        if (!is_wp_error($template)) {
            $walk = function ($node) use (&$walk, &$types) {
                if (!is_array($node)) {
                    return;
                }
                if (isset($node['elType']) && 'widget' === $node['elType'] && !empty($node['widgetType'])) {
                    $types[$node['widgetType']] = true;
                }
                foreach ($node as $child) {
                    if (is_array($child)) {
                        $walk($child);
                    }
                }
            };
            $walk($template);
        }

        $cache[$widget_id] = array_keys($types);

        return $cache[$widget_id];
    }

    public function render_section($role, $content, $context = array()) {
        if (!$this->is_available()) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is escaped in Digispot_Generation_Exception::__construct().
            throw new Digispot_Generation_Exception(
                Digispot_Generation_Exception::STAGE_ASSEMBLE,
                Digispot_Generation_Exception::CODE_NO_TEMPLATE,
                'Elementor is not active on this site, so the page was built with WordPress blocks instead.',
                'Elementor renderer invoked while unavailable',
                false
            );
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $widget_id = $this->widget_for_role($role);

        if ('' === $widget_id) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is escaped in Digispot_Generation_Exception::__construct().
            throw Digispot_Generation_Exception::no_template($role);
        }

        $template = $this->library->get_widget_template($widget_id);
        if (is_wp_error($template)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is escaped in Digispot_Generation_Exception::__construct().
            throw Digispot_Generation_Exception::no_template($widget_id);
        }

        // Plugin-owned values the model must never invent.
        if (!empty($context['address'])) {
            $content['address'] = $context['address'];
        }
        if (!empty($context['form_shortcode'])) {
            $content['form_shortcode'] = $context['form_shortcode'];
        }

        return $this->mapper->populate_template($template, $content);
    }

    public function assemble($sections) {
        $data = array();

        foreach ($sections as $section) {
            if (!is_array($section) || empty($section)) {
                continue;
            }
            if (empty($section['id'])) {
                $section['id'] = $this->element_id('section_');
            }
            $this->assign_ids($section);
            $data[] = $section;
        }

        return $data;
    }

    public function persist($post_id, $document, $options = array()) {
        if (!is_array($document) || empty($document)) {
            return new WP_Error('invalid_structure', 'Invalid Elementor data structure');
        }

        foreach ($document as $section) {
            if (!isset($section['elType']) || 'section' !== $section['elType']) {
                return new WP_Error('invalid_structure', 'Invalid Elementor data structure');
            }
        }

        update_post_meta($post_id, '_elementor_edit_mode', 'builder');
        update_post_meta($post_id, '_elementor_template_type', 'wp-page');
        update_post_meta($post_id, '_elementor_data', wp_slash(wp_json_encode($document)));
        update_post_meta($post_id, '_elementor_version', ELEMENTOR_VERSION);
        update_post_meta($post_id, '_elementor_page_settings', array());
        update_post_meta($post_id, '_elementor_css', '');

        $allowed  = array('elementor_header_footer', 'elementor_canvas', 'elementor_theme', 'default');
        $template = !empty($options['page_template']) ? $options['page_template'] : 'elementor_header_footer';
        if (!in_array($template, $allowed, true)) {
            $template = 'elementor_header_footer';
        }
        update_post_meta($post_id, '_wp_page_template', $template);

        if (class_exists('\Elementor\Plugin')) {
            \Elementor\Plugin::$instance->files_manager->clear_cache();
        }

        return true;
    }

    public function capabilities() {
        $roles = array();
        $notes = array();

        if ($this->is_available()) {
            foreach (Digispot_Section_Roles::all() as $role) {
                $widget        = $this->widget_for_role($role);
                $roles[$role]  = '' !== $widget;
                if ('' === $widget && !empty(self::ROLE_WIDGETS[$role])) {
                    $notes[] = sprintf(
                        'No usable widget for "%s" (tried: %s)',
                        $role,
                        implode(', ', self::ROLE_WIDGETS[$role])
                    );
                }
            }
        } else {
            foreach (Digispot_Section_Roles::all() as $role) {
                $roles[$role] = false;
            }
            $notes[] = defined('ELEMENTOR_VERSION')
                ? 'Elementor ' . ELEMENTOR_VERSION . ' is below the required ' . self::MIN_VERSION
                : 'Elementor is not active';
        }

        return array(
            'id'        => $this->id(),
            'label'     => $this->label(),
            'available' => $this->is_available(),
            'priority'  => $this->priority(),
            'version'   => defined('ELEMENTOR_VERSION') ? ELEMENTOR_VERSION : '',
            'roles'     => $roles,
            'notes'     => $notes,
        );
    }

    // ---- Element ids -------------------------------------------------------

    private function assign_ids(&$el) {
        if (!is_array($el)) {
            return;
        }
        if (isset($el['elType']) && empty($el['id'])) {
            $prefix = 'section' === $el['elType'] ? 'section_' : ('column' === $el['elType'] ? 'column_' : '');
            $el['id'] = $this->element_id($prefix);
        }
        if (isset($el['elements']) && is_array($el['elements'])) {
            foreach ($el['elements'] as &$child) {
                $this->assign_ids($child);
            }
        }
    }

    private function element_id($prefix = '') {
        return $prefix . substr(md5(uniqid((string) wp_rand(), true)), 0, 7);
    }
}
