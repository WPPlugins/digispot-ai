<?php
/**
 * Page Detail Helper Functions
 *
 * Provides utility functions for enhanced page detail API responses.
 * Extracts content analysis, technical SEO, and links data from WordPress content.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/api
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Page_Detail_Helpers {

    /**
     * Extract headings (H1-H6) from HTML content
     *
     * @param string $content HTML content
     * @param string|null $focus_keyword Optional focus keyword to check
     * @return array Array of heading objects
     */
    public static function parse_headings($content, $focus_keyword = null) {
        $headings = array();

        if (empty($content)) {
            return $headings;
        }

        // Use DOMDocument to parse HTML
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $content, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

        // Extract H1-H6 tags
        for ($level = 1; $level <= 6; $level++) {
            $tags = $dom->getElementsByTagName("h{$level}");

            foreach ($tags as $tag) {
                $text = trim($tag->textContent);

                if (empty($text)) {
                    continue;
                }

                $has_keyword = false;
                if (!empty($focus_keyword)) {
                    $has_keyword = stripos($text, $focus_keyword) !== false;
                }

                $headings[] = array(
                    'level' => $level,
                    'text' => $text,
                    'hasKeyword' => $has_keyword
                );
            }
        }

        return $headings;
    }

    /**
     * Count words in HTML content (excluding HTML tags)
     *
     * @param string $content HTML content
     * @return int Word count
     */
    public static function count_words($content) {
        // Strip HTML tags and decode entities
        $text = wp_strip_all_tags($content);
        $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');

        // Count words
        return str_word_count($text);
    }

    /**
     * Extract schema markup from post meta or content
     *
     * @param int $post_id Post ID
     * @return string|null JSON-LD schema markup
     */
    public static function get_schema_markup($post_id) {
        // Try to get from Digispot meta first
        $schema = get_post_meta($post_id, '_digispot_schema_markup', true);

        if (!empty($schema)) {
            return $schema;
        }

        // Try to extract from content
        $post = get_post($post_id);
        if (!$post) {
            return null;
        }

        $content = $post->post_content;

        // Look for schema.org JSON-LD scripts
        $pattern = '/<script[^>]*type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is';
        if (preg_match($pattern, $content, $matches)) {
            return trim($matches[1]);
        }

        return null;
    }

    /**
     * Parse links data from SEO issues
     *
     * @param int $post_id Post ID
     * @return array Links analysis data
     */
    public static function parse_links_data($post_id) {
        global $wpdb;
        $issues_table = $wpdb->prefix . 'digispot_seo_issues';

        $data = array(
            'internalLinks' => 0,
            'externalLinks' => 0,
            'brokenLinks' => 0,
            'followLinks' => 0,
            'nofollowLinks' => 0
        );

        // Get issues for this post
        $issues = $wpdb->get_results($wpdb->prepare(
            "SELECT checker_id, data FROM {$issues_table} WHERE post_id = %d AND status = 'active'",
            $post_id
        ));

        foreach ($issues as $issue) {
            $issue_data = json_decode($issue->data, true);

            switch ($issue->checker_id) {
                case 'internal-links':
                    $data['internalLinks'] = isset($issue_data['count']) ? intval($issue_data['count']) : 0;
                    break;

                case 'external-links':
                    $data['externalLinks'] = isset($issue_data['count']) ? intval($issue_data['count']) : 0;
                    break;

                case 'broken-links':
                    if (isset($issue_data['broken_links'])) {
                        $data['brokenLinks'] = count($issue_data['broken_links']);
                    }
                    break;
            }
        }

        // Calculate follow/nofollow (assume all are follow for now)
        $data['followLinks'] = $data['internalLinks'] + $data['externalLinks'];

        return $data;
    }

    /**
     * Get SEO analysis data for a post
     *
     * @param int $post_id Post ID
     * @return array|null SEO analysis data
     */
    public static function get_seo_analysis($post_id) {
        global $wpdb;
        $analysis_table = $wpdb->prefix . 'digispot_seo_analysis';

        $analysis = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$analysis_table} WHERE post_id = %d",
            $post_id
        ), ARRAY_A);

        return $analysis;
    }

    /**
     * Get Open Graph tags for a post
     *
     * @param int $post_id Post ID
     * @return array OG tags data
     */
    public static function get_og_tags($post_id) {
        $post = get_post($post_id);

        if (!$post) {
            return array();
        }

        // Get meta values
        $og_title = get_post_meta($post_id, '_digispot_meta_title', true);
        $og_description = get_post_meta($post_id, '_digispot_meta_description', true);

        // Get featured image
        $og_image = get_the_post_thumbnail_url($post_id, 'large');

        // Fallback to defaults
        if (empty($og_title)) {
            $og_title = get_the_title($post_id);
        }

        if (empty($og_description)) {
            $og_description = wp_trim_words(wp_strip_all_tags($post->post_content), 30, '...');
        }

        return array(
            'title' => $og_title,
            'description' => $og_description,
            'image' => $og_image ?: '',
            'type' => 'article',
            'url' => get_permalink($post_id)
        );
    }

    /**
     * Build complete SEO analysis data for a page
     *
     * @param int $post_id Post ID
     * @return array SEO analysis data
     */
    public static function get_page_seo_analysis($post_id) {
        $post = get_post($post_id);

        if (!$post) {
            return null;
        }

        // Get SEO analysis data
        $analysis = self::get_seo_analysis($post_id);

        // Get post content
        $content = apply_filters('the_content', $post->post_content);

        // Extract headings
        $focus_keyword = isset($analysis['focus_keyword']) ? $analysis['focus_keyword'] : null;
        $headings = self::parse_headings($content, $focus_keyword);

        // Count words (use analysis data if available, otherwise calculate)
        $word_count = isset($analysis['word_count']) && $analysis['word_count'] > 0
            ? intval($analysis['word_count'])
            : self::count_words($content);

        // Build content analysis data
        $content_analysis = array(
            'wordCount' => $word_count,
            'focusKeyword' => $focus_keyword,
            'keywordDensity' => isset($analysis['keyword_density']) ? floatval($analysis['keyword_density']) : 0,
            'keywordInTitle' => isset($analysis['keyword_in_title']) ? (bool)$analysis['keyword_in_title'] : false,
            'keywordInDescription' => isset($analysis['keyword_in_description']) ? (bool)$analysis['keyword_in_description'] : false,
            'keywordInContent' => isset($analysis['keyword_in_content']) ? (bool)$analysis['keyword_in_content'] : false,
            'headings' => $headings,
            'readingTime' => $word_count > 0 ? ceil($word_count / 200) : 0
        );

        // Get schema markup
        $schema_markup = self::get_schema_markup($post_id);

        // Get canonical URL
        $canonical_url = get_post_meta($post_id, '_digispot_canonical_url', true);
        if (empty($canonical_url)) {
            $canonical_url = get_permalink($post_id);
        }

        // Build technical SEO data
        $technical_seo = array(
            'hasSchema' => !empty($schema_markup),
            'schemaMarkup' => $schema_markup,
            'hasCanonical' => !empty($canonical_url),
            'canonicalUrl' => $canonical_url,
            'hasOgImage' => has_post_thumbnail($post_id),
            'ogTags' => self::get_og_tags($post_id),
            'metaRobots' => array(
                'index' => $post->post_status === 'publish',
                'follow' => true
            ),
            'inSitemap' => $post->post_status === 'publish',
            'httpsEnabled' => is_ssl()
        );

        // Build links analysis data
        $links_analysis = self::parse_links_data($post_id);

        // Build readability data
        $readability = array(
            'score' => isset($analysis['readability_score']) ? floatval($analysis['readability_score']) : 0,
            'issues' => array()
        );

        // Get basic page info
        $page_info = array(
            'id' => $post->ID,
            'title' => get_the_title($post_id),
            'url' => get_permalink($post_id),
            'slug' => $post->post_name,
            'score' => isset($analysis['overall_score']) ? intval($analysis['overall_score']) : 0,
            'issues' => isset($analysis['total_issues']) ? intval($analysis['total_issues']) : 0,
            // Presence of a last_analyzed timestamp is what the SPA uses to
            // resolve crawl status (analyzed => Success, missing => Pending).
            'lastAnalyzed' => !empty($analysis['last_analyzed']) ? $analysis['last_analyzed'] : null
        );

        return array_merge($page_info, array(
            'contentAnalysis' => $content_analysis,
            'technicalSEO' => $technical_seo,
            'linksAnalysis' => $links_analysis,
            'readability' => $readability
        ));
    }
}

