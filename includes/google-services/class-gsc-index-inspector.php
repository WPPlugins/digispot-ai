<?php
/**
 * Index status per page via the Search Console URL Inspection API (P3-04).
 *
 * `POST https://searchconsole.googleapis.com/v1/urlInspection/index:inspect`
 * with the existing GSC token (webmasters.readonly is enough). Google allows
 * 2 000 inspections per day per property and 600 per minute; a background cron
 * spends at most `digispot_inspect_daily_budget` (default 300) of those, oldest
 * inspection first, so manual "Inspect now" clicks always have headroom.
 *
 * Table {prefix}digispot_index_status — one row per post, created lazily on
 * first use and on activation of the cron. Purged when Search Console is
 * disconnected and dropped on uninstall.
 *
 * @package Digispot_AI
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_GSC_Index_Inspector {

    const TABLE_SUFFIX   = 'digispot_index_status';
    const CRON_HOOK      = 'digispot_index_inspect';
    const OPT_BUDGET     = 'digispot_inspect_daily_budget';
    const OPT_USAGE      = 'digispot_inspect_usage';      // { date: Y-m-d, count: int, paused_until: ?int }
    const DEFAULT_BUDGET = 300;
    const BATCH_PER_RUN  = 25;                             // per cron tick (twice daily → 50/day unless budget lower)
    const ENDPOINT       = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

    /** Verdict buckets the UI groups by. */
    const BUCKET_INDEXED     = 'indexed';
    const BUCKET_NOT_INDEXED = 'not_indexed';
    const BUCKET_EXCLUDED    = 'excluded';
    const BUCKET_UNKNOWN     = 'unknown';

    private static $ensured = false;

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE_SUFFIX;
    }

    public static function create_table() {
        global $wpdb;
        $table           = self::table();
        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE $table (
            post_id bigint(20) unsigned NOT NULL,
            url varchar(500) NOT NULL,
            bucket varchar(16) NOT NULL DEFAULT 'unknown',
            verdict varchar(32) NOT NULL DEFAULT '',
            coverage_state varchar(191) NOT NULL DEFAULT '',
            indexing_state varchar(64) NOT NULL DEFAULT '',
            robots_state varchar(32) NOT NULL DEFAULT '',
            page_fetch_state varchar(64) NOT NULL DEFAULT '',
            google_canonical varchar(500) NOT NULL DEFAULT '',
            user_canonical varchar(500) NOT NULL DEFAULT '',
            last_crawled_at datetime NULL,
            inspected_at datetime NOT NULL,
            error varchar(255) NOT NULL DEFAULT '',
            PRIMARY KEY  (post_id),
            KEY bucket (bucket),
            KEY inspected_at (inspected_at)
        ) $charset_collate;";
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
        self::$ensured = true;
    }

    private static function ensure_table() {
        if (self::$ensured) {
            return;
        }
        if (Digispot_Database_Helper::table_exists(self::table())) {
            self::$ensured = true;
            return;
        }
        self::create_table();
    }

    // ---- Classification ---------------------------------------------------

    /**
     * Map Google's coverageState / verdict to our four buckets. Google's
     * strings are human-readable and occasionally reworded, so match on stems.
     */
    public static function bucket_for(array $index_status) {
        $verdict  = strtoupper((string) ($index_status['verdict'] ?? ''));
        $coverage = strtolower((string) ($index_status['coverageState'] ?? ''));
        if ('PASS' === $verdict || false !== strpos($coverage, 'submitted and indexed') || false !== strpos($coverage, 'indexed, not submitted')) {
            return self::BUCKET_INDEXED;
        }
        if (false !== strpos($coverage, 'noindex') || false !== strpos($coverage, 'alternate page') || false !== strpos($coverage, 'duplicate') || false !== strpos($coverage, 'redirect') || false !== strpos($coverage, 'blocked by robots')) {
            return self::BUCKET_EXCLUDED;
        }
        if (false !== strpos($coverage, 'not indexed') || false !== strpos($coverage, 'unknown to google') || 'FAIL' === $verdict || 'NEUTRAL' === $verdict) {
            return self::BUCKET_NOT_INDEXED;
        }
        return self::BUCKET_UNKNOWN;
    }

    // ---- Quota ------------------------------------------------------------

    public static function budget() {
        $b = (int) get_option(self::OPT_BUDGET, self::DEFAULT_BUDGET);
        return max(0, min(1800, $b)); // never more than 1 800 of Google's 2 000/day
    }

    private static function usage() {
        $u     = get_option(self::OPT_USAGE, array());
        $today = gmdate('Y-m-d');
        if (!is_array($u) || ($u['date'] ?? '') !== $today) {
            $u = array('date' => $today, 'count' => 0, 'paused_until' => $u['paused_until'] ?? null);
        }
        return $u;
    }

    private static function record_call($rate_limited = false) {
        $u = self::usage();
        $u['count']++;
        if ($rate_limited) {
            $u['paused_until'] = strtotime('tomorrow 00:05 UTC');
        }
        update_option(self::OPT_USAGE, $u, false);
    }

    public static function quota_state() {
        $u = self::usage();
        return array(
            'used_today'   => (int) $u['count'],
            'budget'       => self::budget(),
            'paused_until' => !empty($u['paused_until']) && $u['paused_until'] > time() ? gmdate('c', (int) $u['paused_until']) : null,
        );
    }

    // ---- Inspection -------------------------------------------------------

    /**
     * Inspect one published post. Returns the stored row or WP_Error.
     *
     * @param bool $manual Manual clicks bypass the cron budget but not a 429 pause.
     */
    public static function inspect($post_id, $manual = false) {
        $post_id = (int) $post_id;
        $post    = get_post($post_id);
        if (!$post || 'publish' !== $post->post_status) {
            return new WP_Error('not_published', __( 'Only published posts can be inspected.', 'digispot-ai' ), array('status' => 400));
        }
        $quota = self::quota_state();
        if ($quota['paused_until']) {
            return new WP_Error('rate_limited', __( 'Google inspection quota reached for today. It resets at midnight UTC.', 'digispot-ai' ), array('status' => 429));
        }
        if (!$manual && $quota['used_today'] >= $quota['budget']) {
            return new WP_Error('budget_spent', __( 'Daily background inspection budget spent.', 'digispot-ai' ), array('status' => 429));
        }

        $oauth = function_exists('digispot_init_google_oauth') ? digispot_init_google_oauth() : null;
        if (!$oauth) {
            return new WP_Error('no_oauth', __( 'Google connection unavailable.', 'digispot-ai' ));
        }
        $token = $oauth->get_access_token('gsc');
        if (is_wp_error($token)) {
            return $token;
        }
        $status   = $oauth->get_connection_status('gsc');
        $property = is_array($status) ? (string) ($status['selected_property'] ?? '') : '';
        if ('' === $property) {
            return new WP_Error('no_property', __( 'Select a Search Console property first.', 'digispot-ai' ), array('status' => 400));
        }

        $url  = get_permalink($post_id);
        $data = Digispot_Google_API_Client::post_json(
            self::ENDPOINT,
            array('inspectionUrl' => $url, 'siteUrl' => $property),
            $token,
            20
        );
        if (is_wp_error($data)) {
            $limited = 'rate_limited' === $data->get_error_code();
            self::record_call($limited);
            self::record_error($post_id, $url, $data->get_error_message());
            return $data;
        }
        self::record_call(false);

        $idx = isset($data['inspectionResult']['indexStatusResult']) && is_array($data['inspectionResult']['indexStatusResult'])
            ? $data['inspectionResult']['indexStatusResult']
            : array();
        return self::store($post_id, $url, $idx, '');
    }

    /**
     * A failed call must not erase Google's last known verdict: keep the stored
     * row and only note the error (a first-ever failure stores an "unknown" row
     * so the page leaves the queue until the next retry window).
     */
    private static function record_error($post_id, $url, $message) {
        global $wpdb;
        self::ensure_table();
        $existing = self::get_row($post_id);
        if (null === $existing) {
            // Nothing known yet: leave the post in the queue rather than parking it for a
            // week behind an "unknown" row (the batch stops on the first failure anyway).
            return;
        }
        $wpdb->update(
            self::table(),
            array('error' => substr((string) $message, 0, 255), 'inspected_at' => gmdate('Y-m-d H:i:s')),
            array('post_id' => (int) $post_id)
        );
    }

    /** Persist one inspection (rewrite of the row). */
    public static function store($post_id, $url, array $idx, $error) {
        global $wpdb;
        self::ensure_table();
        $crawl = !empty($idx['lastCrawlTime']) ? gmdate('Y-m-d H:i:s', strtotime($idx['lastCrawlTime'])) : null;
        $row   = array(
            'post_id'          => (int) $post_id,
            'url'              => substr((string) $url, 0, 500),
            'bucket'           => '' !== $error && empty($idx) ? self::BUCKET_UNKNOWN : self::bucket_for($idx),
            'verdict'          => substr((string) ($idx['verdict'] ?? ''), 0, 32),
            'coverage_state'   => substr((string) ($idx['coverageState'] ?? ''), 0, 191),
            'indexing_state'   => substr((string) ($idx['indexingState'] ?? ''), 0, 64),
            'robots_state'     => substr((string) ($idx['robotsTxtState'] ?? ''), 0, 32),
            'page_fetch_state' => substr((string) ($idx['pageFetchState'] ?? ''), 0, 64),
            'google_canonical' => substr((string) ($idx['googleCanonical'] ?? ''), 0, 500),
            'user_canonical'   => substr((string) ($idx['userCanonical'] ?? ''), 0, 500),
            'last_crawled_at'  => $crawl,
            'inspected_at'     => gmdate('Y-m-d H:i:s'),
            'error'            => substr((string) $error, 0, 255),
        );
        $wpdb->replace(self::table(), $row);
        return self::shape($row);
    }

    /** UI shape for one row (adds title + canonical-mismatch flag). */
    public static function shape(array $row) {
        $gc = untrailingslashit((string) $row['google_canonical']);
        $uc = untrailingslashit((string) ($row['user_canonical'] ?: $row['url']));
        return array(
            'post_id'            => (int) $row['post_id'],
            'title'              => wp_specialchars_decode(get_the_title((int) $row['post_id']), ENT_QUOTES),
            'url'                => $row['url'],
            'bucket'             => $row['bucket'],
            'verdict'            => $row['verdict'],
            'coverage_state'     => $row['coverage_state'],
            'indexing_state'     => $row['indexing_state'],
            'robots_state'       => $row['robots_state'],
            'page_fetch_state'   => $row['page_fetch_state'],
            'google_canonical'   => $row['google_canonical'],
            'user_canonical'     => $row['user_canonical'],
            'canonical_mismatch' => '' !== $gc && $gc !== $uc,
            'last_crawled_at'    => $row['last_crawled_at'] ? gmdate('c', strtotime($row['last_crawled_at'] . ' UTC')) : null,
            'inspected_at'       => gmdate('c', strtotime($row['inspected_at'] . ' UTC')),
            'error'              => $row['error'],
        );
    }

    // ---- Reads ------------------------------------------------------------

    public static function summary() {
        global $wpdb;
        $published = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post','page')"
        );
        $counts = array(self::BUCKET_INDEXED => 0, self::BUCKET_NOT_INDEXED => 0, self::BUCKET_EXCLUDED => 0, self::BUCKET_UNKNOWN => 0);
        if (Digispot_Database_Helper::table_exists(self::table())) {
            // Count only rows whose post is still published, so deleted/unpublished posts
            // never inflate "inspected" or hide pages that are still queued.
            $table = self::table();
            $rows  = $wpdb->get_results(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table + core posts table.
                "SELECT s.bucket, COUNT(*) AS n FROM {$table} s
                 INNER JOIN {$wpdb->posts} p ON p.ID = s.post_id
                 WHERE p.post_status = 'publish' AND p.post_type IN ('post','page')
                 GROUP BY s.bucket",
                ARRAY_A
            );
            foreach ((array) $rows as $r) {
                if (isset($counts[$r['bucket']])) {
                    $counts[$r['bucket']] = (int) $r['n'];
                }
            }
        }
        $inspected = array_sum($counts);
        return array(
            'published'     => $published,
            'inspected'     => $inspected,
            'not_inspected' => max(0, $published - $inspected),
            'counts'        => $counts,
            'quota'         => self::quota_state(),
        );
    }

    /** Paged list, optionally filtered by bucket. */
    public static function list_rows($bucket = '', $page = 1, $per_page = 25) {
        global $wpdb;
        if (!Digispot_Database_Helper::table_exists(self::table())) {
            return array('rows' => array(), 'total' => 0);
        }
        $page     = max(1, (int) $page);
        $per_page = max(1, min(100, (int) $per_page));
        $valid    = array(self::BUCKET_INDEXED, self::BUCKET_NOT_INDEXED, self::BUCKET_EXCLUDED, self::BUCKET_UNKNOWN);
        $table    = self::table();
        $live     = "INNER JOIN {$wpdb->posts} p ON p.ID = s.post_id AND p.post_status = 'publish'";
        $where    = in_array($bucket, $valid, true) ? 'WHERE s.bucket = %s' : 'WHERE 1 = %d';
        $arg      = in_array($bucket, $valid, true) ? $bucket : 1;
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table + core posts table; values bound below.
        $total = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} s {$live} {$where}", $arg));
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT s.* FROM {$table} s {$live} {$where}
                 ORDER BY FIELD(s.bucket, 'not_indexed', 'excluded', 'unknown', 'indexed'), s.inspected_at DESC
                 LIMIT %d OFFSET %d",
                $arg,
                $per_page,
                ($page - 1) * $per_page
            ),
            ARRAY_A
        );
        // phpcs:enable
        return array(
            'rows'  => array_map(array(__CLASS__, 'shape'), (array) $rows),
            'total' => (int) $total,
        );
    }

    public static function get_row($post_id) {
        if (!Digispot_Database_Helper::table_exists(self::table())) {
            return null;
        }
        $row = Digispot_Database_Helper::safe_get_row('SELECT * FROM %i WHERE post_id = %d', self::table(), array((int) $post_id), ARRAY_A);
        return ($row && !is_wp_error($row)) ? self::shape($row) : null;
    }

    // ---- Cron -------------------------------------------------------------

    /** Next posts to inspect: never inspected first, then the oldest inspection (>7 days). */
    private static function next_batch($limit) {
        global $wpdb;
        self::ensure_table();
        $table = self::table();
        return array_map('intval', (array) $wpdb->get_col(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + a constant suffix.
                "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$table} s ON s.post_id = p.ID
                 WHERE p.post_status = 'publish' AND p.post_type IN ('post','page')
                   AND (s.post_id IS NULL OR s.inspected_at < %s)
                 ORDER BY s.inspected_at IS NOT NULL, s.inspected_at ASC, p.post_modified_gmt DESC
                 LIMIT %d",
                gmdate('Y-m-d H:i:s', strtotime('-7 days')),
                max(1, (int) $limit)
            )
        ));
    }

    /** Cron tick: inspect up to BATCH_PER_RUN posts within the daily budget. */
    public static function run_batch() {
        $oauth  = function_exists('digispot_init_google_oauth') ? digispot_init_google_oauth() : null;
        $status = $oauth ? $oauth->get_connection_status('gsc') : null;
        if (!$status || !empty($status['needs_reconnect'])) {
            return 0;
        }
        $done = 0;
        foreach (self::next_batch(self::BATCH_PER_RUN) as $post_id) {
            $res = self::inspect($post_id, false);
            if (is_wp_error($res)) {
                // Any failure here is account- or property-level (token, grant, quota, outage);
                // retrying the rest of the batch would only burn quota. Next tick tries again.
                break;
            }
            $done++;
            usleep(150000); // ~6/s, far below Google's 600/min
        }
        return $done;
    }

    public static function schedule() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 10 * MINUTE_IN_SECONDS, 'twicedaily', self::CRON_HOOK);
        }
    }

    /** Called when Search Console is disconnected. */
    public static function purge() {
        global $wpdb;
        wp_clear_scheduled_hook(self::CRON_HOOK);
        if (Digispot_Database_Helper::table_exists(self::table())) {
            Digispot_Database_Helper::safe_query('TRUNCATE TABLE %i', self::table());
        }
        delete_option(self::OPT_USAGE);
    }
}

add_action(Digispot_GSC_Index_Inspector::CRON_HOOK, array('Digispot_GSC_Index_Inspector', 'run_batch'));

/** A post that is deleted or leaves "publish" no longer has an index status worth showing. */
function digispot_index_status_forget_post($post_id) {
    global $wpdb;
    if (Digispot_Database_Helper::table_exists(Digispot_GSC_Index_Inspector::table())) {
        $wpdb->delete(Digispot_GSC_Index_Inspector::table(), array('post_id' => (int) $post_id), array('%d'));
    }
}
add_action('deleted_post', 'digispot_index_status_forget_post');
add_action('transition_post_status', function ($new_status, $old_status, $post) {
    if ('publish' === $old_status && 'publish' !== $new_status && $post instanceof WP_Post) {
        digispot_index_status_forget_post($post->ID);
    }
}, 10, 3);

// Schedule only while Search Console is connected; the cron is a no-op otherwise.
add_action('init', function () {
    if (!is_admin() || wp_doing_ajax()) {
        return;
    }
    $oauth = function_exists('digispot_init_google_oauth') ? digispot_init_google_oauth() : null;
    if ($oauth && $oauth->get_connection_status('gsc')) {
        Digispot_GSC_Index_Inspector::schedule();
    }
});

// ---- REST ---------------------------------------------------------------------

add_action('rest_api_init', function () {
    $editor = function () {
        return current_user_can('edit_posts');
    };
    register_rest_route('digispot-ai/v1', '/google/gsc/index-status/summary', array(
        'methods'             => 'GET',
        'permission_callback' => $editor,
        'callback'            => function () {
            $oauth = function_exists('digispot_init_google_oauth') ? digispot_init_google_oauth() : null;
            $out   = Digispot_GSC_Index_Inspector::summary();
            $out['connected'] = (bool) ($oauth && $oauth->get_connection_status('gsc'));
            return rest_ensure_response($out);
        },
    ));
    register_rest_route('digispot-ai/v1', '/google/gsc/index-status', array(
        'methods'             => 'GET',
        'permission_callback' => $editor,
        'args'                => array(
            'bucket'   => array('default' => '', 'sanitize_callback' => 'sanitize_key'),
            'page'     => array('default' => 1, 'sanitize_callback' => 'absint'),
            'per_page' => array('default' => 25, 'sanitize_callback' => 'absint'),
        ),
        'callback'            => function (WP_REST_Request $r) {
            return rest_ensure_response(Digispot_GSC_Index_Inspector::list_rows((string) $r->get_param('bucket'), (int) $r->get_param('page'), (int) $r->get_param('per_page')));
        },
    ));
    register_rest_route('digispot-ai/v1', '/google/gsc/index-status/(?P<id>\d+)', array(
        'methods'             => 'GET',
        'permission_callback' => $editor,
        'callback'            => function (WP_REST_Request $r) {
            return rest_ensure_response(array('status' => Digispot_GSC_Index_Inspector::get_row((int) $r->get_param('id'))));
        },
    ));
    register_rest_route('digispot-ai/v1', '/google/gsc/index-status/inspect/(?P<id>\d+)', array(
        'methods'             => 'POST',
        'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_use_workspace' ),
        'callback'            => function (WP_REST_Request $r) {
            $res = Digispot_GSC_Index_Inspector::inspect((int) $r->get_param('id'), true);
            if (is_wp_error($res)) {
                // Our own caller errors keep their status (400 not published / no property, 429 quota).
                // Anything from Google (incl. its 401/403 for an expired grant) becomes 502, so the admin
                // app never mistakes an upstream auth failure for the WordPress session expiring.
                $data   = $res->get_error_data();
                $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 502;
                $own    = in_array($res->get_error_code(), array('not_published', 'no_property', 'rate_limited', 'budget_spent'), true);
                return new WP_Error($res->get_error_code(), $res->get_error_message(), array('status' => $own ? $status : 502));
            }
            return rest_ensure_response(array('status' => $res));
        },
    ));
});
