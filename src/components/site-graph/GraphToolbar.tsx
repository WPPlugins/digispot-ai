import { useEffect, useMemo, useRef, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { ChevronDown, Layers as LayersIcon, RotateCcw } from 'lucide-react';
import { SearchInput } from '../ui/search-input';
import { AppSelect } from '../ui/app-select';
import type { ColorBy, Density, Layers, Overlay, SizeBy } from './model';

export interface ToolbarSettings {
  density: Density;
  colorBy: ColorBy;
  sizeBy: SizeBy;
  layers: Layers;
  spread: number;
  labels: number;
}

interface Props {
  settings: ToolbarSettings;
  onChange: (next: Partial<ToolbarSettings>) => void;
  onReset: () => void;
  hasGsc: boolean;
  pagesView: boolean;
  layerCounts: Record<keyof Layers, number>;
  overlay: Overlay | null;
  onOverlay: (o: Overlay | null) => void;
  overlayCounts: Record<'orphans' | 'cannibal' | 'declared' | 'opportunities', number>;
  searchItems: { id: string; label: string }[];
  onPick: (id: string) => void;
}

// `!` beats wp-admin forms.css (select min-height 30px, 14px text, padding).
const control =
  '!h-7 !min-h-0 !rounded !border !border-gray-300 !bg-white !py-0 !pl-2 !text-xs !leading-[26px] text-gray-800 focus:!border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500';
const selectCls = 'h-7 w-auto min-w-[6.5rem] rounded px-2';
const buttonCls = `${control} !pr-2`;

/** Floating map button style, shared with the canvas corner controls. */
export const mapButton =
  'inline-flex h-7 items-center gap-1 rounded border border-gray-200 bg-white px-2 text-xs text-gray-700 shadow-xs hover:bg-gray-50 hover:text-gray-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500';
const labelCls = 'flex items-center gap-1 text-xs text-gray-500';

/** One tidy row of view controls (wraps to two at most) plus overlay chips. */
export function GraphToolbar(p: Props) {
  const s = p.settings;
  const [query, setQuery] = useState('');
  const [layersOpen, setLayersOpen] = useState(false);
  const layersRef = useRef<HTMLDivElement>(null);
  const popRef = useRef<HTMLFieldSetElement>(null);

  useEffect(() => {
    if (!layersOpen) return;
    const close = (e: MouseEvent) => {
      const t = e.target as Node;
      if (!layersRef.current?.contains(t) && !popRef.current?.contains(t)) setLayersOpen(false);
    };
    const esc = (e: KeyboardEvent) => e.key === 'Escape' && setLayersOpen(false);
    document.addEventListener('mousedown', close);
    document.addEventListener('keydown', esc);
    return () => {
      document.removeEventListener('mousedown', close);
      document.removeEventListener('keydown', esc);
    };
  }, [layersOpen]);

  const matches = useMemo(() => {
    const q = query.trim().toLowerCase();
    if (q.length < 2) return [];
    return p.searchItems.filter((i) => i.label.toLowerCase().includes(q)).slice(0, 8);
  }, [query, p.searchItems]);

  const layerRows: { key: keyof Layers; label: string; swatch: string; dashed?: boolean; disabled?: string }[] = [
    { key: 'links', label: __('Internal links', 'digispot-ai'), swatch: '#8c8f94' },
    { key: 'sitewide', label: __('Sitewide links (menus, CTAs)', 'digispot-ai'), swatch: '#c3c8d1' },
    { key: 'similar', label: __('Link opportunities', 'digispot-ai'), swatch: '#86b6ef' },
    { key: 'terms', label: __('Categories & tags', 'digispot-ai'), swatch: '#a7aaad' },
    {
      key: 'queries',
      label: __('Search queries', 'digispot-ai'),
      swatch: '#72aee6',
      disabled: p.hasGsc ? undefined : __('Connect Search Console to see the queries each page earns.', 'digispot-ai'),
    },
    { key: 'authors', label: __('Authors', 'digispot-ai'), swatch: '#50575e' },
  ];

  const chips: { id: Overlay; label: string; count: number }[] = [
    { id: 'orphans', label: __('Orphans', 'digispot-ai'), count: p.overlayCounts.orphans },
    { id: 'cannibal', label: __('Competing', 'digispot-ai'), count: p.overlayCounts.cannibal },
    { id: 'declared', label: __('Mismatch', 'digispot-ai'), count: p.overlayCounts.declared },
    { id: 'opportunities', label: __('Opportunities', 'digispot-ai'), count: p.overlayCounts.opportunities },
  ];

  return (
    // Relative root: the Layers popover opens below the whole toolbar, over
    // the canvas, and never covers the chips or the sliders.
    <div className="relative space-y-2 border-b border-gray-200 px-3 py-2">
      <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
        <div className="relative w-52">
          <SearchInput
            value={query}
            onChange={setQuery}
            placeholder={__('Find a page…', 'digispot-ai')}
            aria-label={__('Find a page', 'digispot-ai')}
            className="!h-7 !py-0 !text-xs"
            onKeyDown={(e) => {
              if (e.key === 'Enter' && matches[0]) {
                p.onPick(matches[0].id);
                setQuery('');
              }
            }}
          />
          {matches.length > 0 && (
            <ul className="absolute left-0 right-0 top-8 z-20 max-h-64 overflow-y-auto rounded-md border border-gray-200 bg-white py-1 shadow-md" role="listbox">
              {matches.map((m) => (
                <li key={m.id}>
                  <button
                    type="button"
                    className="block w-full truncate px-2 py-1 text-left text-xs text-gray-800 hover:bg-gray-50"
                    onClick={() => {
                      p.onPick(m.id);
                      setQuery('');
                    }}
                  >
                    {m.label}
                  </button>
                </li>
              ))}
            </ul>
          )}
        </div>

        <div className={labelCls}>
          {__('Show', 'digispot-ai')}
          <AppSelect
            size="sm"
            className={selectCls}
            aria-label={__('Show', 'digispot-ai')}
            value={s.density}
            onChange={(v) => p.onChange({ density: v as Density })}
            options={[
              { value: 'auto', label: __('Auto', 'digispot-ai') },
              { value: 'clusters', label: __('Clusters', 'digispot-ai') },
              { value: 'all', label: __('All pages', 'digispot-ai') },
            ]}
          />
        </div>
        <div className={labelCls}>
          {__('Colour', 'digispot-ai')}
          <AppSelect
            size="sm"
            className={selectCls}
            aria-label={__('Colour', 'digispot-ai')}
            value={s.colorBy}
            onChange={(v) => p.onChange({ colorBy: v as ColorBy })}
            options={[
              { value: 'grade', label: __('Audit grade', 'digispot-ai') },
              { value: 'cluster', label: __('Cluster', 'digispot-ai') },
            ]}
          />
        </div>
        <div className={labelCls} title={p.hasGsc ? undefined : __('Clicks need Search Console data.', 'digispot-ai')}>
          {__('Size', 'digispot-ai')}
          <AppSelect
            size="sm"
            className={selectCls}
            aria-label={__('Size', 'digispot-ai')}
            value={s.sizeBy}
            onChange={(v) => p.onChange({ sizeBy: v as SizeBy })}
            options={[
              { value: 'authority', label: __('Link authority', 'digispot-ai') },
              { value: 'clicks', label: __('Search clicks', 'digispot-ai'), disabled: !p.hasGsc },
            ]}
          />
        </div>

        <div className="relative" ref={layersRef}>
          <button
            type="button"
            className={`${buttonCls} inline-flex items-center gap-1 ${!p.pagesView ? 'opacity-60' : ''}`}
            aria-expanded={layersOpen}
            aria-haspopup="true"
            onClick={() => setLayersOpen((o) => !o)}
            title={p.pagesView ? undefined : __('Layers apply to the page view. Expand a cluster or show all pages.', 'digispot-ai')}
          >
            <LayersIcon size={13} />
            {__('Layers', 'digispot-ai')}
            <ChevronDown size={12} />
          </button>
        </div>

      </div>

      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="flex flex-wrap items-center gap-1.5" role="group" aria-label={__('Highlight on the map', 'digispot-ai')}>
          {chips.map((c) => {
            const on = p.overlay === c.id;
            return (
              <button
                key={c.id}
                type="button"
                aria-pressed={on}
                onClick={() => p.onOverlay(on ? null : c.id)}
                className={`inline-flex h-6 items-center gap-1 rounded-full border px-2.5 text-xs transition-colors ${
                  on ? 'border-brand-500 bg-brand-50 text-brand-700' : 'border-gray-300 bg-white text-gray-700 hover:border-gray-400'
                }`}
              >
                {c.label}
                <span className={`tabular-nums ${on ? 'text-brand-700' : 'text-gray-500'}`}>{c.count}</span>
              </button>
            );
          })}
        </div>
        <div className="flex flex-wrap items-center gap-x-3 gap-y-1.5">
        <label className={labelCls}>
          {__('Spread', 'digispot-ai')}
          <input
            type="range"
            min={0.5}
            max={2}
            step={0.25}
            value={s.spread}
            onChange={(e) => p.onChange({ spread: Number(e.target.value) })}
            className="w-12 accent-[#2271b1]"
            aria-valuetext={sprintf('%sx', s.spread)}
          />
        </label>
        <label className={labelCls}>
          {__('Labels', 'digispot-ai')}
          <input
            type="range"
            min={0}
            max={3}
            step={0.5}
            value={s.labels}
            onChange={(e) => p.onChange({ labels: Number(e.target.value) })}
            className="w-12 accent-[#2271b1]"
            aria-valuetext={sprintf('%sx', s.labels)}
          />
        </label>
        <button type="button" className="inline-flex items-center gap-1 text-xs text-gray-500 hover:text-gray-900" onClick={p.onReset}>
          <RotateCcw size={12} />
          {__('Reset', 'digispot-ai')}
        </button>
        </div>
      </div>
      {layersOpen && (
        <fieldset ref={popRef} className="absolute right-3 top-full z-40 mt-1 w-64 rounded-md border border-gray-200 bg-white p-2 shadow-md">
          <legend className="sr-only">{__('Layers', 'digispot-ai')}</legend>
          <label className="flex items-center gap-2 rounded px-1 py-1 text-xs text-gray-500">
            <input type="checkbox" checked disabled />
            <span className="h-2.5 w-2.5 rounded-full bg-[#2271b1]" aria-hidden />
            <span className="flex-1">{__('Pages', 'digispot-ai')}</span>
          </label>
          {layerRows.map((r) => (
            <label
              key={r.key}
              className={`flex items-center gap-2 rounded px-1 py-1 text-xs ${r.disabled ? 'cursor-not-allowed text-gray-400' : 'cursor-pointer text-gray-800 hover:bg-gray-50'}`}
              title={r.disabled}
            >
              <input
                type="checkbox"
                checked={s.layers[r.key] && !r.disabled}
                disabled={!!r.disabled}
                onChange={(e) => p.onChange({ layers: { ...s.layers, [r.key]: e.target.checked } })}
              />
              <span
                className="inline-block w-4 shrink-0"
                style={{ borderTop: `2px ${r.dashed ? 'dashed' : 'solid'} ${r.swatch}` }}
                aria-hidden
              />
              <span className="flex-1">{r.label}</span>
              <span className="tabular-nums text-gray-500">{p.layerCounts[r.key].toLocaleString()}</span>
            </label>
          ))}
          {!p.pagesView && (
            <p className="mt-1 border-t border-gray-100 px-1 pt-1.5 text-3xs leading-snug text-gray-500">
              {__('Layers apply to pages. Expand a cluster or show all pages.', 'digispot-ai')}
            </p>
          )}
        </fieldset>
      )}
    </div>
  );
}
