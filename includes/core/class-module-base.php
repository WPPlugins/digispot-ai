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
}
