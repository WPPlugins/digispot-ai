<?php
/**
 * Abstract AI Action Base Class
 *
 * All AI actions must extend this class and implement abstract methods.
 * Provides consistent interface and validation for all AI operations.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/ai-services
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai-services/class-ai-client.php';

abstract class Digispot_AI_Action {

    protected $client;

    public function __construct() {
        $this->client = new Digispot_AI_Client();
    }

    /**
     * Get action name (endpoint path)
     *
     * Example: 'page-generator', 'rephrase', 'rewrite-heading'
     *
     * @return string Action name
     */
    abstract public function get_action_name();

    /**
     * Get action description
     *
     * @return string Description
     */
    abstract public function get_description();

    /**
     * Validate input payload
     *
     * @param array $payload Input data
     * @return array Result with 'valid' boolean and optional 'error'
     */
    abstract public function validate_input($payload);

    /**
     * Build request payload for DigiSpot AI server
     *
     * @param array $input User input
     * @return array Payload for API request
     */
    abstract public function build_payload($input);

    /**
     * Parse response from DigiSpot AI server
     *
     * @param array $response API response
     * @return array Parsed data
     */
    abstract public function parse_response($response);

    /**
     * Execute action
     *
     * @param array $input   User input
     * @param array $options Request options (cache, timeout, etc.)
     * @return array Result with 'success' boolean and 'data' or 'error'
     */
    public function execute($input, $options = array()) {
        // Validate input
        $validation = $this->validate_input($input);
        if (!$validation['valid']) {
            return array(
                'success' => false,
                'error'   => $validation['error'] ?? 'Invalid input',
                'code'    => 'invalid_input',
            );
        }

        // Build payload
        try {
            $payload = $this->build_payload($input);
        } catch (Exception $e) {
            return array(
                'success' => false,
                'error'   => 'Failed to build request: ' . $e->getMessage(),
                'code'    => 'build_error',
            );
        }

        // Make AI request
        $response = $this->client->request(
            $this->get_action_name(),
            $payload,
            $options
        );

        if (!$response['success']) {
            return $response;
        }

        // Parse response
        try {
            $parsed = $this->parse_response($response['data']);
        } catch (Exception $e) {
            return array(
                'success' => false,
                'error'   => 'Failed to parse response: ' . $e->getMessage(),
                'code'    => 'parse_error',
            );
        }

        return array(
            'success'  => true,
            'data'     => $parsed,
            'cached'   => $response['cached'] ?? false,
            'duration' => $response['duration'] ?? 0,
        );
    }

    /**
     * Get action metadata
     *
     * @return array Action metadata
     */
    public function get_metadata() {
        return array(
            'name'        => $this->get_action_name(),
            'description' => $this->get_description(),
            'class'       => get_class($this),
        );
    }
}
