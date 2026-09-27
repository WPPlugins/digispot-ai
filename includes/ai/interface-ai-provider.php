<?php
/**
 * AI provider contract.
 *
 * Ported from the Digispot Chrome extension's baseProvider.ts so the WordPress
 * plugin and the extension share one mental model: every provider exposes the
 * same makeRequest / validate / model-registry surface, and callers never
 * branch on provider type.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

interface Digispot_AI_Provider {

    /** Machine id: 'openai' | 'anthropic' | 'gemini' | 'deepseek' | 'digispot'. */
    public function id(): string;

    /** Human label for the settings UI. */
    public function label(): string;

    /**
     * Run a completion.
     *
     * @param array $config  [ 'api_key' => string, 'model' => string, 'max_tokens' => int? ]
     * @param array $request [ 'system' => string, 'user' => string, 'max_tokens' => int? ]
     * @return string|WP_Error  The model's text output, or WP_Error on failure.
     */
    public function make_request( array $config, array $request );

    /**
     * Validate an API key (and optionally a model).
     *
     * @return true|WP_Error
     */
    public function validate_key( string $api_key, string $model = '' );

    /**
     * Model registry.
     *
     * @return array<int, array{id:string,name:string,max_tokens:int,default_tokens:int}>
     */
    public function models(): array;

    /** Model id used when none is stored or the stored id is no longer offered. */
    public function default_model(): string;

    /** Approximate context window in tokens (for input sizing). */
    public function context_window(): int;

    /** Whether this provider needs a user-supplied API key (false for managed Digispot). */
    public function requires_key(): bool;
}
