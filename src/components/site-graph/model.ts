/**
 * Site Graph view model: turns the /graph payload plus the viewer's settings
 * into the plain nodes/edges/hulls the lazy canvas draws. Pure functions.
 *
 * Visual encoding (one job per channel):
 *  - Fill colour = cluster (fixed palette in payload cluster order, never
 *    cycled; 7th cluster on and "Unclustered" are slate). Green/red stay
 *    reserved for audit status, shown as a thin outer ring on pages.
 *  - Colour = Audit grade swaps fills to status colours; hulls keep grouping.
 *  - Size = link authority (or clicks); pillar = dark ring, orphan = hollow
 *    ring in its cluster colour, noindex = faint grey.
 *  - Edges: intra-cluster in the cluster colour (faint), inter-cluster
 *    neutral; sitewide links (menus/CTAs) sit behind their own layer.
 *
 * Anti-hairball rules:
 *  - Clusters view: bubbles ordered linked-first then by size; on M/L sites
 *    only enough bubbles to hold COVERAGE of the pages (≤ MAX_BUBBLES), the
 *    top NAMED_BUBBLES named, EDGES_PER_BUBBLE strongest links each.
 *  - An expanded bubble opens in place into ≤ EXPANDED_CAP pages on rings.
 *  - Pages view draws ≤ MAX_PAGES pages (highest authority first).
 */
import { __, sprintf } from '@wordpress/i18n';
import { gradeColor } from '../../lib/live-score/colors';
import type { GraphCluster, GraphLink, GraphPageNode, SiteGraph } from '../../api/siteGraphApi';
import type { EdgeLayer, Hull, ViewEdge, ViewNode } from './graphRenderer';

export type Density = 'auto' | 'clusters' | 'all';
export type ColorBy = 'grade' | 'cluster';
export type SizeBy = 'authority' | 'clicks';
export type Overlay = 'orphans' | 'cannibal' | 'declared' | 'opportunities' | 'nopillar';

export interface Layers {
  links: boolean;
  sitewide: boolean;
  similar: boolean;
  terms: boolean;
  queries: boolean;
  authors: boolean;
}

export const DEFAULT_LAYERS: Layers = { links: true, sitewide: false, similar: false, terms: false, queries: false, authors: false };

const COVERAGE = 0.9;
const MAX_BUBBLES = 60;
const NAMED_BUBBLES = 20;
const EDGES_PER_BUBBLE = 3;
const EXPANDED_CAP = 150;
const MAX_PAGES = 1500;
/** "Auto" density shows every page up to this many; clusters above it. */
const AUTO_PAGES_LIMIT = 150;

/** Validated categorical palette (by cluster size order). Do not reorder or cycle. */
export const CLUSTER_PALETTE = ['#2a78d6', '#eb6834', '#1baf7a', '#4a3aa7', '#e87ba4', '#eda100'];
/** Cluster 7+ and "Unclustered". */
export const SLATE = '#8a94a6';
export const RING = '#1e1e1e';
/** Brand accent (tokens.css --ds-color-primary). */
export const ACCENT = '#2271b1';
/** Noindex pages: kept out of search on purpose, drawn faint. */
export const NOINDEX_COLOR = 'rgba(195, 196, 199, 0.4)';
const INTER_EDGE = 'rgba(195, 200, 209, 0.35)';
const OPPORTUNITY = '#86b6ef';
const TERM_COLOR = '#a7aaad';
const QUERY_COLOR = '#86b6ef';
const AUTHOR_COLOR = '#50575e';

export const bubbleId = (c: GraphCluster) => `cluster:${c.pillar ?? c.pillar_candidate ?? c.id}`;

const hexAlpha = (hex: string, alpha: number) => {
  const n = parseInt(hex.slice(1), 16);
  return `rgba(${(n >> 16) & 255}, ${(n >> 8) & 255}, ${n & 255}, ${alpha})`;
};

export interface Index {
  pages: GraphPageNode[];
  pageById: Map<string, GraphPageNode>;
  byCluster: Map<string, GraphPageNode[]>;
  clusterById: Map<string, GraphCluster>;
  /** Stable colour per cluster id (payload order), slate after six. */
  clusterColor: Map<string, string>;
  links: GraphLink[];
  inbound: Map<string, string[]>;
  outbound: Map<string, string[]>;
  /** Page labels with duplicates disambiguated by "· /slug". */
  labels: Map<string, string>;
  /** The same, shortened for the canvas (the slug survives truncation). */
  short: Map<string, string>;
  orphans: Set<string>;
  pillars: Set<string>;
  /** Hub pages linked from > 40 % of pages or > 30 pages (menus, footers, CTAs). */
  sitewide: Set<string>;
  /** 1-based authority rank. */
  authorityRank: Map<string, number>;
  /** Search queries per page, best first. */
  queries: Map<string, { query: string; clicks: number; impressions: number; position: number | null }[]>;
}

const LABEL_MAX = 34;
const clip = (s: string, max: number) => (s.length > max ? `${s.slice(0, max - 1).trimEnd()}…` : s);

const slugOf = (url: string) => {
  try {
    const parts = new URL(url).pathname.split('/').filter(Boolean);
    return parts.length ? parts[parts.length - 1] : '/';
  } catch {
    return '';
  }
};

export function indexGraph(data: SiteGraph): Index {
  const pages = data.nodes.filter((n): n is GraphPageNode => n.type === 'page');
  const pageById = new Map(pages.map((p) => [p.id, p]));
  const byCluster = new Map<string, GraphPageNode[]>();
  for (const p of pages) {
    const key = p.cluster ?? 'c0';
    if (!byCluster.has(key)) byCluster.set(key, []);
    byCluster.get(key)!.push(p);
  }
  const links = data.links.filter((l) => l.relation === 'links_to');
  const inbound = new Map<string, string[]>();
  const outbound = new Map<string, string[]>();
  for (const l of links) {
    if (!inbound.has(l.target)) inbound.set(l.target, []);
    inbound.get(l.target)!.push(l.source);
    if (!outbound.has(l.source)) outbound.set(l.source, []);
    outbound.get(l.source)!.push(l.target);
  }
  const counts = new Map<string, number>();
  for (const p of pages) counts.set(p.label, (counts.get(p.label) ?? 0) + 1);
  const labels = new Map<string, string>();
  const short = new Map<string, string>();
  for (const p of pages) {
    const dup = (counts.get(p.label) ?? 0) > 1;
    const tail = dup ? ` · /${slugOf(p.url)}` : '';
    labels.set(p.id, p.label + tail);
    short.set(p.id, clip(p.label, Math.max(12, LABEL_MAX - Math.min(tail.length, 22))) + clip(tail, 22));
  }
  const clusterColor = new Map<string, string>();
  let slot = 0;
  for (const c of data.clusters) {
    clusterColor.set(c.id, c.id === 'c0' || slot >= CLUSTER_PALETTE.length ? SLATE : CLUSTER_PALETTE[slot]);
    if (c.id !== 'c0') slot++;
  }
  const sitewideMin = Math.min(0.4 * pages.length, 30);
  const sitewide = new Set([...inbound.entries()].filter(([, s]) => s.length > sitewideMin && s.length > 2).map(([t]) => t));
  const authorityRank = new Map([...pages].sort((a, b) => b.authority - a.authority).map((p, i) => [p.id, i + 1]));
  const qLabels = new Map(data.nodes.filter((n) => n.type === 'query').map((n) => [n.id, n.label]));
  const queries = new Map<string, { query: string; clicks: number; impressions: number; position: number | null }[]>();
  for (const l of data.links) {
    if (l.relation !== 'ranks_for') continue;
    if (!queries.has(l.source)) queries.set(l.source, []);
    queries.get(l.source)!.push({
      query: String(qLabels.get(l.target) ?? ''),
      clicks: Number(l.clicks ?? 0),
      impressions: Number(l.impressions ?? 0),
      position: l.position == null ? null : Number(l.position),
    });
  }
  for (const list of queries.values()) list.sort((a, b) => b.clicks - a.clicks || b.impressions - a.impressions);
  return {
    pages,
    pageById,
    byCluster,
    clusterById: new Map(data.clusters.map((c) => [c.id, c])),
    clusterColor,
    links,
    inbound,
    outbound,
    labels,
    short,
    orphans: new Set(pages.filter((p) => p.orphan ?? (p.inbound === 0 && !p.noindex)).map((p) => p.id)),
    pillars: new Set(data.clusters.map((c) => c.pillar).filter((x): x is string => !!x)),
    sitewide,
    authorityRank,
    queries,
  };
}

export function effectiveMode(ix: Index, density: Density): 'clusters' | 'pages' {
  if (density === 'clusters') return 'clusters';
  if (density === 'all') return 'pages';
  return ix.pages.length <= AUTO_PAGES_LIMIT ? 'pages' : 'clusters';
}

export interface ModelOptions {
  mode: 'clusters' | 'pages';
  expanded: ReadonlySet<string>;
  colorBy: ColorBy;
  sizeBy: SizeBy;
  layers: Layers;
  hasGsc: boolean;
  tier: SiteGraph['tier'];
  positions: Record<string, [number, number]> | null;
}

export interface Model {
  nodes: ViewNode[];
  edges: ViewEdge[];
  hulls: Hull[];
  /** Bubble node id → cluster id. */
  bubbleToCluster: Map<string, string>;
  /** Clusters left out by the coverage cap. */
  hiddenClusters: number;
}

const colourOf = (ix: Index, cid: string | null | undefined) => ix.clusterColor.get(cid ?? 'c0') ?? SLATE;

function meanGrade(members: GraphPageNode[]): string | null {
  const scored = members.filter((m) => m.score != null);
  if (!scored.length) return null;
  const avg = scored.reduce((s, m) => s + (m.score ?? 0), 0) / scored.length;
  return avg >= 80 ? 'excellent' : avg >= 60 ? 'good' : avg >= 40 ? 'needs_improvement' : 'poor';
}

/**
 * Members of an expanded bubble sit on rings around the bubble's spot (the
 * first member in the centre) and stay fixed.
 */
function ringSpots(count: number, center: { x: number; y: number }, maxRadius: number) {
  let rings = 0;
  for (let held = 1; held < count; rings++) held += Math.max(6, Math.floor((2 * Math.PI * (rings + 1)) / 0.9));
  const radius = maxRadius / Math.max(1, rings);
  const spots: { x: number; y: number }[] = [{ ...center }];
  let ring = 1;
  while (spots.length < count) {
    const r = radius * ring;
    const slots = Math.max(6, Math.floor((2 * Math.PI * ring) / 0.9));
    for (let k = 0; k < slots && spots.length < count; k++) {
      const a = (2 * Math.PI * k) / slots + ring * 0.4;
      spots.push({ x: center.x + Math.cos(a) * r, y: center.y + Math.sin(a) * r });
    }
    ring++;
  }
  return spots;
}

function pageNodes(ix: Index, list: GraphPageNode[], o: ModelOptions, seed?: { x: number; y: number; r: number }): ViewNode[] {
  const metric = (p: GraphPageNode) => (o.sizeBy === 'clicks' && o.hasGsc ? p.clicks : p.authority);
  const max = Math.max(0.01, ...list.map(metric));
  const ranked = [...list].sort((a, b) => b.authority - a.authority);
  const rank = new Map(ranked.map((p, i) => [p.id, i]));
  const spots = seed ? ringSpots(list.length, seed, seed.r) : null;
  return list.map((p, i) => {
    const cached = spots ? null : o.positions?.[p.id];
    const cluster = colourOf(ix, p.cluster);
    const r = rank.get(p.id) ?? i;
    const byGrade = o.colorBy === 'grade';
    const fill = p.noindex ? NOINDEX_COLOR : byGrade ? gradeColor(p.grade) : cluster;
    return {
      id: p.id,
      label: ix.short.get(p.id) ?? p.label,
      // Radius 3–14 by sqrt(metric); the top five get +2 (hubs / pillars).
      size: 3 + 11 * Math.sqrt(metric(p) / max) + (r < 5 ? 2 : 0),
      color: fill,
      kind: 'page',
      cluster: p.cluster ?? 'c0',
      ring: ix.pillars.has(p.id) ? RING : undefined,
      hollow: ix.orphans.has(p.id) ? cluster : undefined,
      // Colour = Cluster keeps the grade as a thin outer status ring.
      gradeRing: !byGrade && p.grade && !p.noindex ? gradeColor(p.grade) : undefined,
      rank: r + (seed || o.mode === 'clusters' ? 100 : 0),
      x: spots ? spots[i].x : cached?.[0],
      y: spots ? spots[i].y : cached?.[1],
      fixed: !!(spots || cached),
    };
  });
}

/** Keep each node's `cap` heaviest edges (an edge survives if either end keeps it). */
function capEdges(weighted: { a: string; b: string; w: number }[], cap: number) {
  const byNode = new Map<string, { a: string; b: string; w: number }[]>();
  for (const e of weighted) {
    for (const k of [e.a, e.b]) {
      if (!byNode.has(k)) byNode.set(k, []);
      byNode.get(k)!.push(e);
    }
  }
  const keep = new Set<{ a: string; b: string; w: number }>();
  for (const list of byNode.values()) {
    list.sort((x, y) => y.w - x.w).slice(0, cap).forEach((e) => keep.add(e));
  }
  return [...keep];
}

/** A page → page internal link, coloured and weighted by cluster membership. */
function pageEdge(ix: Index, source: string, target: string): ViewEdge {
  const a = ix.pageById.get(source)?.cluster ?? 'c0';
  const b = ix.pageById.get(target)?.cluster ?? 'c0';
  const same = a === b && a !== 'c0';
  const sitewide = ix.sitewide.has(target);
  return {
    source,
    target,
    layer: sitewide ? 'sitewide' : 'links',
    color: same ? hexAlpha(colourOf(ix, a), 0.18) : INTER_EDGE,
    size: 0.6,
    weight: same ? 3 : 1,
    layout: !sitewide,
  };
}

function hullsFor(ix: Index, data: SiteGraph, ids: Set<string>): Hull[] {
  return data.clusters
    .map((c) => ({
      id: c.id,
      // The catch-all group gets a muted outline and label, never a series colour.
      label: c.id === 'c0' ? sprintf(__('Unclustered · %d', 'digispot-ai'), c.size) : `${c.label} · ${c.size}`,
      muted: c.id === 'c0',
      color: colourOf(ix, c.id),
      members: (ix.byCluster.get(c.id) ?? []).map((p) => p.id).filter((id) => ids.has(id)),
    }))
    .filter((h) => h.members.length >= 2);
}

export function buildModel(data: SiteGraph, ix: Index, o: ModelOptions): Model {
  const bubbleToCluster = new Map<string, string>();
  if (o.mode === 'pages') {
    const m = pagesModel(data, ix, o);
    return { ...m, hulls: hullsFor(ix, data, new Set(m.nodes.map((n) => n.id))), bubbleToCluster, hiddenClusters: 0 };
  }

  const linked = new Set<string>();
  for (const l of ix.links) {
    const a = ix.pageById.get(l.source)?.cluster;
    const b = ix.pageById.get(l.target)?.cluster;
    if (a && b && a !== b) linked.add(a).add(b);
  }
  const sorted = [...data.clusters].sort(
    (a, b) =>
      Number(a.id === 'c0') - Number(b.id === 'c0') ||
      Number(linked.has(b.id)) - Number(linked.has(a.id)) ||
      b.size - a.size,
  );
  let shown = Math.min(MAX_BUBBLES, sorted.length);
  if (o.tier !== 'S') {
    const goal = COVERAGE * ix.pages.length;
    let held = 0;
    let k = 0;
    while (k < shown && held < goal) held += sorted[k++].size;
    shown = k;
  }
  const visible = sorted.slice(0, shown);
  const known = visible.map((c) => o.positions?.[bubbleId(c)]).filter((p): p is [number, number] => !!p);
  let spacing = 0;
  if (known.length > 1) {
    const nearest = known.map((a) => Math.min(...known.filter((b) => b !== a).map((b) => Math.hypot(a[0] - b[0], a[1] - b[1]))));
    spacing = nearest.sort((x, y) => x - y)[Math.floor(nearest.length / 2)];
  }
  const named = new Set(visible.slice(0, NAMED_BUBBLES).map((c) => c.id));

  const metricOf = (c: GraphCluster) => c.size + (o.sizeBy === 'clicks' && o.hasGsc ? c.clicks : 0);
  const maxMetric = Math.max(1, ...visible.map(metricOf));
  const nodes: ViewNode[] = [];
  const endpoint = new Map<string, string>();
  visible.forEach((c, i) => {
    const bid = bubbleId(c);
    bubbleToCluster.set(bid, c.id);
    const cached = o.positions?.[bid];
    const members = ix.byCluster.get(c.id) ?? [];
    if (o.expanded.has(c.id)) {
      const inside = new Set(members.map((m) => m.id));
      const score = (p: GraphPageNode) => (ix.inbound.get(p.id) ?? []).filter((s) => inside.has(s)).length;
      const top = [...members].sort((a, b) => score(b) - score(a) || b.authority - a.authority).slice(0, EXPANDED_CAP);
      const seed = cached && spacing > 0 ? { x: cached[0], y: cached[1], r: spacing * 0.42 } : undefined;
      for (const p of top) endpoint.set(p.id, p.id);
      for (const m of members) if (!endpoint.has(m.id)) endpoint.set(m.id, `${bid}:more`);
      nodes.push(...pageNodes(ix, top, o, seed));
      return;
    }
    for (const m of members) endpoint.set(m.id, bid);
    nodes.push({
      id: bid,
      label: named.has(c.id) ? `${clip(c.label, 26)} · ${c.size}` : '',
      // Super nodes: 14–36 px, always larger than any page (max 16).
      size: 14 + 22 * Math.sqrt(metricOf(c) / maxMetric),
      color: o.colorBy === 'grade' ? gradeColor(meanGrade(members)) : colourOf(ix, c.id),
      kind: 'cluster',
      cluster: c.id,
      ring: c.pillar ? RING : undefined,
      rank: i,
      x: cached?.[0],
      y: cached?.[1],
      fixed: !!cached,
    });
  });

  const agg = new Map<string, { a: string; b: string; w: number }>();
  const direct: ViewEdge[] = [];
  for (const l of ix.links) {
    const a = endpoint.get(l.source);
    const b = endpoint.get(l.target);
    if (!a || !b || a === b || a.endsWith(':more') || b.endsWith(':more')) continue;
    if (a.startsWith('page:') && b.startsWith('page:')) {
      direct.push(pageEdge(ix, a, b));
      continue;
    }
    const key = a < b ? `${a}|${b}` : `${b}|${a}`;
    const e = agg.get(key) ?? { a: a < b ? a : b, b: a < b ? b : a, w: 0 };
    e.w += 1;
    agg.set(key, e);
  }
  const kept = capEdges([...agg.values()], EDGES_PER_BUBBLE);
  const maxW = Math.max(1, ...kept.map((e) => e.w));
  const edges: ViewEdge[] = kept.map((e) => ({
    source: e.a,
    target: e.b,
    layer: 'bubble' as EdgeLayer,
    color: INTER_EDGE,
    size: 0.6 + 1.4 * Math.sqrt(e.w / maxW),
    weight: e.w,
    layout: true,
  }));
  const pageIds = new Set(nodes.filter((n) => n.kind === 'page').map((n) => n.id));
  return {
    nodes,
    edges: [...edges, ...direct],
    hulls: hullsFor(ix, data, pageIds),
    bubbleToCluster,
    hiddenClusters: sorted.length - shown,
  };
}

function pagesModel(data: SiteGraph, ix: Index, o: ModelOptions): { nodes: ViewNode[]; edges: ViewEdge[] } {
  const list = [...ix.pages].sort((a, b) => b.authority - a.authority).slice(0, MAX_PAGES);
  const shown = new Set(list.map((p) => p.id));
  const nodes = pageNodes(ix, list, o);
  const edges: ViewEdge[] = [];
  const extra = new Map<string, ViewNode>();
  const other = new Map(data.nodes.filter((n) => n.type !== 'page').map((n) => [n.id, n]));
  const add = (id: string, color: string, kind: ViewNode['kind']) => {
    if (extra.has(id)) return;
    const n = other.get(id);
    const cached = o.positions?.[id];
    extra.set(id, { id, label: clip(String(n?.label ?? id), 24), size: 2.5, color, kind, rank: 1e6, x: cached?.[0], y: cached?.[1], fixed: !!cached });
  };
  const aux = (source: string, target: string, layer: EdgeLayer, color: string): ViewEdge => ({ source, target, layer, color, size: 0.4, weight: 0.3, layout: true });
  for (const l of data.links) {
    if (!shown.has(l.source)) continue;
    if (l.relation === 'links_to' && shown.has(l.target)) edges.push(pageEdge(ix, l.source, l.target));
    else if (l.relation === 'similar_to' && shown.has(l.target)) edges.push({ source: l.source, target: l.target, layer: 'similar', color: OPPORTUNITY, size: 0.5, weight: 0, layout: false });
    else if (l.relation === 'in_term' && o.layers.terms) {
      add(l.target, TERM_COLOR, 'term');
      edges.push(aux(l.source, l.target, 'terms', 'rgba(167, 170, 173, 0.35)'));
    } else if (l.relation === 'ranks_for' && o.layers.queries) {
      add(l.target, QUERY_COLOR, 'query');
      edges.push(aux(l.source, l.target, 'queries', 'rgba(134, 182, 239, 0.4)'));
    } else if (l.relation === 'authored_by' && o.layers.authors) {
      add(l.target, AUTHOR_COLOR, 'person');
      edges.push(aux(l.source, l.target, 'authors', 'rgba(80, 87, 94, 0.25)'));
    }
  }
  return { nodes: [...nodes, ...extra.values()], edges };
}

/** Live counts per layer for the Layers control. */
export function layerCounts(data: SiteGraph, ix: Index) {
  const r = data.stats.by_relation;
  const t = data.stats.by_type;
  const sitewide = ix.links.filter((l) => ix.sitewide.has(l.target)).length;
  return {
    links: (r.links_to ?? 0) - sitewide,
    sitewide,
    similar: r.similar_to ?? 0,
    terms: t.term ?? 0,
    queries: t.query ?? 0,
    authors: t.person ?? 0,
  };
}

/** Highlight set for an overlay, as node ids of the current view. */
export function overlayIds(data: SiteGraph, ix: Index, overlay: Overlay | null, mode: 'clusters' | 'pages', model: Model): string[] | null {
  if (!overlay) return null;
  const ins = data.insights;
  let pages: string[] = [];
  if (overlay === 'orphans') pages = [...ix.orphans];
  else if (overlay === 'cannibal') pages = ins.cannibal_pairs.flatMap((p) => [p.a, p.b]);
  else if (overlay === 'declared') pages = ins.declared_vs_actual.map((d) => d.page);
  else if (overlay === 'opportunities') pages = ins.link_candidates.flatMap((l) => [l.from, l.to]);
  const ids = new Set<string>();
  if (overlay === 'nopillar') {
    for (const [bid, cid] of model.bubbleToCluster) {
      const c = ix.clusterById.get(cid);
      if (c && !c.pillar && c.size >= 3 && c.id !== 'c0') ids.add(bid);
    }
    for (const p of ix.pages) {
      const c = ix.clusterById.get(p.cluster ?? '');
      if (c && !c.pillar && c.size >= 3 && c.id !== 'c0') ids.add(p.id);
    }
    return [...ids];
  }
  for (const id of pages) {
    ids.add(id);
    if (mode === 'clusters') {
      const c = ix.clusterById.get(ix.pageById.get(id)?.cluster ?? '');
      if (c) ids.add(bubbleId(c));
    }
  }
  return [...ids];
}

/** Shown wherever the catch-all cluster appears. */
export const UNCLUSTERED_HINT = __('Pages with too few links or shared terms to join a group', 'digispot-ai');

/** Link map coverage below this share means the orphan count is not yet trustworthy. */
const LOW_COVERAGE = 0.5;

export function coverageNote(data: SiteGraph): string | null {
  const c = data.link_coverage;
  if (!c || !c.pages || c.pages_with_links / c.pages >= LOW_COVERAGE) return null;
  return sprintf(
    /* translators: 1: pages that already have internal-link edges, 2: published pages counted */
    __('Link map covers %1$d of %2$d pages. Orphan counts stay rough until more pages are audited — run SEO Audit or re-save posts so Digispot can map their links.', 'digispot-ai'),
    c.pages_with_links,
    c.pages,
  );
}
