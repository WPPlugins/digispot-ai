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

    /** Table version: 1.0.1 adds starts_at, ends_at, group_name, note (ensure_schema()). */
    const DB_VERSION = '1.0.1';
    const DB_OPTION  = 'digispot_redirects_db';

    /** Computed states for the list (status + time window). */
    const STATES = array( 'active', 'scheduled', 'expired', 'paused' );

    /** @var int|null Test clock (Unix time); null = time(). */
    public static $clock = null;

    /** Redirect suggestions (unpublished products, …): option, autoload off. */
    const SUGGESTIONS_OPTION = 'digispot_redirect_suggestions';
    const SUGGESTIONS_MAX    = 200;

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
        add_action('transition_post_status', array($this, 'release_path_for_published_post'), 10, 3);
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
            starts_at datetime NULL,
            ends_at datetime NULL,
            group_name varchar(60) NOT NULL DEFAULT '',
            note varchar(255) NOT NULL DEFAULT '',
            PRIMARY KEY (id),
            UNIQUE KEY old_url (old_url),
            KEY status (status),
            KEY match_type (match_type),
            KEY hits (hits),
            KEY group_name (group_name)
        ) {$charset_collate};";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        Digispot_Database_Helper::delta($sql);

        Digispot_Logger::info('Redirects table created/updated successfully');
    }

    /**
     * Add the 1.0.1 columns to a table created by 1.0.0 (dbDelta, additive
     * only). Runs on init until the stored version matches.
     */
    public static function ensure_schema() {
        if ( get_option( self::DB_OPTION ) === self::DB_VERSION ) {
            return;
        }
        global $wpdb;
        $manager = new self();
        $manager->create_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $manager->table_name, 'group_name' ) ) ) {
            self::pause_collapsed_home_redirects( $manager->table_name );
            update_option( self::DB_OPTION, self::DB_VERSION, true ); // Read on every request: autoloaded.
        }
    }

    /**
     * 1.0.0 turned a non-Latin slug into "/" when a post's address changed,
     * so the slug-change redirect sent the home page to that post. Pause
     * (never delete) "/" redirects that point at one of the site's posts;
     * the owner can switch one back on from the Redirects screen.
     */
    private static function pause_collapsed_home_redirects( $table ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table.
        $rows = $wpdb->get_results( "SELECT id, new_url FROM `{$table}` WHERE old_url = '/' AND status = 'active' AND match_type = 'exact'" );
        foreach ( (array) $rows as $row ) {
            $post_id = url_to_postid( (string) $row->new_url );
            if ( $post_id > 0 && (int) get_option( 'page_on_front' ) !== $post_id ) {
                $wpdb->update( $table, array( 'status' => 'inactive' ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            }
        }
    }

    /** The scheduling columns exist (matching only filters by them once they do). */
    public static function schema_ready() {
        return get_option( self::DB_OPTION ) === self::DB_VERSION;
    }

    public static function now() {
        return null === self::$clock ? time() : (int) self::$clock;
    }

    /**
     * The redirect that applies to a path right now, or null. Exact matches
     * first (indexed), then a bounded list of regex rules in id order. Only
     * active redirects inside their start/end window count; the window is
     * checked here on every request, so no scheduled task is needed.
     *
     * @param string $current_path Request path without the query string.
     * @return object|null {id, new_url, redirect_type}
     */
    public function find_match($current_path) {
        $current_path = rtrim((string) $current_path, '/');
        if (empty($current_path)) {
            $current_path = '/';
        }
        $window = '';
        $args   = array();
        if (self::schema_ready()) {
            $now    = gmdate('Y-m-d H:i:s', self::now());
            $window = ' AND (starts_at IS NULL OR starts_at <= %s) AND (ends_at IS NULL OR ends_at > %s)';
            $args   = array($now, $now);
        }

        // Active rule counts (autoloaded, cleared on any write to the table):
        // a site with no rules of a kind skips that query. Null = unknown.
        $state = self::rule_state();

        // 1. Exact match first (fast, indexed).
        $redirect = null;
        if (null === $state || !empty($state['exact'])) {
            $redirect = Digispot_Database_Helper::safe_get_row(
                "SELECT id, new_url, redirect_type, match_type FROM %i WHERE (old_url = %s OR old_url = %s) AND status = 'active' AND match_type = 'exact'" . $window . ' LIMIT 1',
                $this->table_name,
                array_merge(array($current_path, $current_path . '/'), $args)
            );
        }

        // 2. Fall back to regex redirects, evaluated in id order. Bounded to
        // avoid CPU exhaustion from a catastrophic pattern: long paths skip
        // regex entirely, and only the first N active patterns are evaluated.
        if (!$redirect && strlen($current_path) <= self::REGEX_MAX_PATH_LEN && (null === $state || !empty($state['regex']))) {
            $regex_rows = $this->regex_rules($state);
            if (null === $regex_rows) {
                $regex_rows = Digispot_Database_Helper::safe_get_results(
                    "SELECT id, old_url, new_url, redirect_type FROM %i WHERE status = 'active' AND match_type = 'regex'" . $window . ' ORDER BY id ASC LIMIT %d',
                    $this->table_name,
                    array_merge($args, array(self::REGEX_MAX_RULES))
                );
            }
            foreach ((array) $regex_rows as $row) {
                $matched = $this->regex_match($row->old_url, $current_path, $row->new_url);
                if ($matched !== false) {
                    $redirect = $row;
                    $redirect->new_url = $matched; // may include $1 backreferences
                    break;
                }
            }
        }
        return ($redirect && !is_wp_error($redirect)) ? $redirect : null;
    }

    /** Mirror of the active rule counts (Digispot_Database_Helper::MIRRORS). */
    const STATE_OPTION = 'digispot_redirects_state';

    /** Regex rules cached per rule-state generation; above this, query each time. */
    const REGEX_CACHE_MAX = 500;

    /**
     * Active rule counts by match type, plus a generation id that changes
     * whenever the table is written. Null when the table cannot be read.
     *
     * @return array{exact:int, regex:int, gen:string}|null
     */
    public static function rule_state() {
        $table = (new self())->table_name;
        $state = Digispot_Database_Helper::mirrored(self::STATE_OPTION, HOUR_IN_SECONDS, static function () use ($table) {
            global $wpdb;
            $rows = Digispot_Database_Helper::safe_get_results(
                "SELECT match_type, COUNT(*) AS n FROM %i WHERE status = 'active' GROUP BY match_type",
                $table
            );
            if (is_wp_error($rows) || '' !== (string) $wpdb->last_error) {
                return null; // Missing table or a failed read: never cache "no rules".
            }
            $state = array('exact' => 0, 'regex' => 0, 'gen' => uniqid('', true));
            foreach ((array) $rows as $row) {
                if (isset($state[$row->match_type]) && 'gen' !== $row->match_type) {
                    $state[$row->match_type] = (int) $row->n;
                }
            }
            return $state;
        });
        return is_array($state) ? $state : null;
    }

    /**
     * Active regex rules inside their time window, first REGEX_MAX_RULES in
     * id order, read once per rule-state generation (object cache). Null =
     * not cacheable here; the caller queries directly.
     *
     * @param array|null $state rule_state().
     * @return object[]|null
     */
    private function regex_rules($state) {
        if (null === $state || (int) $state['regex'] > self::REGEX_CACHE_MAX) {
            return null;
        }
        $key  = 'regex_' . $state['gen'];
        $rows = wp_cache_get($key, 'digispot_redirects');
        if (!is_array($rows)) {
            $windowed = self::schema_ready();
            $rows     = Digispot_Database_Helper::safe_get_results(
                'SELECT id, old_url, new_url, redirect_type' . ($windowed ? ', starts_at, ends_at' : '') . " FROM %i WHERE status = 'active' AND match_type = 'regex' ORDER BY id ASC LIMIT %d",
                $this->table_name,
                array(self::REGEX_CACHE_MAX)
            );
            if (is_wp_error($rows)) {
                return null;
            }
            $rows = (array) $rows;
            wp_cache_set($key, $rows, 'digispot_redirects', HOUR_IN_SECONDS);
        }
        $now = gmdate('Y-m-d H:i:s', self::now());
        $out = array();
        foreach ($rows as $row) {
            if (!empty($row->starts_at) && $row->starts_at > $now) {
                continue;
            }
            if (!empty($row->ends_at) && $row->ends_at <= $now) {
                continue;
            }
            $out[] = (object) array('id' => $row->id, 'old_url' => $row->old_url, 'new_url' => $row->new_url, 'redirect_type' => $row->redirect_type);
            if (count($out) >= self::REGEX_MAX_RULES) {
                break;
            }
        }
        return $out;
    }

    /**
     * Execute redirect if URL matches
     */
    public function execute_redirect() {
        // Request path, decoded so non-English addresses match how they are
        // stored (sanitize_text_field() alone strips the %XX octets).
        $raw = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned by clean_path().
        $redirect = $this->find_match(self::clean_path((string) wp_parse_url((string) $raw, PHP_URL_PATH)));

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

        // Build the target from the captures ($0, $1…). preg_replace() on the
        // path kept the unmatched rest of the path around an unanchored match
        // ("/a/https://x.com/b"), so the target is filled in directly.
        $captures = array();
        @preg_match($delimited, $path, $captures);
        $resolved = preg_replace_callback(
            '/\$(\d{1,2})|\$\{(\d{1,2})\}/',
            static function ($m) use ($captures) {
                $n = isset($m[2]) && '' !== $m[2] ? (int) $m[2] : (int) $m[1];
                return isset($captures[$n]) ? $captures[$n] : '';
            },
            (string) $target
        );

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
        // A hit changes no rule: the request-path rule state stays valid.
        Digispot_Database_Helper::quietly(function () use ($redirect_id) {
            Digispot_Database_Helper::safe_query(
                "UPDATE %i SET hits = hits + 1, last_hit = %s WHERE id = %d",
                $this->table_name,
                array(current_time('mysql'), $redirect_id)
            );
        });
    }

    /**
     * Get all redirects with formatted data for frontend
     */
    public function get_redirects($limit = 50, $offset = 0, array $filters = array()) {
        $where = array('1=1');
        $args  = array();
        if (self::schema_ready()) {
            if (isset($filters['group']) && '' !== (string) $filters['group']) {
                $where[] = 'group_name = %s';
                $args[]  = self::clean_group($filters['group']);
            }
            $now = gmdate('Y-m-d H:i:s', self::now());
            switch ($filters['state'] ?? '') {
                case 'paused':
                    $where[] = "status <> 'active'";
                    break;
                case 'scheduled':
                    $where[] = "status = 'active' AND starts_at IS NOT NULL AND starts_at > %s";
                    $args[]  = $now;
                    break;
                case 'expired':
                    $where[] = "status = 'active' AND ends_at IS NOT NULL AND ends_at <= %s";
                    $args[]  = $now;
                    break;
                case 'active':
                    $where[] = "status = 'active' AND (starts_at IS NULL OR starts_at <= %s) AND (ends_at IS NULL OR ends_at > %s)";
                    $args[]  = $now;
                    $args[]  = $now;
                    break;
            }
        }
        // Screen filters: raw status, HTTP code, and a search over source and target.
        if (in_array($filters['status'] ?? '', array('active', 'inactive'), true)) {
            $where[] = 'active' === $filters['status'] ? "status = 'active'" : "status <> 'active'";
        }
        if (!empty($filters['type']) && in_array((int) $filters['type'], array_merge(self::LOCATION_CODES, self::NO_LOCATION_CODES), true)) {
            $where[] = 'redirect_type = %d';
            $args[]  = (int) $filters['type'];
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ('' !== $search) {
            global $wpdb;
            $like    = '%' . $wpdb->esc_like(substr($search, 0, 200)) . '%';
            $where[] = '(old_url LIKE %s OR new_url LIKE %s)';
            $args[]  = $like;
            $args[]  = $like;
        }
        $clause = implode(' AND ', $where);

        $results = Digispot_Database_Helper::safe_get_results(
            "SELECT * FROM %i WHERE {$clause} ORDER BY created_at DESC LIMIT %d OFFSET %d",
            $this->table_name,
            array_merge($args, array($limit, $offset))
        );

        $total = $args
            ? Digispot_Database_Helper::safe_get_var("SELECT COUNT(*) FROM %i WHERE {$clause}", $this->table_name, $args)
            : Digispot_Database_Helper::safe_get_var("SELECT COUNT(*) FROM %i WHERE {$clause}", $this->table_name);

        // Format data for frontend
        $formatted_redirects = array();
        foreach ((array) $results as $redirect) {
            $formatted_redirects[] = $this->format_redirect_for_frontend($redirect);
        }

        // Whole-table figures for the summary cards (not the filtered page).
        $summary = Digispot_Database_Helper::safe_get_row(
            "SELECT COUNT(*) AS total, SUM(status = 'active') AS active, COALESCE(SUM(hits), 0) AS hits FROM %i",
            $this->table_name,
            array(),
            ARRAY_A
        );

        return array(
            'redirects' => $formatted_redirects,
            'total' => intval($total),
            'groups' => $this->groups(),
            'summary' => array(
                'total'  => (int) ($summary['total'] ?? 0),
                'active' => (int) ($summary['active'] ?? 0),
                'hits'   => (int) ($summary['hits'] ?? 0),
            ),
        );
    }

    /** Groups in use with their redirect counts (1.0.1). */
    public function groups() {
        if (!self::schema_ready()) {
            return array();
        }
        $rows = Digispot_Database_Helper::safe_get_results(
            "SELECT group_name, COUNT(*) AS n FROM %i WHERE group_name <> '' GROUP BY group_name ORDER BY group_name ASC",
            $this->table_name
        );
        $out = array();
        foreach ((array) $rows as $row) {
            $out[] = array('name' => (string) $row->group_name, 'count' => (int) $row->n);
        }
        return $out;
    }

    public static function clean_group($group) {
        return function_exists('mb_substr') ? mb_substr(sanitize_text_field((string) $group), 0, 60) : substr(sanitize_text_field((string) $group), 0, 60);
    }

    /** One row as an object, or null. */
    public function get_row($id) {
        $row = Digispot_Database_Helper::safe_get_row("SELECT * FROM %i WHERE id = %d", $this->table_name, array((int) $id));
        return ($row && !is_wp_error($row)) ? $row : null;
    }

    /** Row id for an exact source path, 0 if none. */
    public function id_for_source($old_url, $match_type = 'exact') {
        $source = 'regex' === $match_type ? sanitize_text_field((string) $old_url) : $this->sanitize_url_path((string) $old_url);
        return (int) Digispot_Database_Helper::safe_get_var("SELECT id FROM %i WHERE old_url = %s", $this->table_name, array($source));
    }

    /** Whether source → target would loop (exposed for imports). */
    public function loops($old_url, $new_url, $exclude_id = null) {
        return $this->would_create_loop($old_url, $new_url, $exclude_id);
    }

    /** The path form a source takes when stored (exposed for imports). */
    public function normalise_source($old_url, $match_type = 'exact') {
        return 'regex' === $match_type ? sanitize_text_field((string) $old_url) : $this->sanitize_url_path((string) $old_url);
    }

    /**
     * active | scheduled | expired | paused, from status and the window.
     *
     * @param object $row Table row.
     */
    public static function state($row) {
        if ('active' !== ($row->status ?? 'active')) {
            return 'paused';
        }
        $now = self::now();
        if (!empty($row->starts_at) && strtotime($row->starts_at . ' UTC') > $now) {
            return 'scheduled';
        }
        if (!empty($row->ends_at) && strtotime($row->ends_at . ' UTC') <= $now) {
            return 'expired';
        }
        return 'active';
    }

    /**
     * A date from a form or CSV as UTC 'Y-m-d H:i:s'. Values without a
     * time zone are read in the site's time zone. '' → null.
     *
     * @return string|null|WP_Error
     */
    public static function parse_date($value) {
        $value = trim((string) $value);
        if ('' === $value) {
            return null;
        }
        try {
            $has_zone = (bool) preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $value);
            $date     = new DateTimeImmutable($value, $has_zone ? new DateTimeZone('UTC') : wp_timezone());
        } catch (\Throwable $e) {
            return new WP_Error('invalid_date', __( 'The date could not be read. Use a format like 2026-12-01 09:00.', 'digispot-ai' ), array('status' => 400));
        }
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * Validate start/end: end after start; an end already in the past is
     * refused when creating.
     *
     * @return array{starts_at:?string,ends_at:?string}|WP_Error
     */
    public static function validate_window($starts, $ends, $creating = false) {
        $s = self::parse_date($starts);
        $e = self::parse_date($ends);
        foreach (array($s, $e) as $d) {
            if (is_wp_error($d)) {
                return $d;
            }
        }
        if ($s && $e && strtotime($e . ' UTC') <= strtotime($s . ' UTC')) {
            return new WP_Error('invalid_window', __( 'The end date must be after the start date.', 'digispot-ai' ), array('status' => 400));
        }
        if ($creating && $e && strtotime($e . ' UTC') <= self::now()) {
            return new WP_Error('invalid_window', __( 'The end date is already in the past.', 'digispot-ai' ), array('status' => 400));
        }
        return array('starts_at' => $s, 'ends_at' => $e);
    }

    /**
     * Save the 1.0.1 fields present in $extras (starts_at, ends_at, group, note).
     *
     * @return true|WP_Error
     */
    public function set_extras($id, array $extras, $creating = false) {
        if (!self::schema_ready()) {
            return true;
        }
        global $wpdb;
        $data = array();
        if (array_key_exists('starts_at', $extras) || array_key_exists('ends_at', $extras)) {
            $current = $this->get_row($id);
            $window  = self::validate_window(
                array_key_exists('starts_at', $extras) ? $extras['starts_at'] : ($current->starts_at ?? '') . ($current && $current->starts_at ? 'Z' : ''),
                array_key_exists('ends_at', $extras) ? $extras['ends_at'] : ($current->ends_at ?? '') . ($current && $current->ends_at ? 'Z' : ''),
                $creating
            );
            if (is_wp_error($window)) {
                return $window;
            }
            $data = $window;
        }
        if (array_key_exists('group', $extras)) {
            $data['group_name'] = self::clean_group($extras['group']);
        }
        if (array_key_exists('note', $extras)) {
            $data['note'] = function_exists('mb_substr') ? mb_substr(sanitize_text_field((string) $extras['note']), 0, 255) : substr(sanitize_text_field((string) $extras['note']), 0, 255);
        }
        if (!$data) {
            return true;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        if (false === $wpdb->update($this->table_name, $data, array('id' => (int) $id))) {
            return new WP_Error('database_error', __( 'Failed to update redirect', 'digispot-ai' ), array('status' => 500));
        }
        $this->schedule_cache_purges($id);
        return true;
    }

    /**
     * Best effort: purge the source URL from page caches when the window
     * opens and closes (a cached page cannot start redirecting by itself).
     * Matching never depends on this.
     */
    private function schedule_cache_purges($id) {
        $row = $this->get_row($id);
        if (!$row || 'regex' === $row->match_type) {
            return;
        }
        foreach (array($row->starts_at, $row->ends_at) as $when) {
            $ts = $when ? strtotime($when . ' UTC') : 0;
            if ($ts > time()) {
                wp_schedule_single_event($ts + 5, 'digispot_redirect_window_purge', array(home_url($row->old_url)));
            }
        }
    }

    /** Cron target for schedule_cache_purges(). */
    public static function purge_window_url($url) {
        if (class_exists('Digispot_Cache_Purger')) {
            Digispot_Cache_Purger::purge_url((string) $url);
        }
    }

    /**
     * Bulk action on selected redirects: enable | pause | delete | group.
     *
     * @param int[]  $ids
     * @param string $action
     * @param string $group  For 'group'.
     * @return array{updated:int}|WP_Error
     */
    public function bulk(array $ids, $action, $group = '') {
        global $wpdb;
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return new WP_Error('no_ids', __( 'Select at least one redirect.', 'digispot-ai' ), array('status' => 400));
        }
        $in = implode(',', array_fill(0, count($ids), '%d'));
        if ('enable' === $action) {
            // One by one, so two paused halves of a loop can't both come on.
            $updated = 0;
            $looped  = 0;
            foreach ($ids as $id) {
                if ($this->activation_loops($id)) {
                    $looped++;
                    continue;
                }
                $n = $wpdb->update($this->table_name, array('status' => 'active'), array('id' => $id), array('%s'), array('%d')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
                $updated += (int) $n;
            }
            return array('updated' => $updated, 'skipped_loops' => $looped);
        }
        switch ($action) {
            case 'pause':
                $sql  = "UPDATE %i SET status = %s WHERE id IN ($in)";
                $args = array_merge(array('enable' === $action ? 'active' : 'inactive'), $ids);
                break;
            case 'group':
                if (!self::schema_ready()) {
                    return new WP_Error('not_ready', __( 'Groups are not available yet. Reload the page and try again.', 'digispot-ai' ), array('status' => 409));
                }
                $sql  = "UPDATE %i SET group_name = %s WHERE id IN ($in)";
                $args = array_merge(array(self::clean_group($group)), $ids);
                break;
            case 'delete':
                $sql  = "DELETE FROM %i WHERE id IN ($in)";
                $args = $ids;
                break;
            default:
                return new WP_Error('bad_action', __( 'Unknown bulk action.', 'digispot-ai' ), array('status' => 400));
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
        $n = $wpdb->query($wpdb->prepare(str_replace('%i', '`' . esc_sql($this->table_name) . '`', $sql), ...$args));
        return false === $n ? new WP_Error('database_error', __( 'The change could not be saved.', 'digispot-ai' ), array('status' => 500)) : array('updated' => (int) $n);
    }

    /** Public wrapper for the REST layer and imports. */
    public function format_row($redirect) {
        return $this->format_redirect_for_frontend($redirect);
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
            // Stored in site time (current_time('mysql')): send real UTC ISO dates.
            'lastHit' => $redirect->last_hit ? get_gmt_from_date($redirect->last_hit, 'Y-m-d\TH:i:s\Z') : null,
            'createdAt' => $redirect->created_at ? get_gmt_from_date($redirect->created_at, 'Y-m-d\TH:i:s\Z') : null,
            'scheme' => isset($parsed_source['scheme']) ? strtoupper($parsed_source['scheme']) : 'HTTPS',
            'host' => isset($parsed_source['host']) ? $parsed_source['host'] : wp_parse_url(home_url(), PHP_URL_HOST),
            'path' => $redirect->old_url,
            'statusMessage' => $this->get_status_message($redirect->redirect_type),
            // 1.0.1: schedule, group and note; state = active | scheduled | expired | paused.
            'startsAt' => !empty($redirect->starts_at) ? $redirect->starts_at . 'Z' : null,
            'endsAt' => !empty($redirect->ends_at) ? $redirect->ends_at . 'Z' : null,
            'group' => (string) ($redirect->group_name ?? ''),
            'note' => (string) ($redirect->note ?? ''),
            'state' => self::state($redirect),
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
            return new WP_Error('invalid_redirect_type', __( 'Invalid redirect type provided', 'digispot-ai' ), array('status' => 400));
        }

        // Validate a usable source.
        if (empty($old_url)) {
            return new WP_Error('missing_urls', __( 'A source URL or pattern is required', 'digispot-ai' ), array('status' => 400));
        }
        // A target is required for Location redirects; not for 410/451.
        if (!$no_location && empty($new_url)) {
            return new WP_Error('missing_urls', __( 'A target URL is required for this redirect type', 'digispot-ai' ), array('status' => 400));
        }

        // Validate a regex source compiles before storing it.
        if ($is_regex && false === @preg_match('#' . str_replace('#', '\\#', $old_url) . '#i', '')) {
            return new WP_Error('invalid_regex', __( 'The redirect pattern is not a valid regular expression', 'digispot-ai' ), array('status' => 400));
        }

        // Loop prevention + chain consolidation only apply to exact Location
        // redirects (regex/410/451 have no single resolvable target to chain).
        if (!$is_regex && !$no_location) {
            if ($this->would_create_loop($old_url, $new_url)) {
                return new WP_Error('redirect_loop', __( 'This redirect would create a loop', 'digispot-ai' ), array('status' => 400));
            }
            // Refuse a duplicate before re-pointing other rows, so a failed
            // create never leaves the chain fix half done.
            if ($this->id_for_source($old_url)) {
                return new WP_Error('duplicate_redirect', __( 'A redirect for this URL already exists', 'digispot-ai' ), array('status' => 409));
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
                return new WP_Error('duplicate_redirect', __( 'A redirect for this URL already exists', 'digispot-ai' ), array('status' => 409));
            }
            
            return new WP_Error('database_error', __( 'Failed to create redirect', 'digispot-ai' ), array('status' => 500));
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
     * Insert a redirect on behalf of an importer.
     *
     * Validates like create_redirect(), but never rewrites other rows (no
     * chain consolidation: an import must not change existing customer
     * redirects), keeps the source plugin's hit count, and reports a
     * duplicate source instead of erroring.
     *
     * @param string $old_url    Source path (exact) or pattern (regex).
     * @param string $new_url    Target; ignored for 410/451.
     * @param int    $type       HTTP status.
     * @param string $match_type exact | regex.
     * @param int    $hits       Hit count carried over from the source.
     * @return string 'inserted' | 'exists' | 'invalid'
     */
    public function import_redirect($old_url, $new_url, $type, $match_type, $hits = 0) {
        global $wpdb;

        $type        = intval($type);
        $is_regex    = ('regex' === $match_type);
        $no_location = in_array($type, self::NO_LOCATION_CODES, true);

        if (!in_array($type, array_merge(self::LOCATION_CODES, self::NO_LOCATION_CODES), true)) {
            return 'invalid';
        }

        if ($is_regex) {
            // Patterns are stored as authored (sanitize_text_field would strip
            // percent-encoded spans); only control characters are removed.
            $old_url = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', (string) $old_url));
            if ('' === $old_url || false === @preg_match('#' . str_replace('#', '\\#', $old_url) . '#i', '')) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- compile check only.
                return 'invalid';
            }
        } else {
            $old_url = $this->sanitize_url_path((string) $old_url);
        }

        $new_url = trim((string) $new_url);
        if ($no_location) {
            $new_url = '';
        } else {
            if ('' !== $new_url && !preg_match('#^(https?:)?//#i', $new_url) && '/' !== $new_url[0]) {
                $new_url = '/' . $new_url; // relative target stored without its leading slash
            }
            $new_url = esc_url_raw($new_url);
            if ('' === $new_url) {
                return 'invalid';
            }
        }

        if ('' === $old_url || strlen($old_url) > 500 || strlen($new_url) > 500) {
            return 'invalid';
        }

        $exists = Digispot_Database_Helper::safe_get_var(
            "SELECT id FROM %i WHERE old_url = %s",
            $this->table_name,
            array($old_url)
        );
        if ($exists) {
            return 'exists';
        }

        $result = $wpdb->insert(
            $this->table_name,
            array(
                'old_url'       => $old_url,
                'new_url'       => $new_url,
                'redirect_type' => $type,
                'match_type'    => $is_regex ? 'regex' : 'exact',
                'status'        => 'active',
                'hits'          => max(0, intval($hits)),
                'created_at'    => current_time('mysql'),
            ),
            array('%s', '%s', '%d', '%s', '%s', '%d', '%s')
        );

        if (false === $result) {
            return ($wpdb->last_error && false !== strpos($wpdb->last_error, 'Duplicate entry')) ? 'exists' : 'invalid';
        }
        return 'inserted';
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
            return new WP_Error('redirect_not_found', __( 'Redirect not found', 'digispot-ai' ), array('status' => 404));
        }

        $new_status = ($current_status === 'active') ? 'inactive' : 'active';
        if ('active' === $new_status && $this->activation_loops((int) $id)) {
            return new WP_Error('redirect_loop', __( 'Turning this redirect on would create a loop with another active redirect.', 'digispot-ai' ), array('status' => 400));
        }

        $result = $wpdb->update(
            $this->table_name,
            array('status' => $new_status),
            array('id' => intval($id)),
            array('%s'),
            array('%d')
        );

        if ($result === false) {
            return new WP_Error('database_error', __( 'Failed to toggle redirect status', 'digispot-ai' ), array('status' => 500));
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
            return new WP_Error('invalid_redirect_type', __( 'Invalid redirect type provided', 'digispot-ai' ), array('status' => 400));
        }
        if (empty($old_url)) {
            return new WP_Error('missing_urls', __( 'A source URL or pattern is required', 'digispot-ai' ), array('status' => 400));
        }
        if (!$no_location && empty($new_url)) {
            return new WP_Error('missing_urls', __( 'A target URL is required for this redirect type', 'digispot-ai' ), array('status' => 400));
        }
        if ($is_regex && false === @preg_match('#' . str_replace('#', '\\#', $old_url) . '#i', '')) {
            return new WP_Error('invalid_regex', __( 'The redirect pattern is not a valid regular expression', 'digispot-ai' ), array('status' => 400));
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
                return new WP_Error('redirect_loop', __( 'This redirect would create a loop', 'digispot-ai' ), array('status' => 400));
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
            return new WP_Error('database_error', __( 'Failed to update redirect', 'digispot-ai' ), array('status' => 500));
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
     * A request or stored path in one form: percent-decoded UTF-8, then
     * sanitized. Matching, storage and the 404 log all use it, so
     * "/caf%C3%A9-menu" and "/café-menu" are the same path and a non-English
     * address never collapses to "/".
     */
    public static function clean_path($path) {
        $decoded = rawurldecode((string) $path);
        // Broken encodings (not valid UTF-8 once decoded) stay encoded, so
        // sanitize_text_field() drops them instead of storing "\u{FFFD}".
        if ('' === wp_check_invalid_utf8($decoded)) {
            $decoded = (string) $path;
        }
        return sanitize_text_field($decoded);
    }

    /**
     * Sanitize URL path for old_url
     */
    private function sanitize_url_path($url) {
        // Remove protocol and domain if present
        $url = preg_replace('#^https?://[^/]+#', '', (string) $url);
        $had_path = '' !== trim((string) $url, "/ \t\n\r");
        $url = self::clean_path($url);
        
        // Ensure it starts with /
        if (!empty($url) && $url[0] !== '/') {
            $url = '/' . $url;
        }
        
        // Remove trailing slash except for root
        $url = rtrim($url, '/');
        if (empty($url)) {
            $url = '/';
        }
        
        // Something that wasn't the home page must never turn into "/".
        if ('/' === $url && $had_path) {
            return '';
        }
        return $url;
    }

    /** Would switching this (exact, Location-sending) redirect on close a loop? */
    private function activation_loops($id) {
        $row = Digispot_Database_Helper::safe_get_row(
            "SELECT old_url, new_url, redirect_type, match_type FROM %i WHERE id = %d",
            $this->table_name,
            array((int) $id)
        );
        if (!$row || 'regex' === ($row->match_type ?? 'exact') || in_array((int) $row->redirect_type, self::NO_LOCATION_CODES, true)) {
            return false;
        }
        return $this->would_create_loop($row->old_url, $row->new_url, (int) $id);
    }

    /**
     * Enhanced loop prevention - checks for direct and indirect loops
     */
    private function would_create_loop($old_url, $new_url, $exclude_id = null) {
        global $wpdb;

        // A target on another host (a domain move) can't loop back here.
        $target_host = wp_parse_url((string) $new_url, PHP_URL_HOST);
        if ($target_host && strtolower((string) $target_host) !== strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST))) {
            return false;
        }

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
     * Redirects that point at $old_url, which creating $old_url → $new_url
     * re-points to $new_url (chain consolidation). Read-only, so a dry run or
     * an approval preview can show them before anything changes.
     *
     * @return array[] id, source, target (current), new_target.
     */
    public function chain_redirects_to_repoint($old_url, $new_url) {
        $old_url = $this->sanitize_url_path($old_url);
        $rows    = array();
        foreach ($this->redirects_pointing_at($old_url) as $redirect) {
            $rows[] = array(
                'id'         => (int) $redirect->id,
                'source'     => (string) $redirect->old_url,
                'target'     => (string) $redirect->new_url,
                'new_target' => (string) esc_url_raw($new_url),
            );
        }
        return $rows;
    }

    /**
     * Rows whose target resolves to exactly $old_url (path match, so /blog
     * never matches /blog-post).
     */
    private function redirects_pointing_at($old_url) {
        $rows = Digispot_Database_Helper::safe_get_results(
            "SELECT id, old_url, new_url FROM %i WHERE (new_url = %s OR new_url = %s)",
            $this->table_name,
            array($old_url, $old_url . '/')
        );
        $out = array();
        foreach ((array) $rows as $redirect) {
            $path = wp_parse_url($redirect->new_url, PHP_URL_PATH);
            if (!$path) {
                $path = $redirect->new_url;
            }
            if ($this->sanitize_url_path($path) === $old_url) {
                $out[] = $redirect;
            }
        }
        return $out;
    }

    /**
     * Consolidate redirect chains when creating new redirects
     * When creating A→C, if there are existing redirects B→A, update them to B→C
     */
    private function consolidate_redirect_chains($old_url, $new_url) {
        global $wpdb;

        $redirects_to_update = $this->redirects_pointing_at($old_url);

        $updated_count = 0;
        foreach ($redirects_to_update as $redirect) {
            $before_row = Digispot_Database_Helper::safe_get_row('SELECT * FROM %i WHERE id = %d', $this->table_name, array((int) $redirect->id), ARRAY_A);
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
                // In the change history like any edit, so undoing the run (or an
                // import) puts the old target back.
                if (class_exists('Digispot_Fix_Log_Recorder') && is_array($before_row)) {
                    $after_row = Digispot_Database_Helper::safe_get_row('SELECT * FROM %i WHERE id = %d', $this->table_name, array((int) $redirect->id), ARRAY_A);
                    Digispot_Fix_Log_Recorder::record('redirect', (int) $redirect->id, '@redirect', 'update', $before_row, $after_row);
                }
                Digispot_Logger::debug('Consolidated redirect chain', array(
                    'redirect_id' => $redirect->id,
                    'old_chain' => $redirect->old_url . '→' . $redirect->new_url,
                    'new_chain' => $redirect->old_url . '→' . $new_url
                ));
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
    /**
     * A published post owns its address: pause (never delete) an active exact
     * redirect whose source is that address, or it would send the new page away
     * forever (e.g. /pricing renamed to /plans, then a new /pricing published).
     * The owner can switch the rule back on from the Redirects screen.
     * Only on first publish: an update of a live post (publish → publish) keeps
     * rules the owner set on purpose; an address change there is handled by
     * maybe_create_redirect_on_slug_change().
     */
    public function release_path_for_published_post($new_status, $old_status, $post) {
        if ('publish' !== $new_status || 'publish' === $old_status || !$post instanceof WP_Post || !is_post_type_viewable($post->post_type)) {
            return;
        }
        if (wp_is_post_revision($post) || wp_is_post_autosave($post)) {
            return;
        }
        $this->pause_rules_for_post_path($post);
    }

    /** Pause active exact rules whose source is this post's current address. */
    private function pause_rules_for_post_path(WP_Post $post) {
        $permalink = get_permalink($post);
        $path      = $permalink ? wp_parse_url($permalink, PHP_URL_PATH) : '';
        $path      = $path ? rtrim($this->sanitize_url_path($path), '/') : '';
        if ('' === $path || '/' === $path) {
            return;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table; the write clears the request-path mirror.
        $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table_name} SET status = 'inactive' WHERE (old_url = %s OR old_url = %s) AND status = 'active' AND match_type = 'exact'",
            $path,
            $path . '/'
        ));
        if ($wpdb->rows_affected > 0) {
            Digispot_Logger::info('Paused redirect: a published post now uses its source address', array('path' => $path, 'post_id' => $post->ID));
        }
    }

    public function maybe_create_redirect_on_slug_change($post_id, $post_after, $post_before) {
        /**
         * Post types whose slug changes get an automatic 301 from the old URL.
         *
         * @param string[] $post_types Default post, page and product.
         */
        $post_types = (array) apply_filters('digispot_slug_redirect_post_types', array('post', 'page', 'product'));
        if (!in_array($post_after->post_type, $post_types, true)) {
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

        // The live post moved to a new address: it owns that address now.
        if (is_post_type_viewable($post_after->post_type)) {
            $this->pause_rules_for_post_path($post_after);
        }

        if (empty($old_path) || '/' === $old_path) {
            return;
        }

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
        add_filter('post_type_link', array($this, 'filter_permalink_with_old_slug'), 999, 2);
        $this->_temp_old_post = $old_post;

        $old_url = get_permalink($post);

        // Remove filters and cleanup
        remove_filter('post_link', array($this, 'filter_permalink_with_old_slug'), 10);
        remove_filter('page_link', array($this, 'filter_permalink_with_old_slug'), 10);
        remove_filter('post_type_link', array($this, 'filter_permalink_with_old_slug'), 999);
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
        $post = get_post($post); // page_link passes an ID.
        if ($post && isset($this->_temp_old_post) && $post->ID === $this->_temp_old_post->ID) {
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

    /* ------------------------------------------------ redirect suggestions */

    /**
     * Record a redirect for a URL that just stopped working (e.g. a product
     * moved to the trash), or create it straight away when $create is true.
     * One open record per post; a newer one replaces it.
     *
     * @param array $s      {post_id, title, source (path), target (URL), reason}.
     * @param bool  $create Create the 301 now instead of suggesting it.
     * @return array The stored record.
     */
    public static function suggest(array $s, $create = false) {
        $manager = new self();
        $record  = array(
            'id'          => substr(md5((int) $s['post_id'] . '|' . $s['source'] . '|' . microtime()), 0, 12),
            'post_id'     => (int) $s['post_id'],
            'title'       => sanitize_text_field((string) $s['title']),
            'source'      => $manager->sanitize_url_path((string) $s['source']),
            'target'      => esc_url_raw((string) $s['target']),
            'reason'      => sanitize_text_field((string) $s['reason']),
            'status'      => 'pending',
            'redirect_id' => 0,
            'created'     => gmdate('c'),
        );
        if ('' === $record['source'] || '' === $record['target']) {
            return array();
        }

        // Someone already redirects this URL: nothing to suggest.
        global $wpdb;
        $existing = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE old_url = %s', $manager->table_name, $record['source']));
        if ($existing) {
            return array();
        }

        if ($create) {
            $created = $manager->create_redirect($record['source'], $record['target'], 301);
            if (is_wp_error($created)) {
                return array();
            }
            $record['status']      = 'auto';
            $record['redirect_id'] = (int) $created['id'];
        }

        $list = array_values(array_filter(self::all_suggestions(), static function ($row) use ($record) {
            return !('pending' === $row['status'] && $row['post_id'] === $record['post_id']);
        }));
        array_unshift($list, $record);
        self::store_suggestions($list);
        return $record;
    }

    /** Every stored record (pending, accepted, auto), newest first. */
    public static function all_suggestions() {
        $list = get_option(self::SUGGESTIONS_OPTION, array());
        return is_array($list) ? array_values(array_filter($list, 'is_array')) : array();
    }

    /** Open suggestions, newest first. */
    public static function pending_suggestions() {
        return array_values(array_filter(self::all_suggestions(), static function ($row) {
            return 'pending' === $row['status'];
        }));
    }

    private static function store_suggestions(array $list) {
        if (count($list) > self::SUGGESTIONS_MAX) {
            // Drop the oldest settled records first, then the oldest pending ones.
            $pending = array_values(array_filter($list, static function ($r) { return 'pending' === $r['status']; }));
            $settled = array_values(array_filter($list, static function ($r) { return 'pending' !== $r['status']; }));
            $settled = array_slice($settled, 0, max(0, self::SUGGESTIONS_MAX - count($pending)));
            $list    = array_slice(array_merge($pending, $settled), 0, self::SUGGESTIONS_MAX);
        }
        update_option(self::SUGGESTIONS_OPTION, $list, false);
    }

    /**
     * Accept a suggestion: create its 301 (optionally to another target).
     *
     * @return array|WP_Error The created redirect.
     */
    public static function accept_suggestion($id, $target = '') {
        $list = self::all_suggestions();
        foreach ($list as $i => $row) {
            if ($row['id'] !== $id || 'pending' !== $row['status']) {
                continue;
            }
            $manager = new self();
            $created = $manager->create_redirect($row['source'], '' !== $target ? $target : $row['target'], 301);
            if (is_wp_error($created)) {
                return $created;
            }
            $list[$i]['status']      = 'accepted';
            $list[$i]['redirect_id'] = (int) $created['id'];
            self::store_suggestions($list);
            return $created;
        }
        return new WP_Error('digispot_suggestion_not_found', __('That suggestion no longer exists.', 'digispot-ai'), array('status' => 404));
    }

    public static function dismiss_suggestion($id) {
        $list = self::all_suggestions();
        $kept = array_values(array_filter($list, static function ($row) use ($id) {
            return $row['id'] !== $id;
        }));
        if (count($kept) === count($list)) {
            return false;
        }
        self::store_suggestions($kept);
        return true;
    }

    /**
     * The post is live again: drop its open suggestion and delete the
     * redirects created from its records (they would now hide the live page)
     * while they still point where we set them.
     */
    public static function forget_suggestions_for($post_id) {
        $list = self::all_suggestions();
        $kept = array();
        $manager = new self();
        global $wpdb;
        foreach ($list as $row) {
            if ((int) $row['post_id'] !== (int) $post_id) {
                $kept[] = $row;
                continue;
            }
            if (!empty($row['redirect_id'])) {
                $wpdb->delete($manager->table_name, array('id' => (int) $row['redirect_id'], 'old_url' => $row['source']), array('%d', '%s'));
            }
        }
        if (count($kept) !== count($list)) {
            self::store_suggestions($kept);
        }
    }
} 