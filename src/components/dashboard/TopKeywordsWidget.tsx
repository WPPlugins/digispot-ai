import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { KeyRound, ArrowRight } from 'lucide-react';
import { getConnectionStatus, getGSCTopKeywords, type GSCKeyword } from '../../api/googleApi';
import { isGoogleMetricsReady } from '../../lib/googleMetricsReady';
import { Skeleton } from '../ui/skeleton';
import { DashboardCard, WidgetEmpty } from './DashboardCard';
import { formatCompact, formatPosition } from './format';
import { useKeywordVolumes } from '../keywords/useKeywordVolumes';
import { formatVolume, normalizeKeyword } from '../../api/keywordPulseApi';
import { __ } from '@wordpress/i18n';

export default function TopKeywordsWidget() {
  const [connected, setConnected] = useState(false);
  const [loading, setLoading] = useState(true);
  const [keywords, setKeywords] = useState<GSCKeyword[]>([]);
  // Free Digispot demand data next to real GSC clicks: how much of the market you win.
  const volumes = useKeywordVolumes(keywords.map((k) => k.query));
  // Only worth a column when at least one query has an exact dataset row (batch = exact matches only).
  const showVolume = volumes.connected && Object.values(volumes.byKeyword).some((m) => m !== null);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const status = await getConnectionStatus('gsc');
        if (cancelled) return;
        const ok = isGoogleMetricsReady(status);
        setConnected(ok);
        if (ok) {
          const res = await getGSCTopKeywords('7d', 6);
          if (!cancelled) setKeywords(res.keywords || []);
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
      title={__('Top Keywords', 'digispot-ai')}
      icon={<KeyRound size={15} />}
      actionLabel={connected ? __('All keywords', 'digispot-ai') : undefined}
      actionTo="/performance"
    >
      {loading ? (
        <div className="space-y-2">
          {Array.from({ length: 5 }).map((_, i) => (
            <Skeleton key={i} className="h-6 w-full rounded-md" />
          ))}
        </div>
      ) : !connected ? (
        <div className="relative min-h-[200px] flex flex-col justify-center items-center overflow-hidden rounded-xl border border-blue-100/80 p-4 bg-gradient-to-b from-blue-50/30 via-white to-gray-50/40">
          {/* Subtle blurred data preview in background */}
          <div className="absolute inset-0 p-3 space-y-2 opacity-20 blur-[1px] select-none pointer-events-none">
            <div className="flex items-center justify-between text-2xs font-medium text-gray-400 pb-1 border-b border-gray-200">
              <span>{__('Query', 'digispot-ai')}</span>
              <span className="flex gap-4"><span>{__('Clicks', 'digispot-ai')}</span><span>{__('Pos', 'digispot-ai')}</span></span>
            </div>
            <div className="flex items-center justify-between text-xs py-1 border-b border-gray-100">
              <span className="text-gray-700 font-medium">{__('search query keywords', 'digispot-ai')}</span>
              <span className="flex gap-4 text-2xs tabular-nums text-gray-500"><span>1.2k</span><span>#3.2</span></span>
            </div>
            <div className="flex items-center justify-between text-xs py-1">
              <span className="text-gray-700 font-medium">{__('high intent terms', 'digispot-ai')}</span>
              <span className="flex gap-4 text-2xs tabular-nums text-gray-500"><span>840</span><span>#4.1</span></span>
            </div>
          </div>

          {/* Frosted gradient mask */}
          <div className="absolute inset-0 bg-gradient-to-b from-white/80 via-white/92 to-white/98" />

          {/* Elevated foreground showcase */}
          <div className="relative z-10 flex flex-col items-center text-center max-w-[17rem]">
            <div className="w-9 h-9 rounded-xl bg-blue-50 border border-blue-200/80 flex items-center justify-center text-blue-600 shadow-2xs mb-2">
              <KeyRound className="w-4 h-4" />
            </div>
            <h4 className="text-xs sm:text-sm font-bold text-gray-900 tracking-tight">
              {__('Connect Google Search Console', 'digispot-ai')}
            </h4>
            <p className="text-2xs text-gray-500 mt-1 leading-relaxed">
              {__('Track live search rankings and queries', 'digispot-ai')}
            </p>

            <Link
              to="/performance"
              className="mt-3 inline-flex items-center gap-1.5 px-3.5 py-1.5 text-xs font-semibold rounded-lg bg-blue-600 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs text-white shadow-xs hover:shadow-md transition-all duration-150 hover:scale-[1.02] active:scale-[0.98] group"
            >
              <span>{__('Connect GSC', 'digispot-ai')}</span>
              <ArrowRight size={11} className="group-hover:translate-x-0.5 transition-transform" />
            </Link>
          </div>
        </div>
      ) : keywords.length === 0 ? (
        <WidgetEmpty
          icon={<KeyRound size={20} />}
          title={__('No keyword data yet', 'digispot-ai')}
          body={__('Keywords and rankings will populate here after Search Console completes its sync.', 'digispot-ai')}
        />
      ) : (
        <table className="w-full text-xs">
          <thead>
            <tr className="text-left text-2xs uppercase tracking-wide text-gray-400 border-b border-gray-100">
              <th className="pb-1.5 font-medium">{__('Query', 'digispot-ai')}</th>
              <th className="pb-1.5 font-medium text-right">{__('Clicks', 'digispot-ai')}</th>
              {showVolume && (
                <th className="pb-1.5 font-medium text-right" title={__('Monthly searches (Digispot estimate)', 'digispot-ai')}>
                  {__('Demand', 'digispot-ai')}
                </th>
              )}
              <th className="pb-1.5 font-medium text-right">{__('Pos', 'digispot-ai')}</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-50">
            {keywords.map((kw) => (
              <tr key={kw.query} className="hover:bg-gray-50 transition-colors">
                <td className="py-1.5 pr-2 text-gray-900 font-medium truncate max-w-[9.5rem]" title={kw.query}>
                  <Link to="/performance" className="hover:text-blue-600 transition-colors">
                    {kw.query}
                  </Link>
                </td>
                <td className="py-1.5 text-right tabular-nums font-semibold text-gray-800">{formatCompact(kw.clicks)}</td>
                {showVolume && (
                  <td className="py-1.5 text-right tabular-nums text-gray-600">
                    {formatVolume(volumes.byKeyword[normalizeKeyword(kw.query)])}
                  </td>
                )}
                <td className="py-1.5 text-right tabular-nums text-gray-500">
                  <span className="px-1.5 py-0.5 rounded bg-gray-100 text-3xs font-medium">
                    #{formatPosition(kw.position)}
                  </span>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {!loading && (
        <Link
          to="/content/keywords"
          className="mt-auto pt-2.5 inline-flex items-center gap-1 text-2xs font-semibold text-gray-500 hover:text-blue-600 transition-colors"
        >
          {__('Research new keywords', 'digispot-ai')} <ArrowRight size={10} />
        </Link>
      )}
    </DashboardCard>
  );
}
