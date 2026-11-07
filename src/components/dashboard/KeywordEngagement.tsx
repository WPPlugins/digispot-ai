import { Link } from 'react-router-dom';
import { __, sprintf, _x } from '@wordpress/i18n';
import type { Overview } from '../../api/overviewApi';
import { CELL, CellFallback, CellHead, DeltaChip, fmt, HUE, pct } from './Band';
import { SourceChip } from './SourceChip';
import { TrackRankLink } from '../pro/TrackInRankings';

const SYNC = __('Fills in after the next Google sync.', 'digispot-ai');
const tone = (rate: number) => (rate >= 0.6 ? HUE.green : rate >= 0.4 ? HUE.amber : HUE.red);
const secs = (s: number | null) => (s == null ? '—' : s >= 60 ? `${Math.floor(s / 60)}m ${Math.round(s % 60)}s` : `${Math.round(s)}s`);

function QuickWins({ cell, onRetry }: { cell: Overview['keywords']; onRetry: () => void }) {
  const d = cell.data;
  return (
    <div className={`${CELL} col-span-6 flex flex-col`}>
      <CellHead
        label={__('Quick wins', 'digispot-ai')}
        info={__('Searches where you rank 4 to 20 with 10+ impressions, not counting searches for your own name. Small improvements here move you onto page one or into the top 3.', 'digispot-ai')}
        to="/search-ai/keywords?tab=potential"
        cta={d?.total ? sprintf(_x('All %s', '%s: count', 'digispot-ai'), fmt(d.total)) : __('Keywords', 'digispot-ai')}
      />
      {cell.state === 'ok' && d && d.quick_wins.length ? (
        <table className="mt-2 w-full table-fixed text-xs">
          <thead>
            <tr className="text-left text-2xs text-gray-500">
              <th className="pb-1 font-medium">{__('Search', 'digispot-ai')}</th>
              <th className="w-16 pb-1 text-right font-medium">{__('Position', 'digispot-ai')}</th>
              <th className="w-24 pb-1 text-right font-medium">{__('Impressions', 'digispot-ai')}</th>
              <th className="w-14 pb-1 text-right font-medium">{__('Clicks', 'digispot-ai')}</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {d.quick_wins.map((q) => (
              <tr key={q.query}>
                <td className="truncate py-1.5 pr-2" title={q.query}>
                  {q.post_id ? (
                    <Link to={`/seo-audit/${q.post_id}`} className="text-gray-900 hover:text-brand-600 hover:underline">
                      {q.query}
                    </Link>
                  ) : (
                    <span className="text-gray-900">{q.query}</span>
                  )}
                </td>
                <td className="py-1.5 text-right tabular-nums text-gray-900">{q.position.toFixed(1)}</td>
                <td className="py-1.5 text-right tabular-nums text-gray-700">{fmt(q.impressions)}</td>
                <td className="py-1.5 text-right tabular-nums text-gray-700">{fmt(q.clicks)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      ) : (
        <CellFallback state={cell.state === 'ok' ? 'empty' : cell.state} needs="gsc" onRetry={onRetry} emptyText={cell.state === 'ok' ? __('No searches sit at positions 4 to 20 with 10+ impressions yet.', 'digispot-ai') : SYNC} />
      )}
      <div className="mt-auto flex items-center justify-between gap-2 pt-2.5">
        <SourceChip source="gsc" windowDays={28} />
        {cell.state === 'ok' && d && d.quick_wins.length > 0 && <TrackRankLink keywords={d.quick_wins.map((q) => q.query)} label={__('Track these', 'digispot-ai')} />}
      </div>
    </div>
  );
}

function Engagement({ cell, onRetry }: { cell: Overview['engagement']; onRetry: () => void }) {
  const d = cell.data;
  return (
    <div className={`${CELL} col-span-6 flex flex-col`}>
      <CellHead label={__('Engagement', 'digispot-ai')} info={__('Share of visits that engaged (stayed 10+ seconds, viewed 2+ pages or triggered a key event), from Google Analytics. 60% or more is healthy; under 40% needs a look.', 'digispot-ai')} to="/performance?tab=analytics" cta={__('Analytics', 'digispot-ai')} />
      {cell.state === 'ok' && d ? (
        <>
          <div className="mt-2 grid grid-cols-3 gap-3">
            <div>
              <div className="text-2xs text-gray-600">{__('Engaged visits', 'digispot-ai')}</div>
              <div className="flex items-center gap-1.5 text-2xl font-semibold tabular-nums" style={{ color: tone(d.rate) }}>
                {pct(d.rate)}
                <DeltaChip value={d.delta?.rate_pts} suffix={__(' pts', 'digispot-ai')} />
              </div>
            </div>
            <div>
              <div className="text-2xs text-gray-600">{__('Avg. engagement', 'digispot-ai')}</div>
              <div className="flex items-center gap-1.5 text-2xl font-semibold tabular-nums text-gray-900">
                {secs(d.avg_seconds)}
                <DeltaChip value={d.delta?.avg_seconds ?? null} suffix="s" />
              </div>
            </div>
            <div>
              <div className="text-2xs text-gray-600">{__('Bounce rate', 'digispot-ai')}</div>
              <div className="flex items-center gap-1.5 text-2xl font-semibold tabular-nums text-gray-900">
                {pct(d.bounce)}
                <DeltaChip value={d.delta?.bounce_pts} suffix={__(' pts', 'digispot-ai')} goodWhenDown />
              </div>
            </div>
          </div>
          {d.low_pages.length > 0 && (
            <div className="mt-3">
              <div className="text-3xs font-semibold uppercase tracking-wide text-gray-500">{__('Least engaged pages', 'digispot-ai')}</div>
              <ul className="mt-1 divide-y divide-gray-100">
                {d.low_pages.map((p) => (
                  <li key={p.path} className="flex items-center justify-between gap-2 py-1 text-xs">
                    {p.post_id ? (
                      <Link to={`/seo-audit/${p.post_id}`} className="truncate text-gray-900 hover:text-brand-600 hover:underline" title={p.path}>
                        {p.path}
                      </Link>
                    ) : (
                      <span className="truncate text-gray-900" title={p.path}>
                        {p.path}
                      </span>
                    )}
                    <span className="flex-none tabular-nums text-gray-600">
                      <b className="font-semibold" style={{ color: tone(p.rate) }}>
                        {pct(p.rate)}
                      </b>{' '}
                      · {sprintf(_x('%s visits', '%s: visits', 'digispot-ai'), fmt(p.sessions))}
                    </span>
                  </li>
                ))}
              </ul>
            </div>
          )}
        </>
      ) : (
        <CellFallback state={cell.state} needs="ga4" onRetry={onRetry} emptyText={SYNC} />
      )}
      <div className="mt-auto pt-2.5">
        <SourceChip source="ga4" windowDays={28} />
      </div>
    </div>
  );
}

/** Where rankings are close to paying off, and how visits behave once they land. */
export function KeywordEngagement({ keywords, engagement, onRetry }: { keywords: Overview['keywords']; engagement: Overview['engagement']; onRetry: () => void }) {
  return (
    <div className="grid grid-cols-12 gap-3">
      <QuickWins cell={keywords} onRetry={onRetry} />
      <Engagement cell={engagement} onRetry={onRetry} />
    </div>
  );
}

export default KeywordEngagement;
