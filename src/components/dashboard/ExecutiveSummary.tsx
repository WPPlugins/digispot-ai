import { useEffect, useState } from 'react';
import { Sparkles, X } from 'lucide-react';
import { __, sprintf, _x } from '@wordpress/i18n';
import { InfoTooltip } from '../ui/info-tooltip';
import { timeAgo } from '../../lib/time';
import { dismissSummaryItem, type Overview, type SummaryTopic } from '../../api/overviewApi';
import { OLink } from './Band';

const TAG = {
  risk: { label: __('RISK', 'digispot-ai'), cls: 'bg-red-50 text-red-700' },
  win: { label: __('WIN', 'digispot-ai'), cls: 'bg-green-50 text-green-700' },
} as const;

const TOPIC: Record<SummaryTopic, string> = {
  traffic: __('Traffic', 'digispot-ai'),
  conversions: __('Conversions', 'digispot-ai'),
  rankings: __('Rankings', 'digispot-ai'),
  backlinks: __('Backlinks', 'digispot-ai'),
  content: __('Content', 'digispot-ai'),
  technical: __('Technical', 'digispot-ai'),
};

const SOURCE: Record<string, string> = {
  audit: __('the SEO audit', 'digispot-ai'),
  gsc: __('Search Console', 'digispot-ai'),
  ga4: __('Google Analytics', 'digispot-ai'),
  site: __('site health', 'digispot-ai'),
  addon: __('Digispot AI Pro', 'digispot-ai'),
};

const PANEL = 'rounded-card border border-gray-200 border-t-2 border-t-brand-500 bg-gradient-to-b from-brand-50/60 to-white';

/** Rule-based summary: headline, up to six RISK/WIN points, each dismissible for 30 days. */
export function ExecutiveSummary({ summary, generatedAt }: { summary: Overview['summary']; generatedAt: string }) {
  const [hidden, setHidden] = useState<Set<string>>(new Set());
  useEffect(() => setHidden(new Set()), [summary]);

  const items = (summary.items ?? []).filter((i) => !hidden.has(i.id));
  const dismiss = (id: string) => {
    setHidden((p) => new Set(p).add(id));
    dismissSummaryItem(id).catch(() =>
      setHidden((p) => {
        const n = new Set(p);
        n.delete(id);
        return n;
      })
    );
  };

  const title = (
    <span className="flex items-center gap-1.5">
      <Sparkles size={14} className="text-brand-500" aria-hidden />
      <span className="text-2xs font-semibold uppercase tracking-wide text-gray-600">{__('Executive summary', 'digispot-ai')}</span>
      <InfoTooltip content={__('Fixed rules over your audit, site health, Search Console and Analytics numbers. No AI and no credits; it updates with your data.', 'digispot-ai')} />
    </span>
  );

  if (!summary.headline && items.length === 0) {
    return (
      <div className={`${PANEL} flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2.5`}>
        {title}
        <span className="text-xs text-gray-600">{__('Run your first audit or connect Search Console to get a summary here.', 'digispot-ai')}</span>
      </div>
    );
  }

  const sources = (summary.sources ?? []).map((s) => SOURCE[s] ?? s);
  return (
    <section className={`${PANEL} px-4 py-3`} aria-label={__('Executive summary', 'digispot-ai')}>
      {title}
      {summary.headline && <h2 className="mt-1.5 max-w-[95ch] text-md font-semibold leading-snug tracking-tight text-gray-900">{summary.headline}</h2>}
      {items.length > 0 && (
        <ul className={`mt-2.5 grid gap-x-8 gap-y-2 ${items.length > 1 ? 'grid-cols-2' : ''}`}>
          {items.map((it) => (
            <li key={it.id} className="flex gap-2 text-xs leading-relaxed text-gray-800">
              <i className={`mt-px h-[18px] min-w-[38px] flex-none rounded-full px-1.5 text-center text-3xs font-bold not-italic leading-[18px] tracking-wide ${TAG[it.type].cls}`}>{TAG[it.type].label}</i>
              <span className="min-w-0">
                <span className="mr-1.5 inline-block rounded border border-gray-200 px-1.5 align-[1px] text-2xs font-medium leading-4 text-gray-600">{TOPIC[it.topic] ?? it.topic}</span>
                {it.text}
                {it.href && (
                  <>
                    {' '}
                    <OLink to={it.href} className="whitespace-nowrap font-medium text-brand-600 hover:underline">
                      {__('Open', 'digispot-ai')} →
                    </OLink>
                  </>
                )}
              </span>
              <button
                type="button"
                onClick={() => dismiss(it.id)}
                title={__('Hide this point for 30 days', 'digispot-ai')}
                aria-label={__('Hide this point for 30 days', 'digispot-ai')}
                className="ml-auto h-5 flex-none rounded p-0.5 text-gray-400 hover:bg-gray-100 hover:text-gray-700"
              >
                <X size={13} aria-hidden />
              </button>
            </li>
          ))}
        </ul>
      )}
      <p className="mt-2.5 border-t border-gray-100 pt-2 text-2xs text-gray-500">
        {[
          sources.length > 0 && sprintf(_x('Based on %s', '%s: list of data sources', 'digispot-ai'), sources.join(', ')),
          sprintf(_x('generated %s', '%s: relative time', 'digispot-ai'), timeAgo(generatedAt)),
        ]
          .filter(Boolean)
          .join(' · ')}
      </p>
    </section>
  );
}

export default ExecutiveSummary;
