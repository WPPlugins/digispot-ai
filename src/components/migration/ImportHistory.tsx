import { useCallback, useEffect, useState } from 'react'
import { History, Undo2 } from 'lucide-react'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { AppNotice } from '../ui/app-notice'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../ui/dialog'
import { getImportSessions, undoImportSlice, type ImportSession, type UndoIssue } from '../../api/migrationApi'
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

interface UndoState {
  id: string
  undone: number
  conflicts: UndoIssue[]
  failed: UndoIssue[]
  running: boolean
  error: string | null
}

function StatusBadge({ session }: { session: ImportSession }) {
  switch (session.status) {
    case 'undone':
      return <Badge size="xs" variant="outline">{__('Undone', 'digispot-ai')}</Badge>
    case 'partly_undone':
      return <Badge size="xs" variant="warning">{__('Partly undone', 'digispot-ai')}</Badge>
    case 'running':
      return <Badge size="xs">{__('Stopped part-way', 'digispot-ai')}</Badge>
    default:
      return <Badge size="xs" variant="success">{__('Applied', 'digispot-ai')}</Badge>
  }
}

const when = (ts: number) => new Date(ts * 1000).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })

/**
 * Past imports with one-click undo. Each import is a session in the SEO
 * change history; undo restores every field it wrote to its value before
 * the import and removes the redirects it added. Fields edited again
 * since are reported and left alone unless the user says "undo anyway".
 */
export function ImportHistory({ refreshKey = 0, onChanged }: { refreshKey?: number; onChanged?: () => void }) {
  const [sessions, setSessions] = useState<ImportSession[] | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [confirming, setConfirming] = useState<ImportSession | null>(null)
  const [undo, setUndo] = useState<UndoState | null>(null)

  const load = useCallback(async () => {
    try {
      setSessions(await getImportSessions())
      setLoadError(null)
    } catch (e) {
      setLoadError(e instanceof Error ? e.message : __('Couldn\'t load your past imports.', 'digispot-ai'))
    }
  }, [])

  useEffect(() => {
    void load()
  }, [load, refreshKey])

  const runUndo = async (session: ImportSession, force: boolean) => {
    setConfirming(null)
    const state: UndoState = { id: session.id, undone: 0, conflicts: [], failed: [], running: true, error: null }
    setUndo(state)
    let before = 0
    try {
      for (;;) {
        const r = await undoImportSlice(session.id, { force, before_id: before })
        state.undone += r.undone
        state.conflicts = [...state.conflicts, ...r.conflicts]
        state.failed = [...state.failed, ...r.failed]
        setUndo({ ...state })
        if (r.done) break
        before = r.next_before_id
      }
      state.running = false
    } catch (e) {
      state.running = false
      state.error = e instanceof Error ? e.message : __('Undo stopped. Nothing was lost; try again to continue.', 'digispot-ai')
    }
    setUndo({ ...state })
    await load()
    onChanged?.()
  }

  if (loadError) {
    return <AppNotice variant="error" message={loadError} action={{ label: __('Retry', 'digispot-ai'), onClick: () => void load() }} />
  }
  if (!sessions || sessions.length === 0) return null

  return (
    <div className="rounded-card border border-gray-200 bg-white shadow-card">
      <div className="flex items-center gap-2 border-b border-gray-100 px-4 py-3">
        <History size={16} className="text-gray-500" />
        <h2 className="text-sm font-semibold text-gray-900">{__('Import history', 'digispot-ai')}</h2>
      </div>
      <ul className="divide-y divide-gray-100">
        {sessions.map((s) => {
          const active = undo?.id === s.id ? undo : null
          const canUndo = s.changes.applied > 0 && !undo?.running
          return (
            <li key={s.id} className="space-y-2 px-4 py-3">
              <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <div className="min-w-0">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="text-sm font-medium text-gray-900">{sprintf(_x('From %s', '%s: SEO plugin name', 'digispot-ai'), s.label)}</span>
                    <StatusBadge session={s} />
                    {s.mode === 'overwrite' && <Badge size="xs" variant="outline">{__('Replaced existing values', 'digispot-ai')}</Badge>}
                  </div>
                  <p className="mt-0.5 text-xs text-gray-500">
                    {when(s.started_at)}
                    {' · '}
                    {s.changes.applied + s.changes.undone === 0
                      ? __('No changes: everything was already set', 'digispot-ai')
                      : s.changes.undone > 0 && s.changes.applied > 0
                        ? sprintf(_x('%1$s changes still applied, %2$s undone', '%1$s: applied changes, %2$s: undone changes', 'digispot-ai'), s.changes.applied.toLocaleString(), s.changes.undone.toLocaleString())
                        : sprintf(_nx('%s change', '%s changes', s.changes.applied + s.changes.undone, '%s: number of changed fields', 'digispot-ai'), (s.changes.applied + s.changes.undone).toLocaleString())}
                    {s.changes.missing > 0 &&
                      ' · ' +
                        sprintf(
                          _nx('%s change is past the history limit and can\'t be undone', '%s changes are past the history limit and can\'t be undone', s.changes.missing, '%s: number of changes', 'digispot-ai'),
                          s.changes.missing.toLocaleString(),
                        )}
                  </p>
                </div>
                {s.changes.applied > 0 && (
                  <Button size="sm" variant="outline" disabled={!canUndo} onClick={() => setConfirming(s)} className="shrink-0">
                    <Undo2 /> {active?.running ? __('Undoing…', 'digispot-ai') : __('Undo this import', 'digispot-ai')}
                  </Button>
                )}
              </div>

              {active && active.running && (
                <p className="text-xs text-gray-600" aria-live="polite">
                  {sprintf(_nx('%s change undone so far…', '%s changes undone so far…', active.undone, '%s: number of changes', 'digispot-ai'), active.undone.toLocaleString())}
                </p>
              )}
              {active && !active.running && active.error && <AppNotice variant="error" message={active.error} action={{ label: __('Try again', 'digispot-ai'), onClick: () => void runUndo(s, false) }} />}
              {active && !active.running && !active.error && active.conflicts.length === 0 && active.failed.length === 0 && (
                <AppNotice variant="success" message={sprintf(_nx('Undone: %s change restored to its value before the import.', 'Undone: %s changes restored to their values before the import.', active.undone, '%s: number of changes', 'digispot-ai'), active.undone.toLocaleString())} />
              )}
              {active && !active.running && active.conflicts.length > 0 && (
                <AppNotice
                  variant="warning"
                  title={sprintf(_nx('%s field was edited after the import, so it was kept', '%s fields were edited after the import, so they were kept', active.conflicts.length, '%s: number of fields', 'digispot-ai'), active.conflicts.length.toLocaleString())}
                  message={active.conflicts
                    .slice(0, 3)
                    .map((c) => (c.object ? `${c.object}: ${c.field}` : c.field))
                    .join(' · ')}
                  action={{ label: __('Undo those too', 'digispot-ai'), onClick: () => void runUndo(s, true) }}
                />
              )}
              {active && !active.running && active.failed.length > 0 && (
                <AppNotice
                  variant="error"
                  title={sprintf(_nx('%s change couldn’t be undone', '%s changes couldn’t be undone', active.failed.length, '%s: number of changes', 'digispot-ai'), active.failed.length.toLocaleString())}
                  message={active.failed
                    .slice(0, 3)
                    .map((c) => `${c.object ? `${c.object}: ` : ''}${c.field} (${c.message})`)
                    .join(' · ')}
                />
              )}
            </li>
          )
        })}
      </ul>

      <Dialog open={confirming !== null} onOpenChange={(o) => !o && setConfirming(null)}>
        <DialogContent className="max-w-md bg-white">
          <DialogHeader>
            <DialogTitle className="text-base">{sprintf(_x('Undo the import from %s?', '%s: SEO plugin name', 'digispot-ai'), confirming?.label ?? '')}</DialogTitle>
            <DialogDescription className="text-sm text-gray-600">
              {__('Every title, description, keyword, social card, setting and redirect this import brought in goes back to what it was before. Fields you edited after the import are kept, and you can choose to undo them too. The old plugin’s data isn’t touched, so you can import again anytime.', 'digispot-ai')}
            </DialogDescription>
          </DialogHeader>
          <DialogFooter className="gap-2">
            <Button variant="outline" size="sm" onClick={() => setConfirming(null)}>
              {__('Cancel', 'digispot-ai')}
            </Button>
            <Button size="sm" onClick={() => confirming && void runUndo(confirming, false)}>
              <Undo2 /> {__('Undo this import', 'digispot-ai')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
