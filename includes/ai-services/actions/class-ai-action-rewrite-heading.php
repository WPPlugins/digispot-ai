<?php
/**
 * AI Action: Rewrite Heading
 *
 * Rewrite a heading to be more SEO-friendly and engaging
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/ai-services/actions
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai-services/abstract-class-ai-action.php';

class Digispot_AI_Action_Rewrite_Heading extends Digispot_AI_Action {

    public function get_action_name() {
        return 'rewrite-heading';
    }

    public function get_description() {
        return 'Rewrite a heading to be more SEO-friendly and engaging';
    }

    public function validate_input($payload) {
        if (empty($payload['heading'])) {
            return array(
                'valid' => false,
                'error' => 'Heading is required',
            );
        }

        if (strlen($payload['heading']) > 200) {
            return array(
                'valid' => false,
                'error' => 'Heading too long (maximum 200 characters)',
            );
        }

        return array('valid' => true);
    }

    public function build_payload($input) {
        return array(
            'heading'     => sanitize_text_field($input['heading']),
            'context'     => sanitize_textarea_field($input['context'] ?? ''), // Surrounding content
            'keyword'     => sanitize_text_field($input['keyword'] ?? ''), // Target keyword
            'max_length'  => (int) ($input['max_length'] ?? 60),
            'variations'  => (int) ($input['variations'] ?? 3), // Number of alternatives
        );
    }

    public function parse_response($response) {
        return array(
            'original'    => $response['original'] ?? '',
            'suggestions' => $response['suggestions'] ?? array(),
            'recommended' => $response['recommended'] ?? '',
            'scores'      => $response['scores'] ?? array(), // SEO scores for each suggestion
        );
    }
}
