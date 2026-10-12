/**
 * Keyword Pulse — free keyword demand (volume, CPC in USD, competition, clusters).
 *
 * Talks to the plugin's own /cloud/keywords/* routes, which proxy the Digispot
 * server's snapshot dataset through the stored account token and cache every
 * answer on the site. Lookups cost no credits but count against the account's
 * daily allowance (shared with the Chrome extension; Free: 300 a day).
 * Formatting and normalisation match chrome-seo-plugin's keywordPulseLogic.ts.
 */
import { apiJson, apiSend } from './getApi'
import { __, _x } from '@wordpress/i18n';

export type VolumeStatus = 'OK' | 'UNDER_100' | 'NO_DATA'
export type KeywordIntent = 'navigational' | 'informational' | 'commercial' | 'transactional'
export type SimilarRelation = 'family' | 'topic' | 'spelling'

export interface KeywordMetrics {
  keyword: string
  industry: string | null
  department: string | null
  searchVolume: number | null
  volumeStatus: VolumeStatus
  cpc: number | null
  competition: number | null
  intent: KeywordIntent | null
  topic: string | null
  city: string | null
  service: string | null
}

export interface KeywordLookupData {
  keyword: string
  market: string
  match: { type: 'exact' | 'closest'; metrics: KeywordMetrics }
  similar: Array<{ metrics: KeywordMetrics; relation: SimilarRelation; score: number }>
  cluster: { topic: string; keywords: number; volume: number } | null
  datasetVersion: string
  asOf: string
  cpcCurrency: string
  precision: string
}

/** Flat payload from the plugin; branch on `connected`, then `ok`. */
export interface KeywordLookupResponse {
  connected: boolean
  ok: boolean
  cached?: boolean
  market?: string
  data?: KeywordLookupData
  /** Server error code: NOT_FOUND | QUOTA_EXCEEDED | BAD_REQUEST | UNSUPPORTED_MARKET | SERVICE_UNAVAILABLE | NOT_CONNECTED | UNAUTHORIZED */
  error?: string
  message?: string
  status?: number
}

export interface KeywordBatchItem {
  keyword: string
  found: boolean
  metrics: KeywordMetrics | null
  /** The server's closest measured stand-in for a miss. */
  closest?: KeywordMetrics | null
}

export interface KeywordBatchResponse {
  connected: boolean
  ok: boolean
  market?: string
  items: KeywordBatchItem[]
  /** Lookups the server charged for this call (keywords not cached on the site). */
  charged?: number
  error?: string
  message?: string
}

export interface KeywordMarket {
  market: string
  keywords: number
  dataset_version: string
  as_of: string
  cpc_currency: string
}

export type MarketSource = 'override' | 'schema' | 'lang' | 'tld' | 'phone' | 'title' | 'default'

export interface KeywordQuota {
  used: number
  limit: number
  remaining: number
}

export interface KeywordMarketsResponse {
  connected: boolean
  market: string
  markets: KeywordMarket[]
  /** Why this market: saved choice, Local SEO country, locale, domain, phone, site title, default. */
  source?: MarketSource
  /** True when nothing pointed at a covered market — show the switcher prominently. */
  guessed?: boolean
  /** ISO code of an uncovered country the site points at ('' when none). */
  unsupported?: string
  market_label?: string
  /** Daily lookups for the account (shared with the Chrome extension); null when unknown. */
  quota?: KeywordQuota | null
  cooling_down?: boolean
}

// ---- Per-page demand ------------------------------------------------------

export type DemandSource = 'focus' | 'secondary' | 'gsc' | 'title' | 'h1' | 'slug' | 'trigram' | 'bigram' | 'phrase'

export interface DemandTerm {
  keyword: string
  source: DemandSource
  volume: number | null
  volume_status: VolumeStatus
  cpc: number | null
  competition: number | null
  on_page: { title: boolean; h1: boolean; slug: boolean; body: boolean }
  /** Search Console numbers when this is a real query for the page. */
  gsc: { impressions: number; clicks: number; position: number | null } | null
  /** Contains the site's own name — listed, never the headline. */
  brand?: boolean
  /** Stand-in: the page phrase this measured term is the closest searched form of. */
  closest_to?: string
  /** The page's own wording when it differs from the searched spelling. */
  page_form?: string
}

export type DemandInsightKind = 'top-term' | 'title-gap' | 'vocabulary-gap' | 'focus-gap' | 'set-focus' | 'no-demand'

export interface DemandInsight {
  kind: DemandInsightKind
  text: string
  keyword?: string
}

export type PageDemandStatus = 'pending' | 'ok' | 'stale' | 'error' | 'unsupported'

export interface PageDemand {
  connected: boolean
  post_id: number
  status: PageDemandStatus
  /** QUOTA_EXCEEDED etc. when the last lookup failed (older result may still show). */
  error: string
  market: string
  market_label: string
  market_guessed: boolean
  unsupported: string
  cooling_down: boolean
  computed_now: boolean
  computed_at: string | null
  focus_keyword: string
  terms: DemandTerm[]
  stand_ins: DemandTerm[]
  unmatched: string[]
  insights: DemandInsight[]
  message?: string
}

export interface PageDemandRow {
  post_id: number
  title: string
  url: string
  slug: string
  post_type: string
  status: PageDemandStatus
  market: string
  top_keyword: string
  top_volume: number | null
  top_cpc: number | null
  measured_count: number
  title_gap: boolean
  focus_gap: boolean
  computed_at: string | null
}

export type PageDemandFilter = 'all' | 'title_gap' | 'focus_gap' | 'no_demand' | 'with_demand' | 'pending'
export type PageDemandOrder = 'volume' | 'cpc' | 'title' | 'updated'

export interface PageDemandList {
  connected: boolean
  cooling_down: boolean
  rows: PageDemandRow[]
  total: number
  coverage: { computed: number; pages: number }
}

export interface SiteKeywordPage {
  post_id: number
  title: string
  url: string
  is_top: boolean
  /** Why the page is listed when it is not the headline: it targets (focus/secondary) or ranks for (gsc) it. */
  source: DemandSource
  in_title: boolean
  gsc: DemandTerm['gsc']
}

export interface SiteKeyword {
  keyword: string
  volume: number
  cpc: number | null
  competition: number | null
  pages: SiteKeywordPage[]
  top_pages: number
  /** Headline term of two or more pages: they compete for the same search. */
  cannibalized: boolean
}

export interface SiteKeywordMap {
  connected: boolean
  keywords: SiteKeyword[]
  total: number
  cannibalized: number
}

export const KEYWORD_BATCH_MAX = 20


function postJson<T>(path: string, body: unknown): Promise<T> {
  return apiSend<T>(path, body)
}

export function getKeywordMarkets(): Promise<KeywordMarketsResponse> {
  return apiJson('/cloud/keywords/markets')
}

export function setKeywordMarket(market: string): Promise<KeywordMarketsResponse> {
  return postJson('/cloud/keywords/market', { market })
}

export function lookupKeyword(keyword: string, market?: string): Promise<KeywordLookupResponse> {
  return postJson('/cloud/keywords/lookup', market ? { keyword, market } : { keyword })
}

export function batchKeywordMetrics(keywords: string[], market?: string): Promise<KeywordBatchResponse> {
  return postJson('/cloud/keywords/batch', market ? { keywords, market } : { keywords })
}

function getJson<T>(path: string): Promise<T> {
  return apiJson<T>(path)
}

/** One page's searched keywords. Looks them up when the page has none yet (or changed). */
export function getPageDemand(postId: number, refresh = false): Promise<PageDemand> {
  return getJson(`/cloud/keywords/page/${postId}${refresh ? '?refresh=1' : ''}`)
}

/** Stored demand rows: by ids (Pages column) or paged/sorted/filtered (Your pages). */
export function getPageDemandList(query: {
  ids?: number[]
  page?: number
  perPage?: number
  orderby?: PageDemandOrder
  filter?: PageDemandFilter
}): Promise<PageDemandList> {
  const p = new URLSearchParams()
  if (query.ids?.length) p.set('ids', query.ids.join(','))
  if (query.page) p.set('page', String(query.page))
  if (query.perPage) p.set('per_page', String(query.perPage))
  if (query.orderby) p.set('orderby', query.orderby)
  if (query.filter) p.set('filter', query.filter)
  return getJson(`/cloud/keywords/pages?${p.toString()}`)
}

export function getSiteKeywordMap(): Promise<SiteKeywordMap> {
  return getJson('/cloud/keywords/site-map')
}

// ---- Presentation helpers (shared by the page, chips and tables) ----------

/** The plugin's and the extension's normaliser: lower-case, quotes dropped, punctuation (other than & -) to spaces. */
export function normalizeKeyword(keyword: string): string {
  return keyword
    .toLowerCase()
    .replace(/[“”"'’`]/g, '')
    .replace(/[^\p{L}\p{N}&\s-]/gu, ' ')
    .replace(/\s+/g, ' ')
    .trim()
}

const VOLUME_FORMAT = new Intl.NumberFormat('en-US')

/** "33,000", "<100" or "—" — full numbers; the surfaces already say they are monthly estimates. */
export function formatVolume(metrics: Pick<KeywordMetrics, 'searchVolume' | 'volumeStatus'> | null | undefined): string {
  if (!metrics) return '—'
  if (metrics.volumeStatus === 'UNDER_100') return '<100'
  const n = metrics.searchVolume
  if (n === null || n === undefined || Number.isNaN(n) || metrics.volumeStatus === 'NO_DATA') return '—'
  return VOLUME_FORMAT.format(Math.round(n))
}

/** Volume from a demand term / row (snake_case payloads). */
export function formatTermVolume(volume: number | null | undefined, status: VolumeStatus = 'OK'): string {
  return formatVolume({ searchVolume: volume ?? null, volumeStatus: status })
}

/** Cost per click in USD (the dataset's currency); '—' when unknown or zero. */
export function formatCpc(cpc: number | null | undefined, currency = 'USD'): string {
  if (cpc === null || cpc === undefined || !(cpc > 0)) return '—'
  const symbol = currency === 'USD' ? '$' : `${currency} `
  return `${symbol}${cpc.toFixed(2)}`
}

/** Where a term appears, in words: "Title, H1" or "Not used". */
export function onPageLabel(on: DemandTerm['on_page']): string {
  return [on.title && 'Title', on.h1 && 'H1', on.slug && 'URL', on.body && 'Body'].filter(Boolean).join(', ') || __('Not used', 'digispot-ai')
}

export const DEMAND_SOURCE_LABEL: Record<DemandSource, string> = {
  focus: __('Focus keyword', 'digispot-ai'),
  secondary: __('Secondary keyword', 'digispot-ai'),
  gsc: __('Search Console', 'digispot-ai'),
  title: __('Title', 'digispot-ai'),
  h1: 'H1',
  slug: 'URL',
  trigram: 'Content',
  bigram: 'Content',
  phrase: 'Content',
}

/** UX copy for a lookup error code. */
export function demandErrorMessage(error: string | null | undefined): string {
  switch (error) {
    case 'QUOTA_EXCEEDED':
    case 'RATE_LIMITED':
      return __('Daily keyword lookups are used up — they reset at 00:00 UTC. Higher Digispot plans get more.', 'digispot-ai')
    case 'UNAUTHORIZED':
      return __('Your Digispot key is no longer valid. Reconnect in Settings → Connections.', 'digispot-ai')
    case 'UNSUPPORTED_MARKET':
      return __('Search demand is not available for this market yet.', 'digispot-ai')
    default:
      return __('Search demand is unavailable right now. Try again shortly.', 'digispot-ai')
  }
}

export type CompetitionBand = { label: string; tone: 'green' | 'amber' | 'red' }

export function competitionBand(competition: number | null | undefined): CompetitionBand | null {
  if (competition === null || competition === undefined) return null
  if (competition < 0.34) return { label: __('Low', 'digispot-ai'), tone: 'green' }
  if (competition < 0.67) return { label: __('Medium', 'digispot-ai'), tone: 'amber' }
  return { label: __('High', 'digispot-ai'), tone: 'red' }
}

export function intentLabel(intent: KeywordIntent | null | undefined): string {
  if (!intent) return '—'
  return intent.charAt(0).toUpperCase() + intent.slice(1)
}

export const INTENT_TONE: Record<KeywordIntent, string> = {
  informational: 'bg-sky-50 text-sky-700 border-sky-200',
  commercial: 'bg-violet-50 text-violet-700 border-violet-200',
  transactional: 'bg-emerald-50 text-emerald-700 border-emerald-200',
  navigational: 'bg-gray-100 text-gray-600 border-gray-200',
}

export const RELATION_LABEL: Record<SimilarRelation, string> = {
  family: __('Same family', 'digispot-ai'),
  topic: __('Same topic', 'digispot-ai'),
  spelling: __('Similar spelling', 'digispot-ai'),
}
