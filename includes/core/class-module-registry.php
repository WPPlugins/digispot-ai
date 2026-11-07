<?php
/**
 * Digispot Module Registry.
 *
 * Central registry that holds all feature modules, persists their enabled
 * state, and boots the enabled ones in dependency order. This is the seam that
 * decomposes the historical monolith into independently toggleable features.
 *
 * Enabled-state lives in the `digispot_enabled_modules` option as
 * [ module_id => bool ]. A missing key falls back to the module's
 * default_enabled().
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Module_Registry {

    const OPTION = 'digispot_enabled_modules';

    /** @var Digispot_Module_Registry|null */
    private static $instance = null;

    /** @var array<string, Digispot_Module> */
    private $modules = array();

    /** @var array<string, bool>|null cached enabled map */
    private $enabled_map = null;

    public static function instance(): Digispot_Module_Registry {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {}

    /**
     * Register a module. Last registration for a given id wins — that is how an
     * add-on replaces the locked stub of a Pro module with the real one.
     */
    public function register_module( Digispot_Module $module ): void {
        $this->modules[ $module->id() ] = $module;
    }

    /** Remove a module from this request's registry (tests; an add-on going dormant). */
    public function unregister_module( string $id ): void {
        unset( $this->modules[ $id ] );
    }

    /** @return array<string, Digispot_Module> */
    public function get_modules(): array {
        return $this->modules;
    }

    public function get_module( string $id ): ?Digispot_Module {
        return $this->modules[ $id ] ?? null;
    }

    /**
     * Whether a module is enabled (stored preference, else its default).
     */
    public function is_enabled( string $id ): bool {
        $map    = $this->enabled_map();
        $module = $this->modules[ $id ] ?? null;

        if ( $module && ! $module->can_disable() ) {
            return true; // core modules are always on.
        }
        if ( $module && $this->is_locked( $module ) ) {
            return false; // stored preference returns once the requirement is met.
        }
        if ( array_key_exists( $id, $map ) ) {
            return (bool) $map[ $id ];
        }
        return $module ? $module->default_enabled() : false;
    }

    /**
     * Persist a module's enabled state. Returns WP_Error on invalid transition.
     *
     * @return true|WP_Error
     */
    public function set_enabled( string $id, bool $enabled ) {
        $module = $this->modules[ $id ] ?? null;
        if ( ! $module ) {
            return new WP_Error( 'unknown_module', sprintf( /* translators: %s: id */ __( 'Unknown module: %s', 'digispot-ai' ), $id ) );
        }
        if ( ! $enabled && ! $module->can_disable() ) {
            return new WP_Error( 'cannot_disable', sprintf( /* translators: %s: id */ __( 'Module %s cannot be disabled.', 'digispot-ai' ), $id ) );
        }

        if ( $enabled && $this->is_locked( $module ) ) {
            return Digispot_Access::error( Digispot_Access::PRO === $module->requires() ? 'needs_pro' : 'needs_account' );
        }

        if ( $enabled ) {
            // All dependencies must be (or become) enabled.
            $missing = array();
            foreach ( $module->dependencies() as $dep ) {
                if ( ! $this->is_enabled( $dep ) ) {
                    $missing[] = $dep;
                }
            }
            if ( $missing ) {
                return new WP_Error(
                    'missing_dependencies',
                    sprintf( /* translators: %s: missing */ __( 'Enable required modules first: %s', 'digispot-ai' ), implode( ', ', $missing ) ),
                    array( 'missing' => $missing )
                );
            }
        } else {
            // Block disabling if an enabled module depends on this one.
            $blockers = array();
            foreach ( $this->modules as $other ) {
                if ( $other->id() === $id ) {
                    continue;
                }
                if ( $this->is_enabled( $other->id() ) && in_array( $id, $other->dependencies(), true ) ) {
                    $blockers[] = $other->id();
                }
            }
            if ( $blockers ) {
                return new WP_Error(
                    'has_dependents',
                    sprintf( /* translators: %s: blockers */ __( 'Disable dependent modules first: %s', 'digispot-ai' ), implode( ', ', $blockers ) ),
                    array( 'blockers' => $blockers )
                );
            }
        }

        $map         = $this->enabled_map();
        $map[ $id ]  = $enabled;
        update_option( self::OPTION, $map );
        $this->enabled_map = $map;
        /**
         * A module was switched on or off (Settings → Modules, setup, cards).
         *
         * @param string $id      Module id.
         * @param bool   $enabled New state.
         */
        do_action( 'digispot_module_toggled', $id, $enabled );
        return true;
    }

    /**
     * Boot all enabled modules in dependency order. Modules whose dependencies
     * are not all enabled are skipped (logged), never fatal.
     */
    public function boot(): void {
        $ordered = $this->topological_order();
        foreach ( $ordered as $module ) {
            if ( ! $this->is_enabled( $module->id() ) ) {
                continue;
            }
            $deps_ok = true;
            foreach ( $module->dependencies() as $dep ) {
                if ( ! $this->is_enabled( $dep ) ) {
                    $deps_ok = false;
                    break;
                }
            }
            if ( ! $deps_ok ) {
                continue;
            }
            $module->register();
        }
    }

    /**
     * Serialize registry for the Modules REST endpoint / UI.
     *
     * @return array<int, array<string, mixed>>
     */
    public function to_array(): array {
        $out = array();
        foreach ( $this->modules as $module ) {
            $out[] = array(
                'id'              => $module->id(),
                'name'            => $module->name(),
                'description'     => $module->description(),
                'category'        => $module->category(),
                'icon'            => $module->icon(),
                'enabled'         => $this->is_enabled( $module->id() ),
                'default_enabled' => $module->default_enabled(),
                'can_disable'     => $module->can_disable(),
                'dependencies'    => $module->dependencies(),
                'requires'        => $module->requires(),
                'locked'          => $this->is_locked( $module ),
                // '' for built-in modules; the add-on slug (e.g. digispot-ai-pro) otherwise.
                'addon'           => $module instanceof Digispot_Module_Base ? $module->addon() : '',
                'path'            => $module instanceof Digispot_Module_Base ? $module->path() : '',
            );
        }
        return $out;
    }

    /** Whether a module needs a Digispot AI account, or the Pro add-on, this site does not have yet. */
    public function is_locked( Digispot_Module $module ): bool {
        // A catalog stub is only a placeholder: it stays locked even with the add-on active
        // until the add-on registers the real module under the same id.
        if ( $module instanceof Digispot_Pro_Module_Stub ) {
            return true;
        }
        return ! Digispot_Access::available( $module->requires() );
    }

    /** @return array<string, bool> */
    private function enabled_map(): array {
        if ( null === $this->enabled_map ) {
            $stored            = get_option( self::OPTION, array() );
            $this->enabled_map = is_array( $stored ) ? $stored : array();
        }
        return $this->enabled_map;
    }

    /**
     * Dependency-first ordering (Kahn-ish). Cycles fall back to insertion order
     * for the unresolved remainder so boot never hangs.
     *
     * @return array<int, Digispot_Module>
     */
    private function topological_order(): array {
        $ordered = array();
        $visited = array();

        $visit = function ( $id, &$stack ) use ( &$visit, &$ordered, &$visited ) {
            if ( isset( $visited[ $id ] ) || ! isset( $this->modules[ $id ] ) ) {
                return;
            }
            if ( isset( $stack[ $id ] ) ) {
                return; // cycle guard.
            }
            $stack[ $id ] = true;
            foreach ( $this->modules[ $id ]->dependencies() as $dep ) {
                $visit( $dep, $stack );
            }
            unset( $stack[ $id ] );
            $visited[ $id ] = true;
            $ordered[]      = $this->modules[ $id ];
        };

        foreach ( array_keys( $this->modules ) as $id ) {
            $stack = array();
            $visit( $id, $stack );
        }
        return $ordered;
    }
}
