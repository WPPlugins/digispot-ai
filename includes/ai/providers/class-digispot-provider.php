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

require_once dirname( __DIR__, 2 ) . '/cloud/class-digispot-cloud-client.php';

class Digispot_Managed_Provider extends Digispot_AI_Provider_Base {
    /** Action codes digispot-server runs VERBATIM (AIActionType, PromptMode.VERBATIM). */
    const VERBATIM_ACTIONS = array( 'meta_title', 'meta_description', 'focus_keyword', 'h1', 'og_title', 'twitter_title', 'content_analyze', 'custom' );


    /** Relative to Digispot_Cloud_Client::base_url() (honours DIGISPOT_CLOUD_BASE_URL). */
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
        return Digispot_AI_Key_Store::get_managed(); // DIGISPOT_EXT_KEY constant still wins.
    }

    /** Connected when a managed key is saved, or when the Cloud connection's token can stand in. */
    public function is_connected(): bool {
        return '' !== $this->token() || ( new Digispot_Cloud_Client() )->is_connected();
    }

    public function make_request( array $config, array $request ) {
        $token = ! empty( $config['api_key'] ) ? (string) $config['api_key'] : $this->token();
        if ( '' === $token ) {
            $token = ( new Digispot_Cloud_Client() )->get_token(); // Settings → Cloud token stands in.
        }
        if ( '' === $token ) {
            return new WP_Error( 'digispot_not_connected', __( 'Digispot AI is not connected. Add your account key in Settings → AI Provider.', 'digispot-ai' ) );
        }

        $system  = (string) ( $request['system'] ?? '' );
        $user    = (string) ( $request['user'] ?? '' );

        // digispot-server runs every WordPress action code (meta_title, custom, …) as VERBATIM:
        // it sends `content` to the model unchanged and ignores `context`. So the SEO system
        // instructions must travel inside `content`, or the model never sees them.
        $content = '' !== $system && '' !== $user
            ? "{$system}\n\n---\n\n{$user}"
            : ( '' !== $user ? $user : $system );
        // Only VERBATIM codes reach the model unchanged; any other code is wrapped in a generic
        // server template that buries these instructions (page_schema_fields, the old `analyze`
        // default). Send those as `custom` and keep the real name in `feature` for usage. Pro's
        // competitor-* tasks keep their codes: the desktop app relays them the same way.
        $action = (string) ( $request['action_type'] ?? '' );
        $keep   = in_array( $action, self::VERBATIM_ACTIONS, true ) || 0 === strpos( $action, 'competitor-' );
        $body   = array(
            'actionType' => $keep ? $action : 'custom',
            'content'    => $content,
            'context'    => '',
        );
        if ( '' !== $action && $body['actionType'] !== $action ) {
            $body['feature'] = $action;
        }
        if ( isset( $request['temperature'] ) ) {
            $body['temperature'] = (float) $request['temperature'];
        }
        if ( ! empty( $request['max_tokens'] ) ) {
            $body['maxTokens'] = (int) $request['max_tokens'];
        }

        // All platform traffic goes through the shared client (auth header, client
        // identification, TLS policy, timeouts) — never a bare wp_remote_post here.
        $client = new Digispot_Cloud_Client();
        $res    = $client->post( self::ACTION_PATH, $body, array( 'token' => $token, 'timeout' => Digispot_AI_Provider_Base::TIMEOUT ) );

        if ( empty( $res['ok'] ) ) {
            switch ( $res['code'] ) {
                case 'transport_error':
                    return new WP_Error( 'digispot_http_error', sprintf( /* translators: %s: error detail */ __( 'Network error reaching Digispot AI: %s', 'digispot-ai' ), $res['error'] ) );
                case 'rate_limited':
                    // The server answers a spent monthly allowance with 429 + success:false too.
                    if ( is_array( $res['data'] ?? null ) && array_key_exists( 'aiActionsRemaining', $res['data'] ) && (int) $res['data']['aiActionsRemaining'] <= 0 ) {
                        return new WP_Error( 'digispot_credits', __( 'Digispot AI credits are exhausted. Upgrade your plan or switch to a configured provider in Settings → AI Provider.', 'digispot-ai' ), array( 'status' => 402 ) );
                    }
                    // Otherwise 429 is "too many at once", not an empty balance.
                    return new WP_Error( 'digispot_rate_limited', __( 'Digispot AI is busy right now (too many requests at once). Wait a minute and try again.', 'digispot-ai' ), array( 'status' => 429 ) );
                case 'unauthorized':
                    return new WP_Error( 'digispot_invalid_key', __( 'Digispot AI key is no longer valid. Reconnect your account in Settings → AI Provider.', 'digispot-ai' ) );
                default:
                    if ( 402 === (int) ( $res['status'] ?? 0 ) ) {
                        return new WP_Error( 'digispot_credits', __( 'Digispot AI credits are exhausted. Upgrade your plan or switch to a configured provider in Settings → AI Provider.', 'digispot-ai' ), array( 'status' => 402 ) );
                    }
                    return new WP_Error( 'digispot_api_error', sprintf( /* translators: %s: error detail */ __( 'Digispot AI request failed: %s', 'digispot-ai' ), $res['error'] ) );
            }
        }

        delete_transient( 'digispot_ai_managed_usage' ); // one action spent (or attempted)
        $data = is_array( $res['data'] ) ? $res['data'] : array();
        if ( empty( $data['success'] ) ) {
            return new WP_Error( 'digispot_action_failed', $data['error'] ?? 'AI action failed.' );
        }

        $value = trim( (string) ( $data['result'] ?? '' ) );
        if ( '' === $value ) {
            return new WP_Error( 'digispot_ai_empty', __( 'The AI returned an empty answer. Nothing was changed.', 'digispot-ai' ) );
        }
        return $value;
    }

    public function validate_key( string $api_key, string $model = '' ) {
        // Validate against the free auth endpoint — an AI "ping" would spend one of
        // the account's monthly AI actions every time someone clicks Test.
        if ( '' === $api_key ) {
            return new WP_Error( 'digispot_no_key', __( 'No Digispot account key provided.', 'digispot-ai' ) );
        }
        $res = ( new Digispot_Cloud_Client() )->post( '/api/v1/extension/auth/validate', array(), array( 'token' => $api_key, 'timeout' => 15 ) );
        if ( ! empty( $res['ok'] ) && true === $res['data'] ) {
            return true;
        }
        if ( 'transport_error' === ( $res['code'] ?? '' ) ) {
            return new WP_Error( 'digispot_http_error', sprintf( /* translators: %s: error detail */ __( 'Could not reach Digispot: %s', 'digispot-ai' ), $res['error'] ) );
        }
        return new WP_Error( 'digispot_invalid_key', __( 'Digispot did not accept this key. Create a new one in Digispot → Chrome extension & WordPress.', 'digispot-ai' ) );
    }

    /**
     * Managed-AI usage for this account (free, cached 5 minutes). Null when unknown.
     *
     * @return array{plan:string,used:int,limit:int,remaining:int}|null
     */
    public function usage() {
        $cached = get_transient( 'digispot_ai_managed_usage' );
        if ( is_array( $cached ) ) {
            return $cached;
        }
        $client = new Digispot_Cloud_Client();
        if ( ! $client->is_connected() ) {
            return null;
        }
        $res = $client->get( '/api/v1/extension/usage', array(), array( 'token' => $this->token() ?: $client->get_token(), 'timeout' => 10 ) );
        if ( empty( $res['ok'] ) || ! is_array( $res['data'] ) || ! isset( $res['data']['aiActionsLimit'] ) ) {
            return null;
        }
        $d   = $res['data'];
        $out = array(
            'plan'      => (string) ( $d['planCode'] ?? '' ),
            'used'      => (int) ( $d['aiActionsUsed'] ?? 0 ),
            'limit'     => (int) $d['aiActionsLimit'],
            'remaining' => (int) ( $d['aiActionsRemaining'] ?? max( 0, (int) $d['aiActionsLimit'] - (int) ( $d['aiActionsUsed'] ?? 0 ) ) ),
        );
        set_transient( 'digispot_ai_managed_usage', $out, 5 * MINUTE_IN_SECONDS );
        return $out;
    }
}
