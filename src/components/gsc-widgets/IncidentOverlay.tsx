import { ReferenceArea } from 'recharts';
import { ExternalLink } from 'lucide-react';
import { __, _x, sprintf } from '@wordpress/i18n';
import type { ReactNode } from 'react';
import { incidentsOn, kindMeta, shortDate, type OverlayRange } from '../../lib/incidents';
import type { GoogleIncident } from '../../api/googleApi';

/**
 * Shaded bands for Google Search incidents. Returned as elements (not a
 * component) because Recharts only renders its own children types.
 */
export function incidentAreas(ranges: OverlayRange[], yAxisId?: string) {
  return ranges.map((r) => {
    const meta = kindMeta(r.kind);
    return (
      <ReferenceArea
        key={r.id}
        x1={r.x1}
        x2={r.x2}
        {...(yAxisId ? { yAxisId } : {})}
        fill={meta.fill}
        fillOpacity={0.6}
        stroke={meta.color}
        strokeOpacity={0.35}
        ifOverflow="hidden"
        label={{ value: meta.label, position: r.atEnd ? 'insideTopRight' : 'insideTop', fill: meta.color, fontSize: 10, fontWeight: 600 }}
      />
    );
  });
}

interface IncidentLegendProps {
  ranges: OverlayRange[];
  incidents: GoogleIncident[];
  /** When given, chips open this site's impact instead of Google's status page. */
  onSelect?: (id: string) => void;
  selectedId?: string | null;
}

function rangeText(incident: GoogleIncident): string {
  return incident.ongoing
    ? sprintf(_x('since %s · still rolling out', '%s: start date', 'digispot-ai'), shortDate(incident.begin_date))
    : sprintf(_x('%1$s – %2$s', '%1$s: start date, %2$s: end date', 'digispot-ai'), shortDate(incident.begin_date), shortDate(incident.end_date ?? incident.begin_date));
}

/**
 * Tooltip heading for a chart day: the date, plus every Google update running
 * that day, so hovering a shaded band says what it is.
 */
export function incidentTooltipLabel(date: string, incidents: GoogleIncident[], dateText: ReactNode): ReactNode {
  const running = incidentsOn(String(date), incidents);
  if (!running.length) return dateText;
  return (
    <>
      <span>{dateText}</span>
      {running.map((i) => {
        const meta = kindMeta(i.kind);
        return (
          <span key={i.id} style={{ display: 'block', marginTop: 4, color: meta.color, fontWeight: 600 }}>
            {sprintf(_x('%1$s: %2$s', '%1$s: update type, e.g. Core update, %2$s: Google update name', 'digispot-ai'), meta.label, i.title)}
            <span style={{ display: 'block', color: '#6b7280', fontWeight: 400 }}>{rangeText(i)}</span>
          </span>
        );
      })}
    </>
  );
}

/** Chips under a chart naming each shaded band. */
export function IncidentLegend({ ranges, incidents, onSelect, selectedId }: IncidentLegendProps) {
  if (!ranges.length) return null;
  const byId = new Map(incidents.map((i) => [i.id, i]));
  return (
    <div className="mt-2 flex flex-wrap items-center gap-1.5">
      <span className="text-2xs font-medium text-gray-500">{__('Google updates:', 'digispot-ai')}</span>
      {ranges.map((r) => {
        const incident = byId.get(r.id);
        if (!incident) return null;
        const meta = kindMeta(r.kind);
        const range = rangeText(incident);
        const chip = (
          <>
            <span className="h-2 w-2 rounded-sm" style={{ backgroundColor: meta.color }} aria-hidden />
            <span className="font-medium text-gray-800">{incident.title}</span>
            <span className="text-gray-500">{range}</span>
          </>
        );
        const cls = `inline-flex items-center gap-1 rounded border px-1.5 py-0.5 text-2xs transition-colors ${
          selectedId === r.id ? 'border-brand-300 bg-brand-50' : 'border-gray-200 bg-white hover:border-gray-300'
        }`;
        return onSelect ? (
          <button key={r.id} type="button" className={cls} onClick={() => onSelect(r.id)} title={__('See what this update did to your traffic', 'digispot-ai')}>
            {chip}
          </button>
        ) : (
          <a key={r.id} href={incident.url} target="_blank" rel="noopener noreferrer" className={cls}>
            {chip}
            <ExternalLink size={10} className="text-gray-400" />
          </a>
        );
      })}
    </div>
  );
}
