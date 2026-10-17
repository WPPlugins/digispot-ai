<?php
/**
 * Anthropic (Claude) provider — direct calls (BYOK). Messages API shape,
 * mirrors the extension's anthropicService.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Anthropic_Provider extends Digispot_AI_Provider_Base {

    const ENDPOINT = 'https://api.anthropic.com/v1/messages';
    const API_VERSION = '2023-06-01';

    public function id(): string { return 'anthropic'; }
    public function label(): string { return 'Anthropic (Claude)'; }
    public function context_window(): int { return 200000; }

    /** Cheapest current tier; Sonnet and Opus are the step-ups (same as the extension). */
    public function default_model(): string { return 'claude-haiku-5-5'; }

    public function models(): array {
        // Haiku / Sonnet / Opus 5.5, cheapest first — same lineup as the
        // extension. All 128k max output; default ~80%.
        return array(
            array( 'id' => 'claude-haiku-5-5',  'name' => 'Claude Haiku 5.5',  'max_tokens' => 128000, 'default_tokens' => 100000 ),
            array( 'id' => 'claude-sonnet-5-5', 'name' => 'Claude Sonnet 5.5', 'max_tokens' => 128000, 'default_tokens' => 100000 ),
            array( 'id' => 'claude-opus-5-5',   'name' => 'Claude Opus 5.5',   'max_tokens' => 128000, 'default_tokens' => 100000 ),
        );
    }

    /** Keeps a saved tier when its id is no longer offered. */
    protected function replacement_for_retired( string $model ): string {
        $m = strtolower( $model );
        if ( false !== strpos( $m, 'haiku' ) ) {
            return 'claude-haiku-5-5';
        }
        if ( false !== strpos( $m, 'sonnet' ) ) {
            return 'claude-sonnet-5-5';
        }
        if ( false !== strpos( $m, 'opus' ) || false !== strpos( $m, 'fable' ) ) {
            return 'claude-opus-5-5';
        }
        return $this->default_model();
    }

    public function make_request( array $config, array $request ) {
        $body = array(
            'model'      => $this->resolve_model( $config['model'] ?? '' ),
            'max_tokens' => $this->max_tokens_for( $config, $request ),
            'system'     => $request['system'] ?? '',
            'messages'   => array(
                array( 'role' => 'user', 'content' => $request['user'] ?? '' ),
            ),
        );
        if ( isset( $request['temperature'] ) ) {
            $body['temperature'] = (float) $request['temperature'];
        }
        $data = $this->post_json(
            self::ENDPOINT,
            array(
                'x-api-key'         => $config['api_key'] ?? '',
                'anthropic-version' => self::API_VERSION,
            ),
            $body
        );
        if ( is_wp_error( $data ) ) {
            return $data;
        }
        // content is a block array that can lead with a non-text block
        // (thinking / redacted_thinking / tool_use). Use only the text blocks.
        $text = '';
        foreach ( (array) ( $data['content'] ?? array() ) as $block ) {
            if ( isset( $block['type'], $block['text'] ) && 'text' === $block['type'] ) {
                $text .= $block['text'];
            }
        }
        if ( '' === trim( $text ) ) {
            return new WP_Error( 'ai_bad_response', __( 'Anthropic: empty response.', 'digispot-ai' ) );
        }
        return trim( $text );
    }

    /** Friendlier copy for the two statuses Anthropic users hit most. */
    protected function friendly_http_error( int $code, string $msg ): string {
        if ( 529 === $code ) {
            return 'Anthropic is currently overloaded. Please try again in a moment.';
        }
        if ( 429 === $code ) {
            return 'Rate limit exceeded. Please wait a moment before retrying.';
        }
        return $msg;
    }

    public function validate_key( string $api_key, string $model = '' ) {
        if ( 0 !== strpos( $api_key, 'sk-ant-' ) ) {
            return new WP_Error( 'ai_invalid_key', __( 'Invalid API key format. Anthropic API keys start with "sk-ant-".', 'digispot-ai' ) );
        }
        $data = $this->post_json(
            self::ENDPOINT,
            array(
                'x-api-key'         => $api_key,
                'anthropic-version' => self::API_VERSION,
            ),
            array(
                'model'      => $this->resolve_model( $model ),
                'max_tokens' => 1,
                'messages'   => array( array( 'role' => 'user', 'content' => 'Hello' ) ),
            )
        );
        return is_wp_error( $data ) ? $data : true;
    }
}
