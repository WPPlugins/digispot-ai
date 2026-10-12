/**
 * What the current user can open in the Digispot admin, from
 * window.digispotAiData.access (Digispot_Role_Manager::access_summary()).
 *
 *  - workspace: SEO Audit, AI Fixes, Content, Keywords, Performance.
 *  - settings:  site SEO settings (Technical SEO, Crawl Log, Site & Branding,
 *               Local SEO, llms.txt) — "Change Digispot settings".
 *  - admin:     keys, connections, modules, imports, team access, AI agents.
 *
 * The REST routes enforce the same levels; the app only hides what a user
 * could not use anyway. Without the data (older builds) everything shows.
 */
export type AccessLevel = 'workspace' | 'settings' | 'admin';

export function canAccess(level: AccessLevel | undefined): boolean {
  if (!level) return true;
  const access = typeof window !== 'undefined' ? window.digispotAiData?.access : undefined;
  if (!access) return true;
  return !!access[level];
}
