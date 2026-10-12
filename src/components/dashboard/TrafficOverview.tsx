import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowDown, ArrowUp, BarChart3, Search, Sparkles, TrendingUp, KeyRound, Globe, ArrowRight } from 'lucide-react';
import { isGoogleMetricsReady } from '../../lib/googleMetricsReady';
import {
  getAnalyticsInsights,
  getConnectionStatus,
  getGscSummary,
  getGSCTrends,
  type AnalyticsInsights,
  type GscSummaryResponse,
  type GSCTrendData,
} from '../../api/googleApi';
import { Skeleton } from '../ui/skeleton';
import { DashboardCard } from './DashboardCard';
import MiniSparkline from './MiniSparkline';
import { formatCompact, formatPercent, formatPosition, percentChange } from './format';
import { __, _x, sprintf } from '@wordpress/i18n';
import { usePeriod } from '../../context/PeriodContext';
import { interpolate } from '../../lib/i18n';

export default function TrafficOverview() {
  const { period, days } = usePeriod();
  const [gscReady, setGscReady] = useState(false);
  const [gaReady, setGaReady] = useState(false);
  const [loading, setLoading] = useState(true);
  const [summary, setSummary] = useState<GscSummaryResponse | null>(null);
  const [trends, setTrends] = useState<GSCTrendData[]>([]);
  const [analytics, setAnalytics] = useState<AnalyticsInsights | null>(null);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const [gscStatus, gaStatus] = await Promise.all([
          getConnectionStatus('gsc').catch(() => null),
          getConnectionStatus('analytics').catch(() => null),
        ]);
        if (cancelled) return;
        const gsc = isGoogleMetricsReady(gscStatus);
        const ga = isGoogleMetricsReady(gaStatus);
        setGscReady(gsc);
        setGaReady(ga);

        const jobs: Promise<void>[] = [];
        if (gsc) {
          jobs.push(
            Promise.all([getGscSummary(period), getGSCTrends(days).catch(() => ({ trends: [] as GSCTrendData[] }))]).then(
              ([sum, trend]) => {
                if (!cancelled) {
                  setSummary(sum);
                  setTrends(trend.trends || []);
                }
              }
            )
          );
        }
        if (ga) {
          jobs.push(
            getAnalyticsInsights(period).then((insights) => {
              if (!cancelled) setAnalytics(insights);
            })
          );
        }
        await Promise.all(jobs);
      } catch {
        /* empty */
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [period, days]);

  const clicks = trends.map((t) => t.total_clicks);
  const current = summary?.current;
  const channels = (analytics?.traffic_channels?.channels || []).slice(0, 3);

  return (
    <DashboardCard
      title={sprintf(_x('Traffic & Search Performance · %s days', '%s: number of days', 'digispot-ai'), days)}
      icon={<TrendingUp size={14} />}
      actionLabel={__('Performance Hub', 'digispot-ai')}
      actionTo="/performance"
    >
      {loading ? (
        <div className="grid grid-cols-2 lg:grid-cols-4 gap-2.5">
          {Array.from({ length: 4 }).map((_, i) => (
            <Skeleton key={i} className="h-20 w-full rounded-xl" />
          ))}
        </div>
      ) : !gscReady && !gaReady ? (
        <div className="relative overflow-hidden rounded-xl border border-blue-200/80 bg-gradient-to-br from-blue-50/60 via-white to-indigo-50/40 p-4 transition-all">
          <div className="flex flex-col md:flex-row md:items-center justify-between gap-4">
            <div className="space-y-1.5 max-w-xl">
              <div className="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-blue-100/80 text-blue-700 text-2xs font-semibold border border-blue-200/60">
                <Sparkles size={11} /> {__('Google Services Integration', 'digispot-ai')}
              </div>
              <h3 className="text-sm font-bold text-gray-900">
                {__('Unlock Live Google Search Console & Analytics', 'digispot-ai')}
              </h3>
              <p className="text-xs text-gray-600 leading-relaxed">
                {__('Connect your verified Google property to track real-time clicks, search impressions, organic keyword rankings, and GA4 engagement directly in WordPress.', 'digispot-ai')}
              </p>
              <div className="flex flex-wrap items-center gap-2 pt-1 text-2xs text-gray-600">
                <span className="inline-flex items-center gap-1 bg-white border border-gray-200 px-2 py-0.5 rounded-md shadow-2xs font-medium">
                  <Search size={11} className="text-brand-500" /> {__('Search Console', 'digispot-ai')}
                </span>
                <span className="inline-flex items-center gap-1 bg-white border border-gray-200 px-2 py-0.5 rounded-md shadow-2xs font-medium">
                  <BarChart3 size={11} className="text-amber-500" /> {__('GA4 Metrics', 'digispot-ai')}
                </span>
                <span className="inline-flex items-center gap-1 bg-white border border-gray-200 px-2 py-0.5 rounded-md shadow-2xs font-medium">
                  <KeyRound size={11} className="text-emerald-500" /> {__('Keyword Rankings', 'digispot-ai')}
                </span>
                <span className="inline-flex items-center gap-1 bg-white border border-gray-200 px-2 py-0.5 rounded-md shadow-2xs font-medium">
                  <Globe size={11} className="text-indigo-500" /> {__('CTR Optimization', 'digispot-ai')}
                </span>
              </div>
            </div>

            <div className="shrink-0 flex items-center">
              <Link
                to="/performance"
                className="inline-flex items-center gap-1.5 px-4 py-2 text-xs font-semibold rounded-lg bg-blue-600 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs text-white shadow-xs hover:shadow-md transition-all duration-150 hover:scale-[1.02] active:scale-[0.98] group"
              >
                <span>{__('Connect Google Account', 'digispot-ai')}</span>
                <ArrowRight size={13} className="group-hover:translate-x-0.5 transition-transform" />
              </Link>
            </div>
          </div>
        </div>
      ) : (
        <div className="space-y-3">
          {gscReady && current && (
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
              <Kpi
                label={__('Total Clicks', 'digispot-ai')}
                value={formatCompact(current.total_clicks)}
                delta={percentChange(summary?.deltas?.delta_clicks ?? 0, current.total_clicks ?? 0)}
                spark={clicks}
              />
              <Kpi
                label={__('Total Impressions', 'digispot-ai')}
                value={formatCompact(current.total_impressions)}
                delta={percentChange(summary?.deltas?.delta_impressions ?? 0, current.total_impressions ?? 0)}
              />
              <Kpi
                label={__('Average CTR', 'digispot-ai')}
                value={formatPercent(current.avg_ctr, 2)}
                delta={summary?.deltas?.delta_ctr ?? 0}
                deltaIsPoints
              />
              <Kpi
                label={__('Average Position', 'digispot-ai')}
                value={formatPosition(current.avg_position)}
                delta={summary?.deltas?.delta_position ?? 0}
                invertDelta
              />
            </div>
          )}
          {gscReady && !current && (
            <div className="p-3 bg-blue-50/60 border border-blue-100 rounded-xl flex items-center justify-between">
              <p className="text-xs text-brand-900">
                {interpolate(__('<span>Search Console connected.</span> Data will populate after the initial sync completes.', 'digispot-ai'), { span: (c) => <span className="font-semibold">{c}</span> })}
              </p>
              <Link to="/performance" className="text-xs font-semibold text-blue-700 hover:underline">
                {__('View Sync Status', 'digispot-ai')}
              </Link>
            </div>
          )}
          {gaReady && analytics && (
            <div className="flex flex-wrap items-center gap-x-4 gap-y-1.5 pt-2 border-t border-gray-100">
              <span className="inline-flex items-center gap-1 text-2xs font-bold text-gray-500 uppercase tracking-wider">
                <BarChart3 size={12} className="text-amber-500" /> {__('GA4 Insights', 'digispot-ai')}
              </span>
              <MiniStat label={__('Sessions', 'digispot-ai')} value={formatCompact(analytics.summary.total_sessions)} />
              <MiniStat label={__('Pageviews', 'digispot-ai')} value={formatCompact(analytics.summary.total_pageviews)} />
              <MiniStat label={__('Bounce Rate', 'digispot-ai')} value={formatPercent(analytics.summary.avg_bounce_rate)} />
              {channels.map((ch) => (
                <span key={ch.channel} className="text-2xs text-gray-500 tabular-nums bg-gray-50 px-2 py-0.5 rounded border border-gray-100">
                  {ch.channel.replace(/_/g, ' ')}: <strong className="text-gray-700">{formatCompact(ch.sessions)}</strong>
                </span>
              ))}
              <Link to="/performance?tab=analytics" className="ml-auto text-2xs font-semibold text-blue-600 hover:text-blue-800">
                {__('Full Analytics →', 'digispot-ai')}
              </Link>
            </div>
          )}
          {gaReady && !analytics && (
            <p className="text-2xs text-gray-500">
              {interpolate(__('Google Analytics is connected. <link>Check sync details</link>', 'digispot-ai'), { link: (c) => <Link to="/performance?tab=analytics" className="font-semibold text-blue-600 hover:underline">{c}</Link> })}
            </p>
          )}
          {!gscReady && gaReady && (
            <p className="text-2xs text-gray-500">
              {interpolate(__('Search Console is not connected. <link>Connect GSC</link> to track keyword clicks and rankings.', 'digispot-ai'), { link: (c) => <Link to="/performance" className="font-semibold text-blue-600 hover:underline">{c}</Link> })}
            </p>
          )}
        </div>
      )}
    </DashboardCard>
  );
}

function Kpi({
  label,
  value,
  delta,
  spark,
  invertDelta,
  deltaIsPoints,
}: {
  label: string;
  value: string;
  delta: number;
  spark?: number[];
  invertDelta?: boolean;
  deltaIsPoints?: boolean;
}) {
  const improved = invertDelta ? delta < 0 : delta > 0;
  const worse = invertDelta ? delta > 0 : delta < 0;
  const showDelta = Math.abs(delta) >= 0.05;

  return (
    <Link
      to="/performance"
      className="group rounded-xl border border-gray-100 bg-gradient-to-b from-gray-50/80 to-gray-50/30 hover:to-blue-50/30 hover:border-blue-200 p-2.5 min-w-0 transition-all duration-150 shadow-2xs hover:shadow-xs"
    >
      <p className="text-2xs font-medium text-gray-500 group-hover:text-blue-600 truncate transition-colors">{label}</p>
      <p className="text-base font-bold text-gray-900 tabular-nums leading-tight mt-0.5">{value}</p>
      {showDelta ? (
        <div className="mt-1 flex items-center gap-0.5">
          <span
            className={`text-2xs font-semibold inline-flex items-center gap-0.5 px-1.5 py-0.2 rounded-full ${
              improved ? 'bg-emerald-50 text-emerald-700' : worse ? 'bg-rose-50 text-rose-700' : 'bg-gray-100 text-gray-600'
            }`}
          >
            {improved ? <ArrowUp size={10} /> : <ArrowDown size={10} />}
            {Math.abs(delta).toFixed(1)}
            {deltaIsPoints ? ' pts' : '%'}
          </span>
          <span className="text-3xs text-gray-400 ml-1">{__('vs prev', 'digispot-ai')}</span>
        </div>
      ) : spark && spark.length > 1 ? (
        <MiniSparkline values={spark} className="mt-1 h-4" />
      ) : (
        <p className="text-2xs text-gray-400 mt-1">{__('vs prior period', 'digispot-ai')}</p>
      )}
    </Link>
  );
}

function MiniStat({ label, value }: { label: string; value: string }) {
  return (
    <span className="text-xs text-gray-800">
      <span className="text-gray-500">{label}: </span>
      <strong className="font-semibold tabular-nums text-gray-900">{value}</strong>
    </span>
  );
}
