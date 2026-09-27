<?php

/**
 * Redirects Management Class
 * Handles all redirect functionality for Digispot AI plugin
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Load Logger class
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-logger.php';
// Load Database Helper class
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-database-helper.php';

class Digispot_Redirects_Manager {

    /**
     * Redirect type constants
     */
    const REDIRECT_MOVED_PERMANENTLY = 301;
    const REDIRECT_FOUND = 302;
    const REDIRECT_SEE_OTHER = 303;
    const REDIRECT_TEMPORARY = 307;
    const REDIRECT_PERMANENT = 308;
    const REDIRECT_GONE = 410;          // serves 410 Gone, no Location
    const REDIRECT_UNAVAILABLE = 451;   // serves 451, no Location

    /** Redirect status codes that send a Location header. */
    const LOCATION_CODES = array( 301, 302, 303, 307, 308 );

    /** Status codes that serve a status with NO Location (content gone). */
    const NO_LOCATION_CODES = array( 410, 451 );

    /** ReDoS guards for regex redirects evaluated on every front-end request. */
    const REGEX_MAX_PATH_LEN = 512;   // skip regex matching for longer paths
    const REGEX_MAX_RULES    = 100;   // evaluate at most this many regex rules
    const REGEX_BACKTRACK_LIMIT = 100000; // PCRE backtrack ceiling per match

    /**
     * Database table name
     */
    private $table_name;

    /**
     * Constructor
     */
    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'digispot_redirects';
    }

    /**
     * Initialize the redirects functionality
     */
    public function init() {
        // Hook into template_redirect to check and execute redirects
        add_action('template_redirect', array($this, 'execute_redirect'), 1);
        
        // Hook into post updates to auto-create redirects when URLs change
        add_action('post_updated', array($this, 'maybe_create_redirect_on_slug_change'), 10, 3);
    }

    /**
     * Create the redirects table on plugin activation
     */
    public function create_table() {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$this->table_name} (
            id int(11) NOT NULL AUTO_INCREMENT,
            old_url varchar(500) NOT NULL,
            new_url varchar(500) NOT NULL,
            redirect_type int(3) NOT NULL DEFAULT 301,
            match_type varchar(10) NOT NULL DEFAULT 'exact',
            status varchar(20) NOT NULL DEFAULT 'active',
            hits int(11) NOT NULL DEFAULT 0,
            last_hit datetime NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY old_url (old_url),
            KEY status (status),
            KEY match_type (match_type),
            KEY hits (hits)
        ) {$charset_collate};";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);

        Digispot_Logger::info('Redirects table created/updated successfully');
    }

    /**
     * Execute redirect if URL matches
     */
    public function execute_redirect() {
        global $wpdb;

        // Get current request URI (sanitized)
        $current_url = isset( $_SERVER['REQUEST_URI'] )
            ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
            : '/';

        // Remove query parameters for matching
        $current_path = wp_parse_url($current_url, PHP_URL_PATH);
        
        // Normalize the path (remove trailing slash for consistency)
        $current_path = rtrim($current_path, '/');
        if (empty($current_path)) {
            $current_path = '/';
        }

        // 1. Exact match first (fast, indexed).
        $redirect = Digispot_Database_Helper::safe_get_row(
            "SELECT id, new_url, redirect_type, match_type FROM %i WHERE (old_url = %s OR old_url = %s) AND status = 'active' AND match_type = 'exact' LIMIT 1",
            $this->table_name,
            array($current_path, $current_path . '/')
        );

        // 2. Fall back to regex redirects, evaluated in id order. Bounded to
        // avoid CPU exhaustion from a catastrophic pattern: long paths skip
        // regex entirely, and only the first N active patterns are evaluated.
        if (!$redirect && strlen($current_path) <= self::REGEX_MAX_PATH_LEN) {
            $regex_rows = Digispot_Database_Helper::safe_get_results(
                "SELECT id, old_url, new_url, redirect_type FROM %i WHERE status = 'active' AND match_type = 'regex' ORDER BY id ASC LIMIT %d",
                $this->table_name,
                array(self::REGEX_MAX_RULES)
            );
            foreach ((array) $regex_rows as $row) {
                $matched = $this->regex_match($row->old_url, $current_path, $row->new_url);
                if ($matched !== false) {
                    $redirect = $row;
                    $redirect->new_url = $matched; // may include $1 backreferences
                    break;
                }
            }
        }

        if ($redirect) {
            $redirect_type = intval($redirect->redirect_type);

            $this->track_redirect_hit($redirect->id);

            // 410/451: serve the status with no Location header, then stop.
            if (in_array($redirect_type, self::NO_LOCATION_CODES, true)) {
                status_header($redirect_type);
                nocache_headers();
                exit;
            }

            // Otherwise it's a Location redirect; default invalid codes to 301.
            if (!in_array($redirect_type, self::LOCATION_CODES, true)) {
                $redirect_type = 301;
            }

            // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- admin-configured redirect rules may intentionally point to external domains.
            wp_redirect(esc_url_raw($redirect->new_url), $redirect_type);
            exit;
        }
    }

    /**
     * Apply a regex redirect pattern to the current path.
     *
     * The stored old_url is treated as a regex body (no delimiters); we add
     * delimiters + case-insensitive flag and guard against invalid patterns.
     * On match, backreferences ($1, $2) in new_url are substituted.
     *
     * @return string|false The resolved target URL, or false if no match.
     */
    private function regex_match($pattern, $path, $target) {
        if ($pattern === '' ) {
            return false;
        }
        // Build a delimited pattern; '#' rarely appears in URL patterns. Escape
        // any '#' in the stored pattern so it can't break out of the delimiters.
        $delimited = '#' . str_replace('#', '\\#', $pattern) . '#i';

        // Bound PCRE backtracking so a catastrophic pattern can't pin a CPU on
        // a malicious request. Restore the prior limits afterwards.
        $prev_backtrack = ini_get('pcre.backtrack_limit');
        $prev_recursion = ini_get('pcre.recursion_limit');
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- temporarily caps PCRE backtracking for admin regex rules; prior values restored.
        ini_set('pcre.backtrack_limit', (string) self::REGEX_BACKTRACK_LIMIT);
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- temporarily caps PCRE backtracking for admin regex rules; prior values restored.
        ini_set('pcre.recursion_limit', (string) self::REGEX_BACKTRACK_LIMIT);

        // Suppress warnings from a malformed stored pattern; treat as no-match.
        $result = @preg_match($delimited, $path);

        // A backtrack/recursion-limit hit returns false from preg_match; treat
        // it as a non-match rather than letting the pattern run unbounded.
        if ($result !== 1) {
            // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- temporarily caps PCRE backtracking for admin regex rules; prior values restored.
            ini_set('pcre.backtrack_limit', $prev_backtrack);
            // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- temporarily caps PCRE backtracking for admin regex rules; prior values restored.
            ini_set('pcre.recursion_limit', $prev_recursion);
            return false;
        }

        // Substitute backreferences from the target template.
        $resolved = @preg_replace($delimited, $target, $path);

        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- temporarily caps PCRE backtracking for admin regex rules; prior values restored.
        ini_set('pcre.backtrack_limit', $prev_backtrack);
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- temporarily caps PCRE backtracking for admin regex rules; prior values restored.
        ini_set('pcre.recursion_limit', $prev_recursion);

        return is_string($resolved) ? $resolved : $target;
    }

    /**
     * Track a redirect hit
     */
    private function track_redirect_hit($redirect_id) {
        Digispot_Database_Helper::safe_query(
            "UPDATE %i SET hits = hits + 1, last_hit = %s WHERE id = %d",
            $this->table_name,
            array(current_time('mysql'), $redirect_id)
        );
    }

    /**
     * Get all redirects with formatted data for frontend
     */
    public function get_redirects($limit = 50, $offset = 0) {
        $results = Digispot_Database_Helper::safe_get_results(
            "SELECT * FROM %i ORDER BY created_at DESC LIMIT %d OFFSET %d",
            $this->table_name,
            array($limit, $offset)
        );

        $total = Digispot_Database_Helper::safe_get_var(
            "SELECT COUNT(*) FROM %i",
            $this->table_name
        );

        // Format data for frontend
        $formatted_redirects = array();
        foreach ($results as $redirect) {
            $formatted_redirects[] = $this->format_redirect_for_frontend($redirect);
        }

        return array(
            'redirects' => $formatted_redirects,
            'total' => intval($total)
        );
    }

    /**
     * Format redirect data for frontend consumption
     */
    private function format_redirect_for_frontend($redirect) {
        $match_type = isset($redirect->match_type) ? $redirect->match_type : 'exact';
        $is_regex   = ('regex' === $match_type);

        // Regex sources are patterns, not URLs — don't run them through URL parsing.
        $source_url    = $is_regex ? $redirect->old_url : $this->build_full_url($redirect->old_url);
        $parsed_source = $is_regex ? array() : wp_parse_url($source_url);

        return array(
            'id' => strval($redirect->id),
            'sourceUrl' => $source_url,
            'targetUrl' => $redirect->new_url,
            'type' => strval($redirect->redirect_type),
            'matchType' => $match_type,
            'status' => $redirect->status,
            'hits' => intval($redirect->hits),
            'lastHit' => $redirect->last_hit ? $redirect->last_hit . 'Z' : null, // Add Z for ISO format
            'createdAt' => $redirect->created_at . 'Z', // Add Z for ISO format
            'scheme' => isset($parsed_source['scheme']) ? strtoupper($parsed_source['scheme']) : 'HTTPS',
            'host' => isset($parsed_source['host']) ? $parsed_source['host'] : wp_parse_url(home_url(), PHP_URL_HOST),
            'path' => $redirect->old_url,
            'statusMessage' => $this->get_status_message($redirect->redirect_type)
        );
    }

    /**
     * Build full URL from path
     */
    private function build_full_url($path) {
        if (strpos($path, 'http') === 0) {
            return $path; // Already full URL
        }
        return rtrim(home_url(), '/') . $path;
    }

    /**
     * Get status message for redirect type
     */
    private function get_status_message($redirect_type) {
        switch (intval($redirect_type)) {
            case 301:
                return 'Moved Permanently';
            case 302:
                return 'Found';
            case 303:
                return 'See Other';
            case 307:
                return 'Temporary Redirect';
            case 308:
                return 'Permanent Redirect';
            case 410:
                return 'Gone';
            case 451:
                return 'Unavailable For Legal Reasons';
            default:
                return 'Moved Permanently';
        }
    }

    /**
     * Create a new redirect
     */
    public function create_redirect($old_url, $new_url, $redirect_type = 301, $match_type = 'exact') {
        global $wpdb;

        $redirect_type = intval($redirect_type);
        $match_type    = in_array($match_type, array('exact', 'regex'), true) ? $match_type : 'exact';
        $is_regex      = ('regex' === $match_type);
        $no_location   = in_array($redirect_type, self::NO_LOCATION_CODES, true);

        // Sanitize inputs. Regex sources are patterns, not paths, so they are
        // not run through path sanitization. 410/451 have no target.
        $old_url = $is_regex ? sanitize_text_field($old_url) : $this->sanitize_url_path($old_url);
        $new_url = $no_location ? '' : esc_url_raw($new_url);

        // Validate redirect type (Location codes + 410/451).
        if (!in_array($redirect_type, array_merge(self::LOCATION_CODES, self::NO_LOCATION_CODES), true)) {
            return new WP_Error('invalid_redirect_type', 'Invalid redirect type provided', array('status' => 400));
        }

        // Validate a usable source.
        if (empty($old_url)) {
            return new WP_Error('missing_urls', 'A source URL or pattern is required', array('status' => 400));
        }
        // A target is required for Location redirects; not for 410/451.
        if (!$no_location && empty($new_url)) {
            return new WP_Error('missing_urls', 'A target URL is required for this redirect type', array('status' => 400));
        }

        // Validate a regex source compiles before storing it.
        if ($is_regex && false === @preg_match('#' . str_replace('#', '\\#', $old_url) . '#i', '')) {
            return new WP_Error('invalid_regex', 'The redirect pattern is not a valid regular expression', array('status' => 400));
        }

        // Loop prevention + chain consolidation only apply to exact Location
        // redirects (regex/410/451 have no single resolvable target to chain).
        if (!$is_regex && !$no_location) {
            if ($this->would_create_loop($old_url, $new_url)) {
                return new WP_Error('redirect_loop', 'This redirect would create a loop', array('status' => 400));
            }
            $this->consolidate_redirect_chains($old_url, $new_url);
        }

        // Insert into database
        $result = $wpdb->insert(
            $this->table_name,
            array(
                'old_url' => $old_url,
                'new_url' => $new_url,
                'redirect_type' => $redirect_type,
                'match_type' => $match_type,
                'status' => 'active',
                'hits' => 0,
                'last_hit' => null,
                'created_at' => current_time('mysql')
            ),
            array('%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s')
        );

        if ($result === false) {
            // Check if it's a duplicate entry
            if ($wpdb->last_error && strpos($wpdb->last_error, 'Duplicate entry') !== false) {
                return new WP_Error('duplicate_redirect', 'A redirect for this URL already exists', array('status' => 409));
            }
            
            return new WP_Error('database_error', 'Failed to create redirect', array('status' => 500));
        }

        // Get the created redirect and format it
        $created_redirect = Digispot_Database_Helper::safe_get_row(
            "SELECT * FROM %i WHERE id = %d",
            $this->table_name,
            array($wpdb->insert_id)
        );

        return $this->format_redirect_for_frontend($created_redirect);
    }

    /**
     * Delete a redirect
     */
    public function delete_redirect($id) {
        global $wpdb;

        $result = $wpdb->delete(
            $this->table_name,
            array('id' => intval($id)),
            array('%d')
        );

        return $result !== false;
    }

    /**
     * Toggle redirect status (active/inactive)
     */
    public function toggle_redirect_status($id) {
        global $wpdb;

        // Get current status
        $current_status = Digispot_Database_Helper::safe_get_var(
            "SELECT status FROM %i WHERE id = %d",
            $this->table_name,
            array($id)
        );

        if (!$current_status) {
            return new WP_Error('redirect_not_found', 'Redirect not found', array('status' => 404));
        }

        $new_status = ($current_status === 'active') ? 'inactive' : 'active';

        $result = $wpdb->update(
            $this->table_name,
            array('status' => $new_status),
            array('id' => intval($id)),
            array('%s'),
            array('%d')
        );

        if ($result === false) {
            return new WP_Error('database_error', 'Failed to toggle redirect status', array('status' => 500));
        }

        // Return updated redirect
        $updated_redirect = Digispot_Database_Helper::safe_get_row(
            "SELECT * FROM %i WHERE id = %d",
            $this->table_name,
            array($id)
        );

        return $this->format_redirect_for_frontend($updated_redirect);
    }

    /**
     * Update a redirect
     */
    public function update_redirect($id, $old_url, $new_url, $redirect_type = 301, $match_type = 'exact') {
        global $wpdb;

        $id            = intval($id);
        $redirect_type = intval($redirect_type);
        $match_type    = in_array($match_type, array('exact', 'regex'), true) ? $match_type : 'exact';
        $is_regex      = ('regex' === $match_type);
        $no_location   = in_array($redirect_type, self::NO_LOCATION_CODES, true);

        // Regex sources are patterns, not paths; 410/451 have no target.
        $old_url = $is_regex ? sanitize_text_field($old_url) : $this->sanitize_url_path($old_url);
        $new_url = $no_location ? '' : esc_url_raw($new_url);

        // Validate redirect type (Location codes + 410/451).
        if (!in_array($redirect_type, array_merge(self::LOCATION_CODES, self::NO_LOCATION_CODES), true)) {
            return new WP_Error('invalid_redirect_type', 'Invalid redirect type provided', array('status' => 400));
        }
        if (empty($old_url)) {
            return new WP_Error('missing_urls', 'A source URL or pattern is required', array('status' => 400));
        }
        if (!$no_location && empty($new_url)) {
            return new WP_Error('missing_urls', 'A target URL is required for this redirect type', array('status' => 400));
        }
        if ($is_regex && false === @preg_match('#' . str_replace('#', '\\#', $old_url) . '#i', '')) {
            return new WP_Error('invalid_regex', 'The redirect pattern is not a valid regular expression', array('status' => 400));
        }

        // Get the current redirect before updating
        $current_redirect = Digispot_Database_Helper::safe_get_row(
            "SELECT old_url, new_url FROM %i WHERE id = %d",
            $this->table_name,
            array($id)
        );

        // Loop prevention + chain consolidation only apply to exact Location redirects.
        if (!$is_regex && !$no_location) {
            if ($this->would_create_loop($old_url, $new_url, $id)) {
                return new WP_Error('redirect_loop', 'This redirect would create a loop', array('status' => 400));
            }
            if ($current_redirect && $current_redirect->new_url !== $new_url) {
                $this->consolidate_redirect_chains($old_url, $new_url);
            }
        }

        $result = $wpdb->update(
            $this->table_name,
            array(
                'old_url' => $old_url,
                'new_url' => $new_url,
                'redirect_type' => $redirect_type,
                'match_type' => $match_type
            ),
            array('id' => $id),
            array('%s', '%s', '%d', '%s'),
            array('%d')
        );

        if ($result === false) {
            return new WP_Error('database_error', 'Failed to update redirect', array('status' => 500));
        }

        // Return the formatted row (same shape as create_redirect) so callers
        // see the resolved type/matchType.
        $updated = Digispot_Database_Helper::safe_get_row(
            "SELECT * FROM %i WHERE id = %d",
            $this->table_name,
            array($id)
        );

        return $updated ? $this->format_redirect_for_frontend($updated) : array(
            'id' => strval($id),
            'old_url' => $old_url,
            'new_url' => $new_url,
            'redirect_type' => $redirect_type,
        );
    }

    /**
     * Sanitize URL path for old_url
     */
    private function sanitize_url_path($url) {
        // Remove protocol and domain if present
        $url = preg_replace('#^https?://[^/]+#', '', $url);
        
        // Ensure it starts with /
        if (!empty($url) && $url[0] !== '/') {
            $url = '/' . $url;
        }
        
        // Remove trailing slash except for root
        $url = rtrim($url, '/');
        if (empty($url)) {
            $url = '/';
        }
        
        // Sanitize
        return sanitize_text_field($url);
    }

    /**
     * Enhanced loop prevention - checks for direct and indirect loops
     */
    private function would_create_loop($old_url, $new_url, $exclude_id = null) {
        global $wpdb;

        // Parse the new URL to get just the path
        $new_path = wp_parse_url($new_url, PHP_URL_PATH);
        if (!$new_path) {
            return false;
        }

        $new_path = $this->sanitize_url_path($new_path);

        // Direct loop check: A→B, then B→A
        if ($old_url === $new_path) {
            return true;
        }

        // Indirect loop check: Follow the chain to see if it comes back to old_url
        $visited = array();
        $current_path = $new_path;
        $max_depth = 10; // Prevent infinite recursion
        $depth = 0;

        while ($depth < $max_depth) {
            // Avoid infinite loops in our check
            if (in_array($current_path, $visited)) {
                break;
            }
            $visited[] = $current_path;

            // Check if current_path redirects somewhere
            $query = "SELECT new_url FROM %i WHERE old_url = %s AND status = 'active'";
            $params = array($current_path);

            if ($exclude_id) {
                $query .= " AND id != %d";
                $params[] = $exclude_id;
            }

            $next_redirect = Digispot_Database_Helper::safe_get_var($query, $this->table_name, $params);

            if (!$next_redirect) {
                break; // No more redirects in chain
            }

            // Parse next URL
            $next_path = wp_parse_url($next_redirect, PHP_URL_PATH);
            if (!$next_path) {
                break;
            }

            $next_path = $this->sanitize_url_path($next_path);

            // Check if we've come back to the original old_url
            if ($next_path === $old_url) {
                return true; // Loop detected!
            }

            $current_path = $next_path;
            $depth++;
        }

        return false;
    }

    /**
     * Consolidate redirect chains when creating new redirects
     * When creating A→C, if there are existing redirects B→A, update them to B→C
     */
    private function consolidate_redirect_chains($old_url, $new_url) {
        global $wpdb;

        // Parse new URL to get path
        $new_path = wp_parse_url($new_url, PHP_URL_PATH);
        if (!$new_path) {
            $new_path = $new_url;
        }
        $new_path = $this->sanitize_url_path($new_path);

        // Find all redirects that point TO the old_url
        // If we're creating A→C, and there's B→A, we want to update B→A to B→C
        // FIXED: Use exact match instead of LIKE to prevent matching partial paths
        // (e.g., /blog should NOT match /blog-post)
        $redirects_to_update = Digispot_Database_Helper::safe_get_results(
            "SELECT id, old_url, new_url FROM %i WHERE (new_url = %s OR new_url = %s)",
            $this->table_name,
            array($old_url, $old_url . '/')
        );

        $updated_count = 0;
        foreach ($redirects_to_update as $redirect) {
            // Parse the redirect's new_url to get just the path
            $redirect_new_path = wp_parse_url($redirect->new_url, PHP_URL_PATH);
            if (!$redirect_new_path) {
                $redirect_new_path = $redirect->new_url;
            }
            $redirect_new_path = $this->sanitize_url_path($redirect_new_path);

            // Check if this redirect's destination matches our old_url
            if ($redirect_new_path === $old_url) {
                // Update this redirect to point to our new destination
                $update_result = $wpdb->update(
                    $this->table_name,
                    array('new_url' => $new_url),
                    array('id' => $redirect->id),
                    array('%s'),
                    array('%d')
                );

                if ($update_result !== false) {
                    $updated_count++;
                    Digispot_Logger::debug('Consolidated redirect chain', array(
                        'redirect_id' => $redirect->id,
                        'old_chain' => $redirect->old_url . '→' . $redirect->new_url,
                        'new_chain' => $redirect->old_url . '→' . $new_url
                    ));
                }
            }
        }

        if ($updated_count > 0) {
            Digispot_Logger::info('Consolidated redirects in chain', array(
                'count' => $updated_count,
                'chain' => $old_url . '→' . $new_url
            ));
        }

        return $updated_count;
    }

    /**
     * Get redirect statistics
     */
    public function get_stats() {
        $total = Digispot_Database_Helper::safe_get_var(
            "SELECT COUNT(*) FROM %i",
            $this->table_name
        );

        $by_type = Digispot_Database_Helper::safe_get_results(
            "SELECT redirect_type, COUNT(*) as count FROM %i GROUP BY redirect_type ORDER BY redirect_type",
            $this->table_name
        );

        $recent = Digispot_Database_Helper::safe_get_results(
            "SELECT old_url, new_url, redirect_type, created_at FROM %i ORDER BY created_at DESC LIMIT 5",
            $this->table_name
        );

        return array(
            'total' => intval($total),
            'by_type' => $by_type,
            'recent' => $recent
        );
    }

    /**
     * Auto-create redirect when post/page slug changes
     */
    public function maybe_create_redirect_on_slug_change($post_id, $post_after, $post_before) {
        // Only handle published posts and pages
        if (!in_array($post_after->post_type, array('post', 'page'))) {
            return;
        }

        // Skip if not published
        if ($post_after->post_status !== 'publish') {
            return;
        }

        // Skip revisions and autosaves
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        // Check if slug actually changed
        if ($post_before->post_name === $post_after->post_name) {
            return;
        }

        // Get old and new URLs
        $old_url = $this->get_post_url_by_slug($post_before->post_name, $post_after->post_type, $post_id);
        $new_url = get_permalink($post_id);

        if (!$old_url || !$new_url || $old_url === $new_url) {
            return;
        }

        // Extract paths from URLs
        $old_path = wp_parse_url($old_url, PHP_URL_PATH);
        $new_path = wp_parse_url($new_url, PHP_URL_PATH);
        
        if (!$old_path || !$new_path) {
            return;
        }

        $old_path = $this->sanitize_url_path($old_path);
        $new_path = $this->sanitize_url_path($new_path);

        global $wpdb;

        // Check for reverse redirect scenario
        // If there's a redirect from new_path to old_path, this is a reverse case
        $reverse_redirect = $wpdb->get_row($wpdb->prepare(
            "SELECT id, old_url, new_url FROM {$this->table_name} WHERE old_url = %s",
            $new_path
        ));

        if ($reverse_redirect) {
            // Check if this reverse redirect points to our old path
            $reverse_target_path = wp_parse_url($reverse_redirect->new_url, PHP_URL_PATH);
            if ($reverse_target_path) {
                $reverse_target_path = $this->sanitize_url_path($reverse_target_path);
                
                if ($reverse_target_path === $old_path) {
                    // This is a reverse redirect scenario!
                    // Delete the old redirect and create a new one in the opposite direction

                    Digispot_Logger::warning('Detected reverse redirect scenario', array(
                        'deleting' => $new_path . '→' . $old_path,
                        'creating' => $old_path . '→' . $new_path
                    ));

                    // Delete the old redirect
                    $delete_result = $wpdb->delete(
                        $this->table_name,
                        array('id' => $reverse_redirect->id),
                        array('%d')
                    );
                    
                    if ($delete_result) {
                        Digispot_Logger::debug('Deleted old reverse redirect');

                        // Create new redirect in the opposite direction
                        $result = $this->create_redirect($old_path, $new_url, 301);

                        if (!is_wp_error($result)) {
                            Digispot_Logger::info('Created new reverse redirect', array(
                                'from' => $old_path,
                                'to' => $new_url
                            ));
                        } else {
                            Digispot_Logger::error('Failed to create new reverse redirect', array(
                                'error' => $result->get_error_message()
                            ));
                        }
                    } else {
                        Digispot_Logger::error('Failed to delete old reverse redirect');
                    }
                    
                    return; // Exit early, we've handled the reverse case
                }
            }
        }

        // Normal case: Check if redirect already exists for old_path
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->table_name} WHERE old_url = %s",
            $old_path
        ));

        if ($existing) {
            Digispot_Logger::debug('Redirect already exists', array('url' => $old_path));
            return;
        }

        // Create the redirect
        $result = $this->create_redirect($old_path, $new_url, 301);

        if (!is_wp_error($result)) {
            Digispot_Logger::info('Auto-created redirect', array(
                'from' => $old_path,
                'to' => $new_url
            ));
        } else {
            Digispot_Logger::error('Failed to auto-create redirect', array(
                'error' => $result->get_error_message()
            ));
        }
    }

    /**
     * Build URL for a post by its slug (for old URL reconstruction)
     *
     * FIXED: Now properly reconstructs URLs for all permalink structures
     * including hierarchical pages and category/date-based post URLs
     */
    private function get_post_url_by_slug($slug, $post_type, $post_id) {
        if (!$slug) {
            return false;
        }

        // Get the post object
        $post = get_post($post_id);
        if (!$post) {
            return false;
        }

        // Get permalink structure
        $permalink_structure = get_option('permalink_structure');

        // For plain permalinks, we need the post ID, not slug
        if (empty($permalink_structure)) {
            return home_url("/?p={$post_id}");
        }

        // For pretty permalinks, we need to reconstruct with the old slug
        // Clone the post object and temporarily change its slug
        $old_post = clone $post;
        $old_post->post_name = $slug;

        // Use WordPress's permalink generation with the old slug
        // This properly handles:
        // - Hierarchical pages (/parent/child/)
        // - Category-based posts (/%category%/%postname%/)
        // - Date-based posts (/%year%/%monthnum%/%postname%/)
        // - Custom structures

        // Temporarily filter the post to use old slug
        add_filter('post_link', array($this, 'filter_permalink_with_old_slug'), 10, 2);
        add_filter('page_link', array($this, 'filter_permalink_with_old_slug'), 10, 2);
        $this->_temp_old_post = $old_post;

        $old_url = get_permalink($post);

        // Remove filters and cleanup
        remove_filter('post_link', array($this, 'filter_permalink_with_old_slug'), 10);
        remove_filter('page_link', array($this, 'filter_permalink_with_old_slug'), 10);
        unset($this->_temp_old_post);

        return $old_url;
    }

    /**
     * Filter to temporarily use old slug for permalink generation
     *
     * @param string $permalink The permalink
     * @param WP_Post $post The post object
     * @return string Modified permalink
     */
    public function filter_permalink_with_old_slug($permalink, $post) {
        if (isset($this->_temp_old_post) && $post->ID === $this->_temp_old_post->ID) {
            // Replace the current slug with the old slug in the permalink
            $current_slug = $post->post_name;
            $old_slug = $this->_temp_old_post->post_name;

            if ($current_slug !== $old_slug) {
                $permalink = str_replace('/' . $current_slug . '/', '/' . $old_slug . '/', $permalink);
                // Also handle case without trailing slash
                $permalink = str_replace('/' . $current_slug, '/' . $old_slug, $permalink);
            }
        }
        return $permalink;
    }
} 