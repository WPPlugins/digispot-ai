/** Inner tabs on Performance → Google (bookmarkable via `?tab=`). */
export type GooglePerformanceTab =
  | 'search-console'
  | 'analytics'
  | 'pages'
  | 'business-profile'
  | 'pagespeed'
  | 'sync-log';

export const GOOGLE_TAB_QUERY = 'tab';
export const DEFAULT_GOOGLE_TAB: GooglePerformanceTab = 'search-console';

const VALID_TABS = new Set<string>([
  'search-console',
  'analytics',
  'pages',
  'business-profile',
  'pagespeed',
  'sync-log',
]);

export function parseGoogleTab(raw: string | null): GooglePerformanceTab {
  if (raw && VALID_TABS.has(raw)) {
    return raw as GooglePerformanceTab;
  }
  return DEFAULT_GOOGLE_TAB;
}

/** Map OAuth `service` slug from the proxy callback to a Performance tab. */
export function googleTabFromOAuthService(service: string): GooglePerformanceTab {
  if (service === 'gsc') return 'search-console';
  if (service === 'analytics') return 'analytics';
  if (service === 'gbp') return 'business-profile';
  return DEFAULT_GOOGLE_TAB;
}

export function performancePathWithTab(tab: GooglePerformanceTab): string {
  return `/performance?${GOOGLE_TAB_QUERY}=${tab}`;
}
