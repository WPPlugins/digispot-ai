"use client"

import React, { useEffect, useMemo, useState } from "react"
import { useSearchParams } from "react-router-dom"
import { Activity, ShieldCheck, ShieldAlert, Bot, RefreshCw, Trash2, Info, Sparkles, ArrowRight, Search, ListFilter, Clock, CornerUpRight, Check, Globe, ChevronDown, ExternalLink, Ban } from "lucide-react"
import { PageHeader } from "../components/ui/page-header"
import { Card, CardContent } from "../components/ui/card"
import { Button } from "../components/ui/button"
import { Badge } from "../components/ui/badge"
import { EmptyState } from "../components/ui/empty-state"
import { SearchInput } from "../components/ui/search-input"
import AppNotice from "../components/ui/app-notice"
import { AppSelect } from "../components/ui/app-select"
import { InfoTooltip } from "../components/ui/info-tooltip"
import {
  getCrawlLog,
  getCrawlStats,
  getCrawlTrends,
  deleteCrawlHit,
  getCrawlSettings,
  updateCrawlSettings,
  getReferrals,
  getReferralTrends,
  getCrawlEvents,
  getIpRanges,
  type IpRangesResponse,
  type CrawlHit,
  type CrawlStats,
  type TrendPoint,
  type ReferralHit,
  type ReferralTrendPoint,
  type CrawlEvent,
  type CrawlBudgetSummary,
  type CrawlProtect,
} from "../api/crawlLogAPI"
import { FakeCrawlerProtection } from "../components/crawl-log/FakeCrawlerProtection"
import { IpInsightPanel } from "../components/ip-insight/IpInsightPanel"
import { BlockedIpsCard } from "../components/ip-insight/BlockedIpsCard"
import { IpButton, asnLabel, countryFlag, verificationBadge } from "../components/ip-insight/ipDisplay"
import { blockIps, getIpBlocklist } from "../api/ipBlocklistApi"
import { redirectsApi } from "../api/handleRedirects"
import { toUserApiMessage } from "../api/apiErrors"
import { __, _x, _nx, sprintf } from '@wordpress/i18n';
import { interpolate } from '../lib/i18n';

/**
 * Crawl Log — the two-sided AI traffic story.
 *
 * Two top-level modes:
 *   - "Bot Crawls":  which crawlers hit the site (verified vs spoofed), the
 *      existing two-tier hot/daily views.
 *   - "AI Referrals": humans arriving FROM an AI answer engine (ChatGPT, Claude,
 *      Perplexity, Gemini, Copilot, Google AI Mode) — closing the funnel
 *      "AI crawled you → a person clicked through from an AI answer".
 */

/** Colour-code the response the crawler actually received. */
const statusBadge = (code: number) => {
  if (code >= 500) return <Badge className="bg-red-100 text-red-800">{code}</Badge>
  if (code === 404 || code === 410) return <Badge className="bg-amber-100 text-amber-800">{code}</Badge>
  if (code >= 300 && code < 400) return <Badge className="bg-brand-100 text-brand-800">{code}</Badge>
  if (code >= 200 && code < 300) return <Badge className="bg-green-100 text-green-800">{code}</Badge>
  return <Badge className="bg-gray-100 text-gray-600">{code || "—"}</Badge>
}

interface CrawlLogProps {
  /**
   * Which view to open on first render. Defaults to "crawls".
   * Prefer ?view=referrals on /crawl-log for deep links.
   */
  initialMode?: "crawls" | "referrals"
  /** Hide the crawls/referrals toggle (when the surrounding nav already scopes the view). */
  hideModeToggle?: boolean
}

export default function CrawlLog({ initialMode = "crawls", hideModeToggle = false }: CrawlLogProps = {}) {
  const [searchParams, setSearchParams] = useSearchParams()
  const viewParam = searchParams.get("view")
  const resolvedInitial: "crawls" | "referrals" =
    viewParam === "referrals" || viewParam === "crawls" ? viewParam : initialMode
  const [stats, setStats] = useState<CrawlStats | null>(null)
  const [hits, setHits] = useState<CrawlHit[]>([])
  const [trends, setTrends] = useState<TrendPoint[]>([])
  const [referrals, setReferrals] = useState<ReferralHit[]>([])
  const [refTrends, setRefTrends] = useState<ReferralTrendPoint[]>([])
  const [refPlatforms, setRefPlatforms] = useState<Record<string, { label: string; color: string }>>({})
  const [loading, setLoading] = useState(true)
  const [filter, setFilter] = useState<string>("")
  const [platformFilter, setPlatformFilter] = useState<string>("")
  const [trustProxy, setTrustProxy] = useState(false)
  const [protect, setProtect] = useState<CrawlProtect | null>(null)
  const [view, setView] = useState<"live" | "detail" | "trend">("live")
  const [events, setEvents] = useState<CrawlEvent[]>([])
  const [eventsTotal, setEventsTotal] = useState(0)
  const [windowHours, setWindowHours] = useState(48)
  const [statusFilter, setStatusFilter] = useState<number>(0)
  const [botFilter, setBotFilter] = useState<string>("")
  const [eventsPage, setEventsPage] = useState(1)
  const [eventSearch, setEventSearch] = useState("")
  const [searchInput, setSearchInput] = useState("")
  const [hoursFilter, setHoursFilter] = useState<number>(0)
  const [budget, setBudget] = useState<CrawlBudgetSummary | null>(null)
  const [botFacets, setBotFacets] = useState<Array<{ bot_id: string; hits: number }>>([])
  const [eventsLoading, setEventsLoading] = useState(true)
  // Inline "fix this 404" flow: which path is being redirected, and the target.
  const [fixPath, setFixPath] = useState<string | null>(null)
  const [fixTarget, setFixTarget] = useState("")
  const [fixBusy, setFixBusy] = useState(false)
  const [fixed, setFixed] = useState<Record<string, boolean>>({})
  const [fixError, setFixError] = useState<string | null>(null)
  const [mode, setModeState] = useState<"crawls" | "referrals">(resolvedInitial)
  // The IP panel (origin, activity, block) and the block list it changes.
  const [panelIp, setPanelIp] = useState<string | null>(null)
  const [blockVersion, setBlockVersion] = useState(0)
  const [blocked, setBlocked] = useState<string[]>([])
  const [networkBusy, setNetworkBusy] = useState<number | null>(null)
  const [networkMsg, setNetworkMsg] = useState<{ asn: number; text: string } | null>(null)
  useEffect(() => {
    getIpBlocklist().then((l) => setBlocked(l.items.map((e) => e.value))).catch(() => setBlocked([]))
  }, [blockVersion])
  const blockNetwork = async (asn: number, prefixes: string[], note: string) => {
    setNetworkBusy(asn)
    setNetworkMsg(null)
    try {
      const res = await blockIps(prefixes, { source: 'crawl', note })
      if (res.skipped.length) setNetworkMsg({ asn, text: res.skipped.map((x) => `${x.value}: ${x.message}`).join(' ') })
      setBlockVersion((v) => v + 1)
    } catch (e) {
      setNetworkMsg({ asn, text: e instanceof Error ? e.message : __('Could not block the address.', 'digispot-ai') })
    } finally {
      setNetworkBusy(null)
    }
  }
  // The view lives in the URL (?view=referrals), so a link within the SPA, Back and a reload all land on it.
  useEffect(() => {
    if (viewParam === "referrals" || viewParam === "crawls") setModeState(viewParam)
  }, [viewParam])
  const setMode = (next: "crawls" | "referrals") => {
    setModeState(next)
    if (!hideModeToggle) {
      const params = new URLSearchParams(searchParams)
      params.set("view", next)
      setSearchParams(params, { replace: true })
    }
  }
  const botName = (id: string) => stats?.bot_names?.[id] || id
  // A failed read must not look like "no crawler visits": zeros are only shown for real data.
  const [loadError, setLoadError] = useState<string | null>(null)
  const [eventsError, setEventsError] = useState<string | null>(null)

  const load = () => {
    setLoading(true)
    Promise.all([
      getCrawlStats(),
      getCrawlLog({ per_page: 100, verification: filter }),
      getCrawlTrends(90),
      getCrawlSettings(),
      getReferrals({ per_page: 100, platform: platformFilter }),
      getReferralTrends(30),
    ])
      .then(([s, list, t, set, refList, refT]) => {
        setStats(s)
        setHits(list.items)
        setTrends(t.series)
        setTrustProxy(set.trust_proxy)
        setProtect(set.protect)
        setReferrals(refList.items)
        setRefTrends(refT.series)
        setRefPlatforms(refT.platforms || {})
        setLoadError(null)
      })
      .catch((e: unknown) => setLoadError(toUserApiMessage(e)))
      .finally(() => setLoading(false))
  }

  /**
   * Raw-events fetch, deliberately separate from load(). The Live requests
   * filters (search/status/bot/time/page) change often; refetching the
   * aggregate lists and both 30-day trend series on every keystroke would be
   * wasted work. Skipped entirely in referrals mode, which never renders them.
   */
  const loadEvents = () => {
    if (mode === "referrals") {
      // Referrals never renders the live table; clear the initial loading flag
      // so the shared Refresh button isn't stuck disabled on that route.
      setEventsLoading(false)
      return
    }
    setEventsLoading(true)
    getCrawlEvents({
      per_page: 50,
      page: eventsPage,
      status: statusFilter,
      bot_id: botFilter,
      search: eventSearch,
      hours: hoursFilter,
    })
      .then((evt) => {
        setEvents(evt.items)
        setEventsTotal(evt.total)
        setWindowHours(evt.window_hours)
        setBudget(evt.summary)
        setBotFacets(evt.bots || [])
        setEventsError(null)
      })
      .catch((e: unknown) => setEventsError(toUserApiMessage(e)))
      .finally(() => setEventsLoading(false))
  }

  useEffect(load, [filter, platformFilter])
  useEffect(loadEvents, [statusFilter, botFilter, eventsPage, eventSearch, hoursFilter, mode])

  // Debounce the search box so typing doesn't fire a request per keystroke.
  useEffect(() => {
    const t = setTimeout(() => {
      setEventSearch(searchInput.trim())
      setEventsPage(1)
    }, 350)
    return () => clearTimeout(t)
  }, [searchInput])

  /**
   * Create a 301 from a crawled URL that returned an error. A log that only
   * reports broken URLs makes you go find them again in another screen; this
   * closes the loop where the problem is visible. Reuses the redirects module's
   * own API, so the redirect behaves exactly like a hand-made one.
   */
  const createRedirect = async () => {
    const target = fixTarget.trim()
    if (!fixPath || !target) return
    setFixBusy(true)
    setFixError(null)
    try {
      await redirectsApi.createRedirect({ old_url: fixPath, new_url: target, redirect_type: 301 })
      setFixed((f) => ({ ...f, [fixPath]: true }))
      setFixPath(null)
      setFixTarget("")
    } catch (e) {
      setFixError(e instanceof Error ? e.message : __('Could not create the redirect', 'digispot-ai'))
    } finally {
      setFixBusy(false)
    }
  }

  const handleDelete = async (id: number) => {
    await deleteCrawlHit(id)
    setHits((h) => h.filter((x) => x.id !== id))
  }

  const toggleProxy = async () => {
    const next = !trustProxy
    setTrustProxy(next)
    setProtect((await updateCrawlSettings({ trust_proxy: next })).protect)
  }

  // Aggregate the trend series into a complete 90-day calendar per bot. The
  // API omits zero-hit days, so filling those gaps keeps the chart's timeline honest.
  const trendByBot = useMemo(() => {
    const map = new Map<string, Map<string, number>>()
    for (const p of trends) {
      const days = map.get(p.bot_id) || new Map<string, number>()
      days.set(p.day, (days.get(p.day) || 0) + p.hits)
      map.set(p.bot_id, days)
    }
    const today = new Date()
    // The API cutoff is 90 days ago (inclusive), so it can contain 91 date keys.
    const calendarDays = Array.from({ length: 91 }, (_, index) => {
      const date = new Date(Date.UTC(today.getUTCFullYear(), today.getUTCMonth(), today.getUTCDate() - (90 - index)))
      return date.toISOString().slice(0, 10)
    })
    return Array.from(map.entries()).map(([bot, observedDays]) => {
      const days = calendarDays.map((day) => ({ day, hits: observedDays.get(day) || 0 }))
      return {
        bot,
        total: days.reduce((sum, day) => sum + day.hits, 0),
        activeDays: days.filter((day) => day.hits > 0).length,
        days,
      }
    }).filter((bot) => bot.total > 0).sort((a, b) => b.total - a.total)
  }, [trends])

  const trendTotal = trendByBot.reduce((sum, bot) => sum + bot.total, 0)

  // Referral trend series → per-platform daily totals (same shape as trendByBot).
  const refTrendByPlatform = useMemo(() => {
    const map = new Map<string, { day: string; hits: number }[]>()
    for (const p of refTrends) {
      const arr = map.get(p.platform) || []
      arr.push({ day: p.day, hits: p.hits })
      map.set(p.platform, arr)
    }
    return Array.from(map.entries())
      .map(([platform, days]) => ({
        platform,
        total: days.reduce((s, d) => s + d.hits, 0),
        days,
      }))
      .sort((a, b) => b.total - a.total)
  }, [refTrends])

  const maxRefTrend = Math.max(1, ...refTrendByPlatform.flatMap((b) => b.days.map((d) => d.hits)))

  return (
    <div className="space-y-4">
      {/* The header describes the whole page and stays fixed while the tabs
          below switch; only when embedded without the toggle (AI SEO → AI
          Referrals) does it take the referrals title. */}
      <PageHeader
        title={hideModeToggle && mode === "referrals" ? __('AI Referrals', 'digispot-ai') : __('Crawl Log', 'digispot-ai')}
        description={
          hideModeToggle && mode === "referrals"
            ? __('Humans arriving from AI answer engines (ChatGPT, Claude, Perplexity, Gemini, Copilot) after crawlers index your pages.', 'digispot-ai')
            : __('Which bots crawl your site, and which humans arrive from AI answer engines.', 'digispot-ai')
        }
        icon={hideModeToggle && mode === "referrals" ? <Sparkles size={16} /> : <Activity size={16} />}
        actions={
          <Button variant="outline" size="sm" onClick={() => { load(); loadEvents() }} disabled={loading || eventsLoading}>
            <RefreshCw className={`w-4 h-4 ${loading || eventsLoading ? "animate-spin" : ""}`} />
            {__('Refresh', 'digispot-ai')}
          </Button>
        }
      />

      {/* Mode toggle: bot crawls vs AI referrals. Hidden when the surrounding
          nav already scopes the view (e.g. the AI SEO → AI Referrals tab). */}
      {!hideModeToggle && (
        <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:gap-4">
        <div className="flex w-fit shrink-0 gap-1 rounded-lg border border-gray-200 bg-gray-100 p-0.5">
          <button
            type="button"
            className={`inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-semibold transition-colors ${
              mode === "crawls" ? "bg-white text-gray-900 shadow-xs" : "text-gray-600 hover:text-gray-900"
            }`}
            onClick={() => setMode("crawls")}
          >
            <Bot className="w-3.5 h-3.5" /> {__('Bot Crawls', 'digispot-ai')}
          </button>
          <button
            type="button"
            className={`inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-semibold transition-colors ${
              mode === "referrals" ? "bg-white text-gray-900 shadow-xs" : "text-gray-600 hover:text-gray-900"
            }`}
            onClick={() => setMode("referrals")}
          >
            <Sparkles className="w-3.5 h-3.5" /> {__('AI Referrals', 'digispot-ai')}
          </button>
        </div>
        <p className="text-xs text-gray-500">
          {mode === "referrals"
            ? __('Humans arriving from AI answer engines (ChatGPT, Claude, Perplexity, Gemini, Copilot) after crawlers index your pages.', 'digispot-ai')
            : __('Search, social and AI bots hitting your site — verified vs spoofed, what they request and what they get back.', 'digispot-ai')}
        </p>
        </div>
      )}

      {mode === "referrals" ? (
        <ReferralsView
          stats={stats}
          referrals={referrals}
          refTrendByPlatform={refTrendByPlatform}
          platforms={refPlatforms}
          maxRefTrend={maxRefTrend}
          loading={loading}
          platformFilter={platformFilter}
          setPlatformFilter={setPlatformFilter}
        />
      ) : (
        <>
      {/* Module-off notice. The Crawl Log module ships disabled, so without this
          the whole screen reads as a broken feature showing zeros. */}
      {stats && stats.module_enabled === false && (
        <AppNotice
          variant="warning"
          title={__('Crawl logging is turned off', 'digispot-ai')}
          message={__('No crawler activity is being recorded. Enable the Crawl Log module in Settings → Modules to start capturing Googlebot, Bingbot, and AI crawler requests.', 'digispot-ai')}
        />
      )}

      {(loadError || eventsError) && (
        <AppNotice
          variant="error"
          title={__('Could not load the crawl log', 'digispot-ai')}
          message={sprintf(_x('%s. The numbers below are not your real crawler activity until this loads.', '%s: error message', 'digispot-ai'), (loadError || eventsError || '').replace(/[.\s]+$/, ''))}
          action={{ label: __('Retry', 'digispot-ai'), onClick: () => { load(); loadEvents() } }}
        />
      )}

      {/* Stat cards */}
      <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
        <StatCard label={__('Crawler hits (7d)', 'digispot-ai')} value={stats?.totals.hits ?? 0} icon={Bot} />
        <StatCard label={__('IP-verified', 'digispot-ai')} value={stats?.totals.verified ?? 0} icon={ShieldCheck} tone="green" />
        <StatCard label={__('Spoofed', 'digispot-ai')} value={stats?.totals.spoofed ?? 0} icon={ShieldAlert} tone="red" />
        <StatCard label={__('AI crawler hits', 'digispot-ai')} value={stats?.totals.ai_hits ?? 0} icon={Activity} tone="brand" />
      </div>

      {/* Spoofed callout: only while the "Block fake crawlers" card (which carries the
          same count and the fix) is not on the page, so the number is not shown three times. */}
      {stats && stats.totals.spoofed > 0 && !protect && (
        <AppNotice
          variant="error"
          title={sprintf(_nx('%s spoofed request', '%s spoofed requests', stats.totals.spoofed, '%s: spoofed', 'digispot-ai'), stats.totals.spoofed)}
          message={__('Requests claimed to be a known crawler but came from IPs outside the vendor\'s published ranges or network.', 'digispot-ai')}
        />
      )}
      {stats?.spoofed_networks && stats.spoofed_networks.length > 0 && (
        <Card>
          <CardContent className="py-3 space-y-2">
            <h3 className="flex items-center gap-1.5 text-sm font-medium text-gray-900">
              <ShieldAlert size={15} className="text-red-500" />
              {__('Where the fake crawlers come from', 'digispot-ai')}
              <InfoTooltip content={__('Networks that sent a crawler user agent which failed verification. Datacenter networks are scrapers renting servers: block their ranges here, or at your firewall or CDN. robots.txt does not stop them.', 'digispot-ai')} />
            </h3>
            <ul className="divide-y divide-gray-100 text-sm">
              {stats.spoofed_networks.map((n) => {
                const prefixes = n.prefixes ?? []
                const done = prefixes.length > 0 && prefixes.every((p) => blocked.includes(p))
                const bots = n.bots.map(botName).join(', ')
                return (
                <li key={n.asn} className="py-1.5">
                 <div className="flex items-center gap-3">
                  <span className="w-5 text-center">{countryFlag(n.country)}</span>
                  <span className="w-20 font-mono text-2xs text-gray-500">{asnLabel(n.asn)}</span>
                  <span className="flex min-w-0 flex-1 items-center gap-2">
                    <span className="truncate text-gray-900">{n.org || __('Unknown network', 'digispot-ai')}</span>
                    {n.hosting && <Badge size="xs" variant="warning" className="shrink-0">{__('Datacenter', 'digispot-ai')}</Badge>}
                  </span>
                  <span className="max-w-[200px] truncate text-xs text-gray-500" title={bots}>{bots}</span>
                  <span className="w-20 text-right text-xs tabular-nums text-gray-700">
                    {sprintf(_nx('%s hit', '%s hits', n.hits, '%s: hits', 'digispot-ai'), n.hits.toLocaleString())}
                  </span>
                  <span className="flex w-36 justify-end">
                    {done ? (
                      <Badge size="xs" variant="error">{__('Blocked', 'digispot-ai')}</Badge>
                    ) : prefixes.length > 0 ? (
                      <Button
                        size="sm"
                        variant="outline"
                        className="h-8"
                        disabled={networkBusy === n.asn}
                        title={prefixes.join(', ')}
                        onClick={() => blockNetwork(n.asn, prefixes, [n.hosting || n.org, asnLabel(n.asn), n.country].filter(Boolean).join(', '))}
                      >
                        <Ban />
                        {sprintf(_nx('Block %d range', 'Block %d ranges', prefixes.length, '%d: number of IP ranges', 'digispot-ai'), prefixes.length)}
                      </Button>
                    ) : null}
                  </span>
                 </div>
                  {networkMsg?.asn === n.asn && <p className="mt-1 text-xs text-red-700">{networkMsg.text}</p>}
                </li>
                )
              })}
            </ul>
          </CardContent>
        </Card>
      )}

      {protect && <FakeCrawlerProtection protect={protect} onSaved={setProtect} />}

      <BlockedIpsCard source="crawl" refreshKey={blockVersion} onOpenIp={setPanelIp} onChanged={() => setBlockVersion((v) => v + 1)} />
      <IpInsightPanel ip={panelIp} source="crawl" onClose={() => setPanelIp(null)} onChanged={() => setBlockVersion((v) => v + 1)} />

      {/* Coverage caveat */}
      <p className="flex items-start gap-1.5 text-xs text-gray-500">
        <Info className="w-3.5 h-3.5 mt-0.5 shrink-0" />
        {stats?.note ||
          __('Best-effort within PHP; requests served from a full-page cache or CDN may not reach WordPress and are not counted.', 'digispot-ai')}
      </p>

      {/* View toggle */}
      <div className="flex items-center justify-between">
        <div className="flex gap-1 rounded-lg border border-gray-200 bg-gray-100 p-0.5">
          <button
            type="button"
            className={`rounded-md px-3 py-1.5 text-xs font-semibold transition-colors ${view === "live" ? "bg-white text-gray-900 shadow-xs" : "text-gray-600 hover:text-gray-900"}`}
            onClick={() => setView("live")}
          >
            {__('Live requests', 'digispot-ai')}
          </button>
          <button
            type="button"
            className={`rounded-md px-3 py-1.5 text-xs font-semibold transition-colors ${view === "detail" ? "bg-white text-gray-900 shadow-xs" : "text-gray-600 hover:text-gray-900"}`}
            onClick={() => setView("detail")}
          >
            {__('Last 7 days — by URL', 'digispot-ai')}
          </button>
          <button
            type="button"
            className={`rounded-md px-3 py-1.5 text-xs font-semibold transition-colors ${view === "trend" ? "bg-white text-gray-900 shadow-xs" : "text-gray-600 hover:text-gray-900"}`}
            onClick={() => setView("trend")}
          >
            {__('90-day trend', 'digispot-ai')}
          </button>
        </div>
      </div>

      {/* Live requests (raw per-request log, tier 0) — the "what exactly happened"
          view competitors expose as a server-log reader. Short window + hard row
          cap keep it small; see Digispot_Crawl_Events. */}
      {view === "live" && (
        <Card>
          <CardContent className="p-0">
            {/* Crawl-budget banner: the "so what" before the raw rows. */}
            {budget && budget.total > 0 && (
              <div className="border-b bg-gray-50/70 px-4 py-3">
                <div className="flex flex-wrap items-center gap-x-6 gap-y-2 text-sm">
                  <div>
                    <span className="font-semibold text-gray-900">{budget.total.toLocaleString()}</span>
                    <span className="text-gray-500"> {__('crawler requests', 'digispot-ai')}</span>
                  </div>
                  <div>
                    <span className="font-semibold text-gray-900">{budget.unique_paths.toLocaleString()}</span>
                    <span className="text-gray-500"> {__('unique URLs', 'digispot-ai')}</span>
                  </div>
                  <div>
                    <span className={`font-semibold ${budget.error_rate >= 10 ? "text-red-600" : "text-gray-900"}`}>
                      {budget.error_rate}%
                    </span>
                    <span className="text-gray-500"> {__('of crawl budget hit errors', 'digispot-ai')}</span>
                  </div>
                  {budget.redirects > 0 && (
                    <div>
                      <span className="font-semibold text-gray-900">{budget.redirects.toLocaleString()}</span>
                      <span className="text-gray-500"> {__('redirects', 'digispot-ai')}</span>
                    </div>
                  )}
                </div>
                {budget.wasted_budget.length > 0 && (
                  <div className="mt-2 flex flex-wrap items-center gap-1.5 text-xs">
                    <span className="text-gray-500">{__('Wasting the most crawl budget:', 'digispot-ai')}</span>
                    {budget.wasted_budget.slice(0, 3).map((w) => (
                      <button
                        key={`${w.path}-${w.status_code}`}
                        className="rounded bg-amber-100 px-1.5 py-0.5 font-mono text-amber-900 hover:bg-amber-200"
                        onClick={() => { setSearchInput(w.path); setEventsPage(1) }}
                        title={sprintf(_x('%1$s requests returned %2$s — click to filter', '%1$s: hits, %2$s: status code', 'digispot-ai'), w.hits, w.status_code)}
                      >
                        {w.path} <span className="opacity-70">({w.status_code} ×{w.hits})</span>
                      </button>
                    ))}
                  </div>
                )}
              </div>
            )}

            <div className="flex flex-wrap items-center gap-2 px-4 py-2 border-b text-sm">
              <SearchInput
                containerClassName="w-56"
                value={searchInput}
                onChange={setSearchInput}
                placeholder={__('Search URL or user agent…', 'digispot-ai')}
                className="rounded border-gray-200 py-1"
                clearable={false}
                aria-label={__('Search crawl events', 'digispot-ai')}
              />

              <AppSelect
                value={String(hoursFilter)}
                onChange={(v) => { setHoursFilter(Number(v)); setEventsPage(1) }}
                size="sm"
                className="w-auto min-w-[8rem]"
                aria-label={__('Time range', 'digispot-ai')}
                options={[
                  { value: '0', label: sprintf(_x('Last %sh (all)', '%s: window hours', 'digispot-ai'), windowHours) },
                  { value: '1', label: __('Last hour', 'digispot-ai') },
                  { value: '6', label: __('Last 6 hours', 'digispot-ai') },
                  { value: '24', label: __('Last 24 hours', 'digispot-ai') },
                ]}
              />

              <AppSelect
                value={botFilter}
                onChange={(v) => { setBotFilter(v); setEventsPage(1) }}
                size="sm"
                className="w-auto min-w-[8rem]"
                aria-label={__('Filter by bot', 'digispot-ai')}
                options={[
                  { value: '', label: __('All bots', 'digispot-ai') },
                  ...botFacets.map((b) => ({
                    value: String(b.bot_id),
                    label: `${botName(b.bot_id)} (${b.hits})`,
                  })),
                ]}
              />

              <ListFilter className="w-3.5 h-3.5 text-gray-400 ml-1" />
              {[
                { v: 0, label: __('All', 'digispot-ai') },
                { v: 200, label: "2xx" },
                { v: 300, label: "3xx" },
                { v: 400, label: "4xx" },
                { v: 500, label: "5xx" },
              ].map((o) => (
                <button
                  key={o.v}
                  className={`px-2 py-0.5 rounded text-xs ${statusFilter === o.v ? "bg-brand-500 text-white" : "bg-gray-100"}`}
                  onClick={() => { setStatusFilter(o.v); setEventsPage(1) }}
                >
                  {o.label}
                </button>
              ))}

              <span className="ml-auto text-xs text-gray-400">
                {sprintf(_nx('%s request', '%s requests', eventsTotal, '%s: events total', 'digispot-ai'), eventsTotal.toLocaleString())}
              </span>
            </div>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="bg-gray-50 text-left text-gray-500">
                  <tr>
                    <th className="px-4 py-2 font-medium whitespace-nowrap">{__('Time', 'digispot-ai')}</th>
                    <th className="px-4 py-2 font-medium">{__('Bot', 'digispot-ai')}</th>
                    <th className="px-4 py-2 font-medium">{__('URL path', 'digispot-ai')}</th>
                    <th className="px-4 py-2 font-medium">{__('Status', 'digispot-ai')}</th>
                    <th className="px-4 py-2 font-medium">{__('IP', 'digispot-ai')}</th>
                    <th className="px-4 py-2 font-medium">{__('User agent', 'digispot-ai')}</th>
                    <th className="px-4 py-2"></th>
                  </tr>
                </thead>
                <tbody>
                  {events.map((e) => (
                    <React.Fragment key={e.id}>
                    <tr className="border-t hover:bg-gray-50">
                      <td className="px-4 py-2 text-gray-500 text-xs whitespace-nowrap font-mono">{e.created_at}</td>
                      <td className="px-4 py-2">
                        <button
                          className="font-medium text-brand-600 hover:underline"
                          onClick={() => { setBotFilter(e.bot_id); setEventsPage(1) }}
                          title={sprintf(_x('Filter to %s', '%s: crawler name', 'digispot-ai'), botName(e.bot_id))}
                        >
                          {botName(e.bot_id)}
                        </button>
                      </td>
                      <td className="px-4 py-2 text-gray-600 max-w-[260px] truncate" title={e.path}>{e.path}</td>
                      <td className="px-4 py-2">{statusBadge(e.status_code)}</td>
                      <td className="whitespace-nowrap px-4 py-2"><IpButton ip={e.ip} origin={e.origin} onOpen={setPanelIp} /></td>
                      <td className="px-4 py-2 text-gray-400 text-xs max-w-[240px] truncate" title={e.user_agent || ""}>
                        {e.user_agent}
                      </td>
                      <td className="px-4 py-2 text-right whitespace-nowrap">
                        {(e.status_code === 404 || e.status_code === 410) && stats?.redirects_enabled !== false && (
                          fixed[e.path] ? (
                            <span className="inline-flex items-center gap-1 text-xs text-green-700">
                              <Check className="w-3.5 h-3.5" /> {__('Redirected', 'digispot-ai')}
                            </span>
                          ) : (
                            <button
                              className="inline-flex items-center gap-1 rounded border px-1.5 py-0.5 text-xs text-gray-600 hover:bg-gray-100"
                              onClick={() => {
                                setFixPath(fixPath === e.path ? null : e.path)
                                setFixTarget("")
                                setFixError(null)
                              }}
                              title={__('Create a 301 redirect for this URL', 'digispot-ai')}
                            >
                              <CornerUpRight className="w-3.5 h-3.5" /> {__('Redirect', 'digispot-ai')}
                            </button>
                          )
                        )}
                      </td>
                    </tr>
                    {fixPath === e.path && (
                      <tr className="border-t bg-brand-50/50">
                        <td colSpan={7} className="px-4 py-2">
                          <div className="flex flex-wrap items-center gap-2 text-xs">
                            <span className="text-gray-600">
                              {interpolate(sprintf(_x('301 redirect <code>%s</code> →', '%s: URL path; the target field follows the arrow', 'digispot-ai'), e.path), { code: (c) => <code className="font-mono text-gray-900">{c}</code> })}
                            </span>
                            <input
                              autoFocus
                              value={fixTarget}
                              onChange={(ev) => setFixTarget(ev.target.value)}
                              onKeyDown={(ev) => { if (ev.key === "Enter") createRedirect() }}
                              placeholder="/replacement-page/"
                              className="w-64 rounded border border-gray-300 px-2 py-1 font-mono focus:border-brand-400 focus:outline-none"
                            />
                            <Button size="sm" onClick={createRedirect} disabled={fixBusy || !fixTarget.trim()}>
                              {fixBusy ? __('Creating…', 'digispot-ai') : __('Create redirect', 'digispot-ai')}
                            </Button>
                            <button className="text-gray-500 hover:underline" onClick={() => setFixPath(null)}>
                              {__('Cancel', 'digispot-ai')}
                            </button>
                            {fixError && <span className="text-red-600">{fixError}</span>}
                          </div>
                        </td>
                      </tr>
                    )}
                    </React.Fragment>
                  ))}
                  {!eventsLoading && events.length === 0 && (
                    <tr>
                      <td colSpan={7} className="px-4 py-10 text-center">
                        <div className="max-w-md mx-auto space-y-2">
                          <div className="flex h-10 w-10 items-center justify-center rounded-full bg-brand-50 text-brand-600 mx-auto">
                            <Clock className="w-5 h-5" />
                          </div>
                          {eventSearch || statusFilter || botFilter || hoursFilter ? (
                            <>
                              <h4 className="text-sm font-bold text-gray-900">{__('No requests match these filters', 'digispot-ai')}</h4>
                              <p className="text-xs text-gray-500 leading-relaxed">
                                {__('Try widening the time range or clearing the search.', 'digispot-ai')}
                              </p>
                              <button
                                className="mt-1 rounded border px-2 py-1 text-xs text-gray-600 hover:bg-gray-50"
                                onClick={() => {
                                  setSearchInput("")
                                  setStatusFilter(0)
                                  setBotFilter("")
                                  setHoursFilter(0)
                                  setEventsPage(1)
                                }}
                              >
                                {__('Clear filters', 'digispot-ai')}
                              </button>
                            </>
                          ) : (
                            <>
                              <h4 className="text-sm font-bold text-gray-900">{sprintf(_x('No crawler requests in the last %s hours', '%s: window hours', 'digispot-ai'), windowHours)}</h4>
                              <p className="text-xs text-gray-500 leading-relaxed">
                                {sprintf(_x('Every search-engine and AI crawler request is recorded here as it happens — with the exact time, URL, response code, IP and user agent. Detail is kept for %s hours; the 7-day and 90-day views above summarise the longer picture.', '%s: window hours', 'digispot-ai'), windowHours)}
                              </p>
                            </>
                          )}
                        </div>
                      </td>
                    </tr>
                  )}
                </tbody>
              </table>
            </div>
            {eventsTotal > 50 && (
              <div className="flex items-center justify-between border-t px-4 py-2 text-xs text-gray-500">
                <span>
                  {sprintf(_x('Page %1$s of %2$s', '%1$s: events page, %2$s: ceil', 'digispot-ai'), eventsPage, Math.ceil(eventsTotal / 50))}
                </span>
                <div className="flex gap-1">
                  <button
                    className="rounded border px-2 py-1 disabled:opacity-40"
                    disabled={eventsPage <= 1}
                    onClick={() => setEventsPage((p) => Math.max(1, p - 1))}
                  >
                    {__('Previous', 'digispot-ai')}
                  </button>
                  <button
                    className="rounded border px-2 py-1 disabled:opacity-40"
                    disabled={eventsPage >= Math.ceil(eventsTotal / 50)}
                    onClick={() => setEventsPage((p) => p + 1)}
                  >
                    {__('Next', 'digispot-ai')}
                  </button>
                </div>
              </div>
            )}
          </CardContent>
        </Card>
      )}

      {/* Detail view (hot table) */}
      {view === "detail" && (
        <Card>
          <CardContent className="p-0">
            <div className="flex items-center gap-2 px-4 py-2 border-b text-sm">
              <span className="text-gray-500">{__('Filter:', 'digispot-ai')}</span>
              {["", "verified", "spoofed", "claimed"].map((f) => (
                <button
                  key={f || "all"}
                  className={`px-2 py-0.5 rounded text-xs ${filter === f ? "bg-brand-500 text-white" : "bg-gray-100"}`}
                  onClick={() => setFilter(f)}
                >
                  {f === "" ? __('All', 'digispot-ai') : f === "verified" ? __('Verified', 'digispot-ai') : f === "spoofed" ? __('Spoofed', 'digispot-ai') : __('Claimed', 'digispot-ai')}
                </button>
              ))}
            </div>
            <table className="w-full text-sm">
              <thead className="bg-gray-50 text-left text-gray-500">
                <tr>
                  <th className="px-4 py-2 font-medium">{__('Bot', 'digispot-ai')}</th>
                  <th className="px-4 py-2 font-medium">URL</th>
                  <th className="px-4 py-2 font-medium">{__('IP', 'digispot-ai')}</th>
                  <th className="px-4 py-2 font-medium">{__('Hits', 'digispot-ai')}</th>
                  <th className="px-4 py-2 font-medium">{__('Status', 'digispot-ai')}</th>
                  <th className="px-4 py-2 font-medium">{__('Last seen', 'digispot-ai')}</th>
                  <th className="px-4 py-2"></th>
                </tr>
              </thead>
              <tbody>
                {hits.map((h) => (
                  <tr key={h.id} className="border-t hover:bg-gray-50">
                    <td className="px-4 py-2 font-medium">{botName(h.bot_id)}</td>
                    <td className="px-4 py-2 text-gray-600 max-w-[220px] truncate">{h.path}</td>
                    <td className="whitespace-nowrap px-4 py-2"><IpButton ip={h.ip} origin={h.origin} onOpen={setPanelIp} /></td>
                    <td className="px-4 py-2">{h.hits}</td>
                    <td className="px-4 py-2">{verificationBadge(h.verification)}</td>
                    <td className="px-4 py-2 text-gray-400 text-xs">{h.last_seen}</td>
                    <td className="px-4 py-2 text-right">
                      <button onClick={() => handleDelete(h.id)} className="text-gray-400 hover:text-red-500">
                        <Trash2 className="w-3.5 h-3.5" />
                      </button>
                    </td>
                  </tr>
                ))}
                {!loading && hits.length === 0 && (
                  <tr>
                    <td colSpan={7} className="px-4 py-10 text-center">
                      <div className="max-w-md mx-auto space-y-2">
                        <div className="flex h-10 w-10 items-center justify-center rounded-full bg-brand-50 text-brand-600 mx-auto">
                          <Bot className="w-5 h-5" />
                        </div>
                        <h4 className="text-sm font-bold text-gray-900">{__('Waiting for Search Engine & AI Crawlers', 'digispot-ai')}</h4>
                        <p className="text-xs text-gray-500 leading-relaxed">
                          {__('Incoming crawler visits (Googlebot, Bingbot, GPTBot, ClaudeBot) are logged automatically as they request your site.', 'digispot-ai')}
                        </p>
                        {window.location.hostname === 'localhost' && (
                          <div className="mt-2 rounded-lg bg-brand-50/70 border border-brand-200 p-2.5 text-xs text-brand-800 text-left">
                            {interpolate(__('<span>💡 Local Development Note:</span> External internet search bots cannot reach <code>localhost</code> from the public web. Crawlers will be logged automatically when deployed to a live domain or when visited by crawler user-agents.', 'digispot-ai'), { span: (c) => <span className="font-semibold">{c}</span>, code: (c) => <code className="font-mono text-2xs bg-brand-100 px-1 py-0.5 rounded">{c}</code> })}
                          </div>
                        )}
                      </div>
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </CardContent>
        </Card>
      )}

      {/* Trend view (daily rollup) */}
      {view === "trend" && (
        <Card>
          <CardContent className="space-y-0 py-0">
            {trendByBot.length > 0 && (
              <div className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 py-4">
                <div>
                  <h3 className="text-sm font-semibold text-gray-900">{__('Crawler activity', 'digispot-ai')}</h3>
                  <p className="mt-0.5 text-xs text-gray-500">{__('Daily requests over the last 90 days', 'digispot-ai')}</p>
                </div>
                <div className="flex items-center gap-5 text-right">
                  <div><div className="text-lg font-semibold tabular-nums text-gray-900">{trendTotal.toLocaleString()}</div><div className="text-xs text-gray-500">{__('requests', 'digispot-ai')}</div></div>
                  <div><div className="text-lg font-semibold tabular-nums text-gray-900">{trendByBot.length}</div><div className="text-xs text-gray-500">{__('crawlers', 'digispot-ai')}</div></div>
                </div>
              </div>
            )}
            {trendByBot.length === 0 && (
              <div className="py-10 text-center">
                <Activity className="mx-auto mb-2 h-8 w-8 text-gray-300" aria-hidden="true" />
                <p className="text-sm font-medium text-gray-700">{__('No trend data yet', 'digispot-ai')}</p>
                <p className="mt-1 text-xs text-gray-500">{__('Crawler activity will appear here when requests are recorded.', 'digispot-ai')}</p>
              </div>
            )}
            {trendByBot.map((b) => {
              const peak = Math.max(1, ...b.days.map((day) => day.hits))
              const points = b.days.map((day, index) => `${(index / (b.days.length - 1)) * 200},${34 - (day.hits / peak) * 30}`).join(' ')
              return (
                <div key={b.bot} className="grid grid-cols-[minmax(0,1fr)_minmax(100px,2fr)_auto] items-center gap-4 border-b border-gray-100 py-3 last:border-0 sm:grid-cols-[minmax(150px,1fr)_minmax(160px,2fr)_72px]">
                  <div className="min-w-0">
                    <div className="truncate text-sm font-medium text-gray-800" title={botName(b.bot)}>{botName(b.bot)}</div>
                    <div className="mt-0.5 text-xs text-gray-500">{sprintf(__('%s active days', 'digispot-ai'), b.activeDays)}</div>
                  </div>
                  <div className="min-w-0">
                    <svg viewBox="0 0 200 40" preserveAspectRatio="none" role="img" aria-label={sprintf(__('Daily requests from %s over the last 90 days', 'digispot-ai'), botName(b.bot))} className="h-9 w-full overflow-visible">
                      <line x1="0" y1="38" x2="200" y2="38" stroke="currentColor" className="text-gray-200" strokeWidth="1" />
                      <polyline points={points} fill="none" stroke="currentColor" className="text-brand-500" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round" vectorEffect="non-scaling-stroke" />
                    </svg>
                  </div>
                  <div className="text-right">
                    <div className="text-sm font-semibold tabular-nums text-gray-900">{b.total.toLocaleString()}</div>
                    <div className="text-xs text-gray-500">{__('requests', 'digispot-ai')}</div>
                  </div>
                </div>
              )
            })}
            {trendByBot.length > 0 && <div className="flex justify-between py-2 text-[11px] text-gray-400"><span>{__('90 days ago', 'digispot-ai')}</span><span>{__('Today', 'digispot-ai')}</span></div>}
          </CardContent>
        </Card>
      )}

      <IpRangesCard onLookup={setPanelIp} />

      {/* Proxy setting */}
      <Card>
        <CardContent className="flex items-center justify-between py-3">
          <div>
            <div className="text-sm font-medium">{__('Trust proxy headers for client IP', 'digispot-ai')}</div>
            <div className="text-xs text-gray-500">
              {__('Turn on behind Cloudflare or a proxy on your own network. Reads CF-Connecting-IP from Cloudflare, and X-Forwarded-For only when the request comes from a private address. Any other proxy: name it under AI Agent → Guardrails → Privacy & network.', 'digispot-ai')}
            </div>
          </div>
          <button
            onClick={toggleProxy}
            className={`relative w-10 h-5 rounded-full transition ${trustProxy ? "bg-brand-500" : "bg-gray-300"}`}
          >
            <span
              className={`absolute top-0.5 left-0.5 w-4 h-4 bg-white rounded-full transition ${trustProxy ? "translate-x-5" : ""}`}
            />
          </button>
        </CardContent>
      </Card>
        </>
      )}
    </div>
  )
}

function StatCard({
  label,
  value,
  icon: Icon,
  tone = "gray",
}: {
  label: string
  value: number
  icon: React.ComponentType<{ className?: string }>
  tone?: "gray" | "green" | "red" | "brand"
}) {
  const tones: Record<string, string> = {
    gray: "bg-gray-100 text-gray-600",
    green: "bg-emerald-50 text-emerald-600",
    red: "bg-rose-50 text-rose-600",
    brand: "bg-brand-50 text-brand-600",
  }
  return (
    <Card>
      <CardContent className="pt-3 pb-3">
        <div className="flex items-center gap-3">
          <div className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-lg ${tones[tone]}`}>
            <Icon className="w-4 h-4" />
          </div>
          <div className="min-w-0">
            <p className="text-2xs font-medium uppercase tracking-wider text-gray-500 truncate">{label}</p>
            <p className="text-lg font-semibold tabular-nums text-gray-900 leading-tight">{value.toLocaleString()}</p>
          </div>
        </div>
      </CardContent>
    </Card>
  )
}

/**
 * AI Referrals view — humans arriving from an AI answer engine.
 * Funnel headline (AI crawls → click-throughs), per-platform drill-down cards,
 * a per-URL detail table, and a per-platform trend.
 */
function ReferralsView({
  stats,
  referrals,
  refTrendByPlatform,
  maxRefTrend,
  loading,
  platformFilter,
  setPlatformFilter,
  platforms,
}: {
  stats: CrawlStats | null
  referrals: ReferralHit[]
  refTrendByPlatform: { platform: string; total: number; days: { day: string; hits: number }[] }[]
  maxRefTrend: number
  loading: boolean
  platformFilter: string
  setPlatformFilter: (p: string) => void
  platforms: Record<string, { label: string; color: string }>
}) {
  const funnel = stats?.funnel
  const byPlatform = funnel?.by_platform ?? []
  // Prefer the color carried on the referral row itself; fall back to the funnel
  // breakdown, then gray. Robust even if the /stats fetch (funnel) is missing.
  const colorOf = (platform: string) =>
    referrals.find((r) => r.platform === platform)?.platform_color ||
    byPlatform.find((p) => p.platform === platform)?.color ||
    platforms[platform]?.color ||
    "#6B7280"

  return (
    <div className="space-y-4">
      {/* Funnel headline */}
      <Card>
        <CardContent className="pt-4">
          <div className="flex flex-wrap items-center gap-4">
            <div className="flex items-center gap-3">
              <div className="flex h-9 w-9 items-center justify-center rounded-lg bg-brand-50 text-brand-600">
                <Bot className="w-4 h-4" />
              </div>
              <div>
                <p className="text-lg font-semibold tabular-nums leading-none text-gray-900">
                  {(funnel?.crawl_ai_hits ?? 0).toLocaleString()}
                </p>
                <p className="mt-0.5 text-xs text-gray-500">{__('AI crawler hits (7d)', 'digispot-ai')}</p>
              </div>
            </div>
            <ArrowRight className="w-4 h-4 text-gray-300" />
            <div className="flex items-center gap-3">
              <div className="flex h-9 w-9 items-center justify-center rounded-lg bg-brand-50 text-brand-600">
                <Sparkles className="w-4 h-4" />
              </div>
              <div>
                <p className="text-lg font-semibold tabular-nums leading-none text-gray-900">
                  {(funnel?.referral_hits ?? 0).toLocaleString()}
                </p>
                <p className="mt-0.5 text-xs text-gray-500">{__('Human visits from AI answers (7d)', 'digispot-ai')}</p>
              </div>
            </div>
            {funnel?.ratio != null && (
              <span className="ml-auto inline-flex items-center rounded-md border border-brand-200 bg-brand-50 px-2 py-0.5 text-2xs font-semibold text-brand-700">
                {sprintf(_x('%s visits per 100 AI crawls', '%s: ratio', 'digispot-ai'), funnel.ratio)}
              </span>
            )}
          </div>
        </CardContent>
      </Card>

      {/* Per-platform drill-down */}
      {byPlatform.length > 0 && (
        <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
          {byPlatform.map((p) => {
            const active = platformFilter === p.platform
            return (
              <button
                key={p.platform}
                type="button"
                onClick={() => setPlatformFilter(active ? "" : p.platform)}
                className="text-left"
              >
                <Card
                  className={
                    active
                      ? "border-brand-300 ring-1 ring-brand-500/20 bg-brand-50/30"
                      : "hover:border-gray-300"
                  }
                >
                  <CardContent className="pt-3 pb-3">
                    <div className="flex items-center justify-between gap-2">
                      <span className="truncate text-xs text-gray-500">{p.label}</span>
                      <span
                        className="h-2.5 w-2.5 shrink-0 rounded-full"
                        style={{ backgroundColor: p.color }}
                      />
                    </div>
                    <p className="mt-1 text-lg font-semibold tabular-nums text-gray-900">
                      {p.hits.toLocaleString()}
                    </p>
                  </CardContent>
                </Card>
              </button>
            )
          })}
        </div>
      )}

      <p className="flex items-start gap-1.5 text-xs text-gray-500">
        <Info className="mt-0.5 h-3.5 w-3.5 shrink-0" />
        {__('Detected from referrer, UTM, and Fetch-Metadata. Clicks from Google AI Overviews, AI Mode and Copilot in Bing usually arrive looking like ordinary Google or Bing search visits, so they are counted only when the link says where it came from; see Search Console for that traffic. Cached/CDN requests that never reach WordPress are not counted.', 'digispot-ai')}
      </p>

      {/* Detail table */}
      <Card>
        <CardContent className="p-0">
          {!loading && referrals.length === 0 ? (
            <EmptyState
              icon={<Sparkles className="h-8 w-8" />}
              title={__('No AI referrals yet', 'digispot-ai')}
              description={__('Visits from ChatGPT, Claude, Perplexity, Gemini, or Copilot appear here when users click citations in AI answers.', 'digispot-ai')}
              action={
                window.location.hostname === "localhost" ? (
                  <p className="max-w-sm text-xs text-gray-500">
                    {__('Local sites rarely receive live AI referrals — deploy publicly to capture real traffic.', 'digispot-ai')}
                  </p>
                ) : undefined
              }
            />
          ) : (
            <table className="w-full text-sm">
              <thead className="border-b border-gray-100 bg-gray-50/80 text-left text-xs text-gray-500">
                <tr>
                  <th className="px-4 py-2.5 font-medium">{__('Platform', 'digispot-ai')}</th>
                  <th className="px-4 py-2.5 font-medium">{__('Landing page', 'digispot-ai')}</th>
                  <th className="px-4 py-2.5 font-medium">{__('Query', 'digispot-ai')}</th>
                  <th className="px-4 py-2.5 font-medium">{__('Visits', 'digispot-ai')}</th>
                  <th className="px-4 py-2.5 font-medium">{__('Confidence', 'digispot-ai')}</th>
                  <th className="px-4 py-2.5 font-medium">{__('Last seen', 'digispot-ai')}</th>
                </tr>
              </thead>
              <tbody>
                {referrals.map((r) => (
                  <tr key={r.id} className="border-t border-gray-50 hover:bg-gray-50/60">
                    <td className="px-4 py-2.5">
                      <span className="inline-flex items-center gap-1.5 text-xs font-medium text-gray-900">
                        <span
                          className="h-2.5 w-2.5 rounded-full"
                          style={{ backgroundColor: colorOf(r.platform) }}
                        />
                        {r.platform_label}
                      </span>
                    </td>
                    <td className="max-w-[220px] truncate px-4 py-2.5 text-xs text-gray-600">
                      {r.landing_path}
                    </td>
                    <td className="max-w-[180px] truncate px-4 py-2.5 text-xs text-gray-500">
                      {r.search_query ? (
                        <span className="inline-flex items-center gap-1">
                          <Search className="h-3 w-3 text-gray-400" />
                          {r.search_query}
                        </span>
                      ) : (
                        <span className="text-gray-300">—</span>
                      )}
                    </td>
                    <td className="px-4 py-2.5 text-xs tabular-nums text-gray-900">{r.hits}</td>
                    <td className="px-4 py-2.5">
                      <Badge
                        className={
                          r.confidence >= 0.9
                            ? "bg-emerald-50 text-emerald-700 border-emerald-200"
                            : "bg-gray-100 text-gray-600"
                        }
                      >
                        {Math.round(r.confidence * 100)}%
                      </Badge>
                    </td>
                    <td className="px-4 py-2.5 text-2xs text-gray-400">{r.last_seen}</td>
                  </tr>
                ))}
                {loading && (
                  <tr>
                    <td colSpan={6} className="px-4 py-8 text-center text-xs text-gray-500">
                      {__('Loading referrals…', 'digispot-ai')}
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          )}
        </CardContent>
      </Card>

      {/* Per-platform trend */}
      {refTrendByPlatform.length > 0 && (
        <Card>
          <CardContent className="space-y-3 pt-4">
            <h3 className="text-sm font-semibold text-gray-900">{__('30-day trend by platform', 'digispot-ai')}</h3>
            {refTrendByPlatform.map((b) => (
              <div key={b.platform} className="flex items-center gap-3">
                <div className="flex w-28 items-center gap-1.5 truncate text-xs font-medium text-gray-800">
                  <span
                    className="h-2.5 w-2.5 shrink-0 rounded-full"
                    style={{ backgroundColor: colorOf(b.platform) }}
                  />
                  {platforms[b.platform]?.label || byPlatform.find((p) => p.platform === b.platform)?.label || b.platform}
                </div>
                <div className="flex h-8 flex-1 items-end gap-px">
                  {b.days.map((d) => (
                    <div
                      key={d.day}
                      title={sprintf(_x('%1$s: %2$s visits', '%1$s: day, %2$s: hits', 'digispot-ai'), d.day, d.hits)}
                      className="flex-1 rounded-sm"
                      style={{
                        height: `${Math.max(4, (d.hits / maxRefTrend) * 100)}%`,
                        backgroundColor: colorOf(b.platform),
                        opacity: 0.75,
                      }}
                    />
                  ))}
                </div>
                <div className="w-12 text-right text-xs tabular-nums text-gray-500">{b.total}</div>
              </div>
            ))}
          </CardContent>
        </Card>
      )}
    </div>
  )
}

/**
 * The documented crawler IP ranges + a lookup box. Explains *what* the verifier
 * checks against (every vendor list, bots covered, prefixes cached) and lets an
 * admin check any IP from a server log by hand.
 */
function IpRangesCard({ onLookup }: { onLookup: (ip: string) => void }) {
  const [open, setOpen] = useState(false)
  const [data, setData] = useState<IpRangesResponse | null>(null)
  const [ip, setIp] = useState('')

  useEffect(() => {
    if (open && !data) getIpRanges().then(setData).catch(() => setData(null))
  }, [open, data])

  const lookup = (ev: React.FormEvent) => {
    ev.preventDefault()
    if (ip.trim()) onLookup(ip.trim())
  }

  return (
    <Card>
      <CardContent className="py-3 space-y-3">
        <button type="button" className="flex w-full items-center justify-between text-left" onClick={() => setOpen(!open)}>
          <span className="flex items-center gap-2">
            <Globe className="w-4 h-4 text-gray-500" />
            <span>
              <span className="block text-sm font-medium">{__('Crawler IP ranges & IP lookup', 'digispot-ai')}</span>
              <span className="block text-xs text-gray-500">{__('The official IP lists each crawler is verified against, and a lookup for any IP in your server logs.', 'digispot-ai')}</span>
            </span>
          </span>
          <ChevronDown className={`w-4 h-4 text-gray-400 transition ${open ? 'rotate-180' : ''}`} />
        </button>

        {open && (
          <>
            <form onSubmit={lookup} className="flex gap-2">
              <input
                value={ip}
                onChange={(e) => setIp(e.target.value)}
                placeholder={__('IP address, e.g. 66.249.66.1', 'digispot-ai')}
                className="flex-1 rounded-md border border-gray-300 px-3 py-1.5 text-sm font-mono"
              />
              <Button type="submit" size="sm" disabled={!ip.trim()}>
                {__('Look up', 'digispot-ai')}
              </Button>
            </form>

            {data && (
              <div className="overflow-x-auto">
                <table className="w-full text-xs">
                  <thead className="text-left text-gray-500">
                    <tr>
                      <th className="py-1 pr-3 font-medium">{__('Operator', 'digispot-ai')}</th>
                      <th className="py-1 pr-3 font-medium">{__('List', 'digispot-ai')}</th>
                      <th className="py-1 pr-3 font-medium">{__('Verifies', 'digispot-ai')}</th>
                      <th className="py-1 pr-3 font-medium text-right">{__('Prefixes', 'digispot-ai')}</th>
                      <th className="py-1"></th>
                    </tr>
                  </thead>
                  <tbody>
                    {data.sources.map((s) => (
                      <tr key={s.id} className="border-t">
                        <td className="py-1 pr-3">{s.operator}</td>
                        <td className="py-1 pr-3">{s.label}</td>
                        <td className="py-1 pr-3 text-gray-500">{s.bots.join(', ') || '—'}</td>
                        <td className="py-1 pr-3 text-right tabular-nums">{s.prefixes || <span className="text-gray-400">{__('not fetched', 'digispot-ai')}</span>}</td>
                        <td className="py-1 whitespace-nowrap">
                          <a href={s.docs} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-0.5 text-brand-600 hover:underline">
                            {__('Docs', 'digispot-ai')} <ExternalLink className="w-3 h-3" />
                          </a>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
                <p className="mt-2 text-2xs text-gray-500">
                  {data.other_bots.filter((b) => b.method !== 'none').map((b) => b.method === 'asn' ? `${b.name}: ${asnLabel(b.asn ?? 0)}` : `${b.name}: ${__('reverse DNS', 'digispot-ai')}`).join(' · ')}
                  {data.fetched_at && ` — ${sprintf(_x('ranges refreshed %s', '%s: datetime', 'digispot-ai'), data.fetched_at)}`}
                </p>
                <p className="mt-1 text-2xs text-gray-400">
                  {__('Network owner data: Team Cymru IP-to-ASN (RDAP fallback). Unlisted crawlers are shown as claimed, not spoofed.', 'digispot-ai')}
                </p>
              </div>
            )}
          </>
        )}
      </CardContent>
    </Card>
  )
}
