/**
 * Crawl Log API client.
 *
 * Talks to the plugin's /crawl-log/* REST routes. The backend captures verified
 * crawler traffic with a two-tier model: recent per-URL detail (hot) and a daily
 * trend series. All routes are admin-gated server-side.
 */
import { getAPIBase, getDefaultHeaders } from './apiConfig'

export type Verification =
  | 'pending'
  | 'claimed'
  | 'verified_google'
  | 'verified_bing'
  | 'verified_dns'
  | 'spoofed'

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
  funnel?: ReferralFunnel
  ranges_fetched_at: string | null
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

export interface CrawlSettings {
  trust_proxy: boolean
}

const base = () => getAPIBase()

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
  const res = await fetch(`${base()}/crawl-log?${q.toString()}`, { headers: getDefaultHeaders() })
  if (!res.ok) throw new Error(`status ${res.status}`)
  return res.json()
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
  const res = await fetch(`${base()}/crawl-log/events?${q.toString()}`, { headers: getDefaultHeaders() })
  if (!res.ok) throw new Error(`status ${res.status}`)
  return res.json()
}

export async function getCrawlTrends(days = 30): Promise<{ series: TrendPoint[] }> {
  const res = await fetch(`${base()}/crawl-log/trends?days=${days}`, { headers: getDefaultHeaders() })
  if (!res.ok) throw new Error(`status ${res.status}`)
  return res.json()
}

export async function getCrawlStats(): Promise<CrawlStats> {
  const res = await fetch(`${base()}/crawl-log/stats`, { headers: getDefaultHeaders() })
  if (!res.ok) throw new Error(`status ${res.status}`)
  return res.json()
}

export async function getReferrals(params: { page?: number; per_page?: number; platform?: string } = {}): Promise<ReferralListResponse> {
  const q = new URLSearchParams()
  if (params.page) q.set('page', String(params.page))
  if (params.per_page) q.set('per_page', String(params.per_page))
  if (params.platform) q.set('platform', params.platform)
  const res = await fetch(`${base()}/crawl-log/referrals?${q.toString()}`, { headers: getDefaultHeaders() })
  if (!res.ok) throw new Error(`status ${res.status}`)
  return res.json()
}

export async function getReferralTrends(days = 30): Promise<{ series: ReferralTrendPoint[] }> {
  const res = await fetch(`${base()}/crawl-log/referrals/trends?days=${days}`, { headers: getDefaultHeaders() })
  if (!res.ok) throw new Error(`status ${res.status}`)
  return res.json()
}

export async function deleteCrawlHit(id: number): Promise<{ deleted: boolean }> {
  const res = await fetch(`${base()}/crawl-log/${id}`, {
    method: 'DELETE',
    headers: getDefaultHeaders(),
  })
  if (!res.ok) throw new Error(`status ${res.status}`)
  return res.json()
}

export async function getCrawlSettings(): Promise<CrawlSettings> {
  const res = await fetch(`${base()}/crawl-log/settings`, { headers: getDefaultHeaders() })
  if (!res.ok) throw new Error(`status ${res.status}`)
  return res.json()
}

export async function updateCrawlSettings(s: CrawlSettings): Promise<CrawlSettings> {
  const res = await fetch(`${base()}/crawl-log/settings`, {
    method: 'POST',
    headers: getDefaultHeaders(),
    body: JSON.stringify(s),
  })
  if (!res.ok) throw new Error(`status ${res.status}`)
  return res.json()
}
