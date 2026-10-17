<?php
/**
 * OpenAI provider — direct calls from WordPress (BYOK), mirrors the extension's
 * openaiService. Uses the Responses API (/v1/responses): GPT-5.x are reasoning
 * models, which reject chat-completions `max_tokens`/`temperature`.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_OpenAI_Provider extends Digispot_AI_Provider_Base {

    const ENDPOINT = 'https://api.openai.com/v1/responses';

    public function id(): string { return 'openai'; }
    public function label(): string { return 'OpenAI'; }
    public function context_window(): int { return 400000; }

    /** Cheap, current and strong enough for a first audit; Sol is the step-up (same as the extension). */
    public function default_model(): string { return 'gpt-6-luna'; }

    public function models(): array {
        // Text models for SEO work, cheapest first — same lineup as the
        // extension. 128k max output; ~60% default leaves headroom for
        // reasoning tokens.
        return array(
            array( 'id' => 'gpt-5-nano',   'name' => 'GPT-5 Nano',   'max_tokens' => 128000, 'default_tokens' => 75000 ),
            array( 'id' => 'gpt-5.4-mini', 'name' => 'GPT-5.4 Mini', 'max_tokens' => 128000, 'default_tokens' => 75000 ),
            array( 'id' => 'gpt-6-luna',   'name' => 'GPT-6 Luna',   'max_tokens' => 128000, 'default_tokens' => 75000 ),
            array( 'id' => 'gpt-5.5',      'name' => 'GPT-5.5',      'max_tokens' => 128000, 'default_tokens' => 75000 ),
            array( 'id' => 'gpt-6.1-sol',  'name' => 'GPT-6.1 Sol',  'max_tokens' => 128000, 'default_tokens' => 75000 ),
        );
    }

    /** Keeps a saved tier when its id is no longer offered. */
    protected function replacement_for_retired( string $model ): string {
        $m = strtolower( $model );
        if ( false !== strpos( $m, 'nano' ) ) {
            return 'gpt-5-nano';
        }
        if ( false !== strpos( $m, 'mini' ) || false !== strpos( $m, 'luna' ) ) {
            return 'gpt-5.4-mini';
        }
        foreach ( array( 'pro', 'sol', 'astra', 'terra' ) as $tier ) {
            if ( false !== strpos( $m, $tier ) ) {
                return 'gpt-6.1-sol';
            }
        }
        return $this->default_model();
    }

    public function make_request( array $config, array $request ) {
        $model      = $this->resolve_model( $config['model'] ?? '' );
        $max_tokens = $this->max_tokens_for( $config, $request );
        if ( 0 === strpos( $model, 'gpt-' ) ) {
            // Reasoning tokens count against max_output_tokens, so a small per-action
            // cap (e.g. 120 for a title) would come back status=incomplete with no text.
            // The cap is a ceiling, not a spend: actual usage stays prompt-sized.
            $max_tokens = max( 4096, $max_tokens );
        }
        $body = array(
            'model'             => $model,
            'input'             => array(
                array( 'role' => 'developer', 'content' => $request['system'] ?? '' ),
                array( 'role' => 'user', 'content' => $request['user'] ?? '' ),
            ),
            'max_output_tokens' => $max_tokens,
        );
        if ( 0 === strpos( $model, 'gpt-' ) ) {
            // Reasoning models: low effort keeps token spend down; they reject `temperature`.
            $body['reasoning'] = array( 'effort' => 'low' );
        } elseif ( isset( $request['temperature'] ) ) {
            $body['temperature'] = (float) $request['temperature'];
        }

        $data = $this->post_json(
            self::ENDPOINT,
            array( 'Authorization' => 'Bearer ' . ( $config['api_key'] ?? '' ) ),
            $body
        );
        if ( is_wp_error( $data ) ) {
            return $data;
        }

        if ( isset( $data['status'] ) && 'incomplete' === $data['status'] ) {
            $reason = $data['incomplete_details']['reason'] ?? 'unknown';
            $hint   = 'max_output_tokens' === $reason
                ? ' Increase the token limit in AI Settings or pick a model with less reasoning overhead.'
                : ' Please try again.';
            return new WP_Error( 'ai_incomplete', sprintf( /* translators: 1: why the response stopped, 2: optional hint sentence */ __( 'OpenAI response incomplete: %1$s.%2$s', 'digispot-ai' ), $reason, $hint ) );
        }

        // Responses API: output[] holds reasoning item(s) first, then the message.
        $text = '';
        foreach ( (array) ( $data['output'] ?? array() ) as $item ) {
            if ( isset( $item['type'] ) && 'message' === $item['type'] ) {
                $text = (string) ( $item['content'][0]['text'] ?? '' );
                break;
            }
        }
        if ( '' === trim( $text ) ) {
            return new WP_Error( 'ai_bad_response', __( 'OpenAI: empty response.', 'digispot-ai' ) );
        }
        return trim( $text );
    }

    public function validate_key( string $api_key, string $model = '' ) {
        $res = wp_remote_get(
            'https://api.openai.com/v1/models',
            array(
                'headers' => array( 'Authorization' => 'Bearer ' . $api_key ),
                'timeout' => 15,
            )
        );
        if ( is_wp_error( $res ) ) {
            return new WP_Error( 'ai_validate_failed', $res->get_error_message() );
        }
        $code = wp_remote_retrieve_response_code( $res );
        if ( 200 === $code ) {
            return true;
        }
        $data = json_decode( wp_remote_retrieve_body( $res ), true );
        $msg  = $this->extract_error( $data ) ?: sprintf( /* translators: %s: HTTP status code */ __( 'HTTP %s', 'digispot-ai' ), $code );
        return new WP_Error( 'ai_invalid_key', sprintf( /* translators: %s: error message from the provider */ __( 'OpenAI key rejected: %s', 'digispot-ai' ), $msg ) );
    }
}
