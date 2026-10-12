/**
 * Internal link suggestions (free, local). Server: includes/links/init.php.
 * Responses carry ids, text and reason codes; every label lives in the components.
 */
import { apiCall, apiResponse, apiSend } from './getApi'

export type LinkDirection = 'outbound' | 'inbound'
export type LinkReason = 'focus_keyword' | 'ranks_for_query' | 'title'
export type LinkListState = 'ready' | 'mapping' | 'not_published'

export interface LinkSuggestion {
  source_id: number
  target_id: number
  /** The other page: the target on "Link from this page", the source on "Get links from". */
  title: string
  url: string
  anchor: string
  sentence: string
  /** Character offset of the anchor in the sentence. */
  anchor_start: number
  reason: LinkReason
  orphan: boolean
  score: number
  /** This user may change the source page (Insert / Dismiss). */
  can_edit?: boolean
}

export interface LinkSuggestionList {
  state: LinkListState
  direction: LinkDirection
  has_gsc: boolean
  rows: LinkSuggestion[]
  /** Auto-link rules module on (older servers omit it). */
  auto_links?: boolean
}

export interface ApplyLinkResult {
  status: 'applied' | 'unsupported'
  message: string
  batch_id?: string
  url?: string
  edit_url?: string
}

export function getLinkSuggestions(postId: number, direction: LinkDirection, refresh = false): Promise<LinkSuggestionList> {
  return apiCall<LinkSuggestionList>(`/links/suggestions/${postId}?direction=${direction}${refresh ? '&refresh=1' : ''}`)
}

/**
 * Insert a suggested link. A 409 (`text_changed` / `already_linked`) comes back as
 * `{ conflict }` so the list can refresh instead of showing a hard error.
 */
export async function applyLinkSuggestion(
  row: Pick<LinkSuggestion, 'source_id' | 'target_id' | 'anchor' | 'sentence'>,
): Promise<{ ok: true; result: ApplyLinkResult } | { ok: false; conflict: boolean; message: string }> {
  const res = await apiResponse<ApplyLinkResult & { code?: string; message?: string }>('/links/suggestions/apply', {
    method: 'POST',
    body: JSON.stringify(row),
  })
  if (res.ok && res.data) return { ok: true, result: res.data }
  return { ok: false, conflict: res.status === 409, message: res.data?.message ?? '' }
}

export function dismissLinkSuggestion(sourceId: number, targetId: number): Promise<{ dismissed: number[] }> {
  return apiSend('/links/suggestions/dismiss', { source_id: sourceId, target_id: targetId })
}

/* ------------------------------------------------------------------ */
/* Auto-link rules (module auto_links)                                 */
/* ------------------------------------------------------------------ */

export interface AutoLinkRule {
  id: number
  phrase: string
  target_post_id: number | null
  target_url: string
  target_title: string
  /** Target page deleted or unpublished: the rule is skipped. */
  target_missing: boolean
  match_case: boolean
  max_per_page: number
  status: 'active' | 'paused'
  created_at: string
}

export interface AutoLinkRules {
  module_enabled: boolean
  limits: { per_page: number; per_target: number; per_paragraph: number }
  rules: AutoLinkRule[]
}

export interface LinkTarget {
  id: number
  title: string
  url: string
}

export type AutoLinkRuleInput = Partial<Pick<AutoLinkRule, 'phrase' | 'target_post_id' | 'target_url' | 'match_case' | 'max_per_page' | 'status'>>

export function getAutoLinkRules(): Promise<AutoLinkRules> {
  return apiCall<AutoLinkRules>('/links/rules')
}

export function saveAutoLinkRule(input: AutoLinkRuleInput, id?: number): Promise<AutoLinkRule> {
  return id ? apiSend<AutoLinkRule>(`/links/rules/${id}`, input, 'PUT') : apiSend<AutoLinkRule>('/links/rules', input)
}

export function deleteAutoLinkRule(id: number): Promise<{ deleted: boolean }> {
  return apiSend(`/links/rules/${id}`, undefined, 'DELETE')
}

export function searchLinkTargets(search: string): Promise<LinkTarget[]> {
  return apiCall<LinkTarget[]>(`/links/targets?search=${encodeURIComponent(search)}`)
}
