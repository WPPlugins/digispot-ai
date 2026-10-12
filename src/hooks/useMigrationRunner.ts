import { useCallback, useEffect, useRef, useState } from 'react'
import {
  emptyTotals,
  runMigrationTask,
  type ImportTotals,
  type MigrationDataKind,
  type MigrationProgress,
  type MigrationSource,
  type MigrationTask,
  type ImportMode,
} from '../api/migrationApi'
import { __ } from '@wordpress/i18n';

export type RunnerPhase = 'idle' | 'running' | 'done' | 'failed'

export interface RunnerState {
  phase: RunnerPhase
  sourceId: string | null
  task: MigrationTask | null
  progressPct: number
  totals: ImportTotals
  error: string | null
}

/** What the user sees while each step runs. */
export const TASK_LABELS: Record<MigrationTask, string> = {
  start: __('Getting ready…', 'digispot-ai'),
  settings: __('Importing site settings…', 'digispot-ai'),
  postmeta: __('Importing titles, descriptions, keywords and social cards…', 'digispot-ai'),
  redirects: __('Importing redirects…', 'digispot-ai'),
  finish: __('Finishing up…', 'digispot-ai'),
}

const ORDER: MigrationDataKind[] = ['settings', 'postmeta', 'redirects']
const START_LIMIT = 50
const MIN_LIMIT = 25
const MAX_LIMIT = 200

const IDLE: RunnerState = {
  phase: 'idle',
  sourceId: null,
  task: null,
  progressPct: 0,
  totals: emptyTotals(),
  error: null,
}

/**
 * Drives one import in batches from the browser: start → settings → posts →
 * redirects → finish. The server keeps the cursor, so a reload can resume.
 * Batch size adapts to keep each request short on slow hosts.
 */
export function useMigrationRunner() {
  const [state, setState] = useState<RunnerState>(IDLE)
  const alive = useRef(true)

  useEffect(() => {
    alive.current = true
    return () => {
      alive.current = false
    }
  }, [])

  const run = useCallback(
    async (source: MigrationSource, opts: { resume?: boolean; mode?: ImportMode } = {}): Promise<MigrationProgress | null> => {
      const tasks = ORDER.filter((t) => source.supports.includes(t))
      const denominator = source.counts.posts + source.counts.redirects_total + 1
      const pct = (t: ImportTotals, finished = false) =>
        finished ? 100 : Math.min(99, Math.round(((t.processed_posts + t.processed_redirects + 1) / denominator) * 100))

      let startIndex = 0
      let startAfter = 0
      let totals = emptyTotals()
      const saved = source.progress
      if (opts.resume && saved && saved.status !== 'done') {
        totals = saved.totals
        const i = saved.task ? tasks.indexOf(saved.task as MigrationDataKind) : -1
        if (i >= 0) {
          startIndex = saved.task_done ? i + 1 : i
          startAfter = saved.task_done ? 0 : saved.after_id
        }
      }

      setState({ phase: 'running', sourceId: source.id, task: null, progressPct: pct(totals), totals, error: null })
      const update = (patch: Partial<RunnerState>) => {
        if (alive.current) setState((s) => ({ ...s, ...patch }))
      }

      try {
        if (!opts.resume) {
          await runMigrationTask(source.id, { task: 'start', mode: opts.mode ?? 'keep' })
        }
        let limit = START_LIMIT
        for (let i = startIndex; i < tasks.length; i++) {
          const task = tasks[i]
          update({ task })
          let after = i === startIndex ? startAfter : 0
          for (;;) {
            const t0 = performance.now()
            const res = await runMigrationTask(source.id, { task, after_id: after, limit })
            const took = performance.now() - t0
            if (res.progress) totals = res.progress.totals
            update({ totals, progressPct: pct(totals) })

            if (task === 'settings') break
            // Older servers return neither `done` nor `next_after_id`.
            const done = res.done ?? res.processed < limit
            if (done) break
            after = res.next_after_id ?? after + res.processed
            if (took > 8000) limit = Math.max(MIN_LIMIT, Math.floor(limit / 2))
            else if (took < 1000) limit = Math.min(MAX_LIMIT, limit * 2)
          }
        }
        update({ task: 'finish' })
        const fin = await runMigrationTask(source.id, { task: 'finish' })
        const finalTotals = fin.progress?.totals ?? totals
        update({ phase: 'done', task: null, totals: finalTotals, progressPct: 100 })
        return fin.progress ?? null
      } catch (e) {
        update({
          phase: 'failed',
          error: e instanceof Error ? e.message : __('The import stopped. Nothing was lost; press Resume to continue.', 'digispot-ai'),
        })
        return null
      }
    },
    [],
  )

  const reset = useCallback(() => setState(IDLE), [])

  return { state, run, reset }
}
