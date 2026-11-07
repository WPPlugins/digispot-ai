<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Sitemap_Generator {
    
    private $api_config_cache_key = 'digispot_sitemap_config';
    private $cache_duration = 3600; // 1 hour
    /** Set when any save_xml() write fails during this run. */
    private $write_failed = false;
    /** Guards the all-languages re-entry in digispot_generate_custom_sitemaps(). */
    private $in_all_languages = false;
    // Remove hardcoded localhost endpoint, use WordPress site URL instead
    // private $api_endpoint = 'http://localhost:8000/wp-json/digispot-ai/v1/settings';
    
    /**
     * Get the API endpoint URL (simplified since we use direct method calls)
     */
    private function get_api_endpoint() {
        return rest_url('digispot-ai/v1/settings');
    }
    
    /**
     * Main entry point - now configuration-driven with selective regeneration
     *
     * @param array|null $selective_types Array of types to regenerate (e.g., ['post', 'category']), or null for full regeneration
     */
    public function digispot_generate_custom_sitemaps($selective_types = null) {
        // Multilingual sites: one sitemap set for every language, whatever
        // language the admin who triggered the rebuild is browsing in.
        if (!$this->in_all_languages && Digispot_Multilingual::is_active()) {
            $this->in_all_languages = true;
            try {
                return Digispot_Multilingual::run_in_all_languages(function () use ($selective_types) {
                    return $this->digispot_generate_custom_sitemaps($selective_types);
                });
            } finally {
                $this->in_all_languages = false;
            }
        }

        // 1. Fetch sitemap configuration from API
        $config = $this->fetch_sitemap_configuration();

        if (!$config) {
            Digispot_Logger::error( 'Digispot AI: Failed to fetch sitemap configuration, using defaults' );
            $config = $this->get_fallback_configuration();
        }

        // 2. Setup sitemap directory
        $sitemap_dir = $this->setup_sitemap_directory();
        Digispot_Sitemap_Stylesheet::ensure_file($sitemap_dir);

        // 3. Generate sitemaps based on configuration
        $generated_sitemaps = [];
        $enabled_post_types = [];

        // Determine if we're doing selective regeneration
        $is_selective = ($selective_types !== null && is_array($selective_types));

        if ($is_selective) {
            Digispot_Logger::debug( 'Digispot AI: Starting selective sitemap generation for: ' . implode(', ', $selective_types) );
        } else {
            Digispot_Logger::debug( 'Digispot AI: Starting full sitemap generation...' );
        }

        // Debug: dump the full config only when debugging (it can contain
        // settings that shouldn't land in a production error log).
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {

        }

        // Check which post types are enabled
        if (isset($config['include_posts']) && $config['include_posts']) {
            $enabled_post_types[] = 'post';
            // Only regenerate if not selective, or if 'post' is in selective list
            if (!$is_selective || in_array('post', $selective_types)) {
                $post_sitemaps = $this->generate_paginated_sitemaps('post', $config, $sitemap_dir);
                Digispot_Logger::debug( 'Digispot AI: Posts ENABLED - Generated ' . count($post_sitemaps) . ' post sitemaps' );
                $generated_sitemaps = array_merge($generated_sitemaps, $post_sitemaps);
            } else {
                Digispot_Logger::debug( 'Digispot AI: Posts SKIPPED - Not in selective regeneration list' );
            }
        } else {
            Digispot_Logger::debug( 'Digispot AI: Posts DISABLED - Skipping post sitemap generation' );
        }

        if (isset($config['include_pages']) && $config['include_pages']) {
            $enabled_post_types[] = 'page';
            // Only regenerate if not selective, or if 'page' is in selective list
            if (!$is_selective || in_array('page', $selective_types)) {
                $page_sitemaps = $this->generate_paginated_sitemaps('page', $config, $sitemap_dir);
                Digispot_Logger::debug( 'Digispot AI: Pages ENABLED - Generated ' . count($page_sitemaps) . ' page sitemaps' );
                $generated_sitemaps = array_merge($generated_sitemaps, $page_sitemaps);
            } else {
                Digispot_Logger::debug( 'Digispot AI: Pages SKIPPED - Not in selective regeneration list' );
            }
        } else {
            Digispot_Logger::debug( 'Digispot AI: Pages DISABLED - Skipping page sitemap generation' );
        }
        
        // Custom post types (portfolio, services, events…) go in with posts:
        // the Sitemap screen's "Posts" switch covers "blog posts and custom
        // post types". A type set to noindex in Titles & meta is left out.
        if (isset($config['include_posts']) && $config['include_posts']) {
            foreach (self::custom_post_types() as $cpt) {
                if (self::type_noindexed('pt_' . $cpt)) {
                    continue;
                }
                $enabled_post_types[] = $cpt;
                if (!$is_selective || in_array($cpt, $selective_types, true)) {
                    $generated_sitemaps = array_merge($generated_sitemaps, $this->generate_paginated_sitemaps($cpt, $config, $sitemap_dir));
                }
            }
        }

        // WooCommerce Products

        
        if (isset($config['include_products']) && $config['include_products'] && $this->is_woocommerce_active()) {
            $enabled_post_types[] = 'product';
            // Only regenerate if not selective, or if 'product' is in selective list
            if (!$is_selective || in_array('product', $selective_types)) {
                $product_sitemaps = $this->generate_paginated_sitemaps('product', $config, $sitemap_dir);
                Digispot_Logger::debug( 'Digispot AI: Products ENABLED - Generated ' . count($product_sitemaps) . ' product sitemaps' );
                $generated_sitemaps = array_merge($generated_sitemaps, $product_sitemaps);
            } else {
                Digispot_Logger::debug( 'Digispot AI: Products SKIPPED - Not in selective regeneration list' );
            }
        } else {
            $reason = 'Unknown';
            if (!isset($config['include_products'])) {
                $reason = 'include_products not set in config';
            } elseif (!$config['include_products']) {
                $reason = 'include_products is false';
            } elseif (!$this->is_woocommerce_active()) {
                $reason = 'WooCommerce is not active';
            }
            Digispot_Logger::debug( 'Digispot AI: Products DISABLED - Reason: ' . $reason );
        }

        Digispot_Logger::debug( 'Digispot AI: Total generated sitemaps: ' . count($generated_sitemaps) );
        Digispot_Logger::debug( 'Digispot AI: Enabled post types: ' . implode(', ', $enabled_post_types) );

        // 4. Generate taxonomy sitemaps if enabled
        $enabled_taxonomies = [];

        // Categories sitemap
        if (isset($config['include_categories']) && $config['include_categories']) {
            $enabled_taxonomies[] = 'category';
            // Only regenerate if not selective, or if 'category' is in selective list
            if (!$is_selective || in_array('category', $selective_types)) {
                $categories_sitemaps = $this->generate_paginated_taxonomy_sitemaps('category', $config, $sitemap_dir);
                Digispot_Logger::debug( 'Digispot AI: Categories ENABLED - Generated ' . count($categories_sitemaps) . ' categories sitemaps' );
                $generated_sitemaps = array_merge($generated_sitemaps, $categories_sitemaps);
            } else {
                Digispot_Logger::debug( 'Digispot AI: Categories SKIPPED - Not in selective regeneration list' );
            }
        } else {
            Digispot_Logger::debug( 'Digispot AI: Categories DISABLED - Skipping categories sitemap generation' );
        }

        // Tags sitemap
        if (isset($config['include_tags']) && $config['include_tags']) {
            $enabled_taxonomies[] = 'tag';
            // Only regenerate if not selective, or if 'tag' is in selective list
            if (!$is_selective || in_array('tag', $selective_types)) {
                $tags_sitemaps = $this->generate_paginated_taxonomy_sitemaps('tag', $config, $sitemap_dir);
                Digispot_Logger::debug( 'Digispot AI: Tags ENABLED - Generated ' . count($tags_sitemaps) . ' tags sitemaps' );
                $generated_sitemaps = array_merge($generated_sitemaps, $tags_sitemaps);
            } else {
                Digispot_Logger::debug( 'Digispot AI: Tags SKIPPED - Not in selective regeneration list' );
            }
        } else {
            Digispot_Logger::debug( 'Digispot AI: Tags DISABLED - Skipping tags sitemap generation' );
        }

        // Product categories sitemap (WooCommerce)
        if (isset($config['include_product_categories']) && $config['include_product_categories'] && $this->is_woocommerce_active()) {
            $enabled_taxonomies[] = 'product_category';
            // Only regenerate if not selective, or if 'product_category' is in selective list
            if (!$is_selective || in_array('product_category', $selective_types)) {
                $product_categories_sitemaps = $this->generate_paginated_taxonomy_sitemaps('product_category', $config, $sitemap_dir);
                Digispot_Logger::debug( 'Digispot AI: Product Categories ENABLED - Generated ' . count($product_categories_sitemaps) . ' product categories sitemaps' );
                $generated_sitemaps = array_merge($generated_sitemaps, $product_categories_sitemaps);
            } else {
                Digispot_Logger::debug( 'Digispot AI: Product Categories SKIPPED - Not in selective regeneration list' );
            }
        } else {
            $reason = 'Unknown';
            if (!isset($config['include_product_categories'])) {
                $reason = 'include_product_categories not set in config';
            } elseif (!$config['include_product_categories']) {
                $reason = 'include_product_categories is false';
            } elseif (!$this->is_woocommerce_active()) {
                $reason = 'WooCommerce is not active';
            }
            Digispot_Logger::debug( 'Digispot AI: Product Categories DISABLED - Reason: ' . $reason );
        }

        // Product tags sitemap (WooCommerce)
        if (isset($config['include_product_tags']) && $config['include_product_tags'] && $this->is_woocommerce_active()) {
            $enabled_taxonomies[] = 'product_tag';
            // Only regenerate if not selective, or if 'product_tag' is in selective list
            if (!$is_selective || in_array('product_tag', $selective_types)) {
                $product_tags_sitemaps = $this->generate_paginated_taxonomy_sitemaps('product_tag', $config, $sitemap_dir);
                Digispot_Logger::debug( 'Digispot AI: Product Tags ENABLED - Generated ' . count($product_tags_sitemaps) . ' product tags sitemaps' );
                $generated_sitemaps = array_merge($generated_sitemaps, $product_tags_sitemaps);
            } else {
                Digispot_Logger::debug( 'Digispot AI: Product Tags SKIPPED - Not in selective regeneration list' );
            }
        } else {
            $reason = 'Unknown';
            if (!isset($config['include_product_tags'])) {
                $reason = 'include_product_tags not set in config';
            } elseif (!$config['include_product_tags']) {
                $reason = 'include_product_tags is false';
            } elseif (!$this->is_woocommerce_active()) {
                $reason = 'WooCommerce is not active';
            }
            Digispot_Logger::debug( 'Digispot AI: Product Tags DISABLED - Reason: ' . $reason );
        }

        Digispot_Logger::debug( 'Digispot AI: Enabled taxonomies: ' . implode(', ', $enabled_taxonomies) );

        // 5. Generate local sitemap and KML if enabled
        if (isset($config['include_local_sitemap']) && $config['include_local_sitemap']) {
            // Only regenerate if not selective (local sitemap not affected by post/taxonomy changes)
            if (!$is_selective) {
                $local_sitemap_generated = $this->generate_local_sitemap_and_kml($sitemap_dir, $config);
                if ($local_sitemap_generated) {
                    $generated_sitemaps[] = array(
                        'filename' => 'local-sitemap.xml',
                        'type' => 'local',
                        'count' => $local_sitemap_generated['count']
                    );
                    Digispot_Logger::debug( 'Digispot AI: Generated local sitemap with ' . $local_sitemap_generated['count'] . ' business locations' );
                }
            } else {
                Digispot_Logger::debug( 'Digispot AI: Local sitemap SKIPPED - Not regenerating for selective post/taxonomy changes' );
            }
        } else {
            Digispot_Logger::debug( 'Digispot AI: Local sitemap DISABLED - Skipping local sitemap generation' );
        }
        
        // 5b. News sitemap (recent posts, last 48h, Google News namespace).
        if (!empty($config['include_news_sitemap'])) {
            if (!$is_selective || in_array('post', (array) $selective_types, true) || in_array('news', (array) $selective_types, true)) {
                $news = $this->generate_news_sitemap($sitemap_dir, $config);
                if ($news && $news['count'] > 0) {
                    $generated_sitemaps[] = array('filename' => 'news-sitemap.xml', 'type' => 'news', 'count' => $news['count']);
                    Digispot_Logger::debug( 'Digispot AI: Generated news sitemap with ' . $news['count'] . ' recent posts' );
                }
            }
        }

        // 5c. Video sitemap (posts/pages with detected video embeds).
        if (!empty($config['include_video_sitemap'])) {
            if (!$is_selective) {
                $video = $this->generate_video_sitemap($sitemap_dir, $config);
                if ($video && $video['count'] > 0) {
                    $generated_sitemaps[] = array('filename' => 'video-sitemap.xml', 'type' => 'video', 'count' => $video['count']);
                    Digispot_Logger::debug( 'Digispot AI: Generated video sitemap with ' . $video['count'] . ' videos' );
                }
            }
        }

        // Selective runs only rewrite some child files. Re-attach other existing
        // child sitemaps so the index/cleanup cannot drop posts when only a
        // page (etc.) was regenerated.
        if ($is_selective) {
            $generated_sitemaps = $this->merge_existing_child_sitemaps($sitemap_dir, $generated_sitemaps);
            Digispot_Logger::debug( 'Digispot AI: After merging existing children: ' . count($generated_sitemaps) . ' sitemaps' );
        }

        // 6. Always write sitemap.xml as an index of non-empty child sitemaps
        // (pages + posts + taxonomies…). Never replace Digispot children with core WP.
        $this->generate_context_aware_sitemap($sitemap_dir, $generated_sitemaps, $enabled_post_types, $config);

        
        // 8. Cleanup old/unused sitemap files
        $this->cleanup_old_sitemaps($sitemap_dir, $generated_sitemaps);

        // Every file now carries the current stylesheet: record it, so the
        // one-time rebuild for older sitemaps stops (a failed write retries).
        if (null === $selective_types && !$this->write_failed) {
            update_option('digispot_sitemap_style_version', Digispot_Sitemap_Stylesheet::VERSION, false);
            delete_transient('digispot_sitemap_style_retry');
        }
    }
    
    /**
     * Fetch and cache API configuration
     */
    private function fetch_sitemap_configuration() {
        // Check cache first
        $cached_config = get_transient($this->api_config_cache_key);
        if ($cached_config !== false) {
            return $cached_config;
        }
        
        // Try the API call
        $config = $this->attempt_api_call();
        
        if (!$config) {
            return false;
        }
        
        // Validate and set defaults
        $config = $this->validate_and_normalize_config($config);
        
        // Cache the configuration
        set_transient($this->api_config_cache_key, $config, $this->cache_duration);
        
        return $config;
    }
    
    /**
     * Attempt API call with fallback URLs
     */
    private function attempt_api_call() {
        // Try internal WordPress call first (bypasses HTTP authentication)
        $internal_result = $this->try_internal_api_call();
        if ($internal_result) {
            return $internal_result;
        }
        
        return false;
    }
    
    /**
     * Try to call the WordPress REST API internally without HTTP requests
     */
    private function try_internal_api_call() {
        try {
            // First try: Call the method directly if the class exists
            if (class_exists('Digispot_AI')) {
                $digispot_instance = new Digispot_AI();
                if (method_exists($digispot_instance, 'get_settings')) {
                    $response = $digispot_instance->get_settings();
                    
                    if ($response && is_array($response)) {
                        $data = $response;
                    } else if (is_object($response) && method_exists($response, 'get_data')) {
                        $data = $response->get_data();
                    } else {
                        return false;
                    }
                    
                    if (!$data || !isset($data['sitemap_configuration'])) {
                        return false;
                    }
                    
                    return $data['sitemap_configuration'];
                }
            }
            
            // Second try: REST API dispatch
            $request = new WP_REST_Request('GET', '/digispot-ai/v1/settings');
            $request->set_header('Content-Type', 'application/json');
            
            // Get the REST server
            $server = rest_get_server();
            
            // Make the internal request
            $response = $server->dispatch($request);
            
            if (is_wp_error($response)) {
                return false;
            }
            
            $data = $response->get_data();
            
            if (!$data || !isset($data['sitemap_configuration'])) {
                return false;
            }
            
            return $data['sitemap_configuration'];
            
        } catch (Exception $e) {
            Digispot_Logger::error( "Digispot AI: Internal API call exception - " . $e->getMessage() );
            return false;
        }
    }
    
    /**
     * Validate and normalize configuration
     */
    private function validate_and_normalize_config($config) {
        $defaults = $this->get_fallback_configuration();
        
        return array_merge($defaults, array_filter($config, function($value, $key) use ($defaults) {
            return array_key_exists($key, $defaults);
        }, ARRAY_FILTER_USE_BOTH));
    }
    
    /**
     * Generate paginated sitemaps for a post type
     */
    private function generate_paginated_sitemaps($post_type, $config, $sitemap_dir) {
        // CRITICAL: Use exact post type to avoid cross-contamination
        $query_args = array(
            'post_type'      => $post_type,  // This should be EXACT post type
            'post_status'    => 'publish',
        );
        
        // WooCommerce: leave out products hidden from the shop (visibility
        // "Hidden" = excluded from both catalog and search) and, when the store
        // hides out-of-stock items, those too.
        if ($post_type === 'product' && taxonomy_exists('product_visibility')) {
            $tax_query = array(
                'relation' => 'AND',
                array(
                    'relation' => 'OR',
                    array('taxonomy' => 'product_visibility', 'field' => 'slug', 'terms' => array('exclude-from-catalog'), 'operator' => 'NOT IN'),
                    array('taxonomy' => 'product_visibility', 'field' => 'slug', 'terms' => array('exclude-from-search'), 'operator' => 'NOT IN'),
                ),
            );
            if ('yes' === get_option('woocommerce_hide_out_of_stock_items')) {
                $tax_query[] = array('taxonomy' => 'product_visibility', 'field' => 'slug', 'terms' => array('outofstock'), 'operator' => 'NOT IN');
            }
            $query_args['tax_query'] = $tax_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- sitemap build, not a page view.
        }

        // Ids a page at a time, then posts in batches: memory stays flat on
        // large sites (no unbounded query, no full post objects held at once).

        $links_per_sitemap  = max(1, intval($config['links_per_sitemap']));
        $generated_sitemaps = [];
        $buffer             = [];
        $write = function () use (&$buffer, &$generated_sitemaps, $post_type, $config, $sitemap_dir) {
            $sitemap_number = count($generated_sitemaps) + 1;
            $filename = $sitemap_number === 1
                ? "{$post_type}s-sitemap.xml"
                : "{$post_type}s-sitemap-{$sitemap_number}.xml";
            if ($this->generate_sitemap_file($buffer, $config, $sitemap_dir, $filename)) {
                $generated_sitemaps[] = [
                    'filename' => $filename,
                    'type' => $post_type,
                    'count' => count($buffer)
                ];
            }
            $buffer = [];
        };

        foreach ($this->post_id_chunks($query_args) as $batch) {
            _prime_post_caches($batch, false, true);
            $posts = array_values(array_filter(array_map('get_post', $batch)));
            // Exclusions are keyed by post ID and apply to every post type.
            $posts = $this->filter_indexable_posts(array_values($this->filter_excluded_posts($posts, $config)));
            foreach ($posts as $post) {
                $buffer[] = $post;
                if (count($buffer) >= $links_per_sitemap) {
                    $write();
                }
            }
            foreach ($batch as $id) {
                wp_cache_delete($id, 'posts');
                wp_cache_delete($id, 'post_meta');
            }
        }
        if ($buffer) {
            $write();
        }
        if (!$generated_sitemaps) {
            Digispot_Logger::debug( "Digispot AI: No {$post_type}s to generate sitemap for" );
        }

        return $generated_sitemaps;
    }
    
    /** Posts read per query while building sitemaps. */
    const ID_CHUNK = 500;

    /**
     * Published post ids matching $query_args, one page of ID_CHUNK at a
     * time (newest first, id as tie-breaker so pages never overlap).
     *
     * @param array $query_args get_posts() arguments (no paging keys).
     * @return Generator<int[]>
     */
    private function post_id_chunks(array $query_args) {
        $query_args = array_merge($query_args, array(
            'fields'                 => 'ids',
            'no_found_rows'          => true,
            'posts_per_page'         => self::ID_CHUNK,
            'orderby'                => array('date' => 'DESC', 'ID' => 'DESC'),
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ));
        for ($page = 1; ; $page++) {
            $query_args['paged'] = $page;
            $ids = array_map('intval', (array) get_posts(Digispot_Multilingual::query_args($query_args)));
            if (!$ids) {
                return;
            }
            yield $ids;
            if (count($ids) < self::ID_CHUNK) {
                return;
            }
        }
    }

    /** Full posts for $query_args, built from id chunks. */
    private function posts_in_chunks(array $query_args) {
        $posts = array();
        foreach ($this->post_id_chunks($query_args) as $batch) {
            _prime_post_caches($batch, false, false);
            foreach ($batch as $id) {
                $post = get_post($id);
                if ($post) {
                    $posts[] = $post;
                }
            }
        }
        return $posts;
    }

    /**
     * Filter out excluded posts
     */
    private function filter_excluded_posts($posts, $config) {
        if (empty($config['exclude_posts'])) {
            return $posts;
        }
        
        return array_filter($posts, function($post) use ($config) {
            return !$this->is_post_excluded($post, $config);
        });
    }
    
    /**
     * Generate individual sitemap file
     */
    private function generate_sitemap_file($posts, $config, $sitemap_dir, $filename) {
        Digispot_Logger::debug( "Digispot AI: Generating sitemap file: {$filename} with " . count($posts) . " entries" );

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;

        $sitemapNs = 'http://www.sitemaps.org/schemas/sitemap/0.9';
        $imageNs = 'http://www.google.com/schemas/sitemap-image/1.1';

        // Root <urlset> with sitemap namespace
        $urlset = $doc->createElementNS($sitemapNs, 'urlset');
        // Declare image namespace once at root if needed
        if ($config['include_images'] || $config['include_featured_images']) {
            $urlset->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:image', $imageNs);
        }
        $alternates = $this->hreflang_alternates($posts, $config);
        if (!empty($alternates)) {
            $urlset->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xhtml', 'http://www.w3.org/1999/xhtml');
        }
        $doc->appendChild($urlset);

        foreach ($posts as $post) {
            $urlEl = $doc->createElement('url');
            $locEl = $doc->createElement('loc', esc_url(get_permalink($post)));
            // Prefer accurate GMT lastmod (Google recommends real modification times).
            $modified = get_post_modified_time('c', true, $post);
            if ( ! is_string( $modified ) || '' === $modified ) {
                $modified = gmdate('c');
            }
            $lastmodEl = $doc->createElement('lastmod', $modified);
            $changefreqEl = $doc->createElement('changefreq', 'weekly');
            $priorityEl = $doc->createElement('priority', '0.7');

            $urlEl->appendChild($locEl);
            $urlEl->appendChild($lastmodEl);
            $urlEl->appendChild($changefreqEl);
            $urlEl->appendChild($priorityEl);

            foreach ($alternates[$post->ID] ?? array() as $alt) {
                $linkEl = $doc->createElement('xhtml:link');
                $linkEl->setAttribute('rel', 'alternate');
                $linkEl->setAttribute('hreflang', $alt['hreflang']);
                $linkEl->setAttribute('href', $alt['href']);
                $urlEl->appendChild($linkEl);
            }

            if ($config['include_images'] || $config['include_featured_images']) {
                // Collect images (mirrors add_images_to_url logic)
                $image_urls = [];
                if ($config['include_featured_images']) {
                    $featured = get_the_post_thumbnail_url($post, 'full');
                    if ($featured) { $image_urls[] = $featured; }
                }
                if ($config['include_images']) {
                    $content_imgs = $this->extract_content_images_for($post);
                    $image_urls = array_merge($image_urls, $content_imgs);
                }
                $image_urls = array_values(array_unique($image_urls));

                foreach ($image_urls as $imgUrl) {
                    $imageEl = $doc->createElement('image:image');
                    $locImageEl = $doc->createElement('image:loc', esc_url($imgUrl));
                    $imageEl->appendChild($locImageEl);
                    $urlEl->appendChild($imageEl);
                }
            }

            $urlset->appendChild($urlEl);
        }

        $filepath = $sitemap_dir . $filename;
        $result = $this->save_xml($doc, $filepath);

        if ($result === false) {
            Digispot_Logger::error( "Digispot AI: Failed to generate sitemap file: {$filename}" );
            return false;
        }

        Digispot_Logger::debug( "Digispot AI: Successfully generated sitemap: {$filename} at {$filepath}" );
        return true;
    }
    
    /**
     * hreflang alternates per post: every indexable, published language
     * version of the page, itself included. Only groups of two or more.
     *
     * @return array<int, array<int, array{hreflang:string, href:string}>>
     */
    private function hreflang_alternates($posts, $config) {
        if (!Digispot_Multilingual::is_active() || empty($posts)) {
            return array();
        }
        $map = Digispot_Multilingual::translation_map(wp_list_pluck($posts, 'ID'));
        if (empty($map)) {
            return array();
        }
        $ids = array();
        foreach ($map as $group) {
            $ids = array_merge($ids, array_values($group));
        }
        _prime_post_caches(array_unique(array_map('intval', $ids)), false, true);

        $languages = Digispot_Multilingual::languages();
        $out = array();
        foreach ($map as $post_id => $group) {
            $links = array();
            // Same language order in every entry of the group.
            foreach ($languages as $slug => $language) {
                $tr = isset($group[$slug]) ? get_post((int) $group[$slug]) : null;
                if (!$tr || 'publish' !== $tr->post_status) {
                    continue;
                }
                if (!$this->is_indexable_post($tr) || $this->is_post_excluded($tr, $config)) {
                    continue;
                }
                $links[] = array(
                    'hreflang' => $language['hreflang'],
                    'href'     => esc_url_raw(get_permalink($tr)),
                );
            }
            if (count($links) >= 2) {
                $out[(int) $post_id] = $links;
            }
        }
        return $out;
    }

    /**
     * Add images to sitemap URL entry
     */
    private function add_images_to_url($url, $post, $config) {
        $images = [];
        
        // Add featured image if enabled
        if ($config['include_featured_images']) {
            $featured_image = get_the_post_thumbnail_url($post, 'full');
            if ($featured_image) {
                $images[] = $featured_image;
            }
        }
        
        // Add content images if enabled
        if ($config['include_images']) {
            $content_images = $this->extract_content_images_for($post);
            $images = array_merge($images, $content_images);
        }
        
        // Remove duplicates
        $images = array_unique($images);
        
        // Add image elements to XML using DOM to avoid redeclaring the namespace per element
        if (!empty($images)) {
            $domUrl = dom_import_simplexml($url);
            $doc = $domUrl->ownerDocument;
            $imageNs = 'http://www.google.com/schemas/sitemap-image/1.1';

            foreach ($images as $image_url) {
                $imageEl = $doc->createElementNS($imageNs, 'image:image');
                $locEl = $doc->createElementNS($imageNs, 'image:loc', esc_url($image_url));
                $imageEl->appendChild($locEl);
                $domUrl->appendChild($imageEl);
            }
        }
    }
    
    /**
     * Extract images from post content
     */
    private function extract_content_images($content) {
        $images = [];
        
        // Extract img tags
        preg_match_all('/<img[^>]+src=["\'](.*?)["\'][^>]*>/i', $content, $matches);
        
        if (!empty($matches[1])) {
            foreach ($matches[1] as $src) {
                // Convert relative URLs to absolute
                if (strpos($src, 'http') !== 0) {
                    $src = home_url($src);
                }
                $images[] = $src;
            }
        }
        
        return $images;
    }

    /**
     * Builder-aware image extraction for sitemaps (1.0.1, R10): stored
     * builder data, never a render loop over the page. Delegates to the
     * post's Digispot_Builder_Adapter (core = the regex above; Beaver
     * Builder reads its own layout JSON; Bricks/Divi/WPBakery are read-only
     * builders and still get post_content's own <img> tags). Falls back to
     * the plain regex on any adapter failure so sitemap generation never
     * breaks.
     *
     * @param WP_Post $post
     * @return string[]
     */
    private function extract_content_images_for($post) {
        try {
            return Digispot_Builder_Registry::instance()->for_post($post)->image_urls($post->ID);
        } catch (\Throwable $e) {
            return $this->extract_content_images($post->post_content);
        }
    }

    /**
     * Generate context-aware sitemap.xml (index of child sitemaps).
     */
    private function generate_context_aware_sitemap($sitemap_dir, $generated_sitemaps, $enabled_post_types, $config) {
        Digispot_Logger::debug(
            'Digispot AI: Context-aware generation - children: ' . count($generated_sitemaps)
            . '; enabled post types: ' . implode(', ', $enabled_post_types)
        );

        // Drop empty children from the index (files with 0 URLs should not be listed).
        $generated_sitemaps = array_values(array_filter($generated_sitemaps, static function ($s) {
            return !isset($s['count']) || (int) $s['count'] > 0;
        }));

        if (!empty($generated_sitemaps)) {
            // Always expose sitemap.xml as a sitemapindex when Digispot has child files
            // (pages-sitemap.xml, posts-sitemap.xml, …). Pretty /sitemap.xml redirects here.
            $this->generate_sitemap_index($sitemap_dir, $generated_sitemaps);
            Digispot_Logger::debug('Digispot AI: Generated sitemap.xml as index with ' . count($generated_sitemaps) . ' sub-sitemaps');
            return;
        }

        // Nothing to list — write an empty urlset so /sitemap.xml stays valid XML.
        Digispot_Logger::warning('Digispot AI: No child sitemaps to index; writing empty sitemap.xml');
        $this->generate_sitemap_file(array(), $config, $sitemap_dir, 'sitemap.xml');
    }
    
    /**
     * Generate sitemap index as sitemap.xml
     */
    private function generate_sitemap_index($sitemap_dir, $generated_sitemaps) {
        $upload_url = digispot_ai_sitemap_url();
        
        $index = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><sitemapindex></sitemapindex>');
        $index->addAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        
        foreach ($generated_sitemaps as $sitemap_info) {
            $path = $sitemap_dir . $sitemap_info['filename'];
            if (!is_readable($path)) {
                continue;
            }
            $sitemap = $index->addChild('sitemap');
            $sitemap->addChild('loc', esc_url($upload_url . $sitemap_info['filename']));
            $mtime = @filemtime($path);
            $sitemap->addChild('lastmod', gmdate('c', $mtime ? $mtime : time()));
        }
        
        $this->save_xml($index, $sitemap_dir . 'sitemap.xml');
    }

    /**
     * Keep child sitemaps that were not regenerated in this selective run.
     *
     * @param string $sitemap_dir
     * @param array  $generated_sitemaps
     * @return array
     */
    private function merge_existing_child_sitemaps($sitemap_dir, $generated_sitemaps) {
        $known = array();
        foreach ($generated_sitemaps as $s) {
            if (!empty($s['filename'])) {
                $known[$s['filename']] = true;
            }
        }

        $files = glob($sitemap_dir . '*-sitemap*.xml');
        if (!$files) {
            return $generated_sitemaps;
        }

        $type_map = array(
            'posts'               => 'post',
            'pages'               => 'page',
            'products'            => 'product',
            'categories'          => 'category',
            'tags'                => 'tag',
            'product_categories'  => 'product_category',
            'product_tags'        => 'product_tag',
            'local'               => 'local',
            'news'                => 'news',
            'video'               => 'video',
        );

        foreach ($files as $file) {
            $filename = basename($file);
            if (isset($known[$filename]) || 'sitemap.xml' === $filename) {
                continue;
            }
            if (!preg_match('/^([a-z0-9_]+)-sitemap(?:-\d+)?\.xml$/i', $filename, $m)) {
                continue;
            }
            $prefix = strtolower($m[1]);
            $type   = isset($type_map[$prefix]) ? $type_map[$prefix] : $prefix;

            // Rough URL count from <url> or <sitemap> entries (best-effort).
            $count = 0;
            $body  = (string) file_get_contents($file);
            if (preg_match_all('/<url\b/i', $body, $um)) {
                $count = count($um[0]);
            }

            if ($count < 1 && 'local' !== $type) {
                continue;
            }

            $generated_sitemaps[] = array(
                'filename' => $filename,
                'type'     => $type,
                'count'    => max(1, $count),
            );
            $known[$filename] = true;
        }

        return $generated_sitemaps;
    }

    /**
     * Keep only published, canonical, indexable URLs (not test/dev pages).
     *
     * @param WP_Post[] $posts
     * @return WP_Post[]
     */
    private function filter_indexable_posts($posts) {
        return array_values(array_filter($posts, array($this, 'is_indexable_post')));
    }

    /**
     * @param WP_Post $post
     * @return bool
     */
    /**
     * Public custom post types that belong in the sitemap: everything public
     * except WordPress's own and builder template types.
     *
     * @return string[]
     */
    public static function custom_post_types(): array {
        $skip  = array('post', 'page', 'attachment', 'product', 'elementor_library', 'e-landing-page', 'fl-builder-template', 'fl-theme-layout', 'et_pb_layout', 'bricks_template', 'ct_template', 'oxy_user_library', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'wp_font_family', 'wp_font_face', 'brizy_template', 'vc_grid_item', 'jet-engine', 'jet-theme-core', 'shop_order', 'shop_coupon');
        $types = array_values(array_diff(get_post_types(array('public' => true), 'names'), $skip));
        $types = array_values(array_filter($types, 'is_post_type_viewable'));
        /**
         * Filters the custom post types listed in Digispot sitemaps.
         *
         * @param string[] $types Post type names.
         */
        return array_values(array_filter((array) apply_filters('digispot_sitemap_custom_post_types', $types), 'is_string'));
    }

    /** Titles & meta set this whole page type (pt_* / tax_*) to noindex. */
    public static function type_noindexed(string $object): bool {
        if (!class_exists('Digispot_Template_Store') || (function_exists('digispot_module_enabled') && !digispot_module_enabled('titles_meta'))) {
            return false;
        }
        $t = Digispot_Template_Store::get($object);
        return is_array($t) && !empty($t['noindex']);
    }

    public function is_indexable_post($post) {
        if (!$post instanceof WP_Post) {
            return false;
        }
        if ('publish' !== $post->post_status) {
            return false;
        }
        if (!empty($post->post_password)) {
            return false;
        }
        if (!is_post_type_viewable($post->post_type)) {
            return false;
        }

        $permalink = get_permalink($post);
        if (!$permalink || is_wp_error($permalink)) {
            return false;
        }

        // Digispot robots meta.
        $robots = (string) get_post_meta($post->ID, '_digispot_meta_robots', true);
        if (false !== stripos($robots, 'noindex') || preg_match('/(^|,)\s*none\s*(,|$)/i', $robots)) {
            return false;
        }
        // No robots of its own: follows its post type's Titles & meta setting.
        if ('' === trim($robots) && self::type_noindexed('pt_' . $post->post_type)) {
            return false;
        }

        // Canonicalised to another address: that address is the one to list.
        $canonical = (string) get_post_meta($post->ID, '_digispot_canonical_url', true);
        if ('' !== $canonical && strtolower(untrailingslashit($canonical)) !== strtolower(untrailingslashit($permalink))) {
            return false;
        }

        // Another SEO plugin's noindex meta, when present.
        $yoast = get_post_meta($post->ID, '_yoast_wpseo_meta-robots-noindex', true);
        if ('1' === (string) $yoast) {
            return false;
        }
        $rank_math = get_post_meta($post->ID, 'rank_math_robots', true);
        if (is_array($rank_math) && in_array('noindex', $rank_math, true)) {
            return false;
        }

        /**
         * Filter whether a post/page should appear in Digispot sitemaps.
         *
         * @param bool    $include Default true when other checks pass.
         * @param WP_Post $post
         */
        return (bool) apply_filters('digispot_sitemap_include_post', true, $post);
    }
    
    /**
     * Generate single sitemap.xml with direct content
     * @deprecated Prefer child sitemaps + index; kept for backward-compatible callers.
     */
    private function generate_single_sitemap($sitemap_dir, $enabled_post_types, $config) {
        $all_posts = [];
        
        if (empty($enabled_post_types)) {
            // Fallback: Include only pages
            $all_posts = $this->posts_in_chunks(array(
                'post_type'   => 'page',
                'post_status' => 'publish',
            ));
            Digispot_Logger::warning( 'Digispot AI: No post types enabled, using pages fallback' );
        } else {
            // Get posts for the single enabled post type
            $post_type = $enabled_post_types[0];
            $all_posts = $this->posts_in_chunks(array(
                'post_type'   => $post_type,
                'post_status' => 'publish',
            ));
            
            // Filter out excluded items (by post ID — all post types).
            $all_posts = $this->filter_excluded_posts($all_posts, $config);
            $all_posts = $this->filter_indexable_posts($all_posts);
            
            Digispot_Logger::debug( 'Digispot AI: Single post type enabled: ' . $post_type );
        }
        
        // Generate the sitemap file
        $this->generate_sitemap_file($all_posts, $config, $sitemap_dir, 'sitemap.xml');
    }
    
    /**
     * Legacy method - kept for backward compatibility
     */
    public function digispot_generate_sitemap_index($sitemap_dir, $generated_sitemaps) {
        Digispot_Logger::debug( 'Digispot AI: Using legacy sitemap index method' );
        $this->generate_sitemap_index($sitemap_dir, $generated_sitemaps);
    }
    

    
    
    /**
     * Setup sitemap directory
     */
    /**
     * Write a sitemap with the xml-stylesheet instruction that makes it
     * readable in a browser (sitemap.css beside it). SimpleXML documents are
     * written through their DOM owner document.
     *
     * @param SimpleXMLElement|DOMDocument $xml_or_dom
     * @return bool
     */
    private function save_xml($xml_or_dom, string $path): bool {
        $doc = $xml_or_dom instanceof SimpleXMLElement ? dom_import_simplexml($xml_or_dom)->ownerDocument : $xml_or_dom;
        if (!$doc instanceof DOMDocument) {
            return false;
        }
        Digispot_Sitemap_Stylesheet::ensure_file(dirname($path));
        Digispot_Sitemap_Stylesheet::add_pi($doc);
        $ok = false !== $doc->save($path);
        if (!$ok) {
            $this->write_failed = true;
        }
        return $ok;
    }

    private function setup_sitemap_directory() {
        $sitemap_dir = digispot_ai_sitemap_dir();
        
        if (!file_exists($sitemap_dir)) {
            wp_mkdir_p($sitemap_dir);
        }
        
        return $sitemap_dir;
    }
    
    /**
     * Clean up old sitemap files
     */
    private function cleanup_old_sitemaps($sitemap_dir, $current_sitemaps) {
        $current_files = ['sitemap.xml'];
        
        foreach ($current_sitemaps as $sitemap_info) {
            $current_files[] = $sitemap_info['filename'];
        }
        
        // Clean up XML sitemap files - use broader pattern to catch both old and new naming conventions
        $existing_files = glob($sitemap_dir . '*.xml');
        
        foreach ($existing_files as $file) {
            $filename = basename($file);
            // Skip non-sitemap files (like local-seo-locations.kml gets caught sometimes)
            if (strpos($filename, 'sitemap') !== false || strpos($filename, '-sitemap') !== false) {
                if (!in_array($filename, $current_files)) {
                    wp_delete_file($file);
                    Digispot_Logger::debug( "Digispot AI: Removed old sitemap file: {$filename}" );
                }
            }
        }
        
        // Clean up KML files if local sitemap is not in current sitemaps
        $has_local_sitemap = false;
        foreach ($current_sitemaps as $sitemap_info) {
            if ($sitemap_info['type'] === 'local') {
                $has_local_sitemap = true;
                break;
            }
        }
        
        if (!$has_local_sitemap) {
            $kml_file = $sitemap_dir . 'local-seo-locations.kml';
            if (file_exists($kml_file)) {
                wp_delete_file($kml_file);
                Digispot_Logger::debug( "Digispot AI: Removed local SEO KML file: local-seo-locations.kml" );
            }
        }
    }
    
    /**
     * Check if WooCommerce is active
     */
    private function is_woocommerce_active() {
        return class_exists('WooCommerce');
    }
    

    
    /**
     * Helper method to check if a post is excluded
     */
    private function is_post_excluded($post, $config) {
        if (empty($config['exclude_posts'])) {
            return false;
        }

        return isset(self::excluded_id_map($config['exclude_posts'])[(int) $post->ID]);
    }

    /**
     * Turn the stored "exclude posts" list into an [id => true] lookup.
     *
     * Rows are either bare IDs or ['id' => …] objects from the settings screen.
     *
     * @param mixed $rows Decoded digispot_exclude_posts value.
     * @return array<int,bool>
     */
    public static function excluded_id_map($rows): array {
        $ids = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $id = is_array($row) ? (int) ($row['id'] ?? 0) : (int) $row;
            if ($id) {
                $ids[$id] = true;
            }
        }
        return $ids;
    }
    
    /**
     * Get fallback configuration when API fails
     */
    private function get_fallback_configuration() {
        return [
            'links_per_sitemap' => 500,
            'include_images' => false,
            'include_featured_images' => false,
            'exclude_posts' => [],
            'include_posts' => true,
            'include_pages' => true,
            'include_products' => $this->is_woocommerce_active(),  // Auto-enable if WooCommerce is active
            'include_local_sitemap' => true,  // Default enabled for local sitemap
            'include_news_sitemap' => false, // Opt-in (only relevant for news sites)
            'include_video_sitemap' => false, // Opt-in
            'news_publication_name' => '',
            // Taxonomy defaults
            'include_categories' => true,
            'include_tags' => true,
            'include_product_categories' => $this->is_woocommerce_active(),
            'include_product_tags' => $this->is_woocommerce_active(),
        ];
    }
    
    /**
     * Legacy method for backward compatibility
     */
    public function digispot_generate_sitemap_for_type($post_type, $sitemap_dir) {
        // This method is kept for backward compatibility
        // but the new implementation handles everything in the main method
        Digispot_Logger::debug( 'Digispot AI: Using legacy sitemap generation method. Consider updating your code.' );
        
        $xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><urlset></urlset>');
        $xml->addAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');

        foreach ($this->post_id_chunks(array('post_type' => $post_type, 'post_status' => 'publish')) as $batch) {
            _prime_post_caches($batch, false, false);
            foreach ($batch as $id) {
                $post = get_post($id);
                if (!$post) {
                    continue;
                }
                $url = $xml->addChild('url');
                $url->addChild('loc', esc_url(get_permalink($post)));
                $url->addChild('lastmod', get_the_modified_time('c', $post));
                $url->addChild('changefreq', 'weekly');
                $url->addChild('priority', '0.7');
                clean_post_cache($id);
            }
        }

        $filename = $sitemap_dir . "{$post_type}s-sitemap.xml";
        $this->save_xml($xml, $filename);
    }
    
    /**
     * Generate paginated sitemaps for a taxonomy
     */
    private function generate_paginated_taxonomy_sitemaps($taxonomy, $config, $sitemap_dir) {
        // Get taxonomy info and settings
        $taxonomy_info = $this->get_taxonomy_info($taxonomy);
        
        if (!$taxonomy_info) {
            Digispot_Logger::debug( "Digispot AI: Unknown taxonomy: {$taxonomy}" );
            return [];
        }
        
        // Check WooCommerce requirement for product taxonomies
        if ($taxonomy_info['requires_woocommerce'] && !$this->is_woocommerce_active()) {
            Digispot_Logger::debug( "Digispot AI: WooCommerce not active, skipping {$taxonomy} sitemap" );
            return [];
        }
        
        // A taxonomy set to noindex in Titles & meta has no sitemap.
        if (self::type_noindexed('tax_' . $taxonomy_info['wp_taxonomy'])) {
            return [];
        }

        // One sitemap file's worth of terms per query: memory stays flat on
        // sites with very large taxonomies.
        $links_per_sitemap = max(1, intval($config['links_per_sitemap']));
        $total_terms = 0;
        $generated_sitemaps = [];

        // Name order as always, with the term id breaking ties so pages never overlap.
        $tie_break = static function ($clauses) {
            if (isset($clauses['orderby']) && false !== strpos($clauses['orderby'], 't.name')) {
                $clauses['order'] .= ', t.term_id ASC';
            }
            return $clauses;
        };
        for ($index = 0; ; $index++) {
            add_filter('terms_clauses', $tie_break);
            $chunk = get_terms(Digispot_Multilingual::query_args(array(
                'taxonomy'               => $taxonomy_info['wp_taxonomy'],
                'hide_empty'             => true,
                'number'                 => $links_per_sitemap,
                'offset'                 => $index * $links_per_sitemap,
                'orderby'                => 'name',
                'order'                  => 'ASC',
                'update_term_meta_cache' => false,
            )));
            remove_filter('terms_clauses', $tie_break);
            if (is_wp_error($chunk) || empty($chunk)) {
                break;
            }
            $total_terms += count($chunk);

            $sitemap_number = $index + 1;
            $filename = $sitemap_number === 1 
                ? "{$taxonomy_info['filename_base']}-sitemap.xml" 
                : "{$taxonomy_info['filename_base']}-sitemap-{$sitemap_number}.xml";
            
            $result = $this->generate_taxonomy_sitemap_file($chunk, $config, $sitemap_dir, $filename, $taxonomy_info);
            
            if ($result) {
                $generated_sitemaps[] = [
                    'filename' => $filename,
                    'type' => $taxonomy_info['type'],
                    'count' => count($chunk)
                ];
            }
            if (count($chunk) < $links_per_sitemap) {
                break;
            }
        }

        if (!$total_terms) {
            Digispot_Logger::info( "Digispot AI: No {$taxonomy} found for sitemap generation" );
            return [];
        }
        
        Digispot_Logger::debug( "Digispot AI: Generated " . count($generated_sitemaps) . " {$taxonomy} sitemap files for {$total_terms} total terms" );
        return $generated_sitemaps;
    }
    
    /**
     * Get taxonomy configuration info
     */
    private function get_taxonomy_info($taxonomy) {
        $taxonomies = array(
            'category' => array(
                'wp_taxonomy' => 'category',
                'filename_base' => 'categories',
                'type' => 'category',
                'priority' => '0.6',
                'requires_woocommerce' => false
            ),
            'tag' => array(
                'wp_taxonomy' => 'post_tag',
                'filename_base' => 'tags',
                'type' => 'tag',
                'priority' => '0.6',
                'requires_woocommerce' => false
            ),
            'product_category' => array(
                'wp_taxonomy' => 'product_cat',
                'filename_base' => 'product-categories',
                'type' => 'product_category',
                'priority' => '0.7',
                'requires_woocommerce' => true
            ),
            'product_tag' => array(
                'wp_taxonomy' => 'product_tag',
                'filename_base' => 'product-tags',
                'type' => 'product_tag',
                'priority' => '0.7',
                'requires_woocommerce' => true
            )
        );
        
        return isset($taxonomies[$taxonomy]) ? $taxonomies[$taxonomy] : false;
    }
    
    /**
     * Newest post_modified_gmt of the published posts in each term, one query per chunk.
     *
     * @param WP_Term[] $terms Terms.
     * @return array<int, string> term_id => GMT datetime.
     */
    private function terms_last_modified($terms) {
        global $wpdb;
        $ids = array_values(array_filter(array_map(static function ($t) {
            return isset($t->term_taxonomy_id) ? (int) $t->term_taxonomy_id : 0;
        }, (array) $terms)));
        if (!$ids) {
            return array();
        }
        $in = implode(',', array_fill(0, count($ids), '%d'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT tt.term_id, MAX(p.post_modified_gmt) AS m
             FROM {$wpdb->term_relationships} tr
             INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
             INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_status = 'publish'
             WHERE tr.term_taxonomy_id IN ({$in})
             GROUP BY tt.term_id",
            $ids
        ), ARRAY_A);
        $out = array();
        foreach ((array) $rows as $r) {
            if (!empty($r['m']) && '0000-00-00 00:00:00' !== $r['m']) {
                $out[(int) $r['term_id']] = (string) $r['m'];
            }
        }
        return $out;
    }

    /**
     * Generate individual taxonomy sitemap file
     */
    private function generate_taxonomy_sitemap_file($terms, $config, $sitemap_dir, $filename, $taxonomy_info) {
        Digispot_Logger::debug( "Digispot AI: Generating taxonomy sitemap file: {$filename} with " . count($terms) . " terms" );
        
        $xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><urlset></urlset>');
        $xml->addAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        
        $modified = $this->terms_last_modified($terms);
        foreach ($terms as $term) {
            $url = $xml->addChild('url');
            $url->addChild('loc', esc_url(get_term_link($term)));
            // The newest published post in the term (a term page changes when its posts do).
            if (!empty($modified[(int) $term->term_id])) {
                $url->addChild('lastmod', mysql2date('c', $modified[(int) $term->term_id] . ' +00:00', false));
            }
            $url->addChild('changefreq', 'weekly');
            $url->addChild('priority', $taxonomy_info['priority']);
        }
        
        $filepath = $sitemap_dir . $filename;
        $result = $this->save_xml($xml, $filepath);
        
        if (!$result) {
            Digispot_Logger::error( "Digispot AI: Failed to generate taxonomy sitemap file: {$filename}" );
            return false;
        }
        
        Digispot_Logger::debug( "Digispot AI: Successfully generated taxonomy sitemap: {$filename} at {$filepath}" );
        return true;
    }

    /**
     * Generate local sitemap and KML file for business locations
     */
    /**
     * Generate a Google News sitemap of posts published in the last 48 hours.
     *
     * Uses the Google News namespace. Returns ['count' => N] or false.
     */
    public function generate_news_sitemap($sitemap_dir, $config) {
        $publication = !empty($config['news_publication_name'])
            ? $config['news_publication_name']
            : get_bloginfo('name');
        $language = substr(get_bloginfo('language') ?: 'en', 0, 2);

        $posts = get_posts(Digispot_Multilingual::query_args(array(
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'posts_per_page' => 1000, // Google News caps at ~1000 / 48h
            'date_query'     => array(array('after' => '48 hours ago')),
        )));

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $urlset = $dom->createElementNS('http://www.sitemaps.org/schemas/sitemap/0.9', 'urlset');
        $urlset->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:news', 'http://www.google.com/schemas/sitemap-news/0.9');
        $dom->appendChild($urlset);

        $count = 0;
        foreach ($posts as $post) {
            // Match any robots value containing "noindex" (stored as
            // "noindex,follow" etc.), not just the exact string "noindex".
            if (!$this->is_indexable_post($post)) {
                continue;
            }
            $url = $dom->createElement('url');
            $url->appendChild($dom->createElement('loc', esc_url(get_permalink($post->ID))));

            $news = $dom->createElement('news:news');
            $pub  = $dom->createElement('news:publication');
            $pub->appendChild($dom->createElement('news:name', htmlspecialchars($publication, ENT_XML1)));
            $pub->appendChild($dom->createElement('news:language', $language));
            $news->appendChild($pub);
            $news->appendChild($dom->createElement('news:publication_date', get_the_date('c', $post->ID)));
            $news->appendChild($dom->createElement('news:title', htmlspecialchars(html_entity_decode(get_the_title($post->ID), ENT_QUOTES, "UTF-8"), ENT_XML1)));
            $url->appendChild($news);

            $urlset->appendChild($url);
            $count++;
        }

        // Fail loudly (return false) if the write fails — don't claim success
        // on a read-only/full disk.
        if (!$this->save_xml($dom, $sitemap_dir . '/news-sitemap.xml')) {
            Digispot_Logger::error( 'Digispot AI: failed to write news-sitemap.xml (check uploads dir permissions/disk).' );
            return false;
        }
        return array('count' => $count);
    }

    /**
     * Generate a video sitemap of posts/pages whose rendered content contains
     * a detectable video embed. Uses the Google Video namespace.
     */
    public function generate_video_sitemap($sitemap_dir, $config) {
        require_once dirname( __DIR__ ) . '/audit/lib/class-video-parser.php';

        $posts = get_posts(Digispot_Multilingual::query_args(array(
            'post_type'      => array('post', 'page'),
            'post_status'    => 'publish',
            'posts_per_page' => 2000,
        )));

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $urlset = $dom->createElementNS('http://www.sitemaps.org/schemas/sitemap/0.9', 'urlset');
        $urlset->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:video', 'http://www.google.com/schemas/sitemap-video/1.1');
        $dom->appendChild($urlset);

        // Videos come from the video index (Digispot_Video_Index): the video's own
        // title, description, thumbnail and duration. Until every page has been
        // indexed once, a page without an index entry is rendered and parsed as before.
        $indexed_all = class_exists('Digispot_Video_Index') && (int) get_option(Digispot_Video_Index::BACKFILL, 0) < 0;
        $count       = 0;
        foreach ($posts as $post) {
            if (!$this->is_indexable_post($post)) {
                continue;
            }
            $entries = array();
            $stored  = class_exists('Digispot_Video_Index') ? Digispot_Video_Index::get($post->ID) : array();
            if ($stored) {
                foreach ($stored as $v) {
                    $v         = Digispot_Video_Index::resolved($v, $post);
                    $entries[] = array(
                        'thumb'    => (string) $v['thumbnail_url'],
                        'title'    => (string) $v['name'],
                        'desc'     => (string) $v['description'],
                        'player'   => (string) ($v['embed_url'] ?? ''),
                        'content'  => (string) ($v['content_url'] ?? ''),
                        'duration' => (int) ($v['duration'] ?? 0),
                    );
                }
            } elseif (!$indexed_all) {
                $rendered = apply_filters('the_content', $post->post_content);
                foreach (Digispot_Video_Parser::from_html((string) $rendered) as $v) {
                    if (empty($v['src'])) {
                        continue;
                    }
                    $native    = 'native' === ($v['type'] ?? '');
                    $entries[] = array(
                        'thumb'    => (string) get_the_post_thumbnail_url($post->ID, 'full'),
                        'title'    => html_entity_decode(get_the_title($post->ID), ENT_QUOTES, 'UTF-8'),
                        'desc'     => html_entity_decode(wp_trim_words(wp_strip_all_tags($post->post_content), 30), ENT_QUOTES, 'UTF-8'),
                        'player'   => $native ? '' : (string) $v['src'],
                        'content'  => $native ? (string) $v['src'] : '',
                        'duration' => 0,
                    );
                }
            }

            $url = null;
            foreach ($entries as $e) {
                // Google requires a thumbnail image; the page URL is not one.
                if ('' === $e['thumb'] || !wp_http_validate_url($e['thumb']) || ('' === $e['player'] && '' === $e['content'])) {
                    continue;
                }
                if (null === $url) {
                    $url = $dom->createElement('url');
                    $url->appendChild($dom->createElement('loc', esc_url(get_permalink($post->ID))));
                }
                $video = $dom->createElement('video:video');
                $video->appendChild($dom->createElement('video:thumbnail_loc', esc_url($e['thumb'])));
                $video->appendChild($dom->createElement('video:title', htmlspecialchars(wp_html_excerpt($e['title'], 100, ''), ENT_XML1)));
                $video->appendChild($dom->createElement('video:description', htmlspecialchars(wp_html_excerpt('' !== $e['desc'] ? $e['desc'] : $e['title'], 2048, ''), ENT_XML1)));
                // Media files use content_loc; embeds use player_loc.
                if ('' !== $e['content']) {
                    $video->appendChild($dom->createElement('video:content_loc', esc_url($e['content'])));
                } else {
                    $video->appendChild($dom->createElement('video:player_loc', esc_url($e['player'])));
                }
                if ($e['duration'] > 0) {
                    $video->appendChild($dom->createElement('video:duration', (string) min(28800, $e['duration'])));
                }
                $url->appendChild($video);
            }
            if (null !== $url) {
                $urlset->appendChild($url);
                $count++;
            }
        }

        if (!$this->save_xml($dom, $sitemap_dir . '/video-sitemap.xml')) {
            Digispot_Logger::error( 'Digispot AI: failed to write video-sitemap.xml (check uploads dir permissions/disk).' );
            return false;
        }
        return array('count' => $count);
    }

    private function generate_local_sitemap_and_kml($sitemap_dir, $config) {
        // Get all local SEO business data
        $business_data = $this->get_all_local_seo_data();
        
        if (empty($business_data)) {
            Digispot_Logger::info( "Digispot AI: No local SEO data found for sitemap generation" );
            return false;
        }
        
        // Generate local-sitemap.xml
        $this->generate_local_sitemap_xml($business_data, $sitemap_dir);
        
        // Generate local-seo-locations.kml
        $this->generate_local_seo_kml($business_data, $sitemap_dir);
        
        return array('count' => count($business_data));
    }
    
    /**
     * Get all local SEO business data from database
     */
    private function get_all_local_seo_data() {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'digispot_local_seo_data';
        
        // Check if table exists
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") != $table_name) {
            Digispot_Logger::debug( "Digispot AI: Local SEO table does not exist" );
            return array();
        }
        
        $results = $wpdb->get_results(
            "SELECT * FROM $table_name ORDER BY created_at DESC",
            ARRAY_A
        );
        
        if ($results) {
            foreach ($results as &$result) {
                // Decode JSON fields
                $result['phone_numbers'] = json_decode($result['phone_numbers'], true);
                $result['business_hours'] = json_decode($result['business_hours'], true);
            }
        }
        
        return $results ?: array();
    }
    
    /**
     * Generate local-sitemap.xml
     */
    private function generate_local_sitemap_xml($business_data, $sitemap_dir) {
        $upload_url = digispot_ai_sitemap_url();
        
        $xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><urlset></urlset>');
        $xml->addAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        
        // Add KML file as a URL entry
        $url = $xml->addChild('url');
        $url->addChild('loc', esc_url($upload_url . 'local-seo-locations.kml'));
        $url->addChild('lastmod', gmdate('c'));
        $url->addChild('changefreq', 'weekly');
        $url->addChild('priority', '0.8');
        
        $filepath = $sitemap_dir . 'local-sitemap.xml';
        $result = $this->save_xml($xml, $filepath);
        
        if ($result) {
            Digispot_Logger::debug( "Digispot AI: Successfully generated local-sitemap.xml" );
        } else {
            Digispot_Logger::error( "Digispot AI: Failed to generate local-sitemap.xml" );
        }
        
        return $result;
    }
    
    /**
     * Generate local-seo-locations.kml
     */
    private function generate_local_seo_kml($business_data, $sitemap_dir) {
        $kml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><kml xmlns="http://www.opengis.net/kml/2.2"></kml>');
        $document = $kml->addChild('Document');
        
        // Add document info
        $document->addChild('name', 'Local Business Locations');
        $document->addChild('description', 'Business locations for local SEO');
        
        foreach ($business_data as $business) {
            // A KML placemark is a map pin. Businesses that travel to customers
            // (or are online only) keep their street and pin private, so they
            // are left out of the file entirely.
            $mode = class_exists('Digispot_Business_Profile')
                ? Digispot_Business_Profile::sanitize_service_mode($business['service_mode'] ?? 'storefront')
                : (string) ($business['service_mode'] ?? 'storefront');
            if ('storefront' !== $mode) {
                continue;
            }
            $placemark = $document->addChild('Placemark');
            
            // Business name as placemark name
            $placemark->addChild('name', htmlspecialchars($business['business_name']));
            
            // Create detailed description with all business information
            $description = $this->create_kml_description($business);
            $placemark->addChild('description', htmlspecialchars($description));
            
            // Add address as extended data
            $extendedData = $placemark->addChild('ExtendedData');
            $this->add_kml_data($extendedData, 'address', $business['street_address']);
            $this->add_kml_data($extendedData, 'city', $business['city']);
            $this->add_kml_data($extendedData, 'state', $business['state_province']);
            $this->add_kml_data($extendedData, 'country', $business['country']);
            $this->add_kml_data($extendedData, 'website', $business['website_url']);
            $this->add_kml_data($extendedData, 'email', $business['email']);
            $this->add_kml_data($extendedData, 'type', $business['business_type']);
            
            // Add phone numbers
            // Stored as a plain list of strings; tolerate legacy {number,type} arrays too.
            if (!empty($business['phone_numbers'])) {
                $phone_index = 0;
                foreach ((array) $business['phone_numbers'] as $phone) {
                    if (is_array($phone)) {
                        $num  = isset($phone['number']) ? (string) $phone['number'] : '';
                        $type = isset($phone['type']) ? (string) $phone['type'] : '';
                        $value = $num . ($type !== '' ? ' (' . $type . ')' : '');
                    } elseif (is_scalar($phone)) {
                        $value = (string) $phone;
                    } else {
                        continue;
                    }
                    if ($value === '') {
                        continue;
                    }
                    $phone_index++;
                    $this->add_kml_data($extendedData, 'phone_' . $phone_index, $value);
                }
            }
            
            // Add coordinates if available
            if (!empty($business['latitude']) && !empty($business['longitude'])) {
                $point = $placemark->addChild('Point');
                $coordinates = $business['longitude'] . ',' . $business['latitude'] . ',0';
                $point->addChild('coordinates', $coordinates);
            }
        }
        
        $filepath = $sitemap_dir . 'local-seo-locations.kml';
        $result = $kml->asXML($filepath);
        
        if ($result) {
            Digispot_Logger::debug( "Digispot AI: Successfully generated local-seo-locations.kml with " . count($business_data) . " business locations" );
        } else {
            Digispot_Logger::error( "Digispot AI: Failed to generate local-seo-locations.kml" );
        }
        
        return $result;
    }
    
    /**
     * Create detailed KML description with all business data
     */
    private function create_kml_description($business) {
        // Plain HTML: addChild() escapes it, which KML readers decode.
        $description = "<h3>" . htmlspecialchars($business['business_name']) . "</h3>";
        $description .= "<p><strong>Type:</strong> " . htmlspecialchars($business['business_type']) . "</p>";
        $description .= "<p><strong>Description:</strong> " . htmlspecialchars((string) ($business['description'] ?? '')) . "</p>";
        
        // Address
        $description .= "<p><strong>Address:</strong><br>";
        $description .= htmlspecialchars($business['street_address']) . "<br>";
        $description .= htmlspecialchars($business['city']) . ", " . htmlspecialchars($business['state_province']) . "<br>";
        $description .= htmlspecialchars($business['country']) . "</p>";
        
        // Contact Information
        $description .= "<p><strong>Contact:</strong><br>";
        $description .= "Email: <a href='mailto:" . htmlspecialchars($business['email']) . "'>" . htmlspecialchars($business['email']) . "</a><br>";
        $description .= "Website: <a href='" . htmlspecialchars($business['website_url']) . "' target='_blank'>" . htmlspecialchars($business['website_url']) . "</a></p>";
        
        // Phone Numbers
        if (!empty($business['phone_numbers'])) {
            $description .= "<p><strong>Phone Numbers:</strong><br>";
            foreach ((array) $business['phone_numbers'] as $phone) {
                if (is_array($phone)) {
                    $num = isset($phone['number']) ? $phone['number'] : '';
                    $type = isset($phone['type']) ? $phone['type'] : '';
                    $description .= htmlspecialchars($num) . ($type ? " (" . htmlspecialchars($type) . ")" : '') . "<br>";
                } elseif (is_scalar($phone)) {
                    $description .= htmlspecialchars((string) $phone) . "<br>";
                }
            }
            $description .= "</p>";
        }
        
        // Business Hours
        if (!empty($business['business_hours'])) {
            $description .= "<p><strong>Business Hours:</strong><br>";
            if (is_array($business['business_hours'])) {
                foreach ($business['business_hours'] as $day => $hours) {
                    if (!empty($hours)) {
                        $hours_str = is_array($hours) ? implode('-', $hours) : (string) $hours;
                        $description .= ucfirst(htmlspecialchars($day)) . ": " . htmlspecialchars($hours_str) . "<br>";
                    }
                }
            } elseif (is_scalar($business['business_hours'])) {
                $description .= htmlspecialchars((string) $business['business_hours']) . "<br>";
            }
            $description .= "</p>";
        }
        
        return $description;
    }
    
    /**
     * Add data to KML extended data
     */
    private function add_kml_data($extendedData, $name, $value) {
        if (!empty($value)) {
            $data = $extendedData->addChild('Data');
            $data->addAttribute('name', $name);
            $data->addChild('value', htmlspecialchars($value));
        }
    }
}

?>