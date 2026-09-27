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
import {
  emitGoogleConnectionChanged,
  type GoogleConnectionService,
} from './lib/googleConnectionEvents';

// Components
import Header from './components/Header';
import ErrorBoundary from './components/ErrorBoundary';
import SectionShell, { SectionTab } from './components/SectionShell';
import SectionPlaceholder from './components/SectionPlaceholder';
import { CloudFeatureShowcase } from './components/CloudFeatureShowcase';
import AppNotice, { type AppNoticeData } from './components/ui/app-notice';
// Pages
import Dashboard from './pages/Dashboard';
import Pages from './pages/Pages';
import RedirectPageSlugToAudit from './pages/RedirectPageSlugToAudit';
import APISettings from './pages/APISettings';
import SitemapSettings from './pages/SitemapSettings';
import RedirectsManagement from './pages/RedirectsManagement';
import LocalSEOForm from './pages/LocalSEO';
import RobotsManager from './pages/robots-manager';
import LlmsTxtSettings from './pages/LlmsTxtSettings';
import SeoAudit from './pages/SeoAudit';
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
import SetupWizard from './pages/SetupWizard';

// ---------------------------------------------------------------------------
// Section → sub-tab definitions. Header renders the 7 primary sections; each
// SectionShell renders the strip below from these.
// ---------------------------------------------------------------------------
const PERFORMANCE_TABS: SectionTab[] = [
  // "Google" is the hub — GSC, Analytics, Business Profile, PageSpeed & Sync
  // are its own inner tabs, so the outer tab must not be named after just one.
  { label: 'Google', path: '/performance', end: true },
];
const AI_SEO_TABS: SectionTab[] = [
  { label: 'AI Fixes', path: '/ai-seo', end: true },
  { label: 'Page Generator', path: '/ai-seo/page-generator' },
  { label: 'llms.txt', path: '/ai-seo/llms', badge: 'ai' },
];
const CONTENT_TABS: SectionTab[] = [
  { label: 'Pages', path: '/content', end: true },
  { label: 'Local SEO', path: '/content/local-seo' },
];
const TECHNICAL_TABS: SectionTab[] = [
  { label: 'Sitemap', path: '/technical', end: true },
  { label: 'Redirects', path: '/technical/redirects' },
  { label: 'Robots.txt', path: '/technical/robots' },
  { label: 'IndexNow', path: '/technical/indexnow' },
];
const SETTINGS_TABS: SectionTab[] = [
  { label: 'AI Provider', path: '/settings/ai-provider', end: true },
  { label: 'Connections', path: '/settings/connections' },
  { label: 'Site & Branding', path: '/settings/site' },
  { label: 'PageSpeed', path: '/settings/pagespeed' },
  { label: 'Modules', path: '/settings/modules' },
  { label: 'Migration', path: '/settings/migration' },
];
const SEO_AUDIT_TABS: SectionTab[] = [
  { label: 'On-page Audit', path: '/seo-audit', end: true },
  {
    label: 'Full-site Crawl',
    path: '/seo-audit/full-site',
    badge: 'cloud',
  },
  {
    label: 'Core Web Vitals',
    path: '/seo-audit/web-vitals',
    badge: 'cloud',
  },
];
// Old SPA route → new nested route. Keeps every bookmarked deep-link working.
const LEGACY_ROUTE_MAP: Record<string, string> = {
  '/google-services': '/performance',
  // Crawl Log is a top-level section (before Settings). Keep old homes working.
  '/technical/crawl-log': '/crawl-log',
  '/performance/crawl-log': '/crawl-log',
  '/pages': '/content',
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
const SECTION_SLUG_BY_PREFIX: Array<[string, string]> = [
  ['/seo-audit', 'digispot-ai-seo-audit'],
  ['/performance', 'digispot-ai-google-services'],
  ['/ai-seo', 'digispot-ai-ai-settings'],
  ['/content', 'digispot-ai-pages'],
  ['/technical', 'digispot-ai-sitemap'],
  ['/crawl-log', 'digispot-ai-crawl-log'],
  ['/settings', 'digispot-ai-settings'],
];

function App() {
  const navigate = useNavigate();
  const location = useLocation();
  const [appNotice, setAppNotice] = useState<AppNoticeData | null>(null);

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
          title: 'Connection failed',
          message:
            'The sign-in response was invalid or expired. Go to Performance and click Connect to try again.',
          action: {
            label: 'Open Performance',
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
            title: `${serviceLabel} connected`,
            message:
              'Your account is linked. Data will sync shortly — open the tabs below to select a property if prompted.',
            autoDismissMs: 10000,
          });
        })
        .catch((err) => {
          console.error('Google OAuth exchange failed:', err);
          setAppNotice({
            variant: 'error',
            title: `Could not connect ${serviceLabel}`,
            message: toUserOAuthMessage(err),
            action: {
              label: 'Try again on Performance',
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
      navigate(legacyTarget, { replace: true });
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
    <div className="flex min-h-[calc(100vh-32px)] bg-gray-50">
      <Header />

      <div className="flex flex-col flex-1 w-full">
        <main className="flex-1 pt-16 md:pt-[112px]">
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

                  {/* SEO Audit — on-page is live; cloud tabs are visible but
                      locked until Digispot Cloud ships those capabilities. */}
                  <Route path="/seo-audit" element={<SectionShell tabs={SEO_AUDIT_TABS} />}>
                    <Route index element={<SeoAudit />} />
                    <Route
                      path="full-site"
                      element={<CloudFeatureShowcase feature="full-site-crawl" />}
                    />
                    <Route
                      path="web-vitals"
                      element={<CloudFeatureShowcase feature="core-web-vitals" />}
                    />
                  </Route>
                  <Route path="/seo-audit/analysis/:id" element={<SeoPageDetail />} />
                  <Route path="/seo-audit/issues/:checkerId" element={<RedirectSeoIssueToFixWorkspace />} />
                  <Route path="/seo-audit/:id" element={<SeoPageDetail />} />

                  {/* Performance — Google traffic / Search Console / Analytics. */}
                  <Route path="/performance" element={<SectionShell tabs={PERFORMANCE_TABS} />}>
                    <Route index element={<GoogleServices />} />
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
                    <Route path="llms" element={<LlmsTxtSettings />} />
                  </Route>

                  {/* Content */}
                  <Route path="/content" element={<SectionShell tabs={CONTENT_TABS} />}>
                    <Route index element={<Pages />} />
                    <Route path="local-seo" element={<LocalSEOForm />} />
                  </Route>
                  {/* Legacy content detail by slug → canonical audit detail */}
                  <Route path="/pages/:slug" element={<RedirectPageSlugToAudit />} />

                  {/* Technical SEO — sitemap, redirects, robots, IndexNow.
                      Crawl Log is its own top-level section (before Settings). */}
                  <Route path="/technical" element={<SectionShell tabs={TECHNICAL_TABS} />}>
                    <Route index element={<SitemapSettings />} />
                    <Route path="redirects" element={<RedirectsManagement />} />
                    <Route path="robots" element={<RobotsManager />} />
                    <Route path="indexnow" element={<IndexNowSettings />} />
                  </Route>

                  {/* Crawl Log — top-level so bot diagnostics stay visible */}
                  <Route path="/crawl-log" element={<CrawlLog />} />

                  {/* Settings */}
                  <Route path="/settings" element={<SectionShell tabs={SETTINGS_TABS} />}>
                    <Route index element={<Navigate to="/settings/ai-provider" replace />} />
                    <Route path="site" element={<SiteSettings />} />
                    <Route path="ai-provider" element={<AISettings />} />
                    <Route path="connections" element={<Connections />} />
                    {/* Full Digispot Cloud management, reached from the
                        Connections hub (not a top-level tab). */}
                    <Route path="cloud" element={<DigispotCloud />} />
                    <Route path="pagespeed" element={<APISettings />} />
                    <Route path="modules" element={<Modules />} />
                    <Route path="migration" element={<Migration />} />
                  </Route>

                  {/* Standalone (no section chrome) */}
                  <Route path="/setup-wizard" element={<SetupWizard />} />

                  {/* Legacy SPA paths — redirect to new homes (belt-and-suspenders
                      alongside the on-mount effect, for in-app <Link>s). Detail
                      routes (/pages/:slug, /seo-audit/:id) keep their original
                      paths above, so they are intentionally NOT in this map. */}
                  {Object.entries(LEGACY_ROUTE_MAP).map(([from, to]) => (
                    <Route key={from} path={from} element={<Navigate to={to} replace />} />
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
