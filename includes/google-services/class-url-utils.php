<?php
/**
 * URL Utilities for Google Services
 *
 * Standardizes slug extraction and URL normalization across all sync services
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_URL_Utils {

    /**
     * Extract standardized slug from URL for correlation across all data sources
     *
     * This ensures that URLs from different Google services (GSC, GA4, GBP)
     * that point to the same page are stored with the same slug-based key.
     *
     * Examples:
     * - https://example.com/blog/my-post → "blog/my-post"
     * - http://example.com/blog/my-post/ → "blog/my-post"
     * - /blog/my-post → "blog/my-post"
     * - sc-domain:example.com → md5 hash (fallback)
     *
     * @param string $url Full URL or path
     * @return string Slug (path without domain/trailing slash) or MD5 fallback
     */
    public static function get_slug_key($url) {
        // Handle empty URLs
        if (empty($url)) {
            return md5($url);
        }

        // If it's a domain-level property (sc-domain:example.com), use MD5
        if (strpos($url, 'sc-domain:') === 0) {
            return md5($url);
        }

        // Parse URL to extract path
        $parsed = wp_parse_url($url);

        // Get path, default to empty string if not present
        $path = isset($parsed['path']) ? $parsed['path'] : '';

        // Remove leading and trailing slashes
        $slug = trim($path, '/');

        // If no path (homepage), use special identifier
        if (empty($slug)) {
            return '__homepage__';
        }

        // Normalize: convert to lowercase, remove query params
        $slug = strtolower($slug);

        // Remove trailing .html, .php extensions if present
        $slug = preg_replace('/\.(html|php|htm)$/', '', $slug);

        return $slug;
    }

    /**
     * Try to find WordPress post ID from URL
     *
     * Attempts multiple methods:
     * 1. url_to_postid() - WordPress built-in
     * 2. get_page_by_path() - Slug-based lookup
     * 3. Direct query by post_name
     *
     * @param string $url Full URL
     * @param string $slug Pre-extracted slug (optional)
     * @return int|null Post ID or null if not found
     */
    public static function find_post_id($url, $slug = null) {
        // Extract slug if not provided
        if ($slug === null) {
            $slug = self::get_slug_key($url);
        }

        // Skip special cases
        if ($slug === '__homepage__' || '' === (string) $slug) {
            return null;
        }

        // Method 1: Try WordPress built-in function
        $post_id = url_to_postid($url);
        if ($post_id) {
            return $post_id;
        }

        // Method 2: Try finding by slug directly
        if (!empty($slug)) {
            // Handle nested paths (e.g., "category/post-name")
            $post = get_page_by_path($slug, OBJECT, ['post', 'page', 'product']);
            if ($post) {
                return $post->ID;
            }

            // Method 3: Try just the last segment as post_name — but never for an
            // archive address (/category/blog/ is not the "blog" page).
            $segments = explode('/', $slug);
            if (count($segments) > 1 && self::is_archive_base($segments[0])) {
                return null;
            }
            $post_name = end($segments);

            global $wpdb;
            $post_id = $wpdb->get_var($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts}
                WHERE post_name = %s
                AND post_status = 'publish'
                AND post_type IN ('post', 'page', 'product')
                LIMIT 1",
                $post_name
            ));

            if ($post_id) {
                return (int) $post_id;
            }
        }

        return null;
    }

    /** First path segment of a taxonomy, author or pagination address. */
    private static function is_archive_base($segment) {
        $bases = array('author', 'page', 'tag', 'category', 'feed', 'search', 'comments');
        foreach (array(get_option('category_base'), get_option('tag_base')) as $base) {
            if ($base) {
                $bases[] = trim((string) $base, '/');
            }
        }
        foreach (get_taxonomies(array('public' => true), 'objects') as $tax) {
            if (!empty($tax->rewrite['slug'])) {
                $bases[] = trim((string) $tax->rewrite['slug'], '/');
            }
        }
        return in_array(strtolower((string) $segment), array_map('strtolower', $bases), true);
    }

    /**
     * Normalize URL for comparison
     *
     * Ensures URLs from different sources can be compared properly
     *
     * @param string $url URL to normalize
     * @return string Normalized URL
     */
    public static function normalize_url($url) {
        // Remove protocol
        $url = preg_replace('#^https?://#i', '', $url);

        // Remove www.
        $url = preg_replace('#^www\.#i', '', $url);

        // Remove trailing slash
        $url = rtrim($url, '/');

        // Convert to lowercase
        $url = strtolower($url);

        return $url;
    }
}
