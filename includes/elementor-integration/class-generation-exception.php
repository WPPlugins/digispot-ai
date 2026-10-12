<?php
/**
 * Typed exception for the AI page generation pipeline.
 *
 * Every failure inside the generator is expressed as one of these so the REST
 * layer can tell the user which stage broke and what to do next, instead of
 * surfacing a raw provider string.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/elementor-integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Generation_Exception extends Exception {

    /**
     * Pipeline stages. Used for logging and for deciding whether a partial
     * page can still be saved.
     */
    const STAGE_INTENT   = 'intent';
    const STAGE_OUTLINE  = 'outline';
    const STAGE_CONTENT  = 'content';
    const STAGE_ASSEMBLE = 'assemble';
    const STAGE_PERSIST  = 'persist';

    /**
     * Machine-readable failure codes.
     */
    const CODE_NOT_CONFIGURED   = 'not_configured';
    const CODE_PROVIDER_ERROR   = 'provider_error';
    const CODE_INVALID_JSON     = 'invalid_json';
    const CODE_EMPTY_RESPONSE   = 'empty_response';
    const CODE_BUDGET_EXHAUSTED = 'budget_exhausted';
    const CODE_NO_TEMPLATE      = 'no_template';
    const CODE_NO_SCHEMA        = 'no_schema';
    const CODE_VALIDATION       = 'validation_failed';

    /** @var string */
    private $stage;

    /** @var string */
    private $failure_code;

    /** @var string */
    private $user_message;

    /** @var string */
    private $detail;

    /** @var bool */
    private $retryable;

    /**
     * @param string $stage        One of the STAGE_* constants.
     * @param string $code         One of the CODE_* constants.
     * @param string $user_message Message shown to the user. Must state a next step.
     * @param string $detail       Technical detail for the log, never shown verbatim.
     * @param bool   $retryable    Whether re-running the same request could succeed.
     */
    public function __construct($stage, $code, $user_message, $detail = '', $retryable = false) {
        // Escaped once, here, rather than at every throw site: the message
        // travels to the browser through the REST error body, and parts of it
        // (widget ids, provider text) are not fully under our control.
        // esc_html() leaves plain sentences untouched, so the
        // /not configured|api key/i contract in PageGenerator.tsx still matches.
        $user_message = esc_html($user_message);

        // The user-facing message is the exception message so existing
        // `catch (Exception $e) { $e->getMessage(); }` callers keep working
        // and keep matching the PageGenerator.tsx error regexes.
        parent::__construct($user_message);

        $this->stage        = $stage;
        $this->failure_code = $code;
        $this->user_message = $user_message;
        $this->detail       = $detail;
        $this->retryable    = (bool) $retryable;
    }

    public function get_stage() {
        return $this->stage;
    }

    /**
     * Note: named get_failure_code() rather than get_code() because Exception
     * already exposes a final getCode().
     */
    public function get_failure_code() {
        return $this->failure_code;
    }

    public function get_user_message() {
        return $this->user_message;
    }

    public function get_detail() {
        return $this->detail;
    }

    public function is_retryable() {
        return $this->retryable;
    }

    /**
     * Structured form for Digispot_Logger context.
     */
    public function to_log_context() {
        return array(
            'stage'     => $this->stage,
            'code'      => $this->failure_code,
            'detail'    => $this->detail,
            'retryable' => $this->retryable,
        );
    }

    // ---- Named constructors ------------------------------------------------

    /**
     * No AI provider configured.
     *
     * CONTRACT: src/pages/PageGenerator.tsx matches /not configured|api key/i
     * against this message to render the "add your key" call to action.
     * Do not reword without updating that check.
     */
    public static function not_configured($stage = self::STAGE_INTENT) {
        return new self(
            $stage,
            self::CODE_NOT_CONFIGURED,
            __( 'DigiSpot AI not configured. Please add your API key in Settings, then run the generator again.', 'digispot-ai' ),
            'Digispot_AI_Manager::is_configured() returned false',
            false
        );
    }

    public static function provider_error($stage, $detail, $widget = '') {
        $message = $widget
            /* translators: %s: page section name */
            ? sprintf( __( 'The AI provider returned an error while writing the %s section. Check your provider status in Settings, then try again.', 'digispot-ai' ), $widget )
            : __( 'The AI provider returned an error. Check your provider status in Settings, then try again.', 'digispot-ai' );
        return new self(
            $stage,
            self::CODE_PROVIDER_ERROR,
            $message,
            $detail,
            true
        );
    }

    public static function invalid_json($stage, $detail, $widget = '') {
        $message = $widget
            /* translators: %s: page section name */
            ? sprintf( __( 'The AI returned malformed content for the %s section. The rest of the page was saved as a draft — open it in Elementor and regenerate that section.', 'digispot-ai' ), $widget )
            : __( 'The AI returned malformed content for this page. The rest of the page was saved as a draft — open it in Elementor and regenerate that section.', 'digispot-ai' );
        return new self(
            $stage,
            self::CODE_INVALID_JSON,
            $message,
            $detail,
            true
        );
    }

    public static function empty_response($stage, $widget = '') {
        $message = $widget
            /* translators: %s: page section name */
            ? sprintf( __( 'The AI returned nothing for the %s section. This usually means the provider timed out — try again, or switch provider in Settings.', 'digispot-ai' ), $widget )
            : __( 'The AI returned nothing for this page. This usually means the provider timed out — try again, or switch provider in Settings.', 'digispot-ai' );
        return new self(
            $stage,
            self::CODE_EMPTY_RESPONSE,
            $message,
            'empty provider response',
            true
        );
    }

    public static function budget_exhausted($stage, $elapsed_ms, $budget_ms) {
        return new self(
            $stage,
            self::CODE_BUDGET_EXHAUSTED,
            __( 'Generation ran out of time before every section was written. The finished sections were saved as a draft — open it in Elementor and add the rest.', 'digispot-ai' ),
            sprintf('elapsed %dms of %dms budget', $elapsed_ms, $budget_ms),
            true
        );
    }

    public static function no_template($widget) {
        return new self(
            self::STAGE_ASSEMBLE,
            self::CODE_NO_TEMPLATE,
            /* translators: %s: page section name */
            sprintf( __( 'The \'%s\' block has no layout template yet, so it was skipped. Add that section manually in Elementor.', 'digispot-ai' ), $widget ),
            "missing widgets/{$widget}.json",
            false
        );
    }

    public static function no_schema($widget) {
        return new self(
            self::STAGE_CONTENT,
            self::CODE_NO_SCHEMA,
            /* translators: %s: page section name */
            sprintf( __( 'The \'%s\' block has no content definition yet, so it was skipped. Add that section manually in Elementor.', 'digispot-ai' ), $widget ),
            "no schema registered for {$widget}",
            false
        );
    }

    public static function validation_failed($widget, $errors) {
        $detail = is_array($errors) ? implode('; ', $errors) : (string) $errors;
        return new self(
            self::STAGE_CONTENT,
            self::CODE_VALIDATION,
            /* translators: %s: page section name */
            sprintf( __( 'The AI copy for the %s section did not fit the layout, so it was skipped. Open the draft in Elementor and regenerate that section.', 'digispot-ai' ), $widget ),
            $detail,
            true
        );
    }
}
