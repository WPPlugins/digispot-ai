/**
 * Crawl Log API client.
 *
 * Talks to the plugin's /crawl-log/* REST routes. The backend captures verified
 * crawler traffic with a two-tier model: recent per-URL detail (hot) and a daily
 * trend series. All routes are admin-gated server-side.
 */
import { apiJson } from './getApi'

export type Verification =
  | 'pending'
  | 'claimed'
  | 'verified_google'
  | 'verified_bing'
  | 'verified_ip'
  | 'verified_asn'
  | 'verified_dns'
  | 'spoofed'

/**
 * Where a crawler IP really comes from — resolved in cron from the vendors'
 * published ranges, Team Cymru's IP-to-ASN data (RDAP fallback) and confirmed
 * reverse DNS. Null on a row until the background lookup has run.
 */
export interface IpOrigin {
  ip: string
  asn: number | null
  as_name: string
  /** Owning organisation, e.g. "Google LLC". */
  org: string
  /** ISO-3166 country of the network's registration. */
  country: string
  /** Announced prefix (or registry block). */
  network: string
  /** Forward-confirmed reverse DNS host, '' when none. */
  rdns: string
  /** The official crawler list this IP sits in, if any. */
  published_range: { id: string; label: string; operator: string } | null
  network_type: 'crawler' | 'cloud' | 'isp' | 'private' | 'unknown'
  /** Cloud/hosting provider name when the ASN is a known datacenter network. */
  hosting: string | null
  source: 'dns' | 'rdap' | 'none'
  resolved_at: string
  /** What this IP did here: only on the single-IP lookup (getIpIntel). */
  insight?: IpInsight
}

/** One IP's activity on this site. Mirrors digispot_crawl_ip_insight(). */
export interface IpInsight {
  crawl: {
    hits: number
    /** Crawlers this IP claimed to be, with the verdict, over the ~7-day detail window. */
    bots: Array<{ bot_id: string; name: string; verification: string; hits: number; first_seen: string; last_seen: string }>
    paths: Array<{ path: string; hits: number }>
  }
  /** AI-agent calls from this IP; null when the viewer is not an administrator. */
  agents: Array<{ key: string; name: string; user: string; calls: number; blocked: number; last_seen: string }> | null
  /** The block-list entry covering this IP. */
  blocked: { value: string; note: string; expires_at: number } | null
}

export interface SpoofedNetwork {
  asn: number
  org: string
  country: string
  network_type: string
  hosting: string | null
  hits: number
  ips: number
  bots: string[]
  /** Announced ranges the fake hits came from: what "Block network" blocks. */
  prefixes: string[]
}

export interface IpRangeSource {
  id: string
  operator: string
  label: string
  url: string
  docs: string
  bots: string[]
  prefixes: number
}

export interface IpRangesResponse {
  fetched_at: string | null
  sources: IpRangeSource[]
  other_bots: Array<{ name: string; method: 'dns' | 'asn' | 'none'; asn: number | null }>
}

export interface CrawlHit {
  id: number
  bot_id: string
  category: string
  path: string
  ip: string | null
  user_agent: string | null
  day: string
  hits: number
  verification: Verification
  first_seen: string
  last_seen: string
  origin?: IpOrigin | null
}

export interface CrawlListResponse {
  items: CrawlHit[]
  total: number
}

export interface TrendPoint {
  bot_id: string
  category: string
  day: string
  hits: number
  verified_hits: number
  spoofed_hits: number
}

export interface ReferralFunnel {
  crawl_ai_hits: number
  referral_hits: number
  ratio: number | null
  by_platform: Array<{ platform: string; label: string; color: string; hits: number }>
}

export interface CrawlStats {
  /** False when the Crawl Log module is switched off — nothing is being logged. */
  module_enabled?: boolean
  /** False when the Redirects module is off — the inline 301 action is hidden. */
  redirects_enabled?: boolean
  totals: { hits: number; verified: number; spoofed: number; ai_hits: number }
  by_bot: Array<{ bot_id: string; category: string; hits: number; verified: number; spoofed: number }>
  /** Display name per bot id (e.g. gptbot → GPTBot). */
  bot_names?: Record<string, string>
  funnel?: ReferralFunnel
  ranges_fetched_at: string | null
  /** Networks sending the most spoofed crawler hits (7d). */
  spoofed_networks?: SpoofedNetwork[]
  note: string
}

export interface ReferralHit {
  id: number
  platform: string
  platform_label: string
  platform_color: string
  landing_path: string
  referer_host: string | null
  search_query: string | null
  detection_method: string
  confidence: number
  day: string
  hits: number
  first_seen: string
  last_seen: string
}

export interface ReferralListResponse {
  items: ReferralHit[]
  total: number
}

/** One raw request from the tier-0 log (short window, hard row cap). */
export interface CrawlEvent {
  id: number
  bot_id: string
  category: string
  path: string
  ip: string | null
  user_agent: string | null
  status_code: number
  created_at: string
  origin?: IpOrigin | null
}

/** Crawl-budget insight over the live window — what an SEO acts on. */
export interface CrawlBudgetSummary {
  window_hours: number
  total: number
  unique_paths: number
  errors_4xx: number
  errors_5xx: number
  redirects: number
  /** Share of crawl requests that hit an error. */
  error_rate: number
  wasted_budget: Array<{ path: string; status_code: number; hits: number }>
}

export interface CrawlEventsResponse {
  items: CrawlEvent[]
  total: number
  /** How far back the raw log retains detail, for the UI to state plainly. */
  window_hours: number
  summary: CrawlBudgetSummary
  bots: Array<{ bot_id: string; hits: number }>
}

export interface ReferralTrendPoint {
  platform: string
  day: string
  hits: number
}

/** Fake crawler protection. Mirrors Digispot_Crawl_Protect::payload(). */
export interface CrawlProtect {
  mode: 'off' | 'block'
  /** IPs or CIDR ranges that are never blocked. */
  allow: string[]
  /** Blocking runs only while ok; otherwise why it is paused. */
  health: { ok: boolean; reason: '' | 'no_ranges' | 'stale_ranges' | 'proxy' | 'unconfirmed' }
  /** Fake requests from checkable crawlers in the last 7 days (what blocking turns away). */
  preview_7d: number
}

export interface CrawlSettings {
  trust_proxy: boolean
  protect: CrawlProtect
}

export interface CrawlSettingsUpdate {
  trust_proxy?: boolean
  protect?: Partial<Pick<CrawlProtect, 'mode' | 'allow'>>
}

export async function getCrawlLog(params: {
  page?: number
  per_page?: number
  bot_id?: string
  verification?: string
} = {}): Promise<CrawlListResponse> {
  const q = new URLSearchParams()
  if (params.page) q.set('page', String(params.page))
  if (params.per_page) q.set('per_page', String(params.per_page))
  if (params.bot_id) q.set('bot_id', params.bot_id)
  if (params.verification) q.set('verification', params.verification)
  return apiJson(`/crawl-log?${q.toString()}`)
}

/**
 * Raw per-request log, newest first. Unlike getCrawlLog (aggregated per
 * bot/path/day), each row here is a single request with its HTTP status.
 */
export async function getCrawlEvents(params: {
  page?: number
  per_page?: number
  bot_id?: string
  status?: number
  /** Matches URL path OR user agent. */
  search?: string
  /** Restrict to the last N hours (0 = the full retained window). */
  hours?: number
} = {}): Promise<CrawlEventsResponse> {
  const q = new URLSearchParams()
  if (params.page) q.set('page', String(params.page))
  if (params.per_page) q.set('per_page', String(params.per_page))
  if (params.bot_id) q.set('bot_id', params.bot_id)
  if (params.status) q.set('status', String(params.status))
  if (params.search) q.set('search', params.search)
  if (params.hours) q.set('hours', String(params.hours))
  return apiJson(`/crawl-log/events?${q.toString()}`)
}

export async function getCrawlTrends(days = 30): Promise<{ series: TrendPoint[] }> {
  return apiJson(`/crawl-log/trends?days=${days}`)
}

export async function getCrawlStats(): Promise<CrawlStats> {
  return apiJson(`/crawl-log/stats`)
}

export async function getReferrals(params: { page?: number; per_page?: number; platform?: string } = {}): Promise<ReferralListResponse> {
  const q = new URLSearchParams()
  if (params.page) q.set('page', String(params.page))
  if (params.per_page) q.set('per_page', String(params.per_page))
  if (params.platform) q.set('platform', params.platform)
  return apiJson(`/crawl-log/referrals?${q.toString()}`)
}

export async function getReferralTrends(days = 30): Promise<{ series: ReferralTrendPoint[]; platforms?: Record<string, { label: string; color: string }> }> {
  return apiJson(`/crawl-log/referrals/trends?days=${days}`)
}

export async function deleteCrawlHit(id: number): Promise<{ deleted: boolean }> {
  return apiJson(`/crawl-log/${id}`, { method: 'DELETE' })
}

export async function getCrawlSettings(): Promise<CrawlSettings> {
  return apiJson(`/crawl-log/settings`)
}

export async function updateCrawlSettings(s: CrawlSettingsUpdate): Promise<CrawlSettings> {
  return apiJson(`/crawl-log/settings`, { method: 'POST', body: JSON.stringify(s) })
}

/** Origin of one IP. `refresh` re-resolves instead of reading the cache. */
export async function getIpIntel(ip: string, refresh = false): Promise<IpOrigin> {
  const q = new URLSearchParams({ ip })
  if (refresh) q.set('refresh', '1')
  return apiJson(`/crawl-log/ip-intel?${q.toString()}`)
}

/** The documented crawler IP ranges the verifier checks against. */
export async function getIpRanges(): Promise<IpRangesResponse> {
  return apiJson(`/crawl-log/ip-ranges`)
}
