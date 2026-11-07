<?php
/**
 * Optional abstract base providing sane defaults for Digispot modules.
 * Concrete modules may extend this and override only what they need.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

abstract class Digispot_Module_Base implements Digispot_Module {

    public function category(): string {
        return 'Other';
    }

    public function icon(): string {
        return 'puzzle';
    }

    public function default_enabled(): bool {
        return true;
    }

    public function can_disable(): bool {
        return true;
    }

    public function requires(): string {
        return '';
    }

    public function dependencies(): array {
        return array();
    }

    /**
     * Slug of the add-on that provides this module ('' = built into this plugin).
     * Pro modules return Digispot_Addons::PRO_SLUG; the Modules screen shows them locked
     * with "Get Pro" until that add-on is registered.
     */
    public function addon(): string {
        return '';
    }

    /** App path where this module is configured ('' = Settings → Modules only). */
    public function path(): string {
        return '';
    }
}
