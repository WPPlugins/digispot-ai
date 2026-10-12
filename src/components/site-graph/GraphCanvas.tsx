import { useEffect, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Maximize2, Minus, Plus } from 'lucide-react';
import AppNotice from '../ui/app-notice';
import type { GraphView, Hull, ViewEdge, ViewNode, ViewState } from './graphRenderer';
import { writePositions } from './storage';

export interface HoverInfo {
  id: string;
  x: number;
  y: number;
}

interface Props {
  nodes: ViewNode[];
  edges: ViewEdge[];
  hulls: Hull[];
  view: 'clusters' | 'pages';
  spread: number;
  state: ViewState;
  /** Change the nonce to fly the camera to `focusId`. */
  focus: { id: string; nonce: number } | null;
  onClickNode: (id: string) => void;
  onDoubleClickNode: (id: string) => void;
  onClickStage: () => void;
  renderHover: (hover: HoverInfo) => React.ReactNode;
}

/**
 * React host for the lazy sigma canvas (`graphRenderer`, its own chunk).
 * Rebuilds the view when the node/edge set changes, otherwise only pushes
 * state (layers, selection, highlight, labels) into the reducers.
 */
export function GraphCanvas({ nodes, edges, hulls, view, spread, state, focus, onClickNode, onDoubleClickNode, onClickStage, renderHover }: Props) {
  const host = useRef<HTMLDivElement>(null);
  const mini = useRef<HTMLCanvasElement>(null);
  const viewRef = useRef<GraphView | null>(null);
  const stateRef = useRef(state);
  const handlers = useRef({ onClickNode, onDoubleClickNode, onClickStage });
  const [failed, setFailed] = useState(false);
  const [hover, setHover] = useState<HoverInfo | null>(null);
  stateRef.current = state;
  handlers.current = { onClickNode, onDoubleClickNode, onClickStage };

  useEffect(() => {
    let cancelled = false;
    setFailed(false);
    import('./graphRenderer')
      .then(({ createGraphView }) => {
        if (cancelled || !host.current) return;
        const v = createGraphView(host.current, mini.current, nodes, edges, hulls, spread, {
          onClickNode: (id) => handlers.current.onClickNode(id),
          onDoubleClickNode: (id) => handlers.current.onDoubleClickNode(id),
          onClickStage: () => handlers.current.onClickStage(),
          onHover: (id, at) => setHover(id && at ? { id, x: at.x, y: at.y } : null),
        });
        v.update(stateRef.current);
        viewRef.current = v;
        writePositions(view, v.positions());
      })
      .catch(() => {
        if (!cancelled) setFailed(true);
      });
    return () => {
      cancelled = true;
      viewRef.current?.kill();
      viewRef.current = null;
      setHover(null);
    };
  }, [nodes, edges, hulls, view, spread]);

  useEffect(() => {
    viewRef.current?.update(state);
  }, [state]);

  useEffect(() => {
    if (focus) viewRef.current?.focus(focus.id);
  }, [focus]);

  if (failed) {
    return (
      <div className="p-4">
        <AppNotice variant="error" message={__('The map could not load. Reload the page to try again.', 'digispot-ai')} />
      </div>
    );
  }

  const btn =
    'flex h-7 w-7 items-center justify-center rounded border border-gray-200 bg-white text-gray-600 shadow-xs hover:bg-gray-50 hover:text-gray-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500';

  return (
    <div className="relative h-full w-full">
      <div ref={host} className="h-full w-full" role="img" aria-label={__('Site graph map', 'digispot-ai')} />
      <div className="absolute right-2 top-2 flex flex-col gap-1">
        <button type="button" className={btn} onClick={() => viewRef.current?.zoom(1)} aria-label={__('Zoom in', 'digispot-ai')} title={__('Zoom in', 'digispot-ai')}>
          <Plus size={14} />
        </button>
        <button type="button" className={btn} onClick={() => viewRef.current?.zoom(-1)} aria-label={__('Zoom out', 'digispot-ai')} title={__('Zoom out', 'digispot-ai')}>
          <Minus size={14} />
        </button>
        <button type="button" className={btn} onClick={() => viewRef.current?.fit()} aria-label={__('Fit to screen', 'digispot-ai')} title={__('Fit to screen', 'digispot-ai')}>
          <Maximize2 size={13} />
        </button>
      </div>
      <canvas
        ref={mini}
        className="absolute bottom-2 left-2 h-[92px] w-[140px] cursor-crosshair rounded border border-gray-200 bg-white/90"
        aria-label={__('Minimap: click or drag to move around the map', 'digispot-ai')}
      />
      {hover && (
        <div
          className="pointer-events-none absolute z-10 w-64 max-w-[70%] rounded-md border border-gray-200 bg-white p-2.5 text-xs shadow-md"
          style={{ left: Math.min(hover.x + 14, (host.current?.clientWidth ?? 600) - 270), top: Math.max(hover.y - 10, 4) }}
        >
          {renderHover(hover)}
        </div>
      )}
    </div>
  );
}
