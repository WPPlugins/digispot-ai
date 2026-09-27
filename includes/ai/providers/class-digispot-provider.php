<?php
/**
 * Digispot managed provider — the ONLY provider that calls api.digispot.ai.
 *
 * Mirrors the Chrome extension's digispotService: managed mode never picks a
 * model. WordPress sends { actionType, content, context } with a Bearer
 * extension key; the Digispot backend chooses provider + model. This lets the
 * backend swap models without any plugin change.
 *
 * BYOK providers (OpenAI/Anthropic/Gemini/DeepSeek) call their vendor APIs
 * directly — only this provider routes through Digispot infrastructure.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Managed_Provider extends Digispot_AI_Provider_Base {

    const BASE_URL = 'https://api.digispot.ai';
    const ACTION_PATH = '/api/v1/extension/ai/action';

    public function id(): string { return 'digispot'; }
    public function label(): string { return 'Digispot AI (managed)'; }
    public function requires_key(): bool { return false; } // uses the connected extension key, not a BYOK field.
    public function context_window(): int { return 200000; }

    public function models(): array {
        return array(
            array( 'id' => 'managed', 'name' => 'Digispot (managed)', 'max_tokens' => 8192, 'default_tokens' => 4096 ),
        );
    }

    /** The extension/account key that authorizes managed calls. */
    private function token(): string {
        if ( defined( 'DIGISPOT_EXT_KEY' ) && DIGISPOT_EXT_KEY ) {
            return (string) DIGISPOT_EXT_KEY;
        }
        return (string) get_option( 'digispot_ext_key', '' );
    }

    public function is_connected(): bool {
        return '' !== $this->token();
    }

    public function make_request( array $config, array $request ) {
        $token = ! empty( $config['api_key'] ) ? (string) $config['api_key'] : $this->token();
        if ( '' === $token ) {
            return new WP_Error( 'digispot_not_connected', 'Digispot AI is not connected. Add your account key in AI Settings.' );
        }

        $system  = (string) ( $request['system'] ?? '' );
        $user    = (string) ( $request['user'] ?? '' );

        // Send system and user separately — do not double-inject system into content + context.
        $body = array(
            'actionType' => $request['action_type'] ?? 'analyze',
            'content'    => $user !== '' ? $user : $system,
            'context'    => $system,
        );
        if ( isset( $request['temperature'] ) ) {
            $body['temperature'] = (float) $request['temperature'];
        }
        if ( ! empty( $request['max_tokens'] ) ) {
            $body['maxTokens'] = (int) $request['max_tokens'];
        }

        $response = wp_remote_post(
            self::BASE_URL . self::ACTION_PATH,
            array(
                'headers' => array(
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer ' . $token,
                    // We share the ext_ token scheme with the Chrome extension, so the
                    // server bills our spend as 'chrome' unless we name our surface.
                    'X-Digispot-Client' => 'wordpress',
                ),
                'body'    => wp_json_encode( $body ),
                'timeout' => 30,
            )
        );

        if ( is_wp_error( $response ) ) {
            return new WP_Error( 'digispot_http_error', 'Network error reaching Digispot AI: ' . $response->get_error_message() );
        }

        $code = wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( 429 === $code ) {
            return new WP_Error( 'digispot_credits', 'Digispot AI credits are exhausted. Upgrade your plan or switch to a configured provider in AI Settings.' );
        }
        if ( 401 === $code || 403 === $code ) {
            return new WP_Error( 'digispot_invalid_key', 'Digispot AI key is no longer valid. Reconnect your account in AI Settings.' );
        }
        if ( $code < 200 || $code >= 300 ) {
            $msg = $data['error'] ?? "HTTP {$code}";
            return new WP_Error( 'digispot_api_error', 'Digispot AI request failed: ' . $msg );
        }

        if ( empty( $data['success'] ) ) {
            return new WP_Error( 'digispot_action_failed', $data['error'] ?? 'AI action failed.' );
        }

        return trim( (string) ( $data['result'] ?? '' ) );
    }

    public function validate_key( string $api_key, string $model = '' ) {
        // A lightweight managed call validates connectivity + token.
        if ( '' === $api_key ) {
            return new WP_Error( 'digispot_no_key', 'No Digispot account key provided.' );
        }
        $res = $this->make_request(
            array( 'api_key' => $api_key ),
            array( 'system' => 'ping', 'user' => 'ping', 'action_type' => 'analyze' )
        );
        return is_wp_error( $res ) ? $res : true;
    }
}
