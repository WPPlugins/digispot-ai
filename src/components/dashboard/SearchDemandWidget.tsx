import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { BarChart3 } from 'lucide-react';
import {
  getPageDemandList,
  getSiteKeywordMap,
  formatCpc,
  formatTermVolume,
  type PageDemandRow,
} from '../../api/keywordPulseApi';
import { DashboardCard } from './DashboardCard';
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

interface Summary {
  top: PageDemandRow[];
  titleGaps: number;
  cannibalized: number;
  computed: number;
  pages: number;
}

/**
 * Dashboard teaser for per-page search demand: the three pages with the most
 * searched main phrase, plus the two counts worth acting on. Renders nothing
 * until a Digispot account is connected and at least one page is looked up —
 * the Cloud card above already sells the connection.
 */
export default function SearchDemandWidget() {
  const [summary, setSummary] = useState<Summary | null>(null);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const [top, gaps] = await Promise.all([
          getPageDemandList({ filter: 'with_demand', orderby: 'volume', perPage: 3 }),
          getPageDemandList({ filter: 'title_gap', perPage: 1 }),
        ]);
        if (cancelled || !top.connected || top.rows.length === 0) return;
        const map = await getSiteKeywordMap().catch(() => null);
        if (cancelled) return;
        setSummary({
          top: top.rows,
          titleGaps: gaps.total,
          cannibalized: map?.cannibalized ?? 0,
          computed: top.coverage.computed,
          pages: top.coverage.pages,
        });
      } catch {
        /* optional card: stay hidden */
      }
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  if (!summary) return null;

  return (
    <DashboardCard title={__('Search demand', 'digispot-ai')} icon={<BarChart3 size={15} />} actionLabel={__('Page demand', 'digispot-ai')} actionTo="/content/keywords?view=pages">
      <div className="grid grid-cols-1 lg:grid-cols-[1fr_16rem] gap-3">
        <ul className="space-y-1.5">
          {summary.top.map((r) => (
            <li key={r.post_id} className="flex items-center justify-between gap-3 text-xs">
              <Link to={`/seo-audit/${r.post_id}`} className="min-w-0 truncate font-medium text-gray-800 hover:text-blue-700" title={r.title}>
                {r.title || __('(Untitled)', 'digispot-ai')}
              </Link>
              <span className="shrink-0 inline-flex items-center gap-1.5 rounded-md border border-gray-200 bg-gray-50 px-2 py-0.5 text-2xs tabular-nums">
                <span className="max-w-[11rem] truncate text-gray-700" title={r.top_keyword}>
                  {r.top_keyword}
                </span>
                <span className="font-bold text-gray-900">{formatTermVolume(r.top_volume)}/mo</span>
                {formatCpc(r.top_cpc) !== '—' && <span className="text-gray-500">{formatCpc(r.top_cpc)}</span>}
              </span>
            </li>
          ))}
        </ul>
        <div className="flex flex-col gap-1.5 text-2xs">
          {summary.titleGaps > 0 && (
            <Link to="/content/keywords?view=pages" className="rounded-md border border-amber-200 bg-amber-50/70 px-2 py-1 font-semibold text-amber-800 hover:bg-amber-50">
              {sprintf(_nx('%s page: main searched phrase not in the title', '%s pages: main searched phrase not in the title', summary.titleGaps, '%s: title gaps', 'digispot-ai'), summary.titleGaps)}
            </Link>
          )}
          {summary.cannibalized > 0 && (
            <Link to="/content/keywords?view=pages" className="rounded-md border border-amber-200 bg-amber-50/70 px-2 py-1 font-semibold text-amber-800 hover:bg-amber-50">
              {sprintf(_nx('%s keyword targeted by more than one page', '%s keywords targeted by more than one page', summary.cannibalized, '%s: cannibalized', 'digispot-ai'), summary.cannibalized)}
            </Link>
          )}
          <span className="px-2 text-gray-500">
            {sprintf(_x('%1$s of %2$s pages looked up · CPC in USD', '%1$s: computed, %2$s: pages', 'digispot-ai'), summary.computed, summary.pages)}
          </span>
        </div>
      </div>
    </DashboardCard>
  );
}
