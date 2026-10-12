<?php
/**
 * Google Services Dashboard Widgets
 *
 * Premium site-wide performance widgets for WordPress admin dashboard.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/google-services
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Google_Dashboard_Widgets {

    private $metrics_table;
    private $oauth;

    public function __construct() {
        global $wpdb;
        $this->metrics_table = $wpdb->prefix . 'digispot_page_metrics';
        $this->oauth = digispot_init_google_oauth();
    }

    /**
     * Which of gsc/analytics/gbp actually have a stored connection. synced_7d_at
     * is a single column any one of the three services can set, so it can't be
     * used to infer that the OTHER services are connected too — each card must
     * gate on its own service's connection status independently.
     */
    private function get_connected_services() {
        return [
            'gsc' => (bool) $this->oauth->get_connection_status('gsc'),
            'analytics' => (bool) $this->oauth->get_connection_status('analytics'),
            'gbp' => (bool) $this->oauth->get_connection_status('gbp'),
        ];
    }

    /**
     * Register all dashboard widgets
     */
    public function register_widgets() {
        // Public feed — shown on every site with the module on, connected or not.
        wp_add_dashboard_widget(
            'digispot_google_search_status',
            __('Google Search status', 'digispot-ai'),
            [$this, 'render_search_status_widget']
        );

        wp_add_dashboard_widget(
            'digispot_google_overview',
            'Google Performance Overview',
            [$this, 'render_overview_widget']
        );

        wp_add_dashboard_widget(
            'digispot_top_pages',
            'Top Performing Pages',
            [$this, 'render_top_pages_widget']
        );

        wp_add_dashboard_widget(
            'digispot_gsc_stats',
            'Search Console Insights',
            [$this, 'render_gsc_widget']
        );

        wp_add_dashboard_widget(
            'digispot_ga4_stats',
            'Analytics Summary',
            [$this, 'render_ga4_widget']
        );
    }

    /**
     * WIDGET 0: Google Search status — active incidents and recent updates from
     * Google's public feed, with this site's click change when Search Console
     * is connected.
     */
    public function render_search_status_widget() {
        $active = Digispot_Google_Incidents::active();
        $recent = array_values(array_filter(Digispot_Google_Incidents::list_since(null, 8), function ($i) use ($active) {
            return !in_array($i['id'], wp_list_pluck($active, 'id'), true);
        }));
        $recent = array_slice($recent, 0, 3);
        $kinds  = array(
            'core_update'    => __('Core update', 'digispot-ai'),
            'spam_update'    => __('Spam update', 'digispot-ai'),
            'ranking_update' => __('Ranking update', 'digispot-ai'),
            'disruption'     => __('Outage', 'digispot-ai'),
            'other'          => __('Notice', 'digispot-ai'),
        );

        // active() also returns incidents that ended in the last day: only ongoing ones count as active.
        $ongoing = count(array_filter($active, function ($i) {
            return !empty($i['ongoing']);
        }));

        $this->render_shared_styles();
        ?>
        <div class="digispot-dash">
            <p style="margin:0 0 8px;font-weight:600;color:<?php echo $ongoing ? '#b45309' : '#047857'; ?>;">
                <?php
                echo $ongoing
                    ? esc_html(sprintf(
                        /* translators: %d: number of active Google Search incidents */
                        _n('%d active Google Search incident', '%d active Google Search incidents', $ongoing, 'digispot-ai'),
                        $ongoing
                    ))
                    : esc_html__('No active Google Search incidents', 'digispot-ai');
                ?>
            </p>
            <div class="digispot-list">
                <?php foreach (array_merge($active, $recent) as $incident) : ?>
                    <?php
                    $impact = Digispot_Google_Incidents::impact_summary($incident);
                    $range  = $incident['ongoing']
                        /* translators: %s: start date */
                        ? sprintf(__('Since %s · ongoing', 'digispot-ai'), date_i18n('M j', strtotime($incident['begin_date'])))
                        : date_i18n('M j', strtotime($incident['begin_date'])) . ' – ' . date_i18n('M j', strtotime($incident['end_date']));
                    ?>
                    <div class="digispot-list-item">
                        <div class="digispot-info">
                            <div class="digispot-info-title">
                                <a href="<?php echo esc_url($incident['url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($incident['title']); ?></a>
                            </div>
                            <div class="digispot-info-meta">
                                <span class="digispot-badge"><?php echo esc_html($kinds[$incident['kind']] ?? $kinds['other']); ?></span>
                                <span><?php echo esc_html($range); ?></span>
                                <?php if (is_array($impact) && 'ok' === $impact['status'] && null !== $impact['change']['clicks_pct']) : ?>
                                    <?php $pct = (float) $impact['change']['clicks_pct']; ?>
                                    <span style="font-weight:600;color:<?php echo $pct <= -5 ? '#b91c1c' : ($pct >= 5 ? '#047857' : '#6b7280'); ?>;">
                                        <?php
                                        /* translators: %s: signed percent change in clicks, e.g. -12% */
                                        echo esc_html(sprintf(__('Your clicks %s', 'digispot-ai'), ($pct > 0 ? '+' : '') . number_format_i18n($pct, 1) . '%'));
                                        ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <p style="margin:10px 0 0;">
                <?php if (digispot_google_services_is_gsc_connected()) : ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=digispot-ai')); ?>"><?php esc_html_e('See the impact on your site', 'digispot-ai'); ?> →</a>
                <?php else : ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=digispot-ai-google-services')); ?>"><?php esc_html_e('Connect Search Console (free) to see how each update moved your traffic', 'digispot-ai'); ?> →</a>
                <?php endif; ?>
            </p>
        </div>
        <?php
    }

    /**
     * Outputs shared premium CSS and SVG Icon definitions
     */
    private function render_shared_styles() {
        static $rendered = false;
        if ($rendered) return;
        $rendered = true;
        ?>
        <?php ob_start(); ?>
            /* Premium Dashboard Styles */
            .digispot-dash {
                font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
                color: #334155;
            }
            .digispot-empty {
                background: linear-gradient(135deg, #f8fafc 0%, #f1f5f9 100%);
                border: 1px solid #e2e8f0;
                border-radius: 12px;
                padding: 40px 20px;
                text-align: center;
                box-shadow: inset 0 2px 4px rgba(255,255,255,0.5);
            }
            .digispot-empty svg {
                width: 48px;
                height: 48px;
                color: #94a3b8;
                margin: 0 auto 16px;
            }
            .digispot-empty h4 {
                font-size: 16px;
                font-weight: 600;
                color: #1e293b;
                margin: 0 0 8px;
            }
            .digispot-empty p {
                font-size: 13px;
                color: #64748b;
                margin: 0;
            }
            
            .digispot-grid {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
                gap: 16px;
                margin-bottom: 20px;
            }
            .digispot-card {
                background: #ffffff;
                border-radius: 12px;
                padding: 16px;
                border: 1px solid #e2e8f0;
                box-shadow: 0 1px 3px rgba(0,0,0,0.05), 0 1px 2px rgba(0,0,0,0.03);
                transition: transform 0.3s ease, box-shadow 0.3s ease;
                position: relative;
                overflow: hidden;
            }
            .digispot-card:hover {
                transform: translateY(-2px);
                box-shadow: 0 10px 15px -3px rgba(0,0,0,0.08), 0 4px 6px -2px rgba(0,0,0,0.04);
            }
            .digispot-card::before {
                content: '';
                position: absolute;
                top: 0; left: 0; right: 0;
                height: 3px;
            }
            .digispot-card.gsc::before { background: linear-gradient(90deg, #3b82f6, #60a5fa); }
            .digispot-card.ga4::before { background: linear-gradient(90deg, #f59e0b, #fbbf24); }
            .digispot-card.gbp::before { background: linear-gradient(90deg, #10b981, #34d399); }
            
            .digispot-card-title {
                font-size: 11px;
                font-weight: 600;
                text-transform: uppercase;
                letter-spacing: 0.05em;
                color: #64748b;
                margin-bottom: 8px;
                display: flex;
                align-items: center;
            }
            .digispot-card-title svg {
                width: 14px;
                height: 14px;
                margin-right: 6px;
                color: #94a3b8;
            }
            .digispot-card-value {
                font-size: 24px;
                font-weight: 700;
                color: #0f172a;
                line-height: 1.1;
                margin-bottom: 4px;
            }
            .digispot-card-sub {
                font-size: 11px;
                color: #64748b;
            }
            .digispot-card-sub strong { color: #475569; }

            .digispot-list {
                margin: 0;
                padding: 0;
            }
            .digispot-list-item {
                display: flex;
                align-items: center;
                padding: 12px 10px;
                border-bottom: 1px solid #f1f5f9;
                transition: background-color 0.2s ease;
                border-radius: 6px;
            }
            .digispot-list-item:last-child { border-bottom: none; }
            .digispot-list-item:hover { background-color: #f8fafc; }
            
            .digispot-rank {
                width: 28px;
                height: 28px;
                border-radius: 8px;
                background: #e2e8f0;
                color: #475569;
                display: flex;
                align-items: center;
                justify-content: center;
                font-size: 12px;
                font-weight: 700;
                margin-right: 12px;
                flex-shrink: 0;
                box-shadow: 0 1px 2px rgba(0,0,0,0.05);
            }
            .digispot-rank.r-1 { background: linear-gradient(135deg, #fbbf24, #d97706); color: white; }
            .digispot-rank.r-2 { background: linear-gradient(135deg, #94a3b8, #64748b); color: white; }
            .digispot-rank.r-3 { background: linear-gradient(135deg, #f87171, #dc2626); color: white; }
            
            .digispot-info {
                flex: 1;
                min-width: 0;
            }
            .digispot-info-title {
                font-size: 13px;
                font-weight: 600;
                color: #1e293b;
                margin-bottom: 4px;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
            }
            .digispot-info-title a { color: #1e293b; text-decoration: none; }
            .digispot-info-title a:hover { color: #3b82f6; }
            
            .digispot-info-meta {
                font-size: 11px;
                color: #64748b;
                display: flex;
                align-items: center;
                gap: 12px;
            }
            .digispot-badge {
                background: #eff6ff;
                color: #1d4ed8;
                padding: 2px 6px;
                border-radius: 4px;
                font-weight: 600;
            }
            .digispot-badge.success { background: #ecfdf5; color: #047857; }
            
            .digispot-bar-bg {
                background: #f1f5f9;
                border-radius: 4px;
                height: 6px;
                width: 100%;
                margin-top: 6px;
                overflow: hidden;
            }
            .digispot-bar-fill {
                background: linear-gradient(90deg, #3b82f6, #6366f1);
                height: 100%;
                border-radius: 4px;
            }

            .digispot-device-chart {
                display: flex;
                align-items: flex-end;
                height: 120px;
                gap: 12px;
                margin-top: 20px;
                padding-top: 20px;
                border-top: 1px solid #f1f5f9;
            }
            .digispot-device-col {
                flex: 1;
                display: flex;
                flex-direction: column;
                align-items: center;
                justify-content: flex-end;
                height: 100%;
            }
            .digispot-device-bar {
                width: 100%;
                border-radius: 6px 6px 0 0;
                display: flex;
                align-items: flex-end;
                justify-content: center;
                padding-bottom: 8px;
                color: white;
                font-weight: 600;
                font-size: 11px;
                box-shadow: 0 -2px 10px rgba(0,0,0,0.05);
                transition: height 0.5s cubic-bezier(0.4, 0, 0.2, 1);
            }
            .digispot-device-bar.m { background: linear-gradient(to top, #3b82f6, #60a5fa); }
            .digispot-device-bar.d { background: linear-gradient(to top, #8b5cf6, #a78bfa); }
            .digispot-device-bar.t { background: linear-gradient(to top, #10b981, #34d399); }
            .digispot-device-label {
                font-size: 11px;
                color: #64748b;
                margin-top: 8px;
                display: flex;
                align-items: center;
                gap: 4px;
            }
            .digispot-device-label svg { width: 14px; height: 14px; }
            
            .digispot-sync-footer {
                margin-top: 20px;
                padding-top: 12px;
                border-top: 1px solid #e2e8f0;
                font-size: 11px;
                color: #94a3b8;
                display: flex;
                align-items: center;
                justify-content: space-between;
            }
            .digispot-sync-footer svg { width: 14px; height: 14px; margin-right: 4px; vertical-align: middle; }
        <?php digispot_ai_add_inline_style( 'dashboard-widgets', ob_get_clean() ); ?>
        <?php
    }

    /**
     * Reusable Empty State Renderer
     */
    private function render_empty_state($message = "No metrics data available yet.", $sub = "Metrics will appear after the next sync.") {
        $this->render_shared_styles();
        ?>
        <div class="digispot-dash digispot-empty">
            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"></path></svg>
            <h4><?php echo esc_html($message); ?></h4>
            <p><?php echo esc_html($sub); ?></p>
        </div>
        <?php
    }

    /**
     * WIDGET 1: Site Performance Overview
     */
    public function render_overview_widget() {
        global $wpdb;

        $connected = $this->get_connected_services();

        if (!$connected['gsc'] && !$connected['analytics'] && !$connected['gbp']) {
            $this->render_empty_state("Awaiting Google Sync", "Connect your account and run a sync to see your site's performance overview.");
            return;
        }

        $summary = $wpdb->get_row(
            "SELECT
                COUNT(*) as total_pages,
                COALESCE(SUM(gsc_clicks_7d), 0) as total_clicks,
                COALESCE(SUM(gsc_impressions_7d), 0) as total_impressions,
                COALESCE(AVG(gsc_ctr_7d), 0) as avg_ctr,
                COALESCE(AVG(gsc_position_7d), 0) as avg_position,
                COALESCE(SUM(ga4_users_7d), 0) as total_users,
                COALESCE(SUM(ga4_sessions_7d), 0) as total_sessions,
                COALESCE(AVG(ga4_bounce_rate_7d), 0) as avg_bounce,
                COALESCE(SUM(ga4_conversions_7d), 0) as total_conversions,
                COALESCE(SUM(gbp_views_7d), 0) as total_gbp_views,
                COALESCE(SUM(gbp_phone_calls_7d + gbp_directions_7d + gbp_website_clicks_7d), 0) as total_gbp_actions
            FROM {$this->metrics_table}
            WHERE synced_7d_at IS NOT NULL",
            ARRAY_A
        );

        // A service can be connected but not have synced yet (first sync still
        // pending) — treat that as "no data" for that card, not a fatal state.
        if (!$summary) {
            $summary = array_fill_keys(
                ['total_pages', 'total_clicks', 'total_impressions', 'avg_ctr', 'avg_position',
                 'total_users', 'total_sessions', 'avg_bounce', 'total_conversions',
                 'total_gbp_views', 'total_gbp_actions'],
                0
            );
        }

        $this->render_shared_styles();
        ?>
        <div class="digispot-dash">
            <div class="digispot-grid">
                <?php if ($connected['gsc']): ?>
                <!-- Google Search Console -->
                <div class="digispot-card gsc">
                    <div class="digispot-card-title">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                        Search Clicks
                    </div>
                    <div class="digispot-card-value"><?php echo number_format($summary['total_clicks']); ?></div>
                    <div class="digispot-card-sub">
                        <strong><?php echo number_format($summary['total_impressions']); ?></strong> impressions
                    </div>
                </div>

                <div class="digispot-card gsc">
                    <div class="digispot-card-title">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6"></path></svg>
                        Avg Position
                    </div>
                    <div class="digispot-card-value">#<?php echo number_format($summary['avg_position'], 1); ?></div>
                    <div class="digispot-card-sub">
                        CTR: <strong><?php echo number_format($summary['avg_ctr'], 2); ?>%</strong>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($connected['analytics']): ?>
                <!-- Google Analytics -->
                <div class="digispot-card ga4">
                    <div class="digispot-card-title">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
                        Total Users
                    </div>
                    <div class="digispot-card-value"><?php echo number_format($summary['total_users']); ?></div>
                    <div class="digispot-card-sub">
                        <strong><?php echo number_format($summary['total_sessions']); ?></strong> sessions
                    </div>
                </div>

                <div class="digispot-card ga4">
                    <div class="digispot-card-title">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                        Conversions
                    </div>
                    <div class="digispot-card-value"><?php echo number_format($summary['total_conversions']); ?></div>
                    <div class="digispot-card-sub">
                        Bounce: <strong><?php echo number_format($summary['avg_bounce'], 1); ?>%</strong>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($connected['gbp']): ?>
                <!-- Google Business Profile -->
                <div class="digispot-card gbp">
                    <div class="digispot-card-title">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"></path></svg>
                        Profile Views
                    </div>
                    <div class="digispot-card-value"><?php echo number_format($summary['total_gbp_views']); ?></div>
                    <div class="digispot-card-sub">
                        <strong><?php echo number_format($summary['total_gbp_actions']); ?></strong> actions
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <?php
            $last_sync = $wpdb->get_var("SELECT MAX(synced_7d_at) FROM {$this->metrics_table}");
            ?>
            <div class="digispot-sync-footer">
                <div>
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    Tracking <?php echo number_format($summary['total_pages']); ?> pages
                </div>
                <div>
                    Updated <?php echo esc_html( $last_sync ? human_time_diff(strtotime($last_sync), current_time('timestamp')) . ' ago' : 'Never' ); ?>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * WIDGET 2: Top Performing Pages
     */
    public function render_top_pages_widget() {
        global $wpdb;

        $top_pages = $wpdb->get_results(
            "SELECT
                post_id,
                url,
                gsc_clicks_7d,
                gsc_position_7d,
                ga4_sessions_7d
            FROM {$this->metrics_table}
            WHERE gsc_clicks_7d > 0
            ORDER BY gsc_clicks_7d DESC
            LIMIT 10",
            ARRAY_A
        );

        if (empty($top_pages)) {
            $this->render_empty_state("No Pages Ranked Yet", "It takes time for Search Console data to populate.");
            return;
        }

        $this->render_shared_styles();
        ?>
        <div class="digispot-dash">
            <div class="digispot-list">
                <?php foreach ($top_pages as $index => $page): ?>
                    <?php
                    $rank_class = '';
                    if ($index === 0) $rank_class = 'r-1';
                    elseif ($index === 1) $rank_class = 'r-2';
                    elseif ($index === 2) $rank_class = 'r-3';

                    $title = $page['post_id'] ? get_the_title($page['post_id']) : basename($page['url']);
                    $edit_link = $page['post_id'] ? get_edit_post_link($page['post_id']) : $page['url'];
                    ?>
                    <div class="digispot-list-item">
                        <div class="digispot-rank <?php echo esc_attr( $rank_class ); ?>">
                            <?php echo esc_html( $index + 1 ); ?>
                        </div>
                        <div class="digispot-info">
                            <div class="digispot-info-title">
                                <a href="<?php echo esc_url($edit_link); ?>" title="<?php echo esc_attr($title); ?>">
                                    <?php echo esc_html($title); ?>
                                </a>
                            </div>
                            <div class="digispot-info-meta">
                                <span class="digispot-badge">
                                    <?php echo number_format($page['gsc_clicks_7d']); ?> clicks
                                </span>
                                <span>
                                    <svg style="width:12px;height:12px;vertical-align:text-bottom;margin-right:2px;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                                    <?php echo number_format($page['ga4_sessions_7d']); ?>
                                </span>
                                <span style="color: #059669; font-weight: 500;">
                                    Pos #<?php echo number_format($page['gsc_position_7d'], 1); ?>
                                </span>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php
    }

    /**
     * WIDGET 3: Search Console Insights
     */
    public function render_gsc_widget() {
        global $wpdb;

        // Get top keywords
        $pages_with_keywords = $wpdb->get_results(
            "SELECT gsc_top_keywords
             FROM {$this->metrics_table}
             WHERE gsc_top_keywords IS NOT NULL
             AND gsc_clicks_7d > 0
             ORDER BY gsc_clicks_7d DESC
             LIMIT 50",
            ARRAY_A
        );

        $all_keywords = [];
        foreach ($pages_with_keywords as $page) {
            $keywords = json_decode($page['gsc_top_keywords'], true);
            if ($keywords) {
                foreach ($keywords as $kw) {
                    $query = $kw['query'];
                    if (!isset($all_keywords[$query])) {
                        $all_keywords[$query] = ['query' => $query, 'clicks' => 0, 'position' => 0, 'count' => 0];
                    }
                    $all_keywords[$query]['clicks'] += $kw['clicks'];
                    $all_keywords[$query]['position'] += $kw['position'];
                    $all_keywords[$query]['count']++;
                }
            }
        }

        foreach ($all_keywords as &$kw) {
            $kw['position'] = $kw['count'] > 0 ? $kw['position'] / $kw['count'] : 0;
        }
        usort($all_keywords, function($a, $b) {
            return $b['clicks'] - $a['clicks'];
        });
        $top_keywords = array_slice($all_keywords, 0, 8);

        // Get device breakdown
        $device_stats = $wpdb->get_row(
            "SELECT
                SUM(gsc_clicks_mobile_7d) as mobile,
                SUM(gsc_clicks_desktop_7d) as desktop,
                SUM(gsc_clicks_tablet_7d) as tablet
             FROM {$this->metrics_table}
             WHERE gsc_clicks_7d > 0",
            ARRAY_A
        );

        if (empty($top_keywords) && (!$device_stats || $device_stats['mobile'] == 0)) {
            $this->render_empty_state("No Search Console Insights", "Insights will populate once search traffic is detected.");
            return;
        }

        $this->render_shared_styles();
        ?>
        <div class="digispot-dash">
            <?php if (!empty($top_keywords)): ?>
                <h4 style="margin: 0 0 12px; font-size: 13px; color: #475569; font-weight: 600;">Top Search Queries</h4>
                <div class="digispot-list">
                    <?php foreach ($top_keywords as $kw): ?>
                        <div class="digispot-list-item" style="padding: 8px 10px;">
                            <div class="digispot-info-title" style="flex: 1;">
                                <?php echo esc_html($kw['query']); ?>
                            </div>
                            <div class="digispot-info-meta">
                                <span class="digispot-badge"><?php echo number_format($kw['clicks']); ?></span>
                                <span style="color: #64748b;">Pos #<?php echo number_format($kw['position'], 1); ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($device_stats && ($device_stats['mobile'] > 0 || $device_stats['desktop'] > 0)): ?>
                <div class="digispot-device-chart">
                    <?php
                    $total = $device_stats['mobile'] + $device_stats['desktop'] + $device_stats['tablet'];
                    $mobile_pct = $total > 0 ? ($device_stats['mobile'] / $total) * 100 : 0;
                    $desktop_pct = $total > 0 ? ($device_stats['desktop'] / $total) * 100 : 0;
                    $tablet_pct = $total > 0 ? ($device_stats['tablet'] / $total) * 100 : 0;
                    ?>
                    <div class="digispot-device-col">
                        <div class="digispot-device-bar m" style="height: <?php echo esc_attr( max(15, $mobile_pct) ); ?>%;">
                            <?php echo number_format($device_stats['mobile']); ?>
                        </div>
                        <div class="digispot-device-label">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z"></path></svg>
                            <?php echo number_format($mobile_pct, 1); ?>%
                        </div>
                    </div>
                    <div class="digispot-device-col">
                        <div class="digispot-device-bar d" style="height: <?php echo esc_attr( max(15, $desktop_pct) ); ?>%;">
                            <?php echo number_format($device_stats['desktop']); ?>
                        </div>
                        <div class="digispot-device-label">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path></svg>
                            <?php echo number_format($desktop_pct, 1); ?>%
                        </div>
                    </div>
                    <?php if ($device_stats['tablet'] > 0): ?>
                    <div class="digispot-device-col">
                        <div class="digispot-device-bar t" style="height: <?php echo esc_attr( max(15, $tablet_pct) ); ?>%;">
                            <?php echo number_format($device_stats['tablet']); ?>
                        </div>
                        <div class="digispot-device-label">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z"></path></svg>
                            <?php echo number_format($tablet_pct, 1); ?>%
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * WIDGET 4: Analytics Summary
     */
    public function render_ga4_widget() {
        global $wpdb;

        $pages_with_sources = $wpdb->get_results(
            "SELECT ga4_top_sources
             FROM {$this->metrics_table}
             WHERE ga4_top_sources IS NOT NULL
             AND ga4_sessions_7d > 0
             ORDER BY ga4_sessions_7d DESC
             LIMIT 100",
            ARRAY_A
        );

        $all_sources = [];
        foreach ($pages_with_sources as $page) {
            $sources = json_decode($page['ga4_top_sources'], true);
            if ($sources) {
                foreach ($sources as $src) {
                    $source = $src['source'];
                    if (!isset($all_sources[$source])) {
                        $all_sources[$source] = ['source' => $source, 'sessions' => 0];
                    }
                    $all_sources[$source]['sessions'] += $src['sessions'] ?? 0;
                }
            }
        }

        usort($all_sources, function($a, $b) {
            return $b['sessions'] - $a['sessions'];
        });
        $top_sources = array_slice($all_sources, 0, 5);

        $conversion_pages = $wpdb->get_results(
            "SELECT post_id, url, ga4_conversions_7d, ga4_sessions_7d
             FROM {$this->metrics_table}
             WHERE ga4_conversions_7d > 0
             ORDER BY ga4_conversions_7d DESC
             LIMIT 5",
            ARRAY_A
        );

        if (empty($top_sources) && empty($conversion_pages)) {
            $this->render_empty_state("No Analytics Data", "Analytics data will appear here once traffic is measured.");
            return;
        }

        $this->render_shared_styles();
        ?>
        <div class="digispot-dash">
            <?php if (!empty($top_sources)): ?>
                <h4 style="margin: 0 0 12px; font-size: 13px; color: #475569; font-weight: 600;">Traffic Sources</h4>
                <?php
                $max_sessions = $top_sources[0]['sessions'];
                foreach ($top_sources as $source):
                    $width = ($source['sessions'] / $max_sessions) * 100;
                ?>
                    <div style="margin-bottom: 12px;">
                        <div style="display: flex; justify-content: space-between; font-size: 12px; margin-bottom: 4px;">
                            <span style="font-weight: 600; color: #1e293b;"><?php echo esc_html($source['source']); ?></span>
                            <span style="color: #64748b;"><?php echo number_format($source['sessions']); ?> sessions</span>
                        </div>
                        <div class="digispot-bar-bg">
                            <div class="digispot-bar-fill" style="width: <?php echo esc_attr( (float) $width ); ?>%;"></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <?php if (!empty($conversion_pages)): ?>
                <h4 style="margin: 24px 0 12px; font-size: 13px; color: #475569; font-weight: 600;">Top Converting Pages</h4>
                <div class="digispot-list">
                    <?php foreach ($conversion_pages as $page): ?>
                        <?php
                        $title = $page['post_id'] ? get_the_title($page['post_id']) : basename($page['url']);
                        $conv_rate = $page['ga4_sessions_7d'] > 0 ? ($page['ga4_conversions_7d'] / $page['ga4_sessions_7d']) * 100 : 0;
                        ?>
                        <div class="digispot-list-item" style="padding: 8px 10px;">
                            <div class="digispot-info-title" style="flex: 1;">
                                <?php echo esc_html($title); ?>
                            </div>
                            <div class="digispot-info-meta">
                                <span class="digispot-badge success">
                                    <svg style="width:12px;height:12px;vertical-align:text-bottom;margin-right:2px;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                    <?php echo esc_html( $page['ga4_conversions_7d'] ); ?>
                                </span>
                                <span><?php echo number_format($conv_rate, 1); ?>% rate</span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }
}
