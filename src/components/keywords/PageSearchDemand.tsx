import React, { createContext, useCallback, useContext, useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import {
  ArrowRight,
  BarChart3,
  ChevronDown,
  ChevronRight,
  Lightbulb,
  RefreshCw,
  Sparkles,
  Target,
  AlertTriangle,
} from 'lucide-react'
import { updateContent } from '../../api/pageContentApi'
import {
  getPageDemand,
  lookupKeyword,
  formatTermVolume,
  formatVolume,
  onPageLabel,
  demandErrorMessage,
  DEMAND_SOURCE_LABEL,
  type DemandInsight,
  type DemandTerm,
  type KeywordLookupData,
  type PageDemand,
} from '../../api/keywordPulseApi'
import { Skeleton } from '../ui/skeleton'
import {
  BILLING_URL,
  difficultyBand,
  formatCpcRange,
  formatTrend,
  creditsFromAccess,
  getStoredExact,
  intentLabel,
  researchErrorCopy,
  runExact,
  type CreditsResponse,
  type ExactKeyword,
} from '../../api/cloudKeywordsApi'
import { CrownIcon } from '../ui/premium-mark'
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { invalidateAccess } from '../../api/accessApi';
import { useAccess } from '../../hooks/useAccess';
import { interpolate } from '../../lib/i18n';

/**
 * Premium Digispot AI data for this card's rows: what the site already has (shown
 * without a new charge) and an "Exact data" action (no price on the button). Kept apart from the Keyword Pulse estimates —
 * premium figures always sit under the crown, never in the estimate columns.
 */
interface PremiumState {
  exact: Record<string, ExactKeyword>
  credits: CreditsResponse | null
  buying: string | null
  errors: Record<string, string>
  buy: (keyword: string) => void
}
const PremiumCtx = createContext<PremiumState | null>(null)

interface PageSearchDemandProps {
  postId: number
  /** Called after the focus keyword was changed from a row, so the page can re-read its analysis. */
  onFocusChanged?: (keyword: string) => void
}

type State =
  | { kind: 'loading' }
  | { kind: 'locked' }
  | { kind: 'error'; message: string }
  | { kind: 'ready'; data: PageDemand }

const INSIGHT_ICON: Record<DemandInsight['kind'], React.ReactNode> = {
  'top-term': <BarChart3 size={13} className="text-brand-600" />,
  'title-gap': <AlertTriangle size={13} className="text-amber-600" />,
  'vocabulary-gap': <Lightbulb size={13} className="text-amber-600" />,
  'focus-gap': <Target size={13} className="text-amber-600" />,
  'set-focus': <Target size={13} className="text-brand-600" />,
  'no-demand': <Lightbulb size={13} className="text-gray-500" />,
}

/**
 * SEO Audit → page detail: the searched keywords behind this page. One stored
 * batch lookup per page (focus/secondary keywords, Search Console queries,
 * title, H1, URL and content phrases); the table shows monthly searches,
 * where each term appears and what Google already shows the page for.
 */
export const PageSearchDemand: React.FC<PageSearchDemandProps> = ({ postId, onFocusChanged }) => {
  const [state, setState] = useState<State>({ kind: 'loading' })
  const [refreshing, setRefreshing] = useState(false)
  const [savingFocus, setSavingFocus] = useState<string | null>(null)
  const [focusOverride, setFocusOverride] = useState<string | null>(null)

  const load = useCallback(
    async (refresh = false) => {
      try {
        const data = await getPageDemand(postId, refresh)
        if (!data.connected) {
          setState({ kind: 'locked' })
          return
        }
        setState({ kind: 'ready', data })
      } catch (e) {
        setState({ kind: 'error', message: e instanceof Error ? e.message : demandErrorMessage(null) })
      }
    },
    [postId]
  )

  useEffect(() => {
    setState({ kind: 'loading' })
    setFocusOverride(null)
    load()
  }, [load])

  const refresh = async () => {
    setRefreshing(true)
    await load(true)
    setRefreshing(false)
  }

  const setFocus = async (keyword: string) => {
    setSavingFocus(keyword)
    try {
      await updateContent({ id: postId, type: 'post', changes: { meta: { focus_keyword: keyword } } }, 'generic')
      setFocusOverride(keyword)
      onFocusChanged?.(keyword)
    } catch {
      /* the row keeps its button; the user can retry */
    } finally {
      setSavingFocus(null)
    }
  }

  return (
    <div className="bg-white rounded-xl border border-gray-200/90 p-4 shadow-xs">
      <div className="flex flex-wrap items-center justify-between gap-2 pb-3 border-b border-gray-100 mb-3">
        <div className="flex items-center gap-2">
          <BarChart3 size={14} className="text-brand-600" />
          <h2 className="text-xs font-bold text-gray-900 uppercase tracking-wider">{__('Search demand', 'digispot-ai')}</h2>
          {state.kind === 'ready' && (
            <span className="text-2xs text-gray-500">
              {state.data.market_label}
              {state.data.market_guessed && (
                <>
                  {interpolate(__('(a guess — <link>set your market</link>)', 'digispot-ai'), { link: (c) => <Link to="/search-ai/keywords?tab=check" className="text-brand-600 hover:underline">{c}</Link> })}
                </>
              )}
            </span>
          )}
        </div>
        {state.kind === 'ready' && (
          <button
            type="button"
            onClick={refresh}
            disabled={refreshing || state.data.cooling_down}
            className="inline-flex items-center gap-1 rounded-md px-2 py-1 text-2xs font-semibold text-gray-600 hover:bg-gray-100 disabled:opacity-50"
            title={__('Re-read this page\'s phrases and look up any new ones', 'digispot-ai')}
          >
            <RefreshCw size={11} className={refreshing ? 'animate-spin' : ''} /> {__('Refresh', 'digispot-ai')}
          </button>
        )}
      </div>

      {state.kind === 'loading' && (
        <div className="space-y-2">
          <Skeleton className="h-4 w-2/3" />
          <Skeleton className="h-24 w-full rounded-lg" />
        </div>
      )}

      {state.kind === 'locked' && <LockedTeaser />}

      {state.kind === 'error' && <p className="text-xs text-gray-500">{state.message}</p>}

      {state.kind === 'ready' && (
        <DemandBody
          data={state.data}
          focus={focusOverride ?? state.data.focus_keyword}
          savingFocus={savingFocus}
          onSetFocus={setFocus}
        />
      )}
    </div>
  )
}

function LockedTeaser() {
  return (
    <div className="flex flex-col sm:flex-row sm:items-center gap-3">
      <p className="flex-1 text-xs text-gray-600">
        {__('See which searches this page can win — monthly searches for its focus keyword, Search Console queries, title and content phrases. Free with a Digispot account.', 'digispot-ai')}
      </p>
      <Link
        to="/settings/cloud"
        className="inline-flex items-center gap-1.5 self-start rounded-lg bg-brand-500 px-3 py-1.5 text-xs font-semibold text-white hover:shadow-md"
      >
        <Sparkles size={12} /> {__('Connect Digispot', 'digispot-ai')} <ArrowRight size={12} />
      </Link>
    </div>
  )
}

function DemandBody({
  data,
  focus,
  savingFocus,
  onSetFocus,
}: {
  data: PageDemand
  focus: string
  savingFocus: string | null
  onSetFocus: (keyword: string) => void
}) {
  if (data.status === 'unsupported') {
    return (
      <p className="text-xs text-gray-600">
        {interpolate(sprintf(_x('Search demand covers Australia, Canada, India, Ireland, New Zealand, Singapore, the UK and the US. This site points at %s — <link>choose a market</link> if you also target one of these.', '%s: this site\'s market', 'digispot-ai'), data.unsupported || __('another country', 'digispot-ai')), { link: (c) => <Link to="/search-ai/keywords?tab=check" className="text-brand-600 hover:underline">{c}</Link> })}
      </p>
    )
  }

  const hasRows = data.terms.length > 0 || data.stand_ins.length > 0
  const failed = data.error && (data.status === 'error' || data.status === 'stale' || !hasRows)

  return (
    <PremiumProvider keywords={[...data.terms, ...data.stand_ins].map((t) => t.keyword)} market={data.market}>
    <div className="space-y-3">
      {failed && <p className="text-xs text-amber-700">{demandErrorMessage(data.error)}</p>}
      {!hasRows && data.status === 'pending' && !failed && (
        <p className="text-xs text-gray-500">{__('This page\'s phrases have not been looked up yet. Refresh to look them up now.', 'digispot-ai')}</p>
      )}

      {data.insights.length > 0 && (
        <ul className="space-y-1.5">
          {data.insights.map((ins, i) => (
            <li key={i} className="flex items-start gap-2 text-xs text-gray-700">
              <span className="mt-px shrink-0">{INSIGHT_ICON[ins.kind]}</span>
              <span>{ins.text}</span>
            </li>
          ))}
        </ul>
      )}

      {data.terms.length > 0 && (
        <TermTable
          title={__('Searched phrases on this page', 'digispot-ai')}
          terms={data.terms}
          market={data.market}
          focus={focus}
          savingFocus={savingFocus}
          onSetFocus={onSetFocus}
        />
      )}

      {data.stand_ins.length > 0 && (
        <TermTable
          title={__('Closest searched forms', 'digispot-ai')}
          hint={__('These page phrases have no exact demand; searchers type these instead.', 'digispot-ai')}
          terms={data.stand_ins}
          market={data.market}
          focus={focus}
          savingFocus={savingFocus}
          onSetFocus={onSetFocus}
        />
      )}

      {data.unmatched.length > 0 && (
        <p className="text-2xs text-gray-500">
          <span className="font-semibold text-gray-600">{__('No measured demand:', 'digispot-ai')}</span> {data.unmatched.slice(0, 8).join(', ')}
          {data.unmatched.length > 8 ? ' ' + sprintf(_x('+%s more', '%s: number of other terms', 'digispot-ai'), data.unmatched.length - 8) : ''}
        </p>
      )}

      <p className="flex flex-wrap items-center gap-x-1 text-2xs text-gray-400">
        <span>
          {data.computed_at
            ? sprintf(_x('Keyword Pulse: free estimates for %1$s. Looked up %2$s.', '%1$s: market name, %2$s: date', 'digispot-ai'), data.market_label, new Date(data.computed_at).toLocaleDateString())
            : sprintf(_x('Keyword Pulse: free estimates for %s.', '%s: market name', 'digispot-ai'), data.market_label)}
        </span>
        <span className="inline-flex items-center gap-1">
          <CrownIcon size={10} /> {__('Keyword research: premium, more accurate, up-to-date data.', 'digispot-ai')}
        </span>
      </p>
    </div>
    </PremiumProvider>
  )
}

function PremiumProvider({ keywords, market, children }: { keywords: string[]; market: string; children: React.ReactNode }) {
  const [exact, setExact] = useState<Record<string, ExactKeyword>>({})
  const { access } = useAccess()
  const credits: CreditsResponse | null = useMemo(() => creditsFromAccess(access), [access])
  const [buying, setBuying] = useState<string | null>(null)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const key = keywords.join('|')

  useEffect(() => {
    let cancelled = false
    // Free read: exact rows this site already bought (the balance comes from useAccess).
    getStoredExact(keywords, market)
      .then((m) => !cancelled && setExact(m))
      .catch(() => {})
    return () => {
      cancelled = true
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key, market])

  const buy = async (keyword: string) => {
    setBuying(keyword)
    setErrors((e) => ({ ...e, [keyword]: '' }))
    try {
      const res = await runExact(keyword, market)
      if (res.ok && res.data) {
        setExact((m) => ({ ...m, [keyword]: res.data!.seed }))
        invalidateAccess()
      } else {
        setErrors((e) => ({ ...e, [keyword]: researchErrorCopy(res.error, res.message).text }))
      }
    } catch {
      setErrors((e) => ({ ...e, [keyword]: researchErrorCopy(undefined).text }))
    } finally {
      setBuying(null)
    }
  }

  return <PremiumCtx.Provider value={{ exact, credits, buying, errors, buy }}>{children}</PremiumCtx.Provider>
}

/** Crowned panel under an opened row: bought exact metrics, or the priced action to get them. */
function ExactPanel({ keyword }: { keyword: string }) {
  const p = useContext(PremiumCtx)
  if (!p || !p.credits?.connected) return null
  const x = p.exact[keyword]
  if (x) {
    const kd = difficultyBand(x.difficulty)
    const tone = kd ? { green: 'text-emerald-700', amber: 'text-amber-700', red: 'text-red-700' }[kd.tone] : 'text-gray-900'
    return (
      <div className="rounded-md border border-amber-200 bg-amber-50/40 px-2.5 py-2">
        <div className="mb-1 flex items-center gap-1 text-3xs font-semibold uppercase tracking-wider text-amber-800">
          <CrownIcon size={10} /> {__('Keyword research · premium, latest data', 'digispot-ai')}
        </div>
        <div className="grid grid-cols-2 sm:grid-cols-5 gap-x-4 gap-y-1 text-2xs">
          <Fact label={__('Searches/mo', 'digispot-ai')} value={formatTermVolume(x.volume)} />
          <Fact label={__('Difficulty', 'digispot-ai')} value={x.difficulty !== null ? `${Math.round(x.difficulty)} · ${kd?.label}` : '—'} className={tone} />
          <Fact label={__('CPC range', 'digispot-ai')} value={formatCpcRange(x)} />
          <Fact label={__('Trend y/y', 'digispot-ai')} value={formatTrend(x.trend_yearly)} />
          <Fact label={__('Intent', 'digispot-ai')} value={intentLabel(x.intent)} />
        </div>
      </div>
    )
  }
  const out = !!p.credits.data_credits && p.credits.data_credits.remaining < p.credits.costs.exact
  return (
    <div className="flex flex-wrap items-center gap-2 text-2xs">
      {p.credits.can_spend ? (
        <button
          type="button"
          onClick={() => p.buy(keyword)}
          disabled={p.buying !== null}
          className="inline-flex items-center gap-1 rounded-md border border-amber-200 bg-amber-50/70 px-2 py-0.5 font-semibold text-amber-800 hover:bg-amber-50 disabled:opacity-50"
          title={__('Premium: exact volume, keyword difficulty, CPC range, trend and intent', 'digispot-ai')}
        >
          <CrownIcon size={11} />
          {p.buying === keyword ? __('Getting exact data…', 'digispot-ai') : sprintf(_n('Exact data · %d credit', 'Exact data · %d credits', p.credits.costs.exact, 'digispot-ai'), p.credits.costs.exact)}
        </button>
      ) : (
        <span className="inline-flex items-center gap-1 text-gray-500">
          <CrownIcon size={11} /> {__('Premium exact data — ask a site administrator to fetch it.', 'digispot-ai')}
        </span>
      )}
      {out && (
        <a href={BILLING_URL} target="_blank" rel="noopener noreferrer" className="font-semibold text-amber-700 hover:underline">
          {__('Premium credits used up', 'digispot-ai')}
        </a>
      )}
      {p.errors[keyword] && <span className="text-amber-700">{p.errors[keyword]}</span>}
    </div>
  )
}

function Fact({ label, value, className = 'text-gray-900' }: { label: string; value: string; className?: string }) {
  return (
    <div>
      <div className="text-gray-500">{label}</div>
      <div className={`font-semibold tabular-nums ${className}`}>{value}</div>
    </div>
  )
}

/** Small crown after a keyword the site owns exact data for. */
function OwnedMark({ keyword }: { keyword: string }) {
  const p = useContext(PremiumCtx)
  if (!p?.exact[keyword]) return null
  return (
    <span className="ml-1 inline-flex align-middle" title={__('Exact data from Digispot AI — open the row to see it', 'digispot-ai')}>
      <CrownIcon size={11} />
    </span>
  )
}

function TermTable({
  title,
  hint,
  terms,
  market,
  focus,
  savingFocus,
  onSetFocus,
}: {
  title: string
  hint?: string
  terms: DemandTerm[]
  market: string
  focus: string
  savingFocus: string | null
  onSetFocus: (keyword: string) => void
}) {
  const [open, setOpen] = useState<string | null>(null)
  const [showAll, setShowAll] = useState(false)
  const showGsc = terms.some((t) => t.gsc)
  // Rows arrive strongest first (chosen/proven phrases, then most specific); a panel shows the head.
  const visible = showAll ? terms : terms.slice(0, VISIBLE_ROWS)
  return (
    <div className="rounded-lg border border-gray-200 overflow-hidden">
      <div className="px-3 py-2 bg-gray-50 border-b border-gray-200">
        <h3 className="text-2xs font-bold uppercase tracking-wider text-gray-600">{title}</h3>
        {hint && <p className="text-2xs text-gray-500 mt-0.5">{hint}</p>}
      </div>
      <div className="overflow-x-auto">
        <table className="w-full text-xs">
          <thead className="text-2xs text-gray-500 border-b border-gray-100">
            <tr>
              <th className="text-left px-3 py-1.5 font-semibold">{__('Keyword', 'digispot-ai')}</th>
              <th className="text-right px-3 py-1.5 font-semibold whitespace-nowrap">{__('Searches/mo', 'digispot-ai')}</th>
              <th className="text-left px-3 py-1.5 font-semibold whitespace-nowrap">{__('On page', 'digispot-ai')}</th>
              <th className="text-left px-3 py-1.5 font-semibold">{__('From', 'digispot-ai')}</th>
              {showGsc && <th className="text-right px-3 py-1.5 font-semibold whitespace-nowrap">{__('Google (impr · pos)', 'digispot-ai')}</th>}
              <th className="px-3 py-1.5" />
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {visible.map((t) => {
              const isOpen = open === t.keyword
              const isFocus = focus !== '' && (focus === t.keyword || focus === t.page_form)
              return (
                <React.Fragment key={t.keyword}>
                  <tr className="hover:bg-gray-50/70">
                    <td className="px-3 py-1.5">
                      <button
                        type="button"
                        onClick={() => setOpen(isOpen ? null : t.keyword)}
                        className="inline-flex items-center gap-1 text-left font-medium text-gray-900 hover:text-brand-700"
                        aria-expanded={isOpen}
                        title={__('Related searches and exact data', 'digispot-ai')}
                      >
                        {isOpen ? <ChevronDown size={12} /> : <ChevronRight size={12} className="text-gray-400" />}
                        {t.keyword}
                      </button>
                      <OwnedMark keyword={t.keyword} />
                      {t.brand && <span className="ml-1.5 rounded bg-gray-100 px-1 text-3xs font-semibold uppercase text-gray-500">{__('Brand', 'digispot-ai')}</span>}
                      {t.closest_to && <div className="pl-4 text-2xs text-gray-500">{sprintf(_x('for “%s”', '%s: closest to', 'digispot-ai'), t.closest_to)}</div>}
                      {t.page_form && <div className="pl-4 text-2xs text-gray-500">{sprintf(_x('page says “%s”', '%s: page form', 'digispot-ai'), t.page_form)}</div>}
                    </td>
                    <td className="px-3 py-1.5 text-right font-bold tabular-nums text-gray-900">{formatTermVolume(t.volume, t.volume_status)}</td>
                    <td className={`px-3 py-1.5 whitespace-nowrap ${onPageLabel(t.on_page) === 'Not used' ? 'text-amber-700' : 'text-gray-600'}`}>
                      {onPageLabel(t.on_page)}
                    </td>
                    <td className="px-3 py-1.5 text-gray-500 whitespace-nowrap">{DEMAND_SOURCE_LABEL[t.source] ?? __('Content', 'digispot-ai')}</td>
                    {showGsc && (
                      <td className="px-3 py-1.5 text-right tabular-nums text-gray-600 whitespace-nowrap">
                        {t.gsc ? `${t.gsc.impressions.toLocaleString()} · ${t.gsc.position ?? '—'}` : '—'}
                      </td>
                    )}
                    <td className="px-3 py-1.5 text-right whitespace-nowrap">
                      {isFocus ? (
                        <span className="inline-flex items-center gap-1 text-2xs font-semibold text-emerald-700">
                          <Target size={11} /> {__('Focus', 'digispot-ai')}
                        </span>
                      ) : (
                        // One word is rarely a target (and never unambiguous); brand terms are not targets.
                        !t.brand && t.keyword.includes(' ') && (
                          <button
                            type="button"
                            onClick={() => onSetFocus(t.keyword)}
                            disabled={savingFocus !== null}
                            className="rounded px-1.5 py-0.5 text-2xs font-semibold text-brand-600 hover:bg-brand-50 disabled:opacity-50"
                          >
                            {savingFocus === t.keyword ? __('Saving…', 'digispot-ai') : __('Set as focus', 'digispot-ai')}
                          </button>
                        )
                      )}
                    </td>
                  </tr>
                  {isOpen && (
                    <tr>
                      <td colSpan={showGsc ? 7 : 6} className="bg-gray-50/60 px-3 py-2 space-y-2">
                        <RelatedSearches keyword={t.keyword} market={market} />
                        <ExactPanel keyword={t.keyword} />
                      </td>
                    </tr>
                  )}
                </React.Fragment>
              )
            })}
          </tbody>
        </table>
      </div>
      {terms.length > VISIBLE_ROWS && (
        <button
          type="button"
          onClick={() => setShowAll(!showAll)}
          className="w-full border-t border-gray-100 px-3 py-1.5 text-2xs font-semibold text-brand-600 hover:bg-gray-50"
        >
          {showAll ? __('Show fewer', 'digispot-ai') : sprintf(_x('Show all %s', '%s: terms count', 'digispot-ai'), terms.length)}
        </button>
      )}
    </div>
  )
}

const VISIBLE_ROWS = 8

const relatedCache = new Map<string, KeywordLookupData | null>()

/** Related searches for one term (one lookup, cached on the site for a month). */
function RelatedSearches({ keyword, market }: { keyword: string; market: string }) {
  const key = `${market}:${keyword}`
  const [data, setData] = useState<KeywordLookupData | null | undefined>(relatedCache.get(key))
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    if (relatedCache.has(key)) return
    let cancelled = false
    lookupKeyword(keyword, market)
      .then((res) => {
        if (cancelled) return
        if (!res.ok && res.error !== 'NOT_FOUND') {
          setError(demandErrorMessage(res.error))
          return
        }
        const d = res.ok && res.data ? res.data : null
        relatedCache.set(key, d)
        setData(d)
      })
      .catch(() => !cancelled && setError(demandErrorMessage(null)))
    return () => {
      cancelled = true
    }
  }, [key, keyword, market])

  if (error) return <p className="text-2xs text-amber-700">{error}</p>
  if (data === undefined) return <Skeleton className="h-6 w-full" />
  const similar = (data?.similar ?? [])
    .slice()
    .sort((a, b) => (b.metrics.searchVolume ?? -1) - (a.metrics.searchVolume ?? -1))
    .slice(0, 8)
  if (similar.length === 0) return <p className="text-2xs text-gray-500">{__('No related searches in the dataset.', 'digispot-ai')}</p>
  const max = Math.max(...similar.map((s) => s.metrics.searchVolume ?? 0), 1)
  return (
    <div className="space-y-1">
      <div className="text-3xs font-semibold uppercase tracking-wider text-gray-400">{__('Related searches · Keyword Pulse (free estimates)', 'digispot-ai')}</div>
      {similar.map((s) => (
        <div key={s.metrics.keyword} className="grid grid-cols-[1fr_auto] items-center gap-3 text-2xs">
          <div className="relative min-w-0">
            <div className="absolute inset-y-0 left-0 rounded bg-brand-100/70" style={{ width: `${Math.round(((s.metrics.searchVolume ?? 0) / max) * 100)}%` }} aria-hidden />
            <span className="relative px-1 text-gray-800 truncate block">{s.metrics.keyword}</span>
          </div>
          <span className="font-semibold tabular-nums text-gray-900">{formatVolume(s.metrics)}</span>
        </div>
      ))}
    </div>
  )
}

export default PageSearchDemand
