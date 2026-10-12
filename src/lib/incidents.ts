import { __ } from '@wordpress/i18n';
import type { GoogleIncident, IncidentKind } from '../api/googleApi';
import { formatSiteShortDay } from './siteDate';

export interface KindMeta {
  label: string;
  color: string;
  fill: string;
}

/** Labels and chart colours per incident kind. A function so labels translate at render time. */
export function kindMeta(kind: IncidentKind): KindMeta {
  switch (kind) {
    case 'core_update':
      return { label: __('Core update', 'digispot-ai'), color: '#7c3aed', fill: '#ede9fe' };
    case 'spam_update':
      return { label: __('Spam update', 'digispot-ai'), color: '#d97706', fill: '#fef3c7' };
    case 'ranking_update':
      return { label: __('Ranking update', 'digispot-ai'), color: '#2563eb', fill: '#dbeafe' };
    case 'disruption':
      return { label: __('Outage', 'digispot-ai'), color: '#dc2626', fill: '#fee2e2' };
    default:
      return { label: __('Notice', 'digispot-ai'), color: '#6b7280', fill: '#f3f4f6' };
  }
}

export interface OverlayRange {
  id: string;
  kind: IncidentKind;
  title: string;
  x1: string;
  x2: string;
  /** Band touches the chart's right edge (label must anchor right or it gets clipped). */
  atEnd: boolean;
}

/**
 * Map incidents onto a chart's dates. Recharts categorical axes need x1/x2 to
 * be values that exist in the series, so each range is clamped inward to the
 * nearest dates present; incidents entirely outside the series are dropped.
 * An ongoing incident runs to the last date in the series.
 *
 * @param seriesDates sorted YYYY-MM-DD dates of the chart
 */
export function overlayRanges(incidents: GoogleIncident[], seriesDates: string[]): OverlayRange[] {
  if (!seriesDates.length) return [];
  const first = seriesDates[0];
  const last = seriesDates[seriesDates.length - 1];
  const out: OverlayRange[] = [];
  for (const i of incidents) {
    const start = i.begin_date;
    const end = i.end_date ?? last;
    if (end < first || start > last) continue;
    const x1 = seriesDates.find((d) => d >= start);
    const x2 = [...seriesDates].reverse().find((d) => d <= end);
    if (!x1 || !x2 || x1 > x2) continue;
    out.push({ id: i.id, kind: i.kind, title: i.title, x1, x2, atEnd: x2 === last });
  }
  return out;
}

/** Incidents running on a given YYYY-MM-DD day (ongoing ones run to today). */
export function incidentsOn(date: string, incidents: GoogleIncident[]): GoogleIncident[] {
  return incidents.filter((i) => i.begin_date <= date && (i.end_date === null || date <= i.end_date));
}

export type TextPart = { text: string; href?: string };

/** Split Google's "<https://…>" link form into text and link parts (no HTML injection). */
export function incidentTextParts(text: string): TextPart[] {
  const parts: TextPart[] = [];
  const re = /<(https:\/\/[^>\s]+)>/g;
  let last = 0;
  let m: RegExpExecArray | null;
  while ((m = re.exec(text)) !== null) {
    if (m.index > last) parts.push({ text: text.slice(last, m.index) });
    parts.push({ text: m[1].replace(/^https:\/\/(www\.)?/, ''), href: m[1] });
    last = m.index + m[0].length;
  }
  if (last < text.length) parts.push({ text: text.slice(last) });
  return parts;
}

/** "Sep 24" in the site's language, from a YYYY-MM-DD date (no timezone shift). */
export function shortDate(ymd: string): string {
  return formatSiteShortDay(ymd);
}

/**
 * Split the API's `active` list: incidents Google still reports as ongoing,
 * and ones that ended within the last day (kept there so a just-finished
 * rollout stays visible). Only the first group is "active".
 */
export function splitActiveIncidents(active: GoogleIncident[]): { ongoing: GoogleIncident[]; recentlyEnded: GoogleIncident[] } {
  return {
    ongoing: active.filter((i) => i.ongoing),
    recentlyEnded: active.filter((i) => !i.ongoing),
  };
}

/** Direction of a clicks change around an update: ±5% or more counts as a real move. */
export function impactTone(pct: number | null): 'loss' | 'gain' | 'flat' {
  if (pct === null) return 'flat';
  return pct <= -5 ? 'loss' : pct >= 5 ? 'gain' : 'flat';
}
