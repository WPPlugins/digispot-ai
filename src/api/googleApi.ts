import type { TimePeriod } from '../lib/period';
import { apiJson } from './getApi';
import { __, _x, sprintf } from '@wordpress/i18n';

const API_PATH = '/google';
export interface ConnectionStatus {
  connected: boolean;
  /** True when the stored connection exists but Google has invalidated it (revoked or expired) — show Reconnect, not a green "connected" state. */
  needs_reconnect: boolean;
  status: {
    service_type?: string;
    selected_property?: string;
    user_email?: string;
    connected_at?: string;
    needs_reconnect?: boolean;
    last_error?: string | null;
  } | null;
}

export interface GSCProperty {
  siteUrl: string;
  permissionLevel: string;
}

export interface GSCData {
  rows?: Array<{
    keys: string[];
    clicks: number;
    impressions: number;
    ctr: number;
    position: number;
  }>;
}

export interface AnalyticsProperty {
  name: string;
  displayName: string;
  propertySummaries?: Array<{
    property: string;
    displayName: string;
  }>;
}

export interface GBPAccount {
  name: string;
  accountName?: string;
  type?: string;
}

export interface GBPLocation {
  name: string;
  title?: string;
  storefrontAddress?: any;
}

export interface DataQuality {
  label: string;
  description: string;
  color: 'green' | 'blue' | 'yellow' | 'gray';
  icon: 'clock' | 'refresh' | 'check' | 'database' | 'zap';
}

export interface GscSummaryResponse {
  source: 'cache' | 'live';
  is_partial: boolean;
  sync_progress: number;
  data_quality: DataQuality;
  current: {
    total_clicks: number;
    total_impressions: number;
    avg_ctr: number;
    avg_position: number;
    total_users: number;
    total_sessions: number;
    total_pages: number;
  };
  deltas: {
    delta_clicks: number;
    delta_impressions: number;
    delta_ctr: number;
    delta_position: number;
    delta_users: number;
    delta_sessions: number;
  };
  calculated_at: string;
}

/** Default empty summary — safe to render when GSC is connected but data isn't synced yet. */
export function emptyGscSummary(): GscSummaryResponse {
  return {
    source: 'live',
    is_partial: true,
    sync_progress: 0,
    data_quality: {
      label: __('No data yet', 'digispot-ai'),
      description: __('Search Console is connected — metrics will appear after the first sync.', 'digispot-ai'),
      color: 'gray',
      icon: 'database',
    },
    current: {
      total_clicks: 0,
      total_impressions: 0,
      avg_ctr: 0,
      avg_position: 0,
      total_users: 0,
      total_sessions: 0,
      total_pages: 0,
    },
    deltas: {
      delta_clicks: 0,
      delta_impressions: 0,
      delta_ctr: 0,
      delta_position: 0,
      delta_users: 0,
      delta_sessions: 0,
    },
    calculated_at: new Date().toISOString(),
  };
}

/**
 * Normalize /google/summary responses. WordPress may return either:
 * - Cache shape: { current, deltas, ... }
 * - GA4 combined shape: { summary: { gsc, ga4 }, trends, ... }
 */
export function normalizeGscSummaryResponse(data: unknown): GscSummaryResponse {
  if (!data || typeof data !== 'object') {
    return emptyGscSummary();
  }

  const raw = data as Record<string, unknown>;

  if (raw.current && raw.deltas) {
    return raw as unknown as GscSummaryResponse;
  }

  const summary = (raw.summary ?? raw) as Record<string, unknown>;
  const gsc = (summary.gsc ?? {}) as Record<string, number>;
  const ga4 = (summary.ga4 ?? {}) as Record<string, number>;
  const trendsRoot = (raw.trends ?? {}) as Record<string, unknown>;
  const gscTrends = (trendsRoot.gsc ?? {}) as Record<string, number | null>;
  const ga4Trends = (trendsRoot.ga4 ?? {}) as Record<string, number | null>;

  const num = (v: unknown) => (typeof v === 'number' && !Number.isNaN(v) ? v : Number(v) || 0);

  return {
    source: (raw.source as GscSummaryResponse['source']) ?? 'live',
    is_partial: Boolean(raw.is_partial ?? num(summary.total_pages) === 0),
    sync_progress: num(raw.sync_progress) || (num(summary.total_pages) === 0 ? 0 : 100),
    data_quality: (raw.data_quality as GscSummaryResponse['data_quality']) ?? {
      label: __('Live', 'digispot-ai'),
      description: __('From synced page metrics', 'digispot-ai'),
      color: 'blue',
      icon: 'zap',
    },
    current: {
      total_clicks: num(gsc.total_clicks),
      total_impressions: num(gsc.total_impressions),
      avg_ctr: num(gsc.avg_ctr),
      avg_position: num(gsc.avg_position),
      total_users: num(ga4.total_users),
      total_sessions: num(ga4.total_sessions),
      total_pages: num(summary.total_pages),
    },
    deltas: {
      delta_clicks: num(gscTrends.clicks_delta),
      delta_impressions: num(gscTrends.impressions_delta),
      delta_ctr: num(gscTrends.ctr_delta),
      delta_position: num(gscTrends.position_delta),
      delta_users: num(ga4Trends.users_delta),
      delta_sessions: num(ga4Trends.sessions_delta),
    },
    calculated_at: typeof raw.calculated_at === 'string' ? raw.calculated_at : new Date().toISOString(),
  };
}

// ---------------------------------------------------------------------------
// OAuth UX helpers — user-facing labels and error copy for admin notices.
// ---------------------------------------------------------------------------

export const GOOGLE_SERVICE_LABELS: Record<string, string> = {
  gsc: __('Search Console', 'digispot-ai'),
  analytics: __('Google Analytics', 'digispot-ai'),
  gbp: __('Business Profile', 'digispot-ai'),
};

export function getGoogleServiceLabel(service: string): string {
  return GOOGLE_SERVICE_LABELS[service] ?? __('Google service', 'digispot-ai');
}

/** Map API / OAuth errors to plain language for site owners (not developers). */
export function toUserOAuthMessage(error: unknown): string {
  const raw = error instanceof Error ? error.message : String(error ?? '');

  if (/client id not configured/i.test(raw)) {
    return __('Connect is temporarily unavailable. Please try again in a few minutes.', 'digispot-ai');
  }
  if (/invalid.*nonce|invalid_state|invalid or expired/i.test(raw)) {
    return __('This sign-in link expired or was already used. Click Connect again to start a fresh sign-in.', 'digispot-ai');
  }
  if (/could not reach the oauth proxy|proxy_unreachable/i.test(raw)) {
    return __('Connect is temporarily unavailable. Please try again in a few minutes.', 'digispot-ai');
  }
  if (/invalid_grant|authorization code|code was already redeemed/i.test(raw)) {
    return __('The Google sign-in code expired or was already used. Click Connect again to start a fresh sign-in.', 'digispot-ai');
  }
  if (/redirect_uri_mismatch/i.test(raw)) {
    return __('Google sign-in configuration issue. Please contact support.', 'digispot-ai');
  }
  if (/access_denied|cancelled|canceled/i.test(raw)) {
    return __('Google sign-in was cancelled. You can connect anytime from Analytics.', 'digispot-ai');
  }
  if (/network|fetch|failed to fetch/i.test(raw)) {
    return __('Could not reach the server. Check your connection and try again.', 'digispot-ai');
  }
  if (/rest_cookie_invalid_nonce|cookie check failed/i.test(raw)) {
    return __('Your WordPress session expired during sign-in. Reload the admin page, then click Connect again.', 'digispot-ai');
  }
  if (/rest_forbidden|sorry, you are not allowed/i.test(raw)) {
    return __('Your account does not have permission to connect Google services. Sign in as a WordPress administrator and try again.', 'digispot-ai');
  }
  if (/unexpected token|is not valid json|unexpected page instead of data|web page instead of data/i.test(raw)) {
    return __('The server returned an error page instead of Google data. Refresh the WordPress admin, then click Connect again.', 'digispot-ai');
  }
  if (raw.trim() && !/^oauth callback failed$/i.test(raw.trim())) {
    return raw.trim();
  }

  return __('Something went wrong while connecting to Google. Please try again from Analytics.', 'digispot-ai');
}

/**
 * True when Google refused the stored credentials (expired or revoked token,
 * invalid_grant, 401 UNAUTHENTICATED). The fix is always to reconnect.
 */
export function isGoogleAuthExpired(message: string | null | undefined): boolean {
  return /invalid authentication credentials|invalid_grant|token has been expired or revoked|UNAUTHENTICATED|\b401\b|access token (?:is )?(?:expired|invalid)/i.test(message || '');
}

/** Load errors on an already-connected Analytics tab — not a reconnect prompt. */
export function toUserDataLoadMessage(error: unknown): string {
  const raw = error instanceof Error ? error.message : String(error ?? '');
  if (/unexpected token|is not valid json|web page instead of data|error page instead of/i.test(raw)) {
    return __('Analytics numbers could not be loaded. Click Sync, or refresh this page.', 'digispot-ai');
  }
  if (/no route was found matching|rest_no_route/i.test(raw)) {
    return __('Google services data is initializing. Please refresh the admin page.', 'digispot-ai');
  }
  if (/network|fetch|failed to fetch/i.test(raw)) {
    return __('Could not reach the server. Check your connection and try again.', 'digispot-ai');
  }
  if (raw.trim()) {
    return raw.trim();
  }
  return __('Analytics numbers could not be loaded. Click Sync, or refresh this page.', 'digispot-ai');
}

/** Google redirects with ?error= when the user denies consent or auth fails. */
export function noticeFromGoogleOAuthError(
  errorCode: string,
  errorDescription?: string | null,
): { title: string; message: string } {
  if (errorCode === 'access_denied') {
    return {
      title: __('Google sign-in cancelled', 'digispot-ai'),
      message:
        __('You chose not to grant access. Digispot can still audit your site — connect Google later from Analytics when you want traffic data.', 'digispot-ai'),
    };
  }

  const detail = errorDescription?.replace(/\+/g, ' ').trim();
  return {
    title: __('Google sign-in failed', 'digispot-ai'),
    message: detail
      ? sprintf(_x('%s. Try connecting again from Analytics.', '%s: error detail from Google', 'digispot-ai'), detail.charAt(0).toUpperCase() + detail.slice(1))
      : __('Google could not complete sign-in. Try connecting again from Analytics.', 'digispot-ai'),
  };
}

// OAuth functions
export async function getAuthUrl(service: 'gsc' | 'analytics' | 'gbp'): Promise<string> {
  const data = await apiJson<{ auth_url?: string }>(`${API_PATH}/auth-url/${service}`);
  if (!data.auth_url) {
    throw new Error(__('Connect is temporarily unavailable. Please try again in a few minutes.', 'digispot-ai'));
  }
  return data.auth_url;
}

export async function handleOAuthCallback(service: string, code: string, state: string): Promise<unknown> {
  // POST the code in the body. Putting it on the query string can produce an
  // HTML error page (URL too long / WAF) which then parses as invalid JSON.
  return apiJson(`${API_PATH}/callback`, {
    method: 'POST',
    body: JSON.stringify({ service, code, state }),
  });
}

export async function getConnectionStatus(
  service: 'gsc' | 'analytics' | 'gbp',
  options?: { throwOnError?: boolean },
): Promise<ConnectionStatus> {
  try {
    return await apiJson<ConnectionStatus>(`${API_PATH}/status/${service}`);
  } catch (error) {
    console.error('Error getting connection status:', error);
    if (options?.throwOnError) {
      throw error;
    }
    // Dashboard widgets treat a failed status read as "not connected".
    return { connected: false, needs_reconnect: false, status: null };
  }
}

export async function disconnectService(service: 'gsc' | 'analytics' | 'gbp'): Promise<void> {
  await apiJson(`${API_PATH}/disconnect/${service}`, {
    method: 'POST',
    body: JSON.stringify({}),
  });
}

// Google Search Console functions
export interface GscPropertiesResponse {
  properties: GSCProperty[];
  unmatched_count: number;
  /** This site's properties the account added but never verified (Google answers 403 for their data). */
  unverified: string[];
  site_host: string;
  selected_property: string;
}

export async function getGSCProperties(): Promise<GscPropertiesResponse> {
  const data = await apiJson<{
    properties?: GSCProperty[];
    unmatched_count?: number;
    unverified?: string[];
    site_host?: string;
    selected_property?: string;
  }>(`${API_PATH}/gsc/properties`);
  return {
    properties: data.properties || [],
    unmatched_count: data.unmatched_count || 0,
    unverified: data.unverified || [],
    site_host: data.site_host || '',
    selected_property: data.selected_property || '',
  };
}

export async function getGSCData(startDate?: string, endDate?: string, dimensions?: string[]): Promise<GSCData> {
  const params = new URLSearchParams();
  if (startDate) params.append('start_date', startDate);
  if (endDate) params.append('end_date', endDate);
  if (dimensions) params.append('dimensions', dimensions.join(','));

  const result = await apiJson<{ data?: GSCData }>(`${API_PATH}/gsc/data?${params.toString()}`);
  return result.data || {};
}

export async function saveGSCProperty(property: string): Promise<void> {
  await apiJson(`${API_PATH}/gsc/select-property`, {
    method: 'POST',
    body: JSON.stringify({ property }),
  });
}

// Google Analytics functions
export async function getAnalyticsProperties(): Promise<{
  accountSummaries: any[];
  unmatched_count: number;
  site_host: string;
  selected_property: string;
}> {
  const data = await apiJson<{
    properties?: { accountSummaries?: any[] };
    unmatched_count?: number;
    site_host?: string;
    selected_property?: string;
  }>(`${API_PATH}/analytics/properties`);
  return {
    accountSummaries: data.properties?.accountSummaries || [],
    unmatched_count: data.unmatched_count || 0,
    site_host: data.site_host || '',
    selected_property: data.selected_property || '',
  };
}

export async function getAnalyticsData(propertyId: string, startDate?: string, endDate?: string): Promise<any> {
  const params = new URLSearchParams({ property_id: propertyId });
  if (startDate) params.append('start_date', startDate);
  if (endDate) params.append('end_date', endDate);

  const result = await apiJson<{ data?: unknown }>(`${API_PATH}/analytics/data?${params.toString()}`);
  return result.data ?? result;
}

export interface AnalyticsInsights {
  window: string;
  summary: {
    pages_with_data: number;
    /**
     * Sum of per-day active users, NOT unique users over the window. GA4
     * de-duplicates activeUsers within whichever range it is asked for, so this
     * reads higher than GA4's own "Users" for any multi-day window. Label it as
     * a daily sum in the UI; lead with sessions for a headline number.
     */
    daily_users_sum: number;
    total_sessions: number;
    total_pageviews: number;
    avg_bounce_rate: number;
    avg_session_duration: number | null;
    total_conversions: number;
  };
  top_pages: Array<{
    post_id: number | null;
    url: string;
    title: string;
    edit_link: string | null;
    /** Per-day active users summed over the window; see summary.daily_users_sum. */
    daily_users_sum: number;
    sessions: number;
    pageviews: number;
    bounce_rate: number;
    conversions: number;
  }>;
  traffic_channels: {
    total_sessions: number;
    channels: Array<{ channel: string; sessions: number; users: number; percentage: number }>;
  };
  countries: Array<{
    country_rank: number;
    country_name: string;
    users: number;
    sessions: number;
    pageviews: number;
    bounce_rate: number;
    percentage: number;
  }>;
  devices: {
    total_sessions: number;
    devices: Array<{
      device_category: string;
      users: number;
      sessions: number;
      pageviews: number;
      bounce_rate: number;
      percentage: number;
    }>;
  };
  trend: Array<{ metric_date: string; users: number; sessions: number; pageviews: number }>;
}

export async function getAnalyticsInsights(window: TimePeriod = '7d'): Promise<AnalyticsInsights> {
  try {
    return await apiJson<AnalyticsInsights>(`${API_PATH}/analytics/insights?window=${window}`);
  } catch (error) {
    throw new Error(toUserDataLoadMessage(error));
  }
}

export async function saveAnalyticsProperty(property: string): Promise<void> {
  await apiJson(`${API_PATH}/analytics/select-property`, {
    method: 'POST',
    body: JSON.stringify({ property }),
  });
}

// Google Business Profile functions
export async function getGBPAccounts(): Promise<GBPAccount[]> {
  const data = await apiJson<{ accounts?: { accounts?: GBPAccount[] } }>(`${API_PATH}/gbp/accounts`);
  return data.accounts?.accounts || [];
}

export async function getGBPLocations(accountName: string): Promise<GBPLocation[]> {
  const params = new URLSearchParams({ account_name: accountName });
  const data = await apiJson<{ locations?: { locations?: GBPLocation[] } }>(
    `${API_PATH}/gbp/locations?${params.toString()}`
  );
  return data.locations?.locations || [];
}

export async function getGBPInsights(locationName: string, startDate?: string, endDate?: string): Promise<any> {
  const params = new URLSearchParams({ location_name: locationName });
  if (startDate) params.append('start_date', startDate);
  if (endDate) params.append('end_date', endDate);
  const result = await apiJson<{ insights?: unknown }>(`${API_PATH}/gbp/insights?${params.toString()}`);
  return result.insights || {};
}

export async function saveGBPLocation(location: string): Promise<void> {
  await apiJson(`${API_PATH}/gbp/select-location`, {
    method: 'POST',
    body: JSON.stringify({ location }),
  });
}

// ===================================================================
// NEW: Google Services Extension API (synced metrics from database)
// ===================================================================

export interface PageMetrics {
  post_id: number;
  url: string;
  metrics: {
    gsc: {
      clicks: number;
      impressions: number;
      ctr: number;
      position: number;
      keywords?: Array<{
        query: string;
        clicks: number;
        impressions: number;
        position: number;
      }>;
    };
    ga4: {
      users: number;
      sessions: number;
      bounce_rate: number;
      conversions: number;
      sources?: Array<{
        source: string;
        sessions: number;
        users: number;
      }>;
    };
  };
  last_synced: {
    today: string | null;
    '7d': string | null;
    '30d': string | null;
  };
}

export interface TopPage {
  post_id: number;
  url: string;
  /** GET /google/top-pages: Search Console totals for the window. */
  clicks?: number;
  impressions?: number;
  position?: number;
  /** Legacy page-metrics shape (TopPagesTable). */
  gsc_clicks_7d?: number;
  gsc_position_7d?: number;
  ga4_sessions_7d?: number;
}

export interface SiteSummary {
  total_pages: number;
  gsc: {
    total_clicks_7d: number;
    total_impressions_7d: number;
    avg_ctr_7d: number;
    avg_position_7d: number;
  };
  ga4: {
    total_users_7d: number;
    total_sessions_7d: number;
    avg_bounce_rate_7d: number;
    total_conversions_7d: number;
  };
}

export interface BusinessMetrics {
  connected: boolean;
  location?: {
    name: string;
    title: string;
  };
  metrics?: {
    views: number;
    search_views: number;
    maps_views: number;
    phone_calls: number;
    directions: number;
    website_clicks: number;
    total_actions: number;
  };
  reputation?: {
    rating: number;
    review_count: number;
    recent_reviews: Array<{
      author: string;
      rating: number;
      text: string;
      date: string;
      reply?: string;
    }>;
  };
  top_queries?: Array<{
    query: string;
    impressions: number;
  }>;
  last_synced?: string;
}

export interface SyncStatus {
  last_sync: {
    today: string | null;
    '7d': string | null;
    '30d': string | null;
  };
  next_sync: {
    today: string;
    '7d': string;
    '30d': string;
  };
  status: string;
}

export interface DatabaseStats {
  total_pages: number;
  pages_with_gsc_data: number;
  pages_with_ga4_data: number;
  gbp_locations_connected: number;
  total_snapshots: number;
  oldest_snapshot: string;
  newest_snapshot: string;
}

/**
 * Get site-wide summary of all metrics (7-day window)
 */
export async function getSiteSummary(): Promise<SiteSummary> {
  return apiJson<SiteSummary>(`${API_PATH}/summary`);
}

/**
 * Get GSC summary with deltas (comparison with previous period)
 */
export interface GSCSummaryWithDeltas {
  total_pages: number;
  total_clicks: number;
  total_impressions: number;
  avg_ctr: number;
  avg_position: number;
  /**
   * Deltas vs the previous equal-length period, or null when history is too
   * short to compare against (e.g. a 90d window needs 180 days of data but
   * only 90 are backfilled). Render "—" for null; never coerce it to 0, which
   * would read as "no change" when the truth is "not enough data yet".
   */
  delta_clicks: number | null;
  delta_impressions: number | null;
  delta_ctr: number | null;
  /** Change in average position. Negative = improved (closer to #1). */
  delta_position: number | null;
  /** False when the previous period is not fully covered by synced data. */
  has_deltas: boolean;
  /** Last day of DATA held (GSC lags 2-3 days behind the sync time). */
  coverage_through?: string | null;
  synced_at?: string | null;
}

export async function getGSCSummary(window: TimePeriod = '30d'): Promise<GSCSummaryWithDeltas> {
  return apiJson<GSCSummaryWithDeltas>(`${API_PATH}/gsc/summary?window=${window}`);
}

/**
 * Get top performing pages ranked by clicks
 */
export async function getTopPages(limit: number = 20): Promise<TopPage[]> {
  const data = await apiJson<{ pages?: TopPage[] }>(`${API_PATH}/top-pages?limit=${limit}`);
  return data.pages || [];
}

/**
 * Get metrics for a specific page
 */
export async function getPageMetrics(postId: number, window: 'today' | '7d' | '30d' = '7d'): Promise<PageMetrics> {
  return apiJson<PageMetrics>(`${API_PATH}/metrics/${postId}?window=${window}`);
}

/**
 * Force refresh metrics for a specific page
 */
export async function syncPageMetrics(postId: number): Promise<any> {
  return apiJson(`${API_PATH}/sync/${postId}`, { method: 'POST' });
}

/**
 * Get current sync status
 */
export async function getSyncStatus(): Promise<SyncStatus> {
  return apiJson<SyncStatus>(`${API_PATH}/sync-status`);
}

/**
 * Get database statistics
 */
export async function getDatabaseStats(): Promise<DatabaseStats> {
  return apiJson<DatabaseStats>(`${API_PATH}/stats`);
}

/**
 * Get business-level metrics (Google Business Profile)
 * NOTE: This is NOT page-specific - it's about the business location itself
 */
export async function getBusinessMetrics(window: 'today' | '7d' | '30d' = '7d'): Promise<BusinessMetrics> {
  return apiJson<BusinessMetrics>(`${API_PATH}/business-summary?window=${window}`);
}

// ===================================================================
// NEW: GSC Widget Data Types
// ===================================================================

export interface GSCTrendData {
  date: string;
  total_clicks: number;
  total_impressions: number;
  ctr: number;
  avg_position: number;
  total_sessions: number;
  total_users: number;
}

export interface GSCTrendsResponse {
  days: number;
  data_points: number;
  trends: GSCTrendData[];
}

export interface GSCKeyword {
  query: string;
  clicks: number;
  impressions: number;
  ctr: number;
  position: number;
  pages: Array<{
    url: string;
    post_id: number | null;
    title?: string;
    position: number;
  }>;
}

export interface GSCKeywordsResponse {
  window: string;
  total_keywords: number;
  keywords: GSCKeyword[];
}

export interface GSCDeviceData {
  device: string;
  label: string;
  clicks: number;
  percentage: number;
}

export interface GSCDeviceBreakdownResponse {
  window: string;
  total_clicks: number;
  total_impressions: number;
  devices: GSCDeviceData[];
}

export interface GSCCountryData {
  country_code: string;
  country_name: string;
  clicks: number;
  impressions: number;
  ctr: number;
  position: number;
}

export interface GSCCountryStatsResponse {
  window: string;
  countries: GSCCountryData[];
  message?: string;
  requires_implementation?: boolean;
}

// ===================================================================
// NEW: GSC Widget API Functions
// ===================================================================

/**
 * Get site-wide GSC performance trends over time
 */
export async function getGSCTrends(days: number = 30): Promise<GSCTrendsResponse> {
  return apiJson<GSCTrendsResponse>(`${API_PATH}/gsc/trends?days=${days}`);
}

/**
 * Get top performing keywords across all pages
 */
export async function getGSCTopKeywords(window: '7d' = '7d', limit: number = 20): Promise<GSCKeywordsResponse> {
  return apiJson<GSCKeywordsResponse>(`${API_PATH}/gsc/top-keywords?window=${window}&limit=${limit}`);
}

/**
 * Get device breakdown (mobile, desktop, tablet)
 */
export async function getGSCDeviceBreakdown(window: TimePeriod = '7d'): Promise<GSCDeviceBreakdownResponse> {
  return apiJson<GSCDeviceBreakdownResponse>(`${API_PATH}/gsc/device-breakdown?window=${window}`);
}

/**
 * Get country performance stats
 */
export async function getGSCCountryStats(window: TimePeriod = '7d', limit: number = 10): Promise<GSCCountryStatsResponse> {
  return apiJson<GSCCountryStatsResponse>(`${API_PATH}/gsc/country-stats?window=${window}&limit=${limit}`);
}

// ===================================================================
// NEW: SEO Insights Types
// ===================================================================

export interface TrendingPage {
  post_id: number;
  url: string;
  title: string;
  current_clicks: number;
  previous_clicks: number;
  change_percent: number;
  change_absolute: number;
  current_impressions: number;
  current_position: number;
  current_ctr: number;
}

export interface TrendingPagesResponse {
  winners: TrendingPage[];
  losers: TrendingPage[];
}

export interface LowHangingFruitOpportunity {
  post_id: number;
  url: string;
  title: string;
  clicks: number;
  impressions: number;
  ctr: number;
  position: number;
  target_ctr: number;
  potential_clicks: number;
  potential_gain: number;
  opportunity_score: number;
}

export interface LowHangingFruitResponse {
  opportunities: LowHangingFruitOpportunity[];
  total: number;
}

export interface PositionOpportunity {
  post_id: number;
  url: string;
  title: string;
  clicks: number;
  impressions: number;
  ctr: number;
  position: number;
  top_keyword: string;
  estimated_top3_ctr: number;
  potential_clicks: number;
  potential_gain: number;
  positions_to_gain: number;
}

export interface PositionOpportunitiesResponse {
  opportunities: PositionOpportunity[];
  total: number;
}

// ===================================================================
// NEW: SEO Insights API Functions
// ===================================================================

/**
 * Get trending pages (winners & losers)
 */
export async function getGSCTrendingPages(limit: number = 10, window: TimePeriod = '30d'): Promise<TrendingPagesResponse> {
  return apiJson<TrendingPagesResponse>(`${API_PATH}/gsc/insights/trending?limit=${limit}&window=${window}`);
}

/**
 * Get low-hanging fruit opportunities
 */
export async function getGSCLowHangingFruit(limit: number = 10, window: TimePeriod = '30d'): Promise<LowHangingFruitResponse> {
  return apiJson<LowHangingFruitResponse>(`${API_PATH}/gsc/insights/low-hanging-fruit?limit=${limit}&window=${window}`);
}

/**
 * Get position improvement opportunities
 */
export async function getGSCPositionOpportunities(limit: number = 10, window: TimePeriod = '30d'): Promise<PositionOpportunitiesResponse> {
  return apiJson<PositionOpportunitiesResponse>(`${API_PATH}/gsc/insights/position-opportunities?limit=${limit}&window=${window}`);
}

/**
 * GSC Insights: Index Coverage Stats
 */
export interface PageIssue {
  type: 'noindex' | 'password' | 'new' | 'orphan' | 'uncrawled' | 'unknown';
  severity: 'critical' | 'high' | 'warning' | 'info';
  message: string;
}

export interface MissingPage {
  id: number;
  title: string;
  type: 'post' | 'page';
  published_date: string;
  days_old: number;
  edit_link: string;
  permalink: string;
  internal_links: number;
  issues: PageIssue[];
  primary_issue: string;
  primary_severity: string;
}

export interface IndexCoverageResponse {
  total_published: number;
  pages_in_gsc: number;
  coverage_percent: number;
  missing_count: number;
  missing_pages: MissingPage[];
  breakdown: {
    posts: {
      published: number;
      in_gsc: number;
    };
    pages: {
      published: number;
      in_gsc: number;
    };
  };
}

/**
 * Get index coverage (published vs indexed pages)
 */
export async function getGSCIndexCoverage(): Promise<IndexCoverageResponse> {
  return apiJson<IndexCoverageResponse>(`${API_PATH}/gsc/insights/index-coverage`);
}

/**
 * Get site summary with cache support
 * Supports flexible time periods: 7d, 14d, 30d, 90d
 * Returns cached data when available for instant loading (90d always computes
 * live — page_metrics_ext isn't cache-backed, see class-rest-api.php)
 */
export async function getGscSummary(period: TimePeriod = '7d'): Promise<GscSummaryResponse> {
  const data = await apiJson<GscSummaryResponse>(`${API_PATH}/summary?period=${period}&window=${period}`);
  return normalizeGscSummaryResponse(data);
}

// ===================================================================
// PageSpeed Insights API Functions
// ===================================================================

export interface PageSpeedApiKeyStatus {
  has_key: boolean;
}

export interface PageSpeedOpportunity {
  id: string;
  title: string;
  display?: string;
  savings_ms?: number | null;
}

export interface PageSpeedSnapshot {
  status: 'ok' | 'no_key' | 'error' | string;
  configured?: boolean;
  cached?: boolean;
  fetched_at?: string | null;
  /** Set when PageSpeed didn't answer and this is the last good measurement (the failure reason). */
  stale?: string | null;
  url?: string;
  strategy?: 'mobile' | 'desktop' | string;
  performance_score?: number | null;
  lcp?: number | null;
  inp?: number | null;
  cls?: number | null;
  fcp?: number | null;
  tbt?: number | null;
  si?: number | null;
  tti?: number | null;
  opportunities?: PageSpeedOpportunity[];
  message?: string;
}

/**
 * Limited homepage PageSpeed snapshot (Performance → PageSpeed tab).
 */
export async function getPageSpeedSnapshot(
  strategy: 'mobile' | 'desktop' = 'mobile',
  force = false,
): Promise<PageSpeedSnapshot> {
  const params = new URLSearchParams({
    strategy,
    force: force ? '1' : '0',
  });
  return apiJson<PageSpeedSnapshot>(`${API_PATH}/pagespeed?${params.toString()}`);
}

/**
 * Check if PageSpeed Insights API key is configured
 */
export async function checkPageSpeedApiKey(): Promise<PageSpeedApiKeyStatus> {
  try {
    const data = await apiJson<{ psi_api_key_configured?: boolean }>('/settings');
    return { has_key: !!data.psi_api_key_configured };
  } catch (error) {
    console.error('Error checking PageSpeed API key:', error);
    return { has_key: false };
  }
}

/**
 * Save PageSpeed Insights API key
 */
export async function savePageSpeedApiKey(apiKey: string): Promise<{ success: boolean }> {
  await apiJson('/settings', {
    method: 'POST',
    body: JSON.stringify({ psi_api_key: apiKey }),
  });
  return { success: true };
}

/**
 * Remove PageSpeed Insights API key
 */
export async function removePageSpeedApiKey(): Promise<{ success: boolean }> {
  await apiJson('/settings', {
    method: 'POST',
    body: JSON.stringify({ psi_api_key: '' }),
  });
  return { success: true };
}

/**
 * Clear stuck sync jobs (running > 5 minutes)
 */
export async function clearStuckSyncJobs(): Promise<{
  status: string;
  message: string;
  cleared_count: number;
  cleared_jobs?: Array<{
    id: number;
    service: string;
    running_minutes: number;
  }>;
}> {
  return apiJson('/google/clear-stuck-jobs', {
    method: 'POST',
    body: JSON.stringify({}),
  });
}

/** Reply to a background "Sync now" (POST /google/sync/{service}?background=1). */
export interface BackgroundSyncStart {
  status: 'queued' | 'running';
  service: 'gsc' | 'ga4';
  requested_at: number;
}

/** One row of /google/sync-history. */
export interface SyncJobRow {
  id: number;
  service: string;
  status: 'running' | 'pending' | 'completed' | 'failed';
  pages_synced: number;
  error: string | null;
  started_at_unix: number | null;
}

/** Start a full GSC/GA4 sync in the background; the caller polls getLatestSyncJob(). */
export async function startBackgroundSync(service: 'gsc' | 'ga4'): Promise<BackgroundSyncStart> {
  return apiJson<BackgroundSyncStart>(`${API_PATH}/sync/${service}?background=1`, { method: 'POST' });
}

/** The newest sync job for a service, or null when there is none. */
export async function getLatestSyncJob(service: string): Promise<SyncJobRow | null> {
  const data = await apiJson<{ items?: SyncJobRow[] }>(`${API_PATH}/sync-history?service=${encodeURIComponent(service)}&per_page=1&page=1`);
  return data?.items?.[0] ?? null;
}

// ===================================================================
// SEO Insights: opportunity score + keyword cannibalization (P3-01/02)
// ===================================================================

/** One striking-distance query with every input behind its score, so the UI can explain it. */
export interface OpportunityScoreRow {
  query: string;
  post_id: number | null;
  url: string;
  title: string;
  position: number;
  position_prev: number | null;
  clicks: number;
  impressions: number;
  ctr: number;
  /** Monthly searches from Keyword Pulse; null = unknown (no exact dataset row or Digispot not connected). */
  volume: number | null;
  target_position: number;
  expected_ctr: number;
  potential_clicks: number;
  score: number;
  reasons: string[];
}
export interface OpportunityScoreResponse {
  opportunities: OpportunityScoreRow[];
  total: number;
  window: string;
}
export interface CannibalizationPage {
  post_id: number | null;
  url: string;
  title: string;
  share: number;
  position: number;
  clicks: number;
  impressions: number;
  ctr: number;
}
export interface CannibalizationRow {
  query: string;
  impressions: number;
  severity: 'high' | 'medium';
  resolved: boolean;
  recommended_post_id: number | null;
  pages: CannibalizationPage[];
}
export interface CannibalizationResponse {
  queries: CannibalizationRow[];
  total: number;
}
export interface PageCannibalizationResponse {
  post_id: number;
  competes: Array<{ query: string; severity: 'high' | 'medium'; impressions: number; keeper: CannibalizationPage | null }>;
  total: number;
}

export async function getGSCOpportunityScore(limit: number = 20, window: TimePeriod = '30d'): Promise<OpportunityScoreResponse> {
  return apiJson<OpportunityScoreResponse>(`${API_PATH}/gsc/insights/opportunity-score?limit=${limit}&window=${window}`);
}
export async function getGSCCannibalization(limit: number = 50, window: TimePeriod = '30d'): Promise<CannibalizationResponse> {
  return apiJson<CannibalizationResponse>(`${API_PATH}/gsc/insights/cannibalization?limit=${limit}&window=${window}`);
}
export async function getGSCPageCannibalization(postId: number): Promise<PageCannibalizationResponse> {
  return apiJson<PageCannibalizationResponse>(`${API_PATH}/gsc/insights/cannibalization/page/${postId}`);
}

// Content decay (P3-03)
export interface DecayingPage {
  post_id: number | null;
  url: string;
  title: string;
  page_key: string;
  clicks_prev: number;
  clicks_now: number;
  impressions_prev: number;
  impressions_now: number;
  position_prev: number | null;
  position_now: number | null;
  drop_pct: number;
  last_modified: string | null;
  days: number;
  top_lost_queries: Array<{ query: string; impressions_prev: number; impressions_now: number; position_prev: number | null; position_now: number | null }>;
}
export interface DecayResponse {
  pages: DecayingPage[];
  total: number;
}
export async function getGSCDecay(limit: number = 20, window: TimePeriod = '30d'): Promise<DecayResponse> {
  return apiJson<DecayResponse>(`${API_PATH}/gsc/insights/decay?limit=${limit}&window=${window}`);
}

// Index status via URL Inspection (P3-04)
export type IndexBucket = 'indexed' | 'not_indexed' | 'excluded' | 'unknown';
export interface IndexStatusRow {
  post_id: number;
  title: string;
  url: string;
  bucket: IndexBucket;
  verdict: string;
  coverage_state: string;
  indexing_state: string;
  robots_state: string;
  page_fetch_state: string;
  google_canonical: string;
  user_canonical: string;
  canonical_mismatch: boolean;
  last_crawled_at: string | null;
  inspected_at: string;
  error: string;
}
export interface IndexStatusSummary {
  connected: boolean;
  published: number;
  inspected: number;
  not_inspected: number;
  counts: Record<IndexBucket, number>;
  quota: { used_today: number; budget: number; paused_until: string | null };
}
export async function getIndexStatusSummary(): Promise<IndexStatusSummary> {
  return apiJson<IndexStatusSummary>(`${API_PATH}/gsc/index-status/summary`);
}
export async function getIndexStatusList(bucket: IndexBucket | '' = '', page = 1, perPage = 25): Promise<{ rows: IndexStatusRow[]; total: number }> {
  return apiJson(`${API_PATH}/gsc/index-status?bucket=${bucket}&page=${page}&per_page=${perPage}`);
}
export async function getIndexStatusForPost(postId: number): Promise<{ status: IndexStatusRow | null }> {
  return apiJson(`${API_PATH}/gsc/index-status/${postId}`);
}
export async function inspectPostIndex(postId: number): Promise<{ status: IndexStatusRow }> {
  return apiJson(`${API_PATH}/gsc/index-status/inspect/${postId}`, { method: 'POST' });
}

/* ------------------------------------------------------------------
 * Google Search status (public feed) + update impact + pages report
 * ------------------------------------------------------------------ */

export type IncidentKind = 'core_update' | 'spam_update' | 'ranking_update' | 'disruption' | 'other';

export interface ImpactSide {
  from: string;
  to: string;
  days: number;
  clicks_per_day: number;
  impressions_per_day: number;
  ctr: number;
  position: number;
}

export interface IncidentImpact {
  status: 'ok' | 'too_early' | 'no_data';
  days_until?: number;
  ongoing: boolean;
  pre?: ImpactSide;
  post?: ImpactSide;
  change?: { clicks_pct: number | null; impressions_pct: number | null; ctr_pts: number; position_delta: number };
}

export interface GoogleIncident {
  id: string;
  kind: IncidentKind;
  title: string;
  service: string;
  severity: string;
  status_impact: string;
  status: string;
  summary: string;
  begin_at: string;
  end_at: string | null;
  begin_date: string;
  end_date: string | null;
  ongoing: boolean;
  url: string;
  updates: { when: string; status: string; text: string }[];
  impact?: IncidentImpact | null;
}

export interface GoogleIncidentsResponse {
  incidents: GoogleIncident[];
  active: GoogleIncident[];
  window: string;
  since: string;
  gsc_connected: boolean;
  fetch: { at?: string; status?: string; count?: number; error?: string; next_run?: number | null };
}

export interface ImpactPage {
  page_key: string;
  post_id: number | null;
  title: string;
  url: string;
  wp_matched: boolean;
  clicks_before: number;
  clicks_after: number;
  delta: number;
  position_before: number | null;
  position_after: number | null;
  score: number | null;
  grade: string | null;
  critical_issues: number | null;
}

export interface IncidentImpactResponse {
  connected: boolean;
  incident: GoogleIncident;
  impact?: IncidentImpact | null;
  pages?: { losers: ImpactPage[]; winners: ImpactPage[] };
  coverage_through?: string | null;
}

export async function getGoogleIncidents(window: TimePeriod = '90d'): Promise<GoogleIncidentsResponse> {
  return apiJson<GoogleIncidentsResponse>(`${API_PATH}/incidents?window=${window}`);
}

export async function refreshGoogleIncidents(): Promise<GoogleIncidentsResponse> {
  return apiJson<GoogleIncidentsResponse>(`${API_PATH}/incidents/refresh`, { method: 'POST' });
}

export async function getIncidentImpact(id: string): Promise<IncidentImpactResponse> {
  return apiJson<IncidentImpactResponse>(`${API_PATH}/incidents/${encodeURIComponent(id)}/impact`);
}

export type PagesInsight = 'all' | 'traffic_low_score' | 'low_ctr' | 'near_page_one';

export type PagesPerformanceOrderBy = 'clicks' | 'impressions' | 'ctr' | 'position' | 'sessions' | 'score';

export interface PagePerformanceRow {
  page_key: string;
  post_id: number | null;
  title: string;
  url: string;
  wp_matched: boolean;
  clicks: number;
  impressions: number;
  ctr: number;
  position: number;
  sessions: number | null;
  engagement_rate: number | null;
  avg_engagement_sec: number | null;
  score: number | null;
  grade: string | null;
  critical_issues: number | null;
}

export interface PagesPerformanceResponse {
  window: string;
  days: number;
  total: number;
  page: number;
  per_page: number;
  rows: PagePerformanceRow[];
  coverage_through: string | null;
  ga4_connected: boolean;
  gsc_connected: boolean;
}

export async function getPagesPerformance(params: {
  window: TimePeriod;
  orderby: PagesPerformanceOrderBy;
  order: 'asc' | 'desc';
  page: number;
  perPage: number;
  search: string;
  insight: PagesInsight;
}): Promise<PagesPerformanceResponse> {
  const q = new URLSearchParams({
    window: params.window,
    orderby: params.orderby,
    order: params.order,
    page: String(params.page),
    per_page: String(params.perPage),
    search: params.search,
    insight: params.insight,
  });
  return apiJson<PagesPerformanceResponse>(`${API_PATH}/pages-performance?${q.toString()}`);
}

/** GET /google/sync-history — paged sync job log (optionally one service). */
export function getSyncHistory<T = unknown>(params: { page: number; per_page: number; service?: string }): Promise<T> {
  const q = new URLSearchParams({ page: String(params.page), per_page: String(params.per_page) });
  if (params.service) q.set('service', params.service);
  return apiJson<T>(`/google/sync-history?${q.toString()}`);
}

/** GET /google-services/gsc/insights — the Search Console insights summary for a window. */
export function getGscSummaryInsights<T = unknown>(window: string): Promise<T> {
  return apiJson<T>(`/google-services/gsc/insights?window=${encodeURIComponent(window)}`, {}, __('Failed to fetch insights', 'digispot-ai'));
}
