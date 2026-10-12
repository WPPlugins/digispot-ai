import { Link } from 'react-router-dom';
import { ArrowRight, Info, TrendingDown } from 'lucide-react';
import type { DecayingPage } from '../../api/googleApi';
import { formatCompact } from '../dashboard/format';
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

function daysAgo(iso: string | null): string {
  if (!iso) return 'unknown';
  const d = Math.floor((Date.now() - new Date(iso).getTime()) / 86400000);
  if (d <= 0) return 'today';
  if (d < 60) return sprintf(_nx('%s day ago', '%s days ago', d, '%s: number of days', 'digispot-ai'), d);
  if (d < 730) return sprintf(_nx('%s month ago', '%s months ago', Math.round(d / 30), '%s: number of months', 'digispot-ai'), Math.round(d / 30));
  return sprintf(_nx('%s year ago', '%s years ago', Number((d / 365).toFixed(1)), '%s: number of years', 'digispot-ai'), (d / 365).toFixed(1));
}

/**
 * Content decay (P3-03): pages that lost at least a quarter of their clicks
 * versus the previous period, with the queries they stopped being found for
 * and when they were last edited — the inputs for a targeted refresh.
 */
export default function DecayPanel({ rows }: { rows: DecayingPage[] }) {
  if (rows.length === 0) {
    return (
      <div className="py-8 text-center">
        <p className="text-sm font-medium text-gray-800">{__('No pages losing traffic', 'digispot-ai')}</p>
        <p className="text-xs text-gray-500 mt-1 max-w-md mx-auto">
          {__('A page shows here when it had at least 50 clicks in the previous 28 days and lost 25% or more in the latest 28. Needs about eight weeks of Search Console data.', 'digispot-ai')}
        </p>
      </div>
    );
  }

  return (
    <div className="space-y-3">
      <p className="text-sm text-gray-600">
        {sprintf(_x('Pages losing clicks compared with the previous %s days. Refresh the ones that were edited long ago first, and cover the queries they lost.', '%s: days', 'digispot-ai'), rows[0]?.days ?? 28)}
      </p>
      <div className="overflow-x-auto">
        <table className="w-full text-sm">
          <thead className="bg-gray-50 border-b border-gray-200 text-xs text-gray-700">
            <tr>
              <th className="px-3 py-2 text-left font-semibold">{__('Page · lost queries', 'digispot-ai')}</th>
              <th className="px-3 py-2 text-right font-semibold">{__('Clicks', 'digispot-ai')}</th>
              <th className="px-3 py-2 text-right font-semibold">{__('Change', 'digispot-ai')}</th>
              <th className="px-3 py-2 text-right font-semibold">{__('Position', 'digispot-ai')}</th>
              <th className="px-3 py-2 text-left font-semibold">{__('Last edited', 'digispot-ai')}</th>
              <th className="px-3 py-2" />
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {rows.map((r) => (
              <tr key={r.page_key} className="align-top hover:bg-gray-50">
                <td className="px-3 py-2.5">
                  <div className="font-medium text-gray-900 truncate max-w-[320px]" title={r.url}>
                    {r.title || r.url}
                  </div>
                  {r.top_lost_queries.length > 0 && (
                    <div className="mt-1 flex flex-wrap gap-1">
                      {r.top_lost_queries.map((q) => (
                        <span
                          key={q.query}
                          className="rounded border border-red-100 bg-red-50 px-1.5 py-px text-3xs text-red-700"
                          title={sprintf(_x('%1$s → %2$s impressions', '%1$s: impressions prev, %2$s: impressions now', 'digispot-ai'), q.impressions_prev, q.impressions_now)}
                        >
                          {q.query}
                        </span>
                      ))}
                    </div>
                  )}
                </td>
                <td className="px-3 py-2.5 text-right tabular-nums text-gray-700">
                  {formatCompact(r.clicks_prev)} → <span className="font-semibold text-gray-900">{formatCompact(r.clicks_now)}</span>
                </td>
                <td className="px-3 py-2.5 text-right tabular-nums">
                  <span className="inline-flex items-center gap-0.5 font-semibold text-red-600">
                    <TrendingDown size={12} /> {r.drop_pct.toFixed(0)}%
                  </span>
                </td>
                <td className="px-3 py-2.5 text-right tabular-nums text-gray-700">
                  {r.position_prev !== null ? r.position_prev.toFixed(1) : '—'} → {r.position_now !== null ? r.position_now.toFixed(1) : '—'}
                </td>
                <td className="px-3 py-2.5 text-xs text-gray-600 whitespace-nowrap">{daysAgo(r.last_modified)}</td>
                <td className="px-3 py-2.5 text-right whitespace-nowrap">
                  {r.post_id ? (
                    <Link to={`/seo-audit/${r.post_id}`} className="inline-flex items-center gap-0.5 text-xs font-semibold text-brand-600 hover:underline">
                      {__('Refresh page', 'digispot-ai')} <ArrowRight size={11} />
                    </Link>
                  ) : (
                    <span className="text-3xs text-gray-400">{__('not a WP page', 'digispot-ai')}</span>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <p className="text-xs text-gray-500 flex items-start gap-1.5">
        <Info size={13} className="mt-px shrink-0 text-gray-400" />
        {__('Lost queries are the ones with the biggest impression drop for that page. Common causes: a competitor published something fresher, the content went stale, or the page lost internal links.', 'digispot-ai')}
      </p>
    </div>
  );
}
