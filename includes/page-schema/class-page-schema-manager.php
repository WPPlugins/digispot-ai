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

        $result = $wpdb->delete(
            $table_name,
            array('post_id' => $post_id),
            array('%d')
        );

        return $result !== false;
    }

    /**
     * Auto-generate schema based on post type and content.
     *
     * @param int $post_id Post ID
     * @return array|null Generated schema or null on failure
     */
    public static function auto_generate_schema($post_id, $requested_type = null) {
        $post = get_post($post_id);
        if (!$post) {
            return null;
        }

        // Resolve the desired type: explicit request > the post's own declared
        // type (in _digispot_schema_fields['type']) > matching template rule.
        // A page that declares its own schema type is authoritative; template
        // rules only fill in a type for posts that don't declare one (so a blanket
        // "all pages = Service" rule can't override an FAQ page's own FAQPage type).
        $fields = get_post_meta($post_id, '_digispot_schema_fields', true);
        $fields = is_array($fields) ? $fields : (is_string($fields) ? json_decode($fields, true) : array());
        $fields = is_array($fields) ? $fields : array();
        $declared_type = !empty($fields['type']) ? $fields['type'] : null;

        $type = $requested_type ?: ($declared_type ?: self::resolve_template_type($post));

        // Load the schema-types library before referencing its constant — the
        // class is not guaranteed to be autoloaded at render time.
        require_once __DIR__ . '/class-schema-types.php';
        if ($type && in_array($type, Digispot_Schema_Types::SUPPORTED, true)) {
            $built  = Digispot_Schema_Types::build($type, $post, $fields);
            if ($built) {
                return $built;
            }
        }

        $post_type = $post->post_type;
        $schema = null;

        switch ($post_type) {
            case 'post':
                $schema = self::generate_article_schema($post);
                break;
            case 'page':
                $schema = self::generate_webpage_schema($post);
                break;
            case 'product': // WooCommerce
                if (class_exists('WooCommerce')) {
                    $schema = self::generate_product_schema($post);
                }
                break;
            default:
                $schema = self::generate_webpage_schema($post);
                break;
        }

        return $schema;
    }

    /**
     * Resolve a schema type from admin-configured template rules.
     *
     * Rules are stored in the `digispot_schema_templates` option as an ordered
     * list of { type, post_type?, category? }. The first rule whose conditions
     * match the post wins. Returns null when no rule matches.
     *
     * @param WP_Post $post
     * @return string|null
     */
    public static function resolve_template_type($post) {
        $rules = get_option('digispot_schema_templates', array());
        if (empty($rules) || !is_array($rules)) {
            return null;
        }
        foreach ($rules as $rule) {
            if (empty($rule['type'])) {
                continue;
            }
            // post_type condition
            if (!empty($rule['post_type']) && $rule['post_type'] !== $post->post_type) {
                continue;
            }
            // category condition (slug) — only meaningful for posts
            if (!empty($rule['category'])) {
                if (!has_category($rule['category'], $post)) {
                    continue;
                }
            }
            return sanitize_text_field($rule['type']);
        }
        return null;
    }

    /**
     * Generate Article schema for blog posts.
     *
     * @param WP_Post $post Post object
     * @return array Article schema
     */
    private static function generate_article_schema($post) {
        $permalink = get_permalink($post->ID);

        $schema = array(
            '@context' => 'https://schema.org',
            '@type' => 'Article',
            '@id' => $permalink . '#article',
            'headline' => $post->post_title,
            'url' => $permalink,
            'mainEntityOfPage' => array(
                '@type' => 'WebPage',
                '@id' => $permalink
            ),
            'description' => wp_trim_words(wp_strip_all_tags($post->post_content), 30),
            'datePublished' => get_the_date('c', $post->ID),
            'dateModified' => get_the_modified_date('c', $post->ID),
            'author' => array(
                '@type' => 'Person',
                'name' => get_the_author_meta('display_name', $post->post_author)
            )
        );

        // Add featured image if available
        $thumbnail_id = get_post_thumbnail_id($post->ID);
        if ($thumbnail_id) {
            $image = wp_get_attachment_image_src($thumbnail_id, 'full');
            if ($image) {
                $schema['image'] = array(
                    '@type' => 'ImageObject',
                    'url' => $image[0],
                    'width' => $image[1],
                    'height' => $image[2]
                );
            }
        }

        // Add categories
        $categories = get_the_category($post->ID);
        if (!empty($categories)) {
            $schema['articleSection'] = array_map(function($cat) {
                return $cat->name;
            }, $categories);
        }

        // Add publisher from site schema if available
        $site_schema_config = get_option('digispot_schema_config');
        if (!empty($site_schema_config)) {
            $publisher = self::get_publisher_from_site_schema($site_schema_config);
            if ($publisher) {
                $schema['publisher'] = $publisher;
            }
        }

        return $schema;
    }

    /**
     * Generate WebPage schema for pages.
     *
     * @param WP_Post $post Post object
     * @return array WebPage schema
     */
    private static function generate_webpage_schema($post) {
        $permalink = get_permalink($post->ID);

        $schema = array(
            '@context' => 'https://schema.org',
            '@type' => 'WebPage',
            '@id' => $permalink,
            'name' => $post->post_title,
            'description' => wp_trim_words(wp_strip_all_tags($post->post_content), 30),
            'url' => $permalink,
            'datePublished' => get_the_date('c', $post->ID),
            'dateModified' => get_the_modified_date('c', $post->ID)
        );

        // Add featured image if available
        $thumbnail_id = get_post_thumbnail_id($post->ID);
        if ($thumbnail_id) {
            $image = wp_get_attachment_image_src($thumbnail_id, 'full');
            if ($image) {
                $schema['image'] = $image[0];
            }
        }

        return $schema;
    }

    /**
     * Generate Product schema for WooCommerce products.
     *
     * @param WP_Post $post Post object
     * @return array Product schema
     */
    private static function generate_product_schema($post) {
        if (!class_exists('WooCommerce')) {
            return null;
        }

        $product = wc_get_product($post->ID);
        if (!$product) {
            return null;
        }

        $permalink = get_permalink($post->ID);

        $schema = array(
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            '@id' => $permalink . '#product',
            'name' => $product->get_name(),
            'url' => $permalink,
            'description' => wp_trim_words(wp_strip_all_tags($product->get_description()), 30)
        );

        // Add SKU if available
        $sku = $product->get_sku();
        if (!empty($sku)) {
            $schema['sku'] = $sku;
        }

        // Add Digispot AI SEO Identifiers
        $gtin = get_post_meta($post->ID, '_digispot_gtin', true);
        if (!empty($gtin)) {
            // Assume GTIN-13 or GTIN-14 based on length, default to gtin13 for generic UPC/EAN
            if (strlen($gtin) === 14) {
                $schema['gtin14'] = $gtin;
            } elseif (strlen($gtin) === 8) {
                $schema['gtin8'] = $gtin;
            } else {
                $schema['gtin13'] = $gtin;
            }
        }

        $mpn = get_post_meta($post->ID, '_digispot_mpn', true);
        if (!empty($mpn)) {
            $schema['mpn'] = $mpn;
        }

        $brand = get_post_meta($post->ID, '_digispot_brand', true);
        if (!empty($brand)) {
            $schema['brand'] = array(
                '@type' => 'Brand',
                'name' => $brand
            );
        }

        // Add offers
        $price = $product->get_price();
        if (!empty($price)) {
            $schema['offers'] = array(
                '@type' => 'Offer',
                'price' => $price,
                'priceCurrency' => get_woocommerce_currency(),
                'availability' => $product->is_in_stock() ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
                'url' => $permalink
            );
        }

        // Add image
        $image_id = $product->get_image_id();
        if ($image_id) {
            $image = wp_get_attachment_image_src($image_id, 'full');
            if ($image) {
                $schema['image'] = $image[0];
            }
        }

        // Add brand if available (fallback to WooCommerce attribute if Digispot meta wasn't set)
        $brand_attr = $product->get_attribute('brand');
        if ($brand_attr && !isset($schema['brand'])) {
            $schema['brand'] = array(
                '@type' => 'Brand',
                'name' => $brand_attr
            );
        }

        // Add ratings if available
        $average_rating = $product->get_average_rating();
        $rating_count = $product->get_rating_count();
        if ($average_rating > 0 && $rating_count > 0) {
            $schema['aggregateRating'] = array(
                '@type' => 'AggregateRating',
                'ratingValue' => $average_rating,
                'reviewCount' => $rating_count
            );
        }

        return $schema;
    }

    /**
     * Extract publisher info from site schema config.
     *
     * @param array $site_schema_config Site schema configuration
     * @return array|null Publisher info or null
     */
    private static function get_publisher_from_site_schema($site_schema_config) {
        if (empty($site_schema_config)) {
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
