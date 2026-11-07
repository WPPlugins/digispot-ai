import { ExternalLink, Play, RefreshCw } from 'lucide-react';
import { Link } from 'react-router-dom';
import { __, sprintf, _x } from '@wordpress/i18n';
import { timeAgo } from '../../lib/time';
import type { Overview } from '../../api/overviewApi';

const LINKS: Array<{ to: string; label: string }> = [
  { to: '/seo-audit', label: __('SEO Audit', 'digispot-ai') },
  { to: '/performance?tab=search-console', label: __('Google Insights', 'digispot-ai') },
  { to: '/search-ai/keywords', label: __('Keywords', 'digispot-ai') },
];

/** Site identity, last audit, quick doors, refresh and Run audit (with inline progress). */
export function OverviewHeader({
  site,
  refreshing,
  onRefresh,
  audit,
}: {
  site: Overview['site'] | null;
  refreshing: boolean;
  onRefresh: () => void;
  audit: { running: boolean; percent: number; starting: boolean; start: () => void; startError: string | null };
}) {
  const sep = <span className="text-gray-300" aria-hidden>·</span>;
  return (
    <header className="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 border-b border-gray-200 pb-3">
      <div className="min-w-0">
        <h1 className="truncate text-lg font-semibold tracking-tight text-gray-900">{site?.name || __('Overview', 'digispot-ai')}</h1>
        <div className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-gray-600">
          {site?.domain && <span className="font-medium text-gray-700">{site.domain}</span>}
          {site?.domain && sep}
          <span>
            {site?.last_audit_at
              ? sprintf(_x('Last audit %s', '%s: relative time', 'digispot-ai'), timeAgo(site.last_audit_at))
              : __('Not audited yet', 'digispot-ai')}
          </span>
          {LINKS.map((l) => (
            <span key={l.to} className="inline-flex items-center gap-2">
              {sep}
              <Link to={l.to} className="text-brand-600 hover:underline">
                {l.label}
              </Link>
            </span>
          ))}
          {site?.home_url && (
            <span className="inline-flex items-center gap-2">
              {sep}
              <a href={site.home_url} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-0.5 text-brand-600 hover:underline">
                {__('View site', 'digispot-ai')}
                <ExternalLink size={11} aria-hidden />
              </a>
            </span>
          )}
        </div>
      </div>
      <div className="flex items-center gap-2">
        {audit.running && (
          <div className="flex items-center gap-2 text-2xs text-gray-600" role="status">
            <span className="h-1.5 w-28 overflow-hidden rounded-full bg-gray-100">
              <span className="block h-full rounded-full bg-brand-500 transition-all duration-500" style={{ width: `${Math.max(3, audit.percent)}%` }} />
            </span>
            <span className="tabular-nums">{sprintf(_x('Auditing… %s%%', '%s: percent complete', 'digispot-ai'), audit.percent)}</span>
          </div>
        )}
        {audit.startError && <span className="text-2xs text-red-700">{audit.startError}</span>}
        <button
          type="button"
          onClick={onRefresh}
          disabled={refreshing}
          title={__('Refresh', 'digispot-ai')}
          aria-label={__('Refresh', 'digispot-ai')}
          className="inline-flex h-8 w-8 items-center justify-center rounded-md border border-gray-300 bg-white text-gray-600 hover:bg-gray-50 disabled:opacity-50"
        >
          <RefreshCw size={14} className={refreshing ? 'animate-spin' : ''} aria-hidden />
        </button>
        <button
          type="button"
          onClick={audit.start}
          disabled={audit.running || audit.starting}
          className="inline-flex h-8 items-center gap-1.5 rounded-md bg-brand-500 px-3 text-xs font-semibold text-white hover:bg-brand-600 disabled:opacity-60"
        >
          <Play size={12} aria-hidden />
          {audit.running ? __('Audit running', 'digispot-ai') : __('Run audit', 'digispot-ai')}
        </button>
      </div>
    </header>
  );
}

export default OverviewHeader;
