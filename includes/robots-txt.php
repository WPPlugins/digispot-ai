<?php

/**
 * Robots.txt Management for Digispot AI Plugin
 * 
 * Handles virtual robots.txt content generation using WordPress robots_txt filter
 * Includes physical file detection for production environments
 * Dynamic content generation based on user crawler configurations
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Robots_Manager {
    
    /**
     * Initialize the robots.txt management
     */
    public function init() {
        // Create database table on init
        $this->create_robots_config_table();
        
        // Hook into WordPress robots_txt filter
        add_filter('robots_txt', array($this, 'generate_robots_content'), 99, 2);
        
        // Add admin notices for physical file detection (production only)
        add_action('admin_notices', array($this, 'show_physical_file_notice'));
        
        // Add AJAX handler for dismissing notice
        add_action('wp_ajax_digispot_dismiss_robots_notice', array($this, 'dismiss_physical_file_notice'));
    }
    
    /**
     * Generate custom robots.txt content
     * 
     * @param string $output The default robots.txt output
     * @param bool $public Whether the site is public
     * @return string Modified robots.txt content
     */
    public function generate_robots_content($output, $public) {
        // Check if site is public (if not, WordPress will handle with default disallow all)
        if (!$public) {
            return $output; // Let WordPress handle non-public sites
        }
        
        // Another SEO plugin owns the head (Digispot stands down for head tags):
        // its robots.txt stays as it is.
        if (class_exists('Digispot_Head_Manager') && !Digispot_Head_Manager::owns_head()) {
            return $output;
        }

        // For production: Check if physical robots.txt file exists
        if (!$this->is_localhost() && $this->physical_robots_file_exists()) {
            // Don't override if physical file exists - WordPress will serve the physical file
            // We'll show an admin notice instead
            return $output;
        }
        
        // Generate dynamic robots.txt content based on user configuration
        $custom_content = $this->generate_dynamic_robots_content();
        
        return $custom_content;
    }
    
    /**
     * Generate dynamic robots.txt content based on user configuration
     * 
     * @return string Dynamic robots.txt content
     */
    private function generate_dynamic_robots_content() {
        // Get user configuration
        $config = $this->get_robots_config();
        
        // If no configuration exists, return default content
        if (!$config || empty($config['crawlers'])) {
            return $this->get_default_robots_content();
        }
        
        // Generate content based on configuration
        return $this->build_robots_from_config($config);
    }
    
    /**
     * Build robots.txt content from saved configuration
     *
     * @param array $config User configuration
     * @return string Generated robots.txt content
     */
    /**
     * The sitemap this site really serves: Digispot's (pretty /sitemap.xml at a root
     * install, the generated file elsewhere), else WordPress core's, else none.
     */
    public static function sitemap_url() {
        if (function_exists('digispot_module_enabled') && digispot_module_enabled('sitemap')) {
            $home_path = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
            return ('' === trim($home_path, '/') || !function_exists('digispot_ai_sitemap_url'))
                ? home_url('/sitemap.xml')
                : digispot_ai_sitemap_url() . 'sitemap.xml';
        }
        if (function_exists('wp_sitemaps_get_server') && wp_sitemaps_get_server()->sitemaps_enabled()) {
            return (string) get_sitemap_url('index');
        }
        return '';
    }

    private function build_robots_from_config($config) {
        $content = '';
        $site_url = home_url();
        $sitemap_url = self::sitemap_url();

        $crawlers = $config['crawlers'] ?? array();
        $mode = $config['mode'] ?? 'permissive'; // Default to permissive mode

        if ($mode === 'restrictive') {
            // RESTRICTIVE MODE: Only allow explicitly enabled crawlers
            // Get all enabled crawlers
            $enabled_crawlers = array();

            foreach ($crawlers as $crawler) {
                // Only include enabled crawlers
                if (!isset($crawler['enabled']) || !$crawler['enabled']) {
                    continue;
                }
                $enabled_crawlers[] = $crawler;
            }

            // Output rules per enabled crawler (each gets its own block)
            if (!empty($enabled_crawlers)) {
                foreach ($enabled_crawlers as $crawler) {
                    $user_agent = $crawler['userAgent'] ?? $crawler['name'] ?? 'Unknown';

                    $content .= "User-agent: {$user_agent}\n";
                    $content .= "Allow: /\n";
                    $content .= $this->get_standard_disallow_rules();
                    $content .= $this->crawl_delay_line($crawler) . "\n";
                }
            }

            // Add catch-all rule to block all other crawlers
            $content .= "User-agent: *\n";
            $content .= "Disallow: /\n\n";

        } else {
            // PERMISSIVE MODE (Default): Allow all crawlers by default, block only disabled ones

            // First, explicitly block any disabled crawlers
            $disabled_crawlers = array();
            foreach ($crawlers as $crawler) {
                if (isset($crawler['enabled']) && $crawler['enabled'] === false) {
                    $disabled_crawlers[] = $crawler;
                }
            }

            // Add explicit blocks for disabled crawlers
            if (!empty($disabled_crawlers)) {
                foreach ($disabled_crawlers as $crawler) {
                    $user_agent = $crawler['userAgent'] ?? $crawler['name'] ?? 'Unknown';
                    $content .= "User-agent: {$user_agent}\n";
                    $content .= "Disallow: /\n\n";
                }
            }

            // Now add specific rules for enabled crawlers with custom settings
            $enabled_crawlers_with_custom = array();
            foreach ($crawlers as $crawler) {
                if (isset($crawler['enabled']) && $crawler['enabled'] === true) {
                    // Only a crawler with its own crawl delay needs a group of its own.
                    if ('' !== $this->crawl_delay_line($crawler)) {
                        $enabled_crawlers_with_custom[] = $crawler;
                    }
                }
            }

            // Add rules for crawlers with custom settings
            if (!empty($enabled_crawlers_with_custom)) {
                foreach ($enabled_crawlers_with_custom as $crawler) {
                    $user_agent = $crawler['userAgent'] ?? $crawler['name'] ?? 'Unknown';

                    $content .= "User-agent: {$user_agent}\n";
                    $content .= "Allow: /\n";
                    $content .= $this->get_standard_disallow_rules();
                    $content .= $this->crawl_delay_line($crawler) . "\n";
                }
            }

            // Add catch-all rule allowing all other crawlers with standard protections
            $content .= "User-agent: *\n";
            $content .= "Allow: /\n";
            $content .= $this->get_standard_disallow_rules() . "\n";
        }

        // Add sitemap (none when no sitemap is served).
        if ('' !== $sitemap_url) {
            $content .= "Sitemap: {$sitemap_url}\n";
        }

        return trim($content);
    }
    
    /**
     * "Crawl-delay: N" for a crawler given its own delay above 1 second, else ''.
     * No blanket delay: Google ignores the directive and Bing honours it, so a
     * site-wide 1s delay only slows Bing's crawl.
     */
    private function crawl_delay_line($crawler) {
        $delay = isset($crawler['crawlDelay']) ? (int) $crawler['crawlDelay'] : 0;
        return $delay > 1 ? "Crawl-delay: {$delay}\n" : '';
    }

    /**
     * Get standard disallow rules for enabled crawlers
     * 
     * @return string Disallow rules
     */
    private function get_standard_disallow_rules() {
        $rules = '';
        $disallow_paths = array(
            '/admin/',
            '/wp-admin/',
            '/wp-login.php',
            '/wp-register.php',
            '/wp-config.php',
            '/readme.html',
            '/license.txt',
            '/xmlrpc.php',
            '/cgi-bin/',
            '/tmp/',
            '/private/',
            '/api/'
        );
        
        foreach ($disallow_paths as $path) {
            $rules .= "Disallow: {$path}\n";
        }
        // Front-end features call admin-ajax.php; crawlers must be able to fetch it.
        $rules .= "Allow: /wp-admin/admin-ajax.php\n";

        return $rules;
    }
    
    /**
     * Get default robots.txt content (fallback when no configuration exists)
     *
     * @return string Default robots.txt content
     */
    private function get_default_robots_content() {
        $sitemap_url = self::sitemap_url();

        $content = "User-agent: *\n";
        $content .= "Allow: /\n";
        $content .= $this->get_standard_disallow_rules() . "\n";
        if ('' !== $sitemap_url) {
            $content .= "Sitemap: {$sitemap_url}\n";
        }

        return $content;
    }
    
    /**
     * Create robots configuration database table
     */
    private function create_robots_config_table() {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'digispot_robots_config';
        
        $charset_collate = $wpdb->get_charset_collate();
        
        $sql = "CREATE TABLE $table_name (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            config_data longtext NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    }
    
    /**
     * Get robots configuration from database
     * 
     * @return array|null Configuration data or null if not found
     */
    public function get_robots_config() {
        global $wpdb;

        $table_name = $wpdb->prefix . 'digispot_robots_config';

        $result = $wpdb->get_var("SELECT config_data FROM $table_name ORDER BY id DESC LIMIT 1");

        if ($result) {
            $config = json_decode($result, true);
            return (json_last_error() === JSON_ERROR_NONE) ? $this->merge_default_crawlers($config) : null;
        }

        return null;
    }

    /**
     * Merge default crawlers into a saved configuration.
     *
     * Adds crawlers introduced after the config was saved and refreshes
     * identity fields (user-agent strings change over time, e.g. Anthropic's
     * Claude-Web became ClaudeBot) while preserving the user's saved
     * enabled/allowAll choices and any custom crawlers they added.
     *
     * @param array $config Saved configuration
     * @return array Merged configuration
     */
    private function merge_default_crawlers($config) {
        if (!is_array($config)) {
            return $config;
        }

        $defaults = $this->get_default_config();
        $saved_by_id = array();
        foreach ($config['crawlers'] ?? array() as $crawler) {
            if (isset($crawler['id'])) {
                $saved_by_id[$crawler['id']] = $crawler;
            }
        }

        $merged = array();
        foreach ($defaults['crawlers'] as $default_crawler) {
            if (isset($saved_by_id[$default_crawler['id']])) {
                $saved = $saved_by_id[$default_crawler['id']];
                $default_crawler['enabled'] = $saved['enabled'] ?? $default_crawler['enabled'];
                $default_crawler['allowAll'] = $saved['allowAll'] ?? $default_crawler['allowAll'];
                unset($saved_by_id[$default_crawler['id']]);
            }
            $merged[] = $default_crawler;
        }

        // Keep custom crawlers the user added themselves. An entry with a
        // default crawler's user agent under another id (older screens saved
        // ChatGPT-User as "chatgpt") is folded into that crawler, so the file
        // never carries two groups for one bot; a block on either one wins.
        $default_index = array();
        foreach ($merged as $i => $crawler) {
            $default_index[strtolower((string) ($crawler['userAgent'] ?? ''))] = $i;
        }
        foreach ($saved_by_id as $custom_crawler) {
            $ua = strtolower((string) ($custom_crawler['userAgent'] ?? ''));
            if ('' !== $ua && isset($default_index[$ua])) {
                if (isset($custom_crawler['enabled']) && false === $custom_crawler['enabled']) {
                    $merged[$default_index[$ua]]['enabled'] = false;
                }
                continue;
            }
            $merged[] = $custom_crawler;
        }

        $config['crawlers'] = $merged;

        return $config;
    }
    
    /**
     * Save robots configuration to database
     * 
     * @param array $config Configuration data
     * @return bool Success status
     */
    public function save_robots_config($config) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'digispot_robots_config';
        
        $config_json = wp_json_encode($config);
        
        // Check if configuration exists
        $existing = $wpdb->get_row("SELECT id FROM $table_name ORDER BY id DESC LIMIT 1");
        
        if ($existing) {
            // Update existing record
            $result = $wpdb->update(
                $table_name,
                array('config_data' => $config_json),
                array('id' => $existing->id),
                array('%s'),
                array('%d')
            );
        } else {
            // Insert new record
            $result = $wpdb->insert(
                $table_name,
                array('config_data' => $config_json),
                array('%s')
            );
        }
        
        return $result !== false;
    }
    
    /**
     * Get default configuration with default crawlers
     *
     * @return array Default configuration
     */
    public function get_default_config() {
        return array(
            'mode' => 'permissive', // 'permissive' (default: allow all, block disabled) or 'restrictive' (only allow enabled)
            'crawlers' => array(
                // Search Engines (enabled by default)
                array(
                    'id' => 'googlebot',
                    'name' => 'Googlebot',
                    'userAgent' => 'Googlebot',
                    'description' => 'Google\'s web crawler',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'search',
                    'priority' => 1
                ),
                array(
                    'id' => 'bingbot',
                    'name' => 'Bingbot',
                    'userAgent' => 'bingbot',
                    'description' => 'Microsoft Bing\'s crawler',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'search',
                    'priority' => 2
                ),
                array(
                    'id' => 'duckduckbot',
                    'name' => 'DuckDuckBot',
                    'userAgent' => 'DuckDuckBot',
                    'description' => 'DuckDuckGo\'s crawler',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'search',
                    'priority' => 3
                ),
                array(
                    'id' => 'applebot',
                    'name' => 'Applebot',
                    'userAgent' => 'Applebot',
                    'description' => 'Apple\'s web crawler',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'search',
                    'priority' => 4
                ),
                array(
                    'id' => 'yandexbot',
                    'name' => 'YandexBot',
                    'userAgent' => 'YandexBot',
                    'description' => 'Yandex search engine crawler',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'search',
                    'priority' => 5
                ),
                // Social Media (enabled by default)
                array(
                    'id' => 'facebookbot',
                    'name' => 'Facebook/Instagram/WhatsApp',
                    'userAgent' => 'facebookexternalhit',
                    'description' => 'Facebook/Instagram/WhatsApp link previews',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'social',
                    'priority' => 1
                ),
                array(
                    'id' => 'twitterbot',
                    'name' => 'Twitter/X',
                    'userAgent' => 'Twitterbot',
                    'description' => 'Twitter/X link previews',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'social',
                    'priority' => 2
                ),
                array(
                    'id' => 'linkedinbot',
                    'name' => 'LinkedIn',
                    'userAgent' => 'LinkedInBot',
                    'description' => 'LinkedIn link previews',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'social',
                    'priority' => 3
                ),
                array(
                    'id' => 'bytespider',
                    'name' => 'Bytespider (ByteDance)',
                    'userAgent' => 'Bytespider',
                    'description' => 'ByteDance AI training crawler (Doubao)',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'ai',
                    'priority' => 4
                ),
                // AI Crawlers (enabled by default - users can block if needed)
                array(
                    'id' => 'gptbot',
                    'name' => 'GPTBot',
                    'userAgent' => 'GPTBot',
                    'description' => 'OpenAI\'s training crawler',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'ai',
                    'priority' => 2
                ),
                array(
                    'id' => 'claudebot',
                    'name' => 'ClaudeBot',
                    'userAgent' => 'ClaudeBot',
                    'description' => 'Anthropic\'s Claude training crawler',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'ai',
                    'priority' => 3
                ),
                array(
                    'id' => 'claudeuser',
                    'name' => 'Claude-User',
                    'userAgent' => 'Claude-User',
                    'description' => 'Claude user-initiated fetches',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'ai',
                    'priority' => 3
                ),
                array(
                    'id' => 'claudesearchbot',
                    'name' => 'Claude-SearchBot',
                    'userAgent' => 'Claude-SearchBot',
                    'description' => 'Anthropic\'s search indexing crawler (Claude answers with web results)',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'ai',
                    'priority' => 3
                ),
                array(
                    'id' => 'googleextended',
                    'name' => 'Google-Extended',
                    'userAgent' => 'Google-Extended',
                    'description' => 'Controls use of content for Google Gemini AI training',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'ai',
                    'priority' => 6
                ),
                array(
                    'id' => 'oaisearchbot',
                    'name' => 'OAI-SearchBot',
                    'userAgent' => 'OAI-SearchBot',
                    'description' => 'OpenAI\'s search indexing crawler (ChatGPT Search)',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'ai',
                    'priority' => 7
                ),
                array(
                    'id' => 'appleboteextended',
                    'name' => 'Applebot-Extended',
                    'userAgent' => 'Applebot-Extended',
                    'description' => 'Controls use of content for Apple Intelligence training',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'ai',
                    'priority' => 8
                ),
                array(
                    'id' => 'metaexternalagent',
                    'name' => 'Meta-ExternalAgent',
                    'userAgent' => 'meta-externalagent',
                    'description' => 'Meta\'s AI training and indexing crawler',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'ai',
                    'priority' => 9
                ),
                array(
                    'id' => 'ccbot',
                    'name' => 'CCBot',
                    'userAgent' => 'CCBot',
                    'description' => 'Common Crawl data collection',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'ai',
                    'priority' => 4
                ),
                array(
                    'id' => 'perplexitybot',
                    'name' => 'PerplexityBot',
                    'userAgent' => 'PerplexityBot',
                    'description' => 'Perplexity AI search engine',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'ai',
                    'priority' => 5
                ),
                array(
                    'id' => 'chatgptuser',
                    'name' => 'ChatGPT-User',
                    'userAgent' => 'ChatGPT-User',
                    'description' => 'ChatGPT user-initiated searches',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'ai',
                    'priority' => 1
                ),
                // SEO Tools (enabled by default)
                array(
                    'id' => 'ahrefsbot',
                    'name' => 'AhrefsBot',
                    'userAgent' => 'AhrefsBot',
                    'description' => 'Ahrefs SEO analysis tool',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'seo',
                    'priority' => 1
                ),
                array(
                    'id' => 'semrushbot',
                    'name' => 'SemrushBot',
                    'userAgent' => 'SemrushBot',
                    'description' => 'Semrush SEO analysis tool',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'seo',
                    'priority' => 2
                ),
                // Archive Services (enabled by default)
                array(
                    'id' => 'waybackbot',
                    'name' => 'Internet Archive',
                    'userAgent' => 'ia_archiver',
                    'description' => 'Internet Archive/Wayback Machine',
                    'enabled' => true,
                    'allowAll' => true,
                    'category' => 'archive',
                    'priority' => 1
                )
            ),
            'sitemaps' => array(
                array(
                    'id' => '1',
                    'url' => home_url('/sitemap.xml'),
                    'enabled' => true
                )
            ),
            'pathRules' => array(),
            'globalCrawlDelay' => array(1),
            'compactMode' => false
        );
    }
    
    /**
     * Check if we're running on localhost
     * 
     * @return bool True if localhost environment
     */
    private function is_localhost() {
        // Prefer WordPress' own environment declaration (WP 5.5+). It is what
        // site owners actually configure (WP_ENVIRONMENT_TYPE in wp-config),
        // so it beats guessing from the hostname.
        if (function_exists('wp_get_environment_type')) {
            if (in_array(wp_get_environment_type(), array('local', 'development'), true)) {
                return true;
            }
        }

        // home_url(), never $_SERVER['HTTP_HOST']. The request header is
        // (a) absent under WP-CLI and cron, which made those contexts fall
        // through to '' and get classified as PRODUCTION on a dev box, and
        // (b) attacker-controlled — sending `Host: evil.localhost` to a real
        // site flipped it to "local" and skipped the physical-robots.txt
        // conflict check below.
        $host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        if ('' === $host) {
            return false;
        }

        // wp_parse_url() keeps the brackets on an IPv6 literal ("[::1]"), so
        // strip them before comparing.
        $host = trim($host, '[]');

        if (in_array($host, array('localhost', '127.0.0.1', '::1'), true)) {
            return true;
        }

        // Anchored suffix match, not strpos(): `strpos($host, 'localhost')`
        // also matched `localhost.evil.com`. `.dev` is deliberately NOT here —
        // it is a real Google-owned public TLD with enforced HSTS, so live
        // sites run on it.
        return (bool) preg_match('/\.(local|test|localhost)$/', $host);
    }
    
    /**
     * Check if a physical robots.txt file exists in the site root
     * Only relevant for production environments
     * 
     * @return bool True if physical file exists
     */
    private function physical_robots_file_exists() {
        // Only check for production environments
        if ($this->is_localhost()) {
            return false;
        }
        
        $robots_file_path = ABSPATH . 'robots.txt';
        return file_exists($robots_file_path);
    }
    
    /**
     * Show admin notice if physical robots.txt file exists
     */
    public function show_physical_file_notice() {
        // Only show on production and only if physical file exists
        if ($this->is_localhost() || !$this->physical_robots_file_exists()) {
            return;
        }
        
        // Check if notice has been dismissed
        if (get_option('digispot_robots_physical_file_notice_dismissed', false)) {
            return;
        }
        
        // Only show on Digispot AI admin pages
        $screen = get_current_screen();
        if (!$screen || strpos($screen->id, 'digispot') === false) {
            return;
        }
        
        $robots_file_path = ABSPATH . 'robots.txt';
        
        ?>
        <div class="notice notice-warning is-dismissible" id="digispot-robots-physical-file-notice">
            <h3><?php esc_html_e('Physical robots.txt File Detected', 'digispot-ai'); ?></h3>
            <p>
                <strong><?php esc_html_e('Warning:', 'digispot-ai'); ?></strong> 
                <?php esc_html_e('A physical robots.txt file exists at:', 'digispot-ai'); ?>
                <code><?php echo esc_html($robots_file_path); ?></code>
            </p>
            <p>
                <?php esc_html_e('This physical file takes precedence over our plugin\'s virtual robots.txt content. To use Digispot AI\'s robots.txt management:', 'digispot-ai'); ?>
            </p>
            <ol>
                <li><?php esc_html_e('Backup the existing robots.txt file content if needed', 'digispot-ai'); ?></li>
                <li><?php esc_html_e('Delete or rename the physical robots.txt file', 'digispot-ai'); ?></li>
                <li><?php esc_html_e('Our plugin will then serve the virtual robots.txt content', 'digispot-ai'); ?></li>
            </ol>
            <p>
                <strong><?php esc_html_e('Current virtual content that will be served after removing the physical file:', 'digispot-ai'); ?></strong>
            </p>
            <pre style="background: #f1f1f1; padding: 10px; border-radius: 4px; font-family: monospace;"><?php echo esc_html($this->generate_dynamic_robots_content()); ?></pre>
            
            <?php ob_start(); ?>
                jQuery(document).ready(function($) {
                    $('#digispot-robots-physical-file-notice').on('click', '.notice-dismiss', function() {
                        $.ajax({
                            url: ajaxurl,
                            method: 'POST',
                            data: {
                                action: 'digispot_dismiss_robots_notice',
                                nonce: '<?php echo esc_js( wp_create_nonce('dismiss_robots_notice') ); ?>'
                            }
                        });
                    });
                });
            <?php digispot_ai_add_inline_script( 'robots-notice', ob_get_clean() ); ?>
        </div>
        <?php
    }
    
    /**
     * Handle AJAX request to dismiss the physical file notice
     */
    public function dismiss_physical_file_notice() {
        // Verify nonce
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'] ?? '')), 'dismiss_robots_notice')) {
            wp_die('Security check failed');
        }
        
        // Check user capabilities
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }
        
        // Set dismissed flag
        update_option('digispot_robots_physical_file_notice_dismissed', true);
        
        wp_send_json_success();
    }
    
    /**
     * Get the current robots.txt content (for debugging/preview)
     * 
     * @return array Content information
     */
    public function get_robots_info() {
        $info = array(
            'is_localhost' => $this->is_localhost(),
            'physical_file_exists' => $this->physical_robots_file_exists(),
            'virtual_content' => $this->generate_dynamic_robots_content(),
            'current_url' => home_url('/robots.txt'),
            'sitemap_url' => self::sitemap_url(),
            'saved_config' => $this->get_robots_config(),
            'default_config' => $this->get_default_config()
        );
        
        if ($info['physical_file_exists']) {
            $robots_file_path = ABSPATH . 'robots.txt';
            $info['physical_file_path'] = $robots_file_path;
            $info['physical_file_content'] = file_exists($robots_file_path) ? file_get_contents($robots_file_path) : '';
        }
        
        return $info;
    }
}

/**
 * What each default AI crawler is for. "search": fetches pages so an AI
 * assistant can cite and link them in answers (blocking it removes the site
 * from those answers). "training": collects content for model training
 * (blocking it does not affect AI search or Google rankings).
 *
 * @return array<string, string> crawler id => search|training
 */
function digispot_ai_crawler_roles() {
    return array(
        'oaisearchbot'       => 'search',
        'chatgptuser'        => 'search',
        'claudesearchbot'    => 'search',
        'claudeuser'         => 'search',
        'perplexitybot'      => 'search',
        'gptbot'             => 'training',
        'claudebot'          => 'training',
        'googleextended'     => 'training',
        'appleboteextended'  => 'training',
        'metaexternalagent'  => 'training',
        'ccbot'              => 'training',
        'bytespider'         => 'training',
    );
}

/**
 * Which AI crawlers Digispot's robots.txt lets in, split by role. null when
 * Digispot does not write robots.txt (module off, another SEO plugin owns
 * it, or a physical robots.txt file is served instead).
 *
 * @return array{search: array, training: array}|null each a list of {id, name, allowed}.
 */
function digispot_ai_crawler_access() {
    if (!function_exists('digispot_module_enabled') || !digispot_module_enabled('robots')) {
        return null;
    }
    if (class_exists('Digispot_Head_Manager') && !Digispot_Head_Manager::owns_head()) {
        return null;
    }
    if (file_exists(ABSPATH . 'robots.txt')) {
        return null;
    }
    $manager = new Digispot_Robots_Manager();
    $config  = $manager->get_robots_config();
    if (!$config) {
        $config = $manager->get_default_config();
    }
    $public = (bool) get_option('blog_public', 1);
    $roles  = digispot_ai_crawler_roles();
    $out    = array('search' => array(), 'training' => array());
    foreach ((array) ($config['crawlers'] ?? array()) as $c) {
        $id = (string) ($c['id'] ?? '');
        if (!isset($roles[$id])) {
            continue;
        }
        // Either mode: a listed crawler is let in exactly when it is switched on
        // (a site hidden from search engines blocks everyone).
        $allowed = $public && !empty($c['enabled']);
        $out[$roles[$id]][] = array('id' => $id, 'name' => (string) ($c['name'] ?? $id), 'allowed' => $allowed);
    }
    return $out;
}

// Initialize the robots manager (will be called from main class)
function digispot_init_robots_manager() {
    $robots_manager = new Digispot_Robots_Manager();
    $robots_manager->init();
    return $robots_manager;
}