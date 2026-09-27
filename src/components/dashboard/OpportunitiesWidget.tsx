import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Target, TrendingUp, ArrowRight, Sparkles } from 'lucide-react';
import {
  getConnectionStatus,
  getGSCLowHangingFruit,
  type LowHangingFruitOpportunity,
} from '../../api/googleApi';
import { isGoogleMetricsReady } from '../../lib/googleMetricsReady';
import { Skeleton } from '../ui/skeleton';
import { DashboardCard, WidgetEmpty } from './DashboardCard';
import { formatCompact, formatPosition } from './format';

export default function OpportunitiesWidget() {
  const [connected, setConnected] = useState(false);
  const [loading, setLoading] = useState(true);
  const [items, setItems] = useState<LowHangingFruitOpportunity[]>([]);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const status = await getConnectionStatus('gsc');
        if (cancelled) return;
        const ok = isGoogleMetricsReady(status);
        setConnected(ok);
        if (ok) {
          const res = await getGSCLowHangingFruit(5, '30d');
          if (!cancelled) setItems(res.opportunities || []);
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

  return (
    <DashboardCard
      title="High-Impact Click Opportunities"
      icon={<Target size={15} />}
      actionLabel={connected ? "All insights" : undefined}
      actionTo="/performance"
    >
      {loading ? (
        <div className="space-y-2">
          {Array.from({ length: 4 }).map((_, i) => (
            <Skeleton key={i} className="h-10 w-full rounded-lg" />
          ))}
        </div>
      ) : !connected ? (
        <div className="relative min-h-[200px] flex flex-col justify-center items-center overflow-hidden rounded-xl border border-emerald-100/80 p-4 bg-gradient-to-b from-emerald-50/30 via-white to-gray-50/40">
          {/* Subtle blurred data preview in background */}
          <div className="absolute inset-0 p-3 space-y-2 opacity-20 blur-[1px] select-none pointer-events-none">
            <div className="p-2 rounded-lg bg-gray-50 border border-gray-200 flex items-center justify-between">
              <div>
                <p className="text-xs font-medium text-gray-800">Essential Guide to Search Engine Optimization</p>
                <p className="text-3xs text-gray-500">Pos #4.2 · 4.8k impr</p>
              </div>
              <span className="text-2xs font-semibold text-emerald-600 bg-emerald-50 px-2 py-0.5 rounded border border-emerald-100">
                +420 clicks
              </span>
            </div>
            <div className="p-2 rounded-lg bg-gray-50 border border-gray-200 flex items-center justify-between">
              <div>
                <p className="text-xs font-medium text-gray-800">Landing Page Conversion Strategies</p>
                <p className="text-3xs text-gray-500">Pos #5.1 · 3.4k impr</p>
              </div>
              <span className="text-2xs font-semibold text-emerald-600 bg-emerald-50 px-2 py-0.5 rounded border border-emerald-100">
                +280 clicks
              </span>
            </div>
          </div>

          {/* Frosted gradient mask */}
          <div className="absolute inset-0 bg-gradient-to-b from-white/80 via-white/92 to-white/98" />

          {/* Elevated foreground showcase */}
          <div className="relative z-10 flex flex-col items-center text-center max-w-sm">
            <div className="w-9 h-9 rounded-xl bg-emerald-50 border border-emerald-200/80 flex items-center justify-center text-emerald-600 shadow-2xs mb-2">
              <Target className="w-4 h-4" />
            </div>
            <h4 className="text-xs sm:text-sm font-bold text-gray-900 tracking-tight">
              Discover Low-Hanging Fruit
            </h4>
            <p className="text-2xs text-gray-500 mt-1 leading-relaxed">
              Identify pages with high impressions ready for CTR improvements
            </p>

            <Link
              to="/performance"
              className="mt-3 inline-flex items-center gap-1.5 px-4 py-1.5 text-xs font-semibold rounded-lg bg-blue-600 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs text-white shadow-xs hover:shadow-md transition-all duration-150 hover:scale-[1.02] active:scale-[0.98] group"
            >
              <span>Connect Search Console</span>
              <ArrowRight size={12} className="group-hover:translate-x-0.5 transition-transform" />
            </Link>
          </div>
        </div>
      ) : items.length === 0 ? (
        <WidgetEmpty
          icon={<Target size={20} />}
          title="No opportunities flagged yet"
          body="Pages with high impressions and room for CTR gain will appear here once more query data is accumulated."
        />
      ) : (
        <ul className="space-y-2">
          {items.map((item) => (
            <li
              key={`${item.post_id}-${item.url}`}
              className="p-2 rounded-lg border border-gray-100 bg-gray-50/60 hover:bg-blue-50/50 hover:border-blue-200 transition-all duration-150"
            >
              <div className="flex items-center justify-between gap-2">
                <Link
                  to={item.post_id ? `/seo-audit/${item.post_id}` : '/performance'}
                  className="font-semibold text-xs text-gray-900 hover:text-blue-600 line-clamp-1 flex-1"
                >
                  {item.title || item.url}
                </Link>
                {item.potential_gain > 0 && (
                  <span className="shrink-0 text-3xs font-bold text-emerald-700 bg-emerald-100/80 px-1.5 py-0.5 rounded">
                    +{formatCompact(item.potential_gain)} clks
                  </span>
                )}
              </div>
              <div className="text-2xs text-gray-500 mt-1 tabular-nums flex items-center justify-between gap-2">
                <span>
                  Position <strong>#{formatPosition(item.position)}</strong> · {formatCompact(item.impressions)} impressions
                </span>
                <Link
                  to={item.post_id ? `/seo-audit/${item.post_id}` : '/performance'}
                  className="shrink-0 font-semibold text-blue-600 hover:text-blue-800 text-3xs"
                >
                  Optimize →
                </Link>
              </div>
            </li>
          ))}
        </ul>
      )}
    </DashboardCard>
  );
}
