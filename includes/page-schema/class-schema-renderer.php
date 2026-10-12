<?php
/**
 * Schema Renderer
 *
 * Handles rendering of combined site and page schemas to the frontend.
 *
 * @package DigiSpot_AI
 * @subpackage Page_Schema
 * @since 1.0.0
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Class Digispot_Schema_Renderer
 *
 * Combines and outputs schemas based on configuration.
 */
class Digispot_Schema_Renderer {

    /** Post meta holding the Local SEO location a page represents (a branch page). */
    const LOCATION_META = '_digispot_local_location';

    /**
     * LocalBusiness node for the page being rendered, when the page names a
     * location other than the site's own. Set per render_for_post() call.
     *
     * @var array|null
     */
    private static $page_location = null;

    /**
     * Initialize the renderer.
     *
     * Hooks into wp_head to output schemas.
     */
    public static function init() {
        add_action('wp_head', array(__CLASS__, 'render_schemas'), 99);
        // Any write to the site entity (Site & Branding, an agent, an undo from
        // the change history) must drop the cached site schema.
        add_action('update_option_digispot_schema_config', array(__CLASS__, 'clear_site_schema_cache'), 10, 0);
        add_action('add_option_digispot_schema_config', array(__CLASS__, 'clear_site_schema_cache'), 10, 0);
        add_action('delete_option_digispot_schema_config', array(__CLASS__, 'clear_site_schema_cache'), 10, 0);
    }

    /**
     * Render schemas to wp_head.
     *
     * Combines site-level and page-level schemas based on page configuration.
     */
    public static function render_schemas() {
        if (!self::enabled() || is_feed() || is_embed() || is_404()) {
            return;
        }

        // Get current post
        $post_id = get_queried_object_id();

        if (!$post_id || !is_singular()) {
            // Site entity plus the archive/search page node.
            self::render_site_schema_only(true);
            return;
        }

        echo self::render_for_post( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_for_post()'s helpers already escape every value.
    }

    /**
     * Whether Digispot prints schema on the front end: off while another SEO
     * plugin owns the head (it prints its own graph, and two graphs describe
     * the site twice), unless a site forces it on with the filter.
     *
     * @return bool
     */
    public static function enabled() {
        $owns = class_exists('Digispot_Head_Manager')
            ? Digispot_Head_Manager::owns_head()
            : !(function_exists('digispot_other_seo_plugin_active') && digispot_other_seo_plugin_active());
        /**
         * Filters whether Digispot AI prints JSON-LD schema on the front end.
         *
         * @param bool $enabled True unless another SEO plugin owns the head.
         */
        return (bool) apply_filters('digispot_schema_enabled', $owns);
    }

    /**
     * Same logic as render_schemas() for one specific post, captured as a
     * string instead of echoed to wp_head, with $page_config able to
     * override the stored page-schema config. Used by the live-score
     * preview (Digispot_Preview_Source::rendered_html()) to score a draft's
     * unsaved schema settings; render_schemas() is a thin wrapper around
     * this for the real front end (identical output).
     *
     * @param int        $post_id
     * @param array|null $page_config Overrides Digispot_Page_Schema_Manager::get_page_schema_with_fallback().
     * @return string
     */
    public static function render_for_post( $post_id, $page_config = null ) {
        $ob_level = ob_get_level();
        ob_start();

        try {
            // Get page schema config (falls back to legacy _digispot_schema_markup meta
            // so pages authored before the hierarchical system keep rendering).
            $config = null !== $page_config ? $page_config : Digispot_Page_Schema_Manager::get_page_schema_with_fallback($post_id);
            self::$page_location = self::location_node_for_post($post_id);

            if (!$config) {
                // No page config found - auto-generate and append to site schema (default behavior)
                // This ensures proper SEO: LocalBusiness/Organization + Article/Product/WebPage
                self::render_auto_combined_schemas($post_id);
            } else {
                // Render based on schema mode
                switch ($config['schema_mode']) {
                    case 'site_only':
                        self::render_site_schema_only();
                        break;

                    case 'site_and_page':
                        self::render_combined_schemas($config, $post_id);
                        break;

                    case 'page_only':
                        self::render_page_schema_only($config, $post_id);
                        break;

                    default:
                        self::render_site_schema_only();
                        break;
                }
            }

            return (string) ob_get_clean();
        } finally {
            self::$page_location = null;
            // Runs after the return above too: close only levels opened here
            // (ours, or one a throwing helper left), never a caller's page-wide
            // buffer such as Elementor's image optimiser or a page cache.
            while ( ob_get_level() > $ob_level ) {
                ob_end_clean();
            }
        }
    }

    /**
     * Stable @id for a site-level entity.
     *
     * Anchored to the home URL with a fragment (the common schema.org convention).
     * Stable @ids are what let Google collapse the Organization
     * into a single entity across every page rather than treating each page's copy
     * as a separate organisation.
     *
     * @param string $fragment Entity fragment, e.g. 'organization'
     * @return string
     */
    private static function site_entity_id($fragment) {
        return trailingslashit(home_url()) . '#' . $fragment;
    }

    /**
     * The WebSite entity for this site.
     *
     * Emitted alongside the Organization so a page's isPartOf reference resolves to
     * a node that is actually present in the graph, and so the site itself becomes a
     * consolidatable entity.
     *
     * @param array $site_schema The Organization/LocalBusiness node
     * @return array
     */
    private static function build_website_node($site_schema) {
        $node = array(
            '@type' => 'WebSite',
            '@id'   => self::site_entity_id('website'),
            'url'   => home_url(),
            'name'  => isset($site_schema['name']) ? $site_schema['name'] : get_bloginfo('name'),
        );

        if (isset($site_schema['@id'])) {
            $node['publisher'] = array('@id' => $site_schema['@id']);
        }

        return $node;
    }

    /**
     * Stable @id for a page-level entity.
     *
     * @param int $post_id Post ID
     * @param string $fragment Entity fragment, e.g. 'webpage'
     * @return string
     */
    private static function page_entity_id($post_id, $fragment) {
        $permalink = get_permalink($post_id);

        // get_permalink() returns false for a missing or unpublished post. Falling
        // through would yield a bare "/#fragment", which every affected page would
        // share - merging unrelated pages into one entity, the exact failure stable
        // @ids exist to prevent. Anchor to the post ID instead.
        if (!is_string($permalink) || '' === $permalink) {
            $permalink = add_query_arg('p', (int) $post_id, home_url());
        }

        return trailingslashit($permalink) . '#' . $fragment;
    }

    /**
     * Whether a schema array is user-supplied (imported/hand-pasted).
     *
     * Imported markup is passed through verbatim: the user may have authored their
     * own @id scheme or @graph, and rewriting it would corrupt their markup.
     *
     * @return bool
     */
    private static function site_schema_is_imported() {
        $config = get_option('digispot_schema_config');

        return !empty($config['schema_source'])
            && in_array($config['schema_source'], array('import', 'imported'), true);
    }

    /**
     * Wrap schema nodes in a connected @graph.
     *
     * Google's tooling assumes @graph over a bare top-level array, and a connected
     * graph (nodes cross-referencing each other by @id) is most of the SEO value of
     * structured data - it is the difference between "two unrelated things" and
     * "one page published by one organisation".
     *
     * Nodes that already carry an @graph are merged in rather than nested.
     *
     * @param array $nodes List of schema arrays
     * @return array|null
     */
    private static function build_graph($nodes) {
        $graph = array();

        foreach ($nodes as $node) {
            if (empty($node) || !is_array($node)) {
                continue;
            }

            if (isset($node['@graph']) && is_array($node['@graph'])) {
                foreach ($node['@graph'] as $inner) {
                    if (is_array($inner)) {
                        unset($inner['@context']);
                        $graph[] = $inner;
                    }
                }
                continue;
            }

            unset($node['@context']);
            $graph[] = $node;
        }

        if (empty($graph)) {
            return null;
        }

        return array(
            '@context' => 'https://schema.org',
            '@graph'   => $graph,
        );
    }

    /**
     * Add stable @ids and cross-references to generated site + page schema.
     *
     * Skipped entirely for imported schema (see site_schema_is_imported()) and for
     * any node that already declares its own @id, so user intent always wins.
     *
     * @param array|null $site_schema Site-level schema
     * @param array|null $page_schema Page-level schema
     * @param int|null $post_id Post ID, when rendering a singular page
     * @return array{0: array|null, 1: array|null} [site, page]
     */
    private static function link_entities($site_schema, $page_schema, $post_id = null) {
        $imported = self::site_schema_is_imported();

        // Site entity: give it a stable identity so it de-duplicates across pages.
        if (is_array($site_schema) && !$imported && !isset($site_schema['@id']) && !isset($site_schema['@graph'])) {
            $site_schema['@id'] = self::site_entity_id('organization');

            if (empty($site_schema['url'])) {
                $site_schema['url'] = home_url();
            }
        }

        // Page entity: identify it, then point it back at the site entity.
        if (is_array($page_schema) && $post_id && !isset($page_schema['@graph'])) {
            // @type may be a list, e.g. ["Article", "NewsArticle"]; key off the first.
            $type = isset($page_schema['@type']) ? $page_schema['@type'] : 'WebPage';
            if (is_array($type)) {
                $type = reset($type);
            }
            $fragment = (is_string($type) && '' !== $type) ? strtolower($type) : 'webpage';

            if (!isset($page_schema['@id'])) {
                $page_schema['@id'] = self::page_entity_id($post_id, $fragment);
            }

            if (empty($page_schema['url'])) {
                $permalink = get_permalink($post_id);

                if (is_string($permalink) && '' !== $permalink) {
                    $page_schema['url'] = $permalink;
                }
            }

            // Point mainEntityOfPage at the page entity itself. The auto-generator
            // emits an inline {@type: WebPage, @id: <permalink>} node that exists
            // nowhere in the graph, leaving a dangling reference.
            if (isset($page_schema['mainEntityOfPage'])) {
                $page_schema['mainEntityOfPage'] = array('@id' => $page_schema['@id']);
            }

            // Only reference the site entity when it actually has that @id.
            // publisher -> the Organization; isPartOf -> the WebSite. Pointing
            // isPartOf at an Organization is schema.org-invalid (it expects a
            // CreativeWork), which is why the WebSite node is emitted separately.
            if (is_array($site_schema) && isset($site_schema['@id'])) {
                // The auto-generator inlines a full publisher Organization. Left as
                // is, that is a second, unlinked copy of the site entity - exactly
                // the duplication stable @ids exist to remove. Replace it with a
                // reference; only a publisher the user authored with its own @id
                // is left alone.
                $publisher = isset($page_schema['publisher']) ? $page_schema['publisher'] : null;
                $publisher_is_reference = is_array($publisher) && isset($publisher['@id']);

                if (!$publisher_is_reference) {
                    $page_schema['publisher'] = array('@id' => $site_schema['@id']);
                }

                if (!isset($page_schema['isPartOf'])) {
                    $page_schema['isPartOf'] = array('@id' => self::site_entity_id('website'));
                }
            }
        }

        return array($site_schema, $page_schema);
    }

    /**
     * Assemble the node list for a site + page render.
     *
     * Includes the WebSite node whenever a generated (non-imported) site entity is
     * present, so page isPartOf references resolve within the same graph.
     *
     * @param array|null $site_schema
     * @param array|null $page_schema
     * @return array List of nodes
     */
    private static function assemble_nodes($site_schema, $page_schema, $extra = array()) {
        $nodes = array();

        if ($site_schema) {
            $nodes[] = $site_schema;

            // Only when we own the @id scheme (i.e. not imported/user-authored).
            if (isset($site_schema['@id']) && !self::site_schema_is_imported()) {
                $nodes[] = self::build_website_node($site_schema);
            }
        }

        if (self::$page_location) {
            $location = self::$page_location;
            if (is_array($site_schema) && isset($site_schema['@id']) && $site_schema['@id'] !== $location['@id']) {
                $location['parentOrganization'] = array('@id' => $site_schema['@id']);
            }
            $nodes[] = $location;

            // Tie the page to its branch: a Service is provided by it, any
            // other page is about it.
            if (is_array($page_schema) && !isset($page_schema['@graph'])) {
                $type = isset($page_schema['@type']) ? $page_schema['@type'] : '';
                $type = is_array($type) ? reset($type) : $type;
                if ('Service' === $type) {
                    $page_schema['provider'] = array('@id' => $location['@id']);
                } elseif (!isset($page_schema['about'])) {
                    $page_schema['about'] = array('@id' => $location['@id']);
                }
            }
        }

        if ($page_schema) {
            $nodes[] = $page_schema;
        }

        foreach ($extra as $node) {
            $nodes[] = $node;
        }

        return $nodes;
    }

    /**
     * The LocalBusiness node for a page's own location (Edit SEO → Location).
     * Null when the page uses the site default, or names the location the site
     * entity already is (it is on the page either way).
     *
     * @param int $post_id Post ID
     * @return array|null
     */
    private static function location_node_for_post($post_id) {
        $location_id = (int) get_post_meta($post_id, self::LOCATION_META, true);
        if ($location_id <= 0) {
            return null;
        }

        $config = get_option('digispot_schema_config');
        if (is_array($config) && 'local-seo' === ($config['schema_source'] ?? '') && (int) ($config['local_seo_profile_id'] ?? 0) === $location_id) {
            return null;
        }

        $node = self::get_local_seo_schema(array('local_seo_profile_id' => $location_id));
        if (!is_array($node)) {
            return null;
        }
        unset($node['@context']);
        $node['@id'] = self::site_entity_id('location-' . $location_id);
        return $node;
    }

    /**
     * Render site schema only.
     */
    private static function render_site_schema_only($archive = false) {
        $site_schema = self::get_site_schema();

        if ($site_schema) {
            // Same @id as every other page emits, so Google consolidates the entity.
            list($site_schema, ) = self::link_entities($site_schema, null, null);
        }

        $extra = array();
        if ($archive) {
            $has_site = is_array($site_schema) && isset($site_schema['@id']) && !self::site_schema_is_imported();
            $extra    = Digispot_Schema_Graph::archive_nodes($has_site);
        }

        if (!$site_schema && !$extra) {
            return;
        }

        self::output_schema(self::build_graph(self::assemble_nodes($site_schema, null, $extra)));
    }

    /**
     * Link a singular page's node into the graph (WebPage, author, block nodes).
     *
     * @return array{0: array|null, 1: array[]} [page node, extra nodes]
     */
    private static function compose($site_schema, $page_schema, $post_id, $generated) {
        $has_site = is_array($site_schema) && isset($site_schema['@id']) && !self::site_schema_is_imported();
        return Digispot_Schema_Graph::compose($page_schema, $post_id, $has_site, $generated);
    }

    /**
     * Render auto-combined schemas (default behavior for pages without config).
     *
     * This method combines site-level schema (Organization/LocalBusiness)
     * with auto-generated page-level schema (Article/Product/WebPage).
     *
     * IMPORTANT: This is the default behavior and ensures proper SEO hierarchy:
     * - Local businesses: LocalBusiness + Article/Product/WebPage
     * - Global businesses: Organization + Article/Product/WebPage
     *
     * @param int $post_id Post ID
     */
    private static function render_auto_combined_schemas($post_id) {
        // Get site schema (Organization or LocalBusiness)
        $site_schema = self::get_site_schema();

        // Auto-generate page-specific schema
        $page_schema = Digispot_Page_Schema_Manager::auto_generate_schema($post_id);

        // Give both stable @ids and cross-reference them before emitting.
        list($site_schema, $page_schema) = self::link_entities($site_schema, $page_schema, $post_id);
        list($page_schema, $extra)       = self::compose($site_schema, $page_schema, $post_id, true);

        $schemas = self::assemble_nodes($site_schema, $page_schema, $extra);

        if (empty($schemas)) {
            // No schemas available at all - this is OK, just don't output anything
            Digispot_Logger::debug( "Digispot AI: No site or page schema configured for post {$post_id}" );
            return;
        }

        self::output_schema(self::build_graph($schemas));
    }

    /**
     * Render combined site and page schemas.
     *
     * @param array $page_config Page schema configuration
     * @param int $post_id Post ID
     */
    private static function render_combined_schemas($page_config, $post_id) {
        // Get site schema
        $site_schema = self::get_site_schema();

        // Get page schema
        $page_schema = self::get_page_schema($page_config, $post_id);

        // Give both stable @ids and cross-reference them before emitting.
        list($site_schema, $page_schema) = self::link_entities($site_schema, $page_schema, $post_id);
        list($page_schema, $extra)       = self::compose($site_schema, $page_schema, $post_id, !empty($page_config['auto_generate']));

        $schemas = self::assemble_nodes($site_schema, $page_schema, $extra);

        if (empty($schemas)) {
            return;
        }

        self::output_schema(self::build_graph($schemas));
    }

    /**
     * Render page schema only.
     *
     * @param array $page_config Page schema configuration
     * @param int $post_id Post ID
     */
    private static function render_page_schema_only($page_config, $post_id) {
        $page_schema = self::get_page_schema($page_config, $post_id);

        if (!$page_schema) {
            return;
        }

        // No site entity is emitted in this mode, so the page gets an @id but no
        // publisher/isPartOf reference to a node that is not on the page.
        list(, $page_schema)       = self::link_entities(null, $page_schema, $post_id);
        list($page_schema, $extra) = self::compose(null, $page_schema, $post_id, !empty($page_config['auto_generate']));

        self::output_schema(self::build_graph(self::assemble_nodes(null, $page_schema, $extra)));
    }

    /**
     * Get site-level schema.
     *
     * Uses transient caching to avoid repeated database queries.
     * Cache expires after 6 hours or when schema is updated.
     *
     * @return array|null Site schema or null
     */
    private static function get_site_schema() {
        // Try to get from cache first
        $cache_key = 'digispot_site_schema_v1';
        $cached = get_transient($cache_key);

        if ($cached !== false) {
            return $cached;
        }

        // Generate schema
        $schema_config = get_option('digispot_schema_config');

        if (empty($schema_config) || empty($schema_config['schema_source'])) {
            // Cache null result for 1 hour to avoid repeated option lookups
            set_transient($cache_key, null, HOUR_IN_SECONDS);
            return null;
        }

        $schema = null;

        if ($schema_config['schema_source'] === 'local-seo') {
            $schema = self::with_social_profiles(self::get_local_seo_schema($schema_config));
        } elseif ($schema_config['schema_source'] === 'manual') {
            $schema = self::with_social_profiles(self::get_manual_schema($schema_config));
        } elseif (in_array($schema_config['schema_source'], array('import', 'imported'), true)) {
            $schema = self::get_imported_schema($schema_config);
        }

        // Cache for 6 hours
        set_transient($cache_key, $schema, 6 * HOUR_IN_SECONDS);

        return $schema;
    }

    /**
     * Add the brand's social profiles (Site & Branding → Social Media
     * Profiles) to the organization's sameAs, next to any Google Business
     * Profile link, so search engines tie those profiles to the brand.
     * Imported JSON-LD is printed as written and never gets this.
     *
     * @param array|null $schema Organization / LocalBusiness node.
     * @return array|null
     */
    private static function with_social_profiles($schema) {
        if (!is_array($schema) || !class_exists('Digispot_AI')) {
            return $schema;
        }
        $site   = Digispot_AI::get_site_settings_data();
        $social = !empty($site['social_media_platforms']) ? json_decode((string) $site['social_media_platforms'], true) : null;
        if (!is_array($social)) {
            return $schema;
        }
        $urls = isset($schema['sameAs']) ? (array) $schema['sameAs'] : array();
        foreach (array('facebook_url', 'twitter_url', 'linkedin_url', 'instagram_url', 'youtube_url', 'crunchbase_url') as $key) {
            if (!empty($social[$key])) {
                $urls[] = (string) $social[$key];
            }
        }
        foreach ((array) ($social['custom_social_platforms'] ?? array()) as $custom) {
            if (is_array($custom) && !empty($custom['url'])) {
                $urls[] = (string) $custom['url'];
            }
        }
        $urls = array_values(array_unique(array_filter(array_map('esc_url_raw', $urls))));
        if ($urls) {
            $schema['sameAs'] = $urls;
        }
        return $schema;
    }

    /**
     * Clear site schema cache.
     *
     * Call this when site schema is updated.
     */
    public static function clear_site_schema_cache() {
        delete_transient('digispot_site_schema_v1');
        Digispot_Logger::debug( 'Digispot AI: Site schema cache cleared' );
    }

    /**
     * Get schema from Local SEO profile.
     *
     * @param array $schema_config Schema configuration
     * @return array|null Schema or null
     */
    private static function get_local_seo_schema($schema_config) {
        if (empty($schema_config['local_seo_profile_id'])) {
            return null;
        }

        global $wpdb;
        $table_name = $wpdb->prefix . 'digispot_local_seo_data';
        $profile = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM $table_name WHERE id = %d", $schema_config['local_seo_profile_id']),
            ARRAY_A
        );

        if (!$profile) {
            return null;
        }

        // Build LocalBusiness schema
        $mode = class_exists('Digispot_Business_Profile')
            ? Digispot_Business_Profile::sanitize_service_mode($profile['service_mode'] ?? 'storefront')
            : 'storefront';
        $schema = array(
            '@context' => 'https://schema.org',
            '@type' => class_exists('Digispot_Business_Profile')
                ? Digispot_Business_Profile::schema_type((string) ($profile['business_type'] ?? ''))
                : (!empty($profile['business_type']) ? $profile['business_type'] : 'LocalBusiness'),
            'name' => $profile['business_name'],
        );
        // A service-area business keeps its street address private (Google's
        // guidance); it is described by its town and the areas it serves.
        $address = array(
            '@type' => 'PostalAddress',
            'streetAddress' => 'storefront' === $mode ? $profile['street_address'] : '',
            'addressLocality' => $profile['city'],
            'addressRegion' => $profile['state_province'],
            'postalCode' => 'storefront' === $mode ? $profile['postal_code'] : '',
            'addressCountry' => $profile['country']
        );
        if ('storefront' === $mode) {
            $schema['address'] = $address;
        } elseif ('online' !== $mode) {
            $schema['address'] = array_filter($address, 'strlen');
        }
        $areas = json_decode((string) ($profile['areas_served'] ?? ''), true);
        if (is_array($areas) && $areas) {
            $schema['areaServed'] = array_map(static function ($name) {
                return array('@type' => 'Place', 'name' => (string) $name);
            }, array_values($areas));
        }
        $services = json_decode((string) ($profile['services'] ?? ''), true);
        if (is_array($services) && $services) {
            $schema['hasOfferCatalog'] = array(
                '@type' => 'OfferCatalog',
                'name' => __('Services', 'digispot-ai'),
                'itemListElement' => array_map(static function ($name) {
                    return array('@type' => 'Offer', 'itemOffered' => array('@type' => 'Service', 'name' => (string) $name));
                }, array_values($services)),
            );
        }
        if (!empty($profile['google_maps_url'])) {
            $schema['hasMap'] = $profile['google_maps_url'];
        }

        // Local SEO profiles have no logo_url column; fall back to the WordPress
        // site icon so LocalBusiness still carries an image when one is set.
        $site_icon = get_site_icon_url();
        if ($site_icon) {
            $schema['image'] = $site_icon;
            $schema['logo'] = $site_icon;
        }

        // Phones are stored as a JSON array; each entry is either a plain
        // string or an object shaped like { id, number, type } (the Local SEO
        // admin UI's format). Prefer the one marked primary.
        if (!empty($profile['phone_numbers'])) {
            $phones = json_decode($profile['phone_numbers'], true);
            if (is_array($phones) && !empty($phones)) {
                $primary = null;
                foreach ($phones as $p) {
                    $number = is_array($p) ? ($p['number'] ?? '') : (is_scalar($p) ? (string) $p : '');
                    if ('' === $number) {
                        continue;
                    }
                    if (is_array($p) && ($p['type'] ?? '') === 'primary') {
                        $primary = $number;
                        break;
                    }
                    if ($primary === null) {
                        $primary = $number;
                    }
                }
                if ($primary) {
                    $schema['telephone'] = $primary;
                }
            }
        }

        if (!empty($profile['email'])) {
            $schema['email'] = $profile['email'];
        }

        if (!empty($profile['website_url'])) {
            $schema['url'] = $profile['website_url'];
        }

        if (!empty($profile['description'])) {
            $schema['description'] = $profile['description'];
        }

        // Add geo coordinates if available (not for a service-area business: it would pin its private address)
        if ('storefront' === $mode && !empty($profile['latitude']) && !empty($profile['longitude'])) {
            $schema['geo'] = array(
                '@type' => 'GeoCoordinates',
                'latitude' => $profile['latitude'],
                'longitude' => $profile['longitude']
            );
        }

        // Add opening hours if available
        if (!empty($profile['business_hours'])) {
            $hours = json_decode($profile['business_hours'], true);
            if (json_last_error() === JSON_ERROR_NONE && !empty($hours)) {
                $schema['openingHoursSpecification'] = self::format_opening_hours($hours);
            } elseif (json_last_error() !== JSON_ERROR_NONE) {
                Digispot_Logger::warning( "Digispot AI: Invalid business hours JSON for profile {$profile['id']}: " . json_last_error_msg() );
            }
        }

        // Add Google Business Profile URL if available
        if (!empty($profile['google_business_profile_url'])) {
            $schema['sameAs'] = array($profile['google_business_profile_url']);
        }

        return $schema;
    }

    /**
     * Get manual organization schema.
     *
     * @param array $schema_config Schema configuration
     * @return array|null Schema or null
     */
    private static function get_manual_schema($schema_config) {
        if (empty($schema_config['manual_schema'])) {
            return null;
        }

        $manual = $schema_config['manual_schema'];
        $schema = array(
            '@context' => 'https://schema.org',
            '@type' => !empty($manual['type']) ? $manual['type'] : 'Organization',
            'name' => $manual['name']
        );

        if (!empty($manual['logo'])) {
            $schema['logo'] = $manual['logo'];
            $schema['image'] = $manual['logo'];
        }

        if (!empty($manual['description'])) {
            $schema['description'] = $manual['description'];
        }

        if (!empty($manual['url'])) {
            $schema['url'] = $manual['url'];
        }

        return $schema;
    }

    /**
     * Get imported schema.
     *
     * @param array $schema_config Schema configuration
     * @return array|null Schema or null
     */
    private static function get_imported_schema($schema_config) {
        // The save callback stores this under 'imported_schema'; older code wrote
        // 'imported_json'. Accept both - reading only the latter meant imported site
        // schema never rendered at all.
        $raw = null;
        foreach (array('imported_schema', 'imported_json') as $key) {
            if (!empty($schema_config[$key])) {
                $raw = $schema_config[$key];
                break;
            }
        }

        if (empty($raw)) {
            return null;
        }

        // Already-decoded arrays are stored as-is by the REST save path.
        if (is_array($raw)) {
            return $raw;
        }

        $schema = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            Digispot_Logger::warning( "Digispot AI: Invalid imported schema JSON: " . json_last_error_msg() );
            return null;
        }

        return $schema;
    }

    /**
     * Get page-level schema.
     *
     * @param array $page_config Page schema configuration
     * @param int $post_id Post ID
     * @return array|null Schema or null
     */
    private static function get_page_schema($page_config, $post_id) {
        if ($page_config['auto_generate']) {
            // Auto-generate schema
            // A live preview/score may pass unsaved builder values.
            return Digispot_Page_Schema_Manager::auto_generate_schema(
                $post_id,
                !empty($page_config['preview_type']) ? $page_config['preview_type'] : null,
                isset($page_config['preview_fields']) && is_array($page_config['preview_fields']) ? $page_config['preview_fields'] : null
            );
        } elseif (!empty($page_config['schema_json'])) {
            // Use custom schema
            return $page_config['schema_json'];
        }

        return null;
    }

    /**
     * Output schema as JSON-LD.
     *
     * @param array $schema Schema data
     */
    private static function output_schema($schema) {
        if (empty($schema)) {
            return;
        }

        $json = wp_json_encode(
            $schema,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        if ($json === false) {
            Digispot_Logger::error( "Digispot AI: Failed to encode schema for output: " . json_last_error_msg() );
            return;
        }

        echo '<script type="application/ld+json">';
        echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode() with JSON_HEX_* flags inside a JSON-LD script tag; safe from XSS.
        echo '</script>' . "\n";
    }

    /**
     * Format opening hours for schema.
     *
     * @param array $hours Business hours array
     * @return array Formatted opening hours
     */
    private static function format_opening_hours($hours) {
        $formatted = array();
        $day_map = array(
            'monday' => 'Monday',
            'tuesday' => 'Tuesday',
            'wednesday' => 'Wednesday',
            'thursday' => 'Thursday',
            'friday' => 'Friday',
            'saturday' => 'Saturday',
            'sunday' => 'Sunday',
        );

        foreach ($hours as $day => $schedule) {
            $day_name = $day_map[strtolower($day)] ?? ucfirst($day);

            // Structured shape: { open, close }
            if (is_array($schedule)) {
                if (empty($schedule['open']) || empty($schedule['close'])) {
                    continue;
                }
                $formatted[] = array(
                    '@type'     => 'OpeningHoursSpecification',
                    'dayOfWeek' => $day_name,
                    'opens'     => self::to_24h($schedule['open']) ?: $schedule['open'],
                    'closes'    => self::to_24h($schedule['close']) ?: $schedule['close'],
                );
                continue;
            }

            // Free-text shape from Local SEO form: "9:00 AM - 5:00 PM",
            // "24 Hours", "Closed", or several ranges ("9-12, 13:00-17:00").
            $text = trim((string) $schedule);
            if ($text === '' || stripos($text, 'closed') !== false) {
                continue;
            }
            if (preg_match('/24\s*h(ou)?rs?|open\s*24/i', $text)) {
                $formatted[] = array('@type' => 'OpeningHoursSpecification', 'dayOfWeek' => $day_name, 'opens' => '00:00', 'closes' => '23:59');
                continue;
            }
            foreach (preg_split('/\s*[,;\/]\s*/', $text) as $range) {
                if (!preg_match('/^(.+?)\s*(?:-|–|—|\bto\b)\s*(.+)$/iu', trim($range), $m)) {
                    continue;
                }
                $opens  = self::to_24h($m[1]);
                $closes = self::to_24h($m[2]);
                if ('' !== $opens && '' !== $closes) {
                    $formatted[] = array(
                        '@type'     => 'OpeningHoursSpecification',
                        'dayOfWeek' => $day_name,
                        'opens'     => $opens,
                        'closes'    => $closes,
                    );
                }
            }
        }

        return $formatted;
    }

    /** "9", "9:30", "9:30 AM", "5pm", "17.30" → "HH:MM" (schema.org Time); '' if unreadable. */
    private static function to_24h($time) {
        if (!preg_match('/^\s*(\d{1,2})(?:[:.](\d{2}))?\s*([ap])?\.?\s*m?\.?\s*$/i', (string) $time, $m)) {
            return '';
        }
        $h   = (int) $m[1];
        $min = isset($m[2]) && '' !== $m[2] ? (int) $m[2] : 0;
        $ap  = isset($m[3]) ? strtolower($m[3]) : '';
        if ('p' === $ap && $h < 12) {
            $h += 12;
        } elseif ('a' === $ap && 12 === $h) {
            $h = 0;
        }
        if ($h > 24 || $min > 59) {
            return '';
        }
        return sprintf('%02d:%02d', 24 === $h ? 23 : $h, 24 === $h ? 59 : $min);
    }

    /**
     * Get current page schema configuration for debugging.
     *
     * @param int $post_id Post ID
     * @return array Debug information
     */
    public static function get_debug_info($post_id) {
        $page_config = Digispot_Page_Schema_Manager::get_page_schema($post_id);
        $site_schema = self::get_site_schema();

        $debug = array(
            'post_id' => $post_id,
            'page_config' => $page_config,
            'site_schema_configured' => !empty($site_schema),
            'mode' => $page_config ? $page_config['schema_mode'] : 'site_only (default)'
        );

        return $debug;
    }
}

// Initialize renderer
Digispot_Schema_Renderer::init();
