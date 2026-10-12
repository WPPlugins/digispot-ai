import React from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { packLabel } from '../../lib/audit-packs';
import type { PackScore } from '../../api/auditPacksApi';
import type { DerivedPackScore } from '../../lib/audit-packs';

interface PackScoresProps {
  packs: Array<PackScore | DerivedPackScore>;
  selected: string;
  onSelect: (pack: string) => void;
}

/**
 * Same four bands as the grade the analyzer stores (>= 80 Excellent,
 * 60–79 Good, 40–59 Needs improvement, < 40 Poor), in WP-native colors.
 */
// WP-native band colors (class names, not user-facing text).
/* eslint-disable digispot-i18n/no-untranslated */
const BAND_EXCELLENT = { bar: 'bg-[#00a32a]', text: 'text-[#007a1f]' };
const BAND_GOOD = { bar: 'bg-[#dba617]', text: 'text-[#8a6100]' };
const BAND_NEEDS = { bar: 'bg-[#e26f13]', text: 'text-[#b4530a]' };
const BAND_POOR = { bar: 'bg-[#d63638]', text: 'text-[#b32d2e]' };
/* eslint-enable digispot-i18n/no-untranslated */

function band(score: number): { label: string; bar: string; text: string } {
  if (score >= 80) return { label: __('Excellent', 'digispot-ai'), ...BAND_EXCELLENT };
  if (score >= 60) return { label: __('Good', 'digispot-ai'), ...BAND_GOOD };
  if (score >= 40) return { label: __('Needs improvement', 'digispot-ai'), ...BAND_NEEDS };
  return { label: __('Poor', 'digispot-ai'), ...BAND_POOR };
}

/**
 * Pack score chips on a page report — replaces the fixed 4-category-pill
 * grid. Each chip is server-computed (includes/audit/class-seo-analyzer.php
 * calculate_pack_scores()) or, for a page not yet re-audited since packs
 * shipped, derived from the 4 legacy score columns (flagged so the UI can
 * say so).
 */
export const PackScores: React.FC<PackScoresProps> = ({ packs, selected, onSelect }) => {
  if (packs.length === 0) {
    return null;
  }

  const derived = packs.some((p) => 'derived' in p && (p as DerivedPackScore).derived);

  return (
    <div>
      <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
        {packs.map((p) => (
          <button
            key={p.pack}
            type="button"
            onClick={() => onSelect(p.pack)}
            className={`flex text-left px-3.5 py-3 rounded-xl border transition-all shadow-2xs ${
              selected === p.pack
                ? 'border-brand-500 bg-brand-50/50 ring-2 ring-blue-200/80 shadow-xs'
                : 'border-gray-200 bg-gray-50/60 hover:bg-gray-100/80'
            }`}
          >
            {(() => {
              const score = Math.max(0, Math.min(100, Math.round(Number(p.score ?? 0))));
              const issues = Number(p.issues || 0); // may arrive as a string
              const b = band(score);
              // Issues when there are any; otherwise the band, so a low score
              // never sits next to "All good".
              const status =
                issues > 0
                  ? sprintf(_n('%d issue', '%d issues', issues, 'digispot-ai'), issues)
                  : score >= 80
                    ? __('All good', 'digispot-ai')
                    : b.label;
              return (
                <span className="flex w-full min-w-0 flex-col gap-1.5">
                  <span className="flex items-baseline justify-between gap-2">
                    <span className="truncate text-xs font-semibold uppercase tracking-wide text-gray-600">
                      {packLabel(p.pack)}
                    </span>
                    <span className={`shrink-0 text-lg font-bold leading-none tabular-nums ${b.text}`}>
                      {score}
                      <span className="ml-0.5 text-2xs font-medium text-gray-400">/100</span>
                    </span>
                  </span>
                  <span
                    className="h-1.5 w-full overflow-hidden rounded-full bg-gray-200"
                    role="meter"
                    aria-valuemin={0}
                    aria-valuemax={100}
                    aria-valuenow={score}
                    aria-label={packLabel(p.pack)}
                  >
                    <span className={`block h-full rounded-full ${b.bar}`} style={{ width: `${Math.max(score, 2)}%` }} />
                  </span>
                  <span className={`text-xs ${issues > 0 ? 'font-medium text-gray-700' : b.text}`}>{status}</span>
                </span>
              );
            })()}
          </button>
        ))}
      </div>
      {derived && (
        <p className="text-2xs text-gray-400 mt-1.5">
          {__('From the last full check; re-check this page to see every pack.', 'digispot-ai')}
        </p>
      )}
    </div>
  );
};

export default PackScores;
