<?php
/**
 * AI REST API Endpoints
 *
 * Unified AI endpoint that works with prompt templates.
 * Supports single and bulk AI operations.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/api
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai/class-ai-manager.php';

class Digispot_AI_Endpoints
{

    public function __construct()
    {
        // Dependencies are resolved dynamically via Digispot_AI_Manager
    }

    /**
     * Register REST API routes
     */
    public function register_routes()
    {
        register_rest_route('digispot-ai/v1', '/ai/status', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_status'),
            'permission_callback' => array($this, 'check_permission'),
        ));

        register_rest_route('digispot-ai/v1', '/ai/execute', array(
            'methods' => 'POST',
            'callback' => array($this, 'execute_action'),
            'permission_callback' => array($this, 'check_permission'),
        ));

        register_rest_route('digispot-ai/v1', '/ai/execute-bulk', array(
            'methods' => 'POST',
            'callback' => array($this, 'execute_bulk_action'),
            'permission_callback' => array($this, 'check_permission'),
        ));
    }

    /**
     * Check permissions — editors can run whitelisted AI SEO actions;
     * freeform prompts without a known template require manage_options.
     */
    public function check_permission()
    {
        return current_user_can('edit_posts');
    }

    /**
     * Known frontend prompt template IDs (permission gate).
     *
     * @return string[]
     */
    private function allowed_template_ids()
    {
        return Digispot_Prompt_Registry::allowed_template_ids();
    }

    /**
     * Freeform system/user prompts can abuse site API keys. Non-admins must
     * use a registered Digispot_AI_Actions type, Prompt Registry action, or
     * a whitelisted template_id.
     *
     * @param string|null $template_id
     * @param string|null $action_type
     * @param string      $system_prompt
     * @param string      $user_prompt
     * @return true|WP_Error
     */
    private function assert_prompt_allowed($template_id, $action_type, $system_prompt, $user_prompt)
    {
        if (current_user_can('manage_options')) {
            return true;
        }

        $resolved = Digispot_Prompt_Registry::resolve_action_id($template_id, $action_type);
        $has_registered_action = Digispot_Prompt_Registry::has($resolved)
            || (
                !empty($action_type)
                && class_exists('Digispot_AI_Actions')
                && Digispot_AI_Actions::get($action_type)
            );

        $has_allowed_template = !empty($template_id)
            && in_array($template_id, $this->allowed_template_ids(), true);

        if ($has_registered_action || $has_allowed_template) {
            return true;
        }

        if (!empty($system_prompt) || !empty($user_prompt)) {
            return new WP_Error(
                'digispot_ai_forbidden_freeform',
                'Freeform AI prompts require administrator capability.',
                array('status' => 403)
            );
        }

        return new WP_Error(
            'digispot_ai_missing_action',
            'A registered action or whitelisted template_id is required.',
            array('status' => 400)
        );
    }

    /**
     * Get AI configuration status
     */
    public function get_status(WP_REST_Request $request)
    {
        $manager = Digispot_AI_Manager::instance();

        return rest_ensure_response(array(
            'success' => true,
            'configured' => $manager->is_configured(),
            'server_url' => '', // Deprecated in BYOK architecture
        ));
    }

    /**
     * Execute single AI action
     *
     * Preferred: template_id / action_id + variables + generation_mode + post_id.
     * Legacy: system_prompt + user_prompt still accepted for one release.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function execute_action(WP_REST_Request $request)
    {
        $start_time = microtime(true);

        $template_id   = $request->get_param('template_id');
        $system_prompt = $request->get_param('system_prompt');
        $user_prompt   = $request->get_param('user_prompt');
        $response_format = $request->get_param('response_format') ?? 'text';
        $options       = $request->get_param('options') ?? array();
        if (!is_array($options)) {
            $options = array();
        }

        $action_type = $request->get_param('action')
            ?: $request->get_param('action_type')
            ?: $request->get_param('action_id');

        $variables = $request->get_param('variables');
        if (!is_array($variables)) {
            $variables = array();
        }
        // Merge options variables (bulk / older clients).
        if (!empty($options['variables']) && is_array($options['variables'])) {
            $variables = array_merge($options['variables'], $variables);
        }

        $allowed = $this->assert_prompt_allowed($template_id, $action_type, $system_prompt, $user_prompt);
        if (is_wp_error($allowed)) {
            return rest_ensure_response(array(
                'success' => false,
                'error' => $allowed->get_error_message(),
            ));
        }

        $post_id = $request->get_param('post_id') ?? ($options['post_id'] ?? null);
        $mode_param = $request->get_param('generation_mode')
            ?: ($options['generation_mode'] ?? null);

        $action_id = Digispot_Prompt_Registry::resolve_action_id($template_id, $action_type);
        $force_registry = (bool) $request->get_param('use_registry');
        $force_legacy   = $request->has_param('use_registry') && !$force_registry;

        $use_builder = !$force_legacy
            && Digispot_Prompt_Registry::has($action_id)
            && (
                $force_registry
                || !empty($variables)
                || empty($system_prompt)
                || empty($user_prompt)
            );

        // Prefer registry builder for known actions unless client explicitly sent
        // freeform prompts without variables (legacy Elementor escape hatch).
        if ($use_builder && Digispot_Prompt_Registry::has($action_id) && 'custom' === $action_id
            && empty($variables) && !empty($system_prompt) && !empty($user_prompt)) {
            $use_builder = false;
        }

        $built = null;
        if ($use_builder && Digispot_Prompt_Registry::has($action_id)) {
            $mode = $mode_param
                ? Digispot_Prompt_Registry::normalize_mode($mode_param)
                : Digispot_Prompt_Registry::infer_mode($variables);

            $builder = new Digispot_Prompt_Builder();
            $built   = $builder->build($action_id, $mode, $variables, $post_id);
            if (is_wp_error($built)) {
                return rest_ensure_response(array(
                    'success' => false,
                    'error' => $built->get_error_message(),
                ));
            }

            if (!empty($built['skip_llm'])) {
                return rest_ensure_response(array(
                    'success' => true,
                    'data' => $built['skip_value'] ?? '',
                    'cached' => false,
                    'skipped_llm' => true,
                    'mode' => $mode,
                    'duration' => round((microtime(true) - $start_time) * 1000, 2),
                ));
            }

            $system_prompt   = $built['system'];
            $user_prompt     = $built['user'];
            $response_format = $built['response_format'] ?: $response_format;
            if (empty($options['max_tokens']) && !empty($built['max_tokens'])) {
                $options['max_tokens'] = $built['max_tokens'];
            }
            if (!isset($options['temperature']) && isset($built['temperature'])) {
                $options['temperature'] = $built['temperature'];
            }
        } elseif ((empty($system_prompt) || empty($user_prompt)) && !empty($action_type)) {
            if (class_exists('Digispot_AI_Actions')) {
                $action_def = Digispot_AI_Actions::get($action_type);
                if ($action_def) {
                    $context = $request->get_param('context') ?: $variables;
                    $system_prompt = $action_def['system'];
                    $user_prompt = call_user_func($action_def['build'], is_array($context) ? $context : array());
                }
            }
        }

        if (empty($system_prompt) || empty($user_prompt)) {
            return rest_ensure_response(array(
                'success' => false,
                'error' => 'Missing required prompts',
            ));
        }

        if (!empty($options['cache_key'])) {
            $cached = $this->get_cached_response($options['cache_key']);
            if ($cached !== false) {
                return rest_ensure_response(array(
                    'success' => true,
                    'data' => $cached,
                    'cached' => true,
                    'duration' => 0,
                ));
            }
        }

        $manager = Digispot_AI_Manager::instance();
        $route = $manager->resolve_route();

        if (is_wp_error($route)) {
            return rest_ensure_response(array(
                'success' => false,
                'error' => $route->get_error_message(),
            ));
        }

        // Legacy freeform path still gets site context prepended.
        if (!$use_builder || null === $built) {
            $user_prompt = $this->enrich_prompt_with_context($user_prompt, $post_id, array_merge($options, $variables));
        }

        $provider_action_type = $built['action_type']
            ?? $this->resolve_provider_action_type($template_id, $action_type);

        $ai_request = array(
            'system' => $system_prompt,
            'user' => $user_prompt,
            'action_type' => $provider_action_type,
        );

        if (!empty($options['max_tokens'])) {
            $ai_request['max_tokens'] = (int) $options['max_tokens'];
        }
        if (isset($options['temperature'])) {
            $ai_request['temperature'] = (float) $options['temperature'];
        }

        if ($response_format === 'json' && isset($route['config'])) {
            $route['config']['response_format'] = 'json';
        }

        try {
            $result = $route['provider']->make_request($route['config'], $ai_request);
        } catch (Throwable $t) {
            return rest_ensure_response(array(
                'success' => false,
                'error' => 'AI provider request failed: ' . $t->getMessage(),
            ));
        }

        if (is_wp_error($result)) {
            return rest_ensure_response(array(
                'success' => false,
                'error' => $result->get_error_message(),
            ));
        }

        $content = $result;
        if ($response_format === 'json') {
            $content = preg_replace('/^```json\s*|```\s*$/i', '', trim($content));
            $parsed = json_decode($content, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return rest_ensure_response(array(
                    'success' => false,
                    'error' => 'Invalid JSON response from AI',
                ));
            }
            $content = $parsed;
        } else {
            $content = is_string($content) ? $content : (string) $content;
            $content = preg_replace('/^\s*```(?:\w+)?\s*|\s*```\s*$/i', '', $content);
            $content = preg_replace('/^(?:meta\s*title|title|h1|description|keyword|alt)\s*:\s*/i', '', $content);
            $content = trim($content, " \t\n\r\0\x0B\"'`");
            $content = preg_replace('/\s+/u', ' ', $content);

            $max_chars = (int) ($built['max_chars'] ?? 0);
            if ($max_chars > 0 && class_exists('Digispot_AI_Actions')) {
                $content = Digispot_AI_Actions::cap($content, $max_chars);
            }
        }

        if (!empty($options['cache_key'])) {
            $this->cache_response($options['cache_key'], $content);
        }

        $duration = (microtime(true) - $start_time) * 1000;

        return rest_ensure_response(array(
            'success' => true,
            'data' => $content,
            'cached' => false,
            'duration' => round($duration, 2),
            'mode' => $built['mode'] ?? null,
        ));
    }

    /**
     * Execute bulk AI actions
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function execute_bulk_action(WP_REST_Request $request)
    {
        $start_time = microtime(true);

        // Get parameters
        $template_id = $request->get_param('template_id');
        $items = $request->get_param('items');
        $options = $request->get_param('options') ?? array();

        // Check if manager is configured
        $manager = Digispot_AI_Manager::instance();
        $route = $manager->resolve_route();

        if (is_wp_error($route)) {
            return rest_ensure_response(array(
                'success' => false,
                'error' => $route->get_error_message(),
            ));
        }

        // Validate
        if (empty($items) || !is_array($items)) {
            return rest_ensure_response(array(
                'success' => false,
                'error' => 'Items array is required',
            ));
        }

        $parallel = $options['parallel'] ?? true;
        $results = array();
        $successful = 0;
        $failed = 0;

        // Process items
        foreach ($items as $item) {
            $item_id = $item['id'] ?? null;
            $variables = $item['variables'] ?? array();

            if ($item_id === null) {
                $results[] = array(
                    'id' => 'unknown',
                    'success' => false,
                    'error' => 'Item ID is required',
                );
                $failed++;
                continue;
            }

            // Get prompts / variables from frontend
            $system_prompt = $item['system_prompt'] ?? '';
            $user_prompt = $item['user_prompt'] ?? '';
            $item_vars = $item['variables'] ?? array();
            $item_mode = $item['generation_mode'] ?? ($options['generation_mode'] ?? null);

            // Execute via single action (registry preferred when variables present)
            $fake_request = new WP_REST_Request('POST', '/digispot-ai/v1/ai/execute');
            $fake_request->set_param('template_id', $template_id);
            $fake_request->set_param('variables', is_array($item_vars) ? $item_vars : array());
            if ($item_mode) {
                $fake_request->set_param('generation_mode', $item_mode);
            }
            if (!empty($system_prompt) && !empty($user_prompt) && empty($item_vars)) {
                $fake_request->set_param('system_prompt', $system_prompt);
                $fake_request->set_param('user_prompt', $user_prompt);
            }
            $fake_request->set_param('post_id', $item_id);
            $fake_request->set_param('options', $options);

            if (empty($system_prompt) && empty($user_prompt) && empty($item_vars)) {
                $results[] = array(
                    'id' => $item_id,
                    'success' => false,
                    'error' => 'Missing prompts or variables',
                );
                $failed++;
                continue;
            }

            $response = $this->execute_action($fake_request);
            $response_data = $response->get_data();

            // Auto-retry once if transient rate limit encountered (brief pause; avoid long sync sleep).
            if (!$response_data['success'] && isset($response_data['error']) && (stripos($response_data['error'], 'quota') !== false || stripos($response_data['error'], 'rate') !== false || stripos($response_data['error'], '429') !== false)) {
                usleep(250000); // 250ms
                $response = $this->execute_action($fake_request);
                $response_data = $response->get_data();
            }

            if ($response_data['success']) {
                $results[] = array(
                    'id' => $item_id,
                    'success' => true,
                    'data' => $response_data['data'],
                );
                $successful++;
            } else {
                $results[] = array(
                    'id' => $item_id,
                    'success' => false,
                    'error' => $response_data['error'] ?? 'Unknown error',
                );
                $failed++;
            }

            // Throttling to respect provider RPM quotas (e.g. Gemini 15 RPM free tier)
            usleep(300000); // 0.3s delay between requests
        }

        $duration = (microtime(true) - $start_time) * 1000;

        return rest_ensure_response(array(
            'success' => true,
            'results' => $results,
            'summary' => array(
                'total' => count($items),
                'successful' => $successful,
                'failed' => $failed,
                'duration' => round($duration, 2),
            ),
        ));
    }

    /**
     * Enrich prompt with real WordPress site intelligence, branding, and post excerpts
     *
     * @param string $user_prompt Raw prompt
     * @param int|string|null $post_id Post ID if applicable
     * @param array $variables Variables map from frontend
     * @return string Enriched prompt
     */
    private function enrich_prompt_with_context($user_prompt, $post_id = null, $variables = array())
    {
        if (!is_array($variables)) {
            $variables = array();
        }
        $assembler = new Digispot_Site_Context_Assembler();
        $header = $assembler->format_header($assembler->build_lines($post_id, $variables));
        if ('' !== $header && strpos($user_prompt, '--- Website & SEO Context ---') === false) {
            $user_prompt = $header . $user_prompt;
        }
        return $user_prompt;
    }

    /**
     * Infer a coarse page role so AI fixes respect intent (any industry).
     *
     * @deprecated Use Digispot_Site_Context_Assembler::infer_page_role
     * @param \WP_Post $post
     * @return string
     */
    private function infer_page_role($post)
    {
        return (new Digispot_Site_Context_Assembler())->infer_page_role($post);
    }

    /**
     * @deprecated Use Digispot_Site_Context_Assembler::resolve_business_profile
     * @return array
     */
    private function resolve_business_profile()
    {
        return (new Digispot_Site_Context_Assembler())->resolve_business_profile();
    }

    /**
     * @deprecated Use Digispot_Site_Context_Assembler::visible_page_text
     */
    private function visible_page_text($post)
    {
        return (new Digispot_Site_Context_Assembler())->visible_page_text($post);
    }

    /**
     * Map frontend prompt template IDs to Digispot managed / provider action codes.
     *
     * @param string|null $template_id
     * @param string|null $action_type
     * @return string
     */
    private function resolve_provider_action_type($template_id, $action_type = null)
    {
        if (!empty($action_type) && class_exists('Digispot_AI_Actions') && Digispot_AI_Actions::get($action_type)) {
            return $action_type;
        }
        return 'custom';
    }

    /**
     * Get cached response
     *
     * @param string $key Cache key
     * @return mixed|false
     */
    private function get_cached_response($key)
    {
        $cache_key = 'digispot_ai_' . md5($key);
        return get_transient($cache_key);
    }

    /**
     * Cache response
     *
     * @param string $key     Cache key
     * @param mixed  $content Content to cache
     * @param int    $expiry  Expiry in seconds (default: 1 hour)
     */
    private function cache_response($key, $content, $expiry = 3600)
    {
        $cache_key = 'digispot_ai_' . md5($key);
        set_transient($cache_key, $content, $expiry);
    }
}
