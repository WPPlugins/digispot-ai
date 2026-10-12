<?php
/**
 * Pages report: SEO score, Search Console and Analytics per page, one window.
 *
 * Built for the question an SEO asks every week: which pages earn traffic,
 * which could earn more, and how healthy is each one. Rows come from the raw
 * daily grain (top pages by impressions), joined to GA4 by page key and to the
 * stored audit score by post id.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services/queries
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-google-window.php';
require_once __DIR__ . '/class-gsc-daily-query.php';
require_once __DIR__ . '/class-ga4-daily-query.php';
require_once __DIR__ . '/class-gsc-query-helper.php';

class Digispot_Pages_Performance {

    /** Pages kept per window — the long tail is noise for this view. */
    const MAX_PAGES = 200;
    const CACHE_PREFIX = 'digispot_pages_perf_';
    const ORDERBY = array('clicks', 'impressions', 'ctr', 'position', 'sessions', 'score');
    const INSIGHTS = array('all', 'traffic_low_score', 'low_ctr', 'near_page_one');

    public function get($window, $orderby = 'clicks', $order = 'desc', $page = 1, $per_page = 25, $search = '', $insight = 'all') {
        $window = Digispot_Google_Window::is_valid($window) ? $window : '30d';
        $days   = Digispot_Google_Window::days($window, 30);
        $ga4_on = function_exists('digispot_google_services_is_ga4_connected') && digispot_google_services_is_ga4_connected();

        $rows = get_transient(self::CACHE_PREFIX . $window);
        if (!is_array($rows)) {
            $rows = $this->build($days, $ga4_on);
            set_transient(self::CACHE_PREFIX . $window, $rows, HOUR_IN_SECONDS);
        }

        $search = trim((string) $search);
        if ($search !== '') {
            $needle = mb_strtolower($search);
            $rows   = array_values(array_filter($rows, function ($r) use ($needle) {
                return false !== mb_strpos(mb_strtolower($r['title'] . ' ' . $r['url']), $needle);
            }));
        }

        $rows = self::apply_insight($rows, $insight);

        $orderby = in_array($orderby, self::ORDERBY, true) ? $orderby : 'clicks';
        $asc     = 'asc' === strtolower((string) $order);
        usort($rows, function ($a, $b) use ($orderby, $asc) {
            $x = $a[$orderby];
            $y = $b[$orderby];
            if (null === $x || null === $y) {
                return (null === $x) - (null === $y); // nulls last either way
            }
            return $asc ? $x <=> $y : $y <=> $x;
        });

        $per_page = max(1, min(100, (int) $per_page));
        $page     = max(1, (int) $page);
        $daily    = new Digispot_GSC_Daily_Query();

        return array(
            'window'           => $window,
            'days'             => $days,
            'total'            => count($rows),
            'page'             => $page,
            'per_page'         => $per_page,
            'rows'             => array_slice($rows, ($page - 1) * $per_page, $per_page),
            'coverage_through' => $daily->coverage_through(),
            'ga4_connected'    => $ga4_on,
        );
    }

    private function build($days, $ga4_on) {
        $gsc = (new Digispot_GSC_Daily_Query())->top_pages($days, self::MAX_PAGES, 'impressions');
        if (!$gsc) {
            return array();
        }
        $ga4 = $ga4_on ? (new Digispot_GA4_Daily_Query())->pages_by_keys($days, wp_list_pluck($gsc, 'page_key')) : array();

        $rows = array();
        foreach ($gsc as $g) {
            $page = Digispot_GSC_Query_Helper::resolve_slug_key($g['page_key']);
            $a    = $ga4[$g['page_key']] ?? null;
            $rows[] = array(
                'page_key'           => $g['page_key'],
                'post_id'            => $page['post_id'],
                'title'              => $page['title'],
                'url'                => $page['url'],
                'wp_matched'         => (bool) $page['post_id'],
                'clicks'             => $g['clicks'],
                'impressions'        => $g['impressions'],
                'ctr'                => $g['ctr'],
                'position'           => $g['position'],
                'sessions'           => $ga4_on ? (int) ($a['sessions'] ?? 0) : null,
                'engagement_rate'    => $ga4_on && $a && $a['sessions'] > 0 ? round(100 - $a['bounce_rate'], 1) : null,
                'avg_engagement_sec' => $ga4_on && $a ? (float) $a['avg_engagement_time'] : null,
                'score'              => null,
                'grade'              => null,
                'critical_issues'    => null,
            );
        }

        require_once dirname(__DIR__) . '/class-google-incidents.php';
        $scores = Digispot_Google_Incidents::seo_scores(array_filter(wp_list_pluck($rows, 'post_id')));
        foreach ($rows as &$row) {
            $s = $row['post_id'] ? ($scores[$row['post_id']] ?? null) : null;
            if ($s) {
                $row['score']           = (int) $s['overall_score'];
                $row['grade']           = $s['grade'];
                $row['critical_issues'] = (int) $s['critical_issues'];
            }
        }
        unset($row);
        return $rows;
    }

    /**
     * The three questions the report answers, over the whole report (not one page of it):
     * high traffic but a low score, impressions without clicks, and pages close to page one.
     */
    public static function apply_insight(array $rows, $insight) {
        switch ($insight) {
            case 'traffic_low_score':
                $clicks = wp_list_pluck($rows, 'clicks');
                sort($clicks);
                $median = $clicks ? $clicks[(int) floor(count($clicks) / 2)] : 0;
                return array_values(array_filter($rows, function ($r) use ($median) {
                    return $r['clicks'] >= $median && null !== $r['score'] && $r['score'] < 60;
                }));
            case 'low_ctr':
                return array_values(array_filter($rows, function ($r) {
                    return $r['impressions'] >= 100 && $r['ctr'] < 2;
                }));
            case 'near_page_one':
                return array_values(array_filter($rows, function ($r) {
                    return $r['position'] >= 8 && $r['position'] <= 20;
                }));
            default:
                return $rows;
        }
    }

    public static function flush_cache() {
        foreach (Digispot_Google_Window::keys() as $window) {
            delete_transient(self::CACHE_PREFIX . $window);
        }
    }
}
