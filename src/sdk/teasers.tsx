import { getSnapshot, registerRoute, registerTab } from './registry';
import { teaserPlan, skipRegistered } from './catalog';
import ProTeaser from '../components/pro/ProTeaser';
import { SearchAiSteps } from '../components/keywords/SearchAiSteps';

/**
 * Locked Pro teasers: the catalog PHP sends (Digispot_Addons::pro_catalog()) becomes tabs and
 * routes in the app. Nothing is added when teasers are off or the Pro add-on is registered, and
 * a path an add-on already registered is never doubled (a failing registration is logged, never fatal).
 */
export function installTeasers(): void {
  const data = window.digispotAiData;
  const catalog = data?.proCatalog ?? [];
  const snap = getSnapshot();
  const plan = skipRegistered(
    teaserPlan(catalog, data?.addons, !!data?.proTeasers),
    snap.routes.map((r) => r.path),
    snap.tabs.map((t) => t.path),
  );
  for (const t of plan.tabs) {
    try {
      registerTab({ ...t, badge: 'pro' });
    } catch (e) {
      console.error('digispotAi: could not add teaser tab', e);
    }
  }
  for (const r of plan.routes) {
    const entry = catalog.find((e) => e.id === r.id);
    if (!entry) continue;
    try {
      // The Rankings and AI Visibility teasers keep the Keywords › Rankings › AI Visibility step bar,
      // like the real pages; Competitors and Backlinks are tabs of the section, not steps.
      const step = r.path.startsWith('/search-ai/rankings') ? 'rankings' : r.path.startsWith('/search-ai/ai-visibility') ? 'ai' : null;
      registerRoute({
        path: r.path,
        section: r.section,
        component: () => (
          <div className="space-y-4">
            {step && <SearchAiSteps current={step} />}
            <ProTeaser entry={entry} />
          </div>
        ),
      });
    } catch (e) {
      console.error('digispotAi: could not add teaser route', e);
    }
  }
}
