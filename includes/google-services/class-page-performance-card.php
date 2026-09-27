<?php
/**
 * Page-Level Performance Card
 *
 * Comprehensive performance display for individual pages/posts
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Page_Performance_Card {

    private $metrics_table;
    private $snapshots_table;

    public function __construct() {
        global $wpdb;
        $this->metrics_table = $wpdb->prefix . 'digispot_page_metrics';
        $this->snapshots_table = $wpdb->prefix . 'digispot_metrics_daily';
    }

    /**
     * Render comprehensive performance card for edit screen
     */
    public function render_performance_card($post_id, $window = '7d') {
        global $wpdb;

        $metrics = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->metrics_table} WHERE post_id = %d",
            $post_id
        ), ARRAY_A);

        if (!$metrics || !$metrics["synced_{$window}_at"]) {
            $this->render_no_data_state();
            return;
        }

        $suffix = $window === 'today' ? '_today' : "_{$window}";

        ?>
        <?php ob_start(); ?>
            .digispot-perf-card {
                font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            }
            .digispot-perf-tabs {
                display: flex;
                gap: 5px;
                margin-bottom: 15px;
                border-bottom: 2px solid #e5e7eb;
            }
            .digispot-perf-tab {
                padding: 8px 16px;
                background: none;
                border: none;
                border-bottom: 2px solid transparent;
                cursor: pointer;
                font-size: 12px;
                font-weight: 600;
                color: #6b7280;
                margin-bottom: -2px;
                transition: all 0.2s;
            }
            .digispot-perf-tab:hover {
                color: #111827;
            }
            .digispot-perf-tab.active {
                color: #3b82f6;
                border-bottom-color: #3b82f6;
            }
            .digispot-perf-section {
                margin-bottom: 20px;
            }
            .digispot-perf-section-title {
                font-size: 13px;
                font-weight: 700;
                color: #374151;
                margin-bottom: 12px;
                display: flex;
                align-items: center;
                gap: 8px;
            }
            .digispot-perf-section-icon {
                width: 20px;
                height: 20px;
                display: inline-block;
            }
            .digispot-metrics-grid {
                display: grid;
                grid-template-columns: repeat(2, 1fr);
                gap: 12px;
                margin-bottom: 15px;
            }
            .digispot-metric-box {
                background: linear-gradient(135deg, #f9fafb 0%, #ffffff 100%);
                border: 1px solid #e5e7eb;
                border-radius: 8px;
                padding: 12px;
                transition: all 0.2s;
            }
            .digispot-metric-box:hover {
                border-color: #3b82f6;
                box-shadow: 0 2px 8px rgba(59, 130, 246, 0.1);
            }
            .digispot-metric-label {
                font-size: 11px;
                color: #6b7280;
                text-transform: uppercase;
                letter-spacing: 0.5px;
                margin-bottom: 4px;
            }
            .digispot-metric-value {
                font-size: 24px;
                font-weight: 700;
                color: #111827;
                line-height: 1.2;
            }
            .digispot-metric-change {
                font-size: 10px;
                margin-top: 4px;
            }
            .digispot-metric-change.up {
                color: #10b981;
            }
            .digispot-metric-change.down {
                color: #ef4444;
            }
            .digispot-keyword-table {
                width: 100%;
                border-collapse: collapse;
                font-size: 11px;
                margin-top: 10px;
            }
            .digispot-keyword-table th {
                text-align: left;
                padding: 6px 8px;
                background: #f3f4f6;
                font-weight: 600;
                color: #374151;
                border-bottom: 2px solid #e5e7eb;
            }
            .digispot-keyword-table td {
                padding: 8px;
                border-bottom: 1px solid #f0f0f0;
            }
            .digispot-keyword-query {
                font-weight: 600;
                color: #1f2937;
            }
            .digispot-position-badge {
                display: inline-block;
                padding: 2px 6px;
                border-radius: 4px;
                font-weight: 600;
                font-size: 10px;
            }
            .digispot-position-badge.excellent {
                background: #d1fae5;
                color: #065f46;
            }
            .digispot-position-badge.good {
                background: #dbeafe;
                color: #1e40af;
            }
            .digispot-position-badge.fair {
                background: #fef3c7;
                color: #92400e;
            }
            .digispot-position-badge.poor {
                background: #fee2e2;
                color: #991b1b;
            }
            .digispot-source-list {
                margin-top: 10px;
            }
            .digispot-source-item {
                display: flex;
                justify-content: space-between;
                padding: 8px 10px;
                border-radius: 6px;
                background: #f9fafb;
                margin-bottom: 6px;
                font-size: 11px;
            }
            .digispot-source-name {
                font-weight: 600;
                color: #374151;
            }
            .digispot-mini-chart {
                height: 80px;
                background: #f9fafb;
                border-radius: 6px;
                padding: 10px;
                margin-top: 10px;
                position: relative;
                overflow: hidden;
            }
            .digispot-chart-bars {
                display: flex;
                align-items: flex-end;
                height: 100%;
                gap: 4px;
            }
            .digispot-chart-bar {
                flex: 1;
                background: linear-gradient(to top, #3b82f6, #60a5fa);
                border-radius: 3px 3px 0 0;
                min-height: 2px;
                transition: all 0.3s;
            }
            .digispot-chart-bar:hover {
                background: linear-gradient(to top, #2563eb, #3b82f6);
            }
            .digispot-action-buttons {
                display: flex;
                gap: 8px;
                margin-top: 15px;
                padding-top: 15px;
                border-top: 1px solid #e5e7eb;
            }
            .digispot-btn {
                flex: 1;
                padding: 8px 16px;
                border-radius: 6px;
                font-size: 12px;
                font-weight: 600;
                cursor: pointer;
                transition: all 0.2s;
                border: none;
                text-align: center;
            }
            .digispot-btn-primary {
                background: linear-gradient(135deg, #3b82f6, #2563eb);
                color: white;
            }
            .digispot-btn-primary:hover {
                background: linear-gradient(135deg, #2563eb, #1d4ed8);
            }
            .digispot-btn-secondary {
                background: white;
                color: #374151;
                border: 1px solid #d1d5db;
            }
            .digispot-btn-secondary:hover {
                background: #f9fafb;
            }
            .digispot-sync-info {
                background: #eff6ff;
                border: 1px solid #bfdbfe;
                border-radius: 6px;
                padding: 10px;
                font-size: 11px;
                color: #1e40af;
                margin-top: 15px;
                text-align: center;
            }
        <?php digispot_ai_add_inline_style( 'perf-card', ob_get_clean() ); ?>

        <div class="digispot-perf-card">
            <!-- Time Window Tabs -->
            <div class="digispot-perf-tabs">
                <button class="digispot-perf-tab <?php echo esc_attr( $window === 'today' ? 'active' : '' ); ?>"
                        data-window="today">Today</button>
                <button class="digispot-perf-tab <?php echo esc_attr( $window === '7d' ? 'active' : '' ); ?>"
                        data-window="7d">7 Days</button>
                <button class="digispot-perf-tab <?php echo esc_attr( $window === '30d' ? 'active' : '' ); ?>"
                        data-window="30d">30 Days</button>
            </div>

            <!-- Google Search Console Section -->
            <?php $this->render_gsc_section($metrics, $suffix); ?>

            <!-- Google Analytics Section -->
            <?php $this->render_ga4_section($metrics, $suffix); ?>

            <!-- Google Business Profile Section (if applicable) -->
            <?php if (!empty($metrics['gbp_views' . $suffix]) || !empty($metrics['gbp_rating'])) {
                $this->render_gbp_section($metrics, $suffix);
            } ?>

            <!-- Trend Chart -->
            <?php $this->render_trend_chart($post_id); ?>

            <!-- Action Buttons -->
            <div class="digispot-action-buttons">
                <button class="digispot-btn digispot-btn-primary" id="digispot-refresh-metrics"
                        data-post-id="<?php echo esc_attr( (int) $post_id ); ?>">
                    🔄 Refresh Metrics
                </button>
                <button class="digispot-btn digispot-btn-secondary" id="digispot-view-details">
                    📊 View Full Report
                </button>
            </div>

            <!-- Last Sync Info -->
            <div class="digispot-sync-info">
                ⏱️ Last updated: <?php echo esc_html( human_time_diff(strtotime($metrics["synced_{$window}_at"]), current_time('timestamp')) ); ?> ago
                &nbsp;•&nbsp; Next sync: <?php echo esc_html( $this->get_next_sync_time($window) ); ?>
            </div>
        </div>

        <?php ob_start(); ?>
        jQuery(document).ready(function($) {
            // Tab switching
            $('.digispot-perf-tab').on('click', function() {
                var window = $(this).data('window');
                location.reload(); // For now, reload. Can be AJAX later.
            });

            // Refresh metrics
            $('#digispot-refresh-metrics').on('click', function(e) {
                e.preventDefault();
                var $btn = $(this);
                var postId = $btn.data('post-id');

                $btn.prop('disabled', true).text('⏳ Refreshing...');

                $.ajax({
                    url: <?php echo wp_json_encode( rest_url('digispot-ai/v1/google/sync/') ); ?> + postId,
                    method: 'POST',
                    beforeSend: function(xhr) {
                        xhr.setRequestHeader('X-WP-Nonce', '<?php echo esc_js( wp_create_nonce('wp_rest') ); ?>');
                    },
                    success: function(response) {
                        $btn.text('✅ Updated! Reloading...');
                        setTimeout(function() {
                            location.reload();
                        }, 1000);
                    },
                    error: function(xhr) {
                        var error = xhr.responseJSON ? xhr.responseJSON.message : 'Failed to refresh';
                        alert('Error: ' + error);
                        $btn.prop('disabled', false).text('🔄 Refresh Metrics');
                    }
                });
            });

            // View details
            $('#digispot-view-details').on('click', function() {
                // TODO: Open modal or navigate to full report page
                alert('Full report feature coming soon!');
            });
        });
        <?php digispot_ai_add_inline_script( 'perf-card', ob_get_clean() ); ?>
        <?php
    }

    /**
     * Render Search Console section
     */
    private function render_gsc_section($metrics, $suffix) {
        ?>
        <div class="digispot-perf-section">
            <div class="digispot-perf-section-title">
                <span class="digispot-perf-section-icon">🔍</span>
                Google Search Console
            </div>

            <div class="digispot-metrics-grid">
                <div class="digispot-metric-box">
                    <div class="digispot-metric-label">Clicks</div>
                    <div class="digispot-metric-value"><?php echo number_format($metrics['gsc_clicks' . $suffix]); ?></div>
                </div>
                <div class="digispot-metric-box">
                    <div class="digispot-metric-label">Impressions</div>
                    <div class="digispot-metric-value"><?php echo number_format($metrics['gsc_impressions' . $suffix]); ?></div>
                </div>
                <div class="digispot-metric-box">
                    <div class="digispot-metric-label">CTR</div>
                    <div class="digispot-metric-value"><?php echo number_format($metrics['gsc_ctr' . $suffix], 2); ?>%</div>
                </div>
                <div class="digispot-metric-box">
                    <div class="digispot-metric-label">Avg Position</div>
                    <div class="digispot-metric-value"><?php echo number_format($metrics['gsc_position' . $suffix], 1); ?></div>
                </div>
            </div>

            <?php if ($suffix !== '_today' && $metrics['gsc_top_keywords']): ?>
                <?php $keywords = json_decode($metrics['gsc_top_keywords'], true); ?>
                <?php if (!empty($keywords)): ?>
                    <h5 style="font-size: 12px; margin: 15px 0 8px; color: #374151;">Top Ranking Keywords</h5>
                    <table class="digispot-keyword-table">
                        <thead>
                            <tr>
                                <th>Keyword</th>
                                <th style="text-align: right;">Clicks</th>
                                <th style="text-align: right;">Position</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach (array_slice($keywords, 0, 5) as $kw): ?>
                                <?php
                                $pos_class = 'poor';
                                if ($kw['position'] <= 3) $pos_class = 'excellent';
                                elseif ($kw['position'] <= 10) $pos_class = 'good';
                                elseif ($kw['position'] <= 20) $pos_class = 'fair';
                                ?>
                                <tr>
                                    <td class="digispot-keyword-query"><?php echo esc_html($kw['query']); ?></td>
                                    <td style="text-align: right;"><?php echo number_format($kw['clicks']); ?></td>
                                    <td style="text-align: right;">
                                        <span class="digispot-position-badge <?php echo esc_attr( $pos_class ); ?>">
                                            #<?php echo number_format($kw['position'], 1); ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Render Analytics section
     */
    private function render_ga4_section($metrics, $suffix) {
        ?>
        <div class="digispot-perf-section">
            <div class="digispot-perf-section-title">
                <span class="digispot-perf-section-icon">📈</span>
                Google Analytics 4
            </div>

            <div class="digispot-metrics-grid">
                <div class="digispot-metric-box">
                    <div class="digispot-metric-label">Users</div>
                    <div class="digispot-metric-value"><?php echo number_format($metrics['ga4_users' . $suffix]); ?></div>
                </div>
                <div class="digispot-metric-box">
                    <div class="digispot-metric-label">Sessions</div>
                    <div class="digispot-metric-value"><?php echo number_format($metrics['ga4_sessions' . $suffix]); ?></div>
                </div>
                <div class="digispot-metric-box">
                    <div class="digispot-metric-label">Bounce Rate</div>
                    <div class="digispot-metric-value"><?php echo number_format($metrics['ga4_bounce_rate' . $suffix], 1); ?>%</div>
                </div>
                <div class="digispot-metric-box">
                    <div class="digispot-metric-label">Conversions</div>
                    <div class="digispot-metric-value"><?php echo number_format($metrics['ga4_conversions' . $suffix]); ?></div>
                </div>
            </div>

            <?php if ($suffix !== '_today' && $metrics['ga4_top_sources']): ?>
                <?php $sources = json_decode($metrics['ga4_top_sources'], true); ?>
                <?php if (!empty($sources)): ?>
                    <h5 style="font-size: 12px; margin: 15px 0 8px; color: #374151;">Traffic Sources</h5>
                    <div class="digispot-source-list">
                        <?php foreach (array_slice($sources, 0, 3) as $src): ?>
                            <div class="digispot-source-item">
                                <span class="digispot-source-name"><?php echo esc_html($src['source']); ?></span>
                                <span><?php echo number_format($src['sessions']); ?> sessions</span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Render Business Profile section
     */
    private function render_gbp_section($metrics, $suffix) {
        ?>
        <div class="digispot-perf-section">
            <div class="digispot-perf-section-title">
                <span class="digispot-perf-section-icon">🏪</span>
                Google Business Profile
            </div>

            <div class="digispot-metrics-grid">
                <div class="digispot-metric-box">
                    <div class="digispot-metric-label">Profile Views</div>
                    <div class="digispot-metric-value"><?php echo number_format($metrics['gbp_views' . $suffix]); ?></div>
                </div>
                <div class="digispot-metric-box">
                    <div class="digispot-metric-label">Phone Calls</div>
                    <div class="digispot-metric-value"><?php echo number_format($metrics['gbp_phone_calls' . $suffix]); ?></div>
                </div>
                <div class="digispot-metric-box">
                    <div class="digispot-metric-label">Directions</div>
                    <div class="digispot-metric-value"><?php echo number_format($metrics['gbp_directions' . $suffix]); ?></div>
                </div>
                <div class="digispot-metric-box">
                    <div class="digispot-metric-label">Rating</div>
                    <div class="digispot-metric-value">
                        ⭐ <?php echo number_format($metrics['gbp_rating'], 1); ?>
                        <span style="font-size: 12px; color: #6b7280;">(<?php echo esc_html( (int) $metrics['gbp_review_count'] ); ?>)</span>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render 30-day trend mini-chart
     */
    private function render_trend_chart($post_id) {
        global $wpdb;

        $page_metric_id = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->metrics_table} WHERE post_id = %d",
            $post_id
        ));

        if (!$page_metric_id) {
            return;
        }

        $snapshots = $wpdb->get_results($wpdb->prepare(
            "SELECT clicks, metric_date
             FROM {$this->snapshots_table}
             WHERE page_metric_id = %d
             AND metric_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
             ORDER BY metric_date ASC",
            $page_metric_id
        ), ARRAY_A);

        if (empty($snapshots)) {
            return;
        }

        $max_clicks = max(array_column($snapshots, 'clicks'));
        if ($max_clicks == 0) $max_clicks = 1; // Avoid division by zero

        ?>
        <div class="digispot-perf-section">
            <div class="digispot-perf-section-title">
                <span class="digispot-perf-section-icon">📉</span>
                30-Day Trend
            </div>
            <div class="digispot-mini-chart">
                <div class="digispot-chart-bars">
                    <?php foreach ($snapshots as $snapshot): ?>
                        <?php $height = ($snapshot['clicks'] / $max_clicks) * 100; ?>
                        <div class="digispot-chart-bar"
                             style="height: <?php echo esc_attr( max(5, $height) ); ?>%;"
                             title="<?php echo esc_attr( gmdate('M d', strtotime($snapshot['metric_date'])) ); ?>: <?php echo esc_attr( $snapshot['clicks'] ); ?> clicks">
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render no data state
     */
    private function render_no_data_state() {
        ?>
        <div style="text-align: center; padding: 40px 20px; color: #6b7280;">
            <div style="font-size: 48px; margin-bottom: 15px;">📊</div>
            <h3 style="margin: 0 0 8px; color: #374151; font-size: 16px;">No Performance Data Yet</h3>
            <p style="margin: 0 0 20px; font-size: 13px;">
                Metrics will appear after the next scheduled sync.<br>
                First sync runs within 1 hour of activation.
            </p>
            <button class="button button-primary" id="digispot-manual-sync">
                🔄 Request Sync Now
            </button>
        </div>
        <?php
    }

    /**
     * Get next sync time
     */
    private function get_next_sync_time($window) {
        $hook = '';
        if ($window === 'today') $hook = 'digispot_sync_today';
        elseif ($window === '7d') $hook = 'digispot_sync_7day';
        elseif ($window === '30d') $hook = 'digispot_sync_30day';

        $timestamp = wp_next_scheduled($hook);
        if ($timestamp) {
            return human_time_diff($timestamp, current_time('timestamp')) . ' from now';
        }

        return 'Unknown';
    }
}
