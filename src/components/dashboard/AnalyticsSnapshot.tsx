import React, { useEffect, useState } from 'react';
import { BarChart3 } from 'lucide-react';
import { getAnalyticsInsights, getConnectionStatus, type AnalyticsInsights } from '../../api/googleApi';
import { isGoogleMetricsReady } from '../../lib/googleMetricsReady';
import { Skeleton } from '../ui/skeleton';
import { DashboardCard, WidgetEmpty } from './DashboardCard';
import MiniSparkline from './MiniSparkline';
import { formatCompact, formatPercent } from './format';

export default function AnalyticsSnapshot() {
  const [connected, setConnected] = useState(false);
  const [loading, setLoading] = useState(true);
  const [data, setData] = useState<AnalyticsInsights | null>(null);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const status = await getConnectionStatus('analytics');
        if (cancelled) return;
        const ok = isGoogleMetricsReady(status);
        setConnected(ok);
        if (ok) {
          const insights = await getAnalyticsInsights('30d');
          if (!cancelled) setData(insights);
        }
      } catch {
        /* empty */
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  const channels = (data?.traffic_channels?.channels || []).slice(0, 4);
  const trend = (data?.trend || []).map((p) => p.sessions);

  return (
    <DashboardCard
      title="Analytics · 30 days"
      icon={<BarChart3 size={16} />}
      actionLabel="Open Analytics"
      actionTo="/performance?tab=analytics"
    >
      {loading ? (
        <div className="space-y-2">
          <Skeleton className="h-8 w-24" />
          <Skeleton className="h-16 w-full" />
        </div>
      ) : !connected ? (
        <WidgetEmpty
          title="No Analytics data yet"
          body="Connect Analytics for this WordPress site under Performance. Sessions show here after a matching property is selected and synced."
          ctaLabel="Open Performance"
          ctaTo="/performance?tab=analytics"
        />
      ) : !data ? (
        <WidgetEmpty
          title="Waiting for the first sync"
          body="Analytics is connected. Sessions will appear after data finishes syncing."
          ctaLabel="Check sync"
          ctaTo="/performance?tab=analytics"
        />
      ) : (
        <div>
          <div className="grid grid-cols-3 gap-2 mb-3">
            <MiniStat label="Sessions" value={formatCompact(data.summary.total_sessions)} />
            <MiniStat label="Pageviews" value={formatCompact(data.summary.total_pageviews)} />
            <MiniStat label="Bounce" value={formatPercent(data.summary.avg_bounce_rate)} />
          </div>
          {trend.length > 1 && <MiniSparkline values={trend} color="#ea580c" />}
          {channels.length > 0 && (
            <ul className="mt-3 space-y-1.5">
              {channels.map((ch) => (
                <li key={ch.channel} className="flex items-center gap-2 text-xs">
                  <span className="w-24 truncate text-gray-600 capitalize">{ch.channel.replace(/_/g, ' ')}</span>
                  <div className="flex-1 h-1.5 rounded-full bg-gray-100 overflow-hidden">
                    <div
                      className="h-full rounded-full bg-orange-400"
                      style={{ width: `${Math.min(100, ch.percentage || 0)}%` }}
                    />
                  </div>
                  <span className="tabular-nums text-gray-800 w-10 text-right">{formatCompact(ch.sessions)}</span>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </DashboardCard>
  );
}

function MiniStat({ label, value }: { label: string; value: string }) {
  return (
    <div>
      <p className="text-2xs uppercase tracking-wide text-gray-500">{label}</p>
      <p className="text-base font-bold text-gray-900 tabular-nums">{value}</p>
    </div>
  );
}
