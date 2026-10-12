import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowDown, ArrowUp, FileText } from 'lucide-react';
import { __, _x, sprintf } from '@wordpress/i18n';
import {
  getPagesPerformance,
  type PagePerformanceRow,
  type PagesPerformanceOrderBy,
  type PagesPerformanceResponse,
  type PagesInsight,
} from '../../api/googleApi';
import { usePeriod } from '../../context/PeriodContext';
import { shortDate } from '../../lib/incidents';
import { SearchInput } from '../ui/search-input';
import { EmptyState } from '../ui/empty-state';
import { Skeleton } from '../ui/skeleton';
import { ScoreChip } from '../gsc-widgets/UpdateImpactPanel';

type Insight = PagesInsight;

const PER_PAGE = 25;

/**
 * One table for the weekly SEO review: every page's SEO score next to its
 * Search Console and Analytics numbers for the selected period.
 */
export default function PagesPerformanceTab() {
  const { period, days } = usePeriod();
  const [orderby, setOrderby] = useState<PagesPerformanceOrderBy>('clicks');
  const [order, setOrder] = useState<'asc' | 'desc'>('desc');
  const [page, setPage] = useState(1);
  const [search, setSearch] = useState('');
  const [debounced, setDebounced] = useState('');
  const [insight, setInsight] = useState<Insight>('all');
  const [data, setData] = useState<PagesPerformanceResponse | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    const t = setTimeout(() => setDebounced(search.trim()), 300);
    return () => clearTimeout(t);
  }, [search]);

  useEffect(() => setPage(1), [period, debounced, orderby, order, insight]);

  useEffect(() => {
    let alive = true;
    setError(null);
    getPagesPerformance({ window: period, orderby, order, page, perPage: PER_PAGE, search: debounced, insight })
      .then((d) => alive && setData(d))
      .catch((e: Error) => alive && setError(e.message));
    return () => {
      alive = false;
    };
  }, [period, orderby, order, page, debounced, insight]);

  const rows = data?.rows ?? [];

  const sortBy = (col: PagesPerformanceOrderBy) => {
    if (col === orderby) setOrder(order === 'desc' ? 'asc' : 'desc');
    else {
      setOrderby(col);
      // Position reads best ascending; every other column best-first descending.
      setOrder(col === 'position' ? 'asc' : 'desc');
    }
  };

  if (data && !data.gsc_connected) {
    return (
      <EmptyState
        icon={<FileText size={32} />}
        title={__('Connect Search Console to see page performance', 'digispot-ai')}
        description={__('Free. See every page’s clicks, impressions and position next to its SEO score.', 'digispot-ai')}
        action={
          <Link to="/performance?tab=search-console" className="text-sm font-semibold text-brand-600 hover:underline">
            {__('Connect Search Console', 'digispot-ai')}
          </Link>
        }
      />
    );
  }

  const ga4 = !!data?.ga4_connected;
  const totalPages = data ? Math.max(1, Math.ceil(data.total / PER_PAGE)) : 1;

  const insights: { id: Insight; label: string }[] = [
    { id: 'all', label: __('All', 'digispot-ai') },
    { id: 'traffic_low_score', label: __('High traffic, low score', 'digispot-ai') },
    { id: 'low_ctr', label: __('Getting impressions, low CTR', 'digispot-ai') },
    { id: 'near_page_one', label: __('Near page one', 'digispot-ai') },
  ];

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center gap-2">
        <div className="flex flex-wrap gap-1">
          {insights.map((i) => (
            <button
              key={i.id}
              type="button"
              onClick={() => setInsight(i.id)}
              className={`rounded-full border px-2.5 py-0.5 text-2xs font-medium ${
                insight === i.id ? 'border-brand-300 bg-brand-50 text-brand-700' : 'border-gray-200 bg-white text-gray-600 hover:border-gray-300'
              }`}
            >
              {i.label}
            </button>
          ))}
        </div>
        <div className="ml-auto w-56">
          <SearchInput value={search} onChange={setSearch} placeholder={__('Search pages…', 'digispot-ai')} />
        </div>
      </div>

      <p className="text-2xs text-gray-500">
        {data?.coverage_through
          ? sprintf(_x('Last %1$s days · Search Console data through %2$s · %3$s pages', '%1$s: number of days, %2$s: date, %3$s: page count', 'digispot-ai'), days, shortDate(data.coverage_through), data.total)
          : sprintf(_x('Last %s days', '%s: number of days', 'digispot-ai'), days)}
        {data && !ga4 && ` · ${__('Connect Analytics to add sessions and engagement.', 'digispot-ai')}`}
      </p>

      {error && <p className="text-xs text-red-600">{error}</p>}

      <div className="overflow-x-auto bg-white border border-gray-200 rounded-card shadow-card">
        <table className="w-full text-xs">
          <thead className="bg-gray-100/80 text-2xs uppercase tracking-wide text-gray-700">
            <tr>
              <th className="px-3 py-2 text-left font-semibold">{__('Page', 'digispot-ai')}</th>
              <SortTh col="score" label={__('SEO score', 'digispot-ai')} {...{ orderby, order, sortBy }} />
              <th className="px-2 py-2 text-right font-semibold">{__('Critical', 'digispot-ai')}</th>
              <SortTh col="clicks" label={__('Clicks', 'digispot-ai')} {...{ orderby, order, sortBy }} />
              <SortTh col="impressions" label={__('Impressions', 'digispot-ai')} {...{ orderby, order, sortBy }} />
              <SortTh col="ctr" label={__('CTR', 'digispot-ai')} {...{ orderby, order, sortBy }} />
              <SortTh col="position" label={__('Position', 'digispot-ai')} {...{ orderby, order, sortBy }} />
              {ga4 && <SortTh col="sessions" label={__('Sessions', 'digispot-ai')} {...{ orderby, order, sortBy }} />}
              {ga4 && <th className="px-2 py-2 text-right font-semibold">{__('Engaged', 'digispot-ai')}</th>}
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {!data &&
              Array.from({ length: 6 }).map((_, i) => (
                <tr key={i}>
                  <td colSpan={9} className="px-3 py-2">
                    <Skeleton className="h-4 w-full" />
                  </td>
                </tr>
              ))}
            {data && rows.length === 0 && (
              <tr>
                <td colSpan={9} className="px-3 py-6 text-center text-gray-500">
                  {__('No pages match.', 'digispot-ai')}
                </td>
              </tr>
            )}
            {rows.map((r) => (
              <Row key={r.page_key} r={r} ga4={ga4} />
            ))}
          </tbody>
        </table>
      </div>

      {data && totalPages > 1 && (
        <div className="flex items-center justify-between mt-4">
          <div className="text-xs text-gray-500">
            {sprintf(_x('Showing page %1$s of %2$s', '%1$s: current page, %2$s: total pages', 'digispot-ai'), page, totalPages)}
          </div>
          <div className="flex items-center gap-1.5 text-xs">
            <button
              type="button"
              disabled={page <= 1}
              onClick={() => setPage(1)}
              className="rounded-md border border-gray-300 px-2.5 py-1.5 text-gray-700 bg-white hover:bg-gray-50 disabled:opacity-40 disabled:cursor-not-allowed font-medium"
              title={__('First Page', 'digispot-ai')}
            >
              &laquo;
            </button>
            <button
              type="button"
              disabled={page <= 1}
              onClick={() => setPage(page - 1)}
              className="rounded-md border border-gray-300 px-3 py-1.5 text-gray-700 bg-white hover:bg-gray-50 disabled:opacity-40 disabled:cursor-not-allowed font-medium transition-colors"
            >
              {__('Previous', 'digispot-ai')}
            </button>
            <button
              type="button"
              disabled={page >= totalPages}
              onClick={() => setPage(page + 1)}
              className="rounded-md border border-gray-300 px-3 py-1.5 text-gray-700 bg-white hover:bg-gray-50 disabled:opacity-40 disabled:cursor-not-allowed font-medium transition-colors"
            >
              {__('Next', 'digispot-ai')}
            </button>
            <button
              type="button"
              disabled={page >= totalPages}
              onClick={() => setPage(totalPages)}
              className="rounded-md border border-gray-300 px-2.5 py-1.5 text-gray-700 bg-white hover:bg-gray-50 disabled:opacity-40 disabled:cursor-not-allowed font-medium"
              title={__('Last Page', 'digispot-ai')}
            >
              &raquo;
            </button>
          </div>
        </div>
      )}
    </div>
  );
}

function SortTh({
  col,
  label,
  orderby,
  order,
  sortBy,
}: {
  col: PagesPerformanceOrderBy;
  label: string;
  orderby: PagesPerformanceOrderBy;
  order: 'asc' | 'desc';
  sortBy: (c: PagesPerformanceOrderBy) => void;
}) {
  const active = orderby === col;
  return (
    <th className="px-2 py-2 text-right font-semibold">
      <button type="button" onClick={() => sortBy(col)} className={`inline-flex items-center gap-0.5 uppercase ${active ? 'text-gray-900' : 'hover:text-gray-700'}`}>
        {label}
        {active && (order === 'desc' ? <ArrowDown size={10} /> : <ArrowUp size={10} />)}
      </button>
    </th>
  );
}

function Row({ r, ga4 }: { r: PagePerformanceRow; ga4: boolean }) {
  return (
    <tr className="hover:bg-gray-50/60">
      <td className="max-w-xs px-3 py-1.5">
        {r.post_id ? (
          <Link to={`/seo-audit/${r.post_id}`} className="block truncate font-medium text-gray-900 hover:text-brand-600" title={r.url}>
            {r.title}
          </Link>
        ) : (
          <span className="block truncate text-gray-700" title={r.url}>
            {r.title}
          </span>
        )}
        <span className="flex items-center gap-1 truncate text-3xs text-gray-400">
          {r.url.replace(/^https?:\/\/[^/]+/, '') || '/'}
          {!r.wp_matched && <span className="rounded bg-gray-100 px-1 text-gray-500">{__('Not in WordPress', 'digispot-ai')}</span>}
        </span>
      </td>
      <td className="px-2 py-1.5 text-right" title={__('SEO Health Score out of 100', 'digispot-ai')}>
        <ScoreChip score={r.score} />
      </td>
      <td className={`px-2 py-1.5 text-right tabular-nums ${r.critical_issues ? 'font-semibold text-red-600' : 'text-gray-400'}`}>
        {r.critical_issues ?? '—'}
      </td>
      <td className="px-2 py-1.5 text-right font-medium tabular-nums text-gray-900">{r.clicks.toLocaleString()}</td>
      <td className="px-2 py-1.5 text-right tabular-nums text-gray-700">{r.impressions.toLocaleString()}</td>
      <td className="px-2 py-1.5 text-right tabular-nums text-gray-700">{`${r.ctr.toFixed(1)}%`}</td>
      <td className="px-2 py-1.5 text-right tabular-nums text-gray-700">{r.position > 0 ? r.position.toFixed(1) : '—'}</td>
      {ga4 && <td className="px-2 py-1.5 text-right tabular-nums text-gray-700">{r.sessions?.toLocaleString() ?? '—'}</td>}
      {ga4 && <td className="px-2 py-1.5 text-right tabular-nums text-gray-700">{r.engagement_rate === null ? '—' : `${r.engagement_rate.toFixed(0)}%`}</td>}
    </tr>
  );
}
