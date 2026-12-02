import { useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { ArrowRight, Check, Copy, Info, RefreshCw, Search } from 'lucide-react'
import { Card, CardContent } from '../ui/card'
import { Button } from '../ui/button'
import { Skeleton } from '../ui/skeleton'
import { normalizeKeyword, formatTermVolume } from '../../api/keywordPulseApi'
import {
  BILLING_URL,
  difficultyBand,
  formatCpcRange,
  formatTrend,
  creditsFromAccess,
  getStoredResearch,
  getTrend,
  intentLabel,
  researchErrorCopy,
  runResearch,
  serpFeatureLabel,
  type CreditsResponse,
  type ExactKeyword,
  type ResearchResponse,
} from '../../api/cloudKeywordsApi'
import { CrownIcon, PremiumChip } from '../ui/premium-mark'
import { __, _x, sprintf } from '@wordpress/i18n';
import { invalidateAccess } from '../../api/accessApi';
import { useAccess } from '../../hooks/useAccess';
import { ConfirmDialog } from '../../sdk/AddonColumns';
const RECENT_KEY = 'digispot_cloud_kw_recent'
const RECENT_MAX = 8
const RELATED_KEYWORD_PLANS = new Set(['STARTER', 'PROFESSIONAL', 'AGENCY'])

function readRecent(): string[] {
  try {
    const arr = JSON.parse(window.localStorage.getItem(RECENT_KEY) || '[]') as unknown
    return Array.isArray(arr) ? arr.filter((x): x is string => typeof x === 'string').slice(0, RECENT_MAX) : []
  } catch {
    return []
  }
}

function rememberRecent(keyword: string): string[] {
  const next = [keyword, ...readRecent().filter((k) => k !== keyword)].slice(0, RECENT_MAX)
  try {
    window.localStorage.setItem(RECENT_KEY, JSON.stringify(next))
  } catch {
    /* private mode */
  }
  return next
}

const TONE = { green: 'text-emerald-700', amber: 'text-amber-700', red: 'text-red-700' } as const

/**
 * Search & AI → Keywords → ♛ Discover: exact, live data from Digispot AI for one
 * keyword — difficulty, CPC range, 12-month trend, SERP features, intent and related
 * keywords. Everything this site researched opens again without a new charge; a new
 * keyword or a refresh is an explicit action: the button names the cost and a confirm
 * shows it with the balance left before anything is spent. `initialKeyword` comes from Check a keyword's
 * "Get exact data" link and is looked up in the stored results only.
 */
export default function CloudResearchView({ market, marketLabel, initialKeyword }: { market: string; marketLabel: string; initialKeyword?: string }) {
  const { access } = useAccess()
  const credits: CreditsResponse | null = useMemo(() => creditsFromAccess(access), [access])
  const [query, setQuery] = useState(initialKeyword ?? '')
  const [recent, setRecent] = useState<string[]>(() => readRecent())
  const [result, setResult] = useState<ResearchResponse | null>(null)
  const [loading, setLoading] = useState(false)
  // A paid lookup waiting for the person to confirm the cost.
  const [ask, setAsk] = useState<{ keyword: string; refresh: boolean } | null>(null)

  // Show what the site already owns for a keyword, without spending.
  const showStored = async (raw: string) => {
    const kw = normalizeKeyword(raw)
    if (kw.length < 3) return
    setQuery(raw)
    setLoading(true)
    try {
      const res = await getStoredResearch(kw, market)
      setResult(res.ok ? res : { connected: res.connected, ok: false, error: 'NOT_STORED' })
    } catch {
      setResult({ connected: true, ok: false, error: 'SERVICE_UNAVAILABLE' })
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    if (initialKeyword) showStored(initialKeyword)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [initialKeyword, market])

  const buy = async (raw: string, refresh = false) => {
    const kw = normalizeKeyword(raw)
    if (kw.length < 3) return
    setQuery(raw)
    setLoading(true)
    try {
      const res = await runResearch(kw, market, refresh)
      setResult(res)
      if (res.ok) setRecent(rememberRecent(kw))
      if (!res.cached) {
        invalidateAccess()
      }
    } catch (e) {
      setResult({ connected: true, ok: false, error: 'SERVICE_UNAVAILABLE', message: e instanceof Error ? e.message : undefined })
    } finally {
      setLoading(false)
    }
  }

  const askToBuy = (raw: string, refresh = false) => {
    const kw = normalizeKeyword(raw)
    if (kw.length < 3) return
    setQuery(raw)
    setAsk({ keyword: kw, refresh })
  }
  const cost = credits?.costs.research ?? 11
  const left = credits?.data_credits?.remaining

  const canSpend = !!credits?.can_spend
  const outOfCredits = !!credits?.data_credits && credits.data_credits.remaining <= 0
  const hasRelatedKeywordPlan = RELATED_KEYWORD_PLANS.has((credits?.plan ?? '').trim().toUpperCase())
  // Paid data covers fewer markets than the free estimates; say so before Research (KW-19).
  const marketCovered = !credits?.markets || credits.markets.includes(market.toUpperCase())

  if (credits && !credits.connected) {
    return (
      <Card>
        <CardContent className="p-5 flex flex-col sm:flex-row sm:items-center gap-3">
          <CrownIcon size={18} />
          <p className="flex-1 text-sm text-gray-700">
            {__('Premium keyword research: exact volume, keyword difficulty, CPC range, 12-month trend, SERP features and related keywords — with your Digispot account.', 'digispot-ai')}
          </p>
          <Link to="/settings/cloud" className="inline-flex items-center gap-1.5 rounded-lg bg-brand-500 px-3 py-1.5 text-xs font-semibold text-white">
            {__('Connect Digispot', 'digispot-ai')} <ArrowRight size={12} />
          </Link>
        </CardContent>
      </Card>
    )
  }

  return (
    <div className="space-y-4">
      <ConfirmDialog
        busy={loading}
        confirm={
          ask
            ? {
                title: ask.refresh
                  ? sprintf(_x('Refresh “%s”?', '%s: keyword', 'digispot-ai'), ask.keyword)
                  : sprintf(_x('Research “%s”?', '%s: keyword', 'digispot-ai'), ask.keyword),
                message:
                  left != null
                    ? sprintf(_x('Exact volume, difficulty, CPC, trend and up to 10 related keywords for %1$s. Uses up to %2$d data credits; you have %3$d left.', '%1$s: market, %2$d: credits, %3$d: credits left', 'digispot-ai'), marketLabel, cost, left)
                    : sprintf(_x('Exact volume, difficulty, CPC, trend and up to 10 related keywords for %1$s. Uses up to %2$d data credits.', '%1$s: market, %2$d: credits', 'digispot-ai'), marketLabel, cost),
                confirmText: sprintf(_x('Use up to %d credits', '%d: credits', 'digispot-ai'), cost),
              }
            : null
        }
        onCancel={() => setAsk(null)}
        onConfirm={() => {
          const a = ask
          setAsk(null)
          if (a) void buy(a.keyword, a.refresh)
        }}
      />
      <Card className="border-amber-200 bg-gradient-to-r from-amber-50/50 to-white shadow-card">
        <CardContent className="p-5 space-y-4">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div className="flex items-center gap-2">
              <CrownIcon size={15} />
              <span className="text-sm font-semibold text-gray-900">{__('Discover', 'digispot-ai')}</span>
              <span className="text-2xs text-gray-500">{sprintf(_x('More accurate, up-to-date data from Digispot AI · %s', '%s: market label', 'digispot-ai'), marketLabel)}</span>
            </div>
            <PremiumChip credits={credits?.data_credits} />
          </div>

          <form
            className="flex flex-col sm:flex-row gap-2"
            onSubmit={(e) => {
              e.preventDefault()
              askToBuy(query)
            }}
          >
            <div className="relative flex-1">
              <Search size={15} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
              <input
                type="search"
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder={__('e.g. teeth whitening cost', 'digispot-ai')}
                aria-label={__('Keyword to research', 'digispot-ai')}
                className="digispot-icon-input w-full rounded-md border border-gray-300 pl-9 pr-3 py-2 text-sm focus:border-amber-400 focus:outline-none focus:ring-1 focus:ring-amber-400"
                minLength={3}
                maxLength={100}
              />
            </div>
            {/* A low balance shown here may be minutes old (top-ups land on the
                Digispot side): the button stays usable and the cloud decides. */}
            <Button type="submit" disabled={loading || !canSpend || !marketCovered || normalizeKeyword(query).length < 3}>
              {loading ? <RefreshCw size={14} className="mr-1.5 animate-spin" /> : <CrownIcon size={14} className="mr-1.5 !text-amber-200" />}
              {sprintf(_x('Research · up to %d credits', '%d: data credits', 'digispot-ai'), cost)}
            </Button>
          </form>

          <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-2xs text-gray-500">
            {!marketCovered && (
              <span className="text-gray-600">
                {sprintf(_x('Research does not cover %s yet. Pick another market in the header, or use the free estimates in Check a keyword.', '%s: market name', 'digispot-ai'), marketLabel)}
              </span>
            )}
            {credits && !canSpend && <span className="text-gray-600">{__('New research is run by site administrators; everything already researched opens here.', 'digispot-ai')}</span>}
            {outOfCredits && (
              <a href={BILLING_URL} target="_blank" rel="noopener noreferrer" className="font-semibold text-amber-700 hover:underline">
                {__('Credits used up — top up or upgrade', 'digispot-ai')}
              </a>
            )}
            {recent.length > 0 && (
              <span className="inline-flex flex-wrap items-center gap-1">
                <span>{__('Researched:', 'digispot-ai')}</span>
                {recent.map((k) => (
                  <button
                    key={k}
                    type="button"
                    onClick={() => showStored(k)}
                    title={__('Open again', 'digispot-ai')}
                    className="rounded-full border border-amber-200 bg-amber-50/60 px-2 py-0.5 text-gray-700 hover:border-amber-300"
                  >
                    {k}
                  </button>
                ))}
              </span>
            )}
          </div>
        </CardContent>
      </Card>

      {loading && <Skeleton className="h-56 w-full rounded-xl" />}

      {!loading && result && !result.ok && result.error === 'NOT_STORED' && (
        <p className="rounded-xl border border-dashed border-amber-200 bg-amber-50/30 px-4 py-6 text-center text-sm text-gray-600">
          {canSpend
            ? sprintf(_x('“%s” has not been researched on this site yet. Press Research to get its exact data and related keywords.', '%s: keyword', 'digispot-ai'), normalizeKeyword(query))
            : sprintf(_x('“%s” has not been researched on this site yet. Ask an administrator to research it.', '%s: keyword', 'digispot-ai'), normalizeKeyword(query))}
        </p>
      )}

      {!loading && result && !result.ok && result.error !== 'NOT_STORED' && <ErrorNote res={result} />}

      {!loading && result?.ok && result.data && (
        <ResultView
          data={result.data}
          cached={!!result.cached}
          fetchedAt={result.fetched_at}
          canRefresh={canSpend && !outOfCredits}
          hasRelatedKeywordPlan={hasRelatedKeywordPlan}
          onRefresh={() => askToBuy(result.data!.seed.keyword, true)}
        />
      )}

      {!loading && !result && (
        <p className="flex items-start gap-1.5 px-1 text-xs text-gray-500">
          <Info size={13} className="mt-px shrink-0 text-gray-400" />
          {__('Premium and more accurate than Keyword Pulse\'s free estimates: the latest monthly searches, keyword difficulty, CPC range, 12-month trend, SERP features and related keywords from Digispot AI. Everything you research stays on this site for 30 days and opens again instantly.', 'digispot-ai')}
        </p>
      )}
    </div>
  )
}

function ErrorNote({ res }: { res: ResearchResponse }) {
  const copy = researchErrorCopy(res.error, res.message)
  return (
    <div className="flex flex-wrap items-center gap-2 rounded-xl border border-amber-200 bg-amber-50/60 px-4 py-3 text-sm text-amber-900">
      <CrownIcon size={14} />
      <span className="flex-1">{copy.text}</span>
      {copy.action === 'billing' && (
        <a href={BILLING_URL} target="_blank" rel="noopener noreferrer" className="font-semibold text-amber-800 underline">
          {__('Plans & credits', 'digispot-ai')}
        </a>
      )}
      {copy.action === 'connect' && (
        <Link to="/settings/cloud" className="font-semibold text-amber-800 underline">
          {__('Connections', 'digispot-ai')}
        </Link>
      )}
    </div>
  )
}

function Tile({ label, value, sub, tone }: { label: string; value: string; sub?: string; tone?: keyof typeof TONE }) {
  return (
    <div className="rounded-card border border-gray-200 bg-white px-4 py-3 shadow-sm hover:shadow-md transition-shadow">
      <div className="text-3xs font-semibold uppercase tracking-wider text-gray-400">{label}</div>
      <div className={`mt-0.5 text-lg font-bold tabular-nums leading-tight ${tone ? TONE[tone] : 'text-gray-900'}`}>{value}</div>
      {sub && <div className="mt-1 truncate text-2xs text-gray-500">{sub}</div>}
    </div>
  )
}

function ResultView({
  data,
  cached,
  fetchedAt,
  canRefresh,
  hasRelatedKeywordPlan,
  onRefresh,
}: {
  data: NonNullable<ResearchResponse['data']>
  cached: boolean
  fetchedAt?: string
  canRefresh: boolean
  hasRelatedKeywordPlan: boolean
  onRefresh: () => void
}) {
  const s = data.seed
  const kd = difficultyBand(s.difficulty)
  const yearly = s.trend_yearly
  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-baseline justify-between gap-2 px-1">
        <h2 className="flex items-center gap-2 text-base font-semibold text-gray-900">
          <CrownIcon size={16} className="text-amber-500" />
          {s.keyword}
          {s.intent && <span className="rounded-full border border-blue-200 bg-blue-50 px-2 py-0.5 text-3xs font-bold tracking-wider text-blue-700 uppercase shadow-xs">{intentLabel(s.intent)}</span>}
        </h2>
        <div className="flex items-center gap-2 text-2xs text-gray-400">
          {cached ? (fetchedAt ? sprintf(_x('Researched %s', '%s: date', 'digispot-ai'), new Date(fetchedAt).toLocaleDateString()) : __('Researched earlier', 'digispot-ai')) : __('Just now', 'digispot-ai')}
          {canRefresh && (
            <button type="button" onClick={onRefresh} className="inline-flex items-center gap-1 rounded px-1.5 py-0.5 font-semibold text-amber-700 hover:bg-amber-50">
              <RefreshCw size={11} /> {__('Refresh', 'digispot-ai')}
            </button>
          )}
        </div>
      </div>

      <div className="grid grid-cols-2 lg:grid-cols-4 gap-2.5">
        <Tile label={__('Monthly searches · exact', 'digispot-ai')} value={formatTermVolume(s.volume)} sub={s.stale ? __('Older than 30 days on the server', 'digispot-ai') : undefined} />
        <Tile label={__('Keyword difficulty', 'digispot-ai')} value={s.difficulty !== null ? `${Math.round(s.difficulty)} · ${kd?.label}` : '—'} tone={kd?.tone} sub="0–100: effort to reach the top 10" />
        <Tile label={__('CPC range', 'digispot-ai')} value={formatCpcRange(s)} sub={__('Top-of-page bids, USD', 'digispot-ai')} />
        <TrendTile keyword={s} />
      </div>

      {s.serp_features.length > 0 && (
        <div className="flex flex-wrap items-center gap-1.5 px-1 text-2xs text-gray-600">
          <span className="font-semibold text-gray-500">{__('On the results page:', 'digispot-ai')}</span>
          {s.serp_features.slice(0, 8).map((f) => (
            <span key={f} className="rounded-full border border-gray-200 bg-white px-2 py-0.5">
              {serpFeatureLabel(f)}
            </span>
          ))}
          {yearly !== null && <span className="ml-auto text-gray-500">{sprintf(_x('Year over year %s', '%s: yearly', 'digispot-ai'), formatTrend(yearly))}</span>}
        </div>
      )}

      {data.seed_only && !hasRelatedKeywordPlan ? (
        <div className="rounded-card border border-amber-200 bg-gradient-to-r from-amber-50 to-white px-5 py-4 shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div className="space-y-1">
            <h4 className="text-sm font-bold text-amber-900 flex items-center gap-1.5"><CrownIcon size={14} /> {__('Unlock Related Keywords', 'digispot-ai')}</h4>
            <p className="text-xs text-amber-800/80">
              {__('Get thousands of related keyword opportunities, difficulty scores, and CPC data. Included from the Starter plan.', 'digispot-ai')}
            </p>
          </div>
          <a href={BILLING_URL} target="_blank" rel="noopener noreferrer" className="inline-flex shrink-0 items-center gap-1.5 px-4 py-2 bg-amber-500 hover:bg-amber-600 text-white text-xs font-bold rounded-md shadow-sm transition-colors hover:shadow-md">
            {__('See plans', 'digispot-ai')} <ArrowRight size={14} />
          </a>
        </div>
      ) : data.seed_only ? (
        <div className="rounded-card border border-blue-200 bg-blue-50/60 px-5 py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div className="space-y-1">
            <h4 className="text-sm font-semibold text-blue-950">{__('No related suggestions returned', 'digispot-ai')}</h4>
            <p className="text-xs text-blue-900/80">
              {__('Your connected plan includes related keyword research, but this result contains seed data only. Refresh to try again. If this keeps happening, check that this site is connected to the Digispot account with your paid plan.', 'digispot-ai')}
            </p>
          </div>
          {canRefresh && (
            <Button type="button" variant="outline" className="shrink-0" onClick={onRefresh}>
              <RefreshCw size={13} className="mr-1.5" /> {__('Refresh research', 'digispot-ai')}
            </Button>
          )}
        </div>
      ) : (
        // Rows the cloud has not measured yet carry no volume or difficulty: nothing to act on.
        data.related.some((r) => r.volume !== null) && <RelatedTable rows={data.related.filter((r) => r.volume !== null)} />
      )}
    </div>
  )
}

/** 12-month volume sparkline (free) with the quarter-over-quarter change. */
function TrendTile({ keyword }: { keyword: ExactKeyword }) {
  const [months, setMonths] = useState<Array<{ month: string; volume: number | null }> | null>(null)
  useEffect(() => {
    let cancelled = false
    if (!keyword.id) {
      setMonths([])
      return
    }
    getTrend(keyword.id)
      .then((m) => !cancelled && setMonths(m))
      .catch(() => !cancelled && setMonths([]))
    return () => {
      cancelled = true
    }
  }, [keyword.id])

  const path = useMemo(() => {
    const vals = (months ?? []).map((m) => m.volume ?? 0)
    if (vals.length < 2) return null
    const max = Math.max(...vals, 1)
    const min = Math.min(...vals)
    const span = max - min || 1
    return vals.map((v, i) => `${i === 0 ? 'M' : 'L'}${(i / (vals.length - 1)) * 100},${28 - ((v - min) / span) * 24}`).join(' ')
  }, [months])

  const q = keyword.trend_quarterly
  return (
    <div className="rounded-card border border-gray-200 bg-white px-4 py-3 shadow-sm hover:shadow-md transition-shadow">
      <div className="text-3xs font-semibold uppercase tracking-wider text-gray-400">{__('12-month trend', 'digispot-ai')}</div>
      <div className={`mt-0.5 text-lg font-bold tabular-nums leading-tight ${q === null ? 'text-gray-900' : q >= 0 ? 'text-emerald-700' : 'text-red-700'}`}>
        {formatTrend(q)}
        <span className="ml-1 text-2xs font-normal text-gray-500">{__('vs last quarter', 'digispot-ai')}</span>
      </div>
      {months === null ? (
        <Skeleton className="mt-1 h-6 w-full" />
      ) : path ? (
        <svg viewBox="0 0 100 30" preserveAspectRatio="none" className="mt-1 h-6 w-full" aria-label={__('Monthly searches over the last 12 months', 'digispot-ai')} role="img">
          <path d={path} fill="none" stroke="currentColor" strokeWidth="2" vectorEffect="non-scaling-stroke" className="text-amber-500" />
        </svg>
      ) : (
        <div className="mt-1 text-2xs text-gray-400">{__('No monthly history', 'digispot-ai')}</div>
      )}
    </div>
  )
}

function RelatedTable({ rows }: { rows: ExactKeyword[] }) {
  const [copied, setCopied] = useState<string | null>(null)
  const copy = async (k: string) => {
    try {
      await navigator.clipboard.writeText(k)
      setCopied(k)
      setTimeout(() => setCopied(null), 1200)
    } catch {
      /* clipboard blocked */
    }
  }
  return (
    <Card>
      <CardContent className="p-0">
        <div className="flex items-center gap-2 border-b border-gray-100 px-4 py-3">
          <CrownIcon size={13} />
          <h3 className="text-sm font-semibold text-gray-900">
            {__('Related keywords', 'digispot-ai')} <span className="ml-1 text-xs font-normal text-gray-500">({rows.length})</span>
          </h3>
        </div>
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="border-b border-gray-200 bg-gray-50 text-xs text-gray-600">
              <tr>
                <th className="px-4 py-2 text-left font-semibold">{__('Keyword', 'digispot-ai')}</th>
                <th className="px-3 py-2 text-right font-semibold whitespace-nowrap">{__('Searches/mo', 'digispot-ai')}</th>
                <th className="px-3 py-2 text-left font-semibold">{__('Difficulty', 'digispot-ai')}</th>
                <th className="px-3 py-2 text-right font-semibold">{__('CPC', 'digispot-ai')}</th>
                <th className="px-3 py-2 text-left font-semibold">{__('Intent', 'digispot-ai')}</th>
                <th className="px-3 py-2 text-right font-semibold whitespace-nowrap">{__('Trend y/y', 'digispot-ai')}</th>
                <th className="px-3 py-2" />
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-100">
              {rows.map((r) => {
                const kd = difficultyBand(r.difficulty)
                return (
                  <tr key={r.keyword} className="hover:bg-gray-50">
                    <td className="px-4 py-2 font-medium text-gray-900">{r.keyword}</td>
                    <td className="px-3 py-2 text-right font-bold tabular-nums text-gray-900">{formatTermVolume(r.volume)}</td>
                    <td className={`px-3 py-2 tabular-nums ${kd ? TONE[kd.tone] : 'text-gray-400'}`}>{r.difficulty !== null ? `${Math.round(r.difficulty)} · ${kd?.label}` : '—'}</td>
                    <td className="px-3 py-2 text-right tabular-nums text-gray-600">{r.cpc && r.cpc > 0 ? `$${r.cpc.toFixed(2)}` : '—'}</td>
                    <td className="px-3 py-2 text-xs text-gray-600">{intentLabel(r.intent)}</td>
                    <td className="px-3 py-2 text-right tabular-nums text-gray-600">{formatTrend(r.trend_yearly)}</td>
                    <td className="px-3 py-2 text-right">
                      <button
                        type="button"
                        onClick={() => copy(r.keyword)}
                        aria-label={sprintf(_x('Copy %s', '%s: keyword', 'digispot-ai'), r.keyword)}
                        title={__('Copy keyword', 'digispot-ai')}
                        className="inline-flex rounded p-1 text-gray-500 hover:bg-gray-100 hover:text-gray-800"
                      >
                        {copied === r.keyword ? <Check size={12} className="text-emerald-600" /> : <Copy size={12} />}
                      </button>
                    </td>
                  </tr>
                )
              })}
            </tbody>
          </table>
        </div>
      </CardContent>
    </Card>
  )
}
