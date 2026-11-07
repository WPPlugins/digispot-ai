/**
 * Main image priority (LCP). Server: includes/performance/init.php.
 * Responses carry data only; labels live in the components (testLcp's
 * timeout and failure messages are the exception).
 */
import { __ } from '@wordpress/i18n'
import { apiCall, apiResponse, apiSend } from './getApi'

export interface LcpElement {
  type: 'image' | 'background' | 'text' | 'other'
  url: string
  selector: string
  snippet: string
  is_lazy: boolean
  has_priority: boolean
}

export interface LcpChoice {
  url: string
  attachment_id: number
  type: 'image' | 'background'
  source: 'psi' | 'manual'
  preload: boolean
  set_at: string
}

export interface LcpCandidate {
  attachment_id: number
  url: string
  thumb: string
  label: string
}

export interface LcpPayload {
  post_id: number
  chosen: LcpChoice | null
  /** Last lab LCP in seconds, when the page has been tested. */
  lcp: number | null
  element: LcpElement | null
  candidates: LcpCandidate[]
  /** Name of a plugin that already manages image loading ('' = none). */
  manager: string
  /** A post-type rule makes the featured image the main image. */
  rule: boolean
}

export interface LcpRules {
  types: { post_type: string; label: string; featured_image_is_main: boolean }[]
  manager: string
}

export function getLcp(postId: number): Promise<LcpPayload> {
  return apiCall<LcpPayload>(`/performance/lcp/${postId}`)
}

/** Set or clear; a refusal (409 managed elsewhere, 500) comes back as `{ ok: false, message }`. */
export async function setLcp(
  postId: number,
  input: { url?: string; attachment_id?: number; type?: 'image' | 'background'; source?: 'psi' | 'manual'; clear?: boolean },
): Promise<{ ok: true; message: string; state: LcpPayload } | { ok: false; message: string }> {
  const res = await apiResponse<{ message?: string; state?: LcpPayload }>(`/performance/lcp/${postId}`, {
    method: 'POST',
    body: JSON.stringify(input),
  })
  if (res.ok && res.data?.state) return { ok: true, message: res.data.message ?? '', state: res.data.state }
  return { ok: false, message: res.data?.message ?? '' }
}

export interface LcpTestResult {
  before: number | null
  after: number | null
  element: LcpElement | null
}

type LcpTestState =
  | ({ status: 'done' } & LcpTestResult)
  | { status: 'queued' | 'running' | 'none' }
  | { status: 'failed'; message?: string }

const POLL_MS = 4000
const POLL_LIMIT_MS = 3 * 60 * 1000

/**
 * PageSpeed takes 15-40 s, so the server runs the test in the background
 * and this polls until it finishes (or gives up after three minutes).
 */
export async function testLcp(postId: number): Promise<LcpTestResult> {
  const path = `/performance/lcp/${postId}/test`
  await apiSend<LcpTestState>(path, { background: true })
  const started = Date.now()
  while (Date.now() - started < POLL_LIMIT_MS) {
    await new Promise((resolve) => setTimeout(resolve, POLL_MS))
    const state = await apiCall<LcpTestState>(path)
    if (state.status === 'done') return { before: state.before, after: state.after, element: state.element }
    if (state.status === 'failed' || state.status === 'none') {
      throw new Error(('message' in state && state.message) || __('PageSpeed could not test the page. Try again in a minute.', 'digispot-ai'))
    }
  }
  throw new Error(__('PageSpeed is taking longer than usual. Try again in a few minutes.', 'digispot-ai'))
}

export function getLcpRules(): Promise<LcpRules> {
  return apiCall<LcpRules>('/performance/lcp-rules')
}

export function saveLcpRules(rules: Record<string, { featured_image_is_main: boolean }>): Promise<LcpRules> {
  return apiSend<LcpRules>('/performance/lcp-rules', rules)
}
