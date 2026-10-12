import { useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight, Check, Info, Link2, Split } from 'lucide-react';
import type { CannibalizationRow, CannibalizationPage } from '../../api/googleApi';
import { updateContent } from '../../api/pageContentApi';
import { formatCompact } from '../dashboard/format';
import { __, _x, sprintf } from '@wordpress/i18n';
import { valueLabel } from '../../lib/i18n';

/**
 * Queries where two or more of the site's own pages split the impressions.
 * Recommends the keeper and lets the user point the other page at it with a
 * canonical (two-click, no browser dialogs) through the existing update route.
 */
export default function CannibalizationPanel({
  rows,
  onChanged,
}: {
  rows: CannibalizationRow[];
  onChanged?: () => void;
}) {
  const [arming, setArming] = useState<string | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [done, setDone] = useState<Record<string, string>>({});
  const [error, setError] = useState<string | null>(null);

  const setCanonical = async (row: CannibalizationRow, loser: CannibalizationPage, keeper: CannibalizationPage) => {
    if (!loser.post_id) return;
    const key = `${row.query}:${loser.post_id}`;
    setBusy(key);
    setError(null);
    try {
      // `type` omitted on purpose: update-content resolves the real post type (pages, CPTs, Elementor).
      await updateContent({ id: loser.post_id, changes: { meta: { canonical: keeper.url } } }, 'generic');
      setDone((d) => ({ ...d, [key]: keeper.url }));
      setArming(null);
      onChanged?.();
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Could not save canonical.', 'digispot-ai'));
    } finally {
      setBusy(null);
    }
  };

  if (rows.length === 0) {
    return (
      <div className="py-8 text-center">
        <p className="text-sm font-medium text-gray-800">{__('No cannibalized queries found', 'digispot-ai')}</p>
        <p className="text-xs text-gray-500 mt-1 max-w-md mx-auto">
          {__('A query counts when two of your pages each take at least 20% of its impressions (30+ impressions in the window). None right now — good. This re-checks hourly from your Search Console data.', 'digispot-ai')}
        </p>
      </div>
    );
  }

  return (
    <div className="space-y-3">
      <p className="text-sm text-gray-600">
        {__('Google is choosing between your own pages for these queries. Pick one page to rank, and point the others at it so the signals stop splitting.', 'digispot-ai')}
      </p>
      {error && <p className="text-xs text-red-600">{error}</p>}
      {rows.map((row) => {
        const keeper = row.pages.find((p) => p.post_id === row.recommended_post_id) ?? row.pages[0];
        return (
          <div key={row.query} className="rounded-xl border border-gray-200 bg-white">
            <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 border-b border-gray-100">
              <div className="flex items-center gap-2 min-w-0">
                <Split size={15} className="text-amber-600 shrink-0" />
                <span className="font-semibold text-gray-900 truncate">{row.query}</span>
                <span
                  className={`rounded px-1.5 py-px text-3xs font-bold uppercase tracking-wide border ${
                    row.severity === 'high' ? 'bg-red-50 text-red-700 border-red-200' : 'bg-amber-50 text-amber-700 border-amber-200'
                  }`}
                >
                  {valueLabel(row.severity)}
                </span>
              </div>
              <span className="text-xs text-gray-500 tabular-nums">{sprintf(_x('%s impressions', '%s: impressions', 'digispot-ai'), formatCompact(row.impressions))}</span>
            </div>
            <ul className="divide-y divide-gray-100">
              {row.pages.map((p) => {
                const isKeeper = p.post_id !== null && p.post_id === row.recommended_post_id;
                const key = `${row.query}:${p.post_id}`;
                const applied = done[key];
                return (
                  <li key={`${row.query}-${p.url}`} className="px-4 py-2.5 flex flex-wrap items-center gap-3">
                    <div className="min-w-0 flex-1">
                      <div className="flex items-center gap-2">
                        {isKeeper && (
                          <span className="rounded bg-emerald-50 border border-emerald-200 px-1.5 py-px text-3xs font-bold text-emerald-700 uppercase">
                            {__('Keep', 'digispot-ai')}
                          </span>
                        )}
                        {p.post_id ? (
                          <Link to={`/seo-audit/${p.post_id}`} className="text-sm font-medium text-gray-900 hover:text-brand-700 truncate">
                            {p.title || p.url}
                          </Link>
                        ) : (
                          <span className="text-sm font-medium text-gray-700 truncate">{p.url}</span>
                        )}
                      </div>
                      <div className="mt-1 flex items-center gap-2">
                        <div className="h-1.5 w-32 rounded-full bg-gray-100 overflow-hidden" aria-hidden>
                          <div className={`h-full ${isKeeper ? 'bg-emerald-500' : 'bg-amber-400'}`} style={{ width: `${Math.round(p.share * 100)}%` }} />
                        </div>
                        <span className="text-2xs text-gray-500 tabular-nums">
                          {sprintf(_x('%1$s%% of impressions · #%2$s · %3$s clicks · %4$s%% CTR', '%1$s: share, %2$s: position, %3$s: clicks, %4$s: ctr', 'digispot-ai'), Math.round(p.share * 100), p.position.toFixed(1), p.clicks, p.ctr.toFixed(1))}
                        </span>
                      </div>
                    </div>
                    {!isKeeper && p.post_id && keeper && (
                      <div className="shrink-0">
                        {applied ? (
                          <span className="inline-flex items-center gap-1 text-xs font-medium text-emerald-700">
                            <Check size={13} /> {__('Canonical set', 'digispot-ai')}
                          </span>
                        ) : arming === key ? (
                          <span className="inline-flex items-center gap-2">
                            <button
                              type="button"
                              disabled={busy === key}
                              onClick={() => setCanonical(row, p, keeper)}
                              className="rounded-md bg-brand-500 px-2.5 py-1 text-xs font-semibold text-white hover:bg-brand-600 disabled:opacity-60"
                            >
                              {busy === key ? __('Saving…', 'digispot-ai') : sprintf(_x('Confirm → %s', '%s: title', 'digispot-ai'), keeper.title || __('keeper', 'digispot-ai'))}
                            </button>
                            <button type="button" onClick={() => setArming(null)} className="text-xs text-gray-500 hover:underline">
                              {__('Cancel', 'digispot-ai')}
                            </button>
                          </span>
                        ) : (
                          <button
                            type="button"
                            onClick={() => setArming(key)}
                            className="inline-flex items-center gap-1 rounded-md border border-gray-300 bg-white px-2.5 py-1 text-xs font-medium text-gray-700 hover:border-brand-300 hover:text-brand-700"
                          >
                            <Link2 size={12} /> {__('Set canonical to keeper', 'digispot-ai')}
                          </button>
                        )}
                      </div>
                    )}
                  </li>
                );
              })}
            </ul>
          </div>
        );
      })}
      <p className="text-xs text-gray-500 flex items-start gap-1.5">
        <Info size={13} className="mt-px shrink-0 text-gray-400" />
        {__('Keeper = better position, then CTR, then clicks. A canonical tells Google which page to rank; if both pages deserve to exist, differentiate their titles and intent instead. Rows disappear once the canonical is in place.', 'digispot-ai')}
        <Link to="/seo-audit" className="text-brand-600 hover:underline inline-flex items-center gap-0.5">
          {__('Edit pages', 'digispot-ai')} <ArrowRight size={10} />
        </Link>
      </p>
    </div>
  );
}
