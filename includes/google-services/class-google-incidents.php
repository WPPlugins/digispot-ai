<?php
/**
 * Google Search status: incident store, hourly fetch and update impact.
 *
 * Google publishes Search incidents (core/spam/ranking updates, crawling,
 * indexing and serving outages) as a public JSON feed. We keep a local copy so
 * the dashboards can say "a core update is rolling out" and every trend chart
 * can shade the days an incident ran. With Search Console connected we also
 * answer the question an SEO actually asks: what did this update do to MY
 * site — traffic before vs after, and which pages won or lost.
 *
 * The feed is public and a read-only download (nothing about the site is
 * sent), so it only needs the google_services module, not a Google connection.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Google_Incidents {

    const FEED_URL  = 'https://status.search.google.com/incidents.json';
    const SITE_URL  = 'https://status.search.google.com/';
    const CRON_HOOK = 'digispot_google_incidents_sync';
    const OPT_LM    = 'digispot_incidents_last_modified';
    const OPT_FETCH = 'digispot_incidents_last_fetch';
    const MAX_BYTES = 1048576;

    /** Search Console reports days in Pacific time; incident days must match its rows. */
    const REPORT_TZ = 'America/Los_Angeles';

    /** Update impact compares this many days before vs after the rollout. */
    const IMPACT_DAYS = 14;
    const IMPACT_MIN_PRE_DAYS = 7;
    const IMPACT_MIN_POST_DAYS = 3;
    const IMPACT_MIN_PAGE_IMPRESSIONS = 20;
    const IMPACT_CACHE_PREFIX = 'digispot_incident_impact_';
    /** Bumped to invalidate every cached impact at once (no transient scans or cache-group flushes). */
    const OPT_IMPACT_VER = 'digispot_incident_impact_ver';

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . 'digispot_google_incidents';
    }

    public static function should_fetch() {
        return function_exists('digispot_module_enabled') && digispot_module_enabled('google_services');
    }

    /**
     * Fetch the feed and upsert every incident. Writes nothing unless the body
     * is a valid list, so a bad response never wipes or corrupts stored rows.
     *
     * @return array|WP_Error
     */
    public static function sync() {
        if (!self::should_fetch()) {
            return array('skipped' => 'module_off');
        }

        $last_modified = (string) get_option(self::OPT_LM, '');
        $response      = wp_remote_get(self::FEED_URL, array(
            'timeout'             => 10,
            'redirection'         => 2,
            'sslverify'           => function_exists('digispot_ai_sslverify') ? digispot_ai_sslverify() : true,
            'user-agent'          => 'DigispotSEO/' . (defined('DIGISPOT_AI_VERSION') ? DIGISPOT_AI_VERSION : '1'),
            'headers'             => $last_modified !== '' ? array('If-Modified-Since' => $last_modified) : array(),
            'limit_response_size' => self::MAX_BYTES,
        ));

        if (is_wp_error($response)) {
            return self::fail($response->get_error_message());
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if (304 === $code) {
            self::record(array('status' => 'not_modified', 'count' => self::count()));
            return array('status' => 'not_modified');
        }
        if (200 !== $code) {
            return self::fail(sprintf('HTTP %d', $code));
        }

        $items = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($items) || ($items && array_keys($items) !== range(0, count($items) - 1))) {
            return self::fail('Unexpected feed format');
        }

        $saved = 0;
        foreach ($items as $item) {
            $row = is_array($item) ? self::normalize($item) : null;
            if ($row && self::upsert($row)) {
                $saved++;
            }
        }

        $header = wp_remote_retrieve_header($response, 'last-modified');
        if (is_string($header) && $header !== '') {
            update_option(self::OPT_LM, $header, false);
        }
        self::record(array('status' => 'ok', 'count' => self::count(), 'saved' => $saved));
        self::flush_impact_cache();

        return array('status' => 'ok', 'saved' => $saved);
    }

    private static function fail($message) {
        self::record(array('status' => 'error', 'error' => (string) $message, 'count' => self::count()));
        return new WP_Error('feed_unavailable', (string) $message);
    }

    private static function record(array $state) {
        update_option(self::OPT_FETCH, array('at' => gmdate('c')) + $state, false);
    }

    private static function count() {
        global $wpdb;
        return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table()); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    /**
     * Map one feed item to a table row. Pure: no DB, no clock.
     *
     * @return array|null null when the item lacks an id or a parseable begin.
     */
    public static function normalize(array $item) {
        $id = isset($item['id']) && is_string($item['id']) ? $item['id'] : '';
        if ($id === '' || strlen($id) > 40 || empty($item['begin']) || !is_string($item['begin'])) {
            return null;
        }
        $begin = self::parse_time($item['begin']);
        if (!$begin) {
            return null;
        }
        $end      = !empty($item['end']) && is_string($item['end']) ? self::parse_time($item['end']) : null;
        $modified = !empty($item['modified']) && is_string($item['modified']) ? self::parse_time($item['modified']) : null;

        $title  = mb_substr(sanitize_text_field((string) ($item['external_desc'] ?? '')), 0, 255);
        $impact = (string) ($item['status_impact'] ?? '');
        $svc    = (string) ($item['service_name'] ?? '');
        $recent = isset($item['most_recent_update']) && is_array($item['most_recent_update']) ? $item['most_recent_update'] : array();

        $updates = array();
        foreach ((array) ($item['updates'] ?? array()) as $u) {
            if (!is_array($u)) {
                continue;
            }
            $when      = !empty($u['when']) && is_string($u['when']) ? self::parse_time($u['when']) : null;
            $updates[] = array(
                'when'   => $when ? $when->format('Y-m-d\TH:i:s\Z') : '',
                'status' => (string) ($u['status'] ?? ''),
                'text'   => (string) ($u['text'] ?? ''),
            );
        }
        usort($updates, function ($a, $b) {
            return strcmp($b['when'], $a['when']);
        });

        $products = array();
        foreach ((array) ($item['affected_products'] ?? array()) as $p) {
            if (is_array($p)) {
                $products[] = array('title' => (string) ($p['title'] ?? ''), 'id' => (string) ($p['id'] ?? ''));
            }
        }

        $report_tz = new DateTimeZone(self::REPORT_TZ);

        return array(
            'incident_id'       => $id,
            'incident_number'   => mb_substr((string) ($item['number'] ?? ''), 0, 32),
            'kind'              => self::classify($title, $impact, $svc),
            'service_key'       => mb_substr((string) ($item['service_key'] ?? ''), 0, 40),
            'service_name'      => mb_substr($svc, 0, 60),
            'title'             => $title,
            'severity'          => mb_substr((string) ($item['severity'] ?? ''), 0, 10),
            'status_impact'     => mb_substr($impact, 0, 40),
            'latest_status'     => mb_substr((string) ($recent['status'] ?? ''), 0, 40),
            'latest_text'       => (string) ($recent['text'] ?? ''),
            'begin_at'          => $begin->format('Y-m-d H:i:s'),
            'end_at'            => $end ? $end->format('Y-m-d H:i:s') : null,
            'begin_date'        => $begin->setTimezone($report_tz)->format('Y-m-d'),
            'end_date'          => $end ? $end->setTimezone($report_tz)->format('Y-m-d') : null,
            'modified_at'       => $modified ? $modified->format('Y-m-d H:i:s') : null,
            'uri'               => mb_substr((string) ($item['uri'] ?? ''), 0, 120),
            'updates'           => wp_json_encode(array_slice($updates, 0, 20)),
            'affected_products' => wp_json_encode($products),
        );
    }

    /** @return DateTimeImmutable|null in UTC */
    private static function parse_time($iso) {
        try {
            return (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone('UTC'));
        } catch (Exception $e) {
            return null;
        }
    }

    public static function classify($title, $impact, $service) {
        if (preg_match('/core update/i', $title)) {
            return 'core_update';
        }
        if (preg_match('/spam update/i', $title)) {
            return 'spam_update';
        }
        if (in_array($impact, array('SERVICE_DISRUPTION', 'SERVICE_OUTAGE'), true)) {
            return 'disruption';
        }
        if ('Ranking' === $service) {
            return 'ranking_update';
        }
        return 'other';
    }

    private static function upsert(array $row) {
        global $wpdb;

        $row['fetched_at'] = current_time('mysql', true);
        $cols    = array_keys($row);
        $holders = array();
        $values  = array();
        foreach ($row as $value) {
            if (null === $value) {
                $holders[] = 'NULL';
            } else {
                $holders[] = '%s';
                $values[]  = $value;
            }
        }
        $updates = array();
        foreach ($cols as $col) {
            if ('incident_id' !== $col) {
                $updates[] = "`{$col}` = VALUES(`{$col}`)";
            }
        }

        $sql = 'INSERT INTO ' . self::table() . ' (`' . implode('`, `', $cols) . '`) VALUES (' . implode(', ', $holders) . ')'
            . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates);

        return false !== $wpdb->query($wpdb->prepare($sql, $values)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    /**
     * Incidents overlapping a window, newest first. An ongoing incident
     * overlaps every window.
     */
    public static function list_since($since_date = null, $limit = 50) {
        global $wpdb;
        $table = self::table();
        if ($since_date) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$table} WHERE COALESCE(end_date, %s) >= %s ORDER BY begin_at DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                gmdate('Y-m-d'),
                $since_date,
                max(1, (int) $limit)
            ), ARRAY_A);
        } else {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$table} ORDER BY begin_at DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                max(1, (int) $limit)
            ), ARRAY_A);
        }
        return array_map(array(__CLASS__, 'shape'), $rows ?: array());
    }

    /** Ongoing incidents plus any that ended in the last 24 hours. */
    public static function active() {
        global $wpdb;
        $table = self::table();
        $rows  = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE end_at IS NULL OR end_at >= %s ORDER BY begin_at DESC LIMIT 10", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS)
        ), ARRAY_A);
        return array_map(array(__CLASS__, 'shape'), $rows ?: array());
    }

    public static function find($incident_id) {
        global $wpdb;
        $table = self::table();
        $row   = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE incident_id = %s", $incident_id), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return $row ? self::shape($row) : null;
    }

    public static function status() {
        $state = get_option(self::OPT_FETCH, array());
        $state = is_array($state) ? $state : array();
        $state['next_run'] = wp_next_scheduled(self::CRON_HOOK) ?: null;
        return $state;
    }

    /** API shape of a stored row. */
    public static function shape(array $row) {
        $uri = (string) $row['uri'];
        $url = preg_match('#^incidents/[A-Za-z0-9_-]+$#', $uri) ? self::SITE_URL . $uri : self::SITE_URL;
        $updates = json_decode((string) $row['updates'], true);

        return array(
            'id'         => $row['incident_id'],
            'kind'       => $row['kind'],
            'title'      => $row['title'],
            'service'    => $row['service_name'],
            'severity'   => $row['severity'],
            'status_impact' => $row['status_impact'],
            'status'     => $row['latest_status'],
            'summary'    => (string) $row['latest_text'],
            'begin_at'   => str_replace(' ', 'T', $row['begin_at']) . 'Z',
            'end_at'     => $row['end_at'] ? str_replace(' ', 'T', $row['end_at']) . 'Z' : null,
            'begin_date' => $row['begin_date'],
            'end_date'   => $row['end_date'] ?: null,
            'ongoing'    => empty($row['end_at']),
            'url'        => $url,
            'updates'    => is_array($updates) ? $updates : array(),
        );
    }

    /* ------------------------------------------------------------------
     * Update impact: what did this incident do to this site's search traffic?
     * ------------------------------------------------------------------ */

    private static function gsc_connected() {
        return function_exists('digispot_google_services_is_gsc_connected') && digispot_google_services_is_gsc_connected();
    }

    private static function daily_query() {
        require_once __DIR__ . '/queries/class-gsc-daily-query.php';
        return new Digispot_GSC_Daily_Query();
    }

    /**
     * Before/after windows for an incident, per the fixed definition: the 14
     * days before it began vs the 14 days after it ended (capped at the last
     * day Search Console has). While ongoing, "after" is begin → latest data.
     */
    private static function impact_windows(array $incident, $coverage_through) {
        $begin = new DateTimeImmutable($incident['begin_date']);
        $pre   = array(
            'from' => $begin->modify('-' . self::IMPACT_DAYS . ' days')->format('Y-m-d'),
            'to'   => $begin->modify('-1 day')->format('Y-m-d'),
        );
        if ($incident['ongoing'] || !$incident['end_date']) {
            $post = array('from' => $incident['begin_date'], 'to' => $coverage_through);
        } else {
            $end  = new DateTimeImmutable($incident['end_date']);
            $to   = $end->modify('+' . self::IMPACT_DAYS . ' days')->format('Y-m-d');
            $post = array('from' => $end->modify('+1 day')->format('Y-m-d'), 'to' => min($to, $coverage_through));
        }
        return array($pre, $post);
    }

    private static function side(array $window, array $totals) {
        $days = max(1, (int) $totals['days']);
        return array(
            'from'                => $window['from'],
            'to'                  => $window['to'],
            'days'                => (int) $totals['days'],
            'clicks_per_day'      => round($totals['clicks'] / $days, 1),
            'impressions_per_day' => round($totals['impressions'] / $days, 1),
            'ctr'                 => (float) $totals['ctr'],
            'position'            => (float) $totals['position'],
        );
    }

    private static function pct($before, $after) {
        return $before > 0 ? round((($after - $before) / $before) * 100, 1) : null;
    }

    /**
     * Site-level before/after for one incident, or null when it does not apply
     * (kind "other", or Search Console not connected). Cached 12 h; every GSC
     * sync flushes it.
     */
    public static function impact_summary(array $incident) {
        if ('other' === $incident['kind'] || !self::gsc_connected()) {
            return null;
        }
        $key    = self::IMPACT_CACHE_PREFIX . md5($incident['id'] . '|' . (int) get_option(self::OPT_IMPACT_VER, 0));
        $cached = get_transient($key);
        if (is_array($cached)) {
            return $cached;
        }

        $daily    = self::daily_query();
        $coverage = $daily->coverage_through();
        if (!$coverage) {
            return array('status' => 'no_data', 'ongoing' => $incident['ongoing']);
        }
        list($pre_w, $post_w) = self::impact_windows($incident, $coverage);

        $pre  = $daily->totals_between($pre_w['from'], $pre_w['to']);
        $post = $post_w['from'] <= $post_w['to'] ? $daily->totals_between($post_w['from'], $post_w['to']) : array('clicks' => 0, 'impressions' => 0, 'ctr' => 0.0, 'position' => 0.0, 'days' => 0);

        if ($pre['days'] < self::IMPACT_MIN_PRE_DAYS) {
            $out = array('status' => 'no_data', 'ongoing' => $incident['ongoing']);
        } elseif ($post['days'] < self::IMPACT_MIN_POST_DAYS) {
            $out = array('status' => 'too_early', 'days_until' => self::IMPACT_MIN_POST_DAYS - $post['days'], 'ongoing' => $incident['ongoing']);
        } else {
            $before = self::side($pre_w, $pre);
            $after  = self::side($post_w, $post);
            $out    = array(
                'status'  => 'ok',
                'ongoing' => $incident['ongoing'],
                'pre'     => $before,
                'post'    => $after,
                'change'  => array(
                    'clicks_pct'      => self::pct($before['clicks_per_day'], $after['clicks_per_day']),
                    'impressions_pct' => self::pct($before['impressions_per_day'], $after['impressions_per_day']),
                    'ctr_pts'         => round($after['ctr'] - $before['ctr'], 2),
                    'position_delta'  => round($after['position'] - $before['position'], 1),
                ),
            );
        }

        set_transient($key, $out, 12 * HOUR_IN_SECONDS);
        return $out;
    }

    /**
     * Pages that lost and gained the most clicks per day across the incident,
     * each with its SEO score so the fix is one click away.
     */
    public static function impact_pages(array $incident, $limit = 10) {
        $empty = array('losers' => array(), 'winners' => array());
        if ('other' === $incident['kind'] || !self::gsc_connected()) {
            return $empty;
        }
        $daily    = self::daily_query();
        $coverage = $daily->coverage_through();
        if (!$coverage) {
            return $empty;
        }
        list($pre_w, $post_w) = self::impact_windows($incident, $coverage);
        $pre_t  = $daily->totals_between($pre_w['from'], $pre_w['to']);
        $post_t = $post_w['from'] <= $post_w['to'] ? $daily->totals_between($post_w['from'], $post_w['to']) : array('days' => 0);
        if ($pre_t['days'] < self::IMPACT_MIN_PRE_DAYS || $post_t['days'] < self::IMPACT_MIN_POST_DAYS) {
            return $empty;
        }
        $pre_days  = max(1, $pre_t['days']);
        $post_days = max(1, $post_t['days']);

        $pre  = $daily->pages_between($pre_w['from'], $pre_w['to']);
        $post = $daily->pages_between($post_w['from'], $post_w['to']);

        $rows = array();
        foreach (array_unique(array_merge(array_keys($pre), array_keys($post))) as $key) {
            $a = $pre[$key] ?? array('clicks' => 0, 'impressions' => 0, 'position_sum' => 0.0);
            $b = $post[$key] ?? array('clicks' => 0, 'impressions' => 0, 'position_sum' => 0.0);
            if ($a['impressions'] + $b['impressions'] < self::IMPACT_MIN_PAGE_IMPRESSIONS) {
                continue;
            }
            $before = round($a['clicks'] / $pre_days, 2);
            $after  = round($b['clicks'] / $post_days, 2);
            $rows[] = array(
                'page_key'        => (string) $key,
                'clicks_before'   => $before,
                'clicks_after'    => $after,
                'delta'           => round($after - $before, 2),
                'position_before' => $a['impressions'] > 0 ? round($a['position_sum'] / $a['impressions'], 1) : null,
                'position_after'  => $b['impressions'] > 0 ? round($b['position_sum'] / $b['impressions'], 1) : null,
            );
        }

        $losers = array_values(array_filter($rows, function ($r) {
            return $r['delta'] < 0;
        }));
        usort($losers, function ($x, $y) {
            return $x['delta'] <=> $y['delta'];
        });
        $winners = array_values(array_filter($rows, function ($r) {
            return $r['delta'] > 0;
        }));
        usort($winners, function ($x, $y) {
            return $y['delta'] <=> $x['delta'];
        });

        return array(
            'losers'  => self::attach_pages(array_slice($losers, 0, $limit)),
            'winners' => self::attach_pages(array_slice($winners, 0, $limit)),
        );
    }

    /** Resolve page keys to posts and attach the stored SEO score. */
    private static function attach_pages(array $rows) {
        if (!$rows) {
            return $rows;
        }
        require_once __DIR__ . '/queries/class-gsc-query-helper.php';
        foreach ($rows as &$row) {
            $page = Digispot_GSC_Query_Helper::resolve_slug_key($row['page_key']);
            $row += array('post_id' => $page['post_id'], 'url' => $page['url'], 'title' => $page['title'], 'wp_matched' => (bool) $page['post_id']);
        }
        unset($row);

        $scores = self::seo_scores(array_filter(wp_list_pluck($rows, 'post_id')));
        foreach ($rows as &$row) {
            $s = $row['post_id'] ? ($scores[$row['post_id']] ?? null) : null;
            $row['score']           = $s ? (int) $s['overall_score'] : null;
            $row['grade']           = $s ? $s['grade'] : null;
            $row['critical_issues'] = $s ? (int) $s['critical_issues'] : null;
        }
        unset($row);
        return $rows;
    }

    /** @return array<int, array{overall_score:int,grade:string,critical_issues:int}> */
    public static function seo_scores(array $post_ids) {
        global $wpdb;
        $post_ids = array_values(array_unique(array_map('intval', $post_ids)));
        if (!$post_ids) {
            return array();
        }
        $table = $wpdb->prefix . 'digispot_seo_analysis';
        // The audit module can be off (or never installed its tables): no scores, no DB error.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            return array();
        }
        $rows  = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, overall_score, grade, critical_issues FROM {$table} WHERE post_id IN (" . implode(',', array_fill(0, count($post_ids), '%d')) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $post_ids
        ), ARRAY_A);
        $out = array();
        foreach ($rows ?: array() as $r) {
            $out[(int) $r['post_id']] = $r;
        }
        return $out;
    }

    /**
     * Invalidate every cached impact summary (after a GSC sync or a feed update)
     * by bumping the key version; old entries simply expire. Safe on persistent
     * object caches, where scanning or flushing transients would hit other data.
     */
    public static function flush_impact_cache() {
        update_option(self::OPT_IMPACT_VER, (int) get_option(self::OPT_IMPACT_VER, 0) + 1, false);
    }
}
