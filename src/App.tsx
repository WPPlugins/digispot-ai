import { useEffect, useState } from 'react';
import { Route, Routes, Navigate, useNavigate, useLocation, useParams } from 'react-router-dom';
import {
  handleOAuthCallback,
  getGoogleServiceLabel,
  noticeFromGoogleOAuthError,
  toUserOAuthMessage,
} from './api/googleApi';
import {
  googleTabFromOAuthService,
  performancePathWithTab,
} from './lib/googlePerformanceTabs';
import { useFixedHeaderOffset } from './hooks/useFixedHeaderOffset';
import {
  emitGoogleConnectionChanged,
  type GoogleConnectionService,
} from './lib/googleConnectionEvents';

// Components
import Header from './components/Header';
import ErrorBoundary from './components/ErrorBoundary';
import SectionShell, { SectionTab } from './components/SectionShell';
import { CloudFeatureShowcase } from './components/CloudFeatureShowcase';
import AppNotice, { type AppNoticeData } from './components/ui/app-notice';
import { NAV_SECTIONS } from './constants/navigation';
// Pages
import Dashboard from './pages/Dashboard';
import RedirectPageSlugToAudit from './pages/RedirectPageSlugToAudit';
import APISettings from './pages/APISettings';
import SitemapSettings from './pages/SitemapSettings';
import RedirectsManagement from './pages/RedirectsManagement';
import LocalSEOForm from './pages/LocalSEO';
import RobotsManager from './pages/robots-manager';
import LlmsTxtSettings from './pages/LlmsTxtSettings';
import SeoAudit from './pages/SeoAudit';
import ChangeHistory from './pages/ChangeHistory';
import SeoPageDetail from './pages/SeoPageDetail';
import GoogleServices from './pages/GoogleServices';
import DigispotCloud from './pages/DigispotCloud';
import Connections from './pages/Connections';
import SiteSettings from './pages/SiteSettings';
import Migration from './pages/Migration';
import Modules from './pages/Modules';
import AISettings from './pages/AISettings';
import AIFixes from './pages/AIFixes';
import CrawlLog from './pages/CrawlLog';
import PageGenerator from './pages/PageGenerator';
import IndexNowSettings from './pages/IndexNowSettings';
import CrawlCleanup from './pages/CrawlCleanup';
import AutoLinks from './pages/AutoLinks';
import BrokenLinks from './pages/BrokenLinks';
import WooCommerceSeo from './pages/WooCommerceSeo';
import TitlesMeta from './pages/TitlesMeta';
import SetupWizard from './pages/SetupWizard';
import KeywordResearch from './pages/KeywordResearch';
import ContentOverview from './pages/ContentOverview';
import ContentPages from './pages/ContentPages';
import CoreWebVitals from './pages/CoreWebVitals';
import SiteGraph from './pages/SiteGraph';
import AiAgent from './pages/AiAgent';
import AiVisibility from './pages/AiVisibility';
import TeamAccess from './pages/TeamAccess';
import RequireAccess from './components/RequireAccess';
import { canAccess } from './lib/access';
import { __, _x, sprintf } from '@wordpress/i18n';

// ---------------------------------------------------------------------------
// Section → sub-tab definitions. Header renders the primary sections
// (src/constants/navigation.ts); each
// SectionShell renders the strip below from these.
// ---------------------------------------------------------------------------
const PERFORMANCE_TABS: SectionTab[] = [
  // "Google" is the hub — GSC, Analytics, Business Profile, PageSpeed & Sync
  // are its own inner tabs, so the outer tab must not be named after just one.
  { label: 'Google', path: '/performance', end: true },
  // Real-visitor field data (free lookup), next to PageSpeed.
  { label: __('Core Web Vitals', 'digispot-ai'), path: '/performance/web-vitals' },
];
const AI_SEO_TABS: SectionTab[] = [
  { label: __('AI Fixes', 'digispot-ai'), path: '/ai-seo', end: true },
  ...(window.digispotAiData?.elementor ? [{ label: __('Page Generator', 'digispot-ai'), path: '/ai-seo/page-generator' }] : []),
  { label: 'llms.txt', path: '/ai-seo/llms', badge: 'ai', need: 'settings' },
  // One overview of AI crawler access, llms.txt, AI visits and agent access, linking to each screen.
  { label: __('AI visibility', 'digispot-ai'), path: '/ai-seo/visibility', need: 'settings' },
];
// Overview and Pages read the audit's stored content facts (free, local).
const CONTENT_TABS: SectionTab[] = [
  { label: __('Overview', 'digispot-ai'), path: '/content', end: true },
  { label: __('Pages', 'digispot-ai'), path: '/content/pages' },
  // Free keyword demand (Digispot Keyword Pulse) — the research step before writing.
  { label: __('Keywords', 'digispot-ai'), path: '/content/keywords' },
  { label: __('Local SEO', 'digispot-ai'), path: '/content/local-seo', need: 'settings' },
  // Pages, links, clusters and search data as one map (Beta).
  { label: __('Site Graph', 'digispot-ai'), path: '/content/site-graph', badge: 'beta' },
];
const TECHNICAL_TABS: SectionTab[] = [
  { label: __('Sitemap', 'digispot-ai'), path: '/technical', end: true },
  { label: __('Redirects', 'digispot-ai'), path: '/technical/redirects' },
  { label: __('Broken links', 'digispot-ai'), path: '/technical/broken-links' },
  { label: 'Robots.txt', path: '/technical/robots' },
  { label: 'IndexNow', path: '/technical/indexnow' },
  { label: __('Crawl cleanup', 'digispot-ai'), path: '/technical/crawl-cleanup' },
  { label: __('Titles & meta', 'digispot-ai'), path: '/technical/titles-meta' },
  // Auto-link rules — only when the auto_links module is on.
  ...(window.digispotAiData?.autoLinks ? [{ label: __('Auto links', 'digispot-ai'), path: '/technical/auto-links' }] : []),
  // Store settings — only on sites running WooCommerce.
  ...(window.digispotAiData?.woocommerce ? [{ label: __('WooCommerce', 'digispot-ai'), path: '/technical/woocommerce' }] : []),
];
// AI Agent (MCP): set up a connection, decide what agents may do, review what they did.
const AI_AGENT_TABS: SectionTab[] = [
  { label: __('Connect', 'digispot-ai'), path: '/ai-agent', end: true },
  { label: __('Permissions', 'digispot-ai'), path: '/ai-agent/permissions' },
  { label: __('Activity', 'digispot-ai'), path: '/ai-agent/activity' },
];
const SETTINGS_TABS: SectionTab[] = [
  { label: __('AI Provider', 'digispot-ai'), path: '/settings/ai-provider', end: true, need: 'admin' },
  // Digispot AI's own screen is reached from Connections.
  { label: __('Connections', 'digispot-ai'), path: '/settings/connections', also: ['/settings/cloud'], need: 'admin' },
  { label: __('Site & Branding', 'digispot-ai'), path: '/settings/site' },
  { label: __('Team access', 'digispot-ai'), path: '/settings/team', need: 'admin' },
  { label: __('PageSpeed', 'digispot-ai'), path: '/settings/pagespeed', need: 'admin' },
  { label: __('Modules', 'digispot-ai'), path: '/settings/modules', need: 'admin' },
  { label: __('Migration', 'digispot-ai'), path: '/settings/migration', need: 'admin' },
];
const SEO_AUDIT_TABS: SectionTab[] = [
  { label: __('On-page Audit', 'digispot-ai'), path: '/seo-audit', end: true },
  { label: __('Change history', 'digispot-ai'), path: '/seo-audit/changes' },
  { label: __('Full-site Crawl', 'digispot-ai'), path: '/seo-audit/full-site', badge: 'premium' },
];
// Old SPA route → new nested route. Keeps every bookmarked deep-link working.
const LEGACY_ROUTE_MAP: Record<string, string> = {
  // Site Graph preview route (1.0.1 development) → its Content tab.
  '/site-graph-spike': '/content/site-graph',
  '/google-services': '/performance',
  // Crawl Log is a top-level section (before Settings). Keep old homes working.
  '/technical/crawl-log': '/crawl-log',
  '/performance/crawl-log': '/crawl-log',
  // The page inventory merged into SEO Audit (1.0.1).
  '/pages': '/seo-audit',
  // Core Web Vitals moved next to PageSpeed (1.0.1).
  '/seo-audit/web-vitals': '/performance/web-vitals',
  '/redirects': '/technical/redirects',
  '/local-seo': '/content/local-seo',
  '/sitemap-settings': '/technical',
  '/robots-manager': '/technical/robots',
  '/indexnow': '/technical/indexnow',
  '/site-settings': '/settings/site',
  '/digispot-cloud': '/settings/connections',
  '/modules': '/settings/modules',
  '/migration': '/settings/migration',
  '/ai-settings': '/settings/ai-provider',
  '/llms-txt': '/ai-seo/llms',
  '/page-generator': '/ai-seo/page-generator',
  // AI Referrals lives under Crawl Log (same CrawlLog view); drop the AI SEO duplicate.
  '/ai-seo/referrals': '/crawl-log?view=referrals',
};

/** 1.0.0's /content page-list filters; a link carrying one still opens SEO Audit. */
const LEGACY_CONTENT_QUERY = ['grade', 'checker', 'severity', 'type', 'pack', 'search', 'label'];

/**
 * /content used to be the page list (1.0.0). It merged into SEO Audit, so old
 * links like /content?grade=poor or /content?checker=… keep their filters;
 * bare /content is the Content Overview.
 */
function ContentIndexRedirect() {
  const location = useLocation();
  const query = new URLSearchParams(location.search);
  if (LEGACY_CONTENT_QUERY.some((k) => query.has(k))) {
    return <Navigate to={`/seo-audit${location.search}`} replace />;
  }
  return <ContentOverview />;
}

/** Old SPA path → its new home, keeping the old link's query unless the new home has its own. */
function LegacyRedirect({ to }: { to: string }) {
  const location = useLocation();
  const target = location.search && !to.includes('?') ? `${to}${location.search}` : to;
  return <Navigate to={target} replace />;
}

/** Legacy bookmark: /seo-audit/issues/:checker → canonical fix workspace. */
function RedirectSeoIssueToFixWorkspace() {
  const { checkerId } = useParams<{ checkerId: string }>();
  const target = checkerId
    ? `/ai-seo?issue=${encodeURIComponent(checkerId)}`
    : '/ai-seo';
  return <Navigate to={target} replace />;
}

// WordPress admin page slug → new SPA route. A ?page= deep-link boots here.
const WP_PAGE_ROUTE_MAP: Record<string, string> = {
  'digispot-ai': '/',
  'digispot-ai-seo-audit': '/seo-audit',
  'digispot-ai-google-services': '/performance',
  'digispot-ai-crawl-log': '/crawl-log',
  'digispot-ai-agent': '/ai-agent',
  'digispot-ai-pages': '/content',
  'digispot-ai-redirects': '/technical/redirects',
  'digispot-ai-local-seo': '/content/local-seo',
  'digispot-ai-sitemap': '/technical',
  'digispot-ai-robots': '/technical/robots',
  'digispot-ai-indexnow': '/technical/indexnow',
  'digispot-ai-settings': '/settings/ai-provider',
  'digispot-ai-site-settings': '/settings/site',
  'digispot-ai-cloud': '/settings/connections',
  'digispot-ai-modules': '/settings/modules',
  'digispot-ai-migration': '/settings/migration',
  'digispot-ai-ai-settings': '/settings/ai-provider',
  'digispot-ai-llms': '/ai-seo/llms',
  'digispot-ai-page-generator': '/ai-seo/page-generator',
  'digispot-ai-setup': '/setup-wizard',
};

// New route → WordPress section slug (for sidebar highlight). Maps a nested
// leaf to its PARENT section so the submenu highlights the section, not a leaf.
const SECTION_SLUG_BY_PREFIX: Array<[string, string]> = NAV_SECTIONS.filter(
  (s) => s.match !== '/',
).map((s) => [s.match, s.wpSlug]);

function App() {
  const navigate = useNavigate();
  const location = useLocation();
  const [appNotice, setAppNotice] = useState<AppNoticeData | null>(null);
  const { mainRef, paddingTop: headerOffset } = useFixedHeaderOffset<HTMLElement>();

  // Auto-dismiss transient notices (e.g. OAuth success).
  useEffect(() => {
    if (!appNotice?.autoDismissMs) return;
    const timer = setTimeout(() => setAppNotice(null), appNotice.autoDismissMs);
    return () => clearTimeout(timer);
  }, [appNotice]);

  // On mount: complete a Google OAuth callback, then honor the WordPress
  // ?page= slug and redirect legacy SPA paths.
  useEffect(() => {
    const search = new URLSearchParams(window.location.search);

    const stripOAuthQueryParams = (...keys: string[]) => {
      const cleanUrl = new URL(window.location.href);
      keys.forEach((k) => cleanUrl.searchParams.delete(k));
      window.history.replaceState({}, '', cleanUrl.toString());
    };

    // Google OAuth denial / error (user cancelled or Google rejected the request).
    const oauthError = search.get('error');
    if (oauthError) {
      const { title, message } = noticeFromGoogleOAuthError(
        oauthError,
        search.get('error_description'),
      );
      stripOAuthQueryParams('error', 'error_description', 'state');
      setAppNotice({ variant: 'warning', title, message });
      navigate(performancePathWithTab('search-console'), { replace: true });
      return;
    }

    // 0. Google OAuth callback. The Cloud Run proxy redirects back to
    //    admin.php?page=digispot-ai with ?code=&state=. `service` is encoded
    //    in the state (base64("callback_url|nonce|service")). Exchange the
    //    code, then land on Performance so the user sees the connected service.
    const code = search.get('code');
    const state = search.get('state');
    if (code && state) {
      // OAuth codes are single-use — ignore duplicate processing (e.g. strict-mode remount).
      // Do not navigate away here: the in-flight exchange from the first mount
      // still owns the code. Sending the remount to Search Console races the
      // Performance page into a "not connected" check before tokens exist.
      const dedupeKey = `digispot_oauth_${code.slice(0, 16)}`;
      if (sessionStorage.getItem(dedupeKey)) {
        stripOAuthQueryParams('code', 'state');
        return;
      }
      sessionStorage.setItem(dedupeKey, '1');

      let service = '';
      try {
        service = atob(state).split('|')[2] || '';
      } catch {
        service = '';
      }
      stripOAuthQueryParams('code', 'state');

      const serviceLabel = getGoogleServiceLabel(service);

      if (!service) {
        setAppNotice({
          variant: 'error',
          title: __('Connection failed', 'digispot-ai'),
          message:
            __('The sign-in response was invalid or expired. Go to Performance and click Connect to try again.', 'digispot-ai'),
          action: {
            label: __('Open Performance', 'digispot-ai'),
            onClick: () => navigate(performancePathWithTab('search-console')),
          },
        });
        navigate(performancePathWithTab('search-console'), { replace: true });
        return;
      }

      const notifyConnected = () => {
        if (service === 'gsc' || service === 'analytics' || service === 'gbp') {
          emitGoogleConnectionChanged({
            service: service as GoogleConnectionService,
            action: 'connect',
          });
        }
      };

      let oauthSaved = false;
      handleOAuthCallback(service, code, state)
        .then(() => {
          oauthSaved = true;
          setAppNotice({
            variant: 'success',
            title: sprintf(_x('%s connected', '%s: service label', 'digispot-ai'), serviceLabel),
            message:
              __('Your account is linked. Data will sync shortly — open the tabs below to select a property if prompted.', 'digispot-ai'),
            autoDismissMs: 10000,
          });
        })
        .catch((err) => {
          console.error('Google OAuth exchange failed:', err);
          setAppNotice({
            variant: 'error',
            title: sprintf(_x('Could not connect %s', '%s: service label', 'digispot-ai'), serviceLabel),
            message: toUserOAuthMessage(err),
            action: {
              label: __('Try again on Performance', 'digispot-ai'),
              onClick: () => navigate(performancePathWithTab('search-console')),
            },
          });
        })
        .finally(() => {
          navigate(performancePathWithTab(googleTabFromOAuthService(service)), { replace: true });
          if (!oauthSaved) {
            return;
          }
          // Emit after navigate so Performance / header listeners exist.
          notifyConnected();
          window.setTimeout(notifyConnected, 0);
          window.setTimeout(notifyConnected, 300);
        });
      return;
    }

    // 1. Legacy SPA deep-link → new nested route.
    const legacyTarget = LEGACY_ROUTE_MAP[location.pathname];
    if (legacyTarget) {
      // Keep the old link's query (e.g. /pages?grade=poor) unless the new
      // home already carries its own.
      const keepQuery = location.search && !legacyTarget.includes('?');
      navigate(keepQuery ? `${legacyTarget}${location.search}` : legacyTarget, { replace: true });
      return;
    }

    // 2. WordPress admin page slug → route. Only honor the ?page= slug when the
    //    SPA is still at the root path. If the user deep-linked to a real hash
    //    route (e.g. #/performance), respect the hash and don't bounce to the
    //    slug's default — otherwise a hash deep-link gets overridden on load.
    if (location.pathname !== '/') {
      return;
    }
    const urlParams = new URLSearchParams(window.location.search);
    const wpPage = urlParams.get('page');
    if (wpPage && WP_PAGE_ROUTE_MAP[wpPage]) {
      const target = WP_PAGE_ROUTE_MAP[wpPage];
      if (target !== '/') {
        navigate(target, { replace: true });
      }
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Sync route → WordPress URL query param + sidebar highlight (parent section).
  useEffect(() => {
    const sectionSlug =
      location.pathname === '/'
        ? 'digispot-ai'
        : (SECTION_SLUG_BY_PREFIX.find(([prefix]) =>
            location.pathname.startsWith(prefix),
          )?.[1] ?? 'digispot-ai');

    // Keep the WP ?page= in sync so a refresh reboots on the right section.
    const url = new URL(window.location.href);
    if (url.searchParams.get('page') !== sectionSlug) {
      url.searchParams.set('page', sectionSlug);
      window.history.replaceState({}, '', url.toString());
    }

    // Highlight the active section in the WP submenu.
    const submenu = document.querySelector('#toplevel_page_digispot-ai ul.wp-submenu');
    if (submenu) {
      submenu.querySelectorAll('li.current, a.current').forEach((el) =>
        el.classList.remove('current'),
      );
      const activeLink = submenu.querySelector(`a[href="admin.php?page=${sectionSlug}"]`);
      if (activeLink) {
        activeLink.classList.add('current');
        activeLink.parentElement?.classList.add('current');
      }
    }
  }, [location.pathname]);

  return (
    <div className="flex flex-col md:flex-row min-h-[calc(100vh-32px)] bg-gray-50">
      <Header />

      <div className="flex flex-col flex-1 w-full">
        <main
          ref={mainRef}
          className="flex-1 pt-2 md:pt-[112px]"
          style={headerOffset !== null ? { paddingTop: headerOffset } : undefined}
        >
          <div className="pt-2 pb-8">
            <div className="w-full px-6">
              {appNotice && (
                <AppNotice
                  {...appNotice}
                  onDismiss={() => setAppNotice(null)}
                  className="mb-4"
                />
              )}
              <ErrorBoundary resetKey={location.pathname}>
                <Routes>
                  {/* Dashboard — single view */}
                  <Route path="/" element={<Dashboard />} />

                  {/* SEO Audit — on-page is live; Full-site Crawl (premium) stays a
                      Cloud showcase until it ships. Core Web Vitals lives in Performance. */}
                  <Route path="/seo-audit" element={<SectionShell tabs={SEO_AUDIT_TABS} />}>
                    <Route index element={<SeoAudit />} />
                    <Route path="changes" element={<ChangeHistory />} />
                    <Route
                      path="full-site"
                      element={<CloudFeatureShowcase feature="full-site-crawl" />}
                    />
                  </Route>
                  <Route path="/seo-audit/analysis/:id" element={<SeoPageDetail />} />
                  <Route path="/seo-audit/issues/:checkerId" element={<RedirectSeoIssueToFixWorkspace />} />
                  <Route path="/seo-audit/:id" element={<SeoPageDetail />} />

                  {/* Performance — Google traffic / Search Console / Analytics. */}
                  <Route path="/performance" element={<SectionShell tabs={PERFORMANCE_TABS} />}>
                    <Route index element={<GoogleServices />} />
                    <Route path="web-vitals" element={<CoreWebVitals />} />
                  </Route>

                  {/* AI SEO — the moat. AI Fixes is the fix experience; the AI
                      provider config lives in Settings → AI Provider.
                      AI Referrals live under Crawl Log (same component). */}
                  <Route path="/ai-seo" element={<SectionShell tabs={AI_SEO_TABS} />}>
                    <Route index element={<AIFixes />} />
                    <Route path="page-generator" element={<PageGenerator />} />
                    <Route
                      path="referrals"
                      element={<Navigate to="/crawl-log?view=referrals" replace />}
                    />
                    <Route path="llms" element={<RequireAccess level="settings"><LlmsTxtSettings /></RequireAccess>} />
                    <Route path="visibility" element={<RequireAccess level="settings"><AiVisibility /></RequireAccess>} />
                  </Route>

                  {/* Content */}
                  <Route path="/content" element={<SectionShell tabs={CONTENT_TABS} />}>
                    <Route index element={<ContentIndexRedirect />} />
                    <Route path="pages" element={<ContentPages />} />
                    <Route path="keywords" element={<KeywordResearch />} />
                    <Route path="local-seo" element={<RequireAccess level="settings"><LocalSEOForm /></RequireAccess>} />
                    <Route path="site-graph" element={<SiteGraph />} />
                  </Route>
                  {/* Legacy content detail by slug → canonical audit detail */}
                  <Route path="/pages/:slug" element={<RedirectPageSlugToAudit />} />

                  {/* Technical SEO — sitemap, redirects, robots, IndexNow.
                      Crawl Log is its own top-level section (before Settings). */}
                  <Route path="/technical" element={<RequireAccess level="settings"><SectionShell tabs={TECHNICAL_TABS} /></RequireAccess>}>
                    <Route index element={<SitemapSettings />} />
                    <Route path="redirects" element={<RedirectsManagement />} />
                    <Route path="broken-links" element={<BrokenLinks />} />
                    <Route path="robots" element={<RobotsManager />} />
                    <Route path="indexnow" element={<IndexNowSettings />} />
                    <Route path="crawl-cleanup" element={<CrawlCleanup />} />
                    <Route path="titles-meta" element={<TitlesMeta />} />
                    <Route path="auto-links" element={<AutoLinks />} />
                    <Route path="woocommerce" element={<WooCommerceSeo />} />
                  </Route>

                  {/* Crawl Log — top-level so bot diagnostics stay visible */}
                  <Route path="/crawl-log" element={<RequireAccess level="settings"><CrawlLog /></RequireAccess>} />

                  {/* AI Agent (MCP) — connect Claude, Cursor and other MCP clients */}
                  <Route path="/ai-agent" element={<RequireAccess level="admin"><SectionShell tabs={AI_AGENT_TABS} /></RequireAccess>}>
                    <Route index element={<AiAgent view="connect" />} />
                    <Route path="permissions" element={<AiAgent view="permissions" />} />
                    <Route path="activity" element={<AiAgent view="activity" />} />
                  </Route>

                  {/* Settings */}
                  <Route path="/settings" element={<RequireAccess level="settings"><SectionShell tabs={SETTINGS_TABS} /></RequireAccess>}>
                    <Route index element={<Navigate to={canAccess('admin') ? '/settings/ai-provider' : '/settings/site'} replace />} />
                    <Route path="site" element={<SiteSettings />} />
                    <Route path="team" element={<RequireAccess level="admin"><TeamAccess /></RequireAccess>} />
                    <Route path="ai-provider" element={<RequireAccess level="admin"><AISettings /></RequireAccess>} />
                    <Route path="connections" element={<RequireAccess level="admin"><Connections /></RequireAccess>} />
                    {/* Full Digispot AI management, reached from the
                        Connections hub (not a top-level tab). */}
                    <Route path="cloud" element={<RequireAccess level="admin"><DigispotCloud /></RequireAccess>} />
                    <Route path="pagespeed" element={<RequireAccess level="admin"><APISettings /></RequireAccess>} />
                    <Route path="modules" element={<RequireAccess level="admin"><Modules /></RequireAccess>} />
                    <Route path="migration" element={<RequireAccess level="admin"><Migration /></RequireAccess>} />
                  </Route>

                  {/* Standalone (no section chrome) */}
                  <Route path="/setup-wizard" element={<RequireAccess level="admin"><SetupWizard /></RequireAccess>} />

                  {/* Legacy SPA paths — redirect to new homes (belt-and-suspenders
                      alongside the on-mount effect, for in-app <Link>s). Detail
                      routes (/pages/:slug, /seo-audit/:id) keep their original
                      paths above, so they are intentionally NOT in this map. */}
                  {Object.entries(LEGACY_ROUTE_MAP).map(([from, to]) => (
                    <Route key={from} path={from} element={<LegacyRedirect to={to} />} />
                  ))}
                </Routes>
              </ErrorBoundary>
            </div>
          </div>
        </main>
      </div>
    </div>
  );
}

export default App;
