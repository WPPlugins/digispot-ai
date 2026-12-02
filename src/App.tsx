import { lazy, Suspense, useEffect, useState } from 'react';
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
import MenuMovedNotice from './components/MenuMovedNotice';
import { RouteSkeleton } from './components/ui/skeleton';
import { NAV_SECTIONS } from './constants/navigation';
import RedirectPageSlugToAudit from './pages/RedirectPageSlugToAudit';
import RequireAccess from './components/RequireAccess';
import { canAccess } from './lib/access';
import AddonPage from './sdk/AddonPage';
import { useAddonRegistry } from './sdk/hooks';
import { getSnapshot, routesFor, tabsFor, relativePath, type SectionId } from './sdk/registry';
import { __, _x, sprintf } from '@wordpress/i18n';
// Pages: one lazy chunk per screen, so the admin app downloads only the
// screen it opens. Fallbacks: RouteSkeleton here and in SectionShell.
const Dashboard = lazy(() => import('./pages/Dashboard'));
const APISettings = lazy(() => import('./pages/APISettings'));
const SitemapSettings = lazy(() => import('./pages/SitemapSettings'));
const RedirectsManagement = lazy(() => import('./pages/RedirectsManagement'));
const LocalSEOForm = lazy(() => import('./pages/LocalSEO'));
const RobotsManager = lazy(() => import('./pages/robots-manager'));
const LlmsTxtSettings = lazy(() => import('./pages/LlmsTxtSettings'));
const SeoAudit = lazy(() => import('./pages/SeoAudit'));
const ChangeHistory = lazy(() => import('./pages/ChangeHistory'));
const SeoPageDetail = lazy(() => import('./pages/SeoPageDetail'));
const GoogleServices = lazy(() => import('./pages/GoogleServices'));
const DigispotCloud = lazy(() => import('./pages/DigispotCloud'));
const Connections = lazy(() => import('./pages/Connections'));
const SiteSettings = lazy(() => import('./pages/SiteSettings'));
const Migration = lazy(() => import('./pages/Migration'));
const Modules = lazy(() => import('./pages/Modules'));
const AISettings = lazy(() => import('./pages/AISettings'));
const AIFixes = lazy(() => import('./pages/AIFixes'));
const CrawlLog = lazy(() => import('./pages/CrawlLog'));
const PageGenerator = lazy(() => import('./pages/PageGenerator'));
const IndexNowSettings = lazy(() => import('./pages/IndexNowSettings'));
const CrawlCleanup = lazy(() => import('./pages/CrawlCleanup'));
const AutoLinks = lazy(() => import('./pages/AutoLinks'));
const BrokenLinks = lazy(() => import('./pages/BrokenLinks'));
const WooCommerceSeo = lazy(() => import('./pages/WooCommerceSeo'));
const TitlesMeta = lazy(() => import('./pages/TitlesMeta'));
const SetupWizard = lazy(() => import('./pages/SetupWizard'));
const KeywordResearch = lazy(() => import('./pages/KeywordResearch'));
const ContentOverview = lazy(() => import('./pages/ContentOverview'));
const ContentPages = lazy(() => import('./pages/ContentPages'));
const CoreWebVitals = lazy(() => import('./pages/CoreWebVitals'));
const SiteGraph = lazy(() => import('./pages/SiteGraph'));
const LinksLayout = lazy(() => import('./pages/LinksLayout'));
const AiAgent = lazy(() => import('./pages/AiAgent'));
const AiVisibility = lazy(() => import('./pages/AiVisibility'));
const TeamAccess = lazy(() => import('./pages/TeamAccess'));
const ProSettings = lazy(() => import('./pages/ProSettings'));

// ---------------------------------------------------------------------------
// Section → sub-tab definitions. Header renders the primary sections
// (src/constants/navigation.ts); each
// SectionShell renders the strip below from these.
// ---------------------------------------------------------------------------
const PERFORMANCE_TABS: SectionTab[] = [
  // "Google Insights" is the hub — Search Console, Analytics, PageSpeed & Sync are its own
  // inner tabs, so the outer tab must not be named after just one.
  { label: __('Google Insights', 'digispot-ai'), path: '/performance', end: true },
  // Real-visitor field data (free lookup), next to PageSpeed.
  { label: __('Core Web Vitals', 'digispot-ai'), path: '/performance/web-vitals' },
];
// Search Appearance: the set-once settings for how the site shows in results.
const APPEARANCE_TABS: SectionTab[] = [
  { label: __('Titles & meta', 'digispot-ai'), path: '/appearance', end: true },
  // Organization identity, social profiles and schema templates (one form, one save).
  { label: __('Site & schema', 'digispot-ai'), path: '/appearance/schema' },
  { label: __('Local SEO', 'digispot-ai'), path: '/appearance/local-seo' },
  { label: 'llms.txt', path: '/appearance/llms', badge: 'ai' },
  // Store settings — only on sites running WooCommerce.
  ...(window.digispotAiData?.woocommerce ? [{ label: __('WooCommerce', 'digispot-ai'), path: '/appearance/woocommerce' }] : []),
];
const TECHNICAL_TABS: SectionTab[] = [
  { label: __('Sitemap', 'digispot-ai'), path: '/technical', end: true },
  { label: __('Redirects & 404s', 'digispot-ai'), path: '/technical/redirects' },
  { label: 'Robots.txt', path: '/technical/robots' },
  { label: 'IndexNow', path: '/technical/indexnow' },
  { label: __('Crawl cleanup', 'digispot-ai'), path: '/technical/crawl-cleanup' },
];
// AI Agent (MCP): set up a connection, decide what agents may do, review what they did.
const AI_AGENT_TABS: SectionTab[] = [
  { label: __('Connect', 'digispot-ai'), path: '/ai-agent', end: true },
  { label: __('Permissions', 'digispot-ai'), path: '/ai-agent/permissions' },
  { label: __('Activity', 'digispot-ai'), path: '/ai-agent/activity' },
];
const SETTINGS_TABS: SectionTab[] = [
  { label: __('AI Provider', 'digispot-ai'), path: '/settings/ai-provider', end: true },
  // Digispot AI's own screen and the PageSpeed key are reached from Connections.
  { label: __('Connections', 'digispot-ai'), path: '/settings/connections', also: ['/settings/cloud', '/settings/pagespeed'] },
  { label: __('Team access', 'digispot-ai'), path: '/settings/team' },
  { label: __('Modules', 'digispot-ai'), path: '/settings/modules' },
  { label: __('Migration', 'digispot-ai'), path: '/settings/migration' },
];
// SEO Audit: everything the audit found and where it is fixed. Issues is the fix workspace
// (bulk AI fixes, Quick Edit); Links needs site settings (rules and link checks are site-wide).
const SEO_AUDIT_TABS: SectionTab[] = [
  { label: __('Pages', 'digispot-ai'), path: '/seo-audit', end: true },
  { label: __('Issues', 'digispot-ai'), path: '/seo-audit/issues' },
  { label: __('Content', 'digispot-ai'), path: '/seo-audit/content', also: ['/seo-audit/content/pages'] },
  // Pages, links, clusters and search data as one map (Beta).
  { label: __('Site Structure', 'digispot-ai'), path: '/seo-audit/structure', badge: 'beta' },
  { label: __('Links', 'digispot-ai'), path: '/seo-audit/links', also: ['/seo-audit/links/auto'], need: 'settings' },
  { label: __('Change history', 'digispot-ai'), path: '/seo-audit/changes' },
  { label: __('Full-site Crawl', 'digispot-ai'), path: '/seo-audit/full-site', badge: 'cloud' },
];
// Search & AI: Keywords › Rankings › AI Visibility, the Spider desktop app's order. Rankings
// comes from an add-on (or its locked teaser); AI Visibility is free's AI-readiness overview,
// with the add-on's AI answers page above it when one is registered at the same path.
const SEARCH_AI_KEYWORDS: SectionTab = { label: __('Keywords', 'digispot-ai'), path: '/search-ai/keywords' };
const SEARCH_AI_RANKINGS = '/search-ai/rankings';
const SEARCH_AI_VISIBILITY = '/search-ai/ai-visibility';
const SEARCH_AI_VISIBILITY_TAB: SectionTab = { label: __('AI Visibility', 'digispot-ai'), path: SEARCH_AI_VISIBILITY, need: 'settings' };
// Keyword → page: writes a new Elementor page, so it closes the journey (Elementor sites only).
const SEARCH_AI_GENERATOR: SectionTab[] = window.digispotAiData?.elementor
  ? [{ label: __('Page Generator', 'digispot-ai'), path: '/search-ai/page-generator' }]
  : [];

/** Built-in and add-on tabs in step order; an add-on tab on a built-in path takes its place. */
function searchAiTabs(extra: readonly SectionTab[]): SectionTab[] {
  const rankings = extra.find((t) => t.path === SEARCH_AI_RANKINGS);
  const visibility = extra.find((t) => t.path === SEARCH_AI_VISIBILITY);
  return [
    SEARCH_AI_KEYWORDS,
    ...(rankings ? [rankings] : []),
    visibility ?? SEARCH_AI_VISIBILITY_TAB,
    ...extra.filter((t) => t !== rankings && t !== visibility && t.path !== SEARCH_AI_KEYWORDS.path),
    ...SEARCH_AI_GENERATOR,
  ];
}

/**
 * Search & AI → AI Visibility. An add-on page registered on this path (Pro's AI answers, or
 * its locked teaser) leads; free's overview of how AI assistants reach the site follows for
 * people who can see site settings. Without an add-on page the overview is the whole screen.
 */
function AiVisibilityHost() {
  const reg = useAddonRegistry();
  const addon = reg.routes.find((r) => r.path === SEARCH_AI_VISIBILITY);
  if (!addon) {
    return <RequireAccess level="settings"><AiVisibility /></RequireAccess>;
  }
  return (
    <div className="space-y-6">
      <AddonPage route={addon} />
      {canAccess('settings') && <AiVisibility embedded />}
    </div>
  );
}

/** Old Rankings detail link (/performance/rankings/:id) → its Search & AI home. */
function RankingsDetailRedirect() {
  const { id = '' } = useParams<{ id: string }>();
  const location = useLocation();
  return <Navigate to={`${SEARCH_AI_RANKINGS}/${encodeURIComponent(id)}${location.search}`} replace />;
}

// Old SPA route → new nested route. Keeps every bookmarked deep-link working.
const LEGACY_ROUTE_MAP: Record<string, string> = {
  // Site Graph preview route (1.0.1 development) → SEO Audit › Site Structure.
  '/site-graph-spike': '/seo-audit/structure',
  '/google-services': '/performance',
  // Crawl Log is a top-level section (before Settings). Keep old homes working.
  '/technical/crawl-log': '/crawl-log',
  '/performance/crawl-log': '/crawl-log',
  // The page inventory merged into SEO Audit (1.0.1).
  '/pages': '/seo-audit',
  // Core Web Vitals moved next to PageSpeed (1.0.1).
  '/seo-audit/web-vitals': '/performance/web-vitals',
  '/redirects': '/technical/redirects',
  '/local-seo': '/appearance/local-seo',
  '/sitemap-settings': '/technical',
  '/robots-manager': '/technical/robots',
  '/indexnow': '/technical/indexnow',
  '/site-settings': '/appearance/schema',
  '/digispot-cloud': '/settings/connections',
  '/modules': '/settings/modules',
  '/migration': '/settings/migration',
  '/ai-settings': '/settings/ai-provider',
  '/llms-txt': '/appearance/llms',
  '/page-generator': '/search-ai/page-generator',
  // AI Referrals lives under Crawl Log (same CrawlLog view); drop the AI SEO duplicate.
  '/ai-seo/referrals': '/crawl-log?view=referrals',
  // Search & AI (1.0.3): Keywords left Content, Rankings left Performance, AI visibility left AI SEO.
  // The old ?view= keeps working: Keywords maps it to its ?tab=.
  '/content/keywords': '/search-ai/keywords',
  '/performance/rankings': SEARCH_AI_RANKINGS,
  '/ai-seo/visibility': SEARCH_AI_VISIBILITY,
  '/ai-seo/visibility/answers': SEARCH_AI_VISIBILITY,
  // Competitors is a Search & AI tab (Pro), not Content.
  '/content/competitors': '/search-ai/competitors',
  // 1.0.3 menu: Content and AI SEO merged into SEO Audit; set-once settings into Search
  // Appearance; links into SEO Audit › Links. An old ?issue= keeps opening that issue.
  '/ai-seo': '/seo-audit/issues',
  '/ai-seo/llms': '/appearance/llms',
  '/ai-seo/page-generator': '/search-ai/page-generator',
  '/content/pages': '/seo-audit/content/pages',
  '/content/local-seo': '/appearance/local-seo',
  '/content/site-graph': '/seo-audit/structure',
  '/technical/titles-meta': '/appearance',
  '/technical/woocommerce': '/appearance/woocommerce',
  '/technical/broken-links': '/seo-audit/links',
  '/technical/auto-links': '/seo-audit/links/auto',
  '/settings/site': '/appearance/schema',
};

/** 1.0.0's /content page-list filters; a link carrying one still opens SEO Audit. */
const LEGACY_CONTENT_QUERY = ['grade', 'checker', 'severity', 'type', 'pack', 'search', 'label'];

/**
 * /content was the page list (1.0.0), then the Content section (1.0.1–1.0.2). Old links
 * with page-list filters (/content?grade=poor, /content?checker=…) open SEO Audit › Pages;
 * bare /content opens SEO Audit › Content.
 */
function ContentIndexRedirect() {
  const location = useLocation();
  const query = new URLSearchParams(location.search);
  if (LEGACY_CONTENT_QUERY.some((k) => query.has(k))) {
    return <Navigate to={`/seo-audit${location.search}`} replace />;
  }
  return <Navigate to={`/seo-audit/content${location.search}`} replace />;
}

/** Old SPA path → its new home, keeping the old link's query unless the new home has its own. */
function LegacyRedirect({ to }: { to: string }) {
  const location = useLocation();
  const target = location.search && !to.includes('?') ? `${to}${location.search}` : to;
  return <Navigate to={target} replace />;
}

/** Legacy bookmark: /seo-audit/issues/:checker → the Issues tab with that issue open. */
function RedirectSeoIssueToFixWorkspace() {
  const { checkerId } = useParams<{ checkerId: string }>();
  const target = checkerId
    ? `/seo-audit/issues?issue=${encodeURIComponent(checkerId)}`
    : '/seo-audit/issues';
  return <Navigate to={target} replace />;
}

// WordPress admin page slug → new SPA route. A ?page= deep-link boots here.
const WP_PAGE_ROUTE_MAP: Record<string, string> = {
  'digispot-ai': '/',
  'digispot-ai-seo-audit': '/seo-audit',
  'digispot-ai-search-ai': '/search-ai/keywords',
  'digispot-ai-google-services': '/performance',
  'digispot-ai-appearance': '/appearance',
  'digispot-ai-crawl-log': '/crawl-log',
  'digispot-ai-agent': '/ai-agent',
  'digispot-ai-pages': '/seo-audit/content',
  'digispot-ai-redirects': '/technical/redirects',
  'digispot-ai-local-seo': '/appearance/local-seo',
  'digispot-ai-sitemap': '/technical',
  'digispot-ai-robots': '/technical/robots',
  'digispot-ai-indexnow': '/technical/indexnow',
  'digispot-ai-settings': '/settings/ai-provider',
  'digispot-ai-site-settings': '/appearance/schema',
  'digispot-ai-cloud': '/settings/connections',
  'digispot-ai-modules': '/settings/modules',
  'digispot-ai-migration': '/settings/migration',
  'digispot-ai-ai-settings': '/settings/ai-provider',
  'digispot-ai-llms': '/appearance/llms',
  'digispot-ai-page-generator': '/search-ai/page-generator',
  'digispot-ai-setup': '/setup-wizard',
};

// New route → WordPress section slug (for sidebar highlight). Maps a nested
// leaf to its PARENT section so the submenu highlights the section, not a leaf.
const SECTION_SLUG_BY_PREFIX: Array<[string, string]> = NAV_SECTIONS.filter(
  (s) => s.match !== '/',
).map((s) => [s.match, s.wpSlug]);

function App() {
  const reg = useAddonRegistry();
  // Built-in tabs, then the ones add-ons (and the locked Pro teasers) registered for the section.
  const tabs = (id: SectionId, base: SectionTab[], extra: SectionTab[] = []) => [...base, ...extra, ...tabsFor(id, reg)];
  const addonRoutes = (id: SectionId) =>
    routesFor(id, reg).map((r) => <Route key={r.path} path={relativePath(r)} element={<AddonPage route={r} />} />);
  // Always there for admins: it is where Pro is activated and where the locked Pro tabs are switched on or off.
  const proTab: SectionTab[] = [{ label: __('Pro', 'digispot-ai'), path: '/settings/pro', badge: 'pro' }];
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
            __('The sign-in response was invalid or expired. Go to Analytics and click Connect to try again.', 'digispot-ai'),
          action: {
            label: __('Open Analytics', 'digispot-ai'),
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
              label: __('Try again in Analytics', 'digispot-ai'),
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

    // 1. Legacy SPA deep-link → new nested route. An add-on that still serves the old
    //    path itself (an older Pro) keeps it.
    const legacyTarget = LEGACY_ROUTE_MAP[location.pathname];
    if (legacyTarget && !getSnapshot().routes.some((r) => r.path === location.pathname)) {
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
            <div className="w-full px-3 sm:px-4 lg:px-6">
              <MenuMovedNotice />
              {appNotice && (
                <AppNotice
                  {...appNotice}
                  onDismiss={() => setAppNotice(null)}
                  className="mb-4"
                />
              )}
              <ErrorBoundary resetKey={location.pathname}>
                <Suspense fallback={<RouteSkeleton />}>
                <Routes>
                  {/* Dashboard — single view */}
                  <Route path="/" element={<Dashboard />} />

                  {/* SEO Audit — pages, issues (the fix workspace), content, structure, links.
                      Full-site Crawl stays a Cloud card until it ships. */}
                  <Route path="/seo-audit" element={<SectionShell tabs={tabs('seo-audit', SEO_AUDIT_TABS)} />}>
                    <Route index element={<SeoAudit />} />
                    <Route path="issues" element={<AIFixes />} />
                    <Route path="content" element={<ContentOverview />} />
                    <Route path="content/pages" element={<ContentPages />} />
                    <Route path="structure" element={<SiteGraph />} />
                    <Route path="links" element={<RequireAccess level="settings"><LinksLayout /></RequireAccess>}>
                      <Route index element={<BrokenLinks />} />
                      <Route path="auto" element={<AutoLinks />} />
                    </Route>
                    <Route path="changes" element={<ChangeHistory />} />
                    <Route
                      path="full-site"
                      element={<CloudFeatureShowcase feature="full-site-crawl" />}
                    />
                  {addonRoutes('seo-audit')}
                  </Route>
                  <Route path="/seo-audit/analysis/:id" element={<SeoPageDetail />} />
                  <Route path="/seo-audit/issues/:checkerId" element={<RedirectSeoIssueToFixWorkspace />} />
                  <Route path="/seo-audit/:id" element={<SeoPageDetail />} />

                  {/* Search & AI — Keywords (free) › Rankings (add-on) › AI Visibility › Page Generator. */}
                  <Route path="/search-ai" element={<SectionShell tabs={searchAiTabs(tabsFor('search-ai', reg))} />}>
                    <Route index element={<LegacyRedirect to="/search-ai/keywords" />} />
                    <Route path="keywords" element={<KeywordResearch />} />
                    <Route path="ai-visibility" element={<AiVisibilityHost />} />
                    <Route path="page-generator" element={<PageGenerator />} />
                    {routesFor('search-ai', reg)
                      .filter((r) => r.path !== SEARCH_AI_VISIBILITY)
                      .map((r) => <Route key={r.path} path={relativePath(r)} element={<AddonPage route={r} />} />)}
                  </Route>

                  {/* Analytics — free Google data: Search Console, Analytics, Core Web Vitals. */}
                  <Route path="/performance" element={<SectionShell tabs={tabs('performance', PERFORMANCE_TABS)} />}>
                    <Route index element={<GoogleServices />} />
                    <Route path="web-vitals" element={<CoreWebVitals />} />
                  {addonRoutes('performance')}
                  </Route>
                  {/* After Analytics, so an older add-on that still serves this path keeps it. */}
                  <Route path="/performance/rankings/:id" element={<RankingsDetailRedirect />} />

                  {/* Search Appearance — titles, site identity & schema, local business, llms.txt. */}
                  <Route path="/appearance" element={<RequireAccess level="settings"><SectionShell tabs={tabs('appearance', APPEARANCE_TABS)} /></RequireAccess>}>
                    <Route index element={<TitlesMeta />} />
                    <Route path="schema" element={<SiteSettings />} />
                    <Route path="local-seo" element={<LocalSEOForm />} />
                    <Route path="llms" element={<LlmsTxtSettings />} />
                    <Route path="woocommerce" element={<WooCommerceSeo />} />
                  {addonRoutes('appearance')}
                  </Route>

                  {/* 1.0.2 sections: bare /content keeps its old page-list filters; add-on
                      pages an older add-on still registers there render without chrome. */}
                  <Route path="/content" element={<ContentIndexRedirect />} />
                  {[...routesFor('content', reg), ...routesFor('ai-seo', reg)].map((r) => (
                    <Route key={r.path} path={r.path} element={<AddonPage route={r} />} />
                  ))}
                  {/* Legacy content detail by slug → canonical audit detail */}
                  <Route path="/pages/:slug" element={<RedirectPageSlugToAudit />} />

                  {/* Technical SEO — sitemap, redirects & 404s, robots, IndexNow, crawl cleanup.
                      Crawl Log is its own top-level section (before Settings). */}
                  <Route path="/technical" element={<RequireAccess level="settings"><SectionShell tabs={tabs('technical', TECHNICAL_TABS)} /></RequireAccess>}>
                    <Route index element={<SitemapSettings />} />
                    <Route path="redirects" element={<RedirectsManagement />} />
                    <Route path="robots" element={<RobotsManager />} />
                    <Route path="indexnow" element={<IndexNowSettings />} />
                    <Route path="crawl-cleanup" element={<CrawlCleanup />} />
                  {addonRoutes('technical')}
                  </Route>

                  {/* Crawl Log — top-level so bot diagnostics stay visible */}
                  <Route path="/crawl-log" element={<RequireAccess level="settings"><CrawlLog /></RequireAccess>} />

                  {/* AI Agent (MCP) — connect Claude, Cursor and other MCP clients */}
                  <Route path="/ai-agent" element={<RequireAccess level="admin"><SectionShell tabs={tabs('ai-agent', AI_AGENT_TABS)} /></RequireAccess>}>
                    <Route index element={<AiAgent view="connect" />} />
                    <Route path="permissions" element={<AiAgent view="permissions" />} />
                    <Route path="activity" element={<AiAgent view="activity" />} />
                  {addonRoutes('ai-agent')}
                  </Route>

                  {/* Settings — admin only (Site & Branding moved to Search Appearance). */}
                  <Route path="/settings" element={<RequireAccess level="admin"><SectionShell tabs={tabs('settings', SETTINGS_TABS, proTab)} /></RequireAccess>}>
                    <Route index element={<Navigate to="/settings/ai-provider" replace />} />
                    <Route path="team" element={<TeamAccess />} />
                    <Route path="ai-provider" element={<AISettings />} />
                    <Route path="connections" element={<Connections />} />
                    {/* Full Digispot AI management and the PageSpeed key, reached from the
                        Connections hub (not top-level tabs). */}
                    <Route path="cloud" element={<DigispotCloud />} />
                    <Route path="pagespeed" element={<APISettings />} />
                    <Route path="modules" element={<Modules />} />
                    <Route path="migration" element={<Migration />} />
                    <Route path="pro" element={<ProSettings />} />
                  {addonRoutes('settings')}
                  </Route>

                  {/* Standalone (no section chrome) */}
                  <Route path="/setup-wizard" element={<RequireAccess level="admin"><SetupWizard /></RequireAccess>} />

                  {/* Add-on pages with no section chrome, and add-on pages on the Dashboard path */}
                  {routesFor('standalone', reg).map((r) => (
                    <Route key={r.path} path={r.path} element={<AddonPage route={r} />} />
                  ))}
                  {routesFor('dashboard', reg).map((r) => (
                    <Route key={r.path} path={r.path} element={<AddonPage route={r} />} />
                  ))}

                  {/* Legacy SPA paths — redirect to new homes (belt-and-suspenders
                      alongside the on-mount effect, for in-app <Link>s). Detail
                      routes (/pages/:slug, /seo-audit/:id) keep their original
                      paths above, so they are intentionally NOT in this map. */}
                  {Object.entries(LEGACY_ROUTE_MAP).map(([from, to]) => (
                    <Route key={from} path={from} element={<LegacyRedirect to={to} />} />
                  ))}
                </Routes>
                </Suspense>
              </ErrorBoundary>
            </div>
          </div>
        </main>
      </div>
    </div>
  );
}

export default App;
