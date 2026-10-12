/**
 * Read-only builder guidance (1.0.1) — shared by the page report
 * (SeoPageDetail.tsx) and the bulk-fix flow (SiteWideIssuesList.tsx).
 *
 * `analysis.builder` is additive on GET /seo-audit/analysis/{id}
 * (class-digispot-ai.php::get_seo_analysis()) — a 1.0.0-era stored row or a
 * cached transient predates it, so every reader here tolerates it being
 * absent (never assumes a builder-aware page just because the field is
 * missing).
 */
import { _x, sprintf } from '@wordpress/i18n';
export interface PageBuilderInfo {
  id: string;
  label: string;
  can_write: boolean;
  readonly_reason: string;
}

/**
 * One line of guidance for a page report, or null when there's nothing to
 * say (no builder info yet, the post isn't builder-built, or it's writable).
 */
export function builderNote(builder: PageBuilderInfo | null | undefined): string | null {
  if (!builder || builder.id === 'core' || builder.can_write) {
    return null;
  }
  return builder.readonly_reason || sprintf(_x('This page is built with %s. Change headings and text there; Digispot still applies meta, canonical, robots and schema.', '%s: page builder name', 'digispot-ai'), builder.label);
}

/**
 * Whether an AI fix for `field` can be applied to a page with this builder.
 * Meta/schema/canonical/robots fixes always work (they never touch the
 * builder's own layout); heading and body-content fixes need a writable
 * builder (or no builder at all).
 */
export function fixAllowedForBuilder(builder: PageBuilderInfo | null | undefined, field: string): boolean {
  if (!builder || builder.id === 'core' || builder.can_write) {
    return true;
  }
  return field !== 'h1' && field !== 'content';
}
