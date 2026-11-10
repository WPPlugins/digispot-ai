import { useCallback, useEffect, useMemo, useState, type ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { ArrowRight, ChevronLeft, ChevronRight, ExternalLink, Loader2, Lock, Plus } from 'lucide-react'
import { __, _n, _x, sprintf } from '@wordpress/i18n'
import { Card } from '../ui/card'
import { Button } from '../ui/button'
import { Skeleton } from '../ui/skeleton'
import AppNotice from '../ui/app-notice'
import { getConnectionStatus, getGSCTopKeywords, type GSCKeyword } from '../../api/googleApi'
import { isGoogleMetricsReady } from '../../lib/googleMetricsReady'
import { formatCpc, formatVolume, normalizeKeyword } from '../../api/keywordPulseApi'
import { getRivalKeywords, normalizeTracked, trackKeywords, type RivalKeyword, type TrackAddResult } from '../../api/trackedKeywordsApi'
import { CrownIcon } from '../ui/premium-mark'
import { decodeEntities } from '../../lib/utils'
import { refreshTrackedSet, useTrackedSet } from './useTrackedSet'
import { TrackRankLink } from '../pro/TrackInRankings'
import { useKeywordVolumes } from './useKeywordVolumes'

/** Search Console gives query-level rows for the last 7 days only; 100 is the endpoint's cap. */
const GSC_LIMIT = 100
const PER_PAGE = 25
const TOP_BY_CLICKS = 20

export type PotentialSource = 'gsc' | 'rivals' | 'phrases' | 'pages'

export interface PotentialState {
  loading: boolean
  error: string | null
  /** False when Search Console is not connected (or has no property picked). */
  gscConnected: boolean | null
  /** Search Console queries that are not in Your keywords yet. */
  rows: GSCKeyword[]
  /** False when this person cannot add keywords (module off or no edit access). */
  canAdd: boolean
  reload: () => void
}

/**
 * Search Console queries that show the site but are not saved yet. Loaded once by the Keywords
 * page so the Potential tab can show its count before it is opened.
 */
export function usePotentialKeywords(): PotentialState {
  const tracked = useTrackedSet()
  const [all, setAll] = useState<GSCKeyword[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [gscConnected, setGscConnected] = useState<boolean | null>(null)

  const load = useCallback(() => {
    let alive = true
    setLoading(true)
    setError(null)
    ;(async () => {
      try {
        const ok = isGoogleMetricsReady(await getConnectionStatus('gsc'))
        if (!alive) return
        setGscConnected(ok)
        setAll(ok ? (await getGSCTopKeywords('7d', GSC_LIMIT)).keywords ?? [] : [])
      } catch (e) {
        if (alive) setError(e instanceof Error ? e.message : __('Could not load potential keywords right now.', 'digispot-ai'))
      } finally {
        if (alive) setLoading(false)
      }
    })()
    return () => {
      alive = false
    }
  }, [])

  useEffect(load, [load])

  const rows = useMemo(
    () => (tracked.status === 'ready' ? all.filter((r) => !tracked.set.has(normalizeTracked(r.query))) : all),
    [all, tracked],
  )
  return { loading: loading || tracked.status === 'loading', error, gscConnected, rows, canAdd: tracked.status === 'ready', reload: load }
}

const SOURCES: Array<{ id: PotentialSource; label: string }> = [
  { id: 'gsc', label: __('Search Console', 'digispot-ai') },
  { id: 'rivals', label: __('Rivals’ keywords', 'digispot-ai') },
  { id: 'phrases', label: __('Phrases you use', 'digispot-ai') },
  { id: 'pages', label: __('Page demand', 'digispot-ai') },
]

/** Rivals' keywords come from an add-on that tracks competitors; free alone shows the source only with Pro teasers on. */
function rivalsOffered(): boolean {
  const d = window.digispotAiData
  return !!(d?.addons?.['digispot-ai-pro'] || d?.proTeasers)
}

const INTENT_LABEL: Record<string, string> = {
  informational: __('Informational', 'digispot-ai'),
  commercial: __('Commercial', 'digispot-ai'),
  transactional: __('Transactional', 'digispot-ai'),
  navigational: __('Navigational', 'digispot-ai'),
}

/** Rivals' keywords: what tracked competitors rank for that is not in Your keywords yet. */
function useRivalKeywords(enabled: boolean) {
  const tracked = useTrackedSet()
  const [data, setData] = useState<{ provided: boolean; rows: RivalKeyword[] } | null>(null)
  const [error, setError] = useState<string | null>(null)
  const load = useCallback(() => {
    if (!enabled) return
    setError(null)
    getRivalKeywords()
      .then((d) => setData({ provided: d.provided, rows: d.rows ?? [] }))
      .catch((e) => setError(e instanceof Error ? e.message : __('Could not load rival keywords right now.', 'digispot-ai')))
  }, [enabled])
  useEffect(load, [load])
  const rows = useMemo(
    () => (data && tracked.status === 'ready' ? data.rows.filter((r) => !tracked.set.has(normalizeTracked(r.keyword))) : data?.rows ?? []),
    [data, tracked],
  )
  return { loading: enabled && !data && !error, error, provided: data?.provided ?? null, rows, reload: load }
}

function addedLine(res: TrackAddResult): string {
  if (res.over_cap) {
    return sprintf(_n('%1$s was left out: a site can save up to %2$s keywords.', '%1$s were left out: a site can save up to %2$s keywords.', res.over_cap, 'digispot-ai'), res.over_cap, res.cap)
  }
  return sprintf(_n('%s keyword is in Your keywords. Adding is free.', '%s keywords are in Your keywords. Adding is free.', res.added + res.existing, 'digispot-ai'), res.added + res.existing)
}

/**
 * Keywords → Potential: searches Google already shows this site for that are not in Your
 * keywords yet (Search Console), next to the phrases the pages use and each page's search
 * demand. Nothing is added until the owner picks it; adding is free.
 */
export default function PotentialKeywordsView({
  state,
  source,
  onSource,
  onSaved,
  onViewSaved,
  renderSource,
}: {
  state: PotentialState
  source: PotentialSource
  onSource: (s: PotentialSource) => void
  /** After keywords were added (refresh counts). */
  onSaved: () => void
  onViewSaved: () => void
  /** Body for the non-Search Console sources (rendered by the Keywords page). */
  renderSource: (s: Exclude<PotentialSource, 'gsc' | 'rivals'>) => ReactNode
}) {
  const { rows, loading, error, gscConnected, canAdd, reload } = state
  const offerRivals = rivalsOffered()
  const rivals = useRivalKeywords(offerRivals)
  const [page, setPage] = useState(1)
  const [selected, setSelected] = useState<Set<string>>(new Set())
  const [busy, setBusy] = useState<Set<string>>(new Set())
  const [note, setNote] = useState<{ variant: 'success' | 'warning' | 'error'; message: string } | null>(null)

  const totalPages = Math.max(1, Math.ceil(rows.length / PER_PAGE))
  const current = Math.min(page, totalPages)
  const visible = useMemo(() => rows.slice((current - 1) * PER_PAGE, current * PER_PAGE), [rows, current])
  // Free estimates for the rows on screen only, so a page view never spends more than it shows.
  const volumes = useKeywordVolumes(source === 'gsc' ? visible.map((r) => r.query) : [])
  const topByClicks = useMemo(
    () => [...rows].filter((r) => r.clicks > 0).sort((a, b) => b.clicks - a.clicks).slice(0, TOP_BY_CLICKS).map((r) => r.query),
    [rows],
  )
  const selectedKeywords = rows.filter((r) => selected.has(r.query)).map((r) => r.query)

  const add = async (keywords: string[]) => {
    if (!keywords.length) return
    setBusy((b) => new Set([...b, ...keywords]))
    setNote(null)
    try {
      const res = await trackKeywords(keywords, { source: 'suggested' })
      setNote({ variant: res.over_cap ? 'warning' : 'success', message: addedLine(res) })
      setSelected(new Set())
      refreshTrackedSet()
      onSaved()
    } catch (e) {
      setNote({ variant: 'error', message: e instanceof Error ? e.message : __('Could not add. Nothing was changed.', 'digispot-ai') })
    } finally {
      setBusy((b) => new Set([...b].filter((k) => !keywords.includes(k))))
    }
  }

  const toggle = (q: string) =>
    setSelected((prev) => {
      const next = new Set(prev)
      if (next.has(q)) next.delete(q)
      else next.add(q)
      return next
    })

  const sourceTabs = (
    <div role="tablist" aria-label={__('Potential keyword source', 'digispot-ai')} className="flex items-center gap-1">
      {SOURCES.filter((s) => s.id !== 'rivals' || offerRivals).map((s) => (
        <button
          key={s.id}
          type="button"
          role="tab"
          aria-selected={source === s.id}
          onClick={() => onSource(s.id)}
          className={`whitespace-nowrap rounded-md px-2.5 py-1 text-xs font-medium transition-colors ${source === s.id ? 'bg-gray-100 text-gray-900' : 'text-gray-500 hover:text-gray-900'}`}
        >
          {s.label}
          {s.id === 'gsc' && gscConnected && !loading && <span className="ml-1 tabular-nums text-gray-400">{rows.length}</span>}
          {s.id === 'rivals' && rivals.provided && <span className="ml-1 tabular-nums text-gray-400">{rivals.rows.length}</span>}
        </button>
      ))}
    </div>
  )

  const gscBody = loading ? (
    <div className="space-y-2 p-4" aria-busy="true">
      {Array.from({ length: 6 }, (_, i) => (
        <Skeleton key={i} className="h-7 w-full" />
      ))}
    </div>
  ) : error ? (
    <div className="p-4">
      <AppNotice variant="error" message={__('Could not load potential keywords right now.', 'digispot-ai')} action={{ label: __('Retry', 'digispot-ai'), onClick: reload }} />
    </div>
  ) : gscConnected === false ? (
    <div className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-6 text-sm text-gray-600">
      <span>{__('Connect Search Console to see the searches that already show your site.', 'digispot-ai')}</span>
      <Link to="/settings/connections" className="inline-flex items-center gap-1 text-sm font-semibold text-brand-600 hover:text-brand-700">
        {__('Connect Search Console', 'digispot-ai')} <ArrowRight size={14} />
      </Link>
    </div>
  ) : rows.length === 0 ? (
    <p className="px-4 py-6 text-sm text-gray-600">
      {__('No new Search Console queries to add. Your connection is live, so new searches appear here as Google reports them.', 'digispot-ai')}
    </p>
  ) : (
    <div className="overflow-x-auto">
      <table className="w-full text-sm">
        <thead className="border-b border-gray-200 bg-gray-50 text-xs text-gray-600">
          <tr>
            {canAdd && (
              <th className="w-8 px-3 py-2">
                <input
                  type="checkbox"
                  aria-label={__('Select all on this page', 'digispot-ai')}
                  checked={visible.length > 0 && visible.every((r) => selected.has(r.query))}
                  onChange={(e) =>
                    setSelected((prev) => {
                      const next = new Set(prev)
                      visible.forEach((r) => (e.target.checked ? next.add(r.query) : next.delete(r.query)))
                      return next
                    })
                  }
                />
              </th>
            )}
            <th className="px-3 py-2 text-left font-semibold">{__('Keyword', 'digispot-ai')}</th>
            <th className="px-3 py-2 text-right font-semibold" title={__('Searches per month and what advertisers pay per click. Free estimates are rounded.', 'digispot-ai')}>
              {__('Market data', 'digispot-ai')}
            </th>
            <th className="px-3 py-2 text-left font-semibold" title={__('The page of yours Google shows for this search.', 'digispot-ai')}>
              {__('Google shows', 'digispot-ai')}
            </th>
            <th className="px-3 py-2 text-right font-semibold" title={__('Average position in Google Search Console over the period. A rank check in Rankings is a single live search, so the two can differ.', 'digispot-ai')}>{__('Avg. position', 'digispot-ai')}</th>
            <th className="px-3 py-2 text-right font-semibold">{__('Impressions', 'digispot-ai')}</th>
            <th className="px-3 py-2 text-right font-semibold">{__('Clicks', 'digispot-ai')}</th>
            {canAdd && (
              <th className="px-3 py-2">
                <span className="sr-only">{__('Save', 'digispot-ai')}</span>
              </th>
            )}
          </tr>
        </thead>
        <tbody className="divide-y divide-gray-100">
          {visible.map((r) => {
            const m = volumes.byKeyword[normalizeKeyword(r.query)]
            const page = r.pages?.[0]
            const adding = busy.has(r.query)
            return (
              <tr key={r.query} className="group hover:bg-gray-50">
                {canAdd && (
                  <td className="px-3 py-2">
                    <input type="checkbox" aria-label={sprintf(_x('Select %s', '%s: keyword', 'digispot-ai'), r.query)} checked={selected.has(r.query)} onChange={() => toggle(r.query)} />
                  </td>
                )}
                <td className="max-w-[16rem] px-3 py-2">
                  <div className="truncate font-medium text-gray-900" title={r.query}>
                    {r.query}
                  </div>
                </td>
                <td className="whitespace-nowrap px-3 py-2 text-right tabular-nums">
                  {m ? (
                    <>
                      <span className="text-gray-600">~{formatVolume(m)}</span>
                      <span className="ml-2 text-2xs text-gray-400">{formatCpc(m.cpc)}</span>
                    </>
                  ) : (
                    <span className="text-xs text-gray-300">—</span>
                  )}
                </td>
                <td className="max-w-[14rem] px-3 py-2">
                  {page ? (
                    page.post_id ? (
                      <Link to={`/seo-audit/${page.post_id}`} className="block truncate text-xs text-gray-800 hover:text-brand-700" title={page.url}>
                        {decodeEntities(page.title ?? '') || page.url}
                      </Link>
                    ) : (
                      <a href={page.url} target="_blank" rel="noopener noreferrer" className="block truncate text-xs text-gray-800 hover:text-brand-700">
                        {page.url}
                      </a>
                    )
                  ) : (
                    <span className="text-xs text-gray-300">—</span>
                  )}
                </td>
                <td className="px-3 py-2 text-right font-semibold tabular-nums text-gray-900">{r.position ? r.position.toFixed(1) : '—'}</td>
                <td className="px-3 py-2 text-right tabular-nums text-gray-600">{r.impressions.toLocaleString()}</td>
                <td className="px-3 py-2 text-right tabular-nums text-gray-800">{r.clicks.toLocaleString()}</td>
                {canAdd && (
                  <td className="whitespace-nowrap px-3 py-2 text-right">
                    <TrackRankLink keywords={[r.query]} className="mr-1.5 opacity-0 transition-opacity focus-visible:opacity-100 group-focus-within:opacity-100 group-hover:opacity-100" />
                    <button
                      type="button"
                      onClick={() => void add([r.query])}
                      disabled={adding}
                      title={__('Saves it to Your keywords. Free.', 'digispot-ai')}
                      aria-label={sprintf(_x('Save %s', '%s: keyword', 'digispot-ai'), r.query)}
                      className="inline-flex items-center gap-0.5 rounded border border-gray-200 px-1.5 py-px text-2xs font-semibold text-gray-600 hover:border-brand-300 hover:text-brand-700 disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40"
                    >
                      {adding ? <Loader2 size={11} className="animate-spin" aria-hidden /> : <Plus size={11} aria-hidden />}
                      {__('Save', 'digispot-ai')}
                    </button>
                  </td>
                )}
              </tr>
            )
          })}
        </tbody>
      </table>
      {totalPages > 1 && (
        <div className="flex items-center justify-between border-t border-gray-100 px-4 py-2 text-xs text-gray-600">
          <span>{sprintf(_x('Page %1$s of %2$s (%3$s keywords)', '%1$s: page, %2$s: total pages, %3$s: total', 'digispot-ai'), current, totalPages, rows.length)}</span>
          <div className="flex gap-1">
            <button type="button" disabled={current <= 1} onClick={() => setPage(current - 1)} className="rounded p-1 hover:bg-gray-100 disabled:opacity-40" aria-label={__('Previous page', 'digispot-ai')}>
              <ChevronLeft size={14} />
            </button>
            <button type="button" disabled={current >= totalPages} onClick={() => setPage(current + 1)} className="rounded p-1 hover:bg-gray-100 disabled:opacity-40" aria-label={__('Next page', 'digispot-ai')}>
              <ChevronRight size={14} />
            </button>
          </div>
        </div>
      )}
    </div>
  )

  return (
    <Card className="overflow-hidden">
      <div className="flex flex-wrap items-center gap-3 border-b border-gray-200 px-4 py-2.5">
        <div className="min-w-0">
          <h3 className="text-sm font-semibold text-gray-900">{__('Potential keywords', 'digispot-ai')}</h3>
          <p className="text-xs text-gray-500">
            {source === 'gsc'
              ? __('Google already shows your site for these searches. Save the relevant ones to Your keywords — it is free.', 'digispot-ai')
              : source === 'rivals'
                ? __('Searches your tracked competitors rank for that are not in your list yet. Save the relevant ones to Your keywords — it is free.', 'digispot-ai')
              : source === 'phrases'
                ? __('The phrases your pages repeat most, read by the SEO audit. Overlap: several pages lead with the same phrase and may compete for one search.', 'digispot-ai')
                : __('Estimated monthly searches and cost per click for the main phrase of each page. Free with a Digispot account.', 'digispot-ai')}
          </p>
        </div>
        {source === 'gsc' && canAdd && rows.length > 0 && (
          <div className="ml-auto flex items-center gap-2">
            <Button size="sm" variant="outline" disabled={selectedKeywords.length === 0 || busy.size > 0} onClick={() => void add(selectedKeywords)}>
              {selectedKeywords.length > 0
                ? sprintf(_x('Save selected (%s)', '%s: number selected', 'digispot-ai'), selectedKeywords.length)
                : __('Save selected', 'digispot-ai')}
            </Button>
            {selectedKeywords.length > 0 && (
              <TrackRankLink keywords={selectedKeywords} variant="button" label={sprintf(_x('Track rank (%s)', '%s: number selected', 'digispot-ai'), selectedKeywords.length)} />
            )}
            <Button size="sm" variant="outline" disabled={topByClicks.length === 0 || busy.size > 0} onClick={() => void add(topByClicks)}>
              {sprintf(_x('Save top %s by clicks', '%s: number of keywords', 'digispot-ai'), TOP_BY_CLICKS)}
            </Button>
          </div>
        )}
        <div className={source === 'gsc' && canAdd && rows.length > 0 ? '' : 'ml-auto'}>{sourceTabs}</div>
      </div>
      {note && (
        <div className="border-b border-gray-100 px-4 py-2">
          <AppNotice
            variant={note.variant}
            message={note.message}
            onDismiss={() => setNote(null)}
            action={note.variant === 'success' ? { label: __('View', 'digispot-ai'), onClick: onViewSaved } : undefined}
          />
        </div>
      )}
      {source === 'gsc' ? (
        gscBody
      ) : source === 'rivals' ? (
        <RivalKeywordsBody state={rivals} canAdd={canAdd} busy={busy} onAdd={(k) => void add(k)} />
      ) : (
        <div className="p-4">{renderSource(source)}</div>
      )}
    </Card>
  )
}

/** Potential › Rivals' keywords (as the desktop app lists them: keyword, searches, the rival and where it ranks). */
function RivalKeywordsBody({
  state,
  canAdd,
  busy,
  onAdd,
}: {
  state: ReturnType<typeof useRivalKeywords>
  canAdd: boolean
  busy: Set<string>
  onAdd: (keywords: string[]) => void
}) {
  const [page, setPage] = useState(1)
  const [selected, setSelected] = useState<Set<string>>(new Set())
  const { rows } = state
  const totalPages = Math.max(1, Math.ceil(rows.length / PER_PAGE))
  const current = Math.min(page, totalPages)
  const visible = rows.slice((current - 1) * PER_PAGE, current * PER_PAGE)
  const picked = rows.filter((r) => selected.has(r.keyword)).map((r) => r.keyword)
  const pro = !!window.digispotAiData?.addons?.['digispot-ai-pro']

  if (state.loading) {
    return (
      <div className="space-y-2 p-4" aria-busy="true">
        {Array.from({ length: 6 }, (_, i) => (
          <Skeleton key={i} className="h-7 w-full" />
        ))}
      </div>
    )
  }
  if (state.error) {
    return (
      <div className="p-4">
        <AppNotice variant="error" message={__('Could not load rival keywords right now.', 'digispot-ai')} action={{ label: __('Retry', 'digispot-ai'), onClick: state.reload }} />
      </div>
    )
  }
  if (!state.provided) {
    return (
      <div className="flex flex-wrap items-center gap-3 px-4 py-5 text-sm">
        <Lock size={16} className="text-amber-600" aria-hidden />
        <span className="text-gray-600">{__('Rival keywords appear here once you track competitors.', 'digispot-ai')}</span>
        <Link to="/search-ai/competitors" className="ml-auto inline-flex items-center gap-1 text-sm font-semibold text-brand-600 hover:text-brand-700">
          {!pro && <CrownIcon size={12} />}
          {pro ? __('Open Competitors', 'digispot-ai') : __('See Competitors in Pro', 'digispot-ai')}
          <ArrowRight size={14} />
        </Link>
      </div>
    )
  }
  if (rows.length === 0) {
    return (
      <p className="px-4 py-6 text-sm text-gray-600">
        {__('No rival keywords to show. Add competitors in', 'digispot-ai')}{' '}
        <Link to="/search-ai/competitors" className="font-semibold text-brand-600 hover:text-brand-700">
          {__('Competitors', 'digispot-ai')}
        </Link>{' '}
        {__('to see what they rank for that you do not.', 'digispot-ai')}
      </p>
    )
  }
  return (
    <div className="overflow-x-auto">
      {canAdd && (
        <div className="flex items-center gap-2 border-b border-gray-100 px-4 py-2">
          <Button size="sm" variant="outline" disabled={picked.length === 0 || busy.size > 0} onClick={() => { onAdd(picked); setSelected(new Set()) }}>
            {picked.length > 0 ? sprintf(_x('Save selected (%s)', '%s: number selected', 'digispot-ai'), picked.length) : __('Save selected', 'digispot-ai')}
          </Button>
        </div>
      )}
      <table className="w-full text-sm">
        <thead className="border-b border-gray-200 bg-gray-50 text-xs text-gray-600">
          <tr>
            {canAdd && (
              <th className="w-8 px-3 py-2">
                <input
                  type="checkbox"
                  aria-label={__('Select all on this page', 'digispot-ai')}
                  checked={visible.length > 0 && visible.every((r) => selected.has(r.keyword))}
                  onChange={(e) =>
                    setSelected((prev) => {
                      const next = new Set(prev)
                      visible.forEach((r) => (e.target.checked ? next.add(r.keyword) : next.delete(r.keyword)))
                      return next
                    })
                  }
                />
              </th>
            )}
            <th className="px-3 py-2 text-left font-semibold">{__('Keyword', 'digispot-ai')}</th>
            <th className="px-3 py-2 text-right font-semibold" title={__('Searches per month, from the competitor research.', 'digispot-ai')}>{__('Searches', 'digispot-ai')}</th>
            <th className="px-3 py-2 text-left font-semibold" title={__('The tracked competitor ranking best for it, and where.', 'digispot-ai')}>{__('Rival', 'digispot-ai')}</th>
            <th className="px-3 py-2 text-left font-semibold">{__('Intent', 'digispot-ai')}</th>
            {canAdd && (
              <th className="px-3 py-2">
                <span className="sr-only">{__('Save', 'digispot-ai')}</span>
              </th>
            )}
          </tr>
        </thead>
        <tbody className="divide-y divide-gray-100">
          {visible.map((r) => {
            const adding = busy.has(r.keyword)
            const domain = r.domain.replace(/^www\./, '')
            return (
              <tr key={r.keyword} className="hover:bg-gray-50">
                {canAdd && (
                  <td className="px-3 py-2">
                    <input
                      type="checkbox"
                      aria-label={sprintf(_x('Select %s', '%s: keyword', 'digispot-ai'), r.keyword)}
                      checked={selected.has(r.keyword)}
                      onChange={() =>
                        setSelected((prev) => {
                          const next = new Set(prev)
                          if (next.has(r.keyword)) next.delete(r.keyword)
                          else next.add(r.keyword)
                          return next
                        })
                      }
                    />
                  </td>
                )}
                <td className="max-w-[18rem] px-3 py-2">
                  <div className="truncate font-medium text-gray-900" title={r.keyword}>
                    {r.keyword}
                  </div>
                </td>
                <td className="whitespace-nowrap px-3 py-2 text-right tabular-nums text-gray-800">{r.volume !== null ? r.volume.toLocaleString() : <span className="text-xs text-gray-300">—</span>}</td>
                <td className="max-w-[16rem] px-3 py-2">
                  <span className="inline-flex min-w-0 items-center gap-1.5 text-xs" title={sprintf(_x('%1$s ranks #%2$s', '%1$s: domain, %2$s: position', 'digispot-ai'), domain, r.position)}>
                    <span className="truncate text-gray-800">{domain}</span>
                    <span className="shrink-0 tabular-nums text-gray-500">#{r.position}</span>
                    {r.url && (
                      <a href={r.url} target="_blank" rel="noopener noreferrer" className="shrink-0 text-gray-400 hover:text-brand-700" aria-label={sprintf(_x('Open the page %s ranks with', '%s: domain', 'digispot-ai'), domain)}>
                        <ExternalLink size={11} />
                      </a>
                    )}
                  </span>
                </td>
                <td className="whitespace-nowrap px-3 py-2 text-xs text-gray-600">{r.intent ? INTENT_LABEL[r.intent] ?? r.intent : '—'}</td>
                {canAdd && (
                  <td className="whitespace-nowrap px-3 py-2 text-right">
                    <button
                      type="button"
                      onClick={() => onAdd([r.keyword])}
                      disabled={adding}
                      title={__('Saves it to Your keywords. Free.', 'digispot-ai')}
                      aria-label={sprintf(_x('Save %s', '%s: keyword', 'digispot-ai'), r.keyword)}
                      className="inline-flex items-center gap-0.5 rounded border border-gray-200 px-1.5 py-px text-2xs font-semibold text-gray-600 hover:border-brand-300 hover:text-brand-700 disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40"
                    >
                      {adding ? <Loader2 size={11} className="animate-spin" aria-hidden /> : <Plus size={11} aria-hidden />}
                      {__('Save', 'digispot-ai')}
                    </button>
                  </td>
                )}
              </tr>
            )
          })}
        </tbody>
      </table>
      {totalPages > 1 && (
        <div className="flex items-center justify-between border-t border-gray-100 px-4 py-2 text-xs text-gray-600">
          <span>{sprintf(_x('Page %1$s of %2$s (%3$s keywords)', '%1$s: page, %2$s: total pages, %3$s: total', 'digispot-ai'), current, totalPages, rows.length)}</span>
          <div className="flex gap-1">
            <button type="button" disabled={current <= 1} onClick={() => setPage(current - 1)} className="rounded p-1 hover:bg-gray-100 disabled:opacity-40" aria-label={__('Previous page', 'digispot-ai')}>
              <ChevronLeft size={14} />
            </button>
            <button type="button" disabled={current >= totalPages} onClick={() => setPage(current + 1)} className="rounded p-1 hover:bg-gray-100 disabled:opacity-40" aria-label={__('Next page', 'digispot-ai')}>
              <ChevronRight size={14} />
            </button>
          </div>
        </div>
      )}
    </div>
  )
}
