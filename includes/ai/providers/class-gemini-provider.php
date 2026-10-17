<?php
/**
 * Google Gemini provider — direct calls (BYOK). generateContent API shape,
 * mirrors the extension's geminiService.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Gemini_Provider extends Digispot_AI_Provider_Base {

    const BASE = 'https://generativelanguage.googleapis.com/v1beta';

    public function id(): string { return 'gemini'; }
    public function label(): string { return 'Google Gemini'; }
    public function context_window(): int { return 1000000; }

    /** Current-generation Flash Lite: cheapest per run on the latest line. */
    public function default_model(): string { return 'gemini-3.5-flash-lite'; }

    public function models(): array {
        // Same lineup as the extension (geminiModelConfig): Flash Lite is the
        // default, 3.8 Flash the step up, no Pro. 65,536 max output; ~80% default.
        return array(
            array( 'id' => 'gemini-3.5-flash-lite', 'name' => 'Gemini 3.5 Flash Lite', 'max_tokens' => 65536, 'default_tokens' => 52000 ),
            array( 'id' => 'gemini-3.8-flash',      'name' => 'Gemini 3.8 Flash',      'max_tokens' => 65536, 'default_tokens' => 52000 ),
        );
    }

    /** Retired ids → current ones (extension's GEMINI_RETIRED_REPLACEMENTS); unlisted ids get the default. */
    protected function replacement_for_retired( string $model ): string {
        $map = array(
            'gemini-3.1-flash-lite'         => 'gemini-3.5-flash-lite',
            'gemini-3.5-flash'              => 'gemini-3.8-flash',
            'gemini-3-flash-preview'        => 'gemini-3.8-flash',
            'gemini-3.6-flash'              => 'gemini-3.8-flash',
            'gemini-3.1-pro-preview'        => 'gemini-3.8-flash',
            'gemini-2.5-pro'                => 'gemini-3.8-flash',
            'gemini-2.0-flash'              => 'gemini-3.5-flash-lite',
            'gemini-2.0-flash-lite'         => 'gemini-3.5-flash-lite',
            'gemini-3.1-flash-lite-preview' => 'gemini-3.5-flash-lite',
        );
        return $map[ $model ] ?? $this->default_model();
    }

    public function make_request( array $config, array $request ) {
        $model      = $this->resolve_model( $config['model'] ?? '' );
        // Thinking tokens count against maxOutputTokens even at thinkingLevel=low,
        // so keep a floor well above the per-action caps (ceiling only, not spend).
        $max_tokens = max( 4096, $this->max_tokens_for( $config, $request ) );

        // Thinking models can spend the whole output budget on reasoning and
        // return no answer text. Cap thinking so the budget goes to the answer.
        // 3.x uses `thinkingLevel`, 2.5 uses `thinkingBudget` — never send both.
        $thinking = 0 === strpos( $model, 'gemini-3' )
            ? array( 'thinkingLevel' => 'low' )
            : array( 'thinkingBudget' => 1024 );

        $gen = array(
            'maxOutputTokens' => $max_tokens,
            'temperature'     => isset( $request['temperature'] ) ? (float) $request['temperature'] : 0.7,
            'thinkingConfig'  => $thinking,
        );

        $data = $this->post_json(
            self::BASE . '/models/' . rawurlencode( $model ) . ':generateContent',
            array( 'x-goog-api-key' => $config['api_key'] ?? '' ),
            array(
                'systemInstruction' => array(
                    'parts' => array( array( 'text' => $request['system'] ?? '' ) ),
                ),
                'contents'          => array(
                    array(
                        'role'  => 'user',
                        'parts' => array( array( 'text' => $request['user'] ?? '' ) ),
                    ),
                ),
                'generationConfig'  => $gen,
            )
        );
        if ( is_wp_error( $data ) ) {
            return $data;
        }
        // 3.x parts can include thought summaries (part.thought === true) or
        // signature-only parts at index 0. Concatenate only real answer text.
        $text = '';
        foreach ( (array) ( $data['candidates'][0]['content']['parts'] ?? array() ) as $part ) {
            if ( ! empty( $part['text'] ) && empty( $part['thought'] ) ) {
                $text .= $part['text'];
            }
        }
        if ( '' === trim( $text ) ) {
            return new WP_Error( 'ai_bad_response', __( 'Gemini: empty response.', 'digispot-ai' ) );
        }
        return trim( $text );
    }

    protected function friendly_http_error( int $code, string $msg ): string {
        if ( 400 === $code && false !== stripos( $msg, 'API key not valid' ) ) {
            return 'Invalid Gemini API key. Please check the key copied from Google AI Studio.';
        }
        if ( 403 === $code ) {
            return 'Gemini API access forbidden. Please verify your API key permissions.';
        }
        if ( 429 === $code ) {
            return 'Gemini API rate limit exceeded. Please wait a moment and try again.';
        }
        return $msg;
    }

    public function validate_key( string $api_key, string $model = '' ) {
        $res = wp_remote_get(
            self::BASE . '/models',
            array(
                'headers' => array( 'x-goog-api-key' => $api_key ),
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
        $msg  = $this->friendly_http_error( $code, $this->extract_error( $data ) ?: "HTTP {$code}" );
        return new WP_Error( 'ai_invalid_key', sprintf( /* translators: %s: error message from the provider */ __( 'Gemini key rejected: %s', 'digispot-ai' ), $msg ) );
    }
}
