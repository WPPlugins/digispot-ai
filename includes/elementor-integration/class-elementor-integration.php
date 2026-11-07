<?php
/**
 * Elementor Integration - Main Coordinator
 *
 * AI-powered page generation using Elementor widgets
 * Similar to Kadence Blocks but with AI content generation
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/elementor-integration
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-page-fetcher.php';

class Digispot_Elementor_Integration {

    /**
     * Check if Elementor is active and compatible
     */
    public static function is_elementor_active() {
        return did_action('elementor/loaded');
    }

    /**
     * Check minimum Elementor version
     */
    public static function check_elementor_version() {
        if (!self::is_elementor_active()) {
            return false;
        }

        $required_version = '3.0.0';
        return version_compare(ELEMENTOR_VERSION, $required_version, '>=');
    }

    /**
     * Initialize the integration
     */
    public function __construct() {
        // Only initialize if Elementor is active
        if (!self::is_elementor_active()) {
            add_action('admin_notices', array($this, 'elementor_missing_notice'));
            return;
        }

        if (!self::check_elementor_version()) {
            add_action('admin_notices', array($this, 'elementor_version_notice'));
            return;
        }

        // Load dependencies
        $this->load_dependencies();

        // Register REST API endpoints
        add_action('rest_api_init', array($this, 'register_rest_routes'));

        // Admin menu integration
        add_action('admin_menu', array($this, 'add_admin_menu'), 100);

        // Load AI-chosen Google Fonts on generated pages.
        add_action('wp_enqueue_scripts', array($this, 'enqueue_generated_page_fonts'), 30);
    }

    /**
     * Load required dependencies
     */
    private function load_dependencies() {
        // Shared plugin services the generator depends on.
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-logger.php';

        // Core integration classes
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/elementor-integration/class-generation-exception.php';
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/elementor-integration/class-ai-invoker.php';
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/elementor-integration/class-widget-library.php';
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/elementor-integration/class-ai-page-generator.php';
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/elementor-integration/class-elementor-api.php';
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/elementor-integration/class-page-analyzer.php';
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/elementor-integration/class-content-mapper.php';
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/elementor-integration/class-template-patterns.php';
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/elementor-integration/class-site-context-provider.php';

        // UI Components (Top Bar, Inline Controls, Page Generator Modal). The
        // separate "DigiSpot AI" panel tab (class-elementor-panel.php) was
        // retired in 1.0.1 — its real actions (rephrase, rewrite
        // heading, expand, alt text) already live in inline-controls.js;
        // the SEO score + fixes now live in the in-builder dock
        // (includes/builders/class-builder-panel.php) instead of a separate tab.
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/elementor-integration/ui-components/class-elementor-top-bar.php';
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/elementor-integration/ui-components/class-elementor-inline-controls.php';
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/elementor-integration/ui-components/class-elementor-page-generator-modal.php';
    }

    /**
     * Register REST API endpoints
     */
    public function register_rest_routes() {
        // Generate page endpoint
        register_rest_route('digispot-ai/v1', '/elementor/generate', array(
            'methods'             => 'POST',
            'callback'            => array($this, 'rest_generate_page'),
            'permission_callback' => array($this, 'check_generate_permission'),
            'args'                => array(
                'description' => array(
                    'required'          => true,
                    'type'              => 'string',
                    'sanitize_callback' => 'sanitize_textarea_field',
                ),
                'page_type' => array(
                    'required'          => false,
                    'type'              => 'string',
                    'default'           => 'homepage',
                    'enum'              => array('homepage', 'service_page', 'about_page', 'contact_page'),
                ),
                'business_info' => array(
                    'required' => false,
                    'type'     => 'object',
                ),
                'context_mode' => array(
                    'required' => false,
                    'type'     => 'string',
                    'default'  => 'site',
                    'enum'     => array('site', 'fresh'),
                ),
                'options' => array(
                    'required' => false,
                    'type'     => 'object',
                ),
            ),
        ));

        // Get widget library endpoint
        register_rest_route('digispot-ai/v1', '/elementor/widgets', array(
            'methods'             => 'GET',
            'callback'            => array($this, 'rest_get_widgets'),
            'permission_callback' => array($this, 'check_read_permission'),
        ));

        // Get patterns endpoint
        register_rest_route('digispot-ai/v1', '/elementor/patterns', array(
            'methods'             => 'GET',
            'callback'            => array($this, 'rest_get_patterns'),
            'permission_callback' => array($this, 'check_generate_permission'),
        ));

        // Get specific pattern
        register_rest_route('digispot-ai/v1', '/elementor/patterns/(?P<pattern_id>[a-z0-9_]+)', array(
            'methods'             => 'GET',
            'callback'            => array($this, 'rest_get_pattern'),
            'permission_callback' => array($this, 'check_generate_permission'),
        ));
    }

    /**
     * Permission check for reading templates/widgets
     */
    public function check_read_permission() {
        return current_user_can('edit_pages');
    }

    /**
     * Permission check for generation
     */
    public function check_generate_permission() {
        // Creates pages and spends AI actions: needs page editing plus access to the SEO tools.
        return current_user_can('edit_pages') && current_user_can(Digispot_Role_Manager::AREA_WORKSPACE);
    }

    /**
     * REST: Generate page
     */
    public function rest_generate_page($request) {
        $description   = $request->get_param('description');
        $page_type     = $request->get_param('page_type');
        $business_info = $request->get_param('business_info');
        $context_mode  = $request->get_param('context_mode') ?: 'site';
        $options       = $request->get_param('options');

        try {
            $start_time = microtime(true);

            // Initialize generator
            $generator = new Digispot_AI_Page_Generator();

            // Generate page
            $result = $generator->generate_page($description, array(
                'page_type'     => $page_type,
                'business_info' => $business_info,
                'context_mode'  => $context_mode,
                'options'       => $options,
            ));

            // Create actual Elementor page
            $elementor_api = new Digispot_Elementor_API();
            $page_result = $elementor_api->create_elementor_page($result);

            if (is_wp_error($page_result)) {
                return new WP_Error(
                    'page_creation_failed',
                    $page_result->get_error_message(),
                    array('status' => 500)
                );
            }

            $page_id = $page_result['page_id'];

            // Run real SEO Analyzer on the new page. Null until it does —
            // the UI renders an em dash rather than a fabricated score.
            $real_score = $result['seo_meta']['estimated_score'] ?? null;
            if (file_exists(DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-analyzer.php')) {
                require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-analyzer.php';
                Digispot_Page_Fetcher::cache_forget((int) $page_id);
                try {
                    $analyzer = new Digispot_SEO_Analyzer();
                    $audit = $analyzer->analyze_post($page_id);
                    if (!empty($audit['overall_score'])) {
                        $real_score = (int) $audit['overall_score'];
                    }
                } catch (Exception $e) {
                    Digispot_Logger::error('PageGen: SEO analysis of generated page failed', array(
                        'page_id' => $page_id,
                        'error'   => $e->getMessage(),
                    ));
                }
            }

            $time_taken = round(microtime(true) - $start_time, 2);

            $canonical_url = get_post_meta($page_id, '_digispot_canonical_url', true) ?: get_permalink($page_id);
            $meta_title    = get_post_meta($page_id, '_digispot_meta_title', true);
            $meta_desc     = get_post_meta($page_id, '_digispot_meta_description', true);
            $focus_kw      = get_post_meta($page_id, '_digispot_focus_keyword', true);
            $schema_type   = $result['seo_meta']['schema_type'] ?? 'WebPage';

            return rest_ensure_response(array(
                'success'            => true,
                'page_id'            => $page_id,
                'edit_url'           => $page_result['edit_url'],
                'preview_url'        => $page_result['view_url'],
                'sections_generated' => $result['sections_count'],
                'estimated_words'    => $result['estimated_words'],
                'seo_score'          => $real_score,
                'time_taken'         => $time_taken . 's',
                // Sections that were skipped, each with a next step. Empty on
                // a clean run, so existing clients that ignore it are unaffected.
                'warnings'           => $result['warnings'] ?? array(),
                'seo'                => array(
                    'canonical_url'    => $canonical_url,
                    'meta_title'       => $meta_title,
                    'meta_description' => $meta_desc,
                    'focus_keyword'    => $focus_kw,
                    'schema_type'      => $schema_type,
                    'robots'           => 'index, follow',
                ),
            ));

        } catch (Digispot_Generation_Exception $e) {
            Digispot_Logger::error('PageGen: generation failed', $e->to_log_context());

            // 400, not 500: some hosts (Hostinger) replace 5xx bodies with an
            // HTML error page, which destroys the JSON the UI parses.
            return new WP_Error(
                'generation_failed',
                $e->get_user_message(),
                array(
                    'status'    => 400,
                    'stage'     => $e->get_stage(),
                    'code'      => $e->get_failure_code(),
                    'retryable' => $e->is_retryable(),
                )
            );
        } catch (Exception $e) {
            Digispot_Logger::error('PageGen: unexpected generation failure', array(
                'error' => $e->getMessage(),
            ));

            return new WP_Error(
                'generation_failed',
                $e->getMessage(),
                array('status' => 400)
            );
        }
    }

    /**
     * REST: Get widget library
     */
    public function rest_get_widgets() {
        $library = new Digispot_Widget_Library();
        $widgets = $library->get_all_widgets();

        return rest_ensure_response(array(
            'widgets' => $widgets,
            'total'   => count($widgets),
        ));
    }

    /**
     * REST: Get all patterns
     */
    public function rest_get_patterns() {
        $patterns = new Digispot_Template_Patterns();
        $catalog = $patterns->get_patterns_catalog();

        return rest_ensure_response($catalog);
    }

    /**
     * REST: Get specific pattern
     */
    public function rest_get_pattern($request) {
        $pattern_id = $request->get_param('pattern_id');
        $patterns = new Digispot_Template_Patterns();
        $pattern = $patterns->get_pattern($pattern_id);

        if (!$pattern) {
            return new WP_Error(
                'pattern_not_found',
                sprintf( /* translators: %s: pattern id */ __( 'Pattern not found: %s', 'digispot-ai' ), $pattern_id ),
                array('status' => 404)
            );
        }

        return rest_ensure_response($pattern);
    }

    /**
     * Add admin menu item
     */
    public function add_admin_menu() {
        // Page Generator now lives as a tab under the "AI SEO" section
        // (/ai-seo/page-generator). digispot-ai-page-generator is already
        // registered hidden by the main plugin's own legacy-slug list
        // (class-digispot-ai.php), so a direct ?page= deep-link still boots
        // the SPA without this class registering (and re-hiding) it again.
    }

    /**
     * Render admin page (React will mount here)
     */
    public function render_admin_page() {
        echo '<div id="digispot-ai-app"></div>';
    }

    /**
     * Enqueue Google Fonts stored on AI-generated Elementor pages.
     */
    public function enqueue_generated_page_fonts() {
        if (!is_singular()) {
            return;
        }
        $post_id = get_queried_object_id();
        if (!$post_id) {
            return;
        }
        $href = get_post_meta($post_id, '_digispot_ai_google_fonts', true);
        if (empty($href) || !is_string($href)) {
            return;
        }
        if (0 !== strpos($href, 'https://fonts.googleapis.com/')) {
            return;
        }
        // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Google Fonts CSS2 URL; a ver query arg is not meaningful.
        wp_enqueue_style('digispot-ai-generated-fonts', $href, array(), null);
    }

    /**
     * Admin notice: Elementor not installed
     */
    /**
     * Only nag on Digispot's own screens (guideline 11: no admin-wide notices).
     */
    private function on_digispot_screen() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        return $screen && false !== strpos((string) $screen->id, 'digispot');
    }

    public function elementor_missing_notice() {
        if (!$this->on_digispot_screen()) {
            return;
        }
        ?>
        <div class="notice notice-error is-dismissible">
            <p>
                <strong>DigiSpot AI Page Generator</strong> requires Elementor to be installed and activated.
                <a href="<?php echo esc_url( admin_url('plugin-install.php?s=elementor&tab=search&type=term') ); ?>">
                    Install Elementor
                </a>
            </p>
        </div>
        <?php
    }

    /**
     * Admin notice: Elementor version too old
     */
    public function elementor_version_notice() {
        if (!$this->on_digispot_screen()) {
            return;
        }
        ?>
        <div class="notice notice-warning is-dismissible">
            <p>
                <strong>DigiSpot AI Page Generator</strong> requires Elementor version 3.0.0 or higher.
                Please update Elementor to use the AI Page Generator.
            </p>
        </div>
        <?php
    }
}

// Initialize if Elementor is present
if (did_action('elementor/loaded')) {
    new Digispot_Elementor_Integration();
}
