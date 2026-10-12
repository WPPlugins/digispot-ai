<?php
/**
 * AI Manager — provider registry + routing + the single run() entrypoint.
 *
 * Ported from the extension's aiRouting.ts + aiAdapter.ts. Routing rules:
 *   1. If Digispot managed is connected AND selected → Digispot (api.digispot.ai).
 *   2. Else if the selected BYOK provider has a key → that provider (direct call).
 *   3. Else → WP_Error nudge to configure AI Settings.
 *
 * BYOK providers call vendor APIs directly from WordPress; only Digispot routes
 * through Digispot infrastructure.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

require_once __DIR__ . '/interface-ai-provider.php';
require_once __DIR__ . '/class-ai-provider-base.php';
require_once __DIR__ . '/providers/class-openai-provider.php';
require_once __DIR__ . '/providers/class-anthropic-provider.php';
require_once __DIR__ . '/providers/class-gemini-provider.php';
require_once __DIR__ . '/providers/class-deepseek-provider.php';
require_once __DIR__ . '/providers/class-digispot-provider.php';
require_once __DIR__ . '/class-ai-key-store.php';
require_once __DIR__ . '/class-seo-skill-foundations.php';
require_once __DIR__ . '/prompts/class-prompt-registry.php';
require_once __DIR__ . '/prompts/class-site-context-assembler.php';
require_once __DIR__ . '/prompts/class-prompt-builder.php';
require_once __DIR__ . '/class-ai-actions.php';

class Digispot_AI_Manager {

    const OPT_SELECTED = 'digispot_ai_selected_provider'; // 'digispot'|'openai'|...
    const OPT_MODELS   = 'digispot_ai_provider_models';   // [ provider => model_id ]

    /** @var Digispot_AI_Manager|null */
    private static $instance = null;

    /** @var array<string, Digispot_AI_Provider> */
    private $providers = array();

    public static function instance(): Digispot_AI_Manager {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        foreach ( array(
            new Digispot_Managed_Provider(),
            new Digispot_OpenAI_Provider(),
            new Digispot_Anthropic_Provider(),
            new Digispot_Gemini_Provider(),
            new Digispot_DeepSeek_Provider(),
        ) as $p ) {
            $this->providers[ $p->id() ] = $p;
        }
    }

    /** @return array<string, Digispot_AI_Provider> */
    public function providers(): array {
        return $this->providers;
    }

    public function provider( string $id ): ?Digispot_AI_Provider {
        return $this->providers[ $id ] ?? null;
    }

    public function selected_provider(): string {
        return (string) get_option( self::OPT_SELECTED, '' );
    }

    public function set_selected_provider( string $id ): void {
        update_option( self::OPT_SELECTED, $id );
    }

    public function model_for( string $provider ): string {
        $p = $this->provider( $provider );
        if ( ! $p ) {
            return '';
        }
        $models = get_option( self::OPT_MODELS, array() );
        $stored = ( is_array( $models ) && ! empty( $models[ $provider ] ) ) ? (string) $models[ $provider ] : '';
        if ( '' !== $stored ) {
            foreach ( $p->models() as $m ) {
                if ( $m['id'] === $stored ) {
                    return $stored;
                }
            }
        }
        return $p->default_model();
    }

    public function set_model_for( string $provider, string $model ): void {
        $models = get_option( self::OPT_MODELS, array() );
        if ( ! is_array( $models ) ) {
            $models = array();
        }
        $models[ $provider ] = $model;
        update_option( self::OPT_MODELS, $models );
    }

    /**
     * Resolve the active route.
     *
     * @return array{provider:Digispot_AI_Provider, config:array, mode:string}|WP_Error
     */
    public function resolve_route() {
        $selected = $this->selected_provider();
        $digispot = $this->provider( 'digispot' );

        // Rule 1: Digispot connected + selected → managed.
        if ( 'digispot' === $selected && $digispot instanceof Digispot_Managed_Provider && $digispot->is_connected() ) {
            return array(
                'provider' => $digispot,
                'config'   => array( 'model' => 'managed' ),
                'mode'     => 'digispot',
            );
        }

        // Rule 2: BYOK selected with a key.
        if ( $selected && 'digispot' !== $selected ) {
            $p = $this->provider( $selected );
            if ( $p && Digispot_AI_Key_Store::has( $selected ) ) {
                return array(
                    'provider' => $p,
                    'config'   => array(
                        'api_key' => Digispot_AI_Key_Store::get( $selected ),
                        'model'   => $this->model_for( $selected ),
                    ),
                    'mode'     => 'byok',
                );
            }
        }

        return new WP_Error(
            'no_ai_route',
            __( 'No AI provider is configured. Choose a provider and add a key (or connect Digispot) in Settings → AI Provider.', 'digispot-ai' )
        );
    }

    /**
     * What the user can do about an AI failure: 'setup' | 'credits' | 'auth' | 'rate' |
     * 'forbidden' | 'other'. Sent as `error_kind` so the admin app picks the right banner
     * even when the message is translated. Our own errors map by code; provider messages
     * passed through verbatim (English) fall back to their text.
     *
     * @param WP_Error|string $error
     */
    public static function error_kind( $error ): string {
        $by_code = array(
            'no_ai_route'                   => 'setup',
            'unknown_provider'              => 'setup',
            'digispot_not_connected'        => 'setup',
            'digispot_no_key'               => 'setup',
            'digispot_credits'              => 'credits',
            'digispot_invalid_key'          => 'auth',
            'ai_invalid_key'                => 'auth',
            'digispot_ai_forbidden_freeform' => 'forbidden',
            'digispot_ai_forbidden_post'    => 'forbidden',
        );
        $message = $error;
        if ( is_wp_error( $error ) ) {
            $code = (string) $error->get_error_code();
            if ( isset( $by_code[ $code ] ) ) {
                return $by_code[ $code ];
            }
            $data   = $error->get_error_data();
            $status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
            if ( 402 === $status ) {
                return 'credits';
            }
            if ( 401 === $status || 403 === $status ) {
                return 'auth';
            }
            if ( 429 === $status || 529 === $status ) {
                return 'rate';
            }
            $message = $error->get_error_message();
        }
        $message = (string) $message;
        if ( preg_match( '/credits are exhausted|monthly ai action limit|ai action limit exceeded|insufficient_quota/i', $message ) ) {
            return 'credits';
        }
        if ( preg_match( '/key is no longer valid|key rejected|invalid api key|incorrect api key|did not accept this key|error \((401|403)\)/i', $message ) ) {
            return 'auth';
        }
        if ( preg_match( '/no ai provider|not configured|not connected/i', $message ) ) {
            return 'setup';
        }
        if ( preg_match( '/rate limit|overloaded|error \((429|529)\)|too many requests/i', $message ) ) {
            return 'rate';
        }
        return 'other';
    }

    public function is_configured(): bool {
        return ! is_wp_error( $this->resolve_route() );
    }

    /**
     * THE generic entrypoint. Run any action type through the active provider.
     *
     * Uses Digispot_Prompt_Builder when the action is in the Prompt Registry;
     * falls back to Digispot_AI_Actions for legacy-only keys.
     *
     * @param string $action_type One of Digispot_Prompt_Registry / Digispot_AI_Actions keys.
     * @param array  $context     Variables the builder expects.
     * @param array  $options     [ 'max_tokens' => int, 'temperature' => float, 'mode' => string, 'post_id' => int, 'language_post_id' => int (answer in this page's language) ].
     * @return string|WP_Error    Generated text (length-capped per action), or error.
     */
    public function run( string $action_type, array $context = array(), array $options = array() ) {
        $route = $this->resolve_route();
        if ( is_wp_error( $route ) ) {
            return $route;
        }

        $mode    = Digispot_Prompt_Registry::normalize_mode( $options['mode'] ?? Digispot_Prompt_Registry::infer_mode( $context ) );
        $post_id = isset( $options['post_id'] ) ? (int) $options['post_id'] : ( isset( $context['post_id'] ) ? (int) $context['post_id'] : null );

        $built = null;
        if ( Digispot_Prompt_Registry::has( $action_type ) ) {
            $builder = new Digispot_Prompt_Builder();
            $built   = $builder->build( $action_type, $mode, $context, $post_id );
            if ( is_wp_error( $built ) ) {
                return $built;
            }
            if ( ! empty( $built['skip_llm'] ) ) {
                return (string) ( $built['skip_value'] ?? '' );
            }
        } else {
            $action = Digispot_AI_Actions::get( $action_type );
            if ( ! $action ) {
                return new WP_Error( 'unknown_action', sprintf( /* translators: %s: action id */ __( 'Unknown AI action: %s', 'digispot-ai' ), $action_type ) );
            }
            $built = array(
                'system'      => $action['system'],
                'user'        => call_user_func( $action['build'], $context ),
                'action_type' => $action_type,
                'max_tokens'  => 0,
                'temperature' => 0.5,
                'max_chars'   => (int) ( $action['max_chars'] ?? 0 ),
            );
        }

        $language_line = Digispot_Multilingual::language_instruction( isset( $options['language_post_id'] ) ? (int) $options['language_post_id'] : (int) $post_id );
        $request       = array(
            'system'      => $built['system'] . ( '' !== $language_line ? "\n\n" . $language_line : '' ),
            'user'        => $built['user'],
            'action_type' => $built['action_type'] ?? $action_type,
        );
        if ( ! empty( $options['max_tokens'] ) ) {
            $request['max_tokens'] = (int) $options['max_tokens'];
        } elseif ( ! empty( $built['max_tokens'] ) ) {
            $request['max_tokens'] = (int) $built['max_tokens'];
        }
        if ( isset( $options['temperature'] ) ) {
            $request['temperature'] = (float) $options['temperature'];
        } elseif ( isset( $built['temperature'] ) ) {
            $request['temperature'] = (float) $built['temperature'];
        }

        $result = $route['provider']->make_request( $route['config'], $request );
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        $result = trim( $result, " \t\n\r\0\x0B\"'" );
        if ( '' === $result ) {
            return new WP_Error( 'digispot_ai_empty', __( 'The AI returned an empty answer. Nothing was changed.', 'digispot-ai' ) );
        }
        $max_chars = (int) ( $built['max_chars'] ?? 0 );
        if ( $max_chars > 0 ) {
            $result = Digispot_AI_Actions::cap( $result, $max_chars );
        }
        return $result;
    }

    /** Validate a provider's key (BYOK) or connection (Digispot). */
    public function validate( string $provider, string $api_key, string $model = '' ) {
        $p = $this->provider( $provider );
        if ( ! $p ) {
            return new WP_Error( 'unknown_provider', sprintf( /* translators: %s: provider id */ __( 'Unknown provider: %s', 'digispot-ai' ), $provider ) );
        }
        return $p->validate_key( $api_key, $model );
    }
}
