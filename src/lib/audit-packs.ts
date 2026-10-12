/**
 * Client-side helpers for the pack axis (includes/audit/packs.php). `pack`
 * is a second axis on top of the legacy stored `category` (meta/content/
 * technical/readability) — category never changes meaning, so every
 * existing screen that reads it keeps working untouched.
 */
import { __ } from '@wordpress/i18n';
import type { PackScore } from '../api/auditPacksApi';

/** Mirrors Digispot_Audit_Packs::default_pack_for_category(). */
export const LEGACY_TO_PACK: Record<string, string> = {
  meta: 'seo',
  content: 'content',
  technical: 'technical',
  readability: 'readability',
};

/** Mirrors includes/audit/packs.php's manifest labels + display order. */
export const PACK_META: Record<string, { label: string; order: number }> = {
  seo: { label: __('On-page SEO', 'digispot-ai'), order: 1 },
  content: { label: __('Content', 'digispot-ai'), order: 2 },
  readability: { label: __('Readability', 'digispot-ai'), order: 3 },
  technical: { label: __('Technical', 'digispot-ai'), order: 4 },
  schema: { label: __('Schema', 'digispot-ai'), order: 5 },
  social: { label: __('Social sharing', 'digispot-ai'), order: 6 },
  performance: { label: __('Performance', 'digispot-ai'), order: 7 },
  aeo: { label: __('Answer engines', 'digispot-ai'), order: 8 },
  geo: { label: __('AI search (GEO)', 'digispot-ai'), order: 9 },
  local: { label: __('Local SEO', 'digispot-ai'), order: 10 },
};

export function packLabel(pack: string): string {
  return PACK_META[pack]?.label ?? pack;
}

/** Sort a set of pack ids by their manifest display order. */
export function sortPackIds(ids: string[]): string[] {
  return [...ids].sort((a, b) => (PACK_META[a]?.order ?? 99) - (PACK_META[b]?.order ?? 99));
}

/**
 * Pack for one issue row. Prefers the server-stamped `pack` field (present
 * on every row analyzed since this shipped); falls back to the legacy
 * category mapping for an older stored row that predates it.
 */
export function packOfIssue(issue: { pack?: string; category?: string } | null | undefined): string {
  if (!issue) return 'seo';
  if (issue.pack) return issue.pack;
  return LEGACY_TO_PACK[issue.category ?? 'meta'] ?? 'seo';
}

export interface DerivedPackScore extends PackScore {
  derived: true;
}

/**
 * 4 pack chips derived from the 4 legacy score columns, for a page whose
 * analysis predates the pack_scores table (or was never re-audited since).
 * Flagged `derived` so the UI can show a "from the last full check" hint.
 */
export function packScoresFromLegacy(analysis: {
  meta_score?: number | null;
  content_score?: number | null;
  technical_score?: number | null;
  readability_score?: number | null;
} | null | undefined): DerivedPackScore[] {
  if (!analysis) return [];
  // A NULL column ("not measured" — every checker in that pack is disabled)
  // is filtered out here, same as an absent one.
  const columns: Array<[string, number | null | undefined]> = [
    ['seo', analysis.meta_score],
    ['content', analysis.content_score],
    ['technical', analysis.technical_score],
    ['readability', analysis.readability_score],
  ];
  return columns
    .filter(([, score]) => typeof score === 'number')
    .map(([pack, score]) => ({ pack, score: score as number, checks: 0, issues: 0, derived: true as const }));
}

/** Pack scores to show on a page report: server-computed when present, else derived from legacy columns. */
export function effectivePackScores(analysis: {
  pack_scores?: PackScore[];
  meta_score?: number | null;
  content_score?: number | null;
  technical_score?: number | null;
  readability_score?: number | null;
} | null | undefined): Array<PackScore | DerivedPackScore> {
  if (analysis?.pack_scores && analysis.pack_scores.length > 0) {
    return [...analysis.pack_scores].sort(
      (a, b) => (PACK_META[a.pack]?.order ?? 99) - (PACK_META[b.pack]?.order ?? 99),
    );
  }
  return packScoresFromLegacy(analysis);
}
