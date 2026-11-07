import { useCallback, useEffect, useState, type ComponentType, type ReactNode } from 'react'
import { Loader2 } from 'lucide-react'
import { __, sprintf } from '@wordpress/i18n'
import ErrorBoundary from '../components/ErrorBoundary'
import { Button } from '../components/ui/button'
import { CrownIcon } from '../components/ui/premium-mark'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../components/ui/dialog'
import { useAddonRegistry } from './hooks'
import {
  tableActions,
  tableDetail,
  tableExtensions,
  tableSelectable,
  type AddonColumn,
  type AddonConfirm,
  type AddonRowDetailProps,
  type AddonTableAction,
  type AddonTableExtension,
} from './registry'

type Row = Record<string, unknown>

/** Runs one extension's data hook in its own component, so the host's hook order never depends on add-ons. */
function ExtensionLoader({ ext, rows, onData }: { ext: AddonTableExtension; rows: ReadonlyArray<Row>; onData: (id: string, data: unknown) => void }) {
  const data = ext.useData ? ext.useData(rows) : undefined
  useEffect(() => {
    onData(ext.id, data)
  }, [ext.id, data, onData])
  return null
}

/** Calls an add-on render function inside the host's error boundary (a throw shows `fallback`). */
function Call({ fn }: { fn: () => unknown }) {
  return <>{fn() as ReactNode}</>
}

export interface HostColumn extends AddonColumn {
  id: string
  ext: string
}

export type HostAction = AddonTableAction & { ext: string; id: string }

/**
 * What add-ons add to a host table. Render `loaders` once anywhere in the table's tree, the
 * `columns` as extra <th>/<td> and each cell through `cell()` (its own error boundary). Since
 * 1.0.3: `selectable` turns the host's checkbox column on, `actions` and `statuses` go to
 * <AddonSelectionBar>, `detail` is what a row click opens (with `dataOf(detail.ext)`).
 */
export function useAddonColumns(table: string, rows: ReadonlyArray<Row>) {
  const snap = useAddonRegistry()
  const exts = tableExtensions(table, snap)
  const [data, setData] = useState<Record<string, unknown>>({})
  const onData = useCallback((id: string, d: unknown) => setData((prev) => (prev[id] === d ? prev : { ...prev, [id]: d })), [])
  const loaders = exts.map((e) => <ExtensionLoader key={e.id} ext={e} rows={rows} onData={onData} />)
  const columns: HostColumn[] = exts.flatMap((e) => e.columns.map((c) => ({ ...c, id: `${e.id}:${c.key}`, ext: e.id })))
  const cell = (c: HostColumn, row: Row): ReactNode => (
    <ErrorBoundary fallback={<span className="text-gray-300">—</span>}>{c.render(row, data[c.ext]) as ReactNode}</ErrorBoundary>
  )
  const statuses = exts
    .filter((e) => !!e.status)
    .map((e) => (
      <ErrorBoundary key={e.id} fallback={null}>
        <Call fn={() => e.status?.(data[e.id])} />
      </ErrorBoundary>
    ))
  /** Extra sentences for the host's Delete confirmation. */
  const deleteNotes = (selected: Row[]): string[] => {
    const out: string[] = []
    for (const e of exts) {
      try {
        const note = e.deleteNote?.(selected, data[e.id])
        if (note) out.push(note)
      } catch {
        // An add-on note never blocks the host's delete.
      }
    }
    return out
  }
  return {
    loaders,
    columns,
    cell,
    actions: tableActions(table, snap) as HostAction[],
    selectable: tableSelectable(table, snap),
    detail: tableDetail(table, snap),
    statuses,
    deleteNotes,
    dataOf: (ext: string) => data[ext],
  }
}

export const alignClass = (a?: 'left' | 'right' | 'center') => (a === 'right' ? 'text-right' : a === 'center' ? 'text-center' : 'text-left')

/** One of the host's own selection-bar buttons (e.g. Delete). */
export interface HostBarAction {
  key: string
  label: string
  order: number
  danger?: boolean
  icon?: ReactNode
  confirm?: AddonConfirm
  run: () => Promise<string | null>
}

export function ConfirmDialog({ confirm, busy, onCancel, onConfirm }: { confirm: AddonConfirm | null; busy: boolean; onCancel: () => void; onConfirm: () => void }) {
  return (
    <Dialog open={!!confirm} onOpenChange={(o) => !o && !busy && onCancel()}>
      {confirm && (
        <DialogContent className="max-w-md bg-white">
          <DialogHeader>
            <DialogTitle>{confirm.title}</DialogTitle>
            <DialogDescription>{confirm.message}</DialogDescription>
          </DialogHeader>
          {confirm.details && confirm.details.length > 0 && (
            <ul className="list-disc space-y-1 pl-5 text-xs text-gray-600">
              {confirm.details.map((d) => (
                <li key={d}>{d}</li>
              ))}
            </ul>
          )}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onCancel} disabled={busy}>
              {__('Cancel', 'digispot-ai')}
            </Button>
            <Button type="button" variant={confirm.danger ? 'destructive' : 'default'} onClick={onConfirm} disabled={busy}>
              {busy && <Loader2 size={14} className="animate-spin" />}
              {confirm.confirmText}
            </Button>
          </DialogFooter>
        </DialogContent>
      )}
    </Dialog>
  )
}

type Pending = { kind: 'host'; action: HostBarAction; confirm: AddonConfirm } | { kind: 'addon'; action: HostAction; confirm: AddonConfirm }

/**
 * The selection bar of a host table: add-on statuses (always), and while rows are selected the
 * host's own buttons (Delete) and the add-ons' actions in `order`. Hidden when nothing is
 * registered and nothing is selected.
 */
export function AddonSelectionBar({
  selected,
  actions,
  hostActions,
  statuses,
  dataOf,
  onClear,
  reload,
}: {
  selected: Row[]
  actions: HostAction[]
  hostActions: HostBarAction[]
  statuses: ReactNode[]
  dataOf: (ext: string) => unknown
  onClear: () => void
  reload: () => void
}) {
  const [busy, setBusy] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [pending, setPending] = useState<Pending | null>(null)
  const [dialog, setDialog] = useState<{ action: HostAction; rows: Row[] } | null>(null)
  const count = selected.length

  const finish = (err: string | null | void) => {
    setBusy(null)
    setPending(null)
    if (err) {
      setError(err)
      return
    }
    setError(null)
    onClear()
    reload()
  }
  const runHost = async (a: HostBarAction) => {
    setBusy(a.key)
    setError(null)
    finish(await a.run())
  }
  const runAddon = async (a: HostAction, rows: Row[]) => {
    if (a.dialog) {
      setPending(null)
      setDialog({ action: a, rows })
      return
    }
    if (!a.run) return
    setBusy(a.id)
    setError(null)
    try {
      finish((await a.run(rows, { data: dataOf(a.ext), clearSelection: onClear, reload })) ?? null)
    } catch (e) {
      finish(e instanceof Error ? e.message : __('That did not work. Try again.', 'digispot-ai'))
    }
  }
  const clickHost = (a: HostBarAction) => (a.confirm ? setPending({ kind: 'host', action: a, confirm: a.confirm }) : void runHost(a))
  const clickAddon = (a: HostAction) => {
    let confirm: AddonConfirm | null = null
    try {
      confirm = a.confirm?.(selected, dataOf(a.ext)) ?? null
    } catch {
      confirm = null
    }
    if (confirm) setPending({ kind: 'addon', action: a, confirm })
    else void runAddon(a, selected)
  }

  const safe = <T,>(fn: () => T, fallback: T): T => {
    try {
      return fn()
    } catch {
      return fallback
    }
  }

  type Item = { order: number; node: ReactNode }
  const items: Item[] = []
  if (count > 0) {
    for (const a of hostActions) {
      items.push({
        order: a.order,
        node: (
          <Button
            key={`host:${a.key}`}
            type="button"
            size="sm"
            variant="ghost"
            className={`h-8 gap-1.5 ${a.danger ? 'text-[#d63638] hover:bg-red-50 hover:text-[#b32d2e]' : ''}`}
            disabled={busy !== null}
            onClick={() => clickHost(a)}
          >
            {busy === a.key ? <Loader2 size={14} className="animate-spin" /> : a.icon}
            {a.label}
          </Button>
        ),
      })
    }
    for (const a of actions) {
      const d = dataOf(a.ext)
      if (a.when && !safe(() => a.when?.(selected, d), false)) continue
      items.push({
        order: a.order ?? 0,
        node: (
          <Button
            key={a.id}
            type="button"
            size="sm"
            variant="outline"
            className="h-8 gap-1.5"
            title={safe(() => a.title?.(selected, d), undefined)}
            disabled={busy !== null || safe(() => !!a.disabled?.(selected, d), true)}
            onClick={() => clickAddon(a)}
          >
            {busy === a.id ? <Loader2 size={14} className="animate-spin" /> : a.premium ? <CrownIcon size={12} /> : null}
            {safe(() => a.label(selected, d), a.key)}
          </Button>
        ),
      })
    }
  }
  items.sort((a, b) => a.order - b.order)

  if (!count && !statuses.length) return null

  const Dlg = dialog?.action.dialog as ComponentType<{ rows: Row[]; data: unknown; onClose: () => void; onDone: () => void }> | undefined

  return (
    <div className="space-y-1.5">
      <div className="flex min-h-8 flex-wrap items-center gap-2">
        {count > 0 && (
          <span className="text-xs text-gray-700">
            <span className="font-semibold tabular-nums">{sprintf(__('%s selected', 'digispot-ai'), count.toLocaleString())}</span>
            <button type="button" onClick={onClear} className="ml-2 font-medium text-brand-600 hover:underline">
              {__('Clear', 'digispot-ai')}
            </button>
          </span>
        )}
        {statuses.length > 0 && <span className="ml-auto text-xs tabular-nums text-gray-500">{statuses}</span>}
        <div className={`flex flex-wrap items-center gap-1.5 ${statuses.length ? '' : 'ml-auto'}`}>{items.map((i) => i.node)}</div>
      </div>
      {error && (
        <p className="text-xs text-[#d63638]" role="alert">
          {error}
        </p>
      )}
      <ConfirmDialog
        confirm={pending?.confirm ?? null}
        busy={busy !== null}
        onCancel={() => setPending(null)}
        onConfirm={() => {
          if (!pending) return
          if (pending.kind === 'host') void runHost(pending.action)
          else void runAddon(pending.action, selected)
        }}
      />
      {dialog && Dlg && (
        <ErrorBoundary fallback={null}>
          <Dlg
            rows={dialog.rows}
            data={dataOf(dialog.action.ext)}
            onClose={() => setDialog(null)}
            onDone={() => {
              setDialog(null)
              onClear()
              reload()
            }}
          />
        </ErrorBoundary>
      )}
    </div>
  )
}

/** The row detail an add-on registered, inside its own error boundary. */
export function AddonRowDetail({ detail, ...props }: { detail: { component: ComponentType<AddonRowDetailProps> } } & AddonRowDetailProps) {
  const Detail = detail.component
  return (
    <ErrorBoundary fallback={null}>
      <Detail {...props} />
    </ErrorBoundary>
  )
}
