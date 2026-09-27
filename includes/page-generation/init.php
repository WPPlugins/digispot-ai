<?php
/**
 * Page generation module — builder-agnostic bootstrap.
 *
 * Loads unconditionally. The research/outline/content pipeline is generic
 * WordPress work with no page-builder dependency; only *rendering* varies, and
 * that is handled by renderer strategies. Previously the whole module sat
 * behind did_action('elementor/loaded'), so a site without Elementor lost
 * keyword extraction and business-profile resolution too.
 *
 * Routes registered here:
 *   GET  /page-generation/capabilities  — pre-flight: what can this site render?
 *
 * The legacy POST /elementor/generate contract stays exactly where it was, in
 * class-elementor-integration.php, and is untouched.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/page-generation
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-logger.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai/class-ai-manager.php';

// Shared with the Elementor integration. Guarded because that module may have
// loaded them already on an Elementor site.
foreach (
    array(
        'includes/elementor-integration/class-generation-exception.php',
        'includes/elementor-integration/class-ai-invoker.php',
        'includes/elementor-integration/class-widget-library.php',
        'includes/elementor-integration/class-content-mapper.php',
        'includes/elementor-integration/class-page-analyzer.php',
    ) as $digispot_gen_file
) {
    require_once DIGISPOT_AI_PLUGIN_DIR . $digispot_gen_file;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/page-generation/class-section-roles.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/page-generation/renderers/interface-page-renderer.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/page-generation/renderers/class-blocks-renderer.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/page-generation/renderers/class-elementor-renderer.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/page-generation/renderers/class-renderer-registry.php';

add_action(
    'rest_api_init',
    function () {
        register_rest_route(
            'digispot-ai/v1',
            '/page-generation/capabilities',
            array(
                'methods'             => 'GET',
                'permission_callback' => function () {
                    return current_user_can('edit_pages');
                },
                'callback'            => function () {
                    return rest_ensure_response(Digispot_Renderer_Registry::capabilities());
                },
            )
        );
    }
);
