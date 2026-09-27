<?php
/**
 * AI Action: Rephrase
 *
 * Rephrase a paragraph while maintaining original meaning
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/ai-services/actions
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai-services/abstract-class-ai-action.php';

class Digispot_AI_Action_Rephrase extends Digispot_AI_Action {

    public function get_action_name() {
        return 'rephrase';
    }

    public function get_description() {
        return 'Rephrase a paragraph while maintaining the original meaning';
    }

    public function validate_input($payload) {
        if (empty($payload['text'])) {
            return array(
                'valid' => false,
                'error' => 'Text is required',
            );
        }

        if (strlen($payload['text']) > 5000) {
            return array(
                'valid' => false,
                'error' => 'Text too long (maximum 5000 characters)',
            );
        }

        if (strlen($payload['text']) < 10) {
            return array(
                'valid' => false,
                'error' => 'Text too short (minimum 10 characters)',
            );
        }

        return array('valid' => true);
    }

    public function build_payload($input) {
        return array(
            'text'  => sanitize_textarea_field($input['text']),
            'style' => sanitize_text_field($input['style'] ?? 'professional'), // professional, casual, formal
            'tone'  => sanitize_text_field($input['tone'] ?? 'neutral'), // neutral, friendly, authoritative
        );
    }

    public function parse_response($response) {
        return array(
            'original'      => $response['original'] ?? '',
            'rephrased'     => $response['rephrased'] ?? '',
            'changes_count' => $response['changes_count'] ?? 0,
            'confidence'    => $response['confidence'] ?? 100,
        );
    }
}
