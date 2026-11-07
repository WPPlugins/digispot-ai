import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Maximize, Plug, Minimize, Network, PanelRightClose, PanelRightOpen, RefreshCw, Shrink } from 'lucide-react';
import { PageHeader } from '../components/ui/page-header';
import { Button } from '../components/ui/button';
import AppNotice from '../components/ui/app-notice';
import { getSiteGraph, type SiteGraph as SiteGraphData } from '../api/siteGraphApi';
import { GraphCanvas, type HoverInfo } from '../components/site-graph/GraphCanvas';
import { GraphToolbar, mapButton, type ToolbarSettings } from '../components/site-graph/GraphToolbar';
import {
  ClusterPanel,
  GraphStateCard,
  HoverCard,
  KpiStrip,
  Legend,
  MobileClusterList,
  PagePanel,
  WhatToFix,
  type PageActions,
} from '../components/site-graph/SiteGraphPanels';
import {
  DEFAULT_LAYERS,
  bubbleId,
  buildModel,
  effectiveMode,
  indexGraph,
  layerCounts,
  overlayIds,
  type ColorBy,
  type Overlay,
} from '../components/site-graph/model';
import { clearPositions, readPositions, readSettings, writeSettings } from '../components/site-graph/storage';
import type { EdgeLayer, ViewState } from '../components/site-graph/graphRenderer';

/**
 * Site Graph (Content → Site Graph, Beta): how pages connect, what they rank
 * for and where links are missing. Data: GET /graph. Canvas: lazy chunk.
 */

type Saved = Omit<ToolbarSettings, 'colorBy'> & { colorByMode: Record<'clusters' | 'pages', ColorBy> };

// Clusters read best in cluster colours; pages in audit grades. Each view
// remembers its own choice.
const DEFAULTS: Saved = {
  density: 'auto',
  colorByMode: { clusters: 'cluster', pages: 'cluster' },
  sizeBy: 'authority',
  layers: DEFAULT_LAYERS,
  spread: 1,
  labels: 1,
};

type Selection = { kind: 'page' | 'cluster'; id: string } | null;

function ago(iso: string): string {
  const mins = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 60000));
  if (mins < 1) return __('just now', 'digispot-ai');
  if (mins < 60) return sprintf(_n('%d minute ago', '%d minutes ago', mins, 'digispot-ai'), mins);
  const hours = Math.round(mins / 60);
  if (hours < 48) return sprintf(_n('%d hour ago', '%d hours ago', hours, 'digispot-ai'), hours);
  const days = Math.round(hours / 24);
  return sprintf(_n('%d day ago', '%d days ago', days, 'digispot-ai'), days);
}

export default function SiteGraph() {
  const navigate = useNavigate();
  const [data, setData] = useState<SiteGraphData | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [settings, setSettings] = useState<Saved>(() => {
    const s = readSettings(DEFAULTS);
    return { ...s, layers: { ...DEFAULT_LAYERS, ...s.layers }, colorByMode: { ...DEFAULTS.colorByMode, ...s.colorByMode } };
  });
  const [overlay, setOverlay] = useState<Overlay | null>(null);
  const [selection, setSelection] = useState<Selection>(null);
  const [expanded, setExpanded] = useState<Set<string>>(new Set());
  const [direction, setDirection] = useState<'both' | 'in' | 'out'>('both');
  const [focus, setFocus] = useState<{ id: string; nonce: number } | null>(null);
  const [layoutNonce, setLayoutNonce] = useState(0);
  const [fullscreen, setFullscreen] = useState(false);
  const [panelOpen, setPanelOpen] = useState(true);
  const shell = useRef<HTMLDivElement>(null);

  const load = useCallback((refresh = false) => {
    setLoading(true);
    setError(null);
    getSiteGraph(refresh)
      .then(setData)
      .catch((e: unknown) => setError(e instanceof Error ? e.message : __('Something went wrong.', 'digispot-ai')))
      .finally(() => setLoading(false));
  }, []);

  useEffect(() => load(), [load]);
  useEffect(() => writeSettings(settings), [settings]);
  useEffect(() => {
    const onChange = () => setFullscreen(document.fullscreenElement === shell.current);
    document.addEventListener('fullscreenchange', onChange);
    return () => document.removeEventListener('fullscreenchange', onChange);
  }, []);

  const ix = useMemo(() => (data ? indexGraph(data) : null), [data]);
  const mode = ix ? effectiveMode(ix, settings.density) : 'clusters';
  const hasGsc = !!data?.has_gsc;
  const sizeBy = hasGsc ? settings.sizeBy : 'authority';
  const colorBy = settings.colorByMode[mode];
  const { terms, queries, authors } = settings.layers;

  const model = useMemo(() => {
    if (!data || !ix) return null;
    // Read fresh each time: the canvas writes positions after every layout,
    // so a colour or layer change keeps the map where it was.
    const positions = readPositions(mode);
    void layoutNonce;
    return buildModel(data, ix, {
      mode,
      expanded,
      colorBy,
      sizeBy,
      layers: { ...DEFAULT_LAYERS, terms, queries: queries && hasGsc, authors },
      hasGsc,
      tier: data.tier,
      positions,
    });
  }, [data, ix, mode, expanded, colorBy, sizeBy, terms, queries, authors, hasGsc, layoutNonce]);

  const selectedNode = useMemo(() => {
    if (!selection || !ix || !model) return null;
    if (selection.kind === 'page') return selection.id;
    const c = ix.clusterById.get(selection.id);
    return c && !expanded.has(c.id) ? bubbleId(c) : null;
  }, [selection, ix, model, expanded]);

  const viewState: ViewState = useMemo(() => {
    const hidden: EdgeLayer[] = [];
    if (!settings.layers.links) hidden.push('links');
    if (!settings.layers.sitewide) hidden.push('sitewide');
    if (!settings.layers.similar) hidden.push('similar');
    return {
      hiddenLayers: hidden,
      selected: selectedNode,
      highlight: data && ix && model ? overlayIds(data, ix, overlay, mode, model) : null,
      direction: selection?.kind === 'page' ? direction : 'both',
      labelBudget: Math.round(10 * settings.labels),
    };
  }, [settings.layers.links, settings.layers.sitewide, settings.layers.similar, settings.labels, selectedNode, data, ix, model, overlay, mode, selection, direction]);

  const updateSettings = (next: Partial<ToolbarSettings>) => {
    if (next.spread !== undefined && next.spread !== settings.spread) {
      clearPositions();
      setLayoutNonce((n) => n + 1);
    }
    const { colorBy: nextColor, ...rest } = next;
    setSettings((s) => ({
      ...s,
      ...rest,
      colorByMode: nextColor ? { ...s.colorByMode, [mode]: nextColor } : s.colorByMode,
    }));
  };

  const selectPage = useCallback(
    (id: string) => {
      if (!ix) return;
      const p = ix.pageById.get(id);
      if (!p) return;
      setSelection({ kind: 'page', id });
      setDirection('both');
      if (mode === 'clusters' && p.cluster) setExpanded((e) => (e.has(p.cluster!) ? e : new Set(e).add(p.cluster!)));
      setFocus({ id, nonce: Date.now() });
    },
    [ix, mode],
  );

  const selectCluster = useCallback(
    (id: string) => {
      if (!ix) return;
      const c = ix.clusterById.get(id);
      setSelection({ kind: 'cluster', id });
      if (c) setFocus({ id: bubbleId(c), nonce: Date.now() });
    },
    [ix],
  );

  const toggleExpand = useCallback((id: string) => {
    setExpanded((e) => {
      const next = new Set(e);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  }, []);

  const onClickNode = useCallback(
    (id: string) => {
      if (id.startsWith('page:')) selectPage(id);
      else {
        const cid = model?.bubbleToCluster.get(id);
        if (cid) setSelection({ kind: 'cluster', id: cid });
      }
    },
    [model, selectPage],
  );

  const onDoubleClickNode = useCallback(
    (id: string) => {
      if (id.startsWith('page:')) {
        navigate(`/seo-audit/${Number(id.replace('page:', ''))}`);
        return;
      }
      const cid = model?.bubbleToCluster.get(id);
      if (cid) {
        toggleExpand(cid);
        setSelection({ kind: 'cluster', id: cid });
      }
    },
    [model, toggleExpand, navigate],
  );

  const actions: PageActions = useMemo(
    () => ({
      openAudit: (id) => navigate(`/seo-audit/${Number(id.replace('page:', ''))}`),
      editUrl: (id) => (data?.edit_url ? data.edit_url.replace('%d', String(Number(id.replace('page:', '')))) : null),
      viewUrl: (id) => ix?.pageById.get(id)?.url ?? null,
      selectPage,
      selectCluster,
    }),
    [navigate, data, ix, selectPage, selectCluster],
  );

  const toggleFullscreen = () => {
    if (document.fullscreenElement) void document.exitFullscreen();
    else void shell.current?.requestFullscreen?.();
  };

  const renderHover = useCallback(
    (h: HoverInfo) =>
      ix && data ? (
        <HoverCard data={data} ix={ix} id={h.id} clusterId={h.id.startsWith('hull:') ? h.id.slice(5) : model?.bubbleToCluster.get(h.id)} />
      ) : null,
    [ix, data, model],
  );

  const header = (
    <>
    <PageHeader
      title={__('Site Structure', 'digispot-ai')}
      description={__('How your pages connect, what they rank for, and where links are missing.', 'digispot-ai')}
      icon={<Network size={16} />}
      actions={
        data ? (
          <>
            {window.digispotAiData?.aiAgents !== false && (
              <Button variant="outline" size="sm" onClick={() => navigate('/ai-agent')} title={__('Ask Claude about your site structure', 'digispot-ai')}>
                <Plug />
                <span className="hidden sm:inline">{__('Use with Claude', 'digispot-ai')}</span>
              </Button>
            )}
            <Button variant="outline" size="sm" onClick={() => load(true)} disabled={loading}>
              <RefreshCw className={loading ? 'animate-spin' : ''} />
              <span className="hidden sm:inline">{__('Rebuild', 'digispot-ai')}</span>
            </Button>
          </>
        ) : undefined
      }
    />
    </>
  );

  if (loading && !data) {
    return (
      <div className="min-w-0">
        {header}
        <GraphStateCard kind="building" />
      </div>
    );
  }
  if (error && !data) {
    return (
      <div className="min-w-0">
        {header}
        <GraphStateCard kind="failed" message={error} onRetry={() => load()} />
      </div>
    );
  }
  if (!data || !ix || !model || ix.pages.length === 0) {
    return (
      <div className="min-w-0">
        {header}
        <GraphStateCard kind="empty" />
      </div>
    );
  }

  const orphanTotal = data.counts?.orphans ?? data.insights.orphans.length;
  const tierLabel = { S: __('Small site', 'digispot-ai'), M: __('Medium site', 'digispot-ai'), L: __('Large site', 'digispot-ai') }[data.tier];
  const hasAudit = data.has_audit ?? ix.pages.some((p) => p.grade);
  const selectedPage = selection?.kind === 'page' ? ix.pageById.get(selection.id) ?? null : null;
  const selectedCluster = selection?.kind === 'cluster' ? ix.clusterById.get(selection.id) ?? null : null;
  const counts = layerCounts(data, ix);

  const panel = selectedPage ? (
    <PagePanel data={data} ix={ix} page={selectedPage} direction={direction} onDirection={setDirection} onClose={() => setSelection(null)} a={actions} />
  ) : selectedCluster ? (
    <ClusterPanel
      data={data}
      ix={ix}
      cluster={selectedCluster}
      expanded={expanded.has(selectedCluster.id)}
      onExpand={() => toggleExpand(selectedCluster.id)}
      onClose={() => setSelection(null)}
      a={actions}
    />
  ) : (
    <WhatToFix data={data} ix={ix} orphanTotal={orphanTotal} a={actions} />
  );

  return (
    <div className="min-w-0">
      {header}
      <div className="-mt-1 mb-3 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-gray-500">
        <span className="rounded border border-brand-200 bg-brand-50 px-1.5 py-0.5 text-3xs font-bold uppercase tracking-wide text-brand-700">{__('Beta', 'digispot-ai')}</span>
        <span>{tierLabel}</span>
        <span aria-hidden>·</span>
        <span>{sprintf(__('Built %s', 'digispot-ai'), ago(data.generated_at))}</span>
        <span aria-hidden>·</span>
        {data.has_gsc ? (
          <span>{sprintf(_n('Search data: last %d day', 'Search data: last %d days', data.window_days, 'digispot-ai'), data.window_days)}</span>
        ) : (
          <span>
            {__('No Search Console data yet: clusters come from links and categories.', 'digispot-ai')}{' '}
            <a href="#/settings/connections" className="text-brand-600 hover:underline">
              {__('Connect Search Console', 'digispot-ai')}
            </a>
          </span>
        )}
      </div>

      {!hasAudit && (
        <AppNotice
          variant="info"
          className="mb-3"
          message={__('Run the site audit to colour pages by grade. The map below already shows how your pages link.', 'digispot-ai')}
          action={{ label: __('Run the audit', 'digispot-ai'), onClick: () => navigate('/seo-audit') }}
        />
      )}
      {data.truncated && (
        <AppNotice
          variant="warning"
          className="mb-3"
          message={sprintf(__('This site is large, so the map shows the first %d pages. Clusters and fixes cover those pages.', 'digispot-ai'), ix.pages.length)}
        />
      )}

      <KpiStrip data={data} orphanTotal={orphanTotal} overlay={overlay} onOverlay={setOverlay} />

      <div
        ref={shell}
        className={`grid min-w-0 gap-3 ${fullscreen ? 'h-screen grid-rows-[auto_minmax(0,1fr)] bg-[#f6f7f7] p-3' : ''} ${panelOpen || !fullscreen ? 'lg:grid-cols-3' : ''}`}
      >
        {fullscreen && (
          // Full-screen header: title on the left, panel toggle and exit top-right.
          <div className="col-span-full flex items-center justify-between gap-3">
            <div className="flex items-center gap-2 text-sm font-semibold text-gray-900">
              <Network size={16} className="text-brand-500" />
              {__('Site Structure', 'digispot-ai')}
            </div>
            <div className="flex items-center gap-1.5">
              <button type="button" className={mapButton} onClick={() => setPanelOpen((o) => !o)} aria-pressed={panelOpen}>
                {panelOpen ? <PanelRightClose size={12} /> : <PanelRightOpen size={12} />}
                {panelOpen ? __('Hide panel', 'digispot-ai') : __('Show panel', 'digispot-ai')}
              </button>
              <button type="button" className={mapButton} onClick={toggleFullscreen} title={__('Exit full screen (Esc)', 'digispot-ai')}>
                <Minimize size={12} />
                {__('Exit full screen', 'digispot-ai')}
              </button>
            </div>
          </div>
        )}
        <div className={`hidden min-w-0 flex-col overflow-hidden border border-gray-200 bg-white border border-gray-200 rounded-card shadow-card md:flex ${panelOpen || !fullscreen ? 'lg:col-span-2' : ''}`}>
          <GraphToolbar
            settings={{ ...settings, colorBy, sizeBy }}
            onChange={updateSettings}
            onReset={() => {
              setSettings(DEFAULTS);
              setOverlay(null);
              setExpanded(new Set());
              clearPositions();
              setLayoutNonce((n) => n + 1);
            }}
            hasGsc={hasGsc}
            pagesView={mode === 'pages' || expanded.size > 0}
            layerCounts={counts}
            overlay={overlay}
            onOverlay={setOverlay}
            overlayCounts={{
              orphans: orphanTotal,
              cannibal: data.insights.cannibal_pairs.length,
              declared: data.insights.declared_vs_actual.length,
              opportunities: data.insights.link_candidates.length,
            }}
            searchItems={ix.pages.map((p) => ({ id: p.id, label: ix.labels.get(p.id) ?? p.label }))}
            onPick={selectPage}
          />
          <div className={`relative ${fullscreen ? 'min-h-0 flex-1' : 'h-[560px]'} bg-[#fbfbfc]`}>
            <div className="absolute left-2 top-2 z-10 flex gap-1.5">
              {!fullscreen && (
                <button type="button" className={mapButton} onClick={toggleFullscreen}>
                  <Maximize size={12} />
                  {__('Full screen', 'digispot-ai')}
                </button>
              )}
              {expanded.size > 0 && (
                <button type="button" className={mapButton} onClick={() => setExpanded(new Set())}>
                  <Shrink size={12} />
                  {__('Collapse all', 'digispot-ai')}
                </button>
              )}
            </div>
            <GraphCanvas
              nodes={model.nodes}
              edges={model.edges}
              hulls={model.hulls}
              view={mode}
              spread={settings.spread}
              state={viewState}
              focus={focus}
              onClickNode={onClickNode}
              onDoubleClickNode={onDoubleClickNode}
              onClickStage={() => setSelection(null)}
              renderHover={renderHover}
            />
          </div>
          <Legend colorBy={colorBy} clusters={mode === 'clusters' && expanded.size === 0} data={data} ix={ix} />
          {model.hiddenClusters > 0 && (
            <p className="border-t border-gray-100 px-3 py-1 text-3xs text-gray-500">
              {sprintf(
                _n('%d small cluster is not drawn; find its pages with search.', '%d small clusters are not drawn; find their pages with search.', model.hiddenClusters, 'digispot-ai'),
                model.hiddenClusters,
              )}
            </p>
          )}
        </div>

        {(panelOpen || !fullscreen) && (
          <aside className={`hidden min-w-0 overflow-y-auto border border-gray-200 bg-white border border-gray-200 rounded-card shadow-card p-3 md:block ${fullscreen ? '' : 'lg:max-h-[700px]'}`}>
            {panel}
          </aside>
        )}

        <div className="min-w-0 space-y-3 md:hidden">
          <p className="rounded-md border border-gray-200 bg-white px-3 py-2 text-xs text-gray-500">{__('Open on a larger screen for the map.', 'digispot-ai')}</p>
          <div className="border border-gray-200 bg-white border border-gray-200 rounded-card shadow-card p-3">
            <MobileClusterList data={data} ix={ix} a={actions} />
          </div>
          <div className="border border-gray-200 bg-white border border-gray-200 rounded-card shadow-card p-3">
            <WhatToFix data={data} ix={ix} orphanTotal={orphanTotal} a={actions} />
          </div>
        </div>
      </div>
    </div>
  );
}
