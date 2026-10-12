/**
 * SEO audit queue stats — used to show "Analyzing your site…" progress while the
 * one-time post-activation backfill (or a manual Run Site Audit) drains.
 */
import { apiJson, apiSend } from './getApi'
import { statusToUserMessage } from './apiErrors'

const queueError = (status: number) => statusToUserMessage(status, 'audit-queue')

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
  const d = await apiJson<any>('/seo-audit/queue/stats', {}, queueError)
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
  const d = await apiSend<any>('/seo-audit/queue/process-batch', undefined, 'POST', queueError)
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
  await apiSend(`/seo-audit/trigger/${postId}`, undefined, 'POST', queueError)
}

/**
 * Stop a running audit: pages still waiting are dropped, pages being audited
 * finish, and every result so far is kept. Returns the updated queue stats.
 */
export async function cancelSiteAudit(): Promise<{ cancelled: number; stats: QueueStats }> {
  const d = await apiSend<{ cancelled?: unknown; stats?: Partial<Record<keyof QueueStats, unknown>> }>('/seo-audit/queue/cancel', undefined, 'POST', queueError)
  const n = (v: unknown) => (typeof v === 'number' ? v : Number(v) || 0)
  return {
    cancelled: n(d?.cancelled),
    stats: {
      pending: n(d?.stats?.pending),
      processing: n(d?.stats?.processing),
      completed: n(d?.stats?.completed),
      failed: n(d?.stats?.failed),
      total: n(d?.stats?.total),
    },
  }
}

/** Queue every page for a site-wide audit; returns how many pages were queued. */
export async function triggerSiteAudit(): Promise<{ queued: number }> {
  const d = await apiSend<any>('/seo-audit/trigger-site', undefined, 'POST', (status) => statusToUserMessage(status, 'seo-audit'))
  return { queued: Number(d?.queued_count) || 0 }
}
