import React from 'react';
import { Link } from 'react-router-dom';
import { ArrowDown, ArrowUp, RotateCw } from 'lucide-react';
import { __ } from '@wordpress/i18n';
import { InfoTooltip } from '../ui/info-tooltip';
import type { CellState } from '../../api/overviewApi';

/** Shared Overview chrome: question bands, cell anatomy, delta chips, share bars and the per-cell states. */

/** Chart and bar colours from the plugin's own palette (brand blue, WP-native status colours, grays). */
export const HUE = {
  brand: '#2271b1',
  brandLight: '#72aee6',
  brandDeep: '#1b5589',
  green: '#00a32a',
  amber: '#dba617',
  red: '#d63638',
  gray: '#a7aaad',
  grayDark: '#646970',
} as const;

/** Internal SPA route → router Link; anything absolute (wp-admin, the site) → a plain anchor. */
export function OLink({ to, className, children, title, external }: { to: string; className?: string; children: React.ReactNode; title?: string; external?: boolean }) {
  if (/^https?:\/\//.test(to)) {
    return (
      <a href={to} className={className} title={title} {...(external ? { target: '_blank', rel: 'noopener noreferrer' } : {})}>
        {children}
      </a>
    );
  }
  return (
    <Link to={to} className={className} title={title}>
      {children}
    </Link>
  );
}

const DOOR = 'whitespace-nowrap text-2xs font-medium text-gray-500 hover:text-brand-600 transition-colors';

/** A band: the question it answers and a quiet door into the feature's home, then its cells. */
export function Band({ question, to, cta, children }: { question: string; to?: string; cta?: string; children: React.ReactNode }) {
  return (
    <section className="space-y-2" aria-label={question}>
      <div className="flex items-center justify-between gap-3">
        <h2 className="text-sm font-semibold tracking-tight text-gray-900">{question}</h2>
        {to && cta && (
          <OLink to={to} className={DOOR}>
            {cta} →
          </OLink>
        )}
      </div>
      {children}
    </section>
  );
}

/** White hairline cell. */
export const CELL = 'min-w-0 rounded-card border border-gray-200 bg-white p-3';

/** Uppercase cell label with an (i) explanation and an optional right-hand door. */
export function CellHead({ label, info, to, cta, right }: { label: React.ReactNode; info?: string; to?: string; cta?: string; right?: React.ReactNode }) {
  return (
    <div className="flex min-h-5 items-center justify-between gap-2">
      <span className="flex min-w-0 items-center gap-1">
        <span className="truncate text-2xs font-semibold uppercase tracking-wide text-gray-500">{label}</span>
        {info && <InfoTooltip content={info} />}
      </span>
      {right}
      {!right && to && (
        <OLink to={to} className={DOOR}>
          {cta ?? __('Open', 'digispot-ai')} →
        </OLink>
      )}
    </div>
  );
}

/** Change vs the prior period. Colour follows good or bad, not up or down. */
export function DeltaChip({ value, suffix = '%', goodWhenDown, className = '' }: { value: number | null | undefined; suffix?: string; goodWhenDown?: boolean; className?: string }) {
  if (value == null || value === 0) return null;
  const good = goodWhenDown ? value < 0 : value > 0;
  const Arrow = value > 0 ? ArrowUp : ArrowDown;
  return (
    <span
      className={`inline-flex items-center gap-0.5 rounded px-1.5 py-px text-2xs font-semibold tabular-nums ${
        good ? 'bg-green-50 text-green-700' : 'bg-red-50 text-red-700'
      } ${className}`}
    >
      <Arrow size={11} strokeWidth={3} aria-hidden />
      {Math.round(Math.abs(value) * 10) / 10}
      {suffix}
    </span>
  );
}

/** A big number over a short label; the whole block links to the exact list when `to` is given. */
export function Stat({ v, k, to, title }: { v: React.ReactNode; k: string; to?: string; title?: string }) {
  const body = (
    <>
      <div className="text-xl font-semibold leading-tight tabular-nums text-gray-900">{v}</div>
      <div className="text-2xs text-gray-600">{k}</div>
    </>
  );
  return to ? (
    <OLink to={to} className="-m-1 block min-w-0 rounded p-1 hover:bg-gray-50" title={title}>
      {body}
    </OLink>
  ) : (
    <div className="min-w-0" title={title}>
      {body}
    </div>
  );
}

export interface Segment {
  key: string;
  share: number;
  color: string;
  label: string;
}

/** 0–1 share to "12%"; under half a percent reads "<1%" instead of a misleading 0. */
export function pct(share: number | null | undefined): string {
  const s = Number(share) || 0;
  if (s <= 0) return '0%';
  return s < 0.005 ? '<1%' : `${Math.round(s * 100)}%`;
}

/** Stacked 100% bar. Non-zero segments keep a small floor so a 2% slice stays visible. */
export function ShareBar({ segments, className = '' }: { segments: Segment[]; className?: string }) {
  const live = segments.filter((s) => s.share > 0);
  return (
    <div className={`flex h-2.5 w-full gap-0.5 overflow-hidden rounded-full bg-gray-100 ${className}`} role="img" aria-label={live.map((s) => `${s.label} ${pct(s.share)}`).join(', ')}>
      {live.map((s) => (
        <span key={s.key} className="h-full min-w-[5px]" style={{ flexGrow: s.share, flexBasis: 0, background: s.color }} title={`${s.label} ${pct(s.share)}`} />
      ))}
    </div>
  );
}

/** Thin single-value bar (0–1). */
export function ThinBar({ share, color = HUE.brand }: { share: number; color?: string }) {
  return (
    <span className="block h-1.5 overflow-hidden rounded-full bg-gray-100">
      <span className="block h-full rounded-full" style={{ width: `${Math.max(share > 0 ? 2 : 0, Math.min(100, share * 100))}%`, background: color }} />
    </span>
  );
}

/** Legend dot + label (+ value). */
export function Swatch({ color, label, value }: { color: string; label: string; value?: string }) {
  return (
    <span className="inline-flex items-center gap-1.5 text-2xs text-gray-600">
      <i className="h-2 w-2 shrink-0 rounded-sm" style={{ background: color }} />
      {label}
      {value && <b className="font-semibold tabular-nums text-gray-900">{value}</b>}
    </span>
  );
}

const SETUP_COPY: Record<'gsc' | 'ga4' | 'account', { text: string; to: string }> = {
  gsc: { text: __('Connect Search Console (free)', 'digispot-ai'), to: '/settings/connections' },
  ga4: { text: __('Connect Google Analytics (free)', 'digispot-ai'), to: '/settings/connections' },
  account: { text: __('Connect a free Digispot AI account', 'digispot-ai'), to: '/settings/connections' },
};

/**
 * What a cell shows when it has no data: one line and one link, an inline
 * retry on error, or the audit button when nothing is audited yet.
 * Returns null for the `ok` state so the caller renders its content.
 */
export function CellFallback({
  state,
  needs,
  emptyText,
  hint,
  onRetry,
  onRunAudit,
}: {
  state: CellState | undefined;
  needs?: 'gsc' | 'ga4' | 'account';
  emptyText?: string;
  /** One line on what this cell will show once connected; keeps an empty tile from reading as a blank hole. */
  hint?: string;
  onRetry?: () => void;
  onRunAudit?: () => void;
}) {
  if (!state || state === 'ok') return null;
  const line = 'mt-2 text-xs text-gray-600';
  if (state === 'error') {
    return (
      <p className={`${line} flex items-center gap-1.5`}>
        {__('Could not load', 'digispot-ai')}
        {onRetry && (
          <button type="button" onClick={onRetry} className="inline-flex items-center gap-1 font-medium text-brand-600 hover:underline">
            <RotateCw size={11} aria-hidden /> {__('Retry', 'digispot-ai')}
          </button>
        )}
      </p>
    );
  }
  if (state === 'not_connected' && needs) {
    return (
      <>
        {hint && <p className="mt-2 text-xs leading-5 text-gray-500">{hint}</p>}
        <p className={line}>
          <Link to={SETUP_COPY[needs].to} className="font-medium text-brand-600 hover:underline">
            {SETUP_COPY[needs].text} →
          </Link>
        </p>
      </>
    );
  }
  if (state === 'no_audit') {
    return (
      <p className={line}>
        {onRunAudit ? (
          <button type="button" onClick={onRunAudit} className="font-medium text-brand-600 hover:underline">
            {__('Run your first audit', 'digispot-ai')} →
          </button>
        ) : (
          <Link to="/seo-audit" className="font-medium text-brand-600 hover:underline">
            {__('Run your first audit', 'digispot-ai')} →
          </Link>
        )}
      </p>
    );
  }
  return <p className={line}>{emptyText ?? __('No data yet.', 'digispot-ai')}</p>;
}

export const fmt = (n: number | null | undefined) => (n == null ? '—' : Number(n).toLocaleString());
