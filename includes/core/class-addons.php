<?php
/**
 * Digispot Add-ons — how a separate plugin (Digispot AI Pro) attaches to this one.
 *
 * The free plugin is the platform; an add-on never patches it. An add-on:
 *
 *   1. waits for `plugins_loaded` (priority 10 or earlier), checks that this plugin is
 *      active and calls Digispot_Addons::register() with its slug, version and the add-on
 *      API version it was built against (DIGISPOT_AI_ADDON_API_VERSION). A mismatch returns a
 *      WP_Error and the add-on must stay dormant and show its own notice — never fatal;
 *   2. registers its modules on `digispot_register_modules` (plugins_loaded@20). A module
 *      whose requires() is Digispot_Access::PRO stays locked (crown, "Get Pro") until the Pro
 *      add-on is registered; the add-on registers the real module under the same id;
 *   3. adds REST routes in its own namespace, tables with its own prefix and installer, and
 *      MCP abilities in its own namespace (filter `digispot_mcp_ability_namespaces`);
 *   4. extends the admin app through `window.digispotAi` (src/sdk/), enqueued after the
 *      `digispot-ai-app` handle.
 *
 * `digispot_ai_loaded` fires once modules are booted (plugins_loaded@25) with the registry.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Addons {

    /** Slug of the paid add-on that unlocks Digispot_Access::PRO modules. */
    const PRO_SLUG = 'digispot-ai-pro';

    /** Where "Get Pro" leads while the add-on is not installed. */
    const PRO_URL = 'https://digispot.ai/wordpress-plugin/pro?utm_source=wp_plugin&utm_medium=pro_lock';

    /** Main file of the Pro add-on, relative to the plugins directory. */
    const PRO_FILE = 'digispot-ai-pro/digispot-ai-pro.php';

    /** Option: show the locked Pro tabs and cards. On by default; Settings → Pro has the switch. */
    const OPTION_TEASERS = 'digispot_pro_teasers';

    /** Account page where a signed-in owner downloads the Pro zip. */
    const DOWNLOAD_URL = 'https://app.digispot.ai/settings/wordpress-pro?utm_source=wp_plugin&utm_medium=pro_install';

    /** @var array<string, array{slug:string,name:string,version:string,api:int,file:string}> */
    private static $addons = array();

    /**
     * Register an add-on. Call on `plugins_loaded` before priority 20.
     *
     * @param string $slug Plugin slug, e.g. 'digispot-ai-pro'.
     * @param array  $info { name, version, api (int, add-on API version built against),
     *                       min_core (optional core version), file (optional main file) }.
     * @return true|WP_Error
     */
    public static function register( string $slug, array $info ) {
        $slug = sanitize_key( $slug );
        if ( '' === $slug ) {
            return new WP_Error( 'addon_invalid_slug', __( 'Add-on slug is required.', 'digispot-ai' ) );
        }
        $api = (int) ( $info['api'] ?? 0 );
        if ( $api !== DIGISPOT_AI_ADDON_API_VERSION ) {
            return new WP_Error(
                'addon_api_mismatch',
                sprintf(
                    /* translators: 1: add-on name, 2: API version the add-on needs, 3: API version this plugin provides */
                    __( '%1$s was built for Digispot AI add-on API %2$d, but this version of Digispot AI provides API %3$d. Update both plugins.', 'digispot-ai' ),
                    (string) ( $info['name'] ?? $slug ),
                    $api,
                    DIGISPOT_AI_ADDON_API_VERSION
                ),
                array( 'provided' => DIGISPOT_AI_ADDON_API_VERSION, 'wanted' => $api )
            );
        }
        $min_core = (string) ( $info['min_core'] ?? '' );
        if ( '' !== $min_core && version_compare( DIGISPOT_AI_VERSION, $min_core, '<' ) ) {
            return new WP_Error(
                'addon_core_too_old',
                sprintf(
                    /* translators: 1: add-on name, 2: required core version */
                    __( '%1$s needs Digispot AI %2$s or newer. Update Digispot AI first.', 'digispot-ai' ),
                    (string) ( $info['name'] ?? $slug ),
                    $min_core
                )
            );
        }
        self::$addons[ $slug ] = array(
            'slug'    => $slug,
            'name'    => (string) ( $info['name'] ?? $slug ),
            'version' => (string) ( $info['version'] ?? '' ),
            'api'     => $api,
            'file'    => (string) ( $info['file'] ?? '' ),
        );
        /**
         * An add-on registered against this plugin.
         *
         * @param string $slug Add-on slug.
         * @param array  $info Registered info.
         */
        do_action( 'digispot_addon_registered', $slug, self::$addons[ $slug ] );
        return true;
    }

    /** Forget an add-on (tests, or an add-on going dormant). */
    public static function unregister( string $slug ): void {
        unset( self::$addons[ sanitize_key( $slug ) ] );
    }

    public static function active( string $slug ): bool {
        return isset( self::$addons[ sanitize_key( $slug ) ] );
    }

    public static function is_pro_active(): bool {
        return self::active( self::PRO_SLUG );
    }

    /** @return array<string, array{slug:string,name:string,version:string,api:int,file:string}> */
    public static function all(): array {
        return self::$addons;
    }

    /** Add-on slug → version, for `window.digispotAiData.addons` and support screens. */
    public static function versions(): array {
        $out = array();
        foreach ( self::$addons as $slug => $info ) {
            $out[ $slug ] = $info['version'];
        }
        return $out;
    }

    /** Whether the free plugin shows locked Pro tabs and cards. On until the owner hides them in Settings → Pro. */
    public static function teasers_enabled(): bool {
        /**
         * Filters whether locked Pro tabs and cards are shown.
         *
         * @param bool $enabled Stored option value, default true.
         */
        return (bool) apply_filters( 'digispot_pro_teasers', (bool) get_option( self::OPTION_TEASERS, true ) );
    }

    /** Show or hide the locked Pro tabs and cards. */
    public static function set_teasers( bool $enabled ): void {
        update_option( self::OPTION_TEASERS, $enabled ? 1 : 0 );
    }

    /**
     * Pro modules this plugin shows as locked until the add-on provides them.
     * Entry keys: id, name, description, category, icon, path, and optionally
     * section, label (teaser tab), order. `label` makes a teaser tab, `section` + `path`
     * a teaser route; neither means a row in Settings → Modules only.
     *
     * Empty while the owner has hidden the teasers.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function pro_catalog(): array {
        if ( ! self::teasers_enabled() ) {
            return array();
        }
        $default = array(
            array(
                'id'          => 'rank_tracker',
                'name'        => __( 'Rank tracker', 'digispot-ai' ),
                'description' => __( 'Google positions for the keywords you track, checked on request or weekly, with history and who ranks above you.', 'digispot-ai' ),
                'category'    => 'Pro',
                'icon'        => 'trending-up',
                'section'     => 'search-ai',
                'label'       => __( 'Rankings', 'digispot-ai' ),
                'path'        => '/search-ai/rankings',
                'order'       => 10,
            ),
            array(
                'id'          => 'ai_answers',
                'name'        => __( 'AI answers', 'digispot-ai' ),
                'description' => __( 'Whether ChatGPT and Google AI Overviews mention this site: the questions, the pages they cite, and how you compare with your competitors.', 'digispot-ai' ),
                'category'    => 'Pro',
                'icon'        => 'sparkles',
                'section'     => 'search-ai',
                'label'       => __( 'AI Visibility', 'digispot-ai' ),
                'path'        => '/search-ai/ai-visibility',
                'order'       => 20,
            ),
            array(
                'id'          => 'backlinks',
                'name'        => __( 'Backlinks', 'digispot-ai' ),
                'description' => __( 'Who links to this site: referring domains with authority and spam score, and a disavow file for Google.', 'digispot-ai' ),
                'category'    => 'Pro',
                'icon'        => 'link',
                'section'     => 'search-ai',
                'label'       => __( 'Backlinks', 'digispot-ai' ),
                'path'        => '/search-ai/backlinks',
                'order'       => 40,
            ),
            array(
                'id'          => 'competitors',
                'name'        => __( 'Competitors', 'digispot-ai' ),
                'description' => __( 'This site against up to four competitors: Google search visits, ranking keywords, the keyword gap, the sections they publish that you lack, and AI readiness.', 'digispot-ai' ),
                'category'    => 'Pro',
                'icon'        => 'users',
                'section'     => 'search-ai',
                'label'       => __( 'Competitors', 'digispot-ai' ),
                'path'        => '/search-ai/competitors',
                'order'       => 30,
            ),
            array(
                'id'          => 'keyword_research',
                'name'        => __( 'Exact keyword data', 'digispot-ai' ),
                'description' => __( 'Exact monthly searches, difficulty and the keywords this site already ranks for, in Search & AI → Keywords.', 'digispot-ai' ),
                'category'    => 'Pro',
                'icon'        => 'search',
                'path'        => '/search-ai/keywords?tab=discover',
                'order'       => 30,
            ),
        );
        /**
         * Filters the Pro module catalog shown as locked modules.
         *
         * @param array $catalog Catalog entries.
         */
        $catalog = (array) apply_filters( 'digispot_pro_catalog', $default );
        $out     = array();
        foreach ( $catalog as $entry ) {
            if ( ! is_array( $entry ) || empty( $entry['id'] ) ) {
                continue;
            }
            $out[] = $entry;
        }
        return $out;
    }

    /** Register a locked stub for every catalog entry the Pro add-on has not provided. */
    public static function register_pro_stubs( Digispot_Module_Registry $registry ): void {
        foreach ( self::pro_catalog() as $entry ) {
            if ( null === $registry->get_module( (string) $entry['id'] ) ) {
                $registry->register_module( new Digispot_Pro_Module_Stub( $entry ) );
            }
        }
    }
}

/**
 * A Pro module the free plugin knows about but cannot run: shows in Settings → Modules
 * with a crown and "Get Pro", and as a teaser tab in the admin app. The Pro add-on
 * registers the real module under the same id, replacing the stub.
 */
class Digispot_Pro_Module_Stub extends Digispot_Module_Base {

    /** @var array<string, mixed> */
    private $entry;

    public function __construct( array $entry ) {
        $this->entry = $entry;
    }

    public function id(): string { return (string) $this->entry['id']; }
    public function name(): string { return (string) ( $this->entry['name'] ?? $this->entry['id'] ); }
    public function description(): string { return (string) ( $this->entry['description'] ?? '' ); }
    public function category(): string { return (string) ( $this->entry['category'] ?? 'Pro' ); }
    public function icon(): string { return (string) ( $this->entry['icon'] ?? 'crown' ); }
    public function default_enabled(): bool { return false; }
    public function requires(): string { return Digispot_Access::PRO; }
    public function addon(): string { return Digispot_Addons::PRO_SLUG; }
    public function path(): string { return (string) ( $this->entry['path'] ?? '' ); }
    public function register(): void {}
}
