<?php

/**
 * LLMs.txt Generation for Digispot AI Plugin
 *
 * Handles virtual /llms.txt file generation for AI crawlers
 * Markdown index of the site for AI assistants (llmstxt.org proposal).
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
    add_action('digispot_llms_txt_rebuild', 'digispot_llms_txt_rebuild', 10, 1);
}

/**
 * Serve llms.txt content when requested
 * - /llms.txt: short curated index with descriptions
 * - /llms-full.txt: the page text itself
 */
function digispot_serve_llms_txt() {
    // Handle /llms.txt or /llms-full.txt requests
    $request_uri  = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
    $request_path = trim((string) wp_parse_url($request_uri, PHP_URL_PATH), '/');
    // A site in a subdirectory (example.com/blog) serves /blog/llms.txt.
    $home_path = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
    if ('' !== $home_path && 0 === strpos($request_path, $home_path . '/')) {
        $request_path = substr($request_path, strlen($home_path) + 1);
    }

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

    // A fresh copy is served as is. A stale copy (content changed since) is
    // served while cron rebuilds it, so a crawler hit never pays for the build.
    // Only the very first request builds inline, under a lock.
    $content = digispot_llms_txt_stored($is_full);
    if (false === get_transient(digispot_llms_txt_fresh_key($is_full))) {
        if (false !== $content) {
            if (!wp_next_scheduled('digispot_llms_txt_rebuild', array($is_full))) {
                wp_schedule_single_event(time(), 'digispot_llms_txt_rebuild', array($is_full));
            }
        } else {
            $content = digispot_llms_txt_rebuild($is_full);
            if (false === $content) {
                status_header(503);
                header('Retry-After: 30');
                exit;
            }
        }
    }

    status_header(200);
    header('Content-Type: text/markdown; charset=UTF-8');
    header('Cache-Control: public, max-age=3600');
    echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw text/markdown response body; escaping would corrupt the output.
    exit;
}

/** Transient that marks the stored copy as current (cleared on content changes). */
function digispot_llms_txt_fresh_key($is_full) {
    return $is_full ? 'digispot_llms_txt_full' : 'digispot_llms_txt';
}

/** Last built copy (option, not autoloaded), or false. */
function digispot_llms_txt_stored($is_full) {
    $stored = get_option($is_full ? 'digispot_llms_txt_full_copy' : 'digispot_llms_txt_copy', false);
    return is_string($stored) && '' !== $stored ? $stored : false;
}

/**
 * Build and store one file. One build at a time per file: a second caller
 * gets false (the first build's copy follows).
 *
 * @param bool $is_full llms-full.txt.
 * @return string|false
 */
function digispot_llms_txt_rebuild($is_full = false) {
    $is_full = (bool) $is_full;
    $lock    = $is_full ? 'digispot_llms_txt_full_lock' : 'digispot_llms_txt_lock';
    $held    = (int) get_option($lock, 0);
    if ($held && $held > time() - 10 * MINUTE_IN_SECONDS) {
        return false;
    }
    if ($held) {
        delete_option($lock); // A build that died (fatal, timeout) left it behind.
    }
    if (!add_option($lock, time(), '', false)) {
        return false;
    }
    try {
        $content = digispot_generate_llms_txt_content(digispot_get_llms_txt_config(), $is_full);
        update_option($is_full ? 'digispot_llms_txt_full_copy' : 'digispot_llms_txt_copy', $content, false);
        set_transient(digispot_llms_txt_fresh_key($is_full), 1, HOUR_IN_SECONDS);
        return $content;
    } finally {
        delete_option($lock);
    }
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

    $row = $wpdb->get_row("SELECT * FROM $table_name ORDER BY id DESC LIMIT 1", ARRAY_A);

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

/** Most llms-full.txt bytes: stored in one option and sent in one response. */
const DIGISPOT_LLMS_FULL_MAX_BYTES = 2097152;

/**
 * Most items per post type in llms-full.txt, even with "include all posts":
 * at a few hundred bytes per entry the byte cap is reached well before this,
 * so a 20,000-post site never lists (or renders) items that cannot fit.
 */
const DIGISPOT_LLMS_FULL_MAX_ITEMS = 5000;

/**
 * Generate llms.txt / llms-full.txt (llmstxt.org layout).
 *
 * - /llms.txt: a short, curated index. H1 site name, tagline as blockquote,
 *   then sections of "- [Title](url): description": key pages (50, menu
 *   order), the newest 50 articles and products, 10 of each other public
 *   type. "## Optional" points at llms-full.txt and the XML sitemap.
 * - /llms-full.txt: the page text itself, as markdown, for every page plus
 *   the posts/products/custom types the settings include, up to
 *   DIGISPOT_LLMS_FULL_MAX_BYTES.
 *
 * Only indexable items (same rule as the XML sitemap) are listed.
 *
 * @param array $config  Configuration array.
 * @param bool  $is_full Generate llms-full.txt.
 * @return string Markdown content
 */
function digispot_generate_llms_txt_content($config, $is_full = false) {
    $content = '# ' . digispot_llms_txt_line(get_bloginfo('name')) . "\n\n";
    $tagline = digispot_llms_txt_line(get_bloginfo('description'));
    if ('' !== $tagline) {
        $content .= "> {$tagline}\n\n";
    }

    $sections = digispot_llms_txt_sections($config, $is_full);

    if ($is_full) {
        $content .= sprintf("Full text of this site's public pages, for AI assistants. The short index is at %s.\n\n", home_url('/llms.txt'));
        $budget    = DIGISPOT_LLMS_FULL_MAX_BYTES - strlen($content);
        $truncated = false;
        foreach ($sections as $label => $items) {
            $chunk = "## {$label}\n\n";
            foreach ($items as $item) {
                // Page text is rendered only for entries written, so the work
                // stops with the byte cap.
                $body  = digispot_llms_txt_markdown(get_post($item['id']));
                $entry = '### ' . $item['title'] . "\n\nURL: " . $item['url'] . "\n\n" . ('' !== $body ? $body : $item['description']) . "\n\n";
                if (strlen($chunk) + strlen($entry) > $budget) {
                    $truncated = true;
                    break;
                }
                $chunk .= $entry;
            }
            $content .= $chunk;
            $budget  -= strlen($chunk);
            if ($truncated) {
                $content .= sprintf("_This file stops here to stay a manageable size. Every page is listed at %s._\n", home_url('/llms.txt'));
                break;
            }
        }
        return trim($content);
    }

    foreach ($sections as $label => $items) {
        $content .= "## {$label}\n\n";
        foreach ($items as $item) {
            $content .= digispot_format_llms_txt_link($item['title'], $item['url'], $item['description']);
        }
        $content .= "\n";
    }

    // "Optional" per llmstxt.org: links a reader can skip when context is short.
    $optional = array(
        digispot_format_llms_txt_link('Full text', home_url('/llms-full.txt'), 'the text of every page listed here, in one markdown file'),
    );
    $sitemap = digispot_llms_txt_sitemap_url();
    if ('' !== $sitemap) {
        $optional[] = digispot_format_llms_txt_link('XML sitemap', $sitemap, 'every indexable URL on the site');
    }
    $content .= "## Optional\n\n" . implode('', $optional);

    return trim($content);
}

/**
 * Items per section, keyed by heading. llms.txt keeps each section short;
 * llms-full.txt takes the settings' full set and the page text.
 *
 * @return array<string, array>
 */
function digispot_llms_txt_sections($config, $is_full) {
    $sections = array();
    $pages    = digispot_get_llms_txt_pages($config, $is_full);
    if ($pages) {
        $sections['Key pages'] = $pages;
    }
    $posts = digispot_get_llms_txt_posts($config, $is_full);
    if ($posts) {
        $sections['Articles'] = $posts;
    }
    if (digispot_is_woocommerce_active()) {
        $products = digispot_get_llms_txt_products($config, $is_full);
        if ($products) {
            $sections['Products'] = $products;
        }
    }
    if (!empty($config['include_custom_post_types'])) {
        foreach (digispot_get_llms_txt_custom_post_types($config, $is_full) as $post_type => $items) {
            $type_obj = get_post_type_object($post_type);
            $label    = $type_obj ? $type_obj->labels->name : ucfirst($post_type);
            $sections[digispot_llms_txt_line($label)] = $items;
        }
    }
    return $sections;
}

/**
 * The site's XML sitemap: Digispot's when its sitemap module serves
 * /sitemap.xml, else WordPress core's, else '' (no sitemap to point at).
 */
function digispot_llms_txt_sitemap_url() {
    $ours = function_exists('digispot_module_enabled') && digispot_module_enabled('sitemap')
        && (!class_exists('Digispot_Head_Manager') || Digispot_Head_Manager::owns_head());
    if ($ours) {
        return home_url('/sitemap.xml');
    }
    if (function_exists('get_sitemap_url')) {
        $core = get_sitemap_url('index');
        if ($core) {
            return (string) $core;
        }
    }
    return '';
}

/** One line of plain text (no markup, no line breaks). */
function digispot_llms_txt_line($text) {
    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags((string) $text), ENT_QUOTES, 'UTF-8')));
}

/**
 * Page text as light markdown: headings, list items and paragraphs kept,
 * every other tag, shortcode and script dropped. Builders' leftover
 * [shortcode] markup (Divi, WPBakery) is removed too.
 *
 * @param WP_Post|null $post Post.
 * @return string
 */
function digispot_llms_txt_markdown($post) {
    if (!$post instanceof WP_Post) {
        return '';
    }
    $html = (string) $post->post_content;
    if (function_exists('has_blocks') && has_blocks($html)) {
        // Dynamic blocks read the global post; a render callback that echoes
        // must not leak into the response.
        $previous        = $GLOBALS['post'] ?? null;
        $GLOBALS['post'] = $post;
        setup_postdata($post);
        ob_start();
        $html = do_blocks($html);
        ob_end_clean();
        $GLOBALS['post'] = $previous;
        if ($previous instanceof WP_Post) {
            setup_postdata($previous);
        }
    }
    $html = strip_shortcodes($html);
    $html = (string) preg_replace('/\[\/?[a-zA-Z][\w-]*[^\]]*\]/', ' ', $html);
    $html = (string) preg_replace('#<(script|style|noscript|svg|iframe|form)\b[^>]*>.*?</\1>#is', ' ', $html);
    $html = (string) preg_replace_callback(
        '#<h([1-6])\b[^>]*>(.*?)</h\1>#is',
        static function ($m) {
            // Page headings sit under the entry's own "###".
            return "\n\n" . str_repeat('#', min(6, 3 + (int) $m[1])) . ' ' . digispot_llms_txt_line($m[2]) . "\n\n";
        },
        $html
    );
    $html = (string) preg_replace_callback(
        '#<li\b[^>]*>(.*?)</li>#is',
        static function ($m) {
            return "\n- " . digispot_llms_txt_line($m[1]);
        },
        $html
    );
    $html = (string) preg_replace('#<br\s*/?>#i', "\n", $html);
    $html = (string) preg_replace('#</(p|div|ul|ol|table|tr|blockquote|figure|section)>#i', "\n\n", $html);
    $text = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES, 'UTF-8');
    $text = (string) preg_replace('/[ \t]+/u', ' ', $text);
    $text = (string) preg_replace('/ *\n */u', "\n", $text);
    $text = (string) preg_replace('/\n{3,}/u', "\n\n", $text);
    return trim($text);
}

/**
 * Published items of one post type for llms.txt, read in batches of ids so
 * memory stays flat on large sites (each batch's post and meta caches are
 * dropped before the next one).
 *
 * Title: Digispot SEO title, else the post title. Description (llms-full.txt):
 * Digispot meta description, else the excerpt, else (when $from_content) the
 * opening words of the content. Skips noindex and password-protected items.
 *
 * @param string   $post_type    Post type.
 * @param int      $limit        Most items; -1 = all.
 * @param string   $orderby      WP_Query orderby.
 * @param string   $order        ASC|DESC.
 * @param bool     $from_content Fall back to the content for the description.
 * @param callable $description  Optional fallback( int $post_id ): string before the content one.
 * @return array<int, array{id:int, title:string, url:string, description:string}>
 */
function digispot_llms_txt_items($post_type, $limit, $orderby, $order, $from_content, $description = null) {
    // Same rule as the XML sitemap: noindex (own or post-type default, or
    // another SEO plugin's), canonicalised elsewhere, or excluded there.
    $generator = class_exists('Digispot_Sitemap_Generator') ? new Digispot_Sitemap_Generator() : null;
    $excluded  = $generator ? Digispot_Sitemap_Generator::excluded_id_map(json_decode((string) get_option('digispot_exclude_posts', '[]'), true)) : array();
    $items  = array();
    $batch  = 200;
    $offset = 0;
    do {
        $per = $limit < 0 ? $batch : min($batch, $limit - count($items));
        if ($per <= 0) {
            break;
        }
        $args = array(
            'post_type'              => $post_type,
            'post_status'            => 'publish',
            'posts_per_page'         => $per,
            'offset'                 => $offset,
            'orderby'                => $orderby,
            'order'                  => $order,
            'has_password'           => false,
            'fields'                 => 'ids',
            'no_found_rows'          => true,
            'ignore_sticky_posts'    => true,
            'suppress_filters'       => false,
        );
        if ('product' === $post_type) {
            $args['tax_query'] = array(
                array(
                    'taxonomy' => 'product_visibility',
                    'field'    => 'name',
                    'terms'    => array('exclude-from-catalog', 'exclude-from-search'),
                    'operator' => 'NOT IN',
                ),
            );
        }
        $ids = get_posts($args);
        if (!$ids) {
            break;
        }
        _prime_post_caches($ids, false, true);
        foreach ($ids as $post_id) {
            $post = get_post($post_id);
            if ($generator) {
                if (isset($excluded[$post_id]) || !$generator->is_indexable_post($post)) {
                    continue;
                }
            } elseif (false !== stripos((string) get_post_meta($post_id, '_digispot_meta_robots', true), 'noindex')) {
                continue;
            }
            $seo_title = (string) get_post_meta($post_id, '_digispot_meta_title', true);
            $text      = (string) get_post_meta($post_id, '_digispot_meta_description', true);
            if ('' === $text && '' !== trim((string) $post->post_excerpt)) {
                $text = wp_trim_words($post->post_excerpt, 30);
            }
            if ('' === $text && $description) {
                $text = (string) call_user_func($description, $post_id);
            }
            if ('' === $text && $from_content) {
                // Page builders leave their own [shortcode] markup behind (Divi, WPBakery).
                $text = wp_trim_words(preg_replace('/\[\/?[a-zA-Z][\w-]*[^\]]*\]/', ' ', strip_shortcodes((string) $post->post_content)), 30);
            }
            $items[] = array(
                'id'          => (int) $post_id,
                'title'       => digispot_llms_txt_line('' !== $seo_title ? $seo_title : get_the_title($post)),
                'url'         => get_permalink($post),
                'description' => digispot_llms_txt_line($text),
            );
        }
        foreach ($ids as $post_id) {
            wp_cache_delete($post_id, 'posts');
            wp_cache_delete($post_id, 'post_meta');
        }
        $offset += count($ids);
    } while (count($ids) === $per && ($limit < 0 || count($items) < $limit));
    return $items;
}

/** Posts: the newest 50 in llms.txt; in llms-full.txt all of them when "include all posts" is on. */
function digispot_get_llms_txt_posts($config, $is_full = false) {
    $limit = ($is_full && !empty($config['include_all_posts'])) ? DIGISPOT_LLMS_FULL_MAX_ITEMS : 50;
    return digispot_llms_txt_items('post', $limit, 'date', 'DESC', true);
}

/** Pages in menu order: the first 50 in llms.txt, all of them (up to DIGISPOT_LLMS_FULL_MAX_ITEMS) in llms-full.txt. */
function digispot_get_llms_txt_pages($config, $is_full = false) {
    return digispot_llms_txt_items('page', $is_full ? DIGISPOT_LLMS_FULL_MAX_ITEMS : 50, 'menu_order', 'ASC', true);
}

/** WooCommerce products visible in the catalog; description falls back to the short description. */
function digispot_get_llms_txt_products($config, $is_full = false) {
    return digispot_llms_txt_items(
        'product',
        ($is_full && !empty($config['include_all_posts'])) ? DIGISPOT_LLMS_FULL_MAX_ITEMS : 50,
        'date',
        'DESC',
        false,
        static function ($post_id) {
            $product = function_exists('wc_get_product') ? wc_get_product($post_id) : null;
            if (!$product) {
                return '';
            }
            $text = (string) $product->get_short_description();
            if ('' === trim($text)) {
                $text = (string) $product->get_description();
            }
            return wp_trim_words(wp_strip_all_tags($text), 30);
        }
    );
}

/**
 * Public custom post types (not product, which has its own section), grouped
 * by type: 10 each in llms.txt; in llms-full.txt all of them when "include
 * all posts" is on, else 50.
 */
function digispot_get_llms_txt_custom_post_types($config, $is_full = false) {
    $post_types = array_diff(get_post_types(array('public' => true, '_builtin' => false), 'names'), array('product'));
    $limit      = $is_full ? (!empty($config['include_all_posts']) ? DIGISPOT_LLMS_FULL_MAX_ITEMS : 50) : 10;
    $results    = array();
    foreach ($post_types as $post_type) {
        $items = digispot_llms_txt_items($post_type, $limit, 'date', 'DESC', true);
        if ($items) {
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
 * Mark both llms.txt files out of date: the next request serves the stored
 * copy and cron rebuilds it. A settings change also drops the copies, so the
 * old settings are never served.
 *
 * @param bool $drop_copies Delete the stored copies too.
 */
function digispot_clear_llms_txt_cache($drop_copies = false) {
    delete_transient('digispot_llms_txt');
    delete_transient('digispot_llms_txt_full');
    if ($drop_copies) {
        delete_option('digispot_llms_txt_copy');
        delete_option('digispot_llms_txt_full_copy');
    }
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

    if (is_post_type_viewable($post_type) && $post_status === 'publish') {
        digispot_clear_llms_txt_cache();
    }
}
add_action('save_post', 'digispot_llms_txt_auto_regenerate', 10, 1);

/** A published item left (draft, private, trash): drop it from llms.txt too. */
function digispot_llms_txt_on_unpublish($new_status, $old_status, $post) {
    if ('publish' === $old_status && 'publish' !== $new_status && $post instanceof WP_Post && is_post_type_viewable($post->post_type)) {
        digispot_clear_llms_txt_cache();
    }
}
add_action('transition_post_status', 'digispot_llms_txt_on_unpublish', 10, 3);
