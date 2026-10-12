<?php
/**
 * AI Client - Universal client for DigiSpot AI requests
 *
 * Single entry point for all AI operations:
 * - Automatic authentication
 * - Error handling & retry logic
 * - Rate limiting
 * - Request caching
 * - Logging
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/ai-services
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai-services/class-ai-config-manager.php';

class Digispot_AI_Client {

    private $config_manager;
    private static $request_counts = array();

    /**
     * Rate limit: Max requests per minute per action
     */
    const RATE_LIMIT = 10;

    public function __construct() {
        $this->config_manager = new Digispot_AI_Config_Manager();
    }

    /**
     * Make AI request
     *
     * @param string $action  AI action endpoint (e.g., 'page-generator', 'rephrase')
     * @param array  $payload Request data
     * @param array  $options Additional options (cache, timeout, max_retries)
     * @return array Response with 'success' boolean and 'data' or 'error'
     */
    public function request($action, $payload, $options = array()) {
        require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai/class-ai-manager.php';
        $manager = Digispot_AI_Manager::instance();
        
        if (!$manager->is_configured()) {
            return array(
                'success' => false,
                'error'   => 'DigiSpot AI API key not configured. Please add it in Settings.',
                'code'    => 'no_api_key',
            );
        }

        // Check rate limit
        if (!$this->check_rate_limit($action)) {
            return array(
                'success' => false,
                'error'   => 'Rate limit exceeded. Maximum ' . self::RATE_LIMIT . ' requests per minute.',
                'code'    => 'rate_limit_exceeded',
            );
        }

        $use_cache = $options['cache'] ?? true;
        if ($use_cache) {
            $cached = $this->get_cached_response($action, $payload);
            if ($cached !== false) {
                return array_merge($cached, array('cached' => true));
            }
        }

        $start_time = microtime(true);
        $route = $manager->resolve_route();
        if ( is_wp_error( $route ) ) {
            return array('success' => false, 'error' => $route->get_error_message());
        }

        // Build generic AI request
        $ai_request = array(
            'action_type' => 'custom',
        );

        $is_json = false;

        if ($action === 'chat/completions') {
            $sys = '';
            $usr = '';
            if (isset($payload['messages'])) {
                foreach ($payload['messages'] as $msg) {
                    if ($msg['role'] === 'system') $sys = $msg['content'];
                    if ($msg['role'] === 'user') $usr = $msg['content'];
                }
            }
            $ai_request['system'] = $sys;
            $ai_request['user']   = $usr;
            if (isset($payload['max_tokens'])) {
                $ai_request['max_tokens'] = $payload['max_tokens'];
            }
            if (isset($payload['response_format']) && $payload['response_format']['type'] === 'json_object') {
                $route['config']['response_format'] = 'json';
                $is_json = true;
            }
        } else {
            // Legacy internal endpoints like 'rephrase' or 'rewrite-heading'
            $ai_request['system'] = "You are an AI assistant. Return ONLY valid JSON.";
            if ($action === 'rephrase') {
                $style = $payload['style'] ?? 'professional';
                $tone = $payload['tone'] ?? 'neutral';
                $ai_request['system'] = "You are an expert copywriter. Rephrase the user's text. Style: {$style}, Tone: {$tone}. Return ONLY JSON matching {\"rephrased\": \"<new text>\", \"original\": \"<original text>\", \"changes_count\": 0, \"confidence\": 100}";
                $ai_request['user'] = "Text to rephrase: " . ($payload['text'] ?? '');
            } elseif ($action === 'rewrite-heading') {
                $ai_request['system'] = "You are an expert copywriter. Rewrite the given heading. Return ONLY JSON matching {\"heading\": \"<new heading>\", \"original\": \"<original>\"}";
                $ai_request['user'] = "Heading to rewrite: " . ($payload['heading'] ?? '');
            } else {
                $ai_request['user'] = json_encode($payload);
            }
            $route['config']['response_format'] = 'json';
            $is_json = true;
        }

        $result = $route['provider']->make_request( $route['config'], $ai_request );

        if ( is_wp_error( $result ) ) {
            return array(
                'success' => false,
                'error'   => $result->get_error_message(),
                'code'    => 'request_failed',
            );
        }
        
        $duration = round((microtime(true) - $start_time) * 1000);
        $content = $result;

        if ($is_json) {
            $parsed = self::extract_json($content);
            if (null !== $parsed) {
                $response = array(
                    'success'  => true,
                    'data'     => $parsed,
                    'duration' => $duration,
                );
            } else {
                return array('success' => false, 'error' => 'Invalid JSON from AI');
            }
        } else {
            // Format fallback for chat/completions expecting unstructured text
            $response = array(
                'success' => true,
                'data' => array(
                    'choices' => array(
                        array('message' => array('content' => $content))
                    )
                ),
                'duration' => $duration,
            );
        }

        if ($response['success'] && $use_cache) {
            $cache_ttl = $options['cache_ttl'] ?? 3600;
            $this->cache_response($action, $payload, $response, $cache_ttl);
        }

        if ($options['log'] ?? false) {
            $this->log_request($action, $payload, $response);
        }

        return $response;
    }

    /**
     * Check rate limit for action
     *
     * @param string $action Action name
     * @return bool True if within limit
     */
    private function check_rate_limit($action) {
        $current_minute = floor(time() / 60);
        $key = $action . '_' . $current_minute;

        if (!isset(self::$request_counts[$key])) {
            self::$request_counts[$key] = 0;
        }

        self::$request_counts[$key]++;

        // Clean old entries
        foreach (self::$request_counts as $k => $count) {
            if (strpos($k, $action . '_') === 0) {
                $minute = (int) str_replace($action . '_', '', $k);
                if ($minute < $current_minute) {
                    unset(self::$request_counts[$k]);
                }
            }
        }

        return self::$request_counts[$key] <= self::RATE_LIMIT;
    }

    /**
     * Get cached response
     *
     * @param string $action  Action name
     * @param array  $payload Request payload
     * @return array|false Cached response or false
     */
    private function get_cached_response($action, $payload) {
        $cache_key = $this->get_cache_key($action, $payload);
        return get_transient($cache_key);
    }

    /**
     * Cache response
     *
     * @param string $action   Action name
     * @param array  $payload  Request payload
     * @param array  $response Response to cache
     * @param int    $ttl      TTL in seconds
     */
    private function cache_response($action, $payload, $response, $ttl) {
        $cache_key = $this->get_cache_key($action, $payload);
        set_transient($cache_key, $response, $ttl);
    }

    /**
     * Generate cache key
     *
     * @param string $action  Action name
     * @param array  $payload Request payload
     * @return string Cache key
     */
    private function get_cache_key($action, $payload) {
        // Include the active provider + model so switching provider in AI Settings never
        // serves the previous provider's cached answer.
        $mgr   = class_exists('Digispot_AI_Manager') ? Digispot_AI_Manager::instance() : null;
        $sel   = $mgr ? $mgr->selected_provider() : '';
        $model = ($mgr && '' !== $sel) ? $mgr->model_for($sel) : '';
        $hash  = md5(wp_json_encode($payload) . '|' . $sel . '|' . $model);
        return 'digispot_ai_' . $action . '_' . $hash;
    }

    /** Pull a JSON object out of a model reply that may add prose or code fences around it. */
    private static function extract_json($text) {
        $text   = trim((string) $text);
        $text   = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $text);
        $parsed = json_decode($text, true);
        if (JSON_ERROR_NONE === json_last_error()) {
            return $parsed;
        }
        $start = strpos($text, '{');
        $end   = strrpos($text, '}');
        if (false !== $start && false !== $end && $end > $start) {
            $parsed = json_decode(substr($text, $start, $end - $start + 1), true);
            if (JSON_ERROR_NONE === json_last_error()) {
                return $parsed;
            }
        }
        return null;
    }

    /**
     * Clear cache for specific action
     *
     * @param string $action Action name (optional, clears all if empty)
     */
    public function clear_cache($action = '') {
        global $wpdb;

        if (empty($action)) {
            // Clear all DigiSpot AI cache
            $wpdb->query(
                "DELETE FROM {$wpdb->options}
                 WHERE option_name LIKE '_transient_digispot_ai_%'
                    OR option_name LIKE '_transient_timeout_digispot_ai_%'"
            );
        } else {
            // Clear specific action cache
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options}
                 WHERE option_name LIKE %s
                    OR option_name LIKE %s",
                '_transient_digispot_ai_' . $action . '_%',
                '_transient_timeout_digispot_ai_' . $action . '_%'
            ));
        }
    }

    /**
     * Log request (for debugging)
     *
     * @param string $action   Action name
     * @param array  $payload  Request payload
     * @param array  $response Response
     */
    private function log_request($action, $payload, $response) {
        if (!defined('WP_DEBUG') || !WP_DEBUG) {
            return;
        }

        $log_entry = array(
            'timestamp' => current_time('mysql'),
            'action'    => $action,
            'success'   => $response['success'],
            'duration'  => $response['duration'] ?? 0,
            'cached'    => $response['cached'] ?? false,
        );

        if (!$response['success']) {
            $log_entry['error'] = $response['error'];
        }

        Digispot_Logger::debug( 'DigiSpot AI Request: ' . json_encode($log_entry) );
    }

    /**
     * Test connection to DigiSpot AI server
     *
     * @return array Result with 'valid' boolean
     */
    public function test_connection() {
        $api_key = $this->config_manager->get_api_key();
        $server_url = $this->config_manager->get_server_url();

        return $this->config_manager->validate_api_key($api_key, $server_url);
    }
}
