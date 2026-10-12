import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowDownRight, ArrowUpRight, Sparkles, X } from 'lucide-react';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { getIncidentImpact, type IncidentImpactResponse, type ImpactPage } from '../../api/googleApi';
import { interpolate } from '../../lib/i18n';
import { scoreColor } from '../../lib/live-score/colors';
import { impactTone, shortDate } from '../../lib/incidents';
import { AccessBadge } from '../ui/access-badge';
import { Skeleton } from '../ui/skeleton';
import { useAccess } from '../../hooks/useAccess';

const signed = (n: number, digits = 1) => `${n > 0 ? '+' : ''}${n.toFixed(digits)}`;

/** Score shown the same way everywhere in performance views: coloured number, or a dash. */
export function ScoreChip({ score }: { score: number | null }) {
  if (score === null) return <span className="text-2xs text-gray-400">—</span>;
  return (
    <span
      className="inline-flex min-w-[1.75rem] justify-center rounded px-1 py-px text-2xs font-semibold tabular-nums text-white"
      style={{ backgroundColor: scoreColor(score) }}
      title={__('SEO score', 'digispot-ai')}
    >
      {score}
    </span>
  );
}

/**
 * "What did this Google update do to my site?" — before/after clicks and
 * position, plus the pages that lost and gained the most, each one click from
 * its report. Free: computed from this site's own Search Console data.
 */
export default function UpdateImpactPanel({ incidentId, onClose }: { incidentId: string; onClose?: () => void }) {
  const [data, setData] = useState<IncidentImpactResponse | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let alive = true;
    setData(null);
    setError(null);
    getIncidentImpact(incidentId)
      .then((d) => alive && setData(d))
      .catch((e: Error) => alive && setError(e.message));
    return () => {
      alive = false;
    };
  }, [incidentId]);

  return (
    <div className="rounded-xl border border-gray-200 shadow-xs bg-gray-50/60 p-3">
      {onClose && (
        <button type="button" onClick={onClose} className="float-right text-gray-400 hover:text-gray-600" aria-label={__('Close', 'digispot-ai')}>
          <X size={14} />
        </button>
      )}
      {error ? (
        <p className="text-xs text-red-600">{error}</p>
      ) : !data ? (
        <div className="space-y-2">
          <Skeleton className="h-4 w-3/4" />
          <Skeleton className="h-16 w-full" />
        </div>
      ) : !data.connected ? (
        <p className="text-xs text-gray-600">
          {interpolate(__('<link>Connect Search Console</link> (free) to see how this update moved your traffic.', 'digispot-ai'), {
            link: (c) => (
              <Link to="/performance" className="font-semibold text-brand-600 hover:underline">
                {c}
              </Link>
            ),
          })}
        </p>
      ) : (
        <ImpactBody data={data} />
      )}
    </div>
  );
}

function ImpactBody({ data }: { data: IncidentImpactResponse }) {
  const { impact, incident, pages } = data;

  if (!impact || impact.status === 'no_data') {
    return <p className="text-xs text-gray-600">{__('Not enough Search Console history around this update to measure its impact.', 'digispot-ai')}</p>;
  }
  if (impact.status === 'too_early' || !impact.pre || !impact.post || !impact.change) {
    const n = impact.days_until ?? 1;
    return (
      <p className="text-xs text-gray-600">
        {sprintf(_n('Impact appears in %d day, once Search Console reports the days after the update.', 'Impact appears in %d days, once Search Console reports the days after the update.', n, 'digispot-ai'), n)}
      </p>
    );
  }

  const { pre, post, change } = impact;
  const pct = change.clicks_pct;
  const tone = { loss: 'text-red-700', gain: 'text-emerald-700', flat: 'text-gray-900' }[impactTone(pct)];
  const pctText = pct === null ? '—' : `${signed(pct)}%`;
  const bold = { b: (c: string) => <strong className="font-semibold text-gray-900">{c}</strong>, t: (c: string) => <strong className={`font-semibold ${tone}`}>{c}</strong> };

  const headline = impact.ongoing
    ? sprintf(
        _x('<b>%1$s</b> is still rolling out. So far, clicks are <t>%2$s</t> (%3$s → %4$s per day) and average position moved %5$s → %6$s.', '%1$s: Google update name, %2$s: signed percent, %3$s: clicks per day before, %4$s: clicks per day after, %5$s: position before, %6$s: position after', 'digispot-ai'),
        incident.title, pctText, pre.clicks_per_day.toLocaleString(), post.clicks_per_day.toLocaleString(), pre.position.toFixed(1), post.position.toFixed(1)
      )
    : sprintf(
        _x('After <b>%1$s</b>, clicks went <t>%2$s</t> (%3$s → %4$s per day) and average position moved %5$s → %6$s.', '%1$s: Google update name, %2$s: signed percent, %3$s: clicks per day before, %4$s: clicks per day after, %5$s: position before, %6$s: position after', 'digispot-ai'),
        incident.title, pctText, pre.clicks_per_day.toLocaleString(), post.clicks_per_day.toLocaleString(), pre.position.toFixed(1), post.position.toFixed(1)
      );

  return (
    <div className="space-y-3">
      <p className="pr-5 text-sm leading-snug text-gray-700">{interpolate(headline, bold)}</p>
      <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
        <PageList title={__('Lost traffic', 'digispot-ai')} rows={pages?.losers ?? []} tone="loss" />
        <PageList title={__('Gained traffic', 'digispot-ai')} rows={pages?.winners ?? []} tone="gain" />
      </div>
      <p className="text-3xs text-gray-400">
        {sprintf(
          _x('Compared %1$s – %2$s with %3$s – %4$s, per day. Search Console data through %5$s.', '%1$s-%2$s: before range, %3$s-%4$s: after range, %5$s: last data date', 'digispot-ai'),
          shortDate(pre.from), shortDate(pre.to), shortDate(post.from), shortDate(post.to), data.coverage_through ? shortDate(data.coverage_through) : '—'
        )}
      </p>
    </div>
  );
}

function PageList({ title, rows, tone }: { title: string; rows: ImpactPage[]; tone: 'loss' | 'gain' }) {
  const { access } = useAccess();
  const Icon = tone === 'loss' ? ArrowDownRight : ArrowUpRight;
  return (
    <div className="rounded-md border border-gray-200 bg-white">
      <div className={`flex items-center gap-1 border-b border-gray-100 px-2.5 py-1.5 text-2xs font-semibold ${tone === 'loss' ? 'text-red-700' : 'text-emerald-700'}`}>
        <Icon size={12} /> {title}
      </div>
      {rows.length === 0 ? (
        <p className="px-2.5 py-2 text-2xs text-gray-500">{tone === 'loss' ? __('No page lost meaningful traffic.', 'digispot-ai') : __('No page gained meaningful traffic.', 'digispot-ai')}</p>
      ) : (
        <ul className="divide-y divide-gray-50">
          {rows.slice(0, 6).map((r) => (
            <li key={r.page_key} className="flex items-center gap-2 px-2.5 py-1.5">
              <ScoreChip score={r.score} />
              <div className="min-w-0 flex-1">
                {r.post_id ? (
                  <Link to={`/seo-audit/${r.post_id}`} className="block truncate text-xs font-medium text-gray-900 hover:text-brand-600" title={r.url}>
                    {r.title}
                  </Link>
                ) : (
                  <span className="block truncate text-xs text-gray-700" title={r.url}>
                    {r.title}
                  </span>
                )}
                <span className="text-3xs tabular-nums text-gray-500">
                  {sprintf(_x('%1$s → %2$s clicks/day', '%1$s: before, %2$s: after', 'digispot-ai'), r.clicks_before.toLocaleString(), r.clicks_after.toLocaleString())}
                  {r.position_before !== null && r.position_after !== null &&
                    ` · ${sprintf(_x('pos %1$s → %2$s', '%1$s: position before, %2$s: position after', 'digispot-ai'), r.position_before.toFixed(1), r.position_after.toFixed(1))}`}
                </span>
              </div>
              {tone === 'loss' && r.post_id && (
                <Link
                  to={`/seo-audit/${r.post_id}`}
                  className="inline-flex shrink-0 items-center gap-1 rounded border border-brand-200 px-1.5 py-0.5 text-2xs font-medium text-brand-700 hover:bg-brand-50"
                  title={__('Open the page report and apply AI fixes', 'digispot-ai')}
                >
                  <Sparkles size={10} /> {__('Fix with AI', 'digispot-ai')}
                  <AccessBadge requires="credits:ai" locked={!access?.account} />
                </Link>
              )}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
