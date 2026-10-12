<?php
/**
 * Page Schema Manager
 *
 * Handles CRUD operations and schema generation for page-level schemas.
 *
 * @package DigiSpot_AI
 * @subpackage Page_Schema
 * @since 1.0.0
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Class Digispot_Page_Schema_Manager
 *
 * Manages page-level schema configurations and auto-generation logic.
 */
class Digispot_Page_Schema_Manager {

    /**
     * Valid schema modes.
     */
    const VALID_MODES = array('site_only', 'site_and_page', 'page_only');

    /**
     * Get page schema configuration by post ID.
     *
     * @param int $post_id Post ID
     * @return array|null Schema configuration or null if not found
     */
    public static function get_page_schema($post_id) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'digispot_page_schemas';

        $result = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM $table_name WHERE post_id = %d",
                $post_id
            ),
            ARRAY_A
        );

        if ($result) {
            // Decode JSON if present
            if (!empty($result['schema_json'])) {
                $decoded = json_decode($result['schema_json'], true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $result['schema_json'] = $decoded;
                } else {
                    Digispot_Logger::warning( "Digispot AI: Invalid schema JSON for post {$post_id}: " . json_last_error_msg() );
                    $result['schema_json'] = null;
                }
            }
            $result['auto_generate'] = (bool) $result['auto_generate'];
        }

        return $result;
    }

    /**
     * Get page schema configuration, falling back to legacy post meta.
     *
     * Pages configured before the hierarchical schema system existed stored their
     * JSON-LD in the `_digispot_schema_markup` post meta. That meta is no longer
     * written to, but it must keep rendering for sites that never re-saved those
     * pages. When no row exists in the page-schemas table and legacy meta is
     * present, synthesize an equivalent config.
     *
     * Read-only: the legacy meta is never modified or deleted here, so the
     * behaviour is reversible. Digispot_Page_Schema_Migrator performs the
     * one-time copy into the table.
     *
     * @param int $post_id Post ID
     * @return array|null Schema config, or null when neither store has data
     */
    public static function get_page_schema_with_fallback($post_id) {
        $config = self::get_page_schema($post_id);

        // A real row always wins - it is the store every editing surface writes to.
        if ($config) {
            return $config;
        }

        $legacy = get_post_meta($post_id, '_digispot_schema_markup', true);
        if (empty($legacy)) {
            return null;
        }

        $decoded = is_array($legacy) ? $legacy : json_decode($legacy, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            Digispot_Logger::warning( "Digispot AI: Invalid legacy schema JSON for post {$post_id}, ignoring" );
            return null;
        }

        return array(
            'post_id'       => $post_id,
            // Legacy pages rendered site + page markup together, so preserve that.
            'schema_mode'   => 'site_and_page',
            'schema_type'   => isset($decoded['@type']) ? $decoded['@type'] : null,
            'schema_json'   => $decoded,
            // Explicit legacy markup must never be replaced by generated output.
            'auto_generate' => false,
            'is_legacy'     => true,
        );
    }

    /**
     * Save or update page schema configuration.
     *
     * @param int $post_id Post ID
     * @param array $data Schema configuration data
     * @return int|false Insert ID on success, false on failure
     */
    /**
     * Recursively sanitize a decoded JSON-LD structure before storage.
     *
     * json_decode() only validates syntax. Keys are limited to schema.org-safe
     * characters, URL-like strings go through esc_url_raw(), every other string
     * through sanitize_textarea_field(); numbers/bools/null pass unchanged.
     *
     * @param mixed $value Decoded JSON value.
     * @param int   $depth Recursion guard.
     * @return mixed Sanitized value (null when nesting is too deep).
     */
    public static function sanitize_schema_json($value, $depth = 0) {
        if ($depth > 20) {
            return null;
        }
        if (is_array($value)) {
            $clean = array();
            foreach ($value as $key => $item) {
                $key = is_int($key) ? $key : preg_replace('/[^A-Za-z0-9_@:.\/\-]/', '', (string) $key);
                if ('' === $key && !is_int($key)) {
                    continue;
                }
                $clean[$key] = self::sanitize_schema_json($item, $depth + 1);
            }
            return $clean;
        }
        if (is_string($value)) {
            return preg_match('#^https?://#i', $value) ? esc_url_raw($value) : sanitize_textarea_field($value);
        }
        if (is_int($value) || is_float($value) || is_bool($value) || is_null($value)) {
            return $value;
        }
        return null;
    }

    public static function save_page_schema($post_id, $data) {
        if (class_exists('Digispot_Cache_Purger')) {
            Digispot_Cache_Purger::queue_post((int) $post_id);
        }
        $before = class_exists('Digispot_Fix_Log') ? Digispot_Fix_Log::page_schema_snapshot((int) $post_id) : null;
        $result = self::write_page_schema($post_id, $data);
        // The page's schema changed: re-audit it (schema checks score it).
        // (Through the audit's own hook: nothing happens while the audit is off.)
        if (false !== $result && 'publish' === get_post_status((int) $post_id)) {
            do_action('digispot_queue_analysis', (int) $post_id);
        }
        if (false !== $result && class_exists('Digispot_Fix_Log_Recorder')) {
            Digispot_Fix_Log_Recorder::record_page_schema((int) $post_id, $before, Digispot_Fix_Log::page_schema_snapshot((int) $post_id));
        }
        return $result;
    }

    /**
     * Insert or update the page-schemas row (save_page_schema() adds change history).
     *
     * @return int|false Row id, or false on failure.
     */
    private static function write_page_schema($post_id, $data) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'digispot_page_schemas';

        // Validate schema mode
        // DEFAULT MODE: 'site_and_page' (append mode) for proper SEO hierarchy
        // - Local businesses: LocalBusiness + Article/Product/WebPage
        // - Global businesses: Organization + Article/Product/WebPage
        $schema_mode = isset($data['schema_mode']) ? $data['schema_mode'] : 'site_and_page';
        if (!in_array($schema_mode, self::VALID_MODES)) {
            return false;
        }

        // Prepare data
        $schema_json_encoded = null;
        if (isset($data['schema_json'])) {
            $schema_json_encoded = wp_json_encode(self::sanitize_schema_json($data['schema_json']));
            if ($schema_json_encoded === false) {
                Digispot_Logger::error( "Digispot AI: Failed to encode schema JSON for post {$post_id}" );
                return false;
            }
        }

        $db_data = array(
            'post_id' => $post_id,
            'schema_mode' => $schema_mode,
            'schema_type' => isset($data['schema_type']) ? sanitize_text_field($data['schema_type']) : null,
            'schema_json' => $schema_json_encoded,
            'auto_generate' => isset($data['auto_generate']) ? (bool) $data['auto_generate'] : false,
            'updated_at' => current_time('mysql')
        );

        // Check if record exists
        $existing = self::get_page_schema($post_id);

        if ($existing) {
            // Update existing record
            // Format: post_id, schema_mode, schema_type, schema_json, auto_generate, updated_at
            $result = $wpdb->update(
                $table_name,
                $db_data,
                array('post_id' => $post_id),
                array(
                    '%d',  // post_id
                    '%s',  // schema_mode
                    '%s',  // schema_type
                    '%s',  // schema_json
                    '%d',  // auto_generate
                    '%s'   // updated_at
                ),
                array('%d')  // WHERE post_id
            );
            // $existing may be a synthesized legacy-fallback array (no 'id'), so fall
            // back to the row id rather than emitting an undefined-index notice.
            if ($result === false) {
                return false;
            }

            return isset($existing['id'])
                ? $existing['id']
                : $wpdb->get_var($wpdb->prepare("SELECT id FROM `{$table_name}` WHERE post_id = %d", $post_id));
        } else {
            // Insert new record
            $db_data['created_at'] = current_time('mysql');
            // Format: post_id, schema_mode, schema_type, schema_json, auto_generate, updated_at, created_at
            $result = $wpdb->insert(
                $table_name,
                $db_data,
                array(
                    '%d',  // post_id
                    '%s',  // schema_mode
                    '%s',  // schema_type
                    '%s',  // schema_json
                    '%d',  // auto_generate
                    '%s',  // updated_at
                    '%s'   // created_at
                )
            );
            return $result !== false ? $wpdb->insert_id : false;
        }
    }

    /**
     * Delete page schema configuration.
     *
     * @param int $post_id Post ID
     * @return bool True on success, false on failure
     */
    public static function delete_page_schema($post_id) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'digispot_page_schemas';
        $before     = class_exists('Digispot_Fix_Log') ? Digispot_Fix_Log::page_schema_snapshot((int) $post_id) : null;

        $result = $wpdb->delete(
            $table_name,
            array('post_id' => $post_id),
            array('%d')
        );

        if ($result && null !== $before && class_exists('Digispot_Fix_Log_Recorder')) {
            Digispot_Fix_Log_Recorder::record_page_schema((int) $post_id, $before, null);
        }

        return $result !== false;
    }

    /**
     * The schema type a post renders as, where it came from, and the field
     * values to build it with.
     *
     * Precedence: explicit request > the post's own type
     * (`_digispot_schema_fields['type']`) > the first matching schema
     * template > the post type's default. A page that declares its own type
     * is authoritative, so a blanket "all pages = Service" template can't
     * override an FAQ page's own FAQPage. A template's default field values
     * sit under the post's own values.
     *
     * @param WP_Post     $post
     * @param string|null $requested_type
     * @return array{type:string, source:string, fields:array, template:array|null}
     */
    public static function resolve($post, $requested_type = null) {
        require_once __DIR__ . '/class-schema-types.php';
        require_once __DIR__ . '/class-schema-templates.php';

        $fields = get_post_meta($post->ID, '_digispot_schema_fields', true);
        $fields = is_array($fields) ? $fields : (is_string($fields) ? json_decode($fields, true) : array());
        $fields = is_array($fields) ? $fields : array();

        if ($requested_type && Digispot_Schema_Types::is_known($requested_type)) {
            return array('type' => $requested_type, 'source' => 'request', 'fields' => $fields, 'template' => null);
        }
        if (!empty($fields['type']) && Digispot_Schema_Types::is_known($fields['type'])) {
            return array('type' => $fields['type'], 'source' => 'page', 'fields' => $fields, 'template' => null);
        }
        $template = Digispot_Schema_Templates::match($post);
        if ($template) {
            return array('type' => $template['type'], 'source' => 'template', 'fields' => array_merge($template['fields'], $fields), 'template' => $template);
        }
        $type = Digispot_Schema_Types::default_for_post_type($post->post_type);
        if ('WebPage' === $type && class_exists('Digispot_Schema_Graph')) {
            $type = Digispot_Schema_Graph::role_type($post); // AboutPage, ContactPage, CollectionPage…
        }
        return array('type' => $type, 'source' => 'post_type', 'fields' => $fields, 'template' => null);
    }

    /**
     * Build a post's page-level schema node from its resolved type.
     *
     * @param int         $post_id
     * @param string|null $requested_type Build as this type instead.
     * @param array|null  $fields         Use these field values instead of the stored ones (live preview).
     * @return array|null
     */
    public static function auto_generate_schema($post_id, $requested_type = null, $fields = null) {
        $post = get_post($post_id);
        if (!$post) {
            return null;
        }
        $resolved = self::resolve($post, $requested_type);
        if (null !== $fields) {
            $resolved['fields'] = array_merge($resolved['template'] ? $resolved['template']['fields'] : array(), (array) $fields);
        }
        return Digispot_Schema_Types::build($resolved['type'], $post, $resolved['fields']);
    }

    /**
     * The type chosen by schema templates for a post, or null.
     *
     * @param WP_Post $post
     * @return string|null
     */
    public static function resolve_template_type($post) {
        require_once __DIR__ . '/class-schema-types.php';
        require_once __DIR__ . '/class-schema-templates.php';
        $rule = Digispot_Schema_Templates::match($post);
        return $rule ? $rule['type'] : null;
    }

    /**
     * Extract publisher info from site schema config.
     *
     * @param array $site_schema_config Site schema configuration
     * @return array|null Publisher info or null
     */
    public static function publisher_from_site_schema($site_schema_config) {
        if (empty($site_schema_config) || !is_array($site_schema_config) || empty($site_schema_config['schema_source'])) {
            return null;
        }

        $publisher = null;

        if ($site_schema_config['schema_source'] === 'local-seo' && !empty($site_schema_config['local_seo_profile_id'])) {
            // Get Local SEO profile
            global $wpdb;
            $table_name = $wpdb->prefix . 'digispot_local_seo_data';
            $profile = $wpdb->get_row(
                $wpdb->prepare("SELECT * FROM $table_name WHERE id = %d", $site_schema_config['local_seo_profile_id']),
                ARRAY_A
            );

                if ($profile) {
                $publisher = array(
                    '@type' => 'Organization',
                    'name' => $profile['business_name']
                );

                // Local SEO rows have no logo_url column — use the site icon.
                $site_icon = get_site_icon_url();
                if ($site_icon) {
                    $publisher['logo'] = array(
                        '@type' => 'ImageObject',
                        'url' => $site_icon
                    );
                }
            }
        } elseif ($site_schema_config['schema_source'] === 'manual' && !empty($site_schema_config['manual_schema'])) {
            $manual = $site_schema_config['manual_schema'];
            $publisher = array(
                '@type' => 'Organization',
                'name' => $manual['name']
            );

            if (!empty($manual['logo'])) {
                $publisher['logo'] = array(
                    '@type' => 'ImageObject',
                    'url' => $manual['logo']
                );
            }
        }

        return $publisher;
    }

    /**
     * Get all page schemas with pagination.
     *
     * @param int $page Page number (1-indexed)
     * @param int $per_page Items per page
     * @return array Array of page schemas
     */
    public static function get_all_page_schemas($page = 1, $per_page = 20) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'digispot_page_schemas';
        $offset = ($page - 1) * $per_page;

        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM $table_name ORDER BY updated_at DESC LIMIT %d OFFSET %d",
                $per_page,
                $offset
            ),
            ARRAY_A
        );

        foreach ($results as &$result) {
            if (!empty($result['schema_json'])) {
                $decoded = json_decode($result['schema_json'], true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $result['schema_json'] = $decoded;
                } else {
                    Digispot_Logger::warning( "Digispot AI: Invalid schema JSON in list for ID {$result['id']}: " . json_last_error_msg() );
                    $result['schema_json'] = null;
                }
            }
            $result['auto_generate'] = (bool) $result['auto_generate'];
        }

        return $results;
    }

    /**
     * Get total count of page schemas.
     *
     * @return int Total count
     */
    public static function get_total_count() {
        global $wpdb;
        $table_name = esc_sql($wpdb->prefix . 'digispot_page_schemas');
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$table_name}`"));
    }
}
