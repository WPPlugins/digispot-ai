import { useEffect, useMemo, useRef, useState } from 'react'
import { viewTabClass, viewTabListClass } from '../components/ui/tabs'
import { SearchAiSteps } from '../components/keywords/SearchAiSteps'
import { Link, useSearchParams } from 'react-router-dom'
import {
  KeyRound,
  Search,
  ArrowRight,
  Copy,
  Check,
  Layers,
  Sparkles,
  Info,
  RefreshCw,
  Database,
  Plus,
} from 'lucide-react'
import { PageHeader } from '../components/ui/page-header'
import { Card, CardContent } from '../components/ui/card'
import { Button } from '../components/ui/button'
import { Skeleton } from '../components/ui/skeleton'
import AppNotice from '../components/ui/app-notice'
import { RankingsNudge } from '../components/pro/TrackInRankings'
import { AppSelect } from '../components/ui/app-select'
import {
  getKeywordMarkets,
  setKeywordMarket,
  lookupKeyword,
  normalizeKeyword,
  formatVolume,
  formatCpc,
  competitionBand,
  demandErrorMessage,
  RELATION_LABEL,
  type KeywordLookupData,
  type KeywordLookupResponse,
  type KeywordMarket,
  type KeywordMarketsResponse,
  type KeywordMetrics,
  type MarketSource,
} from '../api/keywordPulseApi'
import SiteKeywordsView from '../components/keywords/SiteKeywordsView'
import PotentialKeywordsView, { usePotentialKeywords, type PotentialSource } from '../components/keywords/PotentialKeywordsView'
import CloudResearchView from '../components/keywords/CloudResearchView'
import TrackedKeywordsView from '../components/keywords/TrackedKeywordsView'
import KeywordsOverview from '../components/keywords/KeywordsOverview'
import { STANDINGS } from '../lib/keyword-standing'
import { getSearchAiSummary, type SearchAiSummary } from '../api/searchAiApi'
import type { KeywordLane, KeywordStanding } from '../api/trackedKeywordsApi'
import { TermsTable } from '../components/content/TermsTable'
import { CrownIcon } from '../components/ui/premium-mark'
import { __, _x, sprintf } from '@wordpress/i18n';
import { interpolate } from '../lib/i18n';

const RECENT_KEY = 'digispot_kp_recent'
const RECENT_MAX = 8

function readRecent(): string[] {
  try {
    const raw = window.localStorage.getItem(RECENT_KEY)
    const arr = raw ? (JSON.parse(raw) as unknown) : []
    return Array.isArray(arr) ? arr.filter((x): x is string => typeof x === 'string').slice(0, RECENT_MAX) : []
  } catch {
    return []
  }
}

function pushRecent(keyword: string): string[] {
  const next = [keyword, ...readRecent().filter((k) => k !== keyword)].slice(0, RECENT_MAX)
  try {
    window.localStorage.setItem(RECENT_KEY, JSON.stringify(next))
  } catch {
    /* private mode */
  }
  return next
}

/** Spider's Keywords tabs; `discover` is the premium research view the header's Discover opens. */
type KeywordTab = 'overview' | 'saved' | 'potential' | 'check' | 'discover'
const TABS: readonly KeywordTab[] = ['overview', 'saved', 'potential', 'check', 'discover']

function isTab(v: string | null): v is KeywordTab {
  return (TABS as readonly string[]).includes(v ?? '')
}

function isSource(v: string | null): v is PotentialSource {
  return v === 'gsc' || v === 'rivals' || v === 'phrases' || v === 'pages'
}

/** 1.0.1–1.0.2 `?view=` links (Content → Keywords) → today's tab and Potential source. */
const LEGACY_VIEW: Record<string, { tab: KeywordTab; source?: PotentialSource }> = {
  overview: { tab: 'overview' },
  tracked: { tab: 'saved' },
  site: { tab: 'potential', source: 'phrases' },
  pages: { tab: 'potential', source: 'pages' },
  research: { tab: 'check' },
  cloud: { tab: 'discover' },
}

/** What each tab costs, where it matters: the free lookup and the premium research. */
const COST_LINE: Partial<Record<KeywordTab, { cost: string; hint: string; premium?: boolean }>> = {
  check: { cost: __('Free with a Digispot account', 'digispot-ai'), hint: __('Monthly search and cost-per-click estimates for any keyword (Keyword Pulse).', 'digispot-ai') },
  discover: { cost: __('Premium · uses data credits', 'digispot-ai'), hint: __('Discover finds related keywords with exact data: monthly searches, keyword difficulty, CPC range and a 12-month trend.', 'digispot-ai'), premium: true },
}

const MARKET_SOURCE_LABEL: Record<MarketSource, string> = {
  override: __('your choice', 'digispot-ai'),
  schema: __('your Local SEO country', 'digispot-ai'),
  lang: __('the site language', 'digispot-ai'),
  tld: __('your domain', 'digispot-ai'),
  phone: __('your business phone', 'digispot-ai'),
  title: __('your site title', 'digispot-ai'),
  default: __('a default', 'digispot-ai'),
}

const MARKET_NAMES: Record<string, string> = {
  US: __('United States', 'digispot-ai'),
  GB: __('United Kingdom', 'digispot-ai'),
  AU: __('Australia', 'digispot-ai'),
  CA: __('Canada', 'digispot-ai'),
  IN: __('India', 'digispot-ai'),
  IE: __('Ireland', 'digispot-ai'),
  NZ: __('New Zealand', 'digispot-ai'),
  SG: __('Singapore', 'digispot-ai'),
  DE: __('Germany', 'digispot-ai'),
}

/**
 * Search & AI → Keywords, laid out like the Spider desktop app: Overview · Your keywords ·
 * Potential · Check a keyword, with Discover (premium research) and Add keywords in the header.
 * The tab lives in `?tab=`; the default is decided once: Your keywords when any are saved,
 * else Overview.
 */
export default function KeywordResearch() {
  const [connected, setConnected] = useState<boolean | null>(null)
  const [markets, setMarkets] = useState<KeywordMarket[]>([])
  const [market, setMarket] = useState('US')
  const [marketInfo, setMarketInfo] = useState<KeywordMarketsResponse | null>(null)
  const [searchParams, setSearchParams] = useSearchParams()
  const [summary, setSummary] = useState<SearchAiSummary | null>(null)
  const [summaryFailed, setSummaryFailed] = useState(false)
  const [refreshKey, setRefreshKey] = useState(0)
  const [addSignal, setAddSignal] = useState(0)
  const potential = usePotentialKeywords()
  const defaultTab = useRef<KeywordTab | null>(null)

  // An old ?view= link becomes ?tab= (and the Potential source) once, keeping ?standing=.
  useEffect(() => {
    const legacy = LEGACY_VIEW[searchParams.get('view') ?? '']
    if (!legacy && !searchParams.has('view')) return
    const next = new URLSearchParams(searchParams)
    next.delete('view')
    if (legacy) {
      next.set('tab', legacy.tab)
      if (legacy.source) next.set('source', legacy.source)
    }
    setSearchParams(next, { replace: true })
  }, [searchParams, setSearchParams])

  useEffect(() => {
    let alive = true
    getSearchAiSummary()
      .then((s) => alive && setSummary(s))
      .catch(() => alive && setSummaryFailed(true))
    return () => {
      alive = false
    }
  }, [refreshKey])

  if (defaultTab.current === null && (summary || summaryFailed)) defaultTab.current = (summary?.keywords ?? 0) > 0 ? 'saved' : 'overview'
  const tabParam = searchParams.get('tab')
  const legacyTab = LEGACY_VIEW[searchParams.get('view') ?? '']?.tab
  const tab: KeywordTab | null = isTab(tabParam) ? tabParam : legacyTab ?? defaultTab.current
  const sourceParam = searchParams.get('source')
  const source: PotentialSource = isSource(sourceParam) ? sourceParam : 'gsc'
  const standingParam = searchParams.get('standing')
  const standing = (STANDINGS as string[]).includes(standingParam ?? '') ? (standingParam as KeywordStanding) : null
  const laneParam = searchParams.get('lane')
  const lane: KeywordLane | null = laneParam === 'rivals' || laneParam === 'starter' ? laneParam : null

  // Keyword carried from Check a keyword's "Get exact data" into Discover (shown from stored results only).
  const keywordParam = searchParams.get('keyword')?.trim() || undefined
  const [cloudKeyword, setCloudKeyword] = useState<string | undefined>(keywordParam)
  // A later ?keyword= (link while Keywords is already open) replaces the carried keyword.
  useEffect(() => {
    if (keywordParam) setCloudKeyword(keywordParam)
  }, [keywordParam])
  const [query, setQuery] = useState('')
  const [recent, setRecent] = useState<string[]>(() => readRecent())
  const [loading, setLoading] = useState(false)
  const [result, setResult] = useState<KeywordLookupResponse | null>(null)
  const [copied, setCopied] = useState<string | null>(null)

  useEffect(() => {
    getKeywordMarkets()
      .then((m) => {
        setConnected(m.connected)
        setMarkets(m.markets)
        setMarket(m.market)
        setMarketInfo(m)
      })
      .catch(() => setConnected(false))
  }, [])

  const run = async (raw: string, mk = market) => {
    const kw = normalizeKeyword(raw)
    if (kw.length < 3) return
    setQuery(raw)
    setLoading(true)
    try {
      const res = await lookupKeyword(kw, mk)
      setResult(res)
      if (res.connected) setRecent(pushRecent(kw))
      if (!res.connected) setConnected(false)
    } catch (e) {
      setResult({ connected: true, ok: false, error: 'SERVICE_UNAVAILABLE', message: e instanceof Error ? e.message : __('Lookup failed.', 'digispot-ai') })
    } finally {
      setLoading(false)
    }
  }

  const changeMarket = async (mk: string) => {
    setMarket(mk)
    // Saving the site market is an admin call; editors still research in the chosen market.
    setKeywordMarket(mk)
      .then((m) => setMarketInfo(m))
      .catch(() => {})
    if (result?.ok && result.data) run(result.data.keyword, mk)
  }

  /** Switch tab; a tab click drops a ?standing / ?source carried in from a link. */
  const go = (next: KeywordTab, extra: Record<string, string> = {}) => setSearchParams({ tab: next, ...extra })

  const setStanding = (s: KeywordStanding | null) => go('saved', s ? { standing: s } : {})
  const setLane = (l: KeywordLane | null) => go('saved', l ? { lane: l } : {})

  const changed = () => setRefreshKey((k) => k + 1)

  const copy = async (text: string) => {
    try {
      await navigator.clipboard.writeText(text)
      setCopied(text)
      setTimeout(() => setCopied(null), 1200)
    } catch {
      /* clipboard blocked */
    }
  }

  const coverage = useMemo(() => markets.find((m) => m.market === market), [markets, market])
  const needsMarket = tab === 'check' || tab === 'discover' || (tab === 'potential' && source === 'pages')
  const cost = tab ? COST_LINE[tab] : undefined
  const savedCount = summary ? summary.keywords : summaryFailed ? undefined : null
  const tabs: Array<{ id: KeywordTab; label: string; count?: number | null; premium?: boolean }> = [
    { id: 'overview', label: __('Overview', 'digispot-ai') },
    { id: 'saved', label: __('Your keywords', 'digispot-ai'), count: savedCount },
    { id: 'potential', label: __('Potential', 'digispot-ai'), count: potential.loading ? null : potential.gscConnected ? potential.rows.length : undefined },
    { id: 'check', label: __('Check a keyword', 'digispot-ai') },
    { id: 'discover', label: __('Discover', 'digispot-ai'), premium: true },
  ]
  const proActive = !!window.digispotAiData?.addons?.['digispot-ai-pro']
  const showSteps = !!(window.digispotAiData?.proTeasers || proActive)

  return (
    <div className="space-y-4">
      <PageHeader
        title={__('Keywords', 'digispot-ai')}
        description={
          proActive
            ? __('How many people search each keyword, where you rank, and whether AI answers mention you.', 'digispot-ai')
            : __('How many people search each keyword and where your pages rank in Google, from your Search Console.', 'digispot-ai')
        }
        icon={<KeyRound size={16} />}
        actions={
          <div className="flex items-center gap-2">
            <Button
              type="button"
              size="sm"
              variant="outline"
              onClick={() => {
                go('saved')
                setAddSignal((n) => n + 1)
              }}
            >
              <Plus size={14} />
              {__('Add keywords', 'digispot-ai')}
            </Button>
          </div>
        }
      />
      {showSteps && <SearchAiSteps current="keywords" refreshKey={refreshKey} />}

      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className={viewTabListClass} role="tablist" aria-label={__('Keyword views', 'digispot-ai')}>
          {tabs.map((t) => (
            <button key={t.id} type="button" role="tab" aria-selected={tab === t.id} onClick={() => go(t.id)} className={viewTabClass(tab === t.id)} title={t.premium ? __('Premium · uses data credits. Discover finds related keywords with exact data.', 'digispot-ai') : undefined}>
              {t.label}
              {t.premium && (
                <span title={__('Premium · uses data credits', 'digispot-ai')} aria-label={__('Premium · uses data credits', 'digispot-ai')} className="inline-flex">
                  <CrownIcon size={12} />
                </span>
              )}
              {t.count === null ? (
                <Skeleton className="h-4 w-6 rounded-full" />
              ) : t.count !== undefined ? (
                <span className="rounded-full bg-gray-200/70 px-1.5 py-px text-2xs font-semibold tabular-nums text-gray-600">{t.count.toLocaleString()}</span>
              ) : null}
            </button>
          ))}
        </div>
        {needsMarket && connected !== false && <MarketPicker market={market} markets={markets} info={marketInfo} onChange={changeMarket} />}
      </div>
      {cost && (
        <p className="-mt-2 text-xs text-gray-600">
          <span className={`font-semibold ${cost.premium ? 'text-amber-800' : 'text-emerald-700'}`}>{cost.cost}</span>
          {' · '}
          {cost.hint}
        </p>
      )}

      {needsMarket && connected !== false && marketInfo?.unsupported && marketInfo.guessed && (
        <AppNotice
          variant="info"
          title={__('Your country is not covered yet', 'digispot-ai')}
          message={sprintf(_x('Search demand covers %1$s. This site points at %2$s; pick one of these markets if you also target it.', '%1$s: list of supported markets, %2$s: this site\'s market', 'digispot-ai'), Object.values(MARKET_NAMES).filter((n) => n !== 'Germany').join(', '), marketInfo.unsupported)}
        />
      )}

      {tab === null ? (
        <Skeleton className="h-40 w-full" />
      ) : tab === 'overview' ? (
        <KeywordsOverview onOpen={(s) => setStanding(s ?? null)} />
      ) : tab === 'saved' ? (
        <>
          {summary && (summary.tracked ?? 0) === 0 && <RankingsNudge saved={summary.keywords} />}
          <TrackedKeywordsView standing={standing} onStanding={setStanding} lane={lane} onLane={setLane} addSignal={addSignal} onChanged={changed} />
        </>
      ) : tab === 'potential' ? (
        <PotentialKeywordsView
          state={potential}
          source={source}
          onSource={(s) => go('potential', s === 'gsc' ? {} : { source: s })}
          onSaved={changed}
          onViewSaved={() => go('saved')}
          renderSource={(s) =>
            s === 'phrases' ? (
              <TermsTable full />
            ) : connected === false ? (
              <ConnectTeaser onSwitch={(t) => go(t)} />
            ) : (
              <SiteKeywordsView marketLabel={MARKET_NAMES[market] ?? market} quota={marketInfo?.quota} />
            )
          }
        />
      ) : connected === false ? (
        <ConnectTeaser premium={tab === 'discover'} onSwitch={(t) => go(t)} />
      ) : tab === 'discover' ? (
        marketInfo ? (
          <CloudResearchView market={market} marketLabel={MARKET_NAMES[market] ?? market} initialKeyword={cloudKeyword} />
        ) : (
          <Skeleton className="h-40 w-full rounded-card" />
        )
      ) : (
        <>
          <Card>
            <CardContent className="p-4 space-y-3">
              <form
                className="flex flex-col sm:flex-row gap-2"
                onSubmit={(e) => {
                  e.preventDefault()
                  run(query)
                }}
              >
                <div className="relative flex-1">
                  <Search size={15} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
                  <input
                    type="search"
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    placeholder={__('e.g. best seo plugin, plumber austin, running shoes', 'digispot-ai')}
                    aria-label={__('Keyword to research', 'digispot-ai')}
                    className="digispot-icon-input w-full rounded-md border border-gray-300 pl-9 pr-3 py-2 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
                    minLength={3}
                    maxLength={100}
                  />
                </div>
                <Button type="submit" disabled={loading || normalizeKeyword(query).length < 3}>
                  {loading ? <RefreshCw size={14} className="mr-1.5 animate-spin" /> : <Search size={14} className="mr-1.5" />}
                  {__('Look up', 'digispot-ai')}
                </Button>
              </form>

              <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-2xs text-gray-500">
                {coverage && (
                  <span className="inline-flex items-center gap-1">
                    <Database size={11} /> {coverage.dataset_version
                      ? sprintf(_x('%1$s keywords in %2$s · dataset %3$s', '%1$s: number of keywords, %2$s: market code, %3$s: dataset version', 'digispot-ai'), coverage.keywords.toLocaleString(), market, coverage.dataset_version)
                      : sprintf(_x('%1$s keywords in %2$s', '%1$s: number of keywords, %2$s: market code', 'digispot-ai'), coverage.keywords.toLocaleString(), market)}
                  </span>
                )}
                {recent.length > 0 && (
                  <span className="inline-flex flex-wrap items-center gap-1">
                    <span>{__('Recent:', 'digispot-ai')}</span>
                    {recent.map((k) => (
                      <button
                        key={k}
                        type="button"
                        onClick={() => run(k)}
                        className="rounded-full border border-gray-200 bg-gray-50 px-2 py-0.5 text-gray-700 hover:border-brand-300 hover:text-brand-700"
                      >
                        {k}
                      </button>
                    ))}
                  </span>
                )}
              </div>
            </CardContent>
          </Card>

          {loading && <ResultSkeleton />}

          {!loading && result && !result.ok && (
            <AppNotice
              variant={result.error === 'QUOTA_EXCEEDED' ? 'warning' : result.error === 'NOT_FOUND' ? 'info' : 'error'}
              title={
                result.error === 'QUOTA_EXCEEDED'
                  ? __('Daily lookup limit reached', 'digispot-ai')
                  : result.error === 'NOT_FOUND'
                    ? __('Nothing similar in the dataset', 'digispot-ai')
                    : __('Lookup failed', 'digispot-ai')
              }
              message={result.error === 'NOT_FOUND' ? result.message || __('Try another keyword.', 'digispot-ai') : demandErrorMessage(result.error)}
            />
          )}

          {!loading && result?.ok && result.data && (
            <ResultView
              data={result.data}
              cached={!!result.cached}
              onResearch={(k) => run(k)}
              onCopy={copy}
              copied={copied}
              onExact={(k) => {
                setCloudKeyword(k)
                go('discover')
              }}
            />
          )}

          {!loading && !result && (
            <p className="text-xs text-gray-500 flex items-start gap-1.5 px-1">
              <Info size={13} className="mt-px shrink-0 text-gray-400" />
              {__('Volumes are monthly estimates from a snapshot dataset (under 100/mo shown as “<100”); CPC is in USD. Each new keyword uses one of your account\'s daily lookups; answers are kept on this site for a month.', 'digispot-ai')}
            </p>
          )}
        </>
      )}
    </div>
  )
}

/** Market select with the reason it was chosen; a guessed market is called out so it gets corrected. */
function MarketPicker({
  market,
  markets,
  info,
  onChange,
}: {
  market: string
  markets: KeywordMarket[]
  info: KeywordMarketsResponse | null
  onChange: (market: string) => void
}) {
  const source = info?.source && info.market === market ? info.source : 'override'
  return (
    <div className="flex items-center gap-2 text-2xs text-gray-500">
      <label htmlFor="kp-market" className="whitespace-nowrap">
        {__('Market', 'digispot-ai')}
      </label>
      <AppSelect
        id="kp-market"
        value={market}
        onChange={(v) => onChange(v)}
        size="sm"
        className={`w-auto min-w-[10rem] ${info?.guessed && info.market === market ? 'border-amber-300' : ''}`}
        options={(markets.length ? markets.map((m) => m.market) : [market]).map((code) => ({
          value: code,
          label: MARKET_NAMES[code] ? `${MARKET_NAMES[code]} (${code})` : code,
        }))}
      />
      <span className={info?.guessed && info.market === market ? 'text-amber-700' : ''}>
        {info?.guessed && info.market === market ? __('A guess — choose yours', 'digispot-ai') : sprintf(_x('From %s', '%s: market source label', 'digispot-ai'), MARKET_SOURCE_LABEL[source])}
      </span>
    </div>
  )
}

/**
 * Signed-out pitch. The free views (Page demand, Check a keyword) sell Keyword Pulse
 * estimates; Discover sells the premium, exact data and carries the crown, so the two
 * never read as the same product. Same layout either way.
 */
function ConnectTeaser({ premium = false, onSwitch }: { premium?: boolean; onSwitch: (t: KeywordTab) => void }) {
  const preview: Array<[string, string]> = premium
    ? [
        [__('Searches · exact', 'digispot-ai'), '9,900/mo'],
        [__('Difficulty', 'digispot-ai'), sprintf(_x('%s · Hard', '%s: difficulty score', 'digispot-ai'), '62')],
        [__('CPC range', 'digispot-ai'), '$2.10–$6.80'],
        [__('12-month trend', 'digispot-ai'), '+18%'],
      ]
    : [
        [__('Est. searches', 'digispot-ai'), '12,000/mo'],
        ['CPC', '$4.20'],
        [__('Competition', 'digispot-ai'), __('High', 'digispot-ai')],
        [__('Related', 'digispot-ai'), '48,000/mo'],
      ]
  return (
    <Card>
      <CardContent className="p-6">
        <div className="grid grid-cols-1 items-center gap-6 lg:grid-cols-2">
          <div className="min-w-0 space-y-2">
            {premium ? (
              <div className="inline-flex items-center gap-1.5 rounded-full bg-amber-50 border border-amber-200 px-2.5 py-0.5 text-2xs font-bold uppercase tracking-wider text-amber-800">
                <CrownIcon size={12} /> {__('Premium · uses data credits', 'digispot-ai')}
              </div>
            ) : (
              <div className="inline-flex items-center gap-1.5 rounded-full bg-brand-50 border border-brand-200 px-2.5 py-0.5 text-2xs font-bold uppercase tracking-wider text-brand-700">
                <Sparkles size={12} /> {__('Free with a Digispot account', 'digispot-ai')}
              </div>
            )}
            <h3 className="text-base font-semibold text-gray-900">
              {premium ? __('Exact keyword data before you invest in a page', 'digispot-ai') : __('Know the demand before you write', 'digispot-ai')}
            </h3>
            <p className="text-sm text-gray-600">
              {premium
                ? __('More accurate than the free Check a keyword: the latest monthly searches, keyword difficulty, CPC range, a 12-month trend, SERP features, search intent and related keywords from Digispot AI. Each result is saved on this site for 30 days, so opening it again costs nothing.', 'digispot-ai')
                : __('Free monthly search and cost-per-click estimates (Keyword Pulse) for every page and any keyword. No credits, no separate tool: connect once and they show up here, on each page\'s audit, in the Pages list, under every focus keyword field and next to your Search Console queries.', 'digispot-ai')}
            </p>
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
              <Link
                to="/settings/cloud"
                className="inline-flex items-center gap-1.5 rounded-lg bg-brand-500 px-4 py-2 text-sm font-semibold text-white shadow-xs hover:shadow-md transition-all"
              >
                {__('Connect Digispot', 'digispot-ai')} <ArrowRight size={14} />
              </Link>
              <button
                type="button"
                onClick={() => onSwitch(premium ? 'check' : 'discover')}
                className="inline-flex items-center gap-1 text-xs font-semibold text-brand-600 hover:text-brand-800 hover:underline"
              >
                {premium ? __('Or start with free estimates in Check a keyword', 'digispot-ai') : (
                  <>
                    <CrownIcon size={12} /> {__('Need exact data and difficulty? Try Discover', 'digispot-ai')}
                  </>
                )}
              </button>
            </div>
          </div>
          <div
            className={`w-full rounded-xl border p-4 space-y-2.5 select-none ${premium ? 'border-amber-200 bg-amber-50/40' : 'border-gray-200 bg-gray-50/70'}`}
            aria-hidden
          >
            <div className="flex items-center gap-1 text-2xs uppercase tracking-wide text-gray-500 font-semibold">
              {premium && <CrownIcon size={11} />}
              {premium ? __('Preview · exact data', 'digispot-ai') : __('Preview · free estimates', 'digispot-ai')}
            </div>
            <div className="text-sm font-semibold text-gray-800">{__('best seo plugin', 'digispot-ai')}</div>
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
              {preview.map(([l, v]) => (
                <div key={l} className="rounded-lg bg-white border border-gray-200 px-2.5 py-2">
                  <div className="text-2xs text-gray-500">{l}</div>
                  <div className="text-sm font-bold text-gray-800">{v}</div>
                </div>
              ))}
            </div>
          </div>
        </div>
      </CardContent>
    </Card>
  )
}

function ResultSkeleton() {
  return (
    <div className="space-y-3">
      <div className="grid grid-cols-2 md:grid-cols-4 gap-2.5">
        {Array.from({ length: 4 }).map((_, i) => (
          <Skeleton key={i} className="h-16 w-full rounded-xl" />
        ))}
      </div>
      <Skeleton className="h-48 w-full rounded-xl" />
    </div>
  )
}

function StatTile({ label, value, sub, tone }: { label: string; value: string; sub?: string; tone?: 'green' | 'amber' | 'red' }) {
  const toneClass = tone ? { green: 'text-emerald-700', amber: 'text-amber-700', red: 'text-red-700' }[tone] : 'text-gray-900'
  return (
    <div className="rounded-xl border border-gray-200 bg-white px-3.5 py-3">
      <div className="text-3xs font-semibold uppercase tracking-wider text-gray-400">{label}</div>
      <div className={`mt-0.5 text-lg font-bold tabular-nums leading-tight ${toneClass}`}>{value}</div>
      {sub && <div className="text-2xs text-gray-500 mt-0.5 truncate">{sub}</div>}
    </div>
  )
}

function CompetitionBar({ value }: { value: number | null }) {
  if (value === null) return null
  const band = competitionBand(value)
  const color = band ? { green: 'bg-emerald-500', amber: 'bg-amber-500', red: 'bg-red-500' }[band.tone] : 'bg-gray-300'
  return (
    <div className="h-1.5 w-full rounded-full bg-gray-100 overflow-hidden" aria-hidden>
      <div className={`h-full ${color}`} style={{ width: `${Math.round(value * 100)}%` }} />
    </div>
  )
}

function ResultView({
  data,
  cached,
  onResearch,
  onCopy,
  copied,
  onExact,
}: {
  data: KeywordLookupData
  cached: boolean
  onResearch: (keyword: string) => void
  onCopy: (text: string) => void
  copied: string | null
  /** Hand the keyword to the paid tab. */
  onExact: (keyword: string) => void
}) {
  const m = data.match.metrics
  const band = competitionBand(m.competition)
  const closest = data.match.type === 'closest'
  const similar = useMemo(
    () => [...data.similar].sort((a, b) => (b.metrics.searchVolume ?? -1) - (a.metrics.searchVolume ?? -1)),
    [data.similar]
  )
  const totalSimilarVolume = similar.reduce((s, x) => s + (x.metrics.searchVolume ?? 0), 0)

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-baseline justify-between gap-2 px-1">
        <div className="min-w-0">
          <h2 className="text-base font-semibold text-gray-900 truncate">
            {m.keyword}
            <span className="ml-2 text-xs font-medium text-gray-400">{data.market}</span>
          </h2>
          {closest && (
            <p className="text-2xs text-amber-700">
              {sprintf(_x('No exact row for “%s” — showing the closest keyword in the dataset.', '%s: keyword', 'digispot-ai'), data.keyword)}
            </p>
          )}
          {(m.industry || m.topic || m.city) && (
            <p className="text-2xs text-gray-500">
              {m.city ? sprintf(_x('Local: %s', '%s: service and city, e.g. dentist Bengaluru', 'digispot-ai'), `${m.service ?? ''} ${m.city}`.trim()) : [m.industry, m.department, m.topic && sprintf(_x('topic “%s”', '%s: topic', 'digispot-ai'), m.topic)].filter(Boolean).join(' · ')}
            </p>
          )}
        </div>
        <div className="flex items-center gap-3 text-2xs text-gray-400">
          <button
            type="button"
            onClick={() => onExact(m.keyword)}
            className="inline-flex items-center gap-1 rounded-md border border-amber-200 bg-amber-50/70 px-2 py-0.5 font-semibold text-amber-800 hover:bg-amber-50"
            title={__('Premium keyword research: more accurate, up-to-date volume, keyword difficulty, CPC range, 12-month trend and related keywords', 'digispot-ai')}
          >
            <CrownIcon size={11} /> {__('Get exact data', 'digispot-ai')}
          </button>
          <span>
          {cached
            ? sprintf(_x('Keyword Pulse · free estimate · dataset %s · from local cache', '%s: dataset version', 'digispot-ai'), data.datasetVersion)
            : sprintf(_x('Keyword Pulse · free estimate · dataset %s', '%s: dataset version', 'digispot-ai'), data.datasetVersion)}
          </span>
        </div>
      </div>

      <div className="grid grid-cols-2 md:grid-cols-4 gap-2.5">
        <StatTile label={__('Monthly searches', 'digispot-ai')} value={formatVolume(m)} sub={m.volumeStatus === 'UNDER_100' ? __('Under 100 a month', 'digispot-ai') : __('Rounded estimate', 'digispot-ai')} />
        <StatTile label={__('Cost per click', 'digispot-ai')} value={formatCpc(m.cpc, data.cpcCurrency)} sub={__('What advertisers pay', 'digispot-ai')} />
        <div className="rounded-xl border border-gray-200 bg-white px-3.5 py-3">
          <div className="text-3xs font-semibold uppercase tracking-wider text-gray-400">{__('Competition', 'digispot-ai')}</div>
          <div className={`mt-0.5 text-lg font-bold leading-tight ${band ? { green: 'text-emerald-700', amber: 'text-amber-700', red: 'text-red-700' }[band.tone] : 'text-gray-900'}`}>
            {band ? band.label : '—'}
          </div>
          <div className="mt-1.5">
            <CompetitionBar value={m.competition} />
          </div>
        </div>
        <StatTile
          label={__('Related searches', 'digispot-ai')}
          value={totalSimilarVolume > 0 ? `${formatVolume({ searchVolume: totalSimilarVolume, volumeStatus: 'OK' })}/mo` : '—'}
          sub={similar.length ? sprintf(_x('Across %s related keywords', '%s: similar count', 'digispot-ai'), similar.length) : __('None in the dataset', 'digispot-ai')}
        />
      </div>

      {data.cluster && (
        <div className="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-xl border border-brand-100 bg-brand-50/60 px-3.5 py-2.5 text-xs text-gray-700">
          <Layers size={14} className="text-brand-600 shrink-0" />
          <span>
            {interpolate(sprintf(_x('Topic cluster <topic>“%1$s”</topic>: <n>%2$s</n> keywords, <v>%3$s</v> searches a month combined.', '%1$s: topic, %2$s: number of keywords, %3$s: combined monthly searches', 'digispot-ai'), data.cluster.topic, data.cluster.keywords, formatVolume({ searchVolume: data.cluster.volume, volumeStatus: 'OK' })), { topic: (c) => <span className="font-semibold text-gray-900">{c}</span>, n: (c) => <span className="font-semibold tabular-nums">{c}</span>, v: (c) => <span className="font-semibold tabular-nums">{c}</span> })}
          </span>
          <span className="text-2xs text-gray-500">{__('Cover the cluster with a pillar page plus supporting posts.', 'digispot-ai')}</span>
        </div>
      )}

      <Card>
        <CardContent className="p-0">
          <div className="flex items-center justify-between px-4 py-3 border-b border-gray-100">
            <h3 className="text-sm font-semibold text-gray-900">
              {__('Related keywords', 'digispot-ai')} <span className="ml-1 text-xs font-normal text-gray-500">({similar.length})</span>
            </h3>
            {totalSimilarVolume > 0 && (
              <span className="text-2xs text-gray-500">
                {formatVolume({ searchVolume: totalSimilarVolume, volumeStatus: 'OK' })}/mo across related terms
              </span>
            )}
          </div>
          {similar.length === 0 ? (
            <p className="px-4 py-6 text-sm text-gray-500 text-center">{__('No related keywords in the dataset for this term.', 'digispot-ai')}</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="bg-gray-50 border-b border-gray-200 text-xs text-gray-600">
                  <tr>
                    <th className="text-left px-4 py-2 font-semibold">{__('Keyword', 'digispot-ai')}</th>
                    <th className="text-right px-3 py-2 font-semibold">{__('Searches/mo', 'digispot-ai')}</th>
                    <th className="text-right px-3 py-2 font-semibold">{__('CPC', 'digispot-ai')}</th>
                    <th className="text-left px-3 py-2 font-semibold">{__('Competition', 'digispot-ai')}</th>
                    <th className="text-left px-3 py-2 font-semibold">{__('Relation', 'digispot-ai')}</th>
                    <th className="px-3 py-2" />
                  </tr>
                </thead>
                <tbody className="divide-y divide-gray-100">
                  {similar.map((row) => (
                    <SimilarRow
                      key={`${row.metrics.keyword}-${row.relation}`}
                      metrics={row.metrics}
                      relation={row.relation}
                      currency={data.cpcCurrency}
                      onResearch={onResearch}
                      onCopy={onCopy}
                      copied={copied === row.metrics.keyword}
                    />
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  )
}

function SimilarRow({
  metrics,
  relation,
  currency,
  onResearch,
  onCopy,
  copied,
}: {
  metrics: KeywordMetrics
  relation: keyof typeof RELATION_LABEL
  currency: string
  onResearch: (k: string) => void
  onCopy: (k: string) => void
  copied: boolean
}) {
  const band = competitionBand(metrics.competition)
  return (
    <tr className="hover:bg-gray-50 transition-colors">
      <td className="px-4 py-2">
        <button type="button" onClick={() => onResearch(metrics.keyword)} className="font-medium text-gray-900 hover:text-brand-700 text-left">
          {metrics.keyword}
        </button>
      </td>
      <td className="px-3 py-2 text-right font-semibold tabular-nums text-gray-900">{formatVolume(metrics)}</td>
      <td className="px-3 py-2 text-right tabular-nums text-gray-600">{formatCpc(metrics.cpc, currency)}</td>
      <td className="px-3 py-2">
        <div className="flex items-center gap-2 min-w-[7rem]">
          <div className="w-14">
            <CompetitionBar value={metrics.competition} />
          </div>
          <span className="text-xs text-gray-600">{band?.label ?? '—'}</span>
        </div>
      </td>
      <td className="px-3 py-2 text-xs text-gray-500">{RELATION_LABEL[relation]}</td>
      <td className="px-3 py-2 text-right whitespace-nowrap">
        <button
          type="button"
          onClick={() => onCopy(metrics.keyword)}
          title={__('Copy keyword', 'digispot-ai')}
          aria-label={sprintf(_x('Copy %s', '%s: keyword', 'digispot-ai'), metrics.keyword)}
          className="inline-flex items-center gap-1 rounded px-1.5 py-1 text-2xs text-gray-500 hover:bg-gray-100 hover:text-gray-800"
        >
          {copied ? <Check size={12} className="text-emerald-600" /> : <Copy size={12} />}
        </button>
      </td>
    </tr>
  )
}
