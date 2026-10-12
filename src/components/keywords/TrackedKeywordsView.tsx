import { useCallback, useEffect, useState } from 'react'
import { filterTabClass, filterTabListClass } from '../ui/tabs'
import { Link } from 'react-router-dom'
import { ArrowDown, ArrowRight, ArrowUp, ChevronLeft, ChevronRight, Crosshair, Loader2, Plus, Tag, X } from 'lucide-react'
import { __, _n, _x, sprintf } from '@wordpress/i18n'
import { Card, CardContent } from '../ui/card'
import { Button } from '../ui/button'
import { Skeleton } from '../ui/skeleton'
import AppNotice from '../ui/app-notice'
import { EmptyState } from '../ui/empty-state'
import { SearchInput } from '../ui/search-input'
import { decodeEntities } from '../../lib/utils'
import {
  getTrackedKeywords,
  trackFocusKeywords,
  trackKeywords,
  untrackKeyword,
  type TrackAddResult,
  type TrackedKeyword,
  type TrackedList,
  type TrackedState,
  type TrackedWindow,
} from '../../api/trackedKeywordsApi'
import { refreshTrackedSet } from './useTrackedSet'

const PER_PAGE = 50

const STATE_LABEL: Record<TrackedState, string> = {
  up: __('Moved up', 'digispot-ai'),
  down: __('Moved down', 'digispot-ai'),
  steady: __('Steady', 'digispot-ai'),
  new: __('New', 'digispot-ai'),
  lost: __('Dropped out', 'digispot-ai'),
  not_ranking: __('Not ranking', 'digispot-ai'),
}

const FILTERS: Array<TrackedState | ''> = ['', 'up', 'down', 'new', 'lost', 'steady', 'not_ranking']

function formatDate(ymd: string | null): string {
  if (!ymd) return ''
  const d = new Date(`${ymd}T00:00:00`)
  return Number.isNaN(d.getTime()) ? ymd : d.toLocaleDateString(undefined, { month: 'short', day: 'numeric' })
}

/** Position line: lower is better, so the line rises as the keyword climbs. Days with no impressions are gaps. */
function PositionLine({ series }: { series: Array<number | null> }) {
  const values = series.filter((v): v is number => v !== null)
  if (values.length < 2) return <span className="text-2xs text-gray-300">—</span>
  const min = Math.min(...values)
  const max = Math.max(...values)
  const span = max - min || 1
  const w = 84
  const h = 22
  const segments: string[] = []
  let current: string[] = []
  series.forEach((v, i) => {
    if (v === null) {
      if (current.length) segments.push(current.join(' '))
      current = []
      return
    }
    const x = (i / (series.length - 1)) * w
    const y = ((v - min) / span) * (h - 4) + 2
    current.push(`${x.toFixed(1)},${y.toFixed(1)}`)
  })
  if (current.length) segments.push(current.join(' '))
  return (
    <svg viewBox={`0 0 ${w} ${h}`} width={w} height={h} aria-hidden className="overflow-visible">
      {segments.map((pts, i) =>
        pts.includes(' ') ? (
          <polyline key={i} fill="none" stroke="#2271b1" strokeWidth="1.5" strokeLinejoin="round" points={pts} />
        ) : (
          <circle key={i} cx={pts.split(',')[0]} cy={pts.split(',')[1]} r="1.5" fill="#2271b1" />
        ),
      )}
    </svg>
  )
}

function Movement({ row }: { row: TrackedKeyword }) {
  if (row.state === 'new') return <span className="rounded bg-brand-50 px-1.5 py-px text-2xs font-semibold text-brand-700">{__('New', 'digispot-ai')}</span>
  if (row.state === 'lost') return <span className="rounded bg-red-50 px-1.5 py-px text-2xs font-semibold text-red-700">{__('Dropped out', 'digispot-ai')}</span>
  if (row.state === 'not_ranking') return null
  if (row.delta === null || row.state === 'steady') return <span className="text-2xs text-gray-400">±0</span>
  const up = row.delta < 0
  return (
    <span className={`inline-flex items-center gap-0.5 text-2xs font-semibold ${up ? 'text-green-700' : 'text-red-700'}`}>
      {up ? <ArrowUp size={11} aria-hidden /> : <ArrowDown size={11} aria-hidden />}
      {Math.abs(row.delta).toFixed(1)}
      <span className="sr-only">{up ? __('places up', 'digispot-ai') : __('places down', 'digispot-ai')}</span>
    </span>
  )
}

function addedMessage(res: TrackAddResult): string {
  const parts: string[] = []
  parts.push(sprintf(_n('%s keyword added.', '%s keywords added.', res.added, 'digispot-ai'), res.added))
  if (res.existing) parts.push(sprintf(_n('%s was already tracked.', '%s were already tracked.', res.existing, 'digispot-ai'), res.existing))
  if (res.over_cap) parts.push(sprintf(_n('%1$s was left out: a site can track up to %2$s keywords.', '%1$s were left out: a site can track up to %2$s keywords.', res.over_cap, 'digispot-ai'), res.over_cap, res.cap))
  return parts.join(' ')
}

/**
 * Content → Keywords → Tracked. Keywords the owner picked, with position,
 * clicks and impressions from their own Search Console data against the
 * previous period. Free: no account, no credits.
 */
export default function TrackedKeywordsView() {
  const [windowDays, setWindowDays] = useState<TrackedWindow>(28)
  const [state, setState] = useState<TrackedState | ''>('')
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [data, setData] = useState<TrackedList | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [notice, setNotice] = useState<{ variant: 'success' | 'error' | 'warning'; message: string } | null>(null)
  const [adding, setAdding] = useState(false)
  const [draft, setDraft] = useState('')
  const [busy, setBusy] = useState<'add' | 'focus' | null>(null)
  const [confirmId, setConfirmId] = useState<number | null>(null)

  const load = useCallback(async () => {
    setLoading(true)
    setError(null)
    try {
      setData(await getTrackedKeywords({ window: windowDays, state, search: search.trim(), page, per_page: PER_PAGE }))
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Could not load your tracked keywords.', 'digispot-ai'))
    } finally {
      setLoading(false)
    }
  }, [windowDays, state, search, page])

  useEffect(() => {
    const t = setTimeout(load, search ? 300 : 0)
    return () => clearTimeout(t)
  }, [load, search])

  const afterAdd = (res: TrackAddResult) => {
    setNotice({ variant: res.over_cap ? 'warning' : 'success', message: addedMessage(res) })
    refreshTrackedSet()
    setPage(1)
    void load()
  }

  const submitDraft = async () => {
    const keywords = draft.split(/[\n,]+/).map((k) => k.trim()).filter(Boolean)
    if (!keywords.length) return
    setBusy('add')
    setNotice(null)
    try {
      afterAdd(await trackKeywords(keywords, { source: 'manual' }))
      setDraft('')
      setAdding(false)
    } catch (e) {
      setNotice({ variant: 'error', message: e instanceof Error ? e.message : __('Could not add those keywords.', 'digispot-ai') })
    } finally {
      setBusy(null)
    }
  }

  const addFocus = async () => {
    setBusy('focus')
    setNotice(null)
    try {
      const res = await trackFocusKeywords()
      if (res.added + res.existing === 0) {
        setNotice({ variant: 'warning', message: __('No published page has a focus keyword yet. Set one on a page, or add keywords by hand.', 'digispot-ai') })
      } else {
        afterAdd(res)
      }
    } catch (e) {
      setNotice({ variant: 'error', message: e instanceof Error ? e.message : __('Could not add your focus keywords.', 'digispot-ai') })
    } finally {
      setBusy(null)
    }
  }

  const remove = async (id: number) => {
    setConfirmId(null)
    try {
      await untrackKeyword(id)
      refreshTrackedSet()
      void load()
    } catch (e) {
      setNotice({ variant: 'error', message: e instanceof Error ? e.message : __('Could not remove that keyword.', 'digispot-ai') })
    }
  }

  if (loading && !data) {
    return (
      <Card>
        <CardContent className="space-y-2 p-4">
          {Array.from({ length: 6 }).map((_, i) => (
            <Skeleton key={i} className="h-7 w-full" />
          ))}
        </CardContent>
      </Card>
    )
  }

  if (error && !data) {
    return <AppNotice variant="error" title={__('Could not load tracked keywords', 'digispot-ai')} message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: load }} />
  }

  if (!data) return null

  if (!data.available) {
    return (
      <AppNotice
        variant="info"
        title={__('Keyword tracking is off', 'digispot-ai')}
        message={__('It uses the Google Services module. Turn it on under Settings → Modules, then connect Search Console.', 'digispot-ai')}
      />
    )
  }

  if (!data.gsc_connected && data.tracked === 0) {
    return (
      <Card>
        <EmptyState
          icon={<Crosshair size={28} />}
          title={__('Track the keywords that matter to you', 'digispot-ai')}
          description={__('Connect Search Console and watch where you rank, how many people see you and how many click, week by week. Free, from your own Google data.', 'digispot-ai')}
          action={
            <Link to="/settings/connections" className="inline-flex items-center gap-1.5 rounded-md bg-brand-500 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-600">
              {__('Connect Search Console', 'digispot-ai')} <ArrowRight size={14} />
            </Link>
          }
        />
      </Card>
    )
  }

  const canEdit = data.can_edit !== false
  const totalPages = Math.max(1, Math.ceil(data.total / PER_PAGE))
  const counts = data.state_counts
  const noData = data.period.end === null

  const addForm = adding && (
    <form
      className="space-y-2 rounded-lg border border-gray-200 bg-gray-50 p-3"
      onSubmit={(e) => {
        e.preventDefault()
        void submitDraft()
      }}
    >
      <label htmlFor="digispot-track-draft" className="block text-xs font-semibold text-gray-700">
        {__('Keywords to track, one per line or separated by commas', 'digispot-ai')}
      </label>
      <textarea
        id="digispot-track-draft"
        value={draft}
        onChange={(e) => setDraft(e.target.value)}
        rows={4}
        placeholder={__('dental implants cost\nteeth whitening near me', 'digispot-ai')}
        className="w-full rounded-md border border-gray-300 px-2.5 py-1.5 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
      />
      <div className="flex items-center gap-2">
        <Button type="submit" size="sm" disabled={busy !== null || !draft.trim()}>
          {busy === 'add' && <Loader2 size={14} className="animate-spin" />}
          {__('Track', 'digispot-ai')}
        </Button>
        <Button type="button" size="sm" variant="ghost" onClick={() => setAdding(false)}>
          {__('Cancel', 'digispot-ai')}
        </Button>
        <span className="ml-auto text-2xs text-gray-500">
          {sprintf(_x('%1$s of %2$s tracked', '%1$s: tracked count, %2$s: limit', 'digispot-ai'), data.tracked, data.cap)}
        </span>
      </div>
    </form>
  )

  const headerActions = (
    <div className="flex flex-wrap items-center gap-2">
      <Button type="button" size="sm" variant="outline" onClick={() => setAdding((a) => !a)} disabled={busy !== null}>
        <Plus size={14} /> {__('Add keywords', 'digispot-ai')}
      </Button>
      <Button type="button" size="sm" variant="outline" onClick={addFocus} disabled={busy !== null}>
        {busy === 'focus' ? <Loader2 size={14} className="animate-spin" /> : <Tag size={14} />} {__('Add my focus keywords', 'digispot-ai')}
      </Button>
    </div>
  )

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-xs text-gray-500">
          {__('From your Search Console', 'digispot-ai')}
          {data.period.end && (
            <>
              {' · '}
              {sprintf(_x('last %1$s days to %2$s, against the %1$s days before', '%1$s: days, %2$s: date', 'digispot-ai'), data.window, formatDate(data.period.end))}
            </>
          )}
        </p>
        {data.tracked > 0 && canEdit && headerActions}
      </div>

      {notice && <AppNotice variant={notice.variant} message={notice.message} onDismiss={() => setNotice(null)} />}
      {!data.gsc_connected && (
        <AppNotice
          variant="warning"
          title={__('Search Console is not connected', 'digispot-ai')}
          message={__('Your keywords are kept; numbers return after you reconnect in Settings → Connections.', 'digispot-ai')}
        />
      )}
      {data.gsc_connected && noData && data.tracked > 0 && (
        <AppNotice variant="info" message={__('Search Console data arrives within a few days of connecting. Your keywords will fill in on their own.', 'digispot-ai')} />
      )}
      {addForm}

      {data.tracked === 0 ? (
        <Card>
          <EmptyState
            icon={<Crosshair size={28} />}
            title={__('Pick the keywords you want to watch', 'digispot-ai')}
            description={canEdit ? __('Start with the focus keywords already set on your pages, or add your own.', 'digispot-ai') : __('No keywords are tracked yet. Someone with SEO access can add them.', 'digispot-ai')}
            action={!canEdit ? undefined : 
              <div className="flex flex-col items-center gap-2">
                <Button type="button" onClick={addFocus} disabled={busy !== null}>
                  {busy === 'focus' ? <Loader2 size={14} className="animate-spin" /> : <Tag size={14} />} {__('Add my focus keywords', 'digispot-ai')}
                </Button>
                {!adding && (
                  <button type="button" onClick={() => setAdding(true)} className="text-xs font-semibold text-brand-600 hover:text-brand-700">
                    {__('or type your own', 'digispot-ai')}
                  </button>
                )}
              </div>
            }
          />
        </Card>
      ) : (
        <>
          <div className="flex flex-wrap items-center gap-1.5">
            <div className={filterTabListClass} role="tablist" aria-label={__('Period', 'digispot-ai')}>
              {([7, 28] as TrackedWindow[]).map((w) => (
                <button
                  key={w}
                  type="button"
                  role="tab"
                  aria-selected={windowDays === w}
                  onClick={() => {
                    setWindowDays(w)
                    setPage(1)
                  }}
                  className={filterTabClass(windowDays === w)}
                >
                  {sprintf(_x('%s days', '%s: number of days', 'digispot-ai'), w)}
                </button>
              ))}
            </div>
            {FILTERS.map((f) => {
              const n = f === '' ? data.tracked : counts[f] ?? 0
              if (f !== '' && n === 0 && state !== f) return null
              return (
                <button
                  key={f || 'all'}
                  type="button"
                  onClick={() => {
                    setState(f)
                    setPage(1)
                  }}
                  className={`rounded-full border px-2.5 py-0.5 text-2xs font-semibold ${
                    state === f ? 'border-brand-300 bg-brand-50 text-brand-700' : 'border-gray-200 bg-white text-gray-600 hover:border-gray-300'
                  }`}
                >
                  {f === '' ? __('All', 'digispot-ai') : STATE_LABEL[f]} <span className="tabular-nums text-gray-400">{n}</span>
                </button>
              )
            })}
            <div className="w-full sm:ml-auto sm:w-56">
              <SearchInput
                value={search}
                onChange={(v) => {
                  setSearch(v)
                  setPage(1)
                }}
                placeholder={__('Find a keyword', 'digispot-ai')}
              />
            </div>
          </div>

          {error && <AppNotice variant="error" message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: load }} />}

          {data.items.length === 0 ? (
            <p className="rounded-xl border border-dashed border-gray-200 px-4 py-8 text-center text-sm text-gray-500">
              {__('No tracked keyword matches this filter.', 'digispot-ai')}
            </p>
          ) : (
            <div className={`relative overflow-x-auto rounded-xl border border-gray-200 bg-white ${loading ? 'opacity-60' : ''}`}>
              <table className="w-full text-sm">
                <thead className="border-b border-gray-200 bg-gray-50 text-xs text-gray-600">
                  <tr>
                    <th className="px-4 py-2 text-left font-semibold">{__('Keyword', 'digispot-ai')}</th>
                    <th className="px-3 py-2 text-right font-semibold">{__('Position', 'digispot-ai')}</th>
                    <th className="px-3 py-2 text-right font-semibold">{__('Clicks', 'digispot-ai')}</th>
                    <th className="px-3 py-2 text-right font-semibold">{__('Impressions', 'digispot-ai')}</th>
                    <th className="px-3 py-2 text-left font-semibold">{__('Best page', 'digispot-ai')}</th>
                    <th className="px-3 py-2 text-left font-semibold">{sprintf(_x('Last %s days', '%s: days', 'digispot-ai'), 28)}</th>
                    <th className="px-2 py-2">
                      <span className="sr-only">{__('Remove', 'digispot-ai')}</span>
                    </th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-gray-100">
                  {data.items.map((row) => (
                    <tr key={row.id} className="hover:bg-gray-50">
                      <td className="max-w-[16rem] px-4 py-2">
                        <div className="truncate font-medium text-gray-900" title={row.keyword}>
                          {row.keyword}
                        </div>
                        {row.target && (
                          <div className="truncate text-2xs text-gray-400" title={row.target.url}>
                            {sprintf(_x('Target: %s', '%s: page title', 'digispot-ai'), decodeEntities(row.target.title))}
                          </div>
                        )}
                      </td>
                      <td className="whitespace-nowrap px-3 py-2 text-right">
                        {row.position !== null ? (
                          <span className="font-bold tabular-nums text-gray-900">{row.position.toFixed(1)}</span>
                        ) : (
                          <span className="text-xs text-gray-400">{row.state === 'lost' ? __('Not seen', 'digispot-ai') : __('Not ranking', 'digispot-ai')}</span>
                        )}
                        <div>
                          <Movement row={row} />
                        </div>
                      </td>
                      <td className="px-3 py-2 text-right tabular-nums text-gray-800">{row.clicks.toLocaleString()}</td>
                      <td className="px-3 py-2 text-right tabular-nums text-gray-600">{row.impressions.toLocaleString()}</td>
                      <td className="max-w-[14rem] px-3 py-2">
                        {row.page ? (
                          row.page.post_id ? (
                            <Link to={`/seo-audit/${row.page.post_id}`} className="block truncate text-xs text-gray-800 hover:text-brand-700" title={row.page.url}>
                              {decodeEntities(row.page.title) || row.page.url}
                            </Link>
                          ) : (
                            <a href={row.page.url} target="_blank" rel="noopener noreferrer" className="block truncate text-xs text-gray-800 hover:text-brand-700">
                              {row.page.url}
                            </a>
                          )
                        ) : (
                          <span className="text-xs text-gray-300">—</span>
                        )}
                      </td>
                      <td className="px-3 py-2">
                        <PositionLine series={row.series ?? []} />
                      </td>
                      <td className="whitespace-nowrap px-2 py-2 text-right">
                        {!canEdit ? null : confirmId === row.id ? (
                          <span className="inline-flex items-center gap-1.5 text-2xs">
                            <button type="button" onClick={() => remove(row.id)} className="font-semibold text-red-700 hover:underline">
                              {__('Stop tracking', 'digispot-ai')}
                            </button>
                            <button type="button" onClick={() => setConfirmId(null)} className="text-gray-500 hover:underline">
                              {__('Keep', 'digispot-ai')}
                            </button>
                          </span>
                        ) : (
                          <button
                            type="button"
                            onClick={() => setConfirmId(row.id)}
                            className="rounded p-1 text-gray-400 hover:bg-gray-100 hover:text-gray-700"
                            aria-label={sprintf(_x('Stop tracking %s', '%s: keyword', 'digispot-ai'), row.keyword)}
                            title={__('Stop tracking (its history is deleted)', 'digispot-ai')}
                          >
                            <X size={13} />
                          </button>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
              {totalPages > 1 && (
                <div className="flex items-center justify-between border-t border-gray-100 px-4 py-2 text-xs text-gray-600">
                  <span>{sprintf(_x('Page %1$s of %2$s (%3$s keywords)', '%1$s: page, %2$s: total pages, %3$s: total', 'digispot-ai'), page, totalPages, data.total)}</span>
                  <div className="flex gap-1">
                    <button type="button" disabled={page <= 1} onClick={() => setPage(page - 1)} className="rounded p-1 hover:bg-gray-100 disabled:opacity-40" aria-label={__('Previous page', 'digispot-ai')}>
                      <ChevronLeft size={14} />
                    </button>
                    <button type="button" disabled={page >= totalPages} onClick={() => setPage(page + 1)} className="rounded p-1 hover:bg-gray-100 disabled:opacity-40" aria-label={__('Next page', 'digispot-ai')}>
                      <ChevronRight size={14} />
                    </button>
                  </div>
                </div>
              )}
            </div>
          )}
          <p className="text-2xs text-gray-500">
            {sprintf(_x('Position is Google’s average for the period. A site can track up to %s keywords so this list stays fast.', '%s: limit', 'digispot-ai'), data.cap)}
          </p>
        </>
      )}
    </div>
  )
}
