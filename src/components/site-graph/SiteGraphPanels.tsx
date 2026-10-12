import { useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { AlertTriangle, ChevronDown, ChevronRight, ExternalLink, FileSearch, Network, Pencil, RefreshCw, X } from 'lucide-react';
import { Button } from '../ui/button';
import { Skeleton } from '../ui/skeleton';
import LinkSuggestionList from '../links/LinkSuggestionList';
import { valueLabel } from '../../lib/i18n';
import { gradeColor } from '../../lib/live-score/colors';
import type { GraphCluster, GraphPageNode, SiteGraph } from '../../api/siteGraphApi';
import { NOINDEX_COLOR, RING, SLATE, UNCLUSTERED_HINT, coverageNote, type Index, type Overlay } from './model';

/* ------------------------------------------------------------------ */
/* Shared bits                                                         */
/* ------------------------------------------------------------------ */

export interface PageActions {
  openAudit: (pageId: string) => void;
  editUrl: (pageId: string) => string | null;
  viewUrl: (pageId: string) => string | null;
  selectPage: (pageId: string) => void;
  selectCluster: (clusterId: string) => void;
}

export function GradeDot({ grade, className = '' }: { grade: string | null | undefined; className?: string }) {
  return <span className={`inline-block h-2 w-2 shrink-0 rounded-full ${className}`} style={{ background: gradeColor(grade) }} aria-hidden />;
}

export function GradeBadge({ grade }: { grade: string | null }) {
  const tone =
    grade === 'excellent' || grade === 'good'
      ? 'bg-green-50 text-green-700 border-green-200'
      : grade === 'needs_improvement'
        ? 'bg-amber-50 text-amber-700 border-amber-200'
        : grade === 'poor'
          ? 'bg-red-50 text-red-700 border-red-200'
          : 'bg-gray-50 text-gray-600 border-gray-200';
  return (
    <span className={`inline-flex items-center rounded-full border px-2 py-0.5 text-3xs font-medium ${tone}`}>
      {grade ? valueLabel(grade) : __('Not audited', 'digispot-ai')}
    </span>
  );
}

function RowActions({ pageId, a }: { pageId: string; a: PageActions }) {
  const edit = a.editUrl(pageId);
  const view = a.viewUrl(pageId);
  const icon = 'inline-flex h-6 w-6 items-center justify-center rounded text-gray-500 hover:bg-gray-100 hover:text-gray-900';
  return (
    <span className="flex shrink-0 items-center">
      <button type="button" className={icon} onClick={() => a.openAudit(pageId)} title={__('Open audit', 'digispot-ai')} aria-label={__('Open audit', 'digispot-ai')}>
        <FileSearch size={13} />
      </button>
      {edit && (
        <a className={icon} href={edit} title={__('Edit post', 'digispot-ai')} aria-label={__('Edit post', 'digispot-ai')}>
          <Pencil size={12} />
        </a>
      )}
      {view && (
        <a className={icon} href={view} target="_blank" rel="noreferrer" title={__('View page', 'digispot-ai')} aria-label={__('View page', 'digispot-ai')}>
          <ExternalLink size={12} />
        </a>
      )}
    </span>
  );
}

function Stat({ label, value }: { label: string; value: React.ReactNode }) {
  return (
    <div className="min-w-0 rounded-md border border-gray-200 bg-[#f6f7f7] px-2 py-1.5">
      <div className="truncate text-3xs text-gray-500">{label}</div>
      <div className="text-sm font-semibold tabular-nums text-gray-900">{value}</div>
    </div>
  );
}

/* ------------------------------------------------------------------ */
/* KPI strip                                                           */
/* ------------------------------------------------------------------ */

export function KpiStrip({
  data,
  orphanTotal,
  overlay,
  onOverlay,
}: {
  data: SiteGraph;
  orphanTotal: number;
  overlay: Overlay | null;
  onOverlay: (o: Overlay | null) => void;
}) {
  const pages = data.stats.by_type.page ?? 0;
  const tiles: { label: string; value: number; overlay?: Overlay; tone: 'neutral' | 'warning' | 'critical' }[] = [
    { label: __('Pages', 'digispot-ai'), value: pages, tone: 'neutral' },
    { label: __('Clusters', 'digispot-ai'), value: data.clusters.filter((c) => c.id !== 'c0').length, tone: 'neutral' },
    { label: __('Internal links', 'digispot-ai'), value: data.stats.by_relation.links_to ?? 0, tone: 'neutral' },
    { label: __('Orphan pages', 'digispot-ai'), value: orphanTotal, overlay: 'orphans', tone: 'critical' },
    { label: __('Clusters without a pillar', 'digispot-ai'), value: data.insights.no_pillar_clusters.length, overlay: 'nopillar', tone: 'warning' },
    { label: __('Keyword mismatches', 'digispot-ai'), value: data.insights.declared_vs_actual.length, overlay: 'declared', tone: 'warning' },
    { label: __('Competing pages', 'digispot-ai'), value: data.insights.cannibal_pairs.length, overlay: 'cannibal', tone: 'warning' },
  ];
  return (
    <div className="mb-3 grid grid-cols-2 gap-2 sm:grid-cols-4 xl:grid-cols-7">
      {tiles.map((t) => {
        const active = !!t.overlay && overlay === t.overlay;
        const problem = t.tone !== 'neutral' && t.value > 0;
        const valueColor = !problem ? 'text-gray-900' : t.tone === 'critical' ? 'text-[#d63638]' : 'text-[#996800]';
        const body = (
          <>
            <div className="truncate text-3xs font-medium text-gray-500">{t.label}</div>
            <div className={`text-lg font-semibold leading-tight tabular-nums ${valueColor}`}>{t.value.toLocaleString()}</div>
          </>
        );
        const base = 'min-w-0 rounded-lg border bg-white px-3 py-2 text-left';
        return t.overlay ? (
          <button
            key={t.label}
            type="button"
            aria-pressed={active}
            onClick={() => onOverlay(active ? null : t.overlay!)}
            title={(t.overlay === 'orphans' ? coverageNote(data) : null) ?? __('Highlight on the map', 'digispot-ai')}
            className={`${base} transition-colors ${active ? 'border-brand-500 ring-2 ring-brand-500/20' : 'border-gray-200 hover:border-gray-300'} ${
              problem ? (t.tone === 'critical' ? 'border-l-2 border-l-[#d63638]' : 'border-l-2 border-l-[#dba617]') : ''
            }`}
          >
            {body}
          </button>
        ) : (
          <div key={t.label} className={`${base} border-gray-200`}>
            {body}
          </div>
        );
      })}
    </div>
  );
}

/* ------------------------------------------------------------------ */
/* Legend                                                              */
/* ------------------------------------------------------------------ */

export function Legend({ colorBy, clusters, data, ix }: { colorBy: 'grade' | 'cluster'; clusters: boolean; data: SiteGraph; ix: Index }) {
  const dot = (c: string) => <span className="inline-block h-2.5 w-2.5 shrink-0 rounded-full" style={{ background: c }} aria-hidden />;
  const named = data.clusters.filter((c) => c.id !== 'c0');
  const shown = named.slice(0, 6);
  const other = named.length > 6 || data.clusters.some((c) => c.id === 'c0');
  return (
    <div className="flex flex-wrap items-center gap-x-3.5 gap-y-1 border-t border-gray-200 px-3 py-1.5 text-3xs text-gray-600">
      {colorBy === 'grade' ? (
        <>
          <span className="inline-flex items-center gap-1">{dot(gradeColor('good'))}{__('Good', 'digispot-ai')}</span>
          <span className="inline-flex items-center gap-1">{dot('#dba617')}{__('Needs work', 'digispot-ai')}</span>
          <span className="inline-flex items-center gap-1">{dot('#d63638')}{__('Poor', 'digispot-ai')}</span>
          <span className="inline-flex items-center gap-1">{dot('#94a3b8')}{__('Not audited', 'digispot-ai')}</span>
        </>
      ) : (
        <>
          {shown.map((c) => (
            <span key={c.id} className="inline-flex max-w-[160px] items-center gap-1">
              {dot(ix.clusterColor.get(c.id) ?? SLATE)}
              <span className="truncate">{c.label}</span>
            </span>
          ))}
          {other && <span className="inline-flex items-center gap-1">{dot(SLATE)}{__('Other', 'digispot-ai')}</span>}
        </>
      )}
      <span className="text-gray-300" aria-hidden>|</span>
      <span className="inline-flex items-center gap-1">
        <span className="inline-block h-3 w-3 rounded-full border-2 bg-gray-300" style={{ borderColor: RING }} aria-hidden />
        {clusters ? __('Ring: has a pillar', 'digispot-ai') : __('Ring: pillar', 'digispot-ai')}
      </span>
      <span className="inline-flex items-center gap-1">
        <span className="inline-block h-3 w-3 rounded-full border-2 border-gray-400 bg-white" aria-hidden />
        {__('Hollow: orphan', 'digispot-ai')}
      </span>
      <span className="inline-flex items-center gap-1">{dot(NOINDEX_COLOR)}{__('Grey: noindex', 'digispot-ai')}</span>
      {colorBy === 'cluster' && !clusters && (
        <span className="inline-flex items-center gap-1">
          <span className="inline-block h-3 w-3 rounded-full border-2 bg-[#2a78d6]" style={{ borderColor: gradeColor('good') }} aria-hidden />
          {__('Outer ring: audit grade', 'digispot-ai')}
        </span>
      )}
      <span>{__('Line width: link count', 'digispot-ai')}</span>
    </div>
  );
}

/* ------------------------------------------------------------------ */
/* Hover card                                                          */
/* ------------------------------------------------------------------ */

export function HoverCard({ data, ix, id, clusterId }: { data: SiteGraph; ix: Index; id: string; clusterId?: string }) {
  const p = ix.pageById.get(id);
  if (p) {
    const cluster = ix.clusterById.get(p.cluster ?? '');
    const q = ix.queries.get(p.id) ?? [];
    const impressions = q.reduce((sum, r) => sum + r.impressions, 0);
    const mismatch = data.insights.declared_vs_actual.some((d) => d.page === p.id);
    const variant = data.insights.close_variants?.find((d) => d.page === p.id);
    const competing = data.insights.cannibal_pairs.some((c) => c.a === p.id || c.b === p.id);
    const sitewideIn = (ix.inbound.get(p.id) ?? []).length && ix.sitewide.has(p.id);
    const path = p.url.replace(/^https?:\/\/[^/]+/, '') || '/';
    const flag = (text: string, tone: string) => <span className={`rounded-full border px-1.5 text-3xs font-medium ${tone}`}>{text}</span>;
    return (
      <div className="space-y-1.5">
        <div>
          <div className="line-clamp-2 font-semibold leading-snug text-gray-900">{ix.labels.get(p.id)}</div>
          <div className="truncate font-mono text-3xs text-gray-500">{path}</div>
        </div>
        <div className="flex flex-wrap items-center gap-1">
          {cluster && (
            <span className="inline-flex max-w-[140px] items-center gap-1 rounded-full border border-gray-200 px-1.5 text-3xs text-gray-700">
              <span className="h-2 w-2 shrink-0 rounded-full" style={{ background: ix.clusterColor.get(cluster.id) ?? SLATE }} aria-hidden />
              <span className="truncate">{cluster.label}</span>
            </span>
          )}
          <GradeBadge grade={p.grade} />
          {p.score != null && <span className="text-3xs tabular-nums text-gray-500">{p.score}/100</span>}
          {ix.pillars.has(p.id) && flag(__('Pillar', 'digispot-ai'), 'border-gray-300 text-gray-700')}
          {ix.orphans.has(p.id) && flag(__('Orphan', 'digispot-ai'), 'border-red-200 bg-red-50 text-red-700')}
          {p.noindex && flag(__('Noindex', 'digispot-ai'), 'border-gray-200 bg-gray-50 text-gray-600')}
          {mismatch && flag(__('Keyword mismatch', 'digispot-ai'), 'border-amber-200 bg-amber-50 text-[#996800]')}
          {competing && flag(__('Competing', 'digispot-ai'), 'border-amber-200 bg-amber-50 text-[#996800]')}
        </div>
        <dl className="grid grid-cols-2 gap-x-3 gap-y-0.5 text-3xs">
          <dt className="text-gray-500">{__('Authority', 'digispot-ai')}</dt>
          <dd className="text-right tabular-nums text-gray-900">{sprintf(__('#%1$d of %2$d', 'digispot-ai'), ix.authorityRank.get(p.id) ?? 0, ix.pages.length)}</dd>
          <dt className="text-gray-500">{__('Links in / out', 'digispot-ai')}</dt>
          <dd className="text-right tabular-nums text-gray-900">
            {p.inbound} / {p.outbound}
            {sitewideIn ? <span className="text-gray-400"> {__('(sitewide)', 'digispot-ai')}</span> : null}
          </dd>
          {data.has_gsc && (
            <>
              <dt className="text-gray-500">{sprintf(__('Clicks · %dd', 'digispot-ai'), data.window_days)}</dt>
              <dd className="text-right tabular-nums text-gray-900">{p.clicks.toLocaleString()}</dd>
              <dt className="text-gray-500">{__('Impressions', 'digispot-ai')}</dt>
              <dd className="text-right tabular-nums text-gray-900">{impressions.toLocaleString()}</dd>
            </>
          )}
        </dl>
        {q[0] && (
          <div className="truncate text-3xs text-gray-700">
            {sprintf(__('Top search: “%1$s” · pos %2$s', 'digispot-ai'), q[0].query, q[0].position != null ? String(q[0].position) : '—')}
          </div>
        )}
        {p.target_source === 'h1' && p.target && (
          <div className="truncate text-3xs text-gray-700">{sprintf(__('Targets (H1): “%s”', 'digispot-ai'), p.target)}</div>
        )}
        {p.focus && (
          <div className={`truncate text-3xs ${mismatch ? 'text-[#996800]' : 'text-gray-700'}`}>
            {mismatch
              ? sprintf(__('Focus “%s”: not among its searches', 'digispot-ai'), p.focus)
              : variant
                ? sprintf(__('Focus “%s”: close variant', 'digispot-ai'), p.focus)
                : sprintf(__('Focus “%s” ✓', 'digispot-ai'), p.focus)}
          </div>
        )}
        <div className="border-t border-gray-100 pt-1 text-3xs text-gray-400">{__('Click for details · Double-click to open audit', 'digispot-ai')}</div>
      </div>
    );
  }
  const c = clusterId ? ix.clusterById.get(clusterId) : null;
  if (c) {
    const inside = new Set((ix.byCluster.get(c.id) ?? []).map((m) => m.id));
    let internal = 0;
    let inn = 0;
    let out = 0;
    for (const l of ix.links) {
      const s = inside.has(l.source);
      const t = inside.has(l.target);
      if (s && t) internal++;
      else if (s) out++;
      else if (t) inn++;
    }
    return (
      <div className="space-y-1">
        <div className="flex items-center gap-1.5 font-semibold text-gray-900">
          <span className="h-2.5 w-2.5 rounded-full" style={{ background: ix.clusterColor.get(c.id) ?? SLATE }} aria-hidden />
          {c.label}
        </div>
        {c.id === 'c0' && <div className="text-3xs text-gray-500">{UNCLUSTERED_HINT}</div>}
        <dl className="grid grid-cols-2 gap-x-3 gap-y-0.5 text-3xs">
          <dt className="text-gray-500">{__('Pages', 'digispot-ai')}</dt>
          <dd className="text-right tabular-nums">{c.size}</dd>
          <dt className="text-gray-500">{__('Links inside / in / out', 'digispot-ai')}</dt>
          <dd className="text-right tabular-nums">
            {internal} / {inn} / {out}
          </dd>
          {data.has_gsc && (
            <>
              <dt className="text-gray-500">{__('Clicks', 'digispot-ai')}</dt>
              <dd className="text-right tabular-nums">{c.clicks.toLocaleString()}</dd>
            </>
          )}
        </dl>
        {c.id !== 'c0' && c.keywords && c.keywords.length > 0 && (
          <div className="truncate text-3xs text-gray-700">{sprintf(__('Grouped by: %s', 'digispot-ai'), c.keywords.slice(0, 3).join(', '))}</div>
        )}
        {c.id !== 'c0' && (
          <div className="truncate text-3xs text-gray-700">
            {c.pillar_title ? sprintf(__('Pillar: %s', 'digispot-ai'), c.pillar_title) : __('No pillar page', 'digispot-ai')}
          </div>
        )}
        {c.head_query && <div className="truncate text-3xs text-gray-700">{sprintf(__('Top search: “%s”', 'digispot-ai'), c.head_query)}</div>}
        <div className="border-t border-gray-100 pt-1 text-3xs text-gray-400">{__('Click for details · Double-click to open in place', 'digispot-ai')}</div>
      </div>
    );
  }
  const other = data.nodes.find((n) => n.id === id);
  return other ? <div className="font-medium text-gray-900">{other.label}</div> : null;
}

/* ------------------------------------------------------------------ */
/* State cards                                                         */
/* ------------------------------------------------------------------ */

export function GraphStateCard({ kind, message, onRetry }: { kind: 'building' | 'empty' | 'failed'; message?: string; onRetry?: () => void }) {
  if (kind === 'building') {
    return (
      <div className="space-y-3" aria-busy="true">
        <div className="flex items-center gap-2 text-sm text-gray-600">
          <RefreshCw size={14} className="animate-spin text-brand-500" />
          {__('Building your site graph from pages, links and search data…', 'digispot-ai')}
        </div>
        <div className="grid grid-cols-2 gap-2 sm:grid-cols-4 xl:grid-cols-7">
          {Array.from({ length: 7 }).map((_, i) => (
            <Skeleton key={i} className="h-14" />
          ))}
        </div>
        <div className="grid gap-3 lg:grid-cols-3">
          <Skeleton className="h-[560px] lg:col-span-2" />
          <Skeleton className="h-[560px]" />
        </div>
      </div>
    );
  }
  const failed = kind === 'failed';
  return (
    <div className="flex flex-col items-center justify-center bg-white border border-gray-200 rounded-card shadow-card px-6 py-14 text-center">
      <div className={`mb-3 ${failed ? 'text-[#d63638]' : 'text-gray-300'}`}>{failed ? <AlertTriangle size={30} /> : <Network size={30} />}</div>
      <h2 className="text-sm font-semibold text-gray-900">
        {failed ? __('The site graph could not be built', 'digispot-ai') : __('No published pages yet', 'digispot-ai')}
      </h2>
      <p className="mt-1 max-w-sm text-sm text-gray-500">
        {failed ? message : __('Publish a few pages and the map of how they connect appears here.', 'digispot-ai')}
      </p>
      {failed && onRetry && (
        <Button className="mt-4" size="sm" variant="outline" onClick={onRetry}>
          <RefreshCw />
          {__('Try again', 'digispot-ai')}
        </Button>
      )}
    </div>
  );
}

/* ------------------------------------------------------------------ */
/* What to fix (nothing selected)                                      */
/* ------------------------------------------------------------------ */

interface FixRow {
  key: string;
  title: string;
  why: string;
  pageId?: string;
  clusterId?: string;
}

function FixGroup({ title, why, total, rows, a, emptyText, defaultOpen = true }: { title: string; why: string; total: number; rows: FixRow[]; a: PageActions; emptyText?: string; defaultOpen?: boolean }) {
  const [open, setOpen] = useState(defaultOpen);
  const [all, setAll] = useState(false);
  const shown = all ? rows : rows.slice(0, 5);
  return (
    <section className="border-b border-gray-100 py-2 last:border-b-0">
      <button type="button" className="flex w-full items-center gap-1.5 text-left" aria-expanded={open} onClick={() => setOpen((o) => !o)}>
        {open ? <ChevronDown size={14} className="text-gray-400" /> : <ChevronRight size={14} className="text-gray-400" />}
        <span className="flex-1 text-xs font-semibold text-gray-900">{title}</span>
        <span className={`rounded-full px-1.5 text-3xs font-semibold tabular-nums ${total > 0 ? 'bg-amber-50 text-[#996800]' : 'bg-gray-100 text-gray-500'}`}>{total}</span>
      </button>
      {open && (
        <div className="mt-1 pl-5">
          <p className="mb-1 text-3xs leading-snug text-gray-500">{why}</p>
          {rows.length === 0 ? (
            <p className="text-xs text-gray-500">{emptyText ?? __('Nothing to fix here.', 'digispot-ai')}</p>
          ) : (
            <ul className="space-y-0.5">
              {shown.map((r) => (
                <li key={r.key} className="flex min-w-0 items-center gap-1">
                  <button
                    type="button"
                    className="min-w-0 flex-1 rounded px-1 py-0.5 text-left hover:bg-gray-50"
                    onClick={() => (r.pageId ? a.selectPage(r.pageId) : r.clusterId ? a.selectCluster(r.clusterId) : undefined)}
                  >
                    <span className="block truncate text-xs text-gray-900">{r.title}</span>
                    <span className="block truncate text-3xs text-gray-500">{r.why}</span>
                  </button>
                  {r.pageId && <RowActions pageId={r.pageId} a={a} />}
                </li>
              ))}
            </ul>
          )}
          {rows.length > 5 && (
            <button type="button" className="mt-1 text-xs text-brand-600 hover:underline" onClick={() => setAll((v) => !v)}>
              {all ? __('Show fewer', 'digispot-ai') : sprintf(__('Show all %d', 'digispot-ai'), rows.length)}
            </button>
          )}
        </div>
      )}
    </section>
  );
}

export function WhatToFix({ data, ix, orphanTotal, a }: { data: SiteGraph; ix: Index; orphanTotal: number; a: PageActions }) {
  const ins = data.insights;
  const noGsc = data.has_gsc ? undefined : __('Needs Search Console data.', 'digispot-ai');
  const groups = [
    {
      title: __('Clusters without a pillar', 'digispot-ai'),
      why: __('No page in the group is linked to by the rest, so search engines see no main page for the topic.', 'digispot-ai'),
      total: ins.no_pillar_clusters.length,
      rows: ins.no_pillar_clusters.map((c) => {
        const cl = ix.clusterById.get(c.cluster);
        return {
          key: c.cluster,
          title: sprintf(_n('%1$s · %2$d page', '%1$s · %2$d pages', c.size, 'digispot-ai'), c.label, c.size),
          why: cl?.pillar_candidate_title ? sprintf(__('Strongest candidate: %s', 'digispot-ai'), cl.pillar_candidate_title) : '',
          clusterId: c.cluster,
        };
      }),
    },
    {
      title: __('Orphan pages', 'digispot-ai'),
      why: coverageNote(data) ?? __('No other page links here, so visitors and crawlers rarely find it. Noindex pages are left out.', 'digispot-ai'),
      total: orphanTotal,
      rows: ins.orphans.map((o) => ({
        key: o.page,
        title: ix.labels.get(o.page) ?? o.title,
        why: data.has_gsc ? sprintf(_n('%d search click', '%d search clicks', o.clicks, 'digispot-ai'), o.clicks) : __('Add a link from a related page', 'digispot-ai'),
        pageId: o.page,
      })),
    },
    {
      title: __('Keyword mismatches', 'digispot-ai'),
      why:
        (ins.close_variants?.length ?? 0) > 0
          ? sprintf(
              _n(
                'The focus keyword is not among the searches the page earns. %d close variant (other spelling) is not counted.',
                'The focus keyword is not among the searches the page earns. %d close variants (other spellings) are not counted.',
                ins.close_variants?.length ?? 0,
                'digispot-ai',
              ),
              ins.close_variants?.length ?? 0,
            )
          : __('The focus keyword is not among the searches the page actually earns.', 'digispot-ai'),
      total: ins.declared_vs_actual.length,
      emptyText: noGsc,
      rows: ins.declared_vs_actual.map((d) => ({
        key: d.page,
        title: ix.labels.get(d.page) ?? d.title,
        why: sprintf(__('focus: %1$s · earns: %2$s', 'digispot-ai'), d.focus, d.top_queries[0] ?? '—'),
        pageId: d.page,
      })),
    },
    {
      title: __('Competing pages', 'digispot-ai'),
      why: __('Two pages split the clicks for one search. Pick the main one and point the other to it.', 'digispot-ai'),
      total: ins.cannibal_pairs.length,
      emptyText: noGsc,
      rows: ins.cannibal_pairs.map((c) => ({
        key: `${c.query}|${c.a}`,
        title: `“${c.query}”`,
        why: sprintf(__('%1$s vs %2$s', 'digispot-ai'), ix.labels.get(c.a) ?? c.a_title, ix.labels.get(c.b) ?? c.b_title),
        pageId: c.a,
      })),
    },
    {
      title: __('Link opportunities', 'digispot-ai'),
      why: __('Closely related pages that do not link to each other yet.', 'digispot-ai'),
      total: ins.link_candidates.length,
      rows: ins.link_candidates.map((l) => ({
        key: `${l.from}|${l.to}`,
        title: `${ix.labels.get(l.from) ?? l.from_title} → ${ix.labels.get(l.to) ?? l.to_title}`,
        why: l.anchor ? sprintf(__('Suggested anchor: “%s”', 'digispot-ai'), l.anchor) : '',
        pageId: l.from,
      })),
    },
  ];
  return (
    <div>
      <h2 className="mb-1 text-sm font-semibold text-gray-900">{__('What to fix', 'digispot-ai')}</h2>
      {groups.map((g, i) => (
        <FixGroup key={g.title} {...g} a={a} defaultOpen={i < 3} />
      ))}
    </div>
  );
}

/* ------------------------------------------------------------------ */
/* Cluster panel                                                       */
/* ------------------------------------------------------------------ */

export function ClusterPanel({
  data,
  ix,
  cluster,
  expanded,
  onExpand,
  onClose,
  a,
}: {
  data: SiteGraph;
  ix: Index;
  cluster: GraphCluster;
  expanded: boolean;
  onExpand: () => void;
  onClose: () => void;
  a: PageActions;
}) {
  const members = ix.byCluster.get(cluster.id) ?? [];
  const inside = new Set(members.map((m) => m.id));
  let internal = 0;
  let out = 0;
  let inn = 0;
  for (const l of ix.links) {
    const s = inside.has(l.source);
    const t = inside.has(l.target);
    if (s && t) internal++;
    else if (s) out++;
    else if (t) inn++;
  }
  const queries = new Map<string, number>();
  if (data.has_gsc) {
    const labels = new Map(data.nodes.filter((n) => n.type === 'query').map((n) => [n.id, n.label]));
    for (const l of data.links) {
      if (l.relation === 'ranks_for' && inside.has(l.source)) {
        const q = labels.get(l.target) ?? l.target;
        queries.set(q, (queries.get(q) ?? 0) + Number(l.clicks ?? 0));
      }
    }
  }
  const topQueries = [...queries.entries()].sort((x, y) => y[1] - x[1]).slice(0, 5);
  const orphans = members.filter((m) => ix.orphans.has(m.id));
  const opps = data.insights.link_candidates.filter((l) => inside.has(l.from) || inside.has(l.to)).slice(0, 5);
  const top = [...members].sort((x, y) => y.authority - x.authority).slice(0, 8);

  return (
    <div className="space-y-3">
      <PanelHeader
        eyebrow={__('Cluster', 'digispot-ai')}
        title={cluster.label}
        onClose={onClose}
        sub={cluster.id === 'c0' ? UNCLUSTERED_HINT : sprintf(_n('%d page', '%d pages', cluster.size, 'digispot-ai'), cluster.size)}
      />
      {cluster.id !== 'c0' && cluster.keywords && cluster.keywords.length > 0 && (
        <div className="text-xs text-gray-600">
          <span className="text-gray-500">{__('Grouped by what these pages target:', 'digispot-ai')}</span>{' '}
          {cluster.keywords.join(' · ')}
        </div>
      )}
      <div className="rounded-md border border-gray-200 px-2.5 py-2 text-xs">
        {cluster.pillar ? (
          <div className="flex min-w-0 items-center gap-1">
            <span className="shrink-0 text-gray-500">{__('Pillar:', 'digispot-ai')}</span>
            <button type="button" className="min-w-0 truncate text-left font-medium text-brand-600 hover:underline" onClick={() => a.selectPage(cluster.pillar!)}>
              {ix.labels.get(cluster.pillar) ?? cluster.pillar_title}
            </button>
          </div>
        ) : (
          <div className="text-[#996800]">
            <div className="font-medium">{__('No pillar — pick the strongest page', 'digispot-ai')}</div>
            {cluster.pillar_candidate && (
              <button type="button" className="mt-0.5 block max-w-full truncate text-left text-brand-600 hover:underline" onClick={() => a.selectPage(cluster.pillar_candidate!)}>
                {sprintf(__('Candidate: %s', 'digispot-ai'), ix.labels.get(cluster.pillar_candidate) ?? cluster.pillar_candidate_title ?? '')}
              </button>
            )}
          </div>
        )}
      </div>
      <div className="grid grid-cols-3 gap-1.5">
        <Stat label={__('Links inside', 'digispot-ai')} value={internal} />
        <Stat label={__('Links in', 'digispot-ai')} value={inn} />
        <Stat label={__('Links out', 'digispot-ai')} value={out} />
      </div>
      <Button size="sm" variant="outline" className="w-full" onClick={onExpand}>
        {expanded ? __('Collapse cluster', 'digispot-ai') : __('Expand on the map', 'digispot-ai')}
      </Button>
      {topQueries.length > 0 && (
        <PanelList title={__('Top searches', 'digispot-ai')}>
          {topQueries.map(([q, c]) => (
            <li key={q} className="flex justify-between gap-2 text-xs">
              <span className="truncate text-gray-800">{q}</span>
              <span className="shrink-0 tabular-nums text-gray-500">{sprintf(_n('%d click', '%d clicks', c, 'digispot-ai'), c)}</span>
            </li>
          ))}
        </PanelList>
      )}
      <PanelList title={__('Strongest pages', 'digispot-ai')}>
        {top.map((p) => (
          <PageRow key={p.id} p={p} ix={ix} a={a} />
        ))}
      </PanelList>
      {orphans.length > 0 && (
        <PanelList title={sprintf(__('Orphans in this cluster (%d)', 'digispot-ai'), orphans.length)}>
          {orphans.slice(0, 5).map((p) => (
            <PageRow key={p.id} p={p} ix={ix} a={a} />
          ))}
        </PanelList>
      )}
      {opps.length > 0 && (
        <PanelList title={__('Link opportunities', 'digispot-ai')}>
          {opps.map((l) => (
            <li key={`${l.from}|${l.to}`} className="text-xs">
              <button type="button" className="block w-full truncate text-left text-gray-800 hover:text-brand-600" onClick={() => a.selectPage(l.from)}>
                {ix.labels.get(l.from) ?? l.from_title} → {ix.labels.get(l.to) ?? l.to_title}
              </button>
            </li>
          ))}
        </PanelList>
      )}
    </div>
  );
}

/* ------------------------------------------------------------------ */
/* Page panel                                                          */
/* ------------------------------------------------------------------ */

export function PagePanel({
  data,
  ix,
  page,
  direction,
  onDirection,
  onClose,
  a,
}: {
  data: SiteGraph;
  ix: Index;
  page: GraphPageNode;
  direction: 'both' | 'in' | 'out';
  onDirection: (d: 'both' | 'in' | 'out') => void;
  onClose: () => void;
  a: PageActions;
}) {
  const inbound = ix.inbound.get(page.id) ?? [];
  const outbound = ix.outbound.get(page.id) ?? [];
  const labels = new Map(data.nodes.filter((n) => n.type !== 'page').map((n) => [n.id, n.label]));
  const queries = data.links
    .filter((l) => l.relation === 'ranks_for' && l.source === page.id)
    .map((l) => ({ q: labels.get(l.target) ?? l.target, clicks: Number(l.clicks ?? 0), pos: l.position as number | null }))
    .slice(0, 6);
  const terms = data.links.filter((l) => l.relation === 'in_term' && l.source === page.id).map((l) => labels.get(l.target) ?? l.target);
  const opps = data.insights.link_candidates.filter((l) => l.from === page.id || l.to === page.id).slice(0, 5);
  const mismatch = data.insights.declared_vs_actual.find((d) => d.page === page.id);
  const variant = data.insights.close_variants?.find((d) => d.page === page.id);
  const cluster = ix.clusterById.get(page.cluster ?? '');
  const edit = a.editUrl(page.id);
  const view = a.viewUrl(page.id);
  const dirs: { id: 'both' | 'in' | 'out'; label: string }[] = [
    { id: 'both', label: __('All', 'digispot-ai') },
    { id: 'in', label: __('Links in', 'digispot-ai') },
    { id: 'out', label: __('Links out', 'digispot-ai') },
  ];

  return (
    <div className="space-y-3">
      <PanelHeader eyebrow={__('Page', 'digispot-ai')} title={ix.labels.get(page.id) ?? page.label} onClose={onClose} sub={page.url.replace(/^https?:\/\/[^/]+/, '') || '/'} />
      <div className="flex flex-wrap items-center gap-1.5">
        <GradeBadge grade={page.grade} />
        {ix.pillars.has(page.id) && <span className="rounded-full border border-gray-300 px-2 py-0.5 text-3xs font-medium text-gray-700">{__('Pillar', 'digispot-ai')}</span>}
        {ix.orphans.has(page.id) && <span className="rounded-full border border-red-200 bg-red-50 px-2 py-0.5 text-3xs font-medium text-red-700">{__('Orphan', 'digispot-ai')}</span>}
        {page.noindex && <span className="rounded-full border border-gray-200 bg-gray-50 px-2 py-0.5 text-3xs text-gray-600">{__('Noindex', 'digispot-ai')}</span>}
        {cluster && (
          <button type="button" className="truncate text-3xs text-brand-600 hover:underline" onClick={() => a.selectCluster(cluster.id)}>
            {cluster.label}
          </button>
        )}
      </div>
      <div className="grid grid-cols-3 gap-1.5">
        <Stat label={__('Authority', 'digispot-ai')} value={Math.round(page.authority)} />
        <Stat label={__('Links in', 'digispot-ai')} value={page.inbound} />
        <Stat label={__('Links out', 'digispot-ai')} value={page.outbound} />
      </div>
      <div className="flex flex-wrap gap-1.5">
        <Button size="sm" onClick={() => a.openAudit(page.id)}>
          <FileSearch />
          {__('Open audit', 'digispot-ai')}
        </Button>
        {edit && (
          <Button size="sm" variant="outline" asChild>
            <a href={edit}>
              <Pencil />
              {__('Edit', 'digispot-ai')}
            </a>
          </Button>
        )}
        {view && (
          <Button size="sm" variant="outline" asChild>
            <a href={view} target="_blank" rel="noreferrer">
              <ExternalLink />
              {__('View', 'digispot-ai')}
            </a>
          </Button>
        )}
      </div>

      <div>
        <div className="mb-1 flex items-center justify-between gap-2">
          <h3 className="text-xs font-semibold text-gray-700">{__('Internal links', 'digispot-ai')}</h3>
          <div className="inline-flex rounded-md border border-gray-300 p-0.5" role="radiogroup" aria-label={__('Links shown on the map', 'digispot-ai')}>
            {dirs.map((d) => (
              <button
                key={d.id}
                type="button"
                role="radio"
                aria-checked={direction === d.id}
                onClick={() => onDirection(d.id)}
                className={`rounded px-2 py-0.5 text-3xs ${direction === d.id ? 'bg-brand-500 text-white' : 'text-gray-600 hover:bg-gray-100'}`}
              >
                {d.label}
              </button>
            ))}
          </div>
        </div>
        <div className="grid grid-cols-2 gap-2">
          <NeighbourList title={sprintf(__('From (%d)', 'digispot-ai'), inbound.length)} ids={inbound} ix={ix} a={a} empty={__('No page links here.', 'digispot-ai')} />
          <NeighbourList title={sprintf(__('To (%d)', 'digispot-ai'), outbound.length)} ids={outbound} ix={ix} a={a} empty={__('Links to no other page.', 'digispot-ai')} />
        </div>
      </div>

      {(page.focus || queries.length > 0) && (
        <PanelList title={__('Searches', 'digispot-ai')}>
          {page.focus && (
            <li className={`text-xs ${mismatch ? 'text-[#996800]' : 'text-gray-700'}`}>
              {sprintf(__('Focus keyword: %s', 'digispot-ai'), page.focus)}
              {mismatch ? ` · ${__('not among the searches it earns', 'digispot-ai')}` : ''}
            </li>
          )}
          {variant && (
            <li className="flex flex-wrap items-center gap-1 text-xs text-gray-700">
              <span className="rounded-full border border-brand-200 bg-brand-50 px-1.5 text-3xs font-medium text-brand-700">{__('Close variant', 'digispot-ai')}</span>
              {sprintf(__('searchers use “%s”', 'digispot-ai'), variant.query)}
            </li>
          )}
          {queries.map((q) => (
            <li key={q.q} className="flex justify-between gap-2 text-xs">
              <span className="truncate text-gray-800">{q.q}</span>
              <span className="shrink-0 tabular-nums text-gray-500">
                {sprintf(__('%1$d clicks · pos %2$s', 'digispot-ai'), q.clicks, q.pos != null ? String(q.pos) : '—')}
              </span>
            </li>
          ))}
        </PanelList>
      )}
      {!data.has_gsc && <p className="text-3xs text-gray-500">{__('Connect Search Console to see the searches this page earns.', 'digispot-ai')}</p>}
      {page.post_id > 0 && (
        <div>
          <h3 className="mb-1 text-xs font-semibold text-gray-700">{__('Link opportunities', 'digispot-ai')}</h3>
          {/* Sentence-level suggestions with Insert link (same action as the page audit). */}
          <LinkSuggestionList key={page.post_id} postId={page.post_id} direction="outbound" compact />
          {opps.some((l) => l.to === page.id) && (
            <ul className="mt-1.5 space-y-0.5">
              {opps
                .filter((l) => l.to === page.id)
                .map((l) => (
                  <li key={`${l.from}|${l.to}`} className="text-xs">
                    <button type="button" className="block w-full truncate text-left text-gray-800 hover:text-brand-600" onClick={() => a.selectPage(l.from)}>
                      {'← '}
                      {ix.labels.get(l.from) ?? l.from}
                    </button>
                  </li>
                ))}
            </ul>
          )}
        </div>
      )}
      {terms.length > 0 && <p className="truncate text-3xs text-gray-500">{sprintf(__('Filed under: %s', 'digispot-ai'), terms.join(', '))}</p>}
    </div>
  );
}

function PanelHeader({ eyebrow, title, sub, onClose }: { eyebrow: string; title: string; sub?: string; onClose: () => void }) {
  return (
    <div className="flex items-start gap-2">
      <div className="min-w-0 flex-1">
        <div className="text-3xs font-medium uppercase tracking-wide text-gray-500">{eyebrow}</div>
        <h2 className="break-words text-sm font-semibold leading-snug text-gray-900">{title}</h2>
        {sub && <div className="truncate text-3xs text-gray-500">{sub}</div>}
      </div>
      <button type="button" className="rounded p-1 text-gray-400 hover:bg-gray-100 hover:text-gray-700" onClick={onClose} aria-label={__('Close', 'digispot-ai')} title={__('Back to what to fix', 'digispot-ai')}>
        <X size={14} />
      </button>
    </div>
  );
}

function PanelList({ title, children }: { title: string; children: React.ReactNode }) {
  return (
    <div>
      <h3 className="mb-1 text-xs font-semibold text-gray-700">{title}</h3>
      <ul className="space-y-1">{children}</ul>
    </div>
  );
}

function PageRow({ p, ix, a }: { p: GraphPageNode; ix: Index; a: PageActions }) {
  return (
    <li className="flex min-w-0 items-center gap-1.5 text-xs">
      <GradeDot grade={p.grade} />
      <button type="button" className="min-w-0 flex-1 truncate text-left text-gray-800 hover:text-brand-600" onClick={() => a.selectPage(p.id)}>
        {ix.labels.get(p.id) ?? p.label}
      </button>
      <span className="shrink-0 tabular-nums text-3xs text-gray-400">{Math.round(p.authority)}</span>
    </li>
  );
}

function NeighbourList({ title, ids, ix, a, empty }: { title: string; ids: string[]; ix: Index; a: PageActions; empty: string }) {
  const [all, setAll] = useState(false);
  const list = ids.map((id) => ix.pageById.get(id)).filter((p): p is GraphPageNode => !!p).sort((x, y) => y.authority - x.authority);
  const shown = all ? list : list.slice(0, 6);
  return (
    <div className="min-w-0">
      <div className="mb-0.5 text-3xs font-medium text-gray-500">{title}</div>
      {list.length === 0 ? (
        <p className="text-3xs text-gray-400">{empty}</p>
      ) : (
        <ul className="space-y-0.5">
          {shown.map((p) => (
            <li key={p.id} className="flex min-w-0 items-center gap-1 text-3xs">
              <GradeDot grade={p.grade} className="h-1.5 w-1.5" />
              <button type="button" className="min-w-0 flex-1 truncate text-left text-gray-800 hover:text-brand-600" onClick={() => a.selectPage(p.id)}>
                {ix.labels.get(p.id) ?? p.label}
              </button>
            </li>
          ))}
        </ul>
      )}
      {list.length > 6 && (
        <button type="button" className="mt-0.5 text-3xs text-brand-600 hover:underline" onClick={() => setAll((v) => !v)}>
          {all ? __('Show fewer', 'digispot-ai') : sprintf(__('+%d more', 'digispot-ai'), list.length - 6)}
        </button>
      )}
    </div>
  );
}

/* ------------------------------------------------------------------ */
/* Mobile cluster list                                                  */
/* ------------------------------------------------------------------ */

export function MobileClusterList({ data, ix, a }: { data: SiteGraph; ix: Index; a: PageActions }) {
  const [open, setOpen] = useState<string | null>(null);
  return (
    <div>
      <h2 className="mb-1 text-sm font-semibold text-gray-900">{__('Clusters', 'digispot-ai')}</h2>
      <ul className="divide-y divide-gray-100">
        {data.clusters.map((c) => {
          const members = [...(ix.byCluster.get(c.id) ?? [])].sort((x, y) => y.authority - x.authority);
          const isOpen = open === c.id;
          return (
            <li key={c.id} className="py-1">
              <button type="button" className="flex w-full min-w-0 items-center gap-2 py-1 text-left" aria-expanded={isOpen} title={c.id === 'c0' ? UNCLUSTERED_HINT : undefined} onClick={() => setOpen(isOpen ? null : c.id)}>
                {isOpen ? <ChevronDown size={14} className="shrink-0 text-gray-400" /> : <ChevronRight size={14} className="shrink-0 text-gray-400" />}
                <span className="min-w-0 flex-1 truncate text-xs text-gray-900">{c.label}</span>
                {!c.pillar && c.size >= 3 && c.id !== 'c0' && <span className="shrink-0 text-3xs text-[#996800]">{__('no pillar', 'digispot-ai')}</span>}
                <span className="shrink-0 rounded-full bg-gray-100 px-1.5 text-3xs font-semibold tabular-nums text-gray-600">{c.size}</span>
              </button>
              {isOpen && (
                <ul className="space-y-1 pb-1 pl-6">
                  {members.slice(0, 30).map((p) => (
                    <li key={p.id} className="flex min-w-0 items-center gap-1.5 text-xs">
                      <GradeDot grade={p.grade} />
                      <button type="button" className="min-w-0 flex-1 truncate text-left text-gray-800" onClick={() => a.openAudit(p.id)}>
                        {ix.labels.get(p.id) ?? p.label}
                      </button>
                    </li>
                  ))}
                  {members.length > 30 && <li className="text-3xs text-gray-500">{sprintf(__('+%d more', 'digispot-ai'), members.length - 30)}</li>}
                </ul>
              )}
            </li>
          );
        })}
      </ul>
    </div>
  );
}
