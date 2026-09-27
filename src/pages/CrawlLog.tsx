"use client"

import React, { useEffect, useMemo, useState } from "react"
import { useSearchParams } from "react-router-dom"
import { Activity, ShieldCheck, ShieldAlert, Bot, RefreshCw, Trash2, Info, Sparkles, ArrowRight, Search, ListFilter, Clock, CornerUpRight, Check } from "lucide-react"
import { PageHeader } from "../components/ui/page-header"
import { Card, CardContent } from "../components/ui/card"
import { Button } from "../components/ui/button"
import { Badge } from "../components/ui/badge"
import { EmptyState } from "../components/ui/empty-state"
import { SearchInput } from "../components/ui/search-input"
import AppNotice from "../components/ui/app-notice"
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
  type CrawlHit,
  type CrawlStats,
  type TrendPoint,
  type Verification,
  type ReferralHit,
  type ReferralTrendPoint,
  type CrawlEvent,
  type CrawlBudgetSummary,
} from "../api/crawlLogAPI"
import { redirectsApi } from "../api/handleRedirects"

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

const verificationBadge = (v: Verification) => {
  switch (v) {
    case "verified_google":
    case "verified_bing":
    case "verified_dns":
      return <Badge className="bg-green-100 text-green-800">Verified</Badge>
    case "spoofed":
      return <Badge className="bg-red-100 text-red-800">Spoofed</Badge>
    case "pending":
      return <Badge className="bg-gray-100 text-gray-600">Verifying…</Badge>
    default:
      return <Badge className="bg-gray-100 text-gray-600">Claimed</Badge>
  }
}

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
  const [searchParams] = useSearchParams()
  const viewParam = searchParams.get("view")
  const resolvedInitial: "crawls" | "referrals" =
    viewParam === "referrals" || viewParam === "crawls" ? viewParam : initialMode
  const [stats, setStats] = useState<CrawlStats | null>(null)
  const [hits, setHits] = useState<CrawlHit[]>([])
  const [trends, setTrends] = useState<TrendPoint[]>([])
  const [referrals, setReferrals] = useState<ReferralHit[]>([])
  const [refTrends, setRefTrends] = useState<ReferralTrendPoint[]>([])
  const [loading, setLoading] = useState(true)
  const [filter, setFilter] = useState<string>("")
  const [platformFilter, setPlatformFilter] = useState<string>("")
  const [trustProxy, setTrustProxy] = useState(false)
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
  const [mode, setMode] = useState<"crawls" | "referrals">(resolvedInitial)

  const load = () => {
    setLoading(true)
    Promise.all([
      getCrawlStats(),
      getCrawlLog({ per_page: 100, verification: filter }),
      getCrawlTrends(30),
      getCrawlSettings(),
      getReferrals({ per_page: 100, platform: platformFilter }),
      getReferralTrends(30),
    ])
      .then(([s, list, t, set, refList, refT]) => {
        setStats(s)
        setHits(list.items)
        setTrends(t.series)
        setTrustProxy(set.trust_proxy)
        setReferrals(refList.items)
        setRefTrends(refT.series)
      })
      .catch(() => {
        /* admin-gated; leave empty on error */
      })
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
      })
      .catch(() => {
        /* admin-gated; leave empty on error */
      })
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
      setFixError(e instanceof Error ? e.message : "Could not create the redirect")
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
    await updateCrawlSettings({ trust_proxy: next })
  }

  // Aggregate the trend series into per-bot daily totals for a compact view.
  const trendByBot = useMemo(() => {
    const map = new Map<string, { day: string; hits: number }[]>()
    for (const p of trends) {
      const arr = map.get(p.bot_id) || []
      arr.push({ day: p.day, hits: p.hits })
      map.set(p.bot_id, arr)
    }
    return Array.from(map.entries()).map(([bot, days]) => ({
      bot,
      total: days.reduce((s, d) => s + d.hits, 0),
      days,
    })).sort((a, b) => b.total - a.total)
  }, [trends])

  const maxTrend = Math.max(1, ...trendByBot.flatMap((b) => b.days.map((d) => d.hits)))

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
      <PageHeader
        title={mode === "referrals" ? "AI Referrals" : "Crawl Log"}
        description={
          mode === "referrals"
            ? "Humans arriving from AI answer engines (ChatGPT, Claude, Perplexity, Gemini, Copilot) after crawlers index your pages."
            : "Which bots crawl your site, and which humans arrive from AI answer engines."
        }
        icon={mode === "referrals" ? <Sparkles size={16} /> : <Activity size={16} />}
        actions={
          mode === "referrals" ? (
            <Button variant="outline" size="sm" onClick={load} disabled={loading}>
              <RefreshCw className={`w-4 h-4 ${loading ? "animate-spin" : ""}`} />
              Refresh
            </Button>
          ) : undefined
        }
      />

      {/* Mode toggle: bot crawls vs AI referrals. Hidden when the surrounding
          nav already scopes the view (e.g. the AI SEO → AI Referrals tab). */}
      {!hideModeToggle && (
        <div className="flex w-fit gap-1 rounded-lg border border-gray-200 bg-gray-100 p-0.5">
          <button
            type="button"
            className={`inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-semibold transition-colors ${
              mode === "crawls" ? "bg-white text-gray-900 shadow-xs" : "text-gray-600 hover:text-gray-900"
            }`}
            onClick={() => setMode("crawls")}
          >
            <Bot className="w-3.5 h-3.5" /> Bot Crawls
          </button>
          <button
            type="button"
            className={`inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-semibold transition-colors ${
              mode === "referrals" ? "bg-white text-gray-900 shadow-xs" : "text-gray-600 hover:text-gray-900"
            }`}
            onClick={() => setMode("referrals")}
          >
            <Sparkles className="w-3.5 h-3.5" /> AI Referrals
          </button>
        </div>
      )}

      {mode === "referrals" ? (
        <ReferralsView
          stats={stats}
          referrals={referrals}
          refTrendByPlatform={refTrendByPlatform}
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
          title="Crawl logging is turned off"
          message="No crawler activity is being recorded. Enable the Crawl Log module in Settings → Modules to start capturing Googlebot, Bingbot, and AI crawler requests."
        />
      )}

      {/* Stat cards */}
      <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
        <StatCard label="Crawler hits (7d)" value={stats?.totals.hits ?? 0} icon={Bot} />
        <StatCard label="IP-verified" value={stats?.totals.verified ?? 0} icon={ShieldCheck} tone="green" />
        <StatCard label="Spoofed" value={stats?.totals.spoofed ?? 0} icon={ShieldAlert} tone="red" />
        <StatCard label="AI crawler hits" value={stats?.totals.ai_hits ?? 0} icon={Activity} tone="brand" />
      </div>

      {/* Spoofed callout */}
      {stats && stats.totals.spoofed > 0 && (
        <AppNotice
          variant="error"
          title={`${stats.totals.spoofed} spoofed request${stats.totals.spoofed === 1 ? "" : "s"}`}
          message="Requests claimed to be Googlebot/Bingbot but came from IPs outside the vendor's published ranges."
        />
      )}

      {/* Coverage caveat */}
      <p className="flex items-start gap-1.5 text-xs text-gray-500">
        <Info className="w-3.5 h-3.5 mt-0.5 shrink-0" />
        {stats?.note ||
          "Best-effort within PHP; requests served from a full-page cache or CDN may not reach WordPress and are not counted."}
      </p>

      {/* View toggle + actions */}
      <div className="flex items-center justify-between">
        <div className="flex gap-1 rounded-lg border border-gray-200 bg-gray-100 p-0.5">
          <button
            type="button"
            className={`rounded-md px-3 py-1.5 text-xs font-semibold transition-colors ${view === "live" ? "bg-white text-gray-900 shadow-xs" : "text-gray-600 hover:text-gray-900"}`}
            onClick={() => setView("live")}
          >
            Live requests
          </button>
          <button
            type="button"
            className={`rounded-md px-3 py-1.5 text-xs font-semibold transition-colors ${view === "detail" ? "bg-white text-gray-900 shadow-xs" : "text-gray-600 hover:text-gray-900"}`}
            onClick={() => setView("detail")}
          >
            Last 7 days — by URL
          </button>
          <button
            type="button"
            className={`rounded-md px-3 py-1.5 text-xs font-semibold transition-colors ${view === "trend" ? "bg-white text-gray-900 shadow-xs" : "text-gray-600 hover:text-gray-900"}`}
            onClick={() => setView("trend")}
          >
            90-day trend
          </button>
        </div>
        <Button
          variant="outline"
          size="sm"
          onClick={() => { load(); loadEvents() }}
          disabled={loading || eventsLoading}
        >
          <RefreshCw className={`w-4 h-4 mr-1 ${loading || eventsLoading ? "animate-spin" : ""}`} />
          Refresh
        </Button>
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
                    <span className="text-gray-500"> crawler requests</span>
                  </div>
                  <div>
                    <span className="font-semibold text-gray-900">{budget.unique_paths.toLocaleString()}</span>
                    <span className="text-gray-500"> unique URLs</span>
                  </div>
                  <div>
                    <span className={`font-semibold ${budget.error_rate >= 10 ? "text-red-600" : "text-gray-900"}`}>
                      {budget.error_rate}%
                    </span>
                    <span className="text-gray-500"> of crawl budget hit errors</span>
                  </div>
                  {budget.redirects > 0 && (
                    <div>
                      <span className="font-semibold text-gray-900">{budget.redirects.toLocaleString()}</span>
                      <span className="text-gray-500"> redirects</span>
                    </div>
                  )}
                </div>
                {budget.wasted_budget.length > 0 && (
                  <div className="mt-2 flex flex-wrap items-center gap-1.5 text-xs">
                    <span className="text-gray-500">Wasting the most crawl budget:</span>
                    {budget.wasted_budget.slice(0, 3).map((w) => (
                      <button
                        key={`${w.path}-${w.status_code}`}
                        className="rounded bg-amber-100 px-1.5 py-0.5 font-mono text-amber-900 hover:bg-amber-200"
                        onClick={() => { setSearchInput(w.path); setEventsPage(1) }}
                        title={`${w.hits} requests returned ${w.status_code} — click to filter`}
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
                placeholder="Search URL or user agent…"
                className="rounded border-gray-200 py-1"
                clearable={false}
                aria-label="Search crawl events"
              />

              <select
                value={hoursFilter}
                onChange={(e) => { setHoursFilter(Number(e.target.value)); setEventsPage(1) }}
                className="rounded border border-gray-200 py-1 px-1.5 text-xs text-gray-700 focus:border-brand-400 focus:outline-none"
                aria-label="Time range"
              >
                <option value={0}>Last {windowHours}h (all)</option>
                <option value={1}>Last hour</option>
                <option value={6}>Last 6 hours</option>
                <option value={24}>Last 24 hours</option>
              </select>

              <select
                value={botFilter}
                onChange={(e) => { setBotFilter(e.target.value); setEventsPage(1) }}
                className="rounded border border-gray-200 py-1 px-1.5 text-xs text-gray-700 focus:border-brand-400 focus:outline-none"
                aria-label="Filter by bot"
              >
                <option value="">All bots</option>
                {botFacets.map((b) => (
                  <option key={b.bot_id} value={b.bot_id}>
                    {b.bot_id} ({b.hits})
                  </option>
                ))}
              </select>

              <ListFilter className="w-3.5 h-3.5 text-gray-400 ml-1" />
              {[
                { v: 0, label: "All" },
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
                {eventsTotal.toLocaleString()} request{eventsTotal === 1 ? "" : "s"}
              </span>
            </div>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="bg-gray-50 text-left text-gray-500">
                  <tr>
                    <th className="px-4 py-2 font-medium whitespace-nowrap">Time</th>
                    <th className="px-4 py-2 font-medium">Bot</th>
                    <th className="px-4 py-2 font-medium">URL path</th>
                    <th className="px-4 py-2 font-medium">Status</th>
                    <th className="px-4 py-2 font-medium">IP</th>
                    <th className="px-4 py-2 font-medium">User agent</th>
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
                          title={`Filter to ${e.bot_id}`}
                        >
                          {e.bot_id}
                        </button>
                      </td>
                      <td className="px-4 py-2 text-gray-600 max-w-[260px] truncate" title={e.path}>{e.path}</td>
                      <td className="px-4 py-2">{statusBadge(e.status_code)}</td>
                      <td className="px-4 py-2 text-gray-500 font-mono text-xs">{e.ip}</td>
                      <td className="px-4 py-2 text-gray-400 text-xs max-w-[240px] truncate" title={e.user_agent || ""}>
                        {e.user_agent}
                      </td>
                      <td className="px-4 py-2 text-right whitespace-nowrap">
                        {e.status_code >= 400 && e.status_code < 500 && stats?.redirects_enabled !== false && (
                          fixed[e.path] ? (
                            <span className="inline-flex items-center gap-1 text-xs text-green-700">
                              <Check className="w-3.5 h-3.5" /> Redirected
                            </span>
                          ) : (
                            <button
                              className="inline-flex items-center gap-1 rounded border px-1.5 py-0.5 text-xs text-gray-600 hover:bg-gray-100"
                              onClick={() => {
                                setFixPath(fixPath === e.path ? null : e.path)
                                setFixTarget("")
                                setFixError(null)
                              }}
                              title="Create a 301 redirect for this URL"
                            >
                              <CornerUpRight className="w-3.5 h-3.5" /> Redirect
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
                              301 redirect <code className="font-mono text-gray-900">{e.path}</code> →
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
                              {fixBusy ? "Creating…" : "Create redirect"}
                            </Button>
                            <button className="text-gray-500 hover:underline" onClick={() => setFixPath(null)}>
                              Cancel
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
                              <h4 className="text-sm font-bold text-gray-900">No requests match these filters</h4>
                              <p className="text-xs text-gray-500 leading-relaxed">
                                Try widening the time range or clearing the search.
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
                                Clear filters
                              </button>
                            </>
                          ) : (
                            <>
                              <h4 className="text-sm font-bold text-gray-900">No crawler requests in the last {windowHours} hours</h4>
                              <p className="text-xs text-gray-500 leading-relaxed">
                                Every search-engine and AI crawler request is recorded here as it happens — with the exact
                                time, URL, response code, IP and user agent. Detail is kept for {windowHours} hours; the
                                7-day and 90-day views above summarise the longer picture.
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
                  Page {eventsPage} of {Math.ceil(eventsTotal / 50)}
                </span>
                <div className="flex gap-1">
                  <button
                    className="rounded border px-2 py-1 disabled:opacity-40"
                    disabled={eventsPage <= 1}
                    onClick={() => setEventsPage((p) => Math.max(1, p - 1))}
                  >
                    Previous
                  </button>
                  <button
                    className="rounded border px-2 py-1 disabled:opacity-40"
                    disabled={eventsPage >= Math.ceil(eventsTotal / 50)}
                    onClick={() => setEventsPage((p) => p + 1)}
                  >
                    Next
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
              <span className="text-gray-500">Filter:</span>
              {["", "verified_google", "spoofed", "claimed"].map((f) => (
                <button
                  key={f || "all"}
                  className={`px-2 py-0.5 rounded text-xs ${filter === f ? "bg-brand-500 text-white" : "bg-gray-100"}`}
                  onClick={() => setFilter(f)}
                >
                  {f === "" ? "All" : f === "verified_google" ? "Verified" : f === "spoofed" ? "Spoofed" : "Claimed"}
                </button>
              ))}
            </div>
            <table className="w-full text-sm">
              <thead className="bg-gray-50 text-left text-gray-500">
                <tr>
                  <th className="px-4 py-2 font-medium">Bot</th>
                  <th className="px-4 py-2 font-medium">URL</th>
                  <th className="px-4 py-2 font-medium">IP</th>
                  <th className="px-4 py-2 font-medium">Hits</th>
                  <th className="px-4 py-2 font-medium">Status</th>
                  <th className="px-4 py-2 font-medium">Last seen</th>
                  <th className="px-4 py-2"></th>
                </tr>
              </thead>
              <tbody>
                {hits.map((h) => (
                  <tr key={h.id} className="border-t hover:bg-gray-50">
                    <td className="px-4 py-2 font-medium">{h.bot_id}</td>
                    <td className="px-4 py-2 text-gray-600 max-w-[220px] truncate">{h.path}</td>
                    <td className="px-4 py-2 text-gray-500 font-mono text-xs">{h.ip}</td>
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
                        <h4 className="text-sm font-bold text-gray-900">Waiting for Search Engine & AI Crawlers</h4>
                        <p className="text-xs text-gray-500 leading-relaxed">
                          Incoming crawler visits (Googlebot, Bingbot, GPTBot, ClaudeBot) are logged automatically as they request your site.
                        </p>
                        {window.location.hostname === 'localhost' && (
                          <div className="mt-2 rounded-lg bg-brand-50/70 border border-brand-200 p-2.5 text-xs text-brand-800 text-left">
                            <span className="font-semibold">💡 Local Development Note:</span> External internet search bots cannot reach <code className="font-mono text-2xs bg-brand-100 px-1 py-0.5 rounded">localhost</code> from the public web. Crawlers will be logged automatically when deployed to a live domain or when visited by crawler user-agents.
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
          <CardContent className="space-y-3 py-4">
            {trendByBot.length === 0 && (
              <p className="text-center text-gray-400 py-6">No trend data yet.</p>
            )}
            {trendByBot.map((b) => (
              <div key={b.bot} className="flex items-center gap-3">
                <div className="w-28 text-sm font-medium truncate">{b.bot}</div>
                <div className="flex-1 flex items-end gap-px h-8">
                  {b.days.map((d) => (
                    <div
                      key={d.day}
                      title={`${d.day}: ${d.hits} hits`}
                      className="flex-1 bg-brand-500/70 rounded-sm"
                      style={{ height: `${Math.max(4, (d.hits / maxTrend) * 100)}%` }}
                    />
                  ))}
                </div>
                <div className="w-16 text-right text-sm text-gray-500">{b.total}</div>
              </div>
            ))}
          </CardContent>
        </Card>
      )}

      {/* Proxy setting */}
      <Card>
        <CardContent className="flex items-center justify-between py-3">
          <div>
            <div className="text-sm font-medium">Trust proxy headers for client IP</div>
            <div className="text-xs text-gray-500">
              Enable only behind a trusted reverse proxy/CDN (Cloudflare). Reads X-Forwarded-For /
              CF-Connecting-IP. Off by default — these headers are spoofable if trusted blindly.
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
}: {
  stats: CrawlStats | null
  referrals: ReferralHit[]
  refTrendByPlatform: { platform: string; total: number; days: { day: string; hits: number }[] }[]
  maxRefTrend: number
  loading: boolean
  platformFilter: string
  setPlatformFilter: (p: string) => void
}) {
  const funnel = stats?.funnel
  const byPlatform = funnel?.by_platform ?? []
  // Prefer the color carried on the referral row itself; fall back to the funnel
  // breakdown, then gray. Robust even if the /stats fetch (funnel) is missing.
  const colorOf = (platform: string) =>
    referrals.find((r) => r.platform === platform)?.platform_color ||
    byPlatform.find((p) => p.platform === platform)?.color ||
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
                <p className="mt-0.5 text-xs text-gray-500">AI crawler hits (7d)</p>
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
                <p className="mt-0.5 text-xs text-gray-500">Human visits from AI answers (7d)</p>
              </div>
            </div>
            {funnel?.ratio != null && (
              <span className="ml-auto inline-flex items-center rounded-md border border-brand-200 bg-brand-50 px-2 py-0.5 text-2xs font-semibold text-brand-700">
                {funnel.ratio} visits per 100 AI crawls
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
        Detected from referrer, UTM, and Fetch-Metadata. Cached/CDN requests that never reach WordPress are not counted.
      </p>

      {/* Detail table */}
      <Card>
        <CardContent className="p-0">
          {!loading && referrals.length === 0 ? (
            <EmptyState
              icon={<Sparkles className="h-8 w-8" />}
              title="No AI referrals yet"
              description="Visits from ChatGPT, Claude, Perplexity, Gemini, or Copilot appear here when users click citations in AI answers."
              action={
                window.location.hostname === "localhost" ? (
                  <p className="max-w-sm text-xs text-gray-500">
                    Local sites rarely receive live AI referrals — deploy publicly to capture real traffic.
                  </p>
                ) : undefined
              }
            />
          ) : (
            <table className="w-full text-sm">
              <thead className="border-b border-gray-100 bg-gray-50/80 text-left text-xs text-gray-500">
                <tr>
                  <th className="px-4 py-2.5 font-medium">Platform</th>
                  <th className="px-4 py-2.5 font-medium">Landing page</th>
                  <th className="px-4 py-2.5 font-medium">Query</th>
                  <th className="px-4 py-2.5 font-medium">Visits</th>
                  <th className="px-4 py-2.5 font-medium">Confidence</th>
                  <th className="px-4 py-2.5 font-medium">Last seen</th>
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
                      Loading referrals…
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
            <h3 className="text-sm font-semibold text-gray-900">30-day trend by platform</h3>
            {refTrendByPlatform.map((b) => (
              <div key={b.platform} className="flex items-center gap-3">
                <div className="flex w-28 items-center gap-1.5 truncate text-xs font-medium text-gray-800">
                  <span
                    className="h-2.5 w-2.5 shrink-0 rounded-full"
                    style={{ backgroundColor: colorOf(b.platform) }}
                  />
                  {byPlatform.find((p) => p.platform === b.platform)?.label || b.platform}
                </div>
                <div className="flex h-8 flex-1 items-end gap-px">
                  {b.days.map((d) => (
                    <div
                      key={d.day}
                      title={`${d.day}: ${d.hits} visits`}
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
