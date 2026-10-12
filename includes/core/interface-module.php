<?php
/**
 * Digispot Module contract.
 *
 * Every toggleable feature implements this interface and self-registers on the
 * `digispot_register_modules` action. The registry decides whether to boot it
 * based on persisted enabled-state in the `digispot_enabled_modules` option.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

interface Digispot_Module {

    /** Unique machine id, e.g. 'redirects'. */
    public function id(): string;

    /** Human-readable label. */
    public function name(): string;

    /** One-line description for the Modules UI. */
    public function description(): string;

    /** UI grouping: Core | Analysis | Google | Content | Technical | Local. */
    public function category(): string;

    /** lucide-react icon name for the Modules UI (e.g. 'puzzle'). */
    public function icon(): string;

    /** Whether this module is on by default when no preference is stored. */
    public function default_enabled(): bool;

    /** Whether the user is allowed to disable it (false for always-on core). */
    public function can_disable(): bool;

    /**
     * Access tier (see Digispot_Access): '' free, 'account' needs a Digispot AI account,
     * 'credits:<pool>' spends from that Digispot AI Cloud pool. Any non-free module stays
     * off until an account is connected; credits are enforced by the cloud per action.
     */
    public function requires(): string;

    /** Module ids this module depends on (must be enabled too). */
    public function dependencies(): array;

    /** Wire hooks / REST routes. Called ONLY when the module is enabled. */
    public function register(): void;
}
