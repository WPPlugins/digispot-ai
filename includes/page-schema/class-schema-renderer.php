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

    /**
     * Initialize the renderer.
     *
     * Hooks into wp_head to output schemas.
     */
    public static function init() {
        add_action('wp_head', array(__CLASS__, 'render_schemas'), 99);
    }

    /**
     * Render schemas to wp_head.
     *
     * Combines site-level and page-level schemas based on page configuration.
     */
    public static function render_schemas() {
        // Get current post
        $post_id = get_queried_object_id();

        if (!$post_id || !is_singular()) {
            // Only render site schema for non-singular pages
            self::render_site_schema_only();
            return;
        }

        // Get page schema config (falls back to legacy _digispot_schema_markup meta
        // so pages authored before the hierarchical system keep rendering).
        $page_config = Digispot_Page_Schema_Manager::get_page_schema_with_fallback($post_id);

        if (!$page_config) {
            // No page config found - auto-generate and append to site schema (default behavior)
            // This ensures proper SEO: LocalBusiness/Organization + Article/Product/WebPage
            self::render_auto_combined_schemas($post_id);
            return;
        }

        // Render based on schema mode
        switch ($page_config['schema_mode']) {
            case 'site_only':
                self::render_site_schema_only();
                break;

            case 'site_and_page':
                self::render_combined_schemas($page_config, $post_id);
                break;

            case 'page_only':
                self::render_page_schema_only($page_config, $post_id);
                break;

            default:
                self::render_site_schema_only();
                break;
        }
    }

    /**
     * Stable @id for a site-level entity.
     *
     * Anchored to the home URL with a fragment, matching the convention Yoast and
     * Rank Math emit. Stable @ids are what let Google collapse the Organization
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
     * consolidatable entity. Mirrors what Yoast and Rank Math output.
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
    private static function assemble_nodes($site_schema, $page_schema) {
        $nodes = array();

        if ($site_schema) {
            $nodes[] = $site_schema;

            // Only when we own the @id scheme (i.e. not imported/user-authored).
            if (isset($site_schema['@id']) && !self::site_schema_is_imported()) {
                $nodes[] = self::build_website_node($site_schema);
            }
        }

        if ($page_schema) {
            $nodes[] = $page_schema;
        }

        return $nodes;
    }

    /**
     * Render site schema only.
     */
    private static function render_site_schema_only() {
        $site_schema = self::get_site_schema();

        if (!$site_schema) {
            return;
        }

        // Same @id as every other page emits, so Google consolidates the entity.
        list($site_schema, ) = self::link_entities($site_schema, null, null);

        self::output_schema(self::build_graph(self::assemble_nodes($site_schema, null)));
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

        $schemas = self::assemble_nodes($site_schema, $page_schema);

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

        $schemas = self::assemble_nodes($site_schema, $page_schema);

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
        list(, $page_schema) = self::link_entities(null, $page_schema, $post_id);

        self::output_schema(self::build_graph(array($page_schema)));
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
            $schema = self::get_local_seo_schema($schema_config);
        } elseif ($schema_config['schema_source'] === 'manual') {
            $schema = self::get_manual_schema($schema_config);
        } elseif (in_array($schema_config['schema_source'], array('import', 'imported'), true)) {
            $schema = self::get_imported_schema($schema_config);
        }

        // Cache for 6 hours
        set_transient($cache_key, $schema, 6 * HOUR_IN_SECONDS);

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
        $schema = array(
            '@context' => 'https://schema.org',
            '@type' => !empty($profile['business_type']) ? $profile['business_type'] : 'LocalBusiness',
            'name' => $profile['business_name'],
            'address' => array(
                '@type' => 'PostalAddress',
                'streetAddress' => $profile['street_address'],
                'addressLocality' => $profile['city'],
                'addressRegion' => $profile['state_province'],
                'postalCode' => $profile['postal_code'],
                'addressCountry' => $profile['country']
            )
        );

        // Local SEO profiles have no logo_url column; fall back to the WordPress
        // site icon so LocalBusiness still carries an image when one is set.
        $site_icon = get_site_icon_url();
        if ($site_icon) {
            $schema['image'] = $site_icon;
            $schema['logo'] = $site_icon;
        }

        // Phones are stored as JSON array of { id, number, type }. Prefer primary.
        if (!empty($profile['phone_numbers'])) {
            $phones = json_decode($profile['phone_numbers'], true);
            if (is_array($phones) && !empty($phones)) {
                $primary = null;
                foreach ($phones as $p) {
                    if (empty($p['number'])) {
                        continue;
                    }
                    if (($p['type'] ?? '') === 'primary') {
                        $primary = $p['number'];
                        break;
                    }
                    if ($primary === null) {
                        $primary = $p['number'];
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

        // Add geo coordinates if available
        if (!empty($profile['latitude']) && !empty($profile['longitude'])) {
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
            return Digispot_Page_Schema_Manager::auto_generate_schema($post_id);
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
                    'opens'     => $schedule['open'],
                    'closes'    => $schedule['close'],
                );
                continue;
            }

            // Free-text shape from Local SEO form: "9:00 AM - 5:00 PM" / "Closed"
            $text = trim((string) $schedule);
            if ($text === '' || stripos($text, 'closed') !== false) {
                continue;
            }
            if (preg_match('/^\s*(.+?)\s*[-–to]+\s*(.+?)\s*$/i', $text, $m)) {
                $formatted[] = array(
                    '@type'     => 'OpeningHoursSpecification',
                    'dayOfWeek' => $day_name,
                    'opens'     => trim($m[1]),
                    'closes'    => trim($m[2]),
                );
            }
        }

        return $formatted;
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
