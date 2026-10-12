/**
 * Broken links (free, local; module link_health). Server: includes/links/link-health-rest.php.
 * Responses carry states and codes; every label lives in the components.
 */
import { apiCall, apiResponse, apiSend } from './getApi'

export type LinkState = 'unchecked' | 'ok' | 'redirect' | 'warning' | 'broken' | 'blocked'
export type LinkScope = '' | 'internal' | 'external'
export type LinkFixAction = 'replace' | 'unlink' | 'redirect' | 'use_final' | 'dismiss' | 'restore'

export interface LinkHealthSummary {
  unchecked: number
  ok: number
  redirect: number
  warning: number
  broken: number
  blocked: number
  total: number
  checked: number
  dismissed: number
  ready: boolean
  /** Links are still being collected from pages saved before the check was on. */
  scanning: boolean
  module_enabled: boolean
  check_external: boolean
  next_run: string | null
}

export interface LinkUrl {
  id: number
  url: string
  host: string
  is_internal: boolean
  state: LinkState
  http_code: number
  final_url: string
  redirect_count: number
  last_checked_at: string | null
  dismissed: boolean
  pages: number
}

export interface LinkUse {
  post_id: number
  title: string
  url: string
  edit_url: string
  can_edit: boolean
  anchors: string[]
}

export interface LinkUrlDetail extends LinkUrl {
  uses: LinkUse[]
  suggestions: { post_id: number; title: string; url: string }[]
}

export interface LinkUrlPage {
  items: LinkUrl[]
  total: number
  page: number
  per_page: number
}

export interface LinkFixResult {
  status: 'applied' | 'partial' | 'failed'
  message: string
  results?: { post_id: number; status: string; message: string; batch_id?: string; edit_url?: string }[]
}

export interface LinkHealthSettings {
  check_external: boolean
  excluded_hosts: string[]
}

export function getLinkHealthSummary(): Promise<LinkHealthSummary> {
  return apiCall<LinkHealthSummary>('/links/health/summary')
}

export function getLinkUrls(args: { state?: LinkState | ''; scope?: LinkScope; search?: string; page?: number; dismissed?: boolean }): Promise<LinkUrlPage> {
  const q = new URLSearchParams()
  if (args.state) q.set('state', args.state)
  if (args.scope) q.set('scope', args.scope)
  if (args.search) q.set('search', args.search)
  if (args.page && args.page > 1) q.set('page', String(args.page))
  if (args.dismissed) q.set('dismissed', '1')
  const qs = q.toString()
  return apiCall<LinkUrlPage>(`/links/health${qs ? `?${qs}` : ''}`)
}

export function getLinkUrl(id: number): Promise<LinkUrlDetail> {
  return apiCall<LinkUrlDetail>(`/links/health/${id}`)
}

export function recheckLinkUrl(id: number): Promise<LinkUrlDetail> {
  return apiSend<LinkUrlDetail>(`/links/health/${id}/recheck`)
}

/** Apply a fix; a refusal (400/409, e.g. a redirect loop) comes back as `{ ok: false, message }`. */
export async function fixLinkUrl(
  id: number,
  action: LinkFixAction,
  value = '',
  postIds: number[] = [],
): Promise<{ ok: true; result: LinkFixResult } | { ok: false; message: string }> {
  const res = await apiResponse<LinkFixResult & { message?: string }>(`/links/health/${id}/fix`, {
    method: 'POST',
    body: JSON.stringify({ action, value, post_ids: postIds }),
  })
  if (res.ok && res.data) return { ok: true, result: res.data }
  return { ok: false, message: res.data?.message ?? '' }
}

export function runLinkCheck(): Promise<{ checked: number; locked: boolean; summary: LinkHealthSummary }> {
  return apiSend('/links/health/run')
}

export function getLinkHealthSettings(): Promise<LinkHealthSettings> {
  return apiCall<LinkHealthSettings>('/links/health/settings')
}

export function saveLinkHealthSettings(input: Partial<LinkHealthSettings>): Promise<LinkHealthSettings> {
  return apiSend<LinkHealthSettings>('/links/health/settings', input)
}
