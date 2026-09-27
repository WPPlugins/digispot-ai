<?php
/**
 * AI Configuration Manager
 *
 * Secure management of DigiSpot AI API keys and server configuration
 * - Encrypted API key storage
 * - Server URL configuration
 * - Connection validation
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/ai-services
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_AI_Config_Manager {

    /**
     * Default DigiSpot AI server URL
     */
    const DEFAULT_SERVER_URL = 'https://api.digispot.ai/v1';

    /**
     * Get encryption key (never written to disk by the plugin).
     *
     * Priority:
     * 1. WordPress AUTH_KEY constant (wp-config.php)
     * 2. wp_salt('auth') — core generates and persists a per-site secret when
     *    the constant is missing, so no plugin-managed key file is needed.
     */
    private function get_encryption_key() {
        if (defined('AUTH_KEY') && !empty(AUTH_KEY)) {
            return substr(hash('sha256', AUTH_KEY), 0, 32);
        }

        return substr(hash('sha256', wp_salt('auth')), 0, 32);
    }

    /**
     * Encrypt value
     *
     * @param string $value Value to encrypt
     * @return string Encrypted value (base64 encoded)
     */
    private function encrypt($value) {
        if (empty($value)) {
            return '';
        }

        $key = $this->get_encryption_key();
        $iv = random_bytes(16); // Initialization vector

        $encrypted = openssl_encrypt(
            $value,
            'AES-256-CBC',
            $key,
            OPENSSL_RAW_DATA,
            $iv
        );

        if ($encrypted === false) {
            Digispot_Logger::error( 'DigiSpot AI: Encryption failed' );
            return '';
        }

        // Combine IV + encrypted data (both needed for decryption)
        return base64_encode($iv . $encrypted);
    }

    /**
     * Decrypt value
     *
     * @param string $encrypted_value Encrypted value (base64 encoded)
     * @return string Decrypted value
     */
    private function decrypt($encrypted_value) {
        if (empty($encrypted_value)) {
            return '';
        }

        $key = $this->get_encryption_key();
        $data = base64_decode($encrypted_value);

        if ($data === false || strlen($data) < 16) {
            Digispot_Logger::warning( 'DigiSpot AI: Invalid encrypted data' );
            return '';
        }

        // Extract IV (first 16 bytes)
        $iv = substr($data, 0, 16);
        $encrypted = substr($data, 16);

        $decrypted = openssl_decrypt(
            $encrypted,
            'AES-256-CBC',
            $key,
            OPENSSL_RAW_DATA,
            $iv
        );

        if ($decrypted === false) {
            Digispot_Logger::error( 'DigiSpot AI: Decryption failed' );
            return '';
        }

        return $decrypted;
    }

    /**
     * Save DigiSpot AI API key (encrypted)
     *
     * @param string $api_key API key to save
     * @return bool Success
     */
    public function save_api_key($api_key) {
        if (empty($api_key)) {
            return false;
        }

        $encrypted = $this->encrypt($api_key);

        if (empty($encrypted)) {
            return false;
        }

        update_option('digispot_ai_api_key_encrypted', $encrypted, false);

        // Clear old unencrypted version if exists
        delete_option('digispot_ai_api_key');
        delete_option('digispot_openai_api_key');

        return true;
    }

    /**
     * Get DigiSpot AI API key (decrypted)
     *
     * @return string API key
     */
    public function get_api_key() {
        // Try encrypted version first
        $encrypted = get_option('digispot_ai_api_key_encrypted', '');

        if (!empty($encrypted)) {
            return $this->decrypt($encrypted);
        }

        // Fallback to old unencrypted versions for migration
        $old_key = get_option('digispot_ai_api_key', '');

        if (empty($old_key)) {
            $old_key = get_option('digispot_openai_api_key', '');
        }

        if (!empty($old_key)) {
            // Migrate to encrypted version
            $this->save_api_key($old_key);
            return $old_key;
        }

        // Check wp-config.php constant
        if (defined('DIGISPOT_AI_API_KEY') && !empty(DIGISPOT_AI_API_KEY)) {
            return DIGISPOT_AI_API_KEY;
        }

        return '';
    }

    /**
     * Delete API key
     *
     * @return bool Success
     */
    public function delete_api_key() {
        delete_option('digispot_ai_api_key_encrypted');
        delete_option('digispot_ai_api_key');
        delete_option('digispot_openai_api_key');
        return true;
    }

    /**
     * Save DigiSpot AI server URL
     *
     * @param string $url Server URL
     * @return bool Success
     */
    public function save_server_url($url) {
        $url = esc_url_raw($url);

        if (empty($url)) {
            return false;
        }

        // Remove trailing slash
        $url = rtrim($url, '/');

        update_option('digispot_ai_server_url', $url);
        return true;
    }

    /**
     * Get DigiSpot AI server URL
     *
     * @return string Server URL
     */
    public function get_server_url() {
        $url = get_option('digispot_ai_server_url', self::DEFAULT_SERVER_URL);

        // Fallback to default if empty
        if (empty($url)) {
            $url = self::DEFAULT_SERVER_URL;
        }

        return rtrim($url, '/');
    }

    /**
     * Validate API key by testing connection
     *
     * @param string $api_key    API key to test
     * @param string $server_url Server URL to test
     * @return array Result with 'valid' boolean and optional 'error'
     */
    public function validate_api_key($api_key, $server_url = '') {
        if (empty($api_key)) {
            return array(
                'valid' => false,
                'error' => 'API key is required',
            );
        }

        if (empty($server_url)) {
            $server_url = $this->get_server_url();
        }

        // Make test request to /validate endpoint
        $response = wp_remote_post($server_url . '/validate', array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_key,
                'Content-Type'  => 'application/json',
            ),
            'timeout' => 10,
            'body'    => json_encode(array('test' => true)),
        ));

        if (is_wp_error($response)) {
            return array(
                'valid' => false,
                'error' => 'Connection failed: ' . $response->get_error_message(),
            );
        }

        $status_code = wp_remote_retrieve_response_code($response);

        if ($status_code === 200) {
            return array(
                'valid'   => true,
                'message' => 'API key is valid',
            );
        }

        if ($status_code === 401) {
            return array(
                'valid' => false,
                'error' => 'Invalid API key',
            );
        }

        return array(
            'valid' => false,
            'error' => 'Server returned status: ' . $status_code,
        );
    }

    /**
     * Get all configuration
     *
     * @return array Configuration
     */
    public function get_config() {
        return array(
            'api_key'    => $this->get_api_key(),
            'server_url' => $this->get_server_url(),
            'has_key'    => !empty($this->get_api_key()),
        );
    }

    /**
     * Check if API is configured
     *
     * @return bool True if API key and server URL are set
     */
    public function is_configured() {
        $api_key = $this->get_api_key();
        return !empty($api_key);
    }
}
