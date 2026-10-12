<?php
/**
 * Duration windows for Google performance data.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services/queries
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The one list of duration windows every Google endpoint accepts.
 * The UI offers 7d/30d/60d/90d; 14d stays accepted for older callers.
 */
class Digispot_Google_Window {

    const DAYS = array('7d' => 7, '14d' => 14, '30d' => 30, '60d' => 60, '90d' => 90);

    /** @return string[] */
    public static function keys() {
        return array_keys(self::DAYS);
    }

    public static function is_valid($window) {
        return is_string($window) && isset(self::DAYS[$window]);
    }

    public static function days($window, $fallback = 7) {
        return self::is_valid($window) ? self::DAYS[$window] : (int) $fallback;
    }

    /** REST arg definition for a `window` parameter. */
    public static function rest_arg($default = '7d') {
        return array('default' => $default, 'type' => 'string', 'enum' => self::keys());
    }
}
