import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Target, ArrowRight, Sparkles } from 'lucide-react';
import { getConnectionStatus, getGSCOpportunityScore, type OpportunityScoreRow } from '../../api/googleApi';
import { isGoogleMetricsReady } from '../../lib/googleMetricsReady';
import { getCloudStatus } from '../../api/cloudAPI';
import { Skeleton } from '../ui/skeleton';
import { DashboardCard, WidgetEmpty } from './DashboardCard';
import { formatCompact } from './format';
import { __, _x, sprintf } from '@wordpress/i18n';
import { usePeriod } from '../../context/PeriodContext';
import { interpolate, valueLabel } from '../../lib/i18n';

/**
 * "What to fix first": striking-distance queries ranked by the clicks a
 * realistic push would add (P3-01). Three states: not connected → teaser,
 * connected without query data → what to expect, data → ranked rows with a
 * fix link. Digispot demand only enriches (a quiet nudge when it is missing).
 */
export default function OpportunitiesWidget() {
  const { period } = usePeriod();
  const [connected, setConnected] = useState(false);
  const [loading, setLoading] = useState(true);
  const [items, setItems] = useState<OpportunityScoreRow[]>([]);
  const [digispotConnected, setDigispotConnected] = useState(true);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const status = await getConnectionStatus('gsc');
        if (cancelled) return;
        const ok = isGoogleMetricsReady(status);
        setConnected(ok);
        if (ok) {
          const [res, cloud] = await Promise.all([
            getGSCOpportunityScore(5, period),
            getCloudStatus().catch(() => null),
          ]);
          if (!cancelled) {
            setItems(res.opportunities || []);
            setDigispotConnected(!!cloud?.connected);
          }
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
  }, [period]);

  const totalPotential = items.reduce((s, r) => s + r.potential_clicks, 0);
  // Nudge only when Digispot is the reason demand is missing (not when a query simply has no dataset row).
  const missingVolume = !digispotConnected && items.some((r) => r.volume === null);

  return (
    <DashboardCard
      title={__('What to fix first', 'digispot-ai')}
      icon={<Target size={15} />}
      actionLabel={connected ? __('All opportunities', 'digispot-ai') : undefined}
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
                <p className="text-xs font-medium text-gray-800">{__('teeth whitening cost', 'digispot-ai')}</p>
                <p className="text-3xs text-gray-500">{__('#12.4 · 3.6k impr · 1.9K searches/mo', 'digispot-ai')}</p>
              </div>
              <span className="text-2xs font-semibold text-emerald-600 bg-emerald-50 px-2 py-0.5 rounded border border-emerald-100">
                {__('+50 clicks/mo', 'digispot-ai')}
              </span>
            </div>
            <div className="p-2 rounded-lg bg-gray-50 border border-gray-200 flex items-center justify-between">
              <div>
                <p className="text-xs font-medium text-gray-800">{__('invisalign vs braces', 'digispot-ai')}</p>
                <p className="text-3xs text-gray-500">{__('#11.2 · 1.8k impr · dropping', 'digispot-ai')}</p>
              </div>
              <span className="text-2xs font-semibold text-emerald-600 bg-emerald-50 px-2 py-0.5 rounded border border-emerald-100">
                {__('+24 clicks/mo', 'digispot-ai')}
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
            <h4 className="text-xs sm:text-sm font-bold text-gray-900 tracking-tight">{__('See what to fix first', 'digispot-ai')}</h4>
            <p className="text-2xs text-gray-500 mt-1 leading-relaxed">
              {__('Queries where you already rank on page 2, ranked by the clicks a small push would add', 'digispot-ai')}
            </p>

            <Link
              to="/performance"
              className="mt-3 inline-flex items-center gap-1.5 px-4 py-1.5 text-xs font-semibold rounded-lg bg-blue-600 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs text-white shadow-xs transition-all duration-150 group"
            >
              <span>{__('Connect Search Console', 'digispot-ai')}</span>
              <ArrowRight size={12} className="group-hover:translate-x-0.5 transition-transform" />
            </Link>
          </div>
        </div>
      ) : items.length === 0 ? (
        <WidgetEmpty
          icon={<Target size={20} />}
          title={__('No page-2 queries yet', 'digispot-ai')}
          body={__('Search Console syncs every 12 hours; queries where you rank in positions 10–20 show up here after a few days of query data.', 'digispot-ai')}
          ctaLabel={__('Sync history', 'digispot-ai')}
          ctaTo="/performance"
        />
      ) : (
        <>
          <p className="text-2xs text-gray-500 mb-2">
            {interpolate(sprintf(_x('Top %1$s worth about <b>+%2$s clicks/mo</b>', '%1$s: number of opportunities, %2$s: extra monthly clicks', 'digispot-ai'), items.length, formatCompact(totalPotential)), { b: (c) => <span className="font-semibold text-gray-800">{c}</span> })}
          </p>
          <ul className="space-y-1.5">
            {items.map((item) => (
              <li
                key={`${item.query}-${item.url}`}
                className="p-2 rounded-lg border border-gray-100 bg-gray-50/60 hover:bg-blue-50/50 hover:border-blue-200 transition-all duration-150"
              >
                <div className="flex items-center justify-between gap-2">
                  <Link
                    to={item.post_id ? `/seo-audit/${item.post_id}` : '/performance'}
                    className="font-semibold text-xs text-gray-900 hover:text-blue-600 line-clamp-1 flex-1"
                    title={item.title || item.url}
                  >
                    {item.query}
                  </Link>
                  <span className="shrink-0 text-3xs font-bold text-emerald-700 bg-emerald-100/80 px-1.5 py-0.5 rounded">
                    +{formatCompact(item.potential_clicks)}/mo
                  </span>
                </div>
                <div className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-3xs text-gray-500">
                  <span className="truncate max-w-[10rem]">{item.title || item.url}</span>
                  <span>#{item.position.toFixed(1)}</span>
                  {item.reasons
                    .filter((r) => r === 'dropping' || r === 'rising' || r.endsWith('searches/mo'))
                    .map((r) => (
                      <span
                        key={r}
                        className={
                          r === 'dropping' ? 'text-red-600 font-medium' : r === 'rising' ? 'text-emerald-600 font-medium' : 'text-violet-600'
                        }
                      >
                        {valueLabel(r)}
                      </span>
                    ))}
                </div>
              </li>
            ))}
          </ul>
          {missingVolume && (
            <Link
              to="/settings/cloud"
              className="mt-auto pt-2.5 inline-flex items-center gap-1 text-2xs font-semibold text-gray-500 hover:text-blue-600 transition-colors"
            >
              <Sparkles size={11} /> {__('Add monthly demand — connect Digispot (free)', 'digispot-ai')} <ArrowRight size={10} />
            </Link>
          )}
        </>
      )}
    </DashboardCard>
  );
}
