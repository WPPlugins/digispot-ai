/**
 * Pro catalog → teaser plan. Pure (no React) so it is unit-tested in
 * tests/js/addon-registry.test.mjs. The PHP list (Digispot_Addons::pro_catalog()) owns
 * identity and placement; the plan only decides which tabs and routes the app adds.
 */
import type { SectionId } from './registry';

export interface ProCatalogEntry {
  id: string;
  name: string;
  description: string;
  category?: string;
  icon?: string;
  /** Absolute SPA path; a query string means "link only", never a route. */
  path?: string;
  section?: SectionId;
  /** Present = the entry also gets a teaser tab with this label. */
  label?: string;
  order?: number;
}

export interface TeaserPlan {
  tabs: Array<{ section: SectionId; label: string; path: string; order: number }>;
  routes: Array<{ id: string; section: SectionId; path: string }>;
}

export function teaserPlan(catalog: readonly ProCatalogEntry[] | undefined, addons: Record<string, string> | undefined, teasersEnabled: boolean): TeaserPlan {
  const plan: TeaserPlan = { tabs: [], routes: [] };
  if (!teasersEnabled || !catalog || (addons && 'digispot-ai-pro' in addons)) return plan;
  for (const e of catalog) {
    if (!e.section || !e.path || e.path.includes('?')) continue;
    if (e.label) plan.tabs.push({ section: e.section, label: e.label, path: e.path, order: e.order ?? 0 });
    plan.routes.push({ id: e.id, section: e.section, path: e.path });
  }
  return plan;
}

/** Drops teaser tabs and routes whose path an add-on already registered. */
export function skipRegistered(plan: TeaserPlan, routePaths: readonly string[], tabPaths: readonly string[]): TeaserPlan {
  return {
    tabs: plan.tabs.filter((t) => !tabPaths.includes(t.path)),
    routes: plan.routes.filter((r) => !routePaths.includes(r.path)),
  };
}
