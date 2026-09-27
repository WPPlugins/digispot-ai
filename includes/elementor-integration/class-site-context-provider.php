<?php
/**
 * Site Context Provider
 *
 * Provides site awareness (published pages, navigation links, blog posts)
 * and intelligent internal linking resolution so generated pages have functional
 * internal links and buttons.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/elementor-integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Site_Context_Provider {

    /**
     * Get published pages on this site for internal linking awareness.
     *
     * @return array<int, array{id:int, title:string, slug:string, url:string}>
     */
    public function get_site_pages() {
        if (!function_exists('get_pages')) {
            return array();
        }

        $pages = get_pages(array(
            'post_status'    => 'publish',
            'posts_per_page' => 20,
            'hierarchical'   => 0,
        ));

        if (!is_array($pages) || empty($pages)) {
            return array();
        }

        $out = array();
        foreach ($pages as $page) {
            $out[] = array(
                'id'    => (int) $page->ID,
                'title' => (string) $page->post_title,
                'slug'  => (string) $page->post_name,
                'url'   => (string) get_permalink($page->ID),
            );
        }

        return $out;
    }

    /**
     * Map common key actions to existing pages or reliable anchors.
     *
     * @param string $context_mode 'site' (inherit site profile/pages) or 'fresh' (standalone anchors)
     * @return array<string, string> Key actions mapped to URLs
     */
    public function get_action_link_map($context_mode = 'site') {
        // In fresh mode, always use clean, functional section anchors
        if ('fresh' === $context_mode) {
            return array(
                'booking'  => '#booking',
                'contact'  => '#contact',
                'services' => '#services',
                'fleet'    => '#fleet',
                'about'    => '#why-us',
                'reviews'  => '#reviews',
            );
        }

        $pages = $this->get_site_pages();
        $map   = array(
            'booking'  => '#booking',
            'contact'  => '#contact',
            'services' => '#services',
            'fleet'    => '#fleet',
            'about'    => '#about',
            'reviews'  => '#reviews',
        );

        foreach ($pages as $page) {
            $slug  = strtolower($page['slug']);
            $title = strtolower($page['title']);

            if (strpos($slug, 'book') !== false || strpos($title, 'book') !== false) {
                $map['booking'] = $page['url'];
            } elseif (strpos($slug, 'contact') !== false || strpos($title, 'contact') !== false) {
                $map['contact'] = $page['url'];
            } elseif (strpos($slug, 'service') !== false || strpos($title, 'service') !== false) {
                $map['services'] = $page['url'];
            } elseif (strpos($slug, 'fleet') !== false || strpos($title, 'fleet') !== false) {
                $map['fleet'] = $page['url'];
            } elseif (strpos($slug, 'about') !== false || strpos($title, 'about') !== false) {
                $map['about'] = $page['url'];
            }
        }

        return $map;
    }

    /**
     * Resolve a button CTA link safely.
     *
     * If the input is empty or fake (example.com), maps it to a real page or active on-page anchor.
     *
     * @param string $raw_url
     * @param string $button_text
     * @param string $context
     * @param string $context_mode 'site' or 'fresh'
     * @return string
     */
    public function resolve_button_url($raw_url, $button_text = '', $context = '', $context_mode = 'site') {
        $url = trim((string) $raw_url);
        $btn = strtolower(trim((string) $button_text));
        $ctx = strtolower(trim((string) $context));

        // In fresh mode, prefer on-page anchors over any external/site links
        if ('fresh' === $context_mode) {
            if (0 === strpos($url, '#')) {
                return $url;
            }
        } else {
            // If a valid existing site URL or root-relative path was given, keep it.
            if ('' !== $url && '#' !== $url && false === strpos($url, 'example.com')) {
                if (0 === strpos($url, '/') || 0 === strpos($url, 'http://') || 0 === strpos($url, 'https://') || 0 === strpos($url, 'tel:') || 0 === strpos($url, 'mailto:')) {
                    return $url;
                }
                if (0 === strpos($url, '#')) {
                    return $url;
                }
            }
        }

        $link_map = $this->get_action_link_map($context_mode);

        if (strpos($btn, 'book') !== false || strpos($ctx, 'book') !== false) {
            return $link_map['booking'] ?? '#booking';
        }
        if (strpos($btn, 'fleet') !== false || strpos($ctx, 'fleet') !== false) {
            return $link_map['fleet'] ?? '#fleet';
        }
        if (strpos($btn, 'contact') !== false || strpos($btn, 'call') !== false || strpos($ctx, 'contact') !== false) {
            return $link_map['contact'] ?? '#contact';
        }
        if (strpos($btn, 'service') !== false || strpos($ctx, 'service') !== false) {
            return $link_map['services'] ?? '#services';
        }
        if (strpos($btn, 'about') !== false || strpos($ctx, 'about') !== false) {
            return $link_map['about'] ?? '#about';
        }

        return '#contact';
    }
}
