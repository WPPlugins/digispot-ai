<?php
/**
 * Hardened AI call path for page generation.
 *
 * Wraps Digispot_AI_Manager::run() — it does not replace it. Every AI call made
 * by the page generator goes through here so that timeout, retry, JSON repair,
 * logging and typed failure are applied uniformly.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/elementor-integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_AI_Invoker {

    /** Per-stage wall-clock budget for a single provider request, in seconds. */
    const TIMEOUT_OUTLINE = 60;  // one large structural call
    const TIMEOUT_SECTION = 45;  // matches Digispot_AI_Provider_Base::TIMEOUT

    /** Attempts after the first one. 2 = up to 3 total attempts. */
    const MAX_RETRIES = 2;

    /** Backoff between attempts. */
    const RETRY_BACKOFF_MS = 750;

    /** Response cache lifetime. */
    const CACHE_TTL = 3600;

    /** Log message prefix, so page-generation lines are greppable. */
    const LOG_PREFIX = 'PageGen';

    /**
     * Repair instruction sent back with a malformed response.
     *
     * Phase 1 keeps this here because prompts/class-prompt-templates.php does
     * not exist until Phase 2; it moves to Digispot_Prompt_Templates::JSON_REPAIR
     * then. It is a constant, not inline concatenation, per the spec.
     */
    const PROMPT_JSON_REPAIR = "The following text was supposed to be a single valid JSON object but could not be parsed.\n\nReturn the corrected JSON object only. No markdown fences, no commentary, no explanation — the first character of your reply must be { and the last must be }.\n\nRequired structure:\n%1\$s\n\nMalformed output:\n%2\$s";

    /** Total budget for the whole generation run, in milliseconds. */
    private $budget_ms;

    /** Cumulative elapsed provider time, in milliseconds. */
    private $elapsed_ms = 0;

    /** Timeout currently being applied by the http_request_args filter. */
    private $active_timeout = 0;

    /** @var callable|null */
    private $timeout_filter;

    /**
     * @param int $budget_ms Total wall-clock budget for all calls in this run.
     *                       Defaults to roughly two thirds of max_execution_time
     *                       so PHP is never killed mid-write.
     */
    public function __construct($budget_ms = 0) {
        if ($budget_ms > 0) {
            $this->budget_ms = (int) $budget_ms;
        } else {
            $max_exec = (int) ini_get('max_execution_time');
            // 0 means unlimited (CLI). Cap at 180s so a runaway job still ends.
            $this->budget_ms = $max_exec > 0 ? (int) ($max_exec * 1000 * 0.66) : 180000;
        }
    }

    /** Milliseconds of budget still available. */
    public function remaining_ms() {
        return max(0, $this->budget_ms - $this->elapsed_ms);
    }

    /**
     * Whether there is enough budget left to attempt another call.
     *
     * @param int $need_ms Rough cost of the next call.
     */
    public function has_budget($need_ms = 5000) {
        return $this->remaining_ms() >= $need_ms;
    }

    public function elapsed_ms() {
        return $this->elapsed_ms;
    }

    /**
     * Invoke the model and return a decoded JSON object.
     *
     * @param string $stage  Digispot_Generation_Exception::STAGE_* constant.
     * @param string $prompt The prompt to send.
     * @param array  $schema Expected shape, echoed back on a repair attempt.
     * @param array  $opts   timeout|max_tokens|cache_key|widget|cache
     * @return array Decoded JSON.
     * @throws Digispot_Generation_Exception
     */
    public function invoke_json($stage, $prompt, $schema = array(), $opts = array()) {
        $widget    = isset($opts['widget']) ? $opts['widget'] : '';
        $use_cache = !isset($opts['cache']) || $opts['cache'];

        $cache_key = '';
        if ($use_cache) {
            $cache_key = $this->cache_key($stage, $prompt, $opts);
            $cached    = get_transient($cache_key);
            if (false !== $cached && is_array($cached)) {
                Digispot_Logger::debug(self::LOG_PREFIX . ': cache hit', array(
                    'stage'  => $stage,
                    'widget' => $widget,
                ));
                return $cached;
            }
        }

        $raw    = $this->request($stage, $prompt, $opts);
        $parsed = $this->decode($raw);

        if (null === $parsed) {
            // Highest-value resilience fix: hand the malformed text back to the
            // model with the target shape and ask for JSON only.
            Digispot_Logger::warning(self::LOG_PREFIX . ': malformed JSON, attempting repair', array(
                'stage'   => $stage,
                'widget'  => $widget,
                'snippet' => mb_substr((string) $raw, 0, 300),
            ));

            if (!$this->has_budget()) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is escaped in Digispot_Generation_Exception::__construct().
                throw Digispot_Generation_Exception::invalid_json(
                    $stage,
                    'malformed JSON and no budget left to repair',
                    $widget
                );
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }

            $repair_prompt = sprintf(
                self::PROMPT_JSON_REPAIR,
                wp_json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
                (string) $raw
            );

            $repaired = $this->request($stage, $repair_prompt, $opts);
            $parsed   = $this->decode($repaired);

            if (null === $parsed) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is escaped in Digispot_Generation_Exception::__construct().
                throw Digispot_Generation_Exception::invalid_json(
                    $stage,
                    'JSON repair retry also failed: ' . json_last_error_msg(),
                    $widget
                );
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }

            Digispot_Logger::info(self::LOG_PREFIX . ': JSON repair succeeded', array(
                'stage'  => $stage,
                'widget' => $widget,
            ));
        }

        if ($use_cache && $cache_key) {
            set_transient($cache_key, $parsed, self::CACHE_TTL);
        }

        return $parsed;
    }

    /**
     * Invoke the model and return raw text.
     *
     * @throws Digispot_Generation_Exception
     */
    public function invoke_text($stage, $prompt, $opts = array()) {
        return $this->request($stage, $prompt, $opts);
    }

    // ---- Internals ---------------------------------------------------------

    /**
     * One provider call with pre-flight, timeout, retry, budget and logging.
     *
     * @throws Digispot_Generation_Exception
     */
    private function request($stage, $prompt, $opts) {
        $widget  = isset($opts['widget']) ? $opts['widget'] : '';
        $timeout = isset($opts['timeout']) ? (int) $opts['timeout'] : self::TIMEOUT_SECTION;

        // Pre-flight. Message must keep matching /not configured|api key/i.
        if (!Digispot_AI_Manager::instance()->is_configured()) {
            $e = Digispot_Generation_Exception::not_configured($stage);
            Digispot_Logger::error(self::LOG_PREFIX . ': not configured', $e->to_log_context());
            throw $e;
        }

        if (!$this->has_budget()) {
            $e = Digispot_Generation_Exception::budget_exhausted($stage, $this->elapsed_ms, $this->budget_ms);
            Digispot_Logger::warning(self::LOG_PREFIX . ': budget exhausted', $e->to_log_context());
            throw $e;
        }

        // Never let a single call outlive the remaining run budget.
        $timeout = max(5, min($timeout, (int) floor($this->remaining_ms() / 1000)));

        $manager   = Digispot_AI_Manager::instance();
        $ai_opts   = array('max_tokens' => isset($opts['max_tokens']) ? (int) $opts['max_tokens'] : 2000);
        $last_error = '';

        for ($attempt = 1; $attempt <= self::MAX_RETRIES + 1; $attempt++) {
            $started = microtime(true);

            // A provider or third-party hook that throws must not (a) leave our
            // timeout filter attached, where it would silently apply to every
            // later HTTP request on the site, or (b) escape as an untyped
            // exception past the budget accounting below.
            try {
                $this->apply_timeout($timeout);
                $result = $manager->run('custom', array('custom_prompt' => $prompt), $ai_opts);
            } catch (Throwable $t) {
                $result = new WP_Error('ai_exception', $t->getMessage());
            } finally {
                $this->release_timeout();
            }

            $ms = (int) round((microtime(true) - $started) * 1000);
            $this->elapsed_ms += $ms;

            if (!is_wp_error($result) && '' !== trim((string) $result)) {
                Digispot_Logger::info(self::LOG_PREFIX . ': ' . $stage, array(
                    'stage'      => $stage,
                    'ms'         => $ms,
                    'attempt'    => $attempt,
                    'widget'     => $widget,
                    'elapsed_ms' => $this->elapsed_ms,
                ));
                return (string) $result;
            }

            $last_error = is_wp_error($result)
                ? $result->get_error_message()
                : 'empty response';

            Digispot_Logger::error(self::LOG_PREFIX . ': ' . $stage . ' failed', array(
                'stage'   => $stage,
                'ms'      => $ms,
                'attempt' => $attempt,
                'widget'  => $widget,
                'error'   => $last_error,
            ));

            // Stop early rather than burning the budget on doomed retries.
            if ($attempt > self::MAX_RETRIES || !$this->has_budget() || $this->is_fatal_error($result)) {
                break;
            }

            usleep(self::RETRY_BACKOFF_MS * 1000);
        }

        if ('empty response' === $last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is escaped in Digispot_Generation_Exception::__construct().
            throw Digispot_Generation_Exception::empty_response($stage, $widget);
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is escaped in Digispot_Generation_Exception::__construct().
        throw Digispot_Generation_Exception::provider_error($stage, $last_error, $widget);
    }

    /**
     * Auth and quota failures will not fix themselves on retry.
     */
    private function is_fatal_error($result) {
        if (!is_wp_error($result)) {
            return false;
        }
        $status = $result->get_error_data();
        if (is_array($status) && isset($status['status'])) {
            $code = (int) $status['status'];
            if (401 === $code || 403 === $code) {
                return true;
            }
        }
        return in_array($result->get_error_code(), array('unknown_action', 'unknown_provider'), true);
    }

    /**
     * Apply a per-call timeout.
     *
     * Digispot_AI_Provider_Base::TIMEOUT is a hard constant and run() takes no
     * timeout option, so the only way to set one without changing that public
     * signature (a hard constraint) is a scoped WP HTTP filter.
     */
    private function apply_timeout($timeout) {
        $this->active_timeout = (int) $timeout;
        $this->timeout_filter = function ($args) {
            $args['timeout'] = $this->active_timeout;
            return $args;
        };
        add_filter('http_request_args', $this->timeout_filter, 999);
    }

    private function release_timeout() {
        if ($this->timeout_filter) {
            remove_filter('http_request_args', $this->timeout_filter, 999);
            $this->timeout_filter = null;
        }
    }

    /**
     * Strip markdown fences and decode. Returns null when not a JSON object.
     */
    private function decode($raw) {
        $text = trim((string) $raw);
        $text = preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/i', '', $text);
        $text = trim($text);

        // Models sometimes prepend a sentence before the object.
        if ('' !== $text && '{' !== $text[0] && '[' !== $text[0]) {
            $start = strpos($text, '{');
            $end   = strrpos($text, '}');
            if (false !== $start && false !== $end && $end > $start) {
                $text = substr($text, $start, $end - $start + 1);
            }
        }

        $parsed = json_decode($text, true);

        return (JSON_ERROR_NONE === json_last_error() && is_array($parsed)) ? $parsed : null;
    }

    /**
     * Cache key. Callers pass an outline/context hash so unrelated pages that
     * happen to share a prompt fragment never collide.
     */
    private function cache_key($stage, $prompt, $opts) {
        $scope = isset($opts['cache_key']) ? (string) $opts['cache_key'] : '';
        return 'digispot_pagegen_' . md5($stage . '|' . $scope . '|' . $prompt);
    }
}
