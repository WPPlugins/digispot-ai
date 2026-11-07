/**
 * Keyword research — paid, exact keyword data from Digispot AI (premium tier).
 *
 * Keyword Pulse (keywordPulseApi.ts) is the free, estimated layer. This client talks
 * to the plugin's /cloud/keywords/{credits,research,exact,trend} routes, which call
 * the same /api/v1/keywords endpoints the desktop Spider uses. GET routes only read
 * what this site already bought; POST routes spend the account's data credits and
 * are admin-only (`can_spend`).
 */
import { apiResponse } from './getApi'
import { __, _x, sprintf } from '@wordpress/i18n';
import type { AccessSummary } from './accessApi'
import { digispotAppUrl } from '../lib/digispotAppUrl'

export interface ExactKeyword {
  keyword: string
  /** Server keyword id — feeds the free 12-month trend. */
  id: string | null
  volume: number | null
  /** 0–100. */
  difficulty: number | null
  cpc: number | null
  cpc_low: number | null
  cpc_high: number | null
  competition_level: string | null
  competition_index: number | null
  intent: string | null
  serp_features: string[]
  /** Signed % change. */
  trend_monthly: number | null
  trend_quarterly: number | null
  trend_yearly: number | null
  stale: boolean
  fetched_at?: string | null
}

export interface ResearchData {
  seed: ExactKeyword
  related: ExactKeyword[]
  market: string
  served_from?: string
  /** Free plans get the seed only even when related keywords were asked for. */
  seed_only?: boolean
}

export type ResearchError =
  | 'NOT_CONNECTED'
  | 'NOT_STORED'
  | 'CREDITS'
  | 'PLAN'
  | 'UNAUTHORIZED'
  | 'PROVIDER'
  | 'NETWORK'
  | 'UNSUPPORTED_MARKET'
  | 'BAD_REQUEST'
  | 'NOT_FOUND'
  | 'SERVICE_UNAVAILABLE'

export interface ResearchResponse {
  connected: boolean
  ok: boolean
  cached?: boolean
  market?: string
  data?: ResearchData
  error?: ResearchError
  message?: string
  fetched_at?: string
}

export interface CreditsResponse {
  connected: boolean
  plan?: string | null
  /** Data credit pool for this billing period; null when the server does not report it yet. */
  data_credits?: { used: number; limit: number; remaining: number } | null
  can_spend: boolean
  costs: { research: number; exact: number }
  /** Markets paid research covers; absent on older servers (then every market is offered). */
  markets?: string[]
}

export const BILLING_URL = digispotAppUrl('/settings/billing', 'keyword_research')

async function call<T>(path: string, init?: { method: 'POST'; body: unknown }): Promise<T> {
  const res = await apiResponse<any>(path, {
    method: init?.method ?? 'GET',
    body: init ? JSON.stringify(init.body) : undefined,
  })
  const data = res.data
  if (res.status === 403 && init) {
    // WordPress refused the spend itself (not an admin) — surface it as a typed state.
    return { connected: true, ok: false, error: 'UNAUTHORIZED', message: __('Only site administrators can spend Digispot credits.', 'digispot-ai') } as T
  }
  if (!res.ok) throw new Error(data?.message || sprintf(_x('Request failed (%s)', '%s: status', 'digispot-ai'), res.status))
  return data as T
}

/**
 * Keyword views read connection, plan, data balance and spend rights from the shared
 * GET /access answer (useAccess), so the header pill and these views never disagree.
 * The older GET /cloud/keywords/credits route stays for external callers.
 */
export function creditsFromAccess(access: AccessSummary | null): CreditsResponse | null {
  if (!access) return null
  return {
    connected: access.account,
    plan: access.plan,
    data_credits: access.pools.data,
    can_spend: access.account && !!access.keyword_research?.can_spend,
    costs: access.keyword_research?.costs ?? { research: 11, exact: 1 },
    markets: access.keyword_research?.markets,
  }
}

/** What this site already bought for the keyword (never spends). */
export function getStoredResearch(keyword: string, market?: string): Promise<ResearchResponse> {
  const p = new URLSearchParams({ keyword })
  if (market) p.set('market', market)
  return call(`/cloud/keywords/research?${p.toString()}`)
}

/** Paid: seed metrics + related keywords (up to `costs.research` credits). */
export function runResearch(keyword: string, market?: string, refresh = false): Promise<ResearchResponse> {
  return call('/cloud/keywords/research', { method: 'POST', body: { keyword, ...(market ? { market } : {}), ...(refresh ? { refresh } : {}) } })
}

/** Stored exact metrics for these keywords, keyed by normalised keyword (never spends). */
export async function getStoredExact(keywords: string[], market?: string): Promise<Record<string, ExactKeyword>> {
  if (keywords.length === 0) return {}
  const p = new URLSearchParams({ keywords: keywords.slice(0, 100).join(',') })
  if (market) p.set('market', market)
  const res = await call<{ connected: boolean; items?: Record<string, ExactKeyword> }>(`/cloud/keywords/exact?${p.toString()}`)
  return res.connected && res.items ? res.items : {}
}

/** Paid: exact metrics for one keyword (`costs.exact` credits). */
export function runExact(keyword: string, market?: string): Promise<ResearchResponse> {
  return call('/cloud/keywords/exact', { method: 'POST', body: { keyword, ...(market ? { market } : {}) } })
}

/** 12-month volumes (free on the server, cached on the site). */
export async function getTrend(id: string): Promise<Array<{ month: string; volume: number | null }>> {
  const res = await call<{ ok: boolean; data?: { months: Array<{ month: string; volume: number | null }> } }>(`/cloud/keywords/trend/${id}`)
  return res.ok && res.data ? res.data.months : []
}

// ---- Presentation helpers -------------------------------------------------

export type DifficultyBand = { label: string; tone: 'green' | 'amber' | 'red' }

/** Keyword difficulty 0–100 → the band an SEO reads it as. */
export function difficultyBand(kd: number | null | undefined): DifficultyBand | null {
  if (kd === null || kd === undefined) return null
  if (kd < 30) return { label: __('Easy', 'digispot-ai'), tone: 'green' }
  if (kd < 50) return { label: __('Possible', 'digispot-ai'), tone: 'amber' }
  if (kd < 70) return { label: __('Hard', 'digispot-ai'), tone: 'red' }
  return { label: __('Very hard', 'digispot-ai'), tone: 'red' }
}

/** "+12%", "−8%", "—". */
export function formatTrend(pct: number | null | undefined): string {
  if (pct === null || pct === undefined) return '—'
  if (pct === 0) return '0%'
  return `${pct > 0 ? '+' : '−'}${Math.abs(Math.round(pct))}%`
}

/** "$0.40 – $3.20" or the average alone. */
export function formatCpcRange(k: Pick<ExactKeyword, 'cpc' | 'cpc_low' | 'cpc_high'>): string {
  const f = (n: number) => `$${n.toFixed(2)}`
  if (k.cpc_low && k.cpc_high && k.cpc_high > k.cpc_low) return `${f(k.cpc_low)} – ${f(k.cpc_high)}`
  return k.cpc && k.cpc > 0 ? f(k.cpc) : '—'
}

const SERP_LABELS: Record<string, string> = {
  organic: 'Organic',
  local_pack: __('Local pack', 'digispot-ai'),
  people_also_ask: __('People also ask', 'digispot-ai'),
  featured_snippet: __('Featured snippet', 'digispot-ai'),
  ai_overview: __('AI overview', 'digispot-ai'),
  video: 'Videos',
  images: 'Images',
  shopping: 'Shopping',
  paid: 'Ads',
  top_stories: __('Top stories', 'digispot-ai'),
  knowledge_graph: __('Knowledge panel', 'digispot-ai'),
  related_searches: __('Related searches', 'digispot-ai'),
}

export function serpFeatureLabel(id: string): string {
  return SERP_LABELS[id] ?? id.replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase())
}

export function intentLabel(intent: string | null | undefined): string {
  return intent ? intent.charAt(0).toUpperCase() + intent.slice(1) : '—'
}

/** UX copy for a research error; `action` tells the UI which link to offer. */
export function researchErrorCopy(error: ResearchError | undefined, message?: string): { text: string; action?: 'billing' | 'connect' } {
  switch (error) {
    case 'CREDITS':
      return { text: __('Your Digispot data credits for this month are used up.', 'digispot-ai'), action: 'billing' }
    case 'PLAN':
      return { text: __('Keyword research needs a Starter plan or higher.', 'digispot-ai'), action: 'billing' }
    case 'NOT_CONNECTED':
      return { text: __('Connect your Digispot account to use keyword research.', 'digispot-ai'), action: 'connect' }
    case 'UNAUTHORIZED':
      return { text: message || __('Your Digispot key was rejected. Reconnect in Settings → Connections.', 'digispot-ai'), action: message ? undefined : 'connect' }
    case 'PROVIDER':
      return { text: __('The keyword data provider is busy. Nothing was charged — try again in a minute.', 'digispot-ai') }
    case 'UNSUPPORTED_MARKET':
      return { text: __('Keyword research is not available for this market yet.', 'digispot-ai') }
    default:
      return { text: message || __('Keyword research is unavailable right now. Try again shortly.', 'digispot-ai') }
  }
}
