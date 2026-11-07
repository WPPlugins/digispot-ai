/**
 * Tracked keywords (free, from the site's own Search Console data).
 * Server: includes/keywords/init.php + class-tracked-keywords.php.
 */
import { apiCall, apiSend } from './getApi'

export type TrackedState = 'up' | 'down' | 'steady' | 'new' | 'lost' | 'not_ranking'
/** `starter` = Auto-suggested (picked from the site's own topics while the list was empty). */
export type TrackedSource = 'manual' | 'focus' | 'suggested' | 'starter'
export type TrackedWindow = 7 | 28
export type TrackedOrder = 'position' | 'clicks' | 'impressions' | 'change' | 'keyword'

export interface TrackedPage {
  post_id: number | null
  title: string
  url: string
}

export interface TrackedKeyword {
  id: number
  keyword: string
  source: TrackedSource
  post_id: number | null
  created_at: string
  /** Impression-weighted average position this period; null when not seen. */
  position: number | null
  previous_position: number | null
  /** position − previous_position (negative = moved up). */
  delta: number | null
  state: TrackedState
  clicks: number
  impressions: number
  clicks_previous: number
  impressions_previous: number
  /** Page that got the most impressions for it this period. */
  page?: TrackedPage | null
  /** Page the owner wants to rank for it. */
  target?: TrackedPage | null
  /** Daily position, oldest first (null = no impressions that day). */
  series?: Array<number | null>
}

export interface TrackedPeriod {
  end: string | null
  current_from: string | null
  previous_from: string | null
  previous_to: string | null
}

interface TrackedContext {
  /** Tables exist (the Google services module is on). */
  available: boolean
  gsc_connected: boolean
  cap: number
  /** May add and remove keywords (older servers omit it: treat as true). */
  can_edit?: boolean
}

export interface TrackedList extends TrackedContext {
  items: TrackedKeyword[]
  total: number
  tracked: number
  state_counts: Record<TrackedState, number>
  period: TrackedPeriod
  page: number
  per_page: number
  window: TrackedWindow
}

export interface TrackedSummary extends TrackedContext {
  tracked: number
  state_counts: Record<TrackedState, number>
  bands: { top3: number; top10: number; top20: number }
  winners: Array<TrackedKeyword & { movement: number }>
  losers: Array<TrackedKeyword & { movement: number }>
  period: TrackedPeriod
}

export interface TrackAddResult {
  added: number
  existing: number
  invalid: number
  over_cap: number
  tracked: number
  cap: number
}

export function getTrackedKeywords(params: {
  window?: TrackedWindow
  state?: TrackedState | ''
  /** Only the keywords in one Overview standing (older servers ignore it). */
  standing?: KeywordStanding | ''
  /** One lane beside the standings (1.0.3; older servers ignore it). */
  lane?: KeywordLane | ''
  search?: string
  page?: number
  per_page?: number
  orderby?: TrackedOrder
}): Promise<TrackedList> {
  const q = new URLSearchParams()
  Object.entries(params).forEach(([k, v]) => {
    if (v !== undefined && v !== '') q.set(k, String(v))
  })
  return apiCall<TrackedList>(`/keywords/tracked?${q.toString()}`)
}

export function getTrackedSummary(window: TrackedWindow = 28): Promise<TrackedSummary> {
  return apiCall<TrackedSummary>(`/keywords/tracked/summary?window=${window}`)
}

/** Where a tracked keyword stands (Keywords → Overview). Server: class-keywords-overview.php. */
export type KeywordStanding = 'top3' | 'striking' | 'has_page' | 'no_page' | 'not_checked' | 'brand' | 'noise'

export interface OverviewPage {
  post_id: number | null
  title: string
  url: string
  /** search = Google shows it; target = picked when tracking; focus = focus keyword; content = the page leads with the phrase. */
  source: 'search' | 'target' | 'focus' | 'content'
}

export interface OverviewKeyword {
  id: number
  keyword: string
  standing: KeywordStanding
  position: number | null
  /** Null when there is no Search Console data yet (unknown, not 0). */
  clicks: number | null
  impressions: number | null
  /** Monthly searches from answers already cached on this site; null = unknown. */
  searches: number | null
  page: OverviewPage | null
  /** Best-placed tracked competitor (an add-on's rank check or competitor gap); absent on older servers. */
  rival?: KeywordRival | null
}

/** Lanes beside the standings: Rivals rank, you don't · Auto-suggested. */
export type KeywordLane = 'rivals' | 'starter'

export interface KeywordRival {
  domain: string
  position: number
  url: string | null
  /** serp = seen in a rank check; gap = the competitor's stored keyword gap. */
  source: 'serp' | 'gap'
}

export interface OverviewTopPage {
  post_id: number | null
  title: string
  url: string
  keywords: number
  searches: number | null
  impressions: number | null
  clicks: number | null
  best_position: number | null
  top_keyword: string
}

export interface KeywordsOverview extends TrackedContext {
  window: TrackedWindow
  period: TrackedPeriod
  tracked: number
  search_data: boolean
  site_indexed: boolean
  volumes_known: number
  counts: Record<KeywordStanding, number>
  ids: Record<KeywordStanding, number[]>
  opportunities: OverviewKeyword[]
  pages: OverviewTopPage[]
  /** 1.0.3 (absent on older servers): lane counts and ids. */
  lanes?: Record<KeywordLane, number>
  lane_ids?: Record<KeywordLane, number[]>
  /** An add-on reports where competitors rank. */
  rivals_known?: boolean
}

export function getKeywordsOverview(window: TrackedWindow = 28): Promise<KeywordsOverview> {
  return apiCall<KeywordsOverview>(`/keywords/overview?window=${window}`)
}

/** Just id + keyword of everything tracked (for "Tracked" markers on other screens). */
export function getTrackedKeywordNames(): Promise<TrackedContext & { items: Array<{ id: number; keyword: string }> }> {
  return apiCall(`/keywords/tracked?fields=keyword`)
}

export function trackKeywords(keywords: string[], opts: { postId?: number; source?: TrackedSource } = {}): Promise<TrackAddResult> {
  return apiSend<TrackAddResult>('/keywords/tracked', {
    keywords,
    post_id: opts.postId ?? 0,
    source: opts.source ?? 'manual',
  })
}

export function trackFocusKeywords(): Promise<TrackAddResult> {
  return apiSend<TrackAddResult>('/keywords/tracked/from-focus')
}

export function untrackKeyword(id: number): Promise<{ deleted: boolean }> {
  return apiSend(`/keywords/tracked/${id}`, undefined, 'DELETE')
}

/** Same rule as the server: lowercase, single spaces, trimmed. */
export function normalizeTracked(keyword: string): string {
  return keyword.toLowerCase().replace(/\s+/g, ' ').trim().slice(0, 191)
}

/** A keyword a tracked competitor ranks for (Potential › Rivals' keywords). */
export interface RivalKeyword extends KeywordRival {
  keyword: string
  volume: number | null
  intent: string | null
}

/** `provided` false = no add-on reports competitors' keywords (free alone). */
export function getRivalKeywords(): Promise<{ provided: boolean; rows: RivalKeyword[]; total: number }> {
  return apiCall('/keywords/potential/rivals')
}

export type StarterStatus = 'ok' | 'partial' | 'not-connected' | 'unsupported-market' | 'no-seeds' | 'empty' | 'skipped'

export interface StarterState {
  ran: boolean
  at: string | null
  status: StarterStatus | null
  saved: number
  /** Auto-suggested keywords in the list now. */
  count: number
  market: string | null
  /** Not picked yet, the list is (nearly) empty and a Digispot account is connected. */
  eligible: boolean
}

export function getStarterState(): Promise<StarterState> {
  return apiCall<StarterState>('/keywords/starter')
}

export function runStarter(): Promise<StarterState & { status: StarterStatus; saved: number }> {
  return apiSend('/keywords/starter')
}

export function removeStarter(): Promise<{ removed: number; kept: number }> {
  return apiSend('/keywords/starter', undefined, 'DELETE')
}
