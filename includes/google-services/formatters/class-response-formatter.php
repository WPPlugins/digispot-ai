<?php
/**
 * Response Formatter Helper
 *
 * Common response formatting utilities for REST API endpoints
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services/formatters
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Response_Formatter {

    /**
     * Format metrics based on time window
     *
     * @param array $row Database row with all metrics
     * @param string $window Time window (today, 7d, 30d)
     * @return array Formatted metrics array
     */
    public static function format_metrics_by_window($row, $window) {
        $suffix = $window === 'today' ? '_today' : "_$window";

        return [
            'gsc' => [
                'clicks' => (int) ($row['gsc_clicks' . $suffix] ?? 0),
                'impressions' => (int) ($row['gsc_impressions' . $suffix] ?? 0),
                'ctr' => (float) ($row['gsc_ctr' . $suffix] ?? 0),
                'position' => (float) ($row['gsc_position' . $suffix] ?? 0),
                'keywords' => $window !== 'today' ? ($row['gsc_top_keywords'] ?? []) : [],
                'device_breakdown' => $window === '7d' ? [
                    'mobile' => (int) ($row['gsc_clicks_mobile_7d'] ?? 0),
                    'desktop' => (int) ($row['gsc_clicks_desktop_7d'] ?? 0),
                    'tablet' => (int) ($row['gsc_clicks_tablet_7d'] ?? 0)
                ] : null
            ],
            'ga4' => [
                'users' => (int) ($row['ga4_users' . $suffix] ?? 0),
                'sessions' => (int) ($row['ga4_sessions' . $suffix] ?? 0),
                'pageviews' => (int) ($row['ga4_pageviews' . $suffix] ?? 0),
                'bounce_rate' => (float) ($row['ga4_bounce_rate' . $suffix] ?? 0),
                'avg_duration' => (int) ($row['ga4_avg_duration' . $suffix] ?? 0),
                'conversions' => (int) ($row['ga4_conversions' . $suffix] ?? 0),
                'sources' => $window !== 'today' ? ($row['ga4_top_sources'] ?? []) : []
            ],
            'gbp' => [
                'views' => (int) ($row['gbp_views' . $suffix] ?? 0),
                'search_views' => (int) ($row['gbp_search_views' . $suffix] ?? 0),
                'maps_views' => (int) ($row['gbp_maps_views' . $suffix] ?? 0),
                'phone_calls' => (int) ($row['gbp_phone_calls' . $suffix] ?? 0),
                'directions' => (int) ($row['gbp_directions' . $suffix] ?? 0),
                'website_clicks' => (int) ($row['gbp_website_clicks' . $suffix] ?? 0),
                'rating' => (float) ($row['gbp_rating'] ?? 0),
                'review_count' => (int) ($row['gbp_review_count'] ?? 0),
                'recent_reviews' => $row['gbp_recent_reviews'] ?? []
            ]
        ];
    }

    /**
     * Format trend data for charts
     *
     * @param array $snapshots Database snapshot rows
     * @return array Formatted trend data
     */
    public static function format_trend_data($snapshots) {
        $trend_data = [
            'labels' => [],
            'gsc' => [
                'clicks' => [],
                'impressions' => [],
                'position' => []
            ],
            'ga4' => [
                'sessions' => [],
                'users' => []
            ],
            'gbp' => [
                'views' => []
            ]
        ];

        foreach ($snapshots as $snapshot) {
            $trend_data['labels'][] = $snapshot['metric_date'];
            $trend_data['gsc']['clicks'][] = (int) $snapshot['clicks'];
            $trend_data['gsc']['impressions'][] = (int) $snapshot['impressions'];
            $trend_data['gsc']['position'][] = (float) $snapshot['position'];
            $trend_data['ga4']['sessions'][] = (int) $snapshot['sessions'];
            $trend_data['ga4']['users'][] = (int) $snapshot['users'];
            $trend_data['gbp']['views'][] = (int) ($snapshot['gbp_views'] ?? 0);
        }

        return $trend_data;
    }

    /**
     * Add post titles to pages array
     *
     * @param array $pages Array of page rows with post_id and url
     * @return array Pages with titles added
     */
    public static function add_post_titles($pages) {
        foreach ($pages as &$row) {
            if ($row['post_id']) {
                $row['post_title'] = get_the_title($row['post_id']);
                $row['edit_link'] = get_edit_post_link($row['post_id'], 'raw');
            } else {
                $row['post_title'] = wp_parse_url($row['url'], PHP_URL_PATH);
            }
        }
        return $pages;
    }

    /**
     * Calculate percentage change between two values
     *
     * @param float $current Current value
     * @param float $previous Previous value
     * @return float|null Percentage change or null if cannot calculate
     */
    public static function calculate_delta($current, $previous) {
        if (!$previous || $previous == 0) {
            return null;
        }
        return round((($current - $previous) / $previous) * 100, 1);
    }

    /**
     * Format summary response with trends
     *
     * @param array $summary Summary data
     * @param array $trends Trend data
     * @param array|null $top_page Optional top performing page
     * @param string $window Time window
     * @return array Formatted response
     */
    public static function format_summary_response($summary, $trends, $top_page, $window) {
        return [
            'window' => $window,
            'summary' => [
                'total_pages' => (int) $summary['total_pages'],
                'gsc' => [
                    'total_clicks' => (int) $summary['total_clicks'],
                    'total_impressions' => (int) $summary['total_impressions'],
                    'avg_ctr' => (float) $summary['avg_ctr'],
                    'avg_position' => (float) $summary['avg_position']
                ],
                'ga4' => [
                    'total_users' => (int) $summary['total_users'],
                    'total_sessions' => (int) $summary['total_sessions'],
                    'avg_bounce_rate' => (float) $summary['avg_bounce_rate'],
                    'total_conversions' => (int) $summary['total_conversions']
                ]
            ],
            'trends' => $trends,
            'top_page' => $top_page
        ];
    }

    /**
     * Format business profile summary response
     *
     * @param array $business Business metrics data
     * @param string $window Time window
     * @return array Formatted response
     */
    public static function format_business_summary($business, $window) {
        // Decode JSON fields
        $recent_reviews = $business['recent_reviews'] ? json_decode($business['recent_reviews'], true) : [];
        $top_queries = $business['top_queries'] ? json_decode($business['top_queries'], true) : [];

        return [
            'connected' => true,
            'window' => $window,
            'location' => [
                'name' => $business['location_name'],
                'title' => $business['location_title'] ?: 'Business Location'
            ],
            'metrics' => [
                'views' => (int) $business['views'],
                'search_views' => (int) $business['search_views'],
                'maps_views' => (int) $business['maps_views'],
                'phone_calls' => (int) $business['phone_calls'],
                'directions' => (int) $business['directions'],
                'website_clicks' => (int) $business['website_clicks'],
                'total_actions' => (int) $business['total_actions']
            ],
            'reputation' => [
                'rating' => (float) $business['rating'],
                'review_count' => (int) $business['review_count'],
                'recent_reviews' => $recent_reviews
            ],
            'top_queries' => $top_queries,
            'last_synced' => $business['last_synced']
        ];
    }
}
