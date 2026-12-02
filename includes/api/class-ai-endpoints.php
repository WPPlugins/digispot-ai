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
     * Check permissions — anyone with SEO access can reach the AI routes;
     * per-post checks stay in the handlers, and freeform prompts without a
     * known template require manage_options.
     */
    public function check_permission()
    {
        return Digispot_Role_Manager::rest_can_manage_seo();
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
        // resolve_action_id() falls back to 'custom' for anything unknown, and 'custom' just
        // forwards the caller's own prompt — that is freeform, so it stays admin-only.
        $whitelisted_template = !empty($template_id) && in_array($template_id, $this->allowed_template_ids(), true);
        if ('custom' === $resolved && !$whitelisted_template) {
            return new WP_Error(
                'digispot_ai_forbidden_freeform',
                __('Freeform AI prompts require administrator capability.', 'digispot-ai'),
                array('status' => 403)
            );
        }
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
                __('Freeform AI prompts require administrator capability.', 'digispot-ai'),
                array('status' => 403)
            );
        }

        return new WP_Error(
            'digispot_ai_missing_action',
            __('A registered action or whitelisted template_id is required.', 'digispot-ai'),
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

        // A user-authored instruction inside variables is freeform too; only admins keep it.
        if (!current_user_can('manage_options')) {
            unset($variables['custom_prompt'], $variables['customPrompt']);
        }
        $allowed = $this->assert_prompt_allowed($template_id, $action_type, $system_prompt, $user_prompt);
        if (is_wp_error($allowed)) {
            return $this->fail($allowed);
        }

        $post_id = $request->get_param('post_id') ?? ($options['post_id'] ?? null);
        // The post's content and meta are assembled into the prompt, so the caller must be
        // allowed to edit that post (a Contributor has edit_posts but not someone else's draft).
        if (null !== $post_id && '' !== $post_id && (int) $post_id > 0 && !Digispot_Role_Manager::can_edit_post_seo((int) $post_id)) {
            return $this->fail(new WP_Error('digispot_ai_forbidden_post', __('You are not allowed to run AI actions on this post.', 'digispot-ai')));
        }
        // Answers come back in the page's language (Polylang page, or a non-English site).
        $language_line = Digispot_Multilingual::language_instruction((int) $post_id);
        if ('' !== $language_line && !empty($options['cache_key'])) {
            $options['cache_key'] .= '_' . substr(md5($language_line), 0, 8);
        }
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

        // Non-admins never send their own prompts: a registered action always builds its prompt
        // server-side, and only the legacy schema-markup template may still forward client text.
        if (!current_user_can('manage_options')) {
            if (Digispot_Prompt_Registry::has($action_id) && 'custom' !== $action_id) {
                $use_builder = true;
            } elseif ('schema-markup' !== $template_id && (!empty($system_prompt) || !empty($user_prompt))) {
                return $this->fail(new WP_Error(
                    'digispot_ai_forbidden_freeform',
                    __('Freeform AI prompts require administrator capability.', 'digispot-ai'),
                    array('status' => 403)
                ));
            }
        }

        $built = null;
        if ($use_builder && Digispot_Prompt_Registry::has($action_id)) {
            $mode = $mode_param
                ? Digispot_Prompt_Registry::normalize_mode($mode_param)
                : Digispot_Prompt_Registry::infer_mode($variables);

            $builder = new Digispot_Prompt_Builder();
            $built   = $builder->build($action_id, $mode, $variables, $post_id);
            if (is_wp_error($built)) {
                return $this->fail($built);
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
            return $this->fail(__('Missing required prompts', 'digispot-ai'));
        }

        if (!empty($options['cache_key'])) {
            // The client names the cache entry; the prompts it was built from are part
            // of the key, so the same name never returns an answer to other content.
            $options['cache_key'] = (string) $options['cache_key'] . '|' . md5((string) $system_prompt . "\0" . (string) $user_prompt . "\0" . (string) $response_format);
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
            return $this->fail($route);
        }

        // Legacy freeform path still gets site context prepended.
        if (!$use_builder || null === $built) {
            $user_prompt = $this->enrich_prompt_with_context($user_prompt, $post_id, array_merge($options, $variables));
        }

        $provider_action_type = $built['action_type']
            ?? $this->resolve_provider_action_type($template_id, $action_type);

        if ('' !== $language_line) {
            $system_prompt .= "\n\n" . $language_line;
        }

        $ai_request = array(
            'system' => $system_prompt,
            'user' => $user_prompt,
            'action_type' => $provider_action_type,
        );

        if (!empty($options['max_tokens'])) {
            $ai_request['max_tokens'] = (int) $options['max_tokens'];
        }
        // The site owner's key (or Digispot credits) pays for output. Non-admins cannot raise a
        // registered action above its own limit, and nobody can request more than 16k tokens.
        if (empty($ai_request['max_tokens']) && !current_user_can('manage_options')) {
            $ai_request['max_tokens'] = !empty($built['max_tokens']) ? (int) $built['max_tokens'] : 2000;
        }
        if (!empty($ai_request['max_tokens'])) {
            if (!current_user_can('manage_options')) {
                // Registry actions own their limit; the one legacy freeform template left for
                // editors (schema-markup) gets a fixed ceiling.
                $ceiling = !empty($built['max_tokens']) ? (int) $built['max_tokens'] : 2000;
                $ai_request['max_tokens'] = min($ai_request['max_tokens'], $ceiling);
            }
            $ai_request['max_tokens'] = max(1, min(16000, $ai_request['max_tokens']));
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
            /* translators: %s: error message from the AI provider */
            return $this->fail(sprintf(__('AI provider request failed: %s', 'digispot-ai'), $t->getMessage()));
        }

        if (is_wp_error($result)) {
            return $this->fail($result);
        }

        $content = $result;
        if ($response_format === 'json') {
            $content = preg_replace('/^```json\s*|```\s*$/i', '', trim($content));
            $parsed = json_decode($content, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return $this->fail(__('Invalid JSON response from AI', 'digispot-ai'));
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
            return $this->fail($route);
        }

        // Validate
        if (empty($items) || !is_array($items)) {
            return $this->fail(__('Items array is required', 'digispot-ai'));
        }

        $parallel = $options['parallel'] ?? true;
        $results = array();
        $successful = 0;
        $failed = 0;
        $account_error = null; // credits exhausted / key rejected: every further item would fail the same way
        $account_kind  = '';

        // Process items
        foreach ($items as $item) {
            $item_id = $item['id'] ?? null;
            $variables = $item['variables'] ?? array();

            if (null !== $account_error && $item_id !== null) {
                $results[] = array('id' => $item_id, 'success' => false, 'error' => $account_error, 'error_kind' => $account_kind, 'skipped' => true);
                $failed++;
                continue;
            }

            if ($item_id === null) {
                $results[] = array(
                    'id' => 'unknown',
                    'success' => false,
                    'error' => __('Item ID is required', 'digispot-ai'),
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
                    'error' => __('Missing prompts or variables', 'digispot-ai'),
                );
                $failed++;
                continue;
            }

            $response = $this->execute_action($fake_request);
            $response_data = $response->get_data();

            // No second retry here: the provider transport already retries 429/5xx once, and a
            // repeat would double the worst-case time of a bulk chunk (and spend again).

            if ($response_data['success']) {
                $results[] = array(
                    'id' => $item_id,
                    'success' => true,
                    'data' => $response_data['data'],
                );
                $successful++;
            } else {
                $kind = $response_data['error_kind'] ?? 'other';
                $results[] = array(
                    'id' => $item_id,
                    'success' => false,
                    'error' => $response_data['error'] ?? __('Unknown error', 'digispot-ai'),
                    'error_kind' => $kind,
                );
                $failed++;
                if (in_array($kind, array('credits', 'auth', 'setup'), true)) {
                    $account_error = (string) ($response_data['error'] ?? '');
                    $account_kind  = $kind;
                }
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
     * True for errors that no retry of the next item can fix: no provider, out of
     * managed credits, or a rejected/expired key. Matches the messages our own
     * providers produce (Digispot_Managed_Provider, Digispot_AI_Provider_Base).
     */
    /**
     * Failure response: the message plus `error_kind` (Digispot_AI_Manager::error_kind()),
     * so the admin app classifies it the same way in every language.
     *
     * @param WP_Error|string $error
     * @return WP_REST_Response
     */
    private function fail($error)
    {
        return rest_ensure_response(array(
            'success'    => false,
            'error'      => is_wp_error($error) ? $error->get_error_message() : (string) $error,
            'error_kind' => Digispot_AI_Manager::error_kind($error),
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
