/**
 * Site Graph canvas: graphology + sigma (WebGL) + ForceAtlas2, cluster hulls,
 * a label collision pass and a minimap.
 *
 * Loaded only through `import()` from the Site Graph screen, so sigma and
 * graphology live in their own chunk. This module must stay free of React and
 * of anything the app entry also uses: a lazy chunk that imports from the
 * entry would load `digispot-ai-app.js` a second time (WordPress enqueues the
 * entry with `?ver=`, the chunk's import has none) and boot the app twice.
 * vite.config.ts fails the build if that ever happens.
 *
 * Layout (community first): cluster centroids come from a quick ForceAtlas2
 * over the cluster super-graph; each page starts at its centroid plus jitter;
 * then ForceAtlas2 (linLog, outbound attraction distribution, intra-cluster
 * edges weighted ×3, sitewide links excluded) settles the islands. Nodes with
 * a cached position stay fixed. State changes (layers, selection, highlight,
 * labels, direction) only re-run the reducers.
 */
import Graph from 'graphology';
import forceAtlas2 from 'graphology-layout-forceatlas2';
import Sigma from 'sigma';
import { createNodeBorderProgram } from '@sigma/node-border';

export type EdgeLayer = 'links' | 'sitewide' | 'similar' | 'terms' | 'queries' | 'authors' | 'bubble';

export interface ViewNode {
  id: string;
  label: string;
  size: number;
  color: string;
  kind: 'cluster' | 'page' | 'term' | 'query' | 'person';
  /** Cluster id: groups the layout and the hulls. */
  cluster?: string;
  /** Pillar ring colour. */
  ring?: string;
  /** Orphan: white fill with a ring in this (cluster) colour. */
  hollow?: string;
  /** Audit status as a thin outer ring (Colour = Cluster). */
  gradeRing?: string;
  /** Label priority: the top `labelBudget` by rank carry labels. */
  rank: number;
  x?: number;
  y?: number;
  /** Known position: the layout leaves it where it is. */
  fixed?: boolean;
}

export interface ViewEdge {
  source: string;
  target: string;
  layer: EdgeLayer;
  color: string;
  size: number;
  /** Layout weight (intra-cluster ×3). */
  weight: number;
  /** Takes part in the layout (sitewide links and opportunities do not). */
  layout: boolean;
}

export interface Hull {
  id: string;
  label: string;
  color: string;
  members: string[];
  /** Catch-all group: dashed grey outline, no fill, muted label. */
  muted?: boolean;
}

export interface ViewState {
  hiddenLayers: EdgeLayer[];
  selected: string | null;
  /** Overlay / search highlight: everything else is dimmed. */
  highlight: string[] | null;
  /** With a selected page: which of its links to show. */
  direction: 'both' | 'in' | 'out';
  /** How many top-ranked nodes carry labels. */
  labelBudget: number;
}

export interface ViewHandlers {
  onClickNode?: (id: string) => void;
  onDoubleClickNode?: (id: string) => void;
  onClickStage?: () => void;
  /** Hovered node and its position in the container (null on leave). */
  onHover?: (id: string | null, at?: { x: number; y: number }) => void;
}

export interface GraphView {
  update: (state: Partial<ViewState>) => void;
  zoom: (direction: 1 | -1) => void;
  fit: () => void;
  focus: (id: string) => void;
  positions: () => Record<string, [number, number]>;
  kill: () => void;
}

// Theme tokens (tokens.css / WP core); this chunk cannot import from src/.
const ACCENT = '#2271b1';
const TEXT = '#1e1e1e';
const TEXT_SECONDARY = '#50575e';
const DIM_NODE = 'rgba(220, 220, 222, 0.5)';
const DIM_EDGE = 'rgba(195, 200, 209, 0.08)';
// eslint-disable-next-line digispot-i18n/no-untranslated -- CSS font stack, never shown
const FONT = 'Inter, system-ui, sans-serif';
const LABEL_MAX = 60;
const PADDING = 0.08;

const truncate = (s: string) => (s.length > LABEL_MAX ? `${s.slice(0, LABEL_MAX - 1)}…` : s);

/** Page labels start clear of the node and its rings, on a white halo. */
function drawLabel(ctx: CanvasRenderingContext2D, data: { x: number; y: number; size: number; label?: string | null }) {
  if (!data.label) return;
  ctx.font = `500 12px ${FONT}`;
  const x = data.x + data.size + 4;
  const y = data.y + 4;
  ctx.lineWidth = 3;
  ctx.strokeStyle = 'rgba(255, 255, 255, 0.92)';
  ctx.lineJoin = 'round';
  ctx.strokeText(data.label, x, y);
  ctx.fillStyle = TEXT;
  ctx.fillText(data.label, x, y);
}

/** Convex hull (monotone chain). */
function convexHull(points: [number, number][]): [number, number][] {
  const p = [...points].sort((a, b) => a[0] - b[0] || a[1] - b[1]);
  if (p.length < 3) return p;
  const cross = (o: number[], a: number[], b: number[]) => (a[0] - o[0]) * (b[1] - o[1]) - (a[1] - o[1]) * (b[0] - o[0]);
  const lower: [number, number][] = [];
  for (const pt of p) {
    while (lower.length >= 2 && cross(lower[lower.length - 2], lower[lower.length - 1], pt) <= 0) lower.pop();
    lower.push(pt);
  }
  const upper: [number, number][] = [];
  for (let i = p.length - 1; i >= 0; i--) {
    while (upper.length >= 2 && cross(upper[upper.length - 2], upper[upper.length - 1], p[i]) <= 0) upper.pop();
    upper.push(p[i]);
  }
  return lower.slice(0, -1).concat(upper.slice(0, -1));
}

const alpha = (hex: string, a: number) => {
  const n = parseInt(hex.slice(1), 16);
  return `rgba(${(n >> 16) & 255}, ${(n >> 8) & 255}, ${n & 255}, ${a})`;
};

/** Community-first layout: centroids from the cluster super-graph, then FA2. */
function layout(graph: Graph, edges: ViewEdge[], spread: number) {
  let free = 0;
  graph.forEachNode((_, a) => {
    if (!a.fixed) free++;
  });
  if (free === 0 || graph.order < 2) return;

  // 1. Cluster super-graph → centroids.
  const centroids = new Map<string, { x: number; y: number }>();
  const members = new Map<string, string[]>();
  graph.forEachNode((id, a) => {
    const c = String(a.cluster ?? id);
    if (!members.has(c)) members.set(c, []);
    members.get(c)!.push(id);
  });
  if (members.size > 1) {
    const sup = new Graph({ type: 'undirected' });
    let k = 0;
    for (const [c, list] of members) {
      const angle = (2 * Math.PI * k++) / members.size;
      sup.addNode(c, { x: Math.cos(angle) * 10, y: Math.sin(angle) * 10, size: Math.sqrt(list.length) });
    }
    for (const e of edges) {
      if (!e.layout || !graph.hasNode(e.source) || !graph.hasNode(e.target)) continue;
      const a = String(graph.getNodeAttribute(e.source, 'cluster') ?? e.source);
      const b = String(graph.getNodeAttribute(e.target, 'cluster') ?? e.target);
      if (a === b) continue;
      if (sup.hasEdge(a, b)) sup.updateEdgeAttribute(a, b, 'weight', (w) => (w ?? 0) + 1);
      else sup.addEdge(a, b, { weight: 1 });
    }
    forceAtlas2.assign(sup, {
      iterations: 120,
      getEdgeWeight: 'weight',
      settings: { gravity: 1, scalingRatio: 20, linLogMode: true, adjustSizes: true },
    });
    // Spread centroids by cluster size so islands have room.
    let seed = 7;
    const rnd = () => {
      seed = (seed * 1103515245 + 12345) & 0x7fffffff;
      return seed / 0x7fffffff - 0.5;
    };
    for (const [c, list] of members) {
      const cx = sup.getNodeAttribute(c, 'x') * 7;
      const cy = sup.getNodeAttribute(c, 'y') * 7;
      centroids.set(c, { x: cx, y: cy });
      const r = 1.5 + Math.sqrt(list.length);
      for (const id of list) {
        if (graph.getNodeAttribute(id, 'fixed')) continue;
        graph.mergeNodeAttributes(id, { x: cx + rnd() * r, y: cy + rnd() * r });
      }
    }
  }

  // 2. Force layout on a weighted copy (sitewide links and opportunities out).
  const lay = new Graph({ type: 'undirected', multi: false });
  graph.forEachNode((id, a) => lay.addNode(id, { x: a.x, y: a.y, size: a.size, fixed: a.fixed }));
  for (const e of edges) {
    if (!e.layout || !lay.hasNode(e.source) || !lay.hasNode(e.target) || e.source === e.target || lay.hasEdge(e.source, e.target)) continue;
    lay.addEdge(e.source, e.target, { weight: e.weight });
  }
  // Invisible anchor per cluster, pinned at its centroid: every member is tied
  // to it, so clusters stay islands instead of melting into one hub.
  for (const [c, list] of members) {
    const at = centroids.get(c);
    if (!at || list.length < 2) continue;
    const anchor = `__anchor:${c}`;
    lay.addNode(anchor, { x: at.x, y: at.y, size: 1, fixed: true });
    for (const id of list) lay.addEdge(id, anchor, { weight: 2.5 });
  }
  forceAtlas2.assign(lay, {
    iterations: lay.order > 600 ? 80 : lay.order > 200 ? 120 : 200,
    getEdgeWeight: 'weight',
    settings: {
      gravity: 0.6,
      scalingRatio: 4 * spread,
      linLogMode: true,
      outboundAttractionDistribution: true,
      barnesHutOptimize: lay.order > 300,
      adjustSizes: lay.order < 300,
    },
  });
  lay.forEachNode((id, a) => {
    if (graph.hasNode(id) && !graph.getNodeAttribute(id, 'fixed')) graph.mergeNodeAttributes(id, { x: a.x, y: a.y });
  });
  separateClusters(graph, members);
}

/**
 * Post-pass: push clusters apart until their bounding circles (plus a gap)
 * no longer overlap, moving the smaller group. Fixed nodes never move.
 */
function separateClusters(graph: Graph, members: Map<string, string[]>) {
  const groups = [...members.entries()].filter(([, list]) => list.length > 0);
  if (groups.length < 2) return;
  const circle = (list: string[]) => {
    let x = 0;
    let y = 0;
    for (const id of list) {
      x += graph.getNodeAttribute(id, 'x');
      y += graph.getNodeAttribute(id, 'y');
    }
    x /= list.length;
    y /= list.length;
    let r = 0;
    for (const id of list) r = Math.max(r, Math.hypot(graph.getNodeAttribute(id, 'x') - x, graph.getNodeAttribute(id, 'y') - y));
    return { x, y, r };
  };
  let span = 1;
  graph.forEachNode((_, a) => {
    span = Math.max(span, Math.abs(a.x), Math.abs(a.y));
  });
  // Hulls pad each node by ~10 px on screen, and labels sit above the hull: leave room.
  const gap = span * 0.14;
  for (let iter = 0; iter < 40; iter++) {
    let moved = false;
    const circles = groups.map(([, list]) => circle(list));
    for (let i = 0; i < groups.length; i++) {
      for (let j = i + 1; j < groups.length; j++) {
        const a = circles[i];
        const b = circles[j];
        const dx = b.x - a.x;
        const dy = b.y - a.y;
        const d = Math.hypot(dx, dy) || 1e-6;
        const overlap = a.r + b.r + gap - d;
        if (overlap <= 0) continue;
        const [move, sign] = groups[i][1].length < groups[j][1].length ? [groups[i][1], -1] : [groups[j][1], 1];
        const ux = (dx / d) * overlap * sign;
        const uy = (dy / d) * overlap * sign;
        for (const id of move) {
          if (graph.getNodeAttribute(id, 'fixed')) continue;
          graph.mergeNodeAttributes(id, { x: graph.getNodeAttribute(id, 'x') + ux, y: graph.getNodeAttribute(id, 'y') + uy });
        }
        moved = true;
      }
    }
    if (!moved) break;
  }
}

/** Point in polygon (ray casting). */
function inPolygon(x: number, y: number, poly: [number, number][]) {
  let inside = false;
  for (let i = 0, j = poly.length - 1; i < poly.length; j = i++) {
    const [xi, yi] = poly[i];
    const [xj, yj] = poly[j];
    if (yi > y !== yj > y && x < ((xj - xi) * (y - yi)) / (yj - yi) + xi) inside = !inside;
  }
  return inside;
}

export function createGraphView(
  container: HTMLElement,
  minimap: HTMLCanvasElement | null,
  nodes: ViewNode[],
  edges: ViewEdge[],
  hulls: Hull[],
  spread: number,
  handlers: ViewHandlers = {},
): GraphView {
  const graph = new Graph({ type: 'directed', multi: false, allowSelfLoops: false });

  const n = Math.max(1, nodes.length);
  nodes.forEach((node, i) => {
    const angle = (2 * Math.PI * i) / n;
    const radius = 10 + ((i * 7919) % 97) / 10;
    graph.addNode(node.id, {
      label: node.label,
      size: node.size,
      color: node.hollow ? '#ffffff' : node.color,
      baseColor: node.hollow ?? node.color,
      ringColor: node.hollow ?? node.ring ?? node.color,
      ringSize: node.hollow ? 2 : node.ring ? 2 : 0,
      gradeColor: node.gradeRing ?? node.color,
      gradeSize: node.gradeRing ? 2 : 0,
      kind: node.kind,
      cluster: node.cluster,
      rank: node.rank,
      x: node.x ?? Math.cos(angle) * radius,
      y: node.y ?? Math.sin(angle) * radius,
      fixed: !!node.fixed,
      type: 'bordered',
    });
  });
  edges.forEach((edge) => {
    if (graph.hasNode(edge.source) && graph.hasNode(edge.target) && edge.source !== edge.target && !graph.hasEdge(edge.source, edge.target)) {
      graph.addEdge(edge.source, edge.target, { layer: edge.layer, size: edge.size, color: edge.color, baseColor: edge.color });
    }
  });

  layout(graph, edges, spread);

  const state: ViewState = { hiddenLayers: [], selected: null, highlight: null, direction: 'both', labelBudget: 10 };
  let hovered: string | null = null;
  let labelled = new Set<string>();
  let hidden = new Set<string>();
  let highlight: Set<string> | null = null;

  const recompute = () => {
    const ranked = graph.nodes().sort((a, b) => graph.getNodeAttribute(a, 'rank') - graph.getNodeAttribute(b, 'rank'));
    labelled = new Set(ranked.slice(0, state.labelBudget));
    highlight = state.highlight ? new Set(state.highlight) : null;
    hidden = new Set();
    const sel = state.selected;
    if (sel && graph.hasNode(sel) && graph.getNodeAttribute(sel, 'kind') === 'page' && state.direction !== 'both') {
      const keep = new Set<string>([sel]);
      if (state.direction === 'in') graph.forEachInNeighbor(sel, (m) => keep.add(m));
      else graph.forEachOutNeighbor(sel, (m) => keep.add(m));
      graph.forEachNode((m) => {
        if (!keep.has(m)) hidden.add(m);
      });
    }
  };

  const edgeShown = (e: string) => !state.hiddenLayers.includes(graph.getEdgeAttribute(e, 'layer'));

  const focusSet = (): { id: string; near: Set<string> } | null => {
    const id = hovered ?? state.selected;
    if (!id || !graph.hasNode(id)) return null;
    const near = new Set<string>([id]);
    graph.forEachEdge(id, (e, _a, s, t) => {
      if (edgeShown(e)) near.add(s === id ? t : s);
    });
    return { id, near };
  };

  const labelPriority = (node: string): number | null => {
    if (hidden.has(node)) return null;
    const focus = focusSet();
    if (focus && !focus.near.has(node)) return null;
    if (highlight && !highlight.has(node)) return null;
    const rank = Number(graph.getNodeAttribute(node, 'rank'));
    if (focus?.id === node || state.selected === node) return -2e6;
    if (focus && focus.near.size <= 16) return -1e6 + rank;
    if (highlight && highlight.size <= 12) return -1e6 + rank;
    return labelled.has(node) ? rank : null;
  };
  let allowed = new Set<string>();
  const measure = document.createElement('canvas').getContext('2d');

  const renderer = new Sigma(graph, container, {
    renderEdgeLabels: false,
    labelFont: FONT,
    labelSize: 12,
    labelWeight: '500',
    labelColor: { color: TEXT },
    labelRenderedSizeThreshold: 0,
    // Room for labels, which run to the right of their node.
    stagePadding: 64,
    zIndex: true,
    defaultNodeType: 'bordered',
    defaultDrawNodeLabel: drawLabel,
    defaultDrawNodeHover: () => undefined,
    nodeProgramClasses: {
      bordered: createNodeBorderProgram({
        borders: [
          { size: { attribute: 'gradeSize', defaultValue: 0, mode: 'pixels' }, color: { attribute: 'gradeColor' } },
          { size: { attribute: 'ringSize', defaultValue: 0, mode: 'pixels' }, color: { attribute: 'ringColor' } },
          { size: { fill: true }, color: { attribute: 'color' } },
        ],
        drawLabel,
        drawHover: undefined,
      }),
    },
    nodeReducer: (node, data) => {
      const res: Record<string, unknown> = { ...data, label: '' };
      if (hidden.has(node)) return { ...res, hidden: true };
      const focus = focusSet();
      const inFocus = focus ? focus.near.has(node) : true;
      const lit = highlight ? highlight.has(node) : true;
      if (!inFocus || !lit) {
        res.color = DIM_NODE;
        res.ringColor = DIM_NODE;
        res.gradeColor = DIM_NODE;
        res.zIndex = 0;
        return res;
      }
      res.zIndex = 1;
      if (state.selected === node) {
        // Selected: brand accent ring, never black.
        res.ringColor = ACCENT;
        res.ringSize = 3;
        res.zIndex = 2;
      } else if (focus?.id === node) res.zIndex = 2;
      if (allowed.has(node)) {
        res.label = truncate(String(data.label));
        res.forceLabel = true;
      }
      return res;
    },
    edgeReducer: (edge, data) => {
      const res: Record<string, unknown> = { ...data };
      if (!edgeShown(edge)) return { ...res, hidden: true };
      const [s, t] = graph.extremities(edge);
      if (hidden.has(s) || hidden.has(t)) return { ...res, hidden: true };
      const focus = focusSet();
      if (focus) {
        if (s !== focus.id && t !== focus.id) return { ...res, color: DIM_EDGE, zIndex: 0 };
        res.color = ACCENT;
        res.size = Math.max(1.2, Number(data.size));
        res.zIndex = 1;
        if (data.layer === 'links' || data.layer === 'sitewide') res.type = 'arrow';
        return res;
      }
      if (highlight && !(highlight.has(s) || highlight.has(t))) return { ...res, color: DIM_EDGE };
      return res;
    },
  });

  // Hull layer under the WebGL nodes; hull labels on a layer above them.
  const hullCanvas = renderer.createCanvas('hulls', { beforeLayer: 'edges' });
  const hullLabelCanvas = renderer.createCanvas('hullLabels', { afterLayer: 'labels' });
  const hullCtx = hullCanvas.getContext('2d') as CanvasRenderingContext2D;
  const hullLabelCtx = hullLabelCanvas.getContext('2d') as CanvasRenderingContext2D;
  let hullBoxes: [number, number, number, number][] = [];
  let hullPolys: { id: string; poly: [number, number][]; area: number }[] = [];

  const drawHulls = () => {
    const { width, height } = renderer.getDimensions();
    const dpr = window.devicePixelRatio || 1;
    for (const cv of [hullCanvas, hullLabelCanvas]) {
      if (cv.width !== Math.round(width * dpr) || cv.height !== Math.round(height * dpr)) {
        cv.width = Math.round(width * dpr);
        cv.height = Math.round(height * dpr);
        cv.style.width = `${width}px`;
        cv.style.height = `${height}px`;
      }
    }
    for (const ctx of [hullCtx, hullLabelCtx]) {
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
      ctx.clearRect(0, 0, width, height);
    }
    hullBoxes = [];
    hullPolys = [];
    const focus = focusSet();
    for (const h of hulls) {
      const pts: [number, number][] = [];
      for (const id of h.members) {
        if (!graph.hasNode(id) || hidden.has(id)) continue;
        const d = renderer.getNodeDisplayData(id);
        if (!d) continue;
        const p = renderer.framedGraphToViewport({ x: d.x, y: d.y });
        const r = renderer.scaleSize(d.size) + 10;
        // Pad each point into a small octagon so the hull hugs node edges.
        for (let k = 0; k < 8; k++) pts.push([p.x + Math.cos((k * Math.PI) / 4) * r, p.y + Math.sin((k * Math.PI) / 4) * r]);
      }
      if (pts.length < 3) continue;
      const hull = convexHull(pts);
      const faded = focus && !h.members.some((m) => focus.near.has(m));
      hullPolys.push({ id: h.id, poly: hull, area: Math.abs(hull.reduce((sum, p, i) => sum + p[0] * hull[(i + 1) % hull.length][1] - hull[(i + 1) % hull.length][0] * p[1], 0)) / 2 });
      hullCtx.beginPath();
      hull.forEach(([x, y], i) => (i ? hullCtx.lineTo(x, y) : hullCtx.moveTo(x, y)));
      hullCtx.closePath();
      hullCtx.lineWidth = 1;
      if (h.muted) {
        hullCtx.setLineDash([4, 4]);
        hullCtx.strokeStyle = faded ? 'rgba(138, 148, 166, 0.15)' : 'rgba(138, 148, 166, 0.45)';
        hullCtx.stroke();
        hullCtx.setLineDash([]);
      } else {
        hullCtx.fillStyle = alpha(h.color, faded ? 0.02 : 0.06);
        hullCtx.fill();
        hullCtx.setLineDash([4, 4]);
        hullCtx.strokeStyle = faded ? 'rgba(138, 148, 166, 0.15)' : 'rgba(138, 148, 166, 0.45)';
        hullCtx.stroke();
        hullCtx.setLineDash([]);
      }
      // Label at the top edge of the hull, centred: always visible.
      const cx = hull.reduce((s, p) => s + p[0], 0) / hull.length;
      const top = Math.min(...hull.map((p) => p[1]));
      hullLabelCtx.font = `600 12px ${FONT}`;
      const w = hullLabelCtx.measureText(h.label).width;
      const x = Math.min(Math.max(cx - w / 2, 4), width - w - 4);
      const y = Math.max(top - 4, 14);
      hullLabelCtx.lineWidth = 4;
      hullLabelCtx.lineJoin = 'round';
      hullLabelCtx.strokeStyle = 'rgba(255, 255, 255, 0.95)';
      hullLabelCtx.strokeText(h.label, x, y);
      hullLabelCtx.fillStyle = faded ? 'rgba(80, 87, 94, 0.45)' : h.muted ? '#8a94a6' : TEXT_SECONDARY;
      hullLabelCtx.fillText(h.label, x, y);
      hullBoxes.push([x - 2, y - 12, x + w + 2, y + 4]);
    }
  };

  /** Greedy collision pass; hull labels are placed first and always win. */
  const placeLabels = (): boolean => {
    if (measure) measure.font = `500 12px ${FONT}`;
    const ranked: [string, number][] = [];
    graph.forEachNode((node) => {
      const pr = labelPriority(node);
      if (pr !== null) ranked.push([node, pr]);
    });
    ranked.sort((a, b) => a[1] - b[1]);
    const { width: viewW, height: viewH } = renderer.getDimensions();
    const boxes = [...hullBoxes];
    const next = new Set<string>();
    for (const [node] of ranked) {
      const d = renderer.getNodeDisplayData(node);
      if (!d) continue;
      const p = renderer.framedGraphToViewport({ x: d.x, y: d.y });
      const r = renderer.scaleSize(d.size);
      const w = (measure ? measure.measureText(truncate(String(graph.getNodeAttribute(node, 'label')))).width : 140) + 6;
      const box: [number, number, number, number] = [p.x + r + 3, p.y - 8, p.x + r + 3 + w, p.y + 8];
      // Never draw a label that would run off the canvas.
      if (box[2] > viewW - 4 || box[1] < 2 || box[3] > viewH - 2) continue;
      if (boxes.some((b) => box[0] < b[2] && box[2] > b[0] && box[1] < b[3] && box[3] > b[1])) continue;
      boxes.push(box);
      next.add(node);
    }
    const changed = next.size !== allowed.size || [...next].some((m) => !allowed.has(m));
    allowed = next;
    return changed;
  };

  let labelFrame = 0;
  const scheduleLabels = () => {
    if (labelFrame) return;
    labelFrame = requestAnimationFrame(() => {
      labelFrame = 0;
      drawHulls();
      if (placeLabels()) renderer.refresh({ skipIndexation: true });
    });
  };
  renderer.on('afterRender', () => {
    drawHulls();
  });

  const fit = (animate = true) => {
    const camera = renderer.getCamera();
    const target = { x: 0.5, y: 0.5, ratio: 1 + PADDING * 2, angle: 0 };
    if (animate) camera.animate(target, { duration: 300 });
    else camera.setState(target);
  };

  recompute();
  fit(false);
  renderer.refresh();
  scheduleLabels();
  renderer.getCamera().on('updated', scheduleLabels);
  const observer = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(() => {
    renderer.resize(true);
    renderer.refresh();
    fit(false);
  }) : null;
  observer?.observe(container);

  renderer.on('clickNode', ({ node }) => handlers.onClickNode?.(node));
  renderer.on('doubleClickNode', ({ node, preventSigmaDefault }) => {
    preventSigmaDefault();
    handlers.onDoubleClickNode?.(node);
  });
  renderer.on('clickStage', () => handlers.onClickStage?.());
  // Hovering a hull (background, no node under the pointer) shows its cluster card.
  let hullHover: string | null = null;
  renderer.on('moveBody', ({ event }) => {
    if (hovered) return;
    const hit = hullPolys.filter((h) => inPolygon(event.x, event.y, h.poly)).sort((a, b) => a.area - b.area)[0];
    const id = hit ? hit.id : null;
    if (id === hullHover) return;
    hullHover = id;
    handlers.onHover?.(id ? `hull:${id}` : null, id ? { x: event.x, y: event.y } : undefined);
  });
  const onLeave = () => {
    if (hullHover) {
      hullHover = null;
      handlers.onHover?.(null);
    }
  };
  container.addEventListener('mouseleave', onLeave);
  renderer.on('enterNode', ({ node }) => {
    hovered = node;
    hullHover = null;
    container.style.cursor = 'pointer';
    const p = renderer.graphToViewport(graph.getNodeAttributes(node) as { x: number; y: number });
    handlers.onHover?.(node, p);
    renderer.refresh({ skipIndexation: true });
    scheduleLabels();
  });
  renderer.on('leaveNode', () => {
    hovered = null;
    container.style.cursor = '';
    handlers.onHover?.(null);
    renderer.refresh({ skipIndexation: true });
    scheduleLabels();
  });

  const detachMinimap = minimap ? attachMinimap(renderer, graph, minimap) : () => undefined;

  return {
    update(next) {
      Object.assign(state, next);
      recompute();
      renderer.refresh({ skipIndexation: true });
      scheduleLabels();
    },
    zoom(direction) {
      const camera = renderer.getCamera();
      if (direction > 0) camera.animatedZoom({ duration: 200 });
      else camera.animatedUnzoom({ duration: 200 });
    },
    fit() {
      fit();
    },
    focus(id) {
      if (!graph.hasNode(id)) return;
      const p = renderer.getNodeDisplayData(id);
      if (p) renderer.getCamera().animate({ x: p.x, y: p.y, ratio: 0.45 }, { duration: 350 });
    },
    positions() {
      const out: Record<string, [number, number]> = {};
      graph.forEachNode((id, a) => {
        out[id] = [Math.round(a.x * 10) / 10, Math.round(a.y * 10) / 10];
      });
      return out;
    },
    kill() {
      if (labelFrame) cancelAnimationFrame(labelFrame);
      observer?.disconnect();
      container.removeEventListener('mouseleave', onLeave);
      renderer.getCamera().removeListener('updated', scheduleLabels);
      detachMinimap();
      renderer.kill();
      graph.clear();
    },
  };
}

/** Minimap: every node as a dot plus the visible area; click or drag to pan. */
function attachMinimap(renderer: Sigma, graph: Graph, canvas: HTMLCanvasElement): () => void {
  const ctx = canvas.getContext('2d');
  if (!ctx) return () => undefined;
  const dpr = window.devicePixelRatio || 1;
  const cw = canvas.clientWidth;
  const ch = canvas.clientHeight;
  canvas.width = cw * dpr;
  canvas.height = ch * dpr;
  ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
  const pad = 6;
  let x1 = Infinity;
  let y1 = Infinity;
  let x2 = -Infinity;
  let y2 = -Infinity;
  graph.forEachNode((_, a) => {
    x1 = Math.min(x1, a.x);
    y1 = Math.min(y1, a.y);
    x2 = Math.max(x2, a.x);
    y2 = Math.max(y2, a.y);
  });
  const w = Math.max(1e-6, x2 - x1);
  const h = Math.max(1e-6, y2 - y1);
  const scale = Math.min((cw - 2 * pad) / w, (ch - 2 * pad) / h);
  const ox = pad + (cw - 2 * pad - w * scale) / 2;
  const oy = pad + (ch - 2 * pad - h * scale) / 2;
  const toMini = (x: number, y: number) => ({ x: ox + (x - x1) * scale, y: oy + (y2 - y) * scale });
  const fromMini = (mx: number, my: number) => ({ x: x1 + (mx - ox) / scale, y: y2 - (my - oy) / scale });

  let frame = 0;
  const draw = () => {
    frame = 0;
    ctx.clearRect(0, 0, cw, ch);
    graph.forEachNode((_, a) => {
      const p = toMini(a.x, a.y);
      ctx.fillStyle = String(a.baseColor ?? '#8a94a6');
      ctx.beginPath();
      ctx.arc(p.x, p.y, a.kind === 'cluster' ? 2.6 : 1.5, 0, Math.PI * 2);
      ctx.fill();
    });
    const { width, height } = renderer.getDimensions();
    const a = renderer.viewportToGraph({ x: 0, y: 0 });
    const b = renderer.viewportToGraph({ x: width, y: height });
    const p1 = toMini(Math.min(a.x, b.x), Math.max(a.y, b.y));
    const p2 = toMini(Math.max(a.x, b.x), Math.min(a.y, b.y));
    ctx.strokeStyle = ACCENT;
    ctx.lineWidth = 1.5;
    ctx.fillStyle = 'rgba(34, 113, 177, 0.08)';
    ctx.fillRect(p1.x, p1.y, p2.x - p1.x, p2.y - p1.y);
    ctx.strokeRect(p1.x, p1.y, p2.x - p1.x, p2.y - p1.y);
  };
  const schedule = () => {
    if (!frame) frame = requestAnimationFrame(draw);
  };
  const camera = renderer.getCamera();
  camera.on('updated', schedule);
  schedule();

  let dragging = false;
  const moveTo = (ev: PointerEvent) => {
    const rect = canvas.getBoundingClientRect();
    const g = fromMini(ev.clientX - rect.left, ev.clientY - rect.top);
    const target = renderer.viewportToFramedGraph(renderer.graphToViewport(g));
    camera.setState({ ...camera.getState(), x: target.x, y: target.y });
  };
  const down = (ev: PointerEvent) => {
    dragging = true;
    canvas.setPointerCapture(ev.pointerId);
    moveTo(ev);
  };
  const move = (ev: PointerEvent) => {
    if (dragging) moveTo(ev);
  };
  const up = () => {
    dragging = false;
  };
  canvas.addEventListener('pointerdown', down);
  canvas.addEventListener('pointermove', move);
  canvas.addEventListener('pointerup', up);
  return () => {
    camera.removeListener('updated', schedule);
    if (frame) cancelAnimationFrame(frame);
    canvas.removeEventListener('pointerdown', down);
    canvas.removeEventListener('pointermove', move);
    canvas.removeEventListener('pointerup', up);
  };
}
