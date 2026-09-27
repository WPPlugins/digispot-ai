import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowDown, ArrowUp, Eye, MousePointerClick, Search, TrendingUp } from 'lucide-react';
import { isGoogleMetricsReady } from '../../lib/googleMetricsReady';
import {
  getConnectionStatus,
  getGscSummary,
  getGSCTrends,
  type GscSummaryResponse,
  type GSCTrendData,
} from '../../api/googleApi';
import { Skeleton } from '../ui/skeleton';
import { DashboardCard, WidgetEmpty } from './DashboardCard';
import MiniSparkline from './MiniSparkline';
import { formatCompact, formatPercent, formatPosition, percentChange } from './format';

export default function SearchPerformanceStrip() {
  const [connected, setConnected] = useState(false);
  const [loading, setLoading] = useState(true);
  const [summary, setSummary] = useState<GscSummaryResponse | null>(null);
  const [trends, setTrends] = useState<GSCTrendData[]>([]);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const status = await getConnectionStatus('gsc');
        if (cancelled) return;
        const ready = isGoogleMetricsReady(status);
        setConnected(ready);
        if (ready) {
          const [sum, trend] = await Promise.all([
            getGscSummary('30d'),
            getGSCTrends(30).catch(() => ({ trends: [] as GSCTrendData[] })),
          ]);
          if (cancelled) return;
          setSummary(sum);
          setTrends(trend.trends || []);
        }
      } catch {
        /* empty state handles it */
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  const clicks = trends.map((t) => t.total_clicks);
  const current = summary?.current;

  return (
    <DashboardCard
      title="Search Console · 30 days"
      icon={<Search size={16} />}
      actionLabel="Open Performance"
      actionTo="/performance"
    >
      {loading ? (
        <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
          {Array.from({ length: 4 }).map((_, i) => (
            <Skeleton key={i} className="h-24 w-full" />
          ))}
        </div>
      ) : !connected ? (
        <WidgetEmpty
          title="No search data yet"
          body="Connect Search Console for this WordPress site under Performance. Numbers show here after a matching property is selected and synced."
          ctaLabel="Open Performance"
          ctaTo="/performance"
        />
      ) : (
        <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
          <Kpi
            label="Clicks"
            value={formatCompact(current?.total_clicks)}
            delta={percentChange(summary?.deltas?.delta_clicks ?? 0, current?.total_clicks ?? 0)}
            icon={<MousePointerClick size={14} className="text-brand-500" />}
            spark={clicks}
          />
          <Kpi
            label="Impressions"
            value={formatCompact(current?.total_impressions)}
            delta={percentChange(summary?.deltas?.delta_impressions ?? 0, current?.total_impressions ?? 0)}
            icon={<Eye size={14} className="text-indigo-500" />}
          />
          <Kpi
            label="Avg. CTR"
            value={formatPercent(current?.avg_ctr, 2)}
            delta={summary?.deltas?.delta_ctr ?? 0}
            icon={<TrendingUp size={14} className="text-purple-500" />}
            deltaIsPoints
          />
          <Kpi
            label="Avg. position"
            value={formatPosition(current?.avg_position)}
            delta={summary?.deltas?.delta_position ?? 0}
            invertDelta
            icon={<Search size={14} className="text-emerald-600" />}
          />
        </div>
      )}
    </DashboardCard>
  );
}

function Kpi({
  label,
  value,
  delta,
  icon,
  spark,
  invertDelta,
  deltaIsPoints,
}: {
  label: string;
  value: string;
  delta: number;
  icon: React.ReactNode;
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
      className="rounded-lg border border-gray-100 bg-gray-50/60 px-3 py-2.5 hover:border-gray-200 hover:bg-white transition-colors"
    >
      <div className="flex items-center justify-between mb-1">
        <span className="text-2xs font-semibold uppercase tracking-wide text-gray-500">{label}</span>
        {icon}
      </div>
      <p className="text-xl font-bold text-gray-900 tabular-nums leading-tight">{value}</p>
      {showDelta ? (
        <p
          className={`mt-1 text-xs font-medium flex items-center gap-0.5 ${
            improved ? 'text-emerald-600' : worse ? 'text-red-600' : 'text-gray-500'
          }`}
        >
          {improved ? <ArrowUp size={11} /> : <ArrowDown size={11} />}
          {Math.abs(delta).toFixed(1)}
          {deltaIsPoints ? ' pts' : '%'} vs prior
        </p>
      ) : (
        <p className="mt-1 text-xs text-gray-400">vs previous 30 days</p>
      )}
      {spark && spark.length > 1 && <MiniSparkline values={spark} className="mt-1.5" />}
    </Link>
  );
}
