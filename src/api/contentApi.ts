/**
 * Content tab client: stored content facts from the audit (free, local).
 * Server: includes/content/class-content-endpoint.php. Responses carry ids and
 * numbers only; every label lives in the components.
 */
import { apiJson } from './getApi'

export type Intent = 'informational' | 'commercial' | 'transactional' | 'navigational' | 'unknown'
export type ContentState = 'no_audit' | 'building' | 'ready' | 'module_off'
export type ContentFilter = 'thin_traffic' | 'thin' | 'orphan' | 'h1' | 'skipped' | 'mismatch' | 'hard_to_read'
export type InsightId = ContentFilter | 'overlap'
export type Priority = 'high' | 'medium' | 'low'
export type PriorityReason = 'critical' | 'thin_traffic' | 'thin' | 'warning' | 'h1' | 'skipped' | 'mismatch' | 'orphan'

export interface TermRow {
  term: string
  frequency: number
  pages: number
  overlap?: boolean
}

export interface ContentInsight {
  id: InsightId
  severity: Priority
  count: number
  filter: ContentFilter | ''
}

export interface ContentOverview {
  state: ContentState
  analyzed?: number
  published?: number
  with_facts?: number
  remaining?: number
  last_audit_at?: string | null
  totals?: {
    pages: number
    by_type: Record<string, number>
    words: number
    median_words: number
    thin: number
    thin_threshold: number
    no_h1: number
    multi_h1: number
    skipped: number
    no_subheadings: number
    hard_to_read: number
    mismatch: number
    /** Pages with no structural content problem: long enough, one H1, no skipped heading level, purpose matches keyword. */
    healthy?: number
  }
  /** Pages per word-count band; `min` is the band's lower bound. */
  length?: { min: number; count: number }[]
  types?: { type: string; label: string; count: number }[]
  intent?: Record<Intent, number>
  links?: { ready: boolean; orphans: number | null; scanned: number; published: number }
  gsc?: boolean
  top_terms?: Record<'1' | '2' | '3', TermRow[]>
  insights?: ContentInsight[]
}

export interface ContentPageRow {
  post_id: number
  title: string
  post_type: string
  url: string
  word_count: number
  is_thin: boolean
  h1_count: number
  heading_count: number
  skipped_levels: number
  intent: Intent
  intent_confidence: 'high' | 'medium' | 'low'
  keyword_intent: Intent | ''
  intent_mismatch: boolean
  flesch: number | null
  top_term: string | null
  inbound: number | null
  outbound: number | null
  is_orphan: boolean
  issues: { critical: number; warning: number }
  overall_score: number | null
  grade: string | null
  priority: Priority
  priority_reasons: PriorityReason[]
  last_analyzed: string | null
}

export interface ContentPagesResponse {
  state?: ContentState
  items: ContentPageRow[]
  total: number
  page: number
  per_page: number
  pages: number
  links?: { ready: boolean }
  gsc?: boolean
}

export interface ContentPagesQuery {
  page?: number
  per_page?: number
  filter?: ContentFilter | ''
  intent?: Intent | ''
  post_type?: string
  search?: string
  term?: string
  n?: 1 | 2 | 3
  orderby?: 'priority' | 'words' | 'title' | 'inbound' | 'score'
  order?: 'asc' | 'desc'
}

export interface IntentSignal {
  i: Intent
  /** role | schema | url | title | h1 | questions | cta */
  k: string
  v: string
}

export interface PageContentFacts {
  post_id: number
  ready: boolean
  state?: ContentState
  computed_at?: string
  word_count?: number
  reading_minutes?: number
  is_thin?: boolean
  thin_threshold?: number
  page_role?: string
  headings?: { h1_count: number; total: number; skipped_levels: number; empty: number }
  outline?: Array<{ l: number; t: string; skip: boolean }>
  intent?: { primary: Intent; secondary: Intent | ''; confidence: 'high' | 'medium' | 'low'; signals: IntentSignal[] }
  keyword?: { text: string; intent: Intent | '' }
  intent_mismatch?: boolean
  terms?: Record<'1' | '2' | '3', Array<{ term: string; frequency: number }>>
  links?: { outbound_internal: number | null; inbound: number | null }
  flesch?: number | null
}

function query(params: Record<string, string | number | undefined>): string {
  const q = new URLSearchParams()
  for (const [k, v] of Object.entries(params)) {
    if (v !== undefined && v !== '' && v !== null) q.set(k, String(v))
  }
  const s = q.toString()
  return s ? `?${s}` : ''
}

export function getContentOverview(): Promise<ContentOverview> {
  return apiJson<ContentOverview>('/content/overview')
}

export function getContentPages(params: ContentPagesQuery = {}): Promise<ContentPagesResponse> {
  return apiJson<ContentPagesResponse>(`/content/pages${query({ ...params })}`)
}

export function getContentTerms(params: { n?: 1 | 2 | 3; limit?: number; post_type?: string; search?: string } = {}): Promise<{ n: number; items: TermRow[]; state?: ContentState }> {
  return apiJson(`/content/terms${query({ ...params })}`)
}

export function getPageContent(postId: number): Promise<PageContentFacts> {
  return apiJson<PageContentFacts>(`/content/page/${postId}`)
}

/** Fill facts for pages audited before this update (3 pages per call). */
export function runContentBackfill(): Promise<{ processed: number; remaining: number; state?: ContentState }> {
  return apiJson('/content/backfill', { method: 'POST' })
}
