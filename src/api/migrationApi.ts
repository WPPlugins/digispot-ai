/**
 * Imports from other SEO plugins (Yoast, Rank Math, All in One SEO, SEOPress,
 * Redirection). The server detects sources by stored data, keeps the run's
 * cursor and totals, and never changes the source plugin's data.
 *
 * Every reader tolerates payloads without the newer fields (an older server
 * during a partial update returns only { success, processed, message }).
 */
import { apiResponse } from './getApi'
import { __ } from '@wordpress/i18n';

export type MigrationSourceId = 'yoast' | 'rankmath' | 'aioseo' | 'seopress' | 'redirection'
export type MigrationTask = 'start' | 'settings' | 'postmeta' | 'redirects' | 'finish'
export type MigrationDataKind = 'settings' | 'postmeta' | 'redirects'
/** keep = fill only empty Digispot fields; overwrite = replace them with the old plugin's values. */
export type ImportMode = 'keep' | 'overwrite'

export interface FieldCount {
  written: number
  skipped_existing: number
  /** Of `written`: Digispot values replaced (overwrite mode). */
  replaced: number
}

export interface ImportTotals {
  processed_posts: number
  processed_redirects: number
  fields: Record<string, FieldCount>
  skipped: Record<string, number>
  not_imported: Record<string, number>
  errors: { count: number; sample: { id: number; message: string }[] }
}

export interface MigrationProgress {
  /** undone = the run's changes were all undone; the source reads as not imported. */
  status: 'running' | 'done' | 'failed' | 'undone'
  session_id: string | null
  mode: ImportMode
  task: MigrationTask | null
  task_done: boolean
  after_id: number
  totals: ImportTotals
  started_at: number
  updated_at: number
  finished_at: number | null
  error: string | null
}

export interface MigrationSource {
  id: MigrationSourceId | string
  label: string
  active: boolean
  has_data: boolean
  supports: MigrationDataKind[]
  counts: { posts: number; redirects: number; redirects_total: number; settings: boolean }
  source_note: string | null
  progress: MigrationProgress | null
  /** The source plugin's data changed after the last finished import. */
  changed_since_import: boolean
}

export interface MigrationSourcesResponse {
  /** Name of the other SEO plugin printing the SEO tags, if any. */
  head_owner: string | null
  /** Its importer id, when Digispot can import from it. */
  head_owner_source: string | null
  sources: MigrationSource[]
}

export interface MigrationBatchResult {
  success: boolean
  processed: number
  message?: string
  task?: MigrationTask
  next_after_id?: number
  done?: boolean
  progress?: MigrationProgress
}

export class MigrationApiError extends Error {}

const n = (v: unknown) => (typeof v === 'number' ? v : Number(v) || 0)
const rec = <T,>(v: unknown, map: (x: unknown) => T): Record<string, T> => {
  const out: Record<string, T> = {}
  if (v && typeof v === 'object' && !Array.isArray(v)) {
    for (const [k, val] of Object.entries(v as Record<string, unknown>)) out[k] = map(val)
  }
  return out
}

export function emptyTotals(): ImportTotals {
  return {
    processed_posts: 0,
    processed_redirects: 0,
    fields: {},
    skipped: {},
    not_imported: {},
    errors: { count: 0, sample: [] },
  }
}

export interface LeftBehindCount {
  /** Redirect rules skipped (conditional rules Digispot doesn't support, past the regex cap…). */
  redirects: number
  /** Everything else left behind (schema blocks, primary categories…). */
  other: number
}

/**
 * Rules/fields left behind: gone the moment the source plugin is switched
 * off, so the SwitchOff confirm step should say so.
 */
export function leftBehindCount(totals: ImportTotals): LeftBehindCount {
  return {
    redirects: Object.values(totals.skipped).reduce((sum, n) => sum + n, 0),
    other: Object.values(totals.not_imported).reduce((sum, n) => sum + n, 0),
  }
}

function normalizeTotals(raw: any): ImportTotals {
  if (!raw || typeof raw !== 'object') return emptyTotals()
  return {
    processed_posts: n(raw.processed_posts),
    processed_redirects: n(raw.processed_redirects),
    fields: rec(raw.fields, (c: any) => ({ written: n(c?.written), skipped_existing: n(c?.skipped_existing), replaced: n(c?.replaced) })),
    skipped: rec(raw.skipped, n),
    not_imported: rec(raw.not_imported, n),
    errors: {
      count: n(raw.errors?.count),
      sample: Array.isArray(raw.errors?.sample)
        ? raw.errors.sample.map((s: any) => ({ id: n(s?.id), message: String(s?.message ?? '') }))
        : [],
    },
  }
}

export function normalizeProgress(raw: any): MigrationProgress | null {
  if (!raw || typeof raw !== 'object' || !raw.status) return null
  return {
    status: raw.status,
    session_id: raw.session_id ? String(raw.session_id) : null,
    mode: raw.mode === 'overwrite' ? 'overwrite' : 'keep',
    task: raw.task ?? null,
    task_done: !!raw.task_done,
    after_id: n(raw.after_id),
    totals: normalizeTotals(raw.totals),
    started_at: n(raw.started_at),
    updated_at: n(raw.updated_at),
    finished_at: raw.finished_at ? n(raw.finished_at) : null,
    error: raw.error ? String(raw.error) : null,
  }
}

export function normalizeSource(raw: any): MigrationSource {
  return {
    id: String(raw?.id ?? ''),
    label: String(raw?.label ?? raw?.id ?? ''),
    active: !!raw?.active,
    has_data: !!raw?.has_data,
    supports: Array.isArray(raw?.supports) ? raw.supports : ['settings', 'postmeta', 'redirects'],
    counts: {
      posts: n(raw?.counts?.posts),
      redirects: n(raw?.counts?.redirects),
      redirects_total: n(raw?.counts?.redirects_total ?? raw?.counts?.redirects),
      settings: !!raw?.counts?.settings,
    },
    source_note: raw?.source_note ? String(raw.source_note) : null,
    progress: normalizeProgress(raw?.progress),
    changed_since_import: !!raw?.changed_since_import,
  }
}

/** A request that throws MigrationApiError with the server's message, else `fallback`. */
async function request(endpoint: string, fallback: string, post?: { body?: unknown }): Promise<any> {
  const r = await apiResponse<any>(endpoint, post ? { method: 'POST', body: post.body === undefined ? undefined : JSON.stringify(post.body) } : {})
  if (!r.ok) {
    const msg = r.data && typeof r.data.message === 'string' && r.data.message.trim() !== '' ? r.data.message : fallback
    throw new MigrationApiError(msg)
  }
  return r.data
}

export async function getMigrationSources(fresh = false): Promise<MigrationSourcesResponse> {
  const d = await request(`/migration/sources${fresh ? '?fresh=1' : ''}`, __('Couldn\'t check for other SEO plugins.', 'digispot-ai'))
  return {
    head_owner: typeof d?.head_owner === 'string' ? d.head_owner : null,
    head_owner_source: typeof d?.head_owner_source === 'string' ? d.head_owner_source : null,
    sources: Array.isArray(d?.sources) ? d.sources.map(normalizeSource) : [],
  }
}

export async function runMigrationTask(
  source: string,
  body: { task: MigrationTask; after_id?: number; limit?: number; mode?: ImportMode },
): Promise<MigrationBatchResult> {
  const d = await request(`/migration/${source}`, __('The import stopped. Nothing was lost; press Resume to continue.', 'digispot-ai'), { body })
  return {
    success: !!d?.success,
    processed: n(d?.processed),
    message: d?.message,
    task: d?.task,
    next_after_id: d?.next_after_id !== undefined ? n(d.next_after_id) : undefined,
    done: typeof d?.done === 'boolean' ? d.done : undefined,
    progress: normalizeProgress(d?.progress) ?? undefined,
  }
}

export async function deactivateSourcePlugin(source: string): Promise<MigrationSource | null> {
  const d = await request(`/migration/${source}/deactivate`, __('Couldn\'t deactivate the plugin. Deactivate it from the Plugins screen.', 'digispot-ai'), {})
  return d?.source ? normalizeSource(d.source) : null
}

/** One import run, undoable as a unit (its changes live in the SEO change history). */
export interface ImportSession {
  id: string
  source: string
  label: string
  mode: ImportMode
  status: 'running' | 'done' | 'undone' | 'partly_undone'
  started_at: number
  finished_at: number | null
  undone_at: number | null
  /** missing: rows the change history no longer holds (past retention); they can't be undone. */
  changes: { applied: number; undone: number; missing: number }
}

export interface UndoIssue {
  id: number
  field: string
  object: string
  message: string
}

export interface UndoSliceResult {
  undone: number
  conflicts: UndoIssue[]
  failed: UndoIssue[]
  next_before_id: number
  done: boolean
  session: ImportSession | null
}

function normalizeSession(raw: any): ImportSession {
  const status = ['running', 'done', 'undone', 'partly_undone'].includes(raw?.status) ? raw.status : 'done'
  return {
    id: String(raw?.id ?? ''),
    source: String(raw?.source ?? ''),
    label: String(raw?.label ?? raw?.source ?? ''),
    mode: raw?.mode === 'overwrite' ? 'overwrite' : 'keep',
    status,
    started_at: n(raw?.started_at),
    finished_at: raw?.finished_at ? n(raw.finished_at) : null,
    undone_at: raw?.undone_at ? n(raw.undone_at) : null,
    changes: { applied: n(raw?.changes?.applied), undone: n(raw?.changes?.undone), missing: n(raw?.changes?.missing) },
  }
}

const issues = (v: unknown): UndoIssue[] =>
  Array.isArray(v)
    ? v.map((i: any) => ({ id: n(i?.id), field: String(i?.field ?? ''), object: String(i?.object ?? ''), message: String(i?.message ?? '') }))
    : []

export async function getImportSessions(): Promise<ImportSession[]> {
  const d = await request('/migration/sessions', __('Couldn\'t load your past imports.', 'digispot-ai'))
  return Array.isArray(d?.sessions) ? d.sessions.map(normalizeSession) : []
}

/** Undo one slice of an import; loop on next_before_id until done. */
export async function undoImportSlice(id: string, body: { force?: boolean; before_id?: number }): Promise<UndoSliceResult> {
  const d = await request(`/migration/sessions/${encodeURIComponent(id)}/undo`, __('Undo stopped. Nothing was lost; try again to continue.', 'digispot-ai'), { body })
  return {
    undone: n(d?.undone),
    conflicts: issues(d?.conflicts),
    failed: issues(d?.failed),
    next_before_id: n(d?.next_before_id),
    done: !!d?.done,
    session: d?.session ? normalizeSession(d.session) : null,
  }
}
