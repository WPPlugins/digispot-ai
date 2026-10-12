/**
 * Tracked keywords (free, from the site's own Search Console data).
 * Server: includes/keywords/init.php + class-tracked-keywords.php.
 */
import { apiCall, apiSend } from './getApi'

export type TrackedState = 'up' | 'down' | 'steady' | 'new' | 'lost' | 'not_ranking'
export type TrackedSource = 'manual' | 'focus' | 'suggested'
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
