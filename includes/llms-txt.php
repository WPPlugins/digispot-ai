<?php

/**
 * LLMs.txt Generation for Digispot AI Plugin
 *
 * Handles virtual /llms.txt file generation for AI crawlers
 * Provides curated markdown content for LLM training and inference
 * Follows llmstxt.org specification with smart defaults
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Initialize llms.txt handler
 */
function digispot_llms_txt_init() {
    // Hook into template_redirect to intercept /llms.txt requests
    add_action('template_redirect', 'digispot_serve_llms_txt', 1);
}

/**
 * Serve llms.txt content when requested
 * Supports multi-file approach for large sites:
 * - /llms.txt - Curated overview (limited to key content)
 * - /llms-full.txt - Complete content (all posts/pages/products)
 */
function digispot_serve_llms_txt() {
    // Handle /llms.txt or /llms-full.txt requests
    $request_uri  = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
    $request_path = trim((string) wp_parse_url($request_uri, PHP_URL_PATH), '/');

    $is_full = false;
    if ($request_path === 'llms.txt') {
        $is_full = false;
    } elseif ($request_path === 'llms-full.txt') {
        $is_full = true;
    } else {
        return; // Not our request
    }

    // Check if llms.txt is enabled
    $config = digispot_get_llms_txt_config();

    if (!isset($config['enabled']) || !$config['enabled']) {
        // Not enabled, let WordPress handle 404
        return;
    }

    // Check cache first
    $cache_key = $is_full ? 'digispot_llms_txt_full' : 'digispot_llms_txt';
    $cached = get_transient($cache_key);
    if ($cached !== false) {
        status_header(200);
        header('Content-Type: text/markdown; charset=UTF-8');
        header('Cache-Control: public, max-age=3600');
        echo $cached; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw text/markdown response body; escaping would corrupt the output.
        exit;
    }

    // Generate content
    $content = digispot_generate_llms_txt_content($config, $is_full);

    // Cache for 1 hour
    set_transient($cache_key, $content, HOUR_IN_SECONDS);

    // Output
    status_header(200);
    header('Content-Type: text/markdown; charset=UTF-8');
    header('Cache-Control: public, max-age=3600');
    echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw text/markdown response body; escaping would corrupt the output.
    exit;
}

/**
 * Get llms.txt configuration from database
 *
 * Smart defaults aligned with sitemap settings
 *
 * @return array Configuration array
 */
function digispot_get_llms_txt_config() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'digispot_site_settings';

    // Smart defaults: All enabled for comprehensive AI crawler support
    $defaults = array(
        'enabled' => true,
        'include_all_posts' => true,
        'include_custom_post_types' => true,
    );

    // Check if table exists
    if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") != $table_name) {
        return $defaults;
    }

    $row = $wpdb->get_row("SELECT * FROM $table_name LIMIT 1", ARRAY_A);

    if (!$row) {
        return $defaults;
    }

    // Use saved settings, fallback to enabled defaults
    return array(
        'enabled' => isset($row['llms_txt_enabled']) ? filter_var($row['llms_txt_enabled'], FILTER_VALIDATE_BOOLEAN) : true,
        'include_all_posts' => isset($row['llms_txt_include_all_posts']) ? filter_var($row['llms_txt_include_all_posts'], FILTER_VALIDATE_BOOLEAN) : true,
        'include_custom_post_types' => isset($row['llms_txt_include_custom_types']) ? filter_var($row['llms_txt_include_custom_types'], FILTER_VALIDATE_BOOLEAN) : true,
    );
}

/**
 * Generate llms.txt markdown content
 *
 * Supports multi-file approach for large sites:
 * - Curated mode: Limited to key content (10 posts max)
 * - Full mode: All content (for /llms-full.txt)
 *
 * AUTO-POPULATES:
 * - Site title from WordPress settings
 * - Site description from WordPress tagline
 * - Posts/pages/products (based on mode)
 * - Sitemap reference
 * - Respects meta robots (noindex)
 *
 * @param array $config Configuration array
 * @param bool $is_full Generate full content (false = curated overview)
 * @return string Markdown content
 */
function digispot_generate_llms_txt_content($config, $is_full = false) {
    $content = '';

    // 1. H1 heading (auto from WordPress)
    $site_title = get_bloginfo('name');
    $content .= "# {$site_title}\n\n";

    // 2. Blockquote description (auto from WordPress tagline)
    $description = get_bloginfo('description');
    if (!empty($description)) {
        $content .= "> {$description}\n\n";
    }

    // Add reference to full version if this is curated
    if (!$is_full) {
        $full_url = home_url('/llms-full.txt');
        $content .= "> **For complete content**, see [llms-full.txt]({$full_url})\n\n";
    }

    // 3. Sitemap reference (ALWAYS include - best practice)
    $sitemap_url = home_url('/sitemap.xml');
    $content .= "## Sitemap\n\n";
    $content .= "- [XML Sitemap]({$sitemap_url}): Complete site index for search engines and AI crawlers\n\n";

    // 4. Key Pages (auto-select public pages)
    $pages = digispot_get_llms_txt_pages($config, $is_full);
    if (!empty($pages)) {
        $content .= "## Key Pages\n\n";
        foreach ($pages as $page) {
            // llms.txt: title + URL only, llms-full.txt: + description
            $description = $is_full ? $page['description'] : '';
            $content .= digispot_format_llms_txt_link($page['title'], $page['url'], $description);
        }
        $content .= "\n";
    }

    // 5. Articles (all articles in both versions, descriptions only in full)
    $posts = digispot_get_llms_txt_posts($config, $is_full);
    if (!empty($posts)) {
        $content .= "## Articles\n\n";
        foreach ($posts as $post) {
            // llms.txt: title + URL only, llms-full.txt: + description
            $description = $is_full ? $post['description'] : '';
            $content .= digispot_format_llms_txt_link($post['title'], $post['url'], $description);
        }
        $content .= "\n";
    }

    // 6. Products (auto-select if WooCommerce active)
    if (digispot_is_woocommerce_active()) {
        $products = digispot_get_llms_txt_products($config, $is_full);
        if (!empty($products)) {
            $content .= "## Products\n\n";
            foreach ($products as $product) {
                // llms.txt: title + URL only, llms-full.txt: + description
                $description = $is_full ? $product['description'] : '';
                $content .= digispot_format_llms_txt_link($product['title'], $product['url'], $description);
            }
        }
    }

    // 7. Custom post types (if enabled)
    if ($config['include_custom_post_types']) {
        $custom_posts = digispot_get_llms_txt_custom_post_types($config, $is_full);
        if (!empty($custom_posts)) {
            foreach ($custom_posts as $post_type => $items) {
                $post_type_obj = get_post_type_object($post_type);
                $type_label = $post_type_obj ? $post_type_obj->labels->name : ucfirst($post_type);
                $content .= "## {$type_label}\n\n";
                foreach ($items as $item) {
                    // llms.txt: title + URL only, llms-full.txt: + description
                    $description = $is_full ? $item['description'] : '';
                    $content .= digispot_format_llms_txt_link($item['title'], $item['url'], $description);
                }
                $content .= "\n";
            }
        }
    }

    return trim($content);
}

/**
 * Get posts for llms.txt
 *
 * Uses Digispot SEO meta fields for consistency:
 * - Title: _digispot_meta_title (or post title as fallback)
 * - Description: _digispot_meta_description (for llms-full.txt)
 *
 * AUTO-EXCLUDES:
 * - Posts marked noindex (via meta robots)
 * - Private/password protected posts
 * - Drafts and pending posts
 *
 * @param array $config Configuration
 * @param bool $is_full Full mode (includes all posts)
 * @return array Posts array
 */
function digispot_get_llms_txt_posts($config, $is_full = false) {
    // Always include all posts (both files include all, difference is description depth)
    $posts_per_page = $config['include_all_posts'] ? -1 : 50; // Limit to 50 if not all enabled

    $args = array(
        'post_type' => 'post',
        'post_status' => 'publish',
        'posts_per_page' => $posts_per_page,
        'orderby' => 'date',
        'order' => 'DESC',
        'has_password' => false, // Exclude password-protected
    );

    $query = new WP_Query($args);
    $posts = array();

    if ($query->have_posts()) {
        while ($query->have_posts()) {
            $query->the_post();
            $post_id = get_the_ID();

            // Auto-exclude posts marked noindex
            $meta_robots = get_post_meta($post_id, '_digispot_meta_robots', true);
            if (stripos($meta_robots, 'noindex') !== false) {
                continue; // Skip noindex posts
            }

            // Use Digispot SEO title for consistency (fallback to post title)
            $seo_title = get_post_meta($post_id, '_digispot_meta_title', true);
            $title = wp_specialchars_decode(!empty($seo_title) ? $seo_title : get_the_title(), ENT_QUOTES);

            // Use Digispot SEO meta description for consistency (for llms-full.txt)
            $seo_description = get_post_meta($post_id, '_digispot_meta_description', true);
            $description = '';
            if (!empty($seo_description)) {
                $description = $seo_description;
            } elseif (has_excerpt()) {
                $description = wp_trim_words(get_the_excerpt(), 30);
            } else {
                $content = get_the_content();
                $description = wp_trim_words(strip_shortcodes($content), 30);
            }

            $posts[] = array(
                'title' => $title,
                'url' => get_permalink(),
                'description' => $description,
            );
        }
        wp_reset_postdata();
    }

    return $posts;
}

/**
 * Get pages for llms.txt
 *
 * Uses Digispot SEO meta fields for consistency:
 * - Title: _digispot_meta_title (or page title as fallback)
 * - Description: _digispot_meta_description (for llms-full.txt)
 *
 * AUTO-INCLUDES: All published pages (smart default for SEO)
 * AUTO-EXCLUDES: Pages marked noindex, password-protected
 *
 * @param array $config Configuration
 * @param bool $is_full Full mode (unused, always includes all pages)
 * @return array Pages array
 */
function digispot_get_llms_txt_pages($config, $is_full = false) {
    $args = array(
        'post_type' => 'page',
        'post_status' => 'publish',
        'posts_per_page' => -1, // All pages (SEO best practice)
        'orderby' => 'menu_order',
        'order' => 'ASC',
        'has_password' => false,
    );

    $query = new WP_Query($args);
    $pages = array();

    if ($query->have_posts()) {
        while ($query->have_posts()) {
            $query->the_post();
            $post_id = get_the_ID();

            // Auto-exclude pages marked noindex
            $meta_robots = get_post_meta($post_id, '_digispot_meta_robots', true);
            if (stripos($meta_robots, 'noindex') !== false) {
                continue;
            }

            // Use Digispot SEO title for consistency (fallback to page title)
            $seo_title = get_post_meta($post_id, '_digispot_meta_title', true);
            $title = wp_specialchars_decode(!empty($seo_title) ? $seo_title : get_the_title(), ENT_QUOTES);

            // Use Digispot SEO meta description for consistency (for llms-full.txt)
            $seo_description = get_post_meta($post_id, '_digispot_meta_description', true);
            $description = '';
            if (!empty($seo_description)) {
                $description = $seo_description;
            } elseif (has_excerpt()) {
                $description = wp_trim_words(get_the_excerpt(), 30);
            }

            $pages[] = array(
                'title' => $title,
                'url' => get_permalink(),
                'description' => $description,
            );
        }
        wp_reset_postdata();
    }

    return $pages;
}

/**
 * Get products for llms.txt (WooCommerce)
 *
 * Uses Digispot SEO meta fields and WooCommerce data for consistency:
 * - Title: _digispot_meta_title (or product title as fallback)
 * - Description: _digispot_meta_description or short_description (for llms-full.txt)
 *
 * AUTO-INCLUDES: All products (or limited if setting disabled)
 * AUTO-EXCLUDES: Products marked noindex, hidden, private
 *
 * @param array $config Configuration
 * @param bool $is_full Full mode (includes all products)
 * @return array Products array
 */
function digispot_get_llms_txt_products($config, $is_full = false) {
    // Always include all products (or limit to 50 if setting disabled)
    $posts_per_page = $config['include_all_posts'] ? -1 : 50;

    $args = array(
        'post_type' => 'product',
        'post_status' => 'publish',
        'posts_per_page' => $posts_per_page,
        'orderby' => 'date',
        'order' => 'DESC',
        'has_password' => false,
        'meta_query' => array(
            array(
                'key' => '_visibility',
                'value' => 'hidden',
                'compare' => '!=',
            ),
        ),
    );

    $query = new WP_Query($args);
    $products = array();

    if ($query->have_posts()) {
        while ($query->have_posts()) {
            $query->the_post();
            $post_id = get_the_ID();

            // Auto-exclude products marked noindex
            $meta_robots = get_post_meta($post_id, '_digispot_meta_robots', true);
            if (stripos($meta_robots, 'noindex') !== false) {
                continue;
            }

            // Use Digispot SEO title for consistency (fallback to product title)
            $seo_title = get_post_meta($post_id, '_digispot_meta_title', true);
            $title = wp_specialchars_decode(!empty($seo_title) ? $seo_title : get_the_title(), ENT_QUOTES);

            // Use Digispot SEO meta description for consistency (for llms-full.txt)
            $seo_description = get_post_meta($post_id, '_digispot_meta_description', true);
            $description = '';
            if (!empty($seo_description)) {
                $description = $seo_description;
            } else {
                // Fallback to WooCommerce short description
                $product = wc_get_product($post_id);
                if ($product) {
                    $short_desc = $product->get_short_description();
                    if (!empty($short_desc)) {
                        $description = wp_trim_words(wp_strip_all_tags($short_desc), 30);
                    } else {
                        $description = wp_trim_words(wp_strip_all_tags($product->get_description()), 30);
                    }
                }
            }

            $products[] = array(
                'title' => $title,
                'url' => get_permalink(),
                'description' => $description,
            );
        }
        wp_reset_postdata();
    }

    return $products;
}

/**
 * Get custom post types for llms.txt
 *
 * AUTO-INCLUDES: Portfolios, Testimonials, etc.
 * AUTO-EXCLUDES: Built-in types (post, page, attachment), WooCommerce product, noindex items
 *
 * @param array $config Configuration
 * @param bool $is_full Full mode (all items) vs curated (10 items)
 * @return array Custom post types grouped by type
 */
function digispot_get_llms_txt_custom_post_types($config, $is_full = false) {
    // Get all public custom post types
    $post_types = get_post_types(array(
        'public' => true,
        '_builtin' => false,
    ), 'names');

    // Exclude WooCommerce product (handled separately)
    $post_types = array_diff($post_types, array('product'));

    if (empty($post_types)) {
        return array();
    }

    $results = array();
    $posts_per_page = ($is_full || $config['include_all_posts']) ? -1 : 10;

    foreach ($post_types as $post_type) {
        $args = array(
            'post_type' => $post_type,
            'post_status' => 'publish',
            'posts_per_page' => $posts_per_page,
            'orderby' => 'date',
            'order' => 'DESC',
            'has_password' => false,
        );

        $query = new WP_Query($args);
        $items = array();

        if ($query->have_posts()) {
            while ($query->have_posts()) {
                $query->the_post();
                $post_id = get_the_ID();

                // Auto-exclude noindex
                $meta_robots = get_post_meta($post_id, '_digispot_meta_robots', true);
                if (stripos($meta_robots, 'noindex') !== false) {
                    continue;
                }

                // Use Digispot SEO title for consistency (fallback to post title)
                $seo_title = get_post_meta($post_id, '_digispot_meta_title', true);
                $title = wp_specialchars_decode(!empty($seo_title) ? $seo_title : get_the_title(), ENT_QUOTES);

                // Use Digispot SEO meta description for consistency (for llms-full.txt)
                $seo_description = get_post_meta($post_id, '_digispot_meta_description', true);
                $description = '';
                if (!empty($seo_description)) {
                    $description = $seo_description;
                } elseif (has_excerpt()) {
                    $description = wp_trim_words(get_the_excerpt(), 30);
                } else {
                    $content = get_the_content();
                    $description = wp_trim_words(strip_shortcodes($content), 30);
                }

                $items[] = array(
                    'title' => $title,
                    'url' => get_permalink(),
                    'description' => $description,
                );
            }
            wp_reset_postdata();
        }

        if (!empty($items)) {
            $results[$post_type] = $items;
        }
    }

    return $results;
}

/**
 * Check if WooCommerce is active
 *
 * @return bool
 */
function digispot_is_woocommerce_active() {
    return class_exists('WooCommerce');
}

/**
 * Format a link for llms.txt markdown
 *
 * @param string $title Link title
 * @param string $url Link URL
 * @param string $description Link description
 * @return string Formatted markdown line
 */
function digispot_format_llms_txt_link($title, $url, $description = '') {
    $line = "- [{$title}]({$url})";
    if (!empty($description)) {
        $line .= ": {$description}";
    }
    return $line . "\n";
}

/**
 * Clear llms.txt cache
 * Called when content is published or llms.txt settings change
 * Clears both curated and full versions
 */
function digispot_clear_llms_txt_cache() {
    delete_transient('digispot_llms_txt');
    delete_transient('digispot_llms_txt_full');
}

/**
 * Auto-regenerate llms.txt on content publish
 * Mirrors sitemap behavior for consistency
 */
function digispot_llms_txt_auto_regenerate($post_id) {
    // Skip autosaves and revisions
    if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
        return;
    }

    // Only clear cache for published posts/pages
    $post_type = get_post_type($post_id);
    $post_status = get_post_status($post_id);

    if (in_array($post_type, array('post', 'page', 'product')) && $post_status === 'publish') {
        digispot_clear_llms_txt_cache();
    }
}
add_action('save_post', 'digispot_llms_txt_auto_regenerate', 10, 1);
