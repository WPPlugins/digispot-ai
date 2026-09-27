<?php
/**
 * Renderer registry — detects the site's editing technology and selects a
 * rendering strategy.
 *
 * Ships with two strategies: Gutenberg core blocks (the baseline, available on
 * every WordPress site) and Elementor (preferred when active). Others register
 * on the `digispot_page_renderers` filter without touching core:
 *
 *     add_filter('digispot_page_renderers', function ($renderers) {
 *         $renderers[] = new My_Bricks_Renderer();
 *         return $renderers;
 *     });
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/page-generation
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Renderer_Registry {

    /** @var Digispot_Page_Renderer[]|null */
    private static $renderers = null;

    /**
     * Page builders we detect for reporting purposes. We do not render for
     * these; knowing one is active tells the user why we chose the baseline.
     */
    const KNOWN_BUILDERS = array(
        'beaver-builder-lite-version/fl-builder.php' => 'Beaver Builder',
        'bb-plugin/fl-builder.php'                   => 'Beaver Builder',
        'divi-builder/divi-builder.php'              => 'Divi Builder',
        'brizy/brizy.php'                            => 'Brizy',
        'oxygen/functions.php'                       => 'Oxygen',
        'bricks/index.php'                           => 'Bricks',
        'siteorigin-panels/siteorigin-panels.php'    => 'SiteOrigin',
        'wpbakery/js_composer.php'                   => 'WPBakery',
    );

    /**
     * All registered renderers, built once per request.
     *
     * @return Digispot_Page_Renderer[]
     */
    public static function all() {
        if (null !== self::$renderers) {
            return self::$renderers;
        }

        $renderers = array(
            new Digispot_Blocks_Renderer(),
            new Digispot_Elementor_Renderer(),
        );

        /**
         * Register additional page renderers.
         *
         * @param Digispot_Page_Renderer[] $renderers
         */
        $filtered = apply_filters('digispot_page_renderers', $renderers);

        // Ignore anything that does not honour the contract, so a bad
        // third-party entry cannot break generation.
        self::$renderers = array_values(array_filter(
            is_array($filtered) ? $filtered : $renderers,
            function ($r) {
                return $r instanceof Digispot_Page_Renderer;
            }
        ));

        return self::$renderers;
    }

    /** Reset the cache. Tests only. */
    public static function flush() {
        self::$renderers = null;
    }

    /**
     * Select a rendering strategy.
     *
     * An explicit, available request wins. Otherwise the highest-priority
     * available renderer wins, which means a real builder is preferred and
     * blocks is the floor.
     *
     * @param string $preferred Renderer id, or '' for automatic.
     * @return Digispot_Page_Renderer
     * @throws Digispot_Generation_Exception When nothing can render.
     */
    public static function select($preferred = '') {
        $available = array_filter(self::all(), function ($r) {
            return $r->is_available();
        });

        if (empty($available)) {
            // Should be unreachable: the blocks renderer is available on any
            // WordPress with the block editor.
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is escaped in Digispot_Generation_Exception::__construct().
            throw new Digispot_Generation_Exception(
                Digispot_Generation_Exception::STAGE_ASSEMBLE,
                Digispot_Generation_Exception::CODE_NO_TEMPLATE,
                'No page renderer is available on this site. Enable the WordPress block editor or activate a supported page builder, then try again.',
                'no renderer reported is_available()',
                false
            );
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        if ($preferred) {
            foreach ($available as $renderer) {
                if ($renderer->id() === $preferred) {
                    return $renderer;
                }
            }

            Digispot_Logger::warning('PageGen: requested renderer unavailable, falling back', array(
                'requested' => $preferred,
                // id() is a method, not a property — wp_list_pluck would warn.
                'available' => array_map(function ($r) {
                    return $r->id();
                }, $available),
            ));
        }

        usort($available, function ($a, $b) {
            return $b->priority() <=> $a->priority();
        });

        return $available[0];
    }

    /** Get one renderer by id regardless of availability, or null. */
    public static function get($id) {
        foreach (self::all() as $renderer) {
            if ($renderer->id() === $id) {
                return $renderer;
            }
        }
        return null;
    }

    /**
     * Pre-flight report: what this site can generate into, before any AI call.
     */
    public static function capabilities() {
        $renderers = array();
        foreach (self::all() as $renderer) {
            $renderers[] = $renderer->capabilities();
        }

        $selected = '';
        try {
            $selected = self::select()->id();
        } catch (Digispot_Generation_Exception $e) {
            $selected = '';
        }

        return array(
            'selected'        => $selected,
            'renderers'       => $renderers,
            'roles'           => Digispot_Section_Roles::all_definitions(),
            'other_builders'  => self::detected_builders(),
            'ai_configured'   => Digispot_AI_Manager::instance()->is_configured(),
        );
    }

    /**
     * Page builders present but not rendered for. Reported so the UI can say
     * "Bricks detected — generating standard blocks you can import".
     */
    public static function detected_builders() {
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $found = array();
        foreach (self::KNOWN_BUILDERS as $file => $label) {
            if (is_plugin_active($file) && !in_array($label, $found, true)) {
                $found[] = $label;
            }
        }

        return $found;
    }
}
