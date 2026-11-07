<?php
/**
 * Shared base for AI providers: WP HTTP transport + common error handling.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

abstract class Digispot_AI_Provider_Base implements Digispot_AI_Provider {

    const TIMEOUT = 90; // Long AI briefs; the desktop app allows the same.
    const MAX_ATTEMPTS = 2;

    public function requires_key(): bool {
        return true;
    }

    public function context_window(): int {
        return 50000;
    }

    /** First listed model unless a provider overrides (mirrors the extension's getDefaultModel()). */
    public function default_model(): string {
        $models = $this->models();
        return $models[0]['id'] ?? '';
    }

    /** Hook for provider-specific copy on HTTP errors (429/529/403...). */
    protected function friendly_http_error( int $code, string $msg ): string {
        return $msg;
    }

    /**
     * POST JSON and return the decoded body, or WP_Error.
     *
     * @return array|WP_Error
     */
    protected function post_json( string $endpoint, array $headers, array $body ) {
        $args = array(
            'headers' => array_merge( array( 'Content-Type' => 'application/json' ), $headers ),
            'body'    => wp_json_encode( $body ),
            'timeout' => self::TIMEOUT,
        );

        // Same policy as the extension: one retry on network errors, 429 and
        // 5xx (incl. Anthropic 529 overloaded); other 4xx fail immediately.
        $last = null;
        for ( $attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++ ) {
            if ( $attempt > 1 ) {
                sleep( 1 );
            }
            $response = wp_remote_post( $endpoint, $args );

            if ( is_wp_error( $response ) ) {
                $last = new WP_Error( 'ai_http_error', $this->label() . ': ' . $response->get_error_message() );
                continue;
            }

            $code = wp_remote_retrieve_response_code( $response );
            $data = json_decode( wp_remote_retrieve_body( $response ), true );

            if ( $code >= 200 && $code < 300 ) {
                return is_array( $data ) ? $data : array();
            }

            $msg  = $this->friendly_http_error( $code, $this->extract_error( $data ) ?: "HTTP {$code}" );
            $last = new WP_Error( 'ai_api_error', sprintf( /* translators: 1: AI provider name, 2: HTTP status code, 3: provider error message */ __( '%1$s error (%2$s): %3$s', 'digispot-ai' ), $this->label(), $code, $msg ), array( 'status' => $code ) );
            if ( 429 !== $code && $code < 500 ) {
                break;
            }
            // "insufficient_quota" / billing 429s never clear in a second; retrying only doubles the wait.
            if ( 429 === $code && preg_match( '/insufficient_quota|quota exceeded|billing|exceeded your current quota/i', (string) $msg ) ) {
                break;
            }
        }
        return $last;
    }

    /** Pull a human error message out of a provider error body (override per shape). */
    protected function extract_error( $data ): string {
        if ( is_array( $data ) ) {
            if ( isset( $data['error']['message'] ) ) {
                return (string) $data['error']['message'];
            }
            if ( isset( $data['error'] ) && is_string( $data['error'] ) ) {
                return $data['error'];
            }
            if ( isset( $data['message'] ) ) {
                return (string) $data['message'];
            }
        }
        return '';
    }

    /**
     * Tier-preserving replacement for a stored id that is no longer offered
     * (mirrors the extension's replacementForRetiredModel). Providers override;
     * the fallback is the provider default.
     */
    protected function replacement_for_retired( string $model ): string {
        return $this->default_model();
    }

    /**
     * Stored/requested model, or its replacement when empty or no longer
     * offered (retired ids like deepseek-chat) — the extension's configStorage
     * migration, done lazily here.
     */
    protected function resolve_model( string $model ): string {
        if ( '' === $model ) {
            return $this->default_model();
        }
        foreach ( $this->models() as $m ) {
            if ( $m['id'] === $model ) {
                return $model;
            }
        }
        return $this->replacement_for_retired( $model );
    }

    protected function max_tokens_for( array $config, array $request ): int {
        if ( ! empty( $request['max_tokens'] ) ) {
            return (int) $request['max_tokens'];
        }
        if ( ! empty( $config['max_tokens'] ) ) {
            return (int) $config['max_tokens'];
        }
        $model  = $this->resolve_model( $config['model'] ?? '' );
        foreach ( $this->models() as $m ) {
            if ( $m['id'] === $model ) {
                return (int) $m['default_tokens'];
            }
        }
        return 2048;
    }
}
