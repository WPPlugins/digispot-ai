<?php
/**
 * Aggregation Helper
 *
 * Common aggregation and calculation utilities used across different services
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services/queries
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Aggregation_Helper {

    /**
     * Calculate percentage change between current and previous values
     *
     * @param float $current Current value
     * @param float $previous Previous value
     * @return float|null Percentage change or null if previous is 0
     */
    public static function calculate_percentage_change($current, $previous) {
        if (!$previous || $previous == 0) {
            return null;
        }
        return round((($current - $previous) / $previous) * 100, 1);
    }

    /**
     * Calculate CTR from clicks and impressions
     *
     * @param int $clicks Number of clicks
     * @param int $impressions Number of impressions
     * @return float CTR as percentage
     */
    public static function calculate_ctr($clicks, $impressions) {
        if (!$impressions || $impressions == 0) {
            return 0.0;
        }
        return round(($clicks / $impressions) * 100, 2);
    }

    /**
     * Calculate bounce rate from sessions and bounces
     *
     * @param int $bounces Number of bounces
     * @param int $sessions Number of sessions
     * @return float Bounce rate as percentage
     */
    public static function calculate_bounce_rate($bounces, $sessions) {
        if (!$sessions || $sessions == 0) {
            return 0.0;
        }
        return round(($bounces / $sessions) * 100, 2);
    }

    /**
     * Get trend comparison data between two time periods
     *
     * @param string $start_date Current period start date (Y-m-d)
     * @param string $end_date Current period end date (Y-m-d)
     * @param string $table_name Database table name
     * @param array $metrics Metrics to aggregate (e.g., ['clicks', 'impressions'])
     * @return array Current and previous period data with deltas
     */
    public static function get_period_comparison($start_date, $end_date, $table_name, $metrics) {
        global $wpdb;

        // Calculate period length
        $start = new DateTime($start_date);
        $end = new DateTime($end_date);
        $days = $start->diff($end)->days;

        // Previous period
        $prev_end = (clone $start)->modify('-1 day')->format('Y-m-d');
        $prev_start = (clone $start)->modify("-{$days} days")->format('Y-m-d');

        // Build SELECT clause
        $select_fields = [];
        foreach ($metrics as $metric) {
            $select_fields[] = "SUM($metric) as total_$metric";
        }
        $select_clause = implode(', ', $select_fields);

        // Get current period
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
        $current = $wpdb->get_row($wpdb->prepare(
            "SELECT {$select_clause}
             FROM {$table_name}
             WHERE metric_date >= %s AND metric_date <= %s",
            $start_date,
            $end_date
        ), ARRAY_A);

        // Get previous period
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
        $previous = $wpdb->get_row($wpdb->prepare(
            "SELECT {$select_clause}
             FROM {$table_name}
             WHERE metric_date >= %s AND metric_date <= %s",
            $prev_start,
            $prev_end
        ), ARRAY_A);

        // Calculate deltas
        $comparison = [
            'current' => [],
            'previous' => [],
            'deltas' => []
        ];

        foreach ($metrics as $metric) {
            $current_val = (int) ($current["total_$metric"] ?? 0);
            $previous_val = (int) ($previous["total_$metric"] ?? 0);

            $comparison['current'][$metric] = $current_val;
            $comparison['previous'][$metric] = $previous_val;
            $comparison['deltas'][$metric] = self::calculate_percentage_change($current_val, $previous_val);
        }

        return $comparison;
    }

    /**
     * Aggregate JSON field data across multiple rows
     *
     * Example: Aggregate top keywords from multiple pages
     *
     * @param array $rows Database rows containing JSON field
     * @param string $json_field_name Name of the JSON column
     * @param string $group_by_key Key to group by in JSON objects
     * @param array $sum_fields Fields to sum
     * @param array $avg_fields Fields to average
     * @param int $limit Max results to return
     * @return array Aggregated results
     */
    public static function aggregate_json_field($rows, $json_field_name, $group_by_key, $sum_fields = [], $avg_fields = [], $limit = null) {
        $aggregated = [];

        foreach ($rows as $row) {
            $json_data = json_decode($row[$json_field_name], true);
            if (!$json_data) continue;

            foreach ($json_data as $item) {
                $key = $item[$group_by_key];

                if (!isset($aggregated[$key])) {
                    $aggregated[$key] = [
                        $group_by_key => $key,
                        '_count' => 0
                    ];

                    foreach ($sum_fields as $field) {
                        $aggregated[$key][$field] = 0;
                    }

                    foreach ($avg_fields as $field) {
                        $aggregated[$key][$field . '_sum'] = 0;
                    }
                }

                // Sum fields
                foreach ($sum_fields as $field) {
                    $aggregated[$key][$field] += $item[$field] ?? 0;
                }

                // Accumulate for averages
                foreach ($avg_fields as $field) {
                    $aggregated[$key][$field . '_sum'] += $item[$field] ?? 0;
                }

                $aggregated[$key]['_count']++;
            }
        }

        // Calculate averages
        foreach ($aggregated as &$item) {
            foreach ($avg_fields as $field) {
                $item[$field] = $item['_count'] > 0 ?
                    round($item[$field . '_sum'] / $item['_count'], 2) : 0;
                unset($item[$field . '_sum']);
            }
            unset($item['_count']);
        }

        // Convert to array and limit
        $result = array_values($aggregated);

        if ($limit) {
            $result = array_slice($result, 0, $limit);
        }

        return $result;
    }

    /**
     * Format large numbers with K/M suffixes
     *
     * @param int $number Number to format
     * @return string Formatted number
     */
    public static function format_number($number) {
        if ($number >= 1000000) {
            return round($number / 1000000, 1) . 'M';
        } elseif ($number >= 1000) {
            return round($number / 1000, 1) . 'K';
        }
        return (string) $number;
    }

    /**
     * Fill missing dates in time-series data
     *
     * @param array $data Time-series data with 'date' key
     * @param string $start_date Start date (Y-m-d)
     * @param string $end_date End date (Y-m-d)
     * @param array $default_values Default values for missing dates
     * @return array Complete time-series with filled gaps
     */
    public static function fill_date_gaps($data, $start_date, $end_date, $default_values = []) {
        // Create lookup by date
        $lookup = [];
        foreach ($data as $row) {
            $lookup[$row['date']] = $row;
        }

        // Generate all dates in range
        $result = [];
        $current = new DateTime($start_date);
        $end = new DateTime($end_date);

        while ($current <= $end) {
            $date_str = $current->format('Y-m-d');

            if (isset($lookup[$date_str])) {
                $result[] = $lookup[$date_str];
            } else {
                $result[] = array_merge(
                    ['date' => $date_str],
                    $default_values
                );
            }

            $current->modify('+1 day');
        }

        return $result;
    }
}
