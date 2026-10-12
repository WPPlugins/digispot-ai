import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { ArrowRight, Link2, RefreshCw, X } from 'lucide-react'
import { __, _x, sprintf } from '@wordpress/i18n'
import {
  applyLinkSuggestion,
  dismissLinkSuggestion,
  getLinkSuggestions,
  saveAutoLinkRule,
  type LinkDirection,
  type LinkReason,
  type LinkSuggestion,
  type LinkSuggestionList as ListData,
} from '../../api/linksApi'
import { undoChangeBatch } from '../../api/changesApi'
import { toUserApiMessage } from '../../api/apiErrors'
import { Button } from '../ui/button'
import { Skeleton } from '../ui/skeleton'
import AppNotice, { type AppNoticeData } from '../ui/app-notice'

function reasonLabel(reason: LinkReason): string {
  switch (reason) {
    case 'focus_keyword':
      return __('Target keyword', 'digispot-ai')
    case 'ranks_for_query':
      return __('Ranks for this search', 'digispot-ai')
    default:
      return __('Page title', 'digispot-ai')
  }
}

/** The sentence with the anchor highlighted. */
export function SentenceWithAnchor({ row }: { row: Pick<LinkSuggestion, 'sentence' | 'anchor' | 'anchor_start'> }) {
  let start = row.anchor_start
  if (row.sentence.substr(start, row.anchor.length) !== row.anchor) start = row.sentence.indexOf(row.anchor)
  if (start < 0) return <span>{row.sentence}</span>
  return (
    <span>
      {row.sentence.slice(0, start)}
      <mark className="rounded-sm bg-brand-50 px-0.5 font-semibold text-brand-700">{row.anchor}</mark>
      {row.sentence.slice(start + row.anchor.length)}
    </span>
  )
}

interface Props {
  postId: number
  direction: LinkDirection
  /** Fewer rows, no GSC nudge (Site Graph side panel). */
  compact?: boolean
  /** Called after a link is inserted or undone (e.g. to refresh counts). */
  onChanged?: () => void
}

/**
 * One list of link suggestions ("Link from this page" or "Get links from") with
 * Insert link (through the fix engine, undoable) and Dismiss. Four states:
 * loading, error + retry, empty / still mapping, rows.
 */
export default function LinkSuggestionList({ postId, direction, compact = false, onChanged }: Props) {
  const [data, setData] = useState<ListData | null>(null)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState<string>('')
  const [notice, setNotice] = useState<AppNoticeData | null>(null)

  const load = useCallback(
    (refresh = false) => {
      setError('')
      setData(null)
      getLinkSuggestions(postId, direction, refresh)
        .then(setData)
        .catch((e) => setError(toUserApiMessage(e)))
    },
    [postId, direction],
  )

  useEffect(() => {
    load()
  }, [load])

  const key = (r: LinkSuggestion) => `${r.source_id}-${r.target_id}`

  const insert = async (row: LinkSuggestion) => {
    setBusy(key(row))
    setNotice(null)
    try {
      const res = await applyLinkSuggestion(row)
      if (!res.ok) {
        if (res.conflict) {
          setNotice({ variant: 'info', message: res.message || __('That sentence has changed. The list was refreshed.', 'digispot-ai') })
          load(true)
        } else {
          setNotice({ variant: 'error', message: res.message || __('The link could not be added. Please try again.', 'digispot-ai') })
        }
        return
      }
      const r = res.result
      if (r.status === 'unsupported') {
        setNotice({
          variant: 'warning',
          title: __('Add this link in your page builder', 'digispot-ai'),
          message: sprintf(
            _x('%1$s Link “%2$s” to %3$s', '%1$s: reason the page cannot be edited here, %2$s: anchor text, %3$s: URL', 'digispot-ai'),
            r.message,
            row.anchor,
            r.url ?? row.url,
          ),
          action: r.edit_url ? { label: __('Open editor', 'digispot-ai'), onClick: () => window.open(r.edit_url, '_blank', 'noopener') } : undefined,
        })
        return
      }
      setData((d) => (d ? { ...d, rows: d.rows.filter((x) => key(x) !== key(row)) } : d))
      setNotice({
        variant: 'success',
        message:
          direction === 'outbound'
            ? sprintf(_x('Link to “%s” added.', '%s: page title', 'digispot-ai'), row.title)
            : sprintf(_x('Link added on “%s”.', '%s: page title', 'digispot-ai'), row.title),
        action: r.batch_id
          ? {
              label: __('Undo', 'digispot-ai'),
              onClick: async () => {
                setNotice(null)
                try {
                  const u = await undoChangeBatch(r.batch_id!)
                  if (!u.ok) {
                    setNotice({ variant: 'error', message: u.message || __('Could not undo this change. Try again.', 'digispot-ai') })
                    return
                  }
                  setNotice({ variant: 'info', message: __('Link removed.', 'digispot-ai'), autoDismissMs: 4000 })
                  load(true)
                  onChanged?.()
                } catch (e) {
                  setNotice({ variant: 'error', message: toUserApiMessage(e) })
                }
              },
            }
          : undefined,
      })
      onChanged?.()
    } catch (e) {
      setNotice({ variant: 'error', message: toUserApiMessage(e) })
    } finally {
      setBusy('')
    }
  }

  /** Auto-link rules on: turn the anchor into a site-wide "words → page" rule. */
  const makeRule = async (row: LinkSuggestion) => {
    setBusy(key(row))
    try {
      await saveAutoLinkRule({ phrase: row.anchor.toLowerCase(), target_post_id: row.target_id })
      setNotice({
        variant: 'success',
        message: sprintf(_x('“%s” will now link automatically on every page.', '%s: words to link', 'digispot-ai'), row.anchor.toLowerCase()),
        autoDismissMs: 5000,
      })
    } catch (e) {
      setNotice({ variant: 'error', message: toUserApiMessage(e) })
    } finally {
      setBusy('')
    }
  }

  const dismiss = async (row: LinkSuggestion) => {
    setBusy(key(row))
    try {
      await dismissLinkSuggestion(row.source_id, row.target_id)
      setData((d) => (d ? { ...d, rows: d.rows.filter((x) => key(x) !== key(row)) } : d))
    } catch (e) {
      setNotice({ variant: 'error', message: toUserApiMessage(e) })
    } finally {
      setBusy('')
    }
  }

  const rows = data ? (compact ? data.rows.slice(0, 5) : data.rows) : []

  return (
    <div className="space-y-2">
      {notice && <AppNotice {...notice} onDismiss={() => setNotice(null)} />}

      {error ? (
        <AppNotice variant="error" message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: () => load() }} />
      ) : !data ? (
        <div className="space-y-2" aria-busy="true">
          <Skeleton className="h-12 w-full" />
          <Skeleton className="h-12 w-full" />
        </div>
      ) : data.state === 'mapping' ? (
        <p className="text-xs text-gray-500">{__('Still mapping your links. Suggestions appear once every page has been scanned.', 'digispot-ai')}</p>
      ) : data.state === 'not_published' ? (
        <p className="text-xs text-gray-500">{__('Suggestions appear once this page is published.', 'digispot-ai')}</p>
      ) : rows.length === 0 ? (
        <div className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-dashed border-gray-200 px-3 py-3 text-xs text-gray-500">
          <span className="inline-flex items-center gap-1.5">
            <Link2 size={14} className="shrink-0 text-gray-300" />
            {__('No link opportunities. Add a focus keyword to more pages to get suggestions.', 'digispot-ai')}
          </span>
          <button type="button" onClick={() => load(true)} className="inline-flex items-center gap-1 font-semibold text-brand-600 hover:text-brand-700">
            <RefreshCw size={12} /> {__('Check again', 'digispot-ai')}
          </button>
        </div>
      ) : (
        <ul className="divide-y divide-gray-100 rounded-md border border-gray-200">
          {rows.map((row) => (
            <li key={key(row)} className="space-y-1.5 px-3 py-2.5">
              <p className={`text-gray-800 ${compact ? 'text-xs' : 'text-sm'} leading-snug`}>
                <SentenceWithAnchor row={row} />
              </p>
              <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs">
                <a href={row.url} target="_blank" rel="noreferrer" className="inline-flex min-w-0 items-center gap-1 font-medium text-brand-600 hover:text-brand-700">
                  {direction === 'outbound' ? <ArrowRight size={12} className="shrink-0" /> : null}
                  <span className="truncate">{row.title || row.url}</span>
                </a>
                <span className="rounded-full border border-gray-200 bg-gray-50 px-1.5 text-3xs text-gray-600">{reasonLabel(row.reason)}</span>
                {row.orphan && (
                  <span className="rounded-full border border-amber-200 bg-amber-50 px-1.5 text-3xs text-amber-800" title={__('No other page links here yet.', 'digispot-ai')}>
                    {__('Orphan page', 'digispot-ai')}
                  </span>
                )}
                {row.can_edit === false ? (
                  <span className="ml-auto text-3xs text-gray-500">{__('Ask someone who can edit that page to add this link.', 'digispot-ai')}</span>
                ) : (
                <span className="ml-auto flex items-center gap-1">
                  <Button size="sm" className="h-7 px-2.5 text-xs" disabled={busy !== ''} onClick={() => insert(row)}>
                    {busy === key(row) ? __('Adding…', 'digispot-ai') : __('Insert link', 'digispot-ai')}
                  </Button>
                  {!compact && data.auto_links && (
                    <Button
                      size="sm"
                      variant="outline"
                      className="h-7 px-2 text-xs"
                      disabled={busy !== ''}
                      onClick={() => makeRule(row)}
                      title={__('Link these words to this page everywhere they appear', 'digispot-ai')}
                    >
                      {__('Make rule', 'digispot-ai')}
                    </Button>
                  )}
                  <Button
                    size="sm"
                    variant="ghost"
                    className="h-7 px-2 text-xs"
                    disabled={busy !== ''}
                    onClick={() => dismiss(row)}
                    aria-label={__('Dismiss this suggestion', 'digispot-ai')}
                    title={__('Dismiss', 'digispot-ai')}
                  >
                    <X />
                    {!compact && __('Dismiss', 'digispot-ai')}
                  </Button>
                </span>
                )}
              </div>
            </li>
          ))}
        </ul>
      )}

      {!compact && data && data.state === 'ready' && !data.has_gsc && (
        <p className="text-3xs text-gray-500">
          {__('Connect Search Console to also match the searches each page earns.', 'digispot-ai')}{' '}
          <Link to="/settings/connections" className="font-medium text-brand-600 hover:text-brand-700">
            {__('Connect', 'digispot-ai')}
          </Link>
        </p>
      )}
    </div>
  )
}
