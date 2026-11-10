import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { filterTabClass, filterTabListClass } from '../ui/tabs'
import { Link } from 'react-router-dom'
import { ArrowDown, ArrowRight, ArrowUp, ChevronLeft, ChevronRight, Crosshair, Loader2, Sparkles, Tag, Trash2, X } from 'lucide-react'
import { __, _n, _x, sprintf } from '@wordpress/i18n'
import { Card, CardContent } from '../ui/card'
import { Button } from '../ui/button'
import { Skeleton } from '../ui/skeleton'
import AppNotice from '../ui/app-notice'
import { EmptyState } from '../ui/empty-state'
import { SearchInput } from '../ui/search-input'
import { decodeEntities } from '../../lib/utils'
import {
  getKeywordsOverview,
  getStarterState,
  getTrackedKeywords,
  removeStarter,
  runStarter,
  trackFocusKeywords,
  trackKeywords,
  untrackKeyword,
  type TrackAddResult,
  type TrackedKeyword,
  type TrackedList,
  type TrackedState,
  type TrackedWindow,
  type KeywordStanding,
  type KeywordLane,
} from '../../api/trackedKeywordsApi'
import { getSearchAiSummary, type KeywordPlace } from '../../api/searchAiApi'
import { LocalisePanel } from './LocalisePanel'
import { STANDING_COPY } from '../../lib/keyword-standing'
import { refreshTrackedSet } from './useTrackedSet'
import { AddonRowDetail, AddonSelectionBar, ConfirmDialog, alignClass, useAddonColumns, type HostBarAction } from '../../sdk/AddonColumns'

const PER_PAGE = 50
/** Keywords one add request takes (Digispot_Tracked_Keywords REST maxItems). */
const MAX_ADD = 500

const STATE_LABEL: Record<TrackedState, string> = {
  up: __('Moved up', 'digispot-ai'),
  down: __('Moved down', 'digispot-ai'),
  steady: __('Steady', 'digispot-ai'),
  new: __('New', 'digispot-ai'),
  lost: __('Dropped out', 'digispot-ai'),
  not_ranking: __('Not ranking', 'digispot-ai'),
}

/**
 * Lane pills, in the Spider desktop app's order: All, Top 3, Positions 4–20 (Overview standings,
 * `?standing=`), Rivals rank, you don't (`?lane=rivals`, filled by an add-on that tracks
 * competitors), Not ranking (no Search Console position), Auto-suggested (`?lane=starter`), then
 * how keywords moved. A lane with nothing in it is hidden.
 */
type Lane = { id: string; label: string; tip: string; standing?: KeywordStanding; state?: TrackedState; lane?: KeywordLane }
const LANES: Lane[] = [
  { id: 'all', label: __('All', 'digispot-ai'), tip: __('Every keyword in your list.', 'digispot-ai') },
  { id: 'top3', label: STANDING_COPY.top3.label, tip: __('Positions 1–3 in Google, from Search Console.', 'digispot-ai'), standing: 'top3' },
  { id: 'striking', label: STANDING_COPY.striking.label, tip: __('Positions 4–20 in Google, from Search Console. Small page fixes can move these up.', 'digispot-ai'), standing: 'striking' },
  { id: 'rivals', label: __('Rivals rank, you don’t', 'digispot-ai'), tip: __('A tracked competitor ranks in the top 20 for these and you do not.', 'digispot-ai'), lane: 'rivals' },
  { id: 'not_ranking', label: STATE_LABEL.not_ranking, tip: __('Search Console does not show your site for these yet.', 'digispot-ai'), state: 'not_ranking' },
  { id: 'starter', label: __('Auto-suggested', 'digispot-ai'), tip: __('Free keyword ideas picked from your site’s topics when you had none. Remove the ones that don’t fit.', 'digispot-ai'), lane: 'starter' },
  { id: 'up', label: STATE_LABEL.up, tip: __('Moved up since the period before.', 'digispot-ai'), state: 'up' },
  { id: 'down', label: STATE_LABEL.down, tip: __('Moved down since the period before.', 'digispot-ai'), state: 'down' },
  { id: 'new', label: STATE_LABEL.new, tip: __('Showing in Google for the first time this period.', 'digispot-ai'), state: 'new' },
  { id: 'lost', label: STATE_LABEL.lost, tip: __('Showed last period, not this one.', 'digispot-ai'), state: 'lost' },
  { id: 'steady', label: STATE_LABEL.steady, tip: __('Same position as the period before.', 'digispot-ai'), state: 'steady' },
]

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
  if (res.existing) parts.push(sprintf(_n('%s was already in Your keywords.', '%s were already in Your keywords.', res.existing, 'digispot-ai'), res.existing))
  if (res.over_cap) parts.push(sprintf(_n('%1$s was left out: a site can track up to %2$s keywords.', '%1$s were left out: a site can track up to %2$s keywords.', res.over_cap, 'digispot-ai'), res.over_cap, res.cap))
  return parts.join(' ')
}

/**
 * Search & AI → Keywords → Your keywords. Keywords the owner picked, with position, clicks and
 * impressions from their own Search Console data against the previous period. Free: no account,
 * no credits. `standing` (a lane, or a link from Overview) narrows the list until cleared;
 * `addSignal` going up opens the add form (the page header's "Add keywords"); `onChanged` runs
 * after keywords were added or removed.
 */
export default function TrackedKeywordsView({
  standing = null,
  onStanding,
  lane = null,
  onLane,
  addSignal = 0,
  onChanged,
}: {
  standing?: KeywordStanding | null
  onStanding?: (s: KeywordStanding | null) => void
  /** Rivals rank, you don't · Auto-suggested (`?lane=`). */
  lane?: KeywordLane | null
  onLane?: (l: KeywordLane | null) => void
  addSignal?: number
  onChanged?: () => void
} = {}) {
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
  // Lane counts: standings from the Overview, movement from the unfiltered list.
  const [standingCounts, setStandingCounts] = useState<Partial<Record<KeywordStanding, number>> | null>(null)
  const [stateCounts, setStateCounts] = useState<Partial<Record<TrackedState, number>> | null>(null)
  const [laneCounts, setLaneCounts] = useState<Partial<Record<KeywordLane, number>> | null>(null)
  // Auto-suggested: picked once while the list is (nearly) empty; "Remove all" asks first.
  const [starterBusy, setStarterBusy] = useState<'picking' | 'removing' | null>(null)
  const [starterConfirm, setStarterConfirm] = useState(false)
  const starterAsked = useRef(false)
  // Add keywords: Local SEO places to localise for (undefined while loading) and the brand words to leave alone.
  const [places, setPlaces] = useState<KeywordPlace[] | undefined>(undefined)
  const [brandTerms, setBrandTerms] = useState<string[]>([])
  const [toAdd, setToAdd] = useState<string[]>([])
  useEffect(() => {
    if (addSignal > 0) setAdding(true)
  }, [addSignal])
  useEffect(() => {
    if (!adding || places !== undefined) return
    getSearchAiSummary()
      .then((s) => {
        setPlaces(s.places ?? [])
        setBrandTerms(s.brand_terms ?? [])
      })
      .catch(() => setPlaces([]))
  }, [adding, places])
  // What an add-on adds to this table (Digispot AI Pro: market data, difficulty, Google rank and AI
  // answers columns; selection-bar actions; the keyword detail a row click opens).
  const addonRows = useMemo(() => (data?.items ?? []) as unknown as Array<Record<string, unknown>>, [data])
  const addon = useAddonColumns('keywords.tracked', addonRows)
  // Selection (only while an add-on registered selection actions): ids on the current page.
  const [selected, setSelected] = useState<Set<number>>(new Set())
  const [openId, setOpenId] = useState<number | null>(null)
  useEffect(() => {
    setSelected(new Set())
  }, [windowDays, state, search, page, standing, lane])

  const load = useCallback(async () => {
    setLoading(true)
    setError(null)
    try {
      const next = await getTrackedKeywords({ window: windowDays, state, search: search.trim(), page, per_page: PER_PAGE, standing: standing ?? '', lane: standing ? '' : lane ?? '' })
      setData(next)
      if (!standing && !lane && !search.trim()) setStateCounts(next.state_counts)
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Could not load your keywords.', 'digispot-ai'))
    } finally {
      setLoading(false)
    }
  }, [windowDays, state, search, page, standing, lane])

  useEffect(() => {
    setPage(1)
  }, [standing, lane])

  useEffect(() => {
    const t = setTimeout(load, search ? 300 : 0)
    return () => clearTimeout(t)
  }, [load, search])

  const loadStandings = useCallback(() => {
    getKeywordsOverview(windowDays)
      .then((o) => {
        setStandingCounts(o.counts)
        setLaneCounts(o.lanes ?? null)
      })
      .catch(() => {
        setStandingCounts(null)
        setLaneCounts(null)
      })
  }, [windowDays])
  useEffect(loadStandings, [loadStandings])

  const afterAdd = (res: TrackAddResult) => {
    setNotice({ variant: res.over_cap ? 'warning' : 'success', message: addedMessage(res) })
    refreshTrackedSet()
    setPage(1)
    void load()
    loadStandings()
    onChanged?.()
  }

  const typed = useMemo(() => Array.from(new Set(draft.split(/[\n,]+/).map((k) => k.trim()).filter(Boolean))), [draft])
  const submitDraft = async () => {
    const keywords = toAdd.length ? toAdd : typed
    if (!keywords.length) return
    // The add route takes at most 500 at a time; localising multiplies keywords by places (KW-17).
    if (keywords.length > MAX_ADD) {
      setNotice({
        variant: 'warning',
        message: sprintf(__('That is %1$s keywords; add up to %2$s at a time. Pick fewer places or split the list.', 'digispot-ai'), keywords.length.toLocaleString(), MAX_ADD),
      })
      return
    }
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

  const reloadAll = () => {
    refreshTrackedSet()
    void load()
    loadStandings()
    onChanged?.()
  }

  // Auto-suggested keywords: picked once, as soon as the list is (nearly) empty and an account is
  // connected (free lookups, no credits). Nothing happens for people who cannot edit the list.
  const canEditList = data?.can_edit !== false && !!data?.available
  const fewSaved = !!data && data.tracked < 5
  useEffect(() => {
    if (!canEditList || !fewSaved || starterAsked.current) return
    starterAsked.current = true
    getStarterState()
      .then(async (st) => {
        if (!st.eligible) return
        setStarterBusy('picking')
        try {
          const res = await runStarter()
          if (res.saved > 0) {
            setNotice({ variant: 'success', message: sprintf(_n('%s keyword idea was added from your site’s topics. Remove the ones that don’t fit.', '%s keyword ideas were added from your site’s topics. Remove the ones that don’t fit.', res.saved, 'digispot-ai'), res.saved) })
            reloadAll()
          }
        } finally {
          setStarterBusy(null)
        }
      })
      .catch(() => setStarterBusy(null))
    // eslint-disable-next-line react-hooks/exhaustive-deps -- once per visit, when the list loads.
  }, [canEditList, fewSaved])

  const removeAllStarter = async () => {
    setStarterBusy('removing')
    try {
      const res = await removeStarter()
      setStarterConfirm(false)
      setNotice({
        variant: 'success',
        message: res.kept
          ? sprintf(_n('%1$s removed. %2$s kept because its Google rank is tracked, it is watched in AI answers or you researched it.', '%1$s removed. %2$s kept because their Google rank is tracked, they are watched in AI answers or you researched them.', res.kept, 'digispot-ai'), res.removed, res.kept)
          : sprintf(_n('%s auto-suggested keyword removed.', '%s auto-suggested keywords removed.', res.removed, 'digispot-ai'), res.removed),
      })
      onLane?.(null)
      reloadAll()
    } catch (e) {
      setStarterConfirm(false)
      setNotice({ variant: 'error', message: e instanceof Error ? e.message : __('The keyword ideas could not be removed. Nothing was changed.', 'digispot-ai') })
    } finally {
      setStarterBusy(null)
    }
  }

  const remove = async (id: number) => {
    setConfirmId(null)
    try {
      await untrackKeyword(id)
      reloadAll()
    } catch (e) {
      setNotice({ variant: 'error', message: e instanceof Error ? e.message : __('Could not remove that keyword.', 'digispot-ai') })
    }
  }

  /** Removes keywords from the list; resolves to an error message, or null once they are gone. */
  const removeMany = async (ids: number[]): Promise<string | null> => {
    let failed = 0
    for (let i = 0; i < ids.length; i += 10) {
      const res = await Promise.allSettled(ids.slice(i, i + 10).map((id) => untrackKeyword(id)))
      failed += res.filter((r) => r.status === 'rejected').length
    }
    if (failed) {
      reloadAll()
      return sprintf(_n('%s keyword could not be removed. Try again.', '%s keywords could not be removed. Try again.', failed, 'digispot-ai'), failed)
    }
    return null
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
    return <AppNotice variant="error" title={__('Could not load your keywords', 'digispot-ai')} message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: load }} />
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

  const canEdit = data.can_edit !== false
  const totalPages = Math.max(1, Math.ceil(data.total / PER_PAGE))
  const noData = data.period.end === null

  // Selection bar (an add-on registered actions): the add-on's buttons plus free's own Delete.
  const selectable = addon.selectable && canEdit
  // With add-on columns the Search Console figures share one GSC column, as in the desktop app.
  const compact = addon.columns.length > 0
  const selectedRows = data.items.filter((r) => selected.has(r.id))
  const allSelected = data.items.length > 0 && data.items.every((r) => selected.has(r.id))
  const asRows = (rows: TrackedKeyword[]) => rows as unknown as Array<Record<string, unknown>>
  const toggle = (id: number) =>
    setSelected((prev) => {
      const next = new Set(prev)
      if (next.has(id)) next.delete(id)
      else next.add(id)
      return next
    })
  const hostActions: HostBarAction[] = [
    {
      key: 'delete',
      order: 100,
      danger: true,
      icon: <Trash2 size={14} />,
      label: sprintf(_x('Delete (%s)', '%s: selected keywords', 'digispot-ai'), selectedRows.length),
      confirm: {
        title: sprintf(_n('Remove %s keyword?', 'Remove %s keywords?', selectedRows.length, 'digispot-ai'), selectedRows.length),
        message: [__('This removes them from your keyword list.', 'digispot-ai'), ...addon.deleteNotes(asRows(selectedRows))].join(' '),
        confirmText: __('Remove', 'digispot-ai'),
        danger: true,
      },
      run: () => removeMany(selectedRows.map((r) => r.id)),
    },
  ]
  // A row click opens the add-on's keyword detail (links, buttons and the checkbox keep their own click).
  const openRow = addon.detail && openId !== null ? data.items.find((r) => r.id === openId) ?? null : null
  const rowClick = (e: React.MouseEvent | React.KeyboardEvent, id: number) => {
    if (!addon.detail || (e.target as HTMLElement).closest('a,button,input,label')) return
    setOpenId(id)
  }

  const addForm = adding && (
    <form
      className="space-y-2 rounded-lg border border-gray-200 bg-gray-50 p-3"
      onSubmit={(e) => {
        e.preventDefault()
        void submitDraft()
      }}
    >
      <label htmlFor="digispot-track-draft" className="block text-xs font-semibold text-gray-700">
        {__('Keywords to save, one per line or separated by commas', 'digispot-ai')}
      </label>
      <textarea
        id="digispot-track-draft"
        value={draft}
        onChange={(e) => setDraft(e.target.value)}
        rows={4}
        placeholder={__('dental implants cost\nteeth whitening near me', 'digispot-ai')}
        className="w-full rounded-md border border-gray-300 px-2.5 py-1.5 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
      />
      <LocalisePanel base={typed} places={places} brandTerms={brandTerms} onChange={setToAdd} />
      {typed.length > 0 && places !== undefined && places.length > 0 && (
        <p className="text-xs text-gray-500">
          {sprintf(_n('%1$s keyword → %2$s to add', '%1$s keywords → %2$s to add', typed.length, 'digispot-ai'), typed.length, toAdd.length)}
        </p>
      )}
      <div className="flex items-center gap-2">
        <Button type="submit" size="sm" disabled={busy !== null || !draft.trim()}>
          {busy === 'add' && <Loader2 size={14} className="animate-spin" />}
          {__('Track', 'digispot-ai')}
        </Button>
        <Button type="button" size="sm" variant="ghost" onClick={() => setAdding(false)}>
          {__('Cancel', 'digispot-ai')}
        </Button>
        <span className="ml-auto text-2xs text-gray-500">
          {sprintf(_x('%1$s of %2$s saved', '%1$s: saved keyword count, %2$s: limit', 'digispot-ai'), data.tracked, data.cap)}
        </span>
      </div>
    </form>
  )

  // "Add keywords" sits in the page header; this row keeps the one-click focus-keyword import.
  const headerActions = (
    <div className="flex flex-wrap items-center gap-2">
      <Button type="button" size="sm" variant="outline" onClick={addFocus} disabled={busy !== null}>
        {busy === 'focus' ? <Loader2 size={14} className="animate-spin" /> : <Tag size={14} />} {__('Add my focus keywords', 'digispot-ai')}
      </Button>
    </div>
  )

  return (
    <div className="space-y-3">
      {/* Keywords can be saved without Google; Search Console only adds rank, impressions and clicks. */}
      {!data.gsc_connected && (
        <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 rounded-lg border border-gray-200 bg-white px-4 py-3">
          <p className="flex items-start gap-2 text-sm text-gray-700">
            <Crosshair size={16} className="mt-0.5 shrink-0 text-brand-500" aria-hidden />
            {__('Connect Search Console to see where each keyword ranks, how many people see it and how many click. Free, from your own Google data.', 'digispot-ai')}
          </p>
          <Link to="/settings/connections" className="inline-flex shrink-0 items-center gap-1.5 text-sm font-semibold text-brand-600 hover:text-brand-700">
            {__('Connect Search Console', 'digispot-ai')} <ArrowRight size={14} />
          </Link>
        </div>
      )}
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
            title={__('Build your keyword list', 'digispot-ai')}
            description={
              starterBusy === 'picking'
                ? __('Picking free keyword ideas from your site’s topics…', 'digispot-ai')
                : canEdit
                  ? __('Add keywords you check, or start with the focus keywords already set on your pages. Each keyword shows where you rank and how many people see you.', 'digispot-ai')
                  : __('No keywords are saved yet. Someone with SEO access can add them.', 'digispot-ai')
            }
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
            <div className="flex flex-wrap items-center gap-1.5" role="tablist" aria-label={__('Keyword lanes', 'digispot-ai')}>
              {LANES.map((l) => {
                const active =
                  l.id === 'all' ? !standing && !state && !lane : l.standing ? standing === l.standing : l.lane ? !standing && lane === l.lane : !standing && !lane && state === l.state
                const n = l.id === 'all' ? data.tracked : l.standing ? standingCounts?.[l.standing] : l.lane ? laneCounts?.[l.lane] : stateCounts?.[l.state as TrackedState]
                if (l.id !== 'all' && !active && !n) return null
                return (
                  <button
                    key={l.id}
                    type="button"
                    role="tab"
                    aria-selected={active}
                    title={l.tip}
                    onClick={() => {
                      setState(l.state ?? '')
                      setPage(1)
                      if (l.lane) onLane?.(l.lane)
                      else onStanding?.(l.standing ?? null)
                    }}
                    className={`rounded-full border px-2.5 py-0.5 text-2xs font-semibold ${
                      active ? 'border-brand-300 bg-brand-50 text-brand-700' : 'border-gray-200 bg-white text-gray-600 hover:border-gray-300'
                    }`}
                  >
                    {l.label} {n != null && <span className="tabular-nums text-gray-400">{n.toLocaleString()}</span>}
                  </button>
                )
              })}
              {standing && standing !== 'top3' && standing !== 'striking' && (
                <span className="inline-flex items-center gap-1.5 rounded-full border border-brand-300 bg-brand-50 py-0.5 pl-2.5 pr-1 text-2xs font-semibold text-brand-700" title={STANDING_COPY[standing].tip}>
                  <span className="h-2 w-2 rounded-full" style={{ backgroundColor: STANDING_COPY[standing].color }} aria-hidden />
                  {STANDING_COPY[standing].label}
                  {onStanding && (
                    <button type="button" onClick={() => onStanding(null)} className="rounded-full p-0.5 hover:bg-brand-100" aria-label={__('Show all your keywords', 'digispot-ai')}>
                      <X size={11} />
                    </button>
                  )}
                </span>
              )}
            </div>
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

          {lane === 'starter' && canEdit && (
            <div className="flex flex-wrap items-center gap-3">
              <p className="text-xs text-gray-500">{__('Free keyword ideas picked from your site’s topics. Remove any that don’t fit.', 'digispot-ai')}</p>
              <Button type="button" size="sm" variant="outline" disabled={starterBusy !== null} onClick={() => setStarterConfirm(true)}>
                {starterBusy === 'removing' ? <Loader2 size={14} className="animate-spin" /> : __('Remove all auto-suggested', 'digispot-ai')}
              </Button>
            </div>
          )}

          {error && <AppNotice variant="error" message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: load }} />}

          {selectable && (
            <AddonSelectionBar
              selected={asRows(selectedRows)}
              actions={addon.actions}
              hostActions={hostActions}
              statuses={addon.statuses}
              dataOf={addon.dataOf}
              onClear={() => setSelected(new Set())}
              reload={reloadAll}
            />
          )}

          {data.items.length === 0 ? (
            <p className="rounded-xl border border-dashed border-gray-200 px-4 py-8 text-center text-sm text-gray-500">
              {__('No saved keyword matches this filter.', 'digispot-ai')}
            </p>
          ) : (
            <div className={`relative overflow-x-auto rounded-xl border border-gray-200 bg-white ${loading ? 'opacity-60' : ''}`}>
              {addon.loaders}
              <table className="w-full text-sm">
                <thead className="border-b border-gray-200 bg-gray-50 text-xs text-gray-600">
                  <tr>
                    {selectable && (
                      <th className="w-8 py-2 pl-3 pr-0">
                        <input
                          type="checkbox"
                          className="h-3.5 w-3.5"
                          checked={allSelected}
                          onChange={() => setSelected(allSelected ? new Set() : new Set(data.items.map((r) => r.id)))}
                          aria-label={__('Select every keyword on this page', 'digispot-ai')}
                        />
                      </th>
                    )}
                    <th className="px-4 py-2 text-left font-semibold">{__('Keyword', 'digispot-ai')}</th>
                    {compact ? (
                      <th className="px-3 py-2 text-left font-semibold" title={__('Average position, impressions and clicks from Search Console.', 'digispot-ai')}>{__('GSC', 'digispot-ai')}</th>
                    ) : (
                      <>
                        <th className="px-3 py-2 text-right font-semibold" title={__('Average position in Google Search Console over the period. A rank check in Rankings is a single live search, so the two can differ.', 'digispot-ai')}>{__('Avg. position', 'digispot-ai')}</th>
                        <th className="px-3 py-2 text-right font-semibold">{__('Clicks', 'digispot-ai')}</th>
                        <th className="px-3 py-2 text-right font-semibold">{__('Impressions', 'digispot-ai')}</th>
                        <th className="px-3 py-2 text-left font-semibold">{__('Best page', 'digispot-ai')}</th>
                        <th className="px-3 py-2 text-left font-semibold">{sprintf(_x('Last %s days', '%s: days', 'digispot-ai'), 28)}</th>
                      </>
                    )}
                    {addon.columns.map((c) => (
                      <th key={c.id} title={c.title} className={`whitespace-nowrap px-3 py-2 font-semibold ${alignClass(c.align)}`}>
                        {c.label}
                      </th>
                    ))}
                    {!selectable && (
                      <th className="px-2 py-2">
                        <span className="sr-only">{__('Remove', 'digispot-ai')}</span>
                      </th>
                    )}
                  </tr>
                </thead>
                <tbody className="divide-y divide-gray-100">
                  {data.items.map((row) => (
                    <tr
                      key={row.id}
                      className={`hover:bg-gray-50 ${addon.detail ? 'cursor-pointer' : ''} ${selected.has(row.id) ? 'bg-brand-50/40' : ''}`}
                      onClick={addon.detail ? (e) => rowClick(e, row.id) : undefined}
                      onKeyDown={addon.detail ? (e) => e.key === 'Enter' && rowClick(e, row.id) : undefined}
                      tabIndex={addon.detail ? 0 : undefined}
                    >
                      {selectable && (
                        <td className="w-8 py-2 pl-3 pr-0">
                          <input
                            type="checkbox"
                            className="h-3.5 w-3.5"
                            checked={selected.has(row.id)}
                            onChange={() => toggle(row.id)}
                            aria-label={sprintf(_x('Select %s', '%s: keyword', 'digispot-ai'), row.keyword)}
                          />
                        </td>
                      )}
                      <td className="max-w-[16rem] px-4 py-2">
                        <div className="flex min-w-0 items-center gap-1.5">
                          <span className="truncate font-medium text-gray-900" title={row.keyword}>
                            {row.keyword}
                          </span>
                          {row.source === 'starter' && (
                            <span className="inline-flex shrink-0 items-center gap-0.5 rounded bg-gray-100 px-1 text-2xs text-gray-600" title={__('Auto-suggested: a free idea picked from your site’s topics.', 'digispot-ai')}>
                              <Sparkles size={10} aria-hidden />
                              {__('Auto-suggested', 'digispot-ai')}
                            </span>
                          )}
                        </div>
                        {row.target && (
                          <div className="truncate text-2xs text-gray-400" title={row.target.url}>
                            {sprintf(_x('Target: %s', '%s: page title', 'digispot-ai'), decodeEntities(row.target.title))}
                          </div>
                        )}
                      </td>
                      {compact ? (
                        <td className="whitespace-nowrap px-3 py-2" title={row.page?.url}>
                          {row.position !== null ? (
                            <div className="flex items-center gap-2">
                              <span className="min-w-[2.75rem] rounded bg-gray-100 px-1.5 py-0.5 text-center text-xs font-semibold tabular-nums text-gray-900">{row.position.toFixed(1)}</span>
                              <div className="text-2xs leading-tight tabular-nums text-gray-700">
                                <div>{row.impressions.toLocaleString()} <span className="text-gray-400">{__('impr', 'digispot-ai')}</span></div>
                                <div>{row.clicks.toLocaleString()} <span className="text-gray-400">{_n('click', 'clicks', row.clicks, 'digispot-ai')}</span></div>
                              </div>
                            </div>
                          ) : (
                            <span className="text-xs text-gray-400">{row.state === 'lost' ? __('Not seen', 'digispot-ai') : __('Not ranking', 'digispot-ai')}</span>
                          )}
                        </td>
                      ) : (
                        <>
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
                        </>
                      )}
                      {addon.columns.map((c) => (
                        <td key={c.id} className={`px-3 py-2 ${alignClass(c.align)}`}>
                          {addon.cell(c, row as unknown as Record<string, unknown>)}
                        </td>
                      ))}
                      {!selectable && (
                      <td className="whitespace-nowrap px-2 py-2 text-right">
                        {!canEdit ? null : confirmId === row.id ? (
                          <span className="inline-flex items-center gap-1.5 text-2xs">
                            <button type="button" onClick={() => remove(row.id)} className="font-semibold text-red-700 hover:underline">
                              {__('Remove', 'digispot-ai')}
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
                            aria-label={sprintf(_x('Remove %s from Your keywords', '%s: keyword', 'digispot-ai'), row.keyword)}
                            title={__('Remove from Your keywords (its saved history is deleted)', 'digispot-ai')}
                          >
                            <X size={13} />
                          </button>
                        )}
                      </td>
                      )}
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
          {openRow && addon.detail && (
            <AddonRowDetail
              detail={addon.detail}
              row={openRow as unknown as Record<string, unknown>}
              data={addon.dataOf(addon.detail.ext)}
              onClose={() => setOpenId(null)}
              onChanged={reloadAll}
              remove={async () => {
                const err = await removeMany([openRow.id])
                if (!err) {
                  setOpenId(null)
                  reloadAll()
                }
                return err
              }}
            />
          )}
          <p className="text-2xs text-gray-500">
            {sprintf(_x('Position is Google’s average for the period. A site can track up to %s keywords so this list stays fast.', '%s: limit', 'digispot-ai'), data.cap)}
          </p>
          <ConfirmDialog
            confirm={
              starterConfirm
                ? {
                    title: __('Remove all auto-suggested keywords', 'digispot-ai'),
                    message: __('Auto-suggested keywords are removed unless their Google rank is tracked, they are watched in AI answers or you researched them; those are kept.', 'digispot-ai'),
                    confirmText: __('Remove', 'digispot-ai'),
                    danger: true,
                  }
                : null
            }
            busy={starterBusy === 'removing'}
            onCancel={() => setStarterConfirm(false)}
            onConfirm={() => void removeAllStarter()}
          />
        </>
      )}
    </div>
  )
}
