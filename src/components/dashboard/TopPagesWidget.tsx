import { useEffect, useState } from 'react';
import { FileText, ArrowRight } from 'lucide-react';
import { Link } from 'react-router-dom';
import { getConnectionStatus, getTopPages, getGSCDecay, type TopPage } from '../../api/googleApi';
import { isGoogleMetricsReady } from '../../lib/googleMetricsReady';
import { Skeleton } from '../ui/skeleton';
import { DashboardCard, WidgetEmpty } from './DashboardCard';
import { formatCompact, pathFromUrl } from './format';
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

export default function TopPagesWidget() {
  const [connected, setConnected] = useState(false);
  const [loading, setLoading] = useState(true);
  const [decaying, setDecaying] = useState(0);
  const [pages, setPages] = useState<TopPage[]>([]);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const status = await getConnectionStatus('gsc');
        if (cancelled) return;
        const ok = isGoogleMetricsReady(status);
        setConnected(ok);
        if (ok) {
          const list = await getTopPages(6);
          if (!cancelled) setPages(list);
          getGSCDecay(50, '30d')
            .then((d) => {
              if (!cancelled) setDecaying(d.total ?? 0);
            })
            .catch(() => {});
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
      title={__('Top Performing Pages', 'digispot-ai')}
      icon={<FileText size={15} />}
      actionLabel={connected ? __('All pages', 'digispot-ai') : undefined}
      actionTo="/performance"
    >
      {loading ? (
        <div className="space-y-2">
          {Array.from({ length: 5 }).map((_, i) => (
            <Skeleton key={i} className="h-6 w-full rounded-md" />
          ))}
        </div>
      ) : !connected ? (
        <div className="relative min-h-[200px] flex flex-col justify-center items-center overflow-hidden rounded-xl border border-indigo-100/80 p-4 bg-gradient-to-b from-indigo-50/30 via-white to-gray-50/40">
          {/* Subtle blurred data preview in background */}
          <div className="absolute inset-0 p-3 space-y-2 opacity-20 blur-[1px] select-none pointer-events-none">
            <div className="flex items-center justify-between text-2xs font-medium text-gray-400 pb-1 border-b border-gray-200">
              <span>{__('Landing Page', 'digispot-ai')}</span>
              <span>{__('7d Clicks', 'digispot-ai')}</span>
            </div>
            <div className="flex items-center justify-between text-xs py-1 border-b border-gray-100">
              <span className="text-gray-700 font-medium">/services/core-offering</span>
              <span className="text-2xs tabular-nums text-gray-500 font-semibold">1,420</span>
            </div>
            <div className="flex items-center justify-between text-xs py-1">
              <span className="text-gray-700 font-medium">/products/featured</span>
              <span className="text-2xs tabular-nums text-gray-500 font-semibold">980</span>
            </div>
          </div>

          {/* Frosted gradient mask */}
          <div className="absolute inset-0 bg-gradient-to-b from-white/80 via-white/92 to-white/98" />

          {/* Elevated foreground showcase */}
          <div className="relative z-10 flex flex-col items-center text-center max-w-[17rem]">
            <div className="w-9 h-9 rounded-xl bg-indigo-50 border border-indigo-200/80 flex items-center justify-center text-indigo-600 shadow-2xs mb-2">
              <FileText className="w-4 h-4" />
            </div>
            <h4 className="text-xs sm:text-sm font-bold text-gray-900 tracking-tight">
              {__('Track Landing Page Traffic', 'digispot-ai')}
            </h4>
            <p className="text-2xs text-gray-500 mt-1 leading-relaxed">
              {__('See which pages bring the most visitors', 'digispot-ai')}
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
      ) : pages.length === 0 ? (
        <WidgetEmpty
          icon={<FileText size={20} />}
          title={__('No page metrics yet', 'digispot-ai')}
          body={__('Top traffic pages will appear after the first Google Search Console sync.', 'digispot-ai')}
        />
      ) : (
        <ul className="space-y-1.5 divide-y divide-gray-50">
          {pages.map((page) => (
            <li key={page.url} className="pt-1.5 first:pt-0 flex items-center justify-between gap-2 text-xs">
              <Link
                to={page.post_id ? `/seo-audit/${page.post_id}` : '/performance'}
                className="truncate text-gray-900 font-medium hover:text-blue-600 transition-colors min-w-0 flex-1"
                title={page.url}
              >
                {pathFromUrl(page.url)}
              </Link>
              <span className="shrink-0 tabular-nums text-2xs font-semibold text-gray-700 bg-gray-50 px-1.5 py-0.5 rounded border border-gray-100">
                {sprintf(_x('%s clks', '%s: gsc clicks 7d', 'digispot-ai'), formatCompact(page.clicks ?? 0))}
              </span>
              <Link
                to={page.post_id ? `/seo-audit/${page.post_id}` : '/performance'}
                className="shrink-0 text-3xs font-semibold text-blue-600 hover:text-blue-800 bg-blue-50 px-1.5 py-0.5 rounded transition-colors"
              >
                {__('Audit', 'digispot-ai')}
              </Link>
            </li>
          ))}
        </ul>
      )}
      {connected && decaying > 0 && (
        <Link
          to="/performance"
          className="mt-auto pt-2.5 inline-flex items-center gap-1 text-2xs font-semibold text-red-600 hover:text-red-700 transition-colors"
        >
          {sprintf(_nx('%s page losing traffic', '%s pages losing traffic', decaying, '%s: decaying', 'digispot-ai'), decaying)} <ArrowRight size={10} />
        </Link>
      )}
    </DashboardCard>
  );
}
