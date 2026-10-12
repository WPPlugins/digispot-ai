import { useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight, ArrowDown, ArrowUp, Info, Sparkles } from 'lucide-react';
import type { OpportunityScoreRow } from '../../api/googleApi';
import { formatCompact } from '../dashboard/format';
import { __, _x, sprintf } from '@wordpress/i18n';
import { decodeEntities } from '../../lib/utils';

/** Rows shown before "Show all" — the best few are what gets acted on. */
const INITIAL_ROWS = 5;

type SortKey = 'score' | 'potential_clicks' | 'impressions' | 'position' | 'volume';

const REASON_TONE = (r: string) =>
  r === 'dropping'
    ? 'bg-red-50 text-red-700 border-red-200'
    : r === 'rising'
      ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
      : r.endsWith('searches/mo')
        ? 'bg-violet-50 text-violet-700 border-violet-200'
        : 'bg-gray-50 text-gray-600 border-gray-200';

/**
 * Full opportunity-score list (Performance → Search Console → Insights).
 * Every number the score is made of is on the row, so nobody has to trust a
 * black box: position now vs before, impressions, CTR vs the CTR a page at
 * the target position usually gets, and dataset demand when known.
 */
export default function OpportunityScoreTable({
  rows,
  digispotConnected,
}: {
  rows: OpportunityScoreRow[];
  digispotConnected: boolean;
}) {
  const [sort, setSort] = useState<SortKey>('score');
  const [showAll, setShowAll] = useState(false);
  const sorted = useMemo(() => {
    const list = [...rows];
    list.sort((a, b) => {
      if (sort === 'position') return a.position - b.position;
      if (sort === 'volume') return (b.volume ?? -1) - (a.volume ?? -1);
      return (b[sort] as number) - (a[sort] as number);
    });
    return list;
  }, [rows, sort]);

  const totalPotential = rows.reduce((s, r) => s + r.potential_clicks, 0);
  const missingVolume = rows.some((r) => r.volume === null);

  if (rows.length === 0) {
    return (
      <div className="py-8 text-center">
        <p className="text-sm font-medium text-gray-800">{__('No striking-distance queries yet', 'digispot-ai')}</p>
        <p className="text-xs text-gray-500 mt-1 max-w-md mx-auto">
          {__('Opportunities are queries where a page already ranks on page 2 (positions 10–20) with at least 20 impressions in the window. Search Console syncs daily, so this fills in after a few days of query data.', 'digispot-ai')}
        </p>
      </div>
    );
  }

  const Th = ({ k, label, align = 'right' }: { k: SortKey; label: string; align?: 'left' | 'right' }) => (
    <th
      className={`px-3 py-2 text-xs font-semibold text-gray-700 cursor-pointer hover:bg-gray-100 ${align === 'right' ? 'text-right' : 'text-left'}`}
      onClick={() => setSort(k)}
      aria-sort={sort === k ? 'descending' : 'none'}
    >
      {label}
      {sort === k && <ArrowDown size={11} className="inline ml-1" />}
    </th>
  );

  return (
    <div>
      <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
        <p className="text-sm text-gray-600">
          {__('Queries on page 2 where a realistic 3-position push would add clicks. Together worth about', 'digispot-ai')}
          <span className="font-semibold text-gray-900">+{formatCompact(totalPotential)} clicks/mo</span>.
        </p>
        {!digispotConnected && missingVolume && (
          <Link to="/settings/cloud" className="inline-flex items-center gap-1 text-xs text-brand-600 hover:underline">
            <Sparkles size={12} /> {__('Add monthly demand — connect Digispot (free)', 'digispot-ai')} <ArrowRight size={11} />
          </Link>
        )}
      </div>
      <div className="overflow-x-auto">
        <table className="w-full text-sm">
          <thead className="bg-gray-50 border-b border-gray-200">
            <tr>
              <th className="px-3 py-2 text-left text-xs font-semibold text-gray-700">{__('Query · page', 'digispot-ai')}</th>
              <Th k="position" label={__('Position', 'digispot-ai')} />
              <Th k="impressions" label={__('Impr.', 'digispot-ai')} />
              <th className="px-3 py-2 text-right text-xs font-semibold text-gray-700">{__('CTR', 'digispot-ai')}</th>
              <Th k="volume" label="Demand/mo" />
              <Th k="potential_clicks" label={__('Potential', 'digispot-ai')} />
              <Th k="score" label={__('Score', 'digispot-ai')} />
              <th className="px-3 py-2" />
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {(showAll ? sorted : sorted.slice(0, INITIAL_ROWS)).map((r) => {
              const delta = r.position_prev !== null ? r.position - r.position_prev : null;
              return (
                <tr key={`${r.query}-${r.url}`} className="hover:bg-gray-50 transition-colors align-top">
                  <td className="px-3 py-2.5">
                    <div className="font-medium text-gray-900">{r.query}</div>
                    <div className="text-xs text-gray-500 truncate max-w-[260px]" title={r.url}>
                      {decodeEntities(r.title || '') || r.url}
                    </div>
                    <div className="mt-1 flex flex-wrap gap-1">
                      {r.reasons.map((reason) => (
                        <span key={reason} className={`rounded border px-1.5 py-px text-3xs font-medium ${REASON_TONE(reason)}`}>
                          {reason}
                        </span>
                      ))}
                    </div>
                  </td>
                  <td className="px-3 py-2.5 text-right tabular-nums">
                    <span className="font-semibold text-gray-900">{r.position.toFixed(1)}</span>
                    {delta !== null && Math.abs(delta) >= 0.5 && (
                      <span className={`ml-1 inline-flex items-center text-3xs ${delta > 0 ? 'text-red-600' : 'text-emerald-600'}`}>
                        {delta > 0 ? <ArrowDown size={10} /> : <ArrowUp size={10} />}
                        {Math.abs(delta).toFixed(1)}
                      </span>
                    )}
                    <div className="text-3xs text-gray-400">{sprintf(_x('target #%s', '%s: target position', 'digispot-ai'), r.target_position)}</div>
                  </td>
                  <td className="px-3 py-2.5 text-right tabular-nums text-gray-700">{formatCompact(r.impressions)}</td>
                  <td className="px-3 py-2.5 text-right tabular-nums text-gray-700">
                    {r.ctr.toFixed(1)}%
                    <div className="text-3xs text-gray-400">{sprintf(_x('vs %s%%', '%s: expected ctr', 'digispot-ai'), r.expected_ctr)}</div>
                  </td>
                  <td className="px-3 py-2.5 text-right tabular-nums text-gray-700">
                    {r.volume === null ? <span className="text-gray-300" title={__('No exact row in the keyword dataset', 'digispot-ai')}>—</span> : formatCompact(r.volume)}
                  </td>
                  <td className="px-3 py-2.5 text-right tabular-nums font-semibold text-emerald-700">+{formatCompact(r.potential_clicks)}</td>
                  <td className="px-3 py-2.5 text-right tabular-nums">
                    <span className="inline-block rounded bg-brand-50 border border-brand-100 px-1.5 py-0.5 text-xs font-bold text-brand-700">{r.score}</span>
                  </td>
                  <td className="px-3 py-2.5 text-right whitespace-nowrap">
                    {r.post_id ? (
                      <Link to={`/seo-audit/${r.post_id}`} className="inline-flex items-center gap-0.5 text-xs font-semibold text-brand-600 hover:underline">
                        {__('Fix page', 'digispot-ai')} <ArrowRight size={11} />
                      </Link>
                    ) : (
                      <span className="text-3xs text-gray-400">{__('not a WP page', 'digispot-ai')}</span>
                    )}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
      {sorted.length > INITIAL_ROWS && (
        <button
          type="button"
          onClick={() => setShowAll((v) => !v)}
          className="mt-2 text-xs font-medium text-blue-600 hover:text-blue-800"
        >
          {showAll ? __('Show top 5', 'digispot-ai') : sprintf(__('Show all %d', 'digispot-ai'), sorted.length)}
        </button>
      )}
      <p className="mt-3 text-xs text-gray-500 flex items-start gap-1.5">
        <Info size={13} className="mt-px shrink-0 text-gray-400" />
        {__('Potential = window impressions scaled to a month × (typical CTR at the target position − your CTR now). Score multiplies that by up to 2× when the keyword dataset shows real demand. Recalculated hourly.', 'digispot-ai')}
      </p>
    </div>
  );
}
