<?php
/**
 * DeepSeek provider — direct calls (BYOK). OpenAI-compatible chat shape,
 * mirrors the extension's deepseekService.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_DeepSeek_Provider extends Digispot_AI_Provider_Base {

    const ENDPOINT = 'https://api.deepseek.com/v1/chat/completions';

    public function id(): string { return 'deepseek'; }
    public function label(): string { return 'DeepSeek'; }
    public function context_window(): int { return 128000; }

    /** Flash (cost/speed tier) over V4 Pro (premium reasoning). */
    public function default_model(): string { return 'deepseek-flash'; }

    public function models(): array {
        // Same lineup as the extension (1M context, 384k max output). Thinking
        // is a per-request toggle on both ids, not a separate model.
        // deepseek-chat / deepseek-reasoner retired 2026-07-24 and the legacy
        // deepseek-v4-flash alias is dropped; any stored id that is no longer
        // listed falls back to default_model() in resolve_model().
        return array(
            array( 'id' => 'deepseek-flash',  'name' => 'DeepSeek V4.1 Flash', 'max_tokens' => 384000, 'default_tokens' => 307200 ),
            array( 'id' => 'deepseek-v4-pro', 'name' => 'DeepSeek V4 Pro',     'max_tokens' => 384000, 'default_tokens' => 307200 ),
        );
    }

    public function make_request( array $config, array $request ) {
        $model = $this->resolve_model( $config['model'] ?? '' );
        $body  = array(
            'model'      => $model,
            'messages'   => array(
                array( 'role' => 'system', 'content' => $request['system'] ?? '' ),
                array( 'role' => 'user', 'content' => $request['user'] ?? '' ),
            ),
            'stream'     => false,
            'max_tokens' => $this->max_tokens_for( $config, $request ),
        );
        if ( isset( $request['temperature'] ) ) {
            $body['temperature'] = (float) $request['temperature'];
        }
        if ( 'deepseek-flash' === $model || 0 === strpos( $model, 'deepseek-v4' ) ) {
            // Reasoning is on by default for V4; disable for deterministic SEO
            // output (cuts latency/cost, no reasoning_content in the reply).
            $body['thinking'] = array( 'type' => 'disabled' );
        }
        $data = $this->post_json(
            self::ENDPOINT,
            array( 'Authorization' => 'Bearer ' . ( $config['api_key'] ?? '' ) ),
            $body
        );
        if ( is_wp_error( $data ) ) {
            return $data;
        }
        // A 200 with an empty choices array (content filter) must not fatal.
        // With thinking enabled the answer is in .content; fall back to
        // .reasoning_content only when content is absent.
        $message = $data['choices'][0]['message'] ?? array();
        $text    = (string) ( $message['content'] ?? '' );
        if ( '' === $text ) {
            $text = (string) ( $message['reasoning_content'] ?? '' );
        }
        if ( '' === trim( $text ) ) {
            return new WP_Error( 'ai_bad_response', __( 'DeepSeek: empty response.', 'digispot-ai' ) );
        }
        return trim( $text );
    }

    public function validate_key( string $api_key, string $model = '' ) {
        // DeepSeek has no cheap list endpoint; do a minimal completion against a
        // live model (a retired stored id would fail the probe for every key).
        $data = $this->post_json(
            self::ENDPOINT,
            array( 'Authorization' => 'Bearer ' . $api_key ),
            array(
                'model'      => $this->resolve_model( $model ),
                'messages'   => array( array( 'role' => 'user', 'content' => 'test' ) ),
                'max_tokens' => 1,
            )
        );
        return is_wp_error( $data ) ? $data : true;
    }
}
