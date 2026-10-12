import { useState } from 'react';
import { Link } from 'react-router-dom';
import { Activity, ChevronDown, ChevronRight, ExternalLink, RefreshCw } from 'lucide-react';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { refreshGoogleIncidents, type GoogleIncident } from '../../api/googleApi';
import { useGoogleIncidents } from '../../hooks/useGoogleIncidents';
import { usePeriod } from '../../context/PeriodContext';
import { impactTone, incidentTextParts, kindMeta, shortDate, splitActiveIncidents } from '../../lib/incidents';
import { formatSiteDateTime } from '../../lib/siteDate';
import { interpolate } from '../../lib/i18n';
import { Skeleton } from '../ui/skeleton';
import UpdateImpactPanel from '../gsc-widgets/UpdateImpactPanel';

/**
 * Google Search status on the dashboard: what Google is rolling out right now,
 * recent core/spam updates and outages, and — with Search Console — what each
 * one did to this site's clicks. The feed is public, so every site gets it.
 * Collapsed to one line by default; the line names the active incident.
 */
export default function GoogleSearchStatusWidget() {
  const { period } = usePeriod();
  const { data, loading, reload } = useGoogleIncidents(period);
  const [open, setOpen] = useState<string | null>(null);
  const [expanded, setExpanded] = useState(false);
  const [checking, setChecking] = useState(false);
  const [checkError, setCheckError] = useState<string | null>(null);

  // `active` also carries incidents that ended in the last day; only ongoing ones count as active.
  const { ongoing, recentlyEnded } = splitActiveIncidents(data.active);
  const listedIds = new Set(data.active.map((i) => i.id));
  const recent = data.incidents.filter((i) => !listedIds.has(i.id)).slice(0, 4);
  const rows = [...ongoing, ...recentlyEnded, ...recent];
  const lead = ongoing[0] ?? recentlyEnded[0] ?? data.incidents[0];

  const checkNow = async () => {
    setChecking(true);
    setCheckError(null);
    try {
      await refreshGoogleIncidents();
      reload();
    } catch {
      setCheckError(__("Google's status feed didn't answer. Try again later.", 'digispot-ai'));
    } finally {
      setChecking(false);
    }
  };

  // The heading already says "Google Search status": the summary doesn't repeat it.
  let summary = ongoing.length
    ? sprintf(_n('%d incident active', '%d incidents active', ongoing.length, 'digispot-ai'), ongoing.length)
    : __('No active incidents', 'digispot-ai');
  if (lead) {
    const meta = kindMeta(lead.kind);
    if (ongoing.length) {
      summary += ` · ${sprintf(_x('%1$s: %2$s, since %3$s', '%1$s: incident type, %2$s: Google update name, %3$s: start date', 'digispot-ai'), meta.label, lead.title, shortDate(lead.begin_date))}`;
    } else if (lead.end_date) {
      summary += ` · ${sprintf(_x('last: %1$s, ended %2$s', '%1$s: Google update name, %2$s: date', 'digispot-ai'), lead.title, shortDate(lead.end_date))}`;
    } else {
      summary += ` · ${sprintf(_x('last: %1$s, %2$s', '%1$s: Google update name, %2$s: date', 'digispot-ai'), lead.title, shortDate(lead.begin_date))}`;
    }
  }

  const checkedAt = data.fetch.at ? formatSiteDateTime(data.fetch.at) : '';

  return (
    <section className="rounded-xl border border-gray-200/90 bg-white shadow-xs">
      <button
        type="button"
        onClick={() => setExpanded(!expanded)}
        className="flex w-full items-center gap-2 px-3.5 py-2.5 text-left"
        aria-expanded={expanded}
      >
        <Activity size={14} className={ongoing.length ? 'text-amber-600' : 'text-emerald-600'} />
        <span className="shrink-0 text-xs font-semibold text-gray-800">{__('Google Search status', 'digispot-ai')}</span>
        {loading ? (
          <Skeleton className="h-3 w-40" />
        ) : (
          <span className={`min-w-0 truncate text-xs ${ongoing.length ? 'text-amber-800' : 'text-gray-600'}`}>{summary}</span>
        )}
        <span className="ml-auto shrink-0 text-gray-400">{expanded ? <ChevronDown size={14} /> : <ChevronRight size={14} />}</span>
      </button>

      {expanded && (
        <div className="space-y-2 border-t border-gray-100 px-3.5 py-3">
          {!loading && rows.length === 0 && (
            <p className="text-xs text-gray-500">
              {data.fetch.at
                ? __('Google reported no Search incidents in this period.', 'digispot-ai')
                : __('Google Search status has not been checked yet.', 'digispot-ai')}
            </p>
          )}
          {rows.map((incident) => (
            <IncidentRow
              key={incident.id}
              incident={incident}
              highlight={incident.ongoing}
              showSummary={listedIds.has(incident.id)}
              gscConnected={data.gsc_connected}
              open={open === incident.id}
              onToggle={() => setOpen(open === incident.id ? null : incident.id)}
            />
          ))}

          {!data.gsc_connected && rows.length > 0 && (
            <p className="text-2xs text-gray-600">
              {interpolate(__('See how each update moved your traffic: <link>connect Search Console</link> (free).', 'digispot-ai'), {
                link: (c) => (
                  <Link to="/performance" className="font-semibold text-brand-600 hover:underline">
                    {c}
                  </Link>
                ),
              })}
            </p>
          )}

          <div className="flex flex-wrap items-center gap-3 pt-1 text-2xs text-gray-500">
            {checkedAt && <span>{sprintf(_x('Checked %s', '%s: date and time', 'digispot-ai'), checkedAt)}</span>}
            {data.fetch.status === 'error' && !checkError && (
              <span className="text-amber-700">{__("Google's status feed didn't answer. Try again later.", 'digispot-ai')}</span>
            )}
            <button type="button" onClick={checkNow} disabled={checking} className="inline-flex items-center gap-1 font-medium text-brand-600 hover:text-brand-700 disabled:opacity-50">
              <RefreshCw size={11} className={checking ? 'animate-spin' : ''} /> {checking ? __('Checking…', 'digispot-ai') : __('Check now', 'digispot-ai')}
            </button>
            <a href="https://status.search.google.com/" target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 hover:text-gray-700">
              {__('Google status page', 'digispot-ai')} <ExternalLink size={10} />
            </a>
            {checkError && <span className="text-red-600">{checkError}</span>}
          </div>
        </div>
      )}
    </section>
  );
}

function IncidentRow({
  incident,
  highlight,
  showSummary,
  gscConnected,
  open,
  onToggle,
}: {
  incident: GoogleIncident;
  /** Still rolling out. */
  highlight: boolean;
  /** Ongoing or just ended: show Google's latest update text. */
  showSummary: boolean;
  gscConnected: boolean;
  open: boolean;
  onToggle: () => void;
}) {
  const meta = kindMeta(incident.kind);
  const range = incident.ongoing
    ? sprintf(_x('Since %s · ongoing', '%s: start date', 'digispot-ai'), shortDate(incident.begin_date))
    : sprintf(_x('%1$s – %2$s', '%1$s: start date, %2$s: end date', 'digispot-ai'), shortDate(incident.begin_date), shortDate(incident.end_date ?? incident.begin_date));
  const impact = incident.impact;
  const canOpen = gscConnected && incident.kind !== 'other';

  return (
    <div className={`rounded-lg border ${highlight ? 'border-amber-200 bg-amber-50/40' : 'border-gray-100'} px-2.5 py-2`}>
      <div className="flex flex-wrap items-center gap-2">
        <span className="rounded px-1.5 py-px text-2xs font-semibold" style={{ backgroundColor: meta.fill, color: meta.color }}>
          {meta.label}
        </span>
        <a href={incident.url} target="_blank" rel="noopener noreferrer" className="text-xs font-medium text-gray-900 hover:text-brand-600">
          {incident.title}
        </a>
        <span className="text-2xs text-gray-500">{range}</span>
        <span className="ml-auto flex items-center gap-2">
          <ImpactChip impact={impact} />
          {canOpen && (
            <button type="button" onClick={onToggle} className="text-2xs font-semibold text-brand-600 hover:text-brand-700">
              {open ? __('Hide impact', 'digispot-ai') : __('Your impact', 'digispot-ai')}
            </button>
          )}
        </span>
      </div>
      {showSummary && incident.summary && (
        <p className="mt-1 text-2xs leading-relaxed text-gray-600">
          {incidentTextParts(incident.summary).map((p, i) =>
            p.href ? (
              <a key={i} href={p.href} target="_blank" rel="noopener noreferrer" className="text-brand-600 hover:underline">
                {p.text}
              </a>
            ) : (
              <span key={i}>{p.text}</span>
            )
          )}
        </p>
      )}
      {open && (
        <div className="mt-2">
          <UpdateImpactPanel incidentId={incident.id} />
        </div>
      )}
    </div>
  );
}

function ImpactChip({ impact }: { impact?: GoogleIncident['impact'] }) {
  if (!impact) return null;
  if (impact.status === 'too_early') {
    const n = impact.days_until ?? 1;
    return <span className="text-2xs text-gray-500">{sprintf(_n('Impact in %d day', 'Impact in %d days', n, 'digispot-ai'), n)}</span>;
  }
  if (impact.status !== 'ok' || !impact.change || impact.change.clicks_pct === null) return null;
  const pct = impact.change.clicks_pct;
  const cls = { loss: 'bg-red-50 text-red-700', gain: 'bg-emerald-50 text-emerald-700', flat: 'bg-gray-100 text-gray-600' }[impactTone(pct)];
  return (
    <span className={`rounded px-1.5 py-px text-2xs font-semibold tabular-nums ${cls}`}>
      {sprintf(_x('Clicks %s', '%s: signed percent change, e.g. -12%', 'digispot-ai'), `${pct > 0 ? '+' : ''}${pct.toFixed(1)}%`)}
    </span>
  );
}
