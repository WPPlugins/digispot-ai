/**
 * SEO audit queue stats — used to show "Analyzing your site…" progress while the
 * one-time post-activation backfill (or a manual Run Site Audit) drains.
 */
import { getAPIBase, getDefaultHeaders } from './apiConfig'
import { throwApiError } from './apiErrors'

export interface QueueStats {
  pending: number
  processing: number
  completed: number
  failed: number
  total: number
}

export interface ProcessedPage {
  post_id: number
  post_title: string
  score: number
  success: boolean
}

export interface RecentCompleted {
  post_id: number
  post_title: string
  score: number
}

export interface BatchResult {
  processed: ProcessedPage[]
  stats: QueueStats
  recent_completed: RecentCompleted[]
}

/** Normalize the server's queue/stats payload to a stable shape. */
export async function getQueueStats(): Promise<QueueStats> {
  const res = await fetch(`${getAPIBase()}/seo-audit/queue/stats`, { headers: getDefaultHeaders() })
  if (!res.ok) await throwApiError(res, 'audit-queue')
  const d = await res.json()
  const n = (v: unknown) => (typeof v === 'number' ? v : Number(v) || 0)
  return {
    pending: n(d?.pending),
    processing: n(d?.processing),
    completed: n(d?.completed),
    failed: n(d?.failed),
    total: n(d?.total ?? (n(d?.pending) + n(d?.processing) + n(d?.completed) + n(d?.failed))),
  }
}

/**
 * Process a small batch of queued pages synchronously via REST.
 *
 * Each call processes up to 3 pages on the server and returns:
 * - The pages just processed (with titles and scores)
 * - Updated queue stats
 * - All recently completed pages (for the scrolling list)
 *
 * This is the primary mechanism for driving audit progress — the frontend
 * polls this endpoint every 3 seconds while the audit is active, so progress
 * moves immediately even on localhost where WP-Cron fails.
 */
export async function processBatch(): Promise<BatchResult> {
  const res = await fetch(`${getAPIBase()}/seo-audit/queue/process-batch`, {
    method: 'POST',
    headers: getDefaultHeaders(),
  })
  if (!res.ok) await throwApiError(res, 'audit-queue')
  const d = await res.json()
  const n = (v: unknown) => (typeof v === 'number' ? v : Number(v) || 0)
  return {
    processed: Array.isArray(d?.processed)
      ? d.processed.map((p: any) => ({
          post_id: n(p?.post_id),
          post_title: String(p?.post_title ?? ''),
          score: n(p?.score),
          success: !!p?.success,
        }))
      : [],
    stats: {
      pending: n(d?.stats?.pending),
      processing: n(d?.stats?.processing),
      completed: n(d?.stats?.completed),
      failed: n(d?.stats?.failed),
      total: n(d?.stats?.total),
    },
    recent_completed: Array.isArray(d?.recent_completed)
      ? d.recent_completed.map((p: any) => ({
          post_id: n(p?.post_id),
          post_title: String(p?.post_title ?? ''),
          score: n(p?.score),
        }))
      : [],
  }
}

/** Queue a single page for re-analysis after an SEO fix is applied. */
export async function triggerPageAudit(postId: number): Promise<void> {
  const res = await fetch(`${getAPIBase()}/seo-audit/trigger/${postId}`, {
    method: 'POST',
    headers: getDefaultHeaders(),
  })
  if (!res.ok) await throwApiError(res, 'audit-queue')
}
