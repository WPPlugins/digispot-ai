/**
 * Copy for the "two SEO plugins" prompt, shared by the admin app banner and
 * the block editor's SEO panel so the wording never drifts. Plain strings
 * only: this file is imported by both bundles.
 */
import { __, _x, sprintf } from '@wordpress/i18n';
export interface CoexistCopyInput {
  owner: string
  /** An import from the owner plugin has finished. */
  imported?: boolean
  /** Formatted date of that import. */
  importedOn?: string
  /** The owner plugin's data changed after that import. */
  changedSince?: boolean
  /** Digispot can import from this plugin. */
  importable?: boolean
}

export const COEXIST_HEADLINE = __("You're running two SEO plugins", 'digispot-ai')


export function coexistBody({ owner, imported, importedOn, changedSince, importable = true }: CoexistCopyInput): string {
  if (imported) {
    const main = importedOn
      ? sprintf(_x('Your %1$s data was imported on %2$s, but %1$s still controls your titles, descriptions, schema and sitemaps, so changes you make in Digispot won\'t appear on your site. Switch %1$s off to finish the move.', '%1$s: SEO plugin name, %2$s: date', 'digispot-ai'), owner, importedOn)
      : sprintf(_x('Your %1$s data was imported, but %1$s still controls your titles, descriptions, schema and sitemaps, so changes you make in Digispot won\'t appear on your site. Switch %1$s off to finish the move.', '%1$s: SEO plugin name', 'digispot-ai'), owner)
    return changedSince
      ? main + ' ' + sprintf(_x('%s\'s data changed since then; import again to bring the changes over first.', '%s: SEO plugin name', 'digispot-ai'), owner)
      : main
  }
  if (!importable) {
    return sprintf(_x('%s is currently in charge of your SEO tags, so changes you make in Digispot won\'t appear on your site until it is switched off.', '%s: SEO plugin name', 'digispot-ai'), owner)
  }
  return sprintf(_x('%1$s is currently in charge of your titles, descriptions, schema and sitemaps, so changes you make in Digispot won\'t appear on your site. Bring your %1$s settings into Digispot, then switch %1$s off.', '%1$s: SEO plugin name', 'digispot-ai'), owner)
}

/** One line for a single page (page detail, block editor). */
export function coexistCompact(owner: string): string {
  return sprintf(_x('%s controls this site\'s SEO tags, so values you set here aren\'t shown on your site yet.', '%s: SEO plugin name', 'digispot-ai'), owner)
}
