"use client"

import { useEffect, useState } from "react"
import { Link } from "react-router-dom"
import { Cloud, CloudOff, TrendingUp, TrendingDown, Minus, ArrowUpRight, RefreshCw, Link2, Unlink, KeyRound, Activity, CalendarClock, Gauge, ArrowRight } from "lucide-react"
import { PageHeader } from "../components/ui/page-header"
import { Card, CardContent } from "../components/ui/card"
import { Button } from "../components/ui/button"
import { Input } from "../components/ui/input"
import { Badge } from "../components/ui/badge"
import AppNotice from "../components/ui/app-notice"
import { EmptyState } from "../components/ui/empty-state"
import {
  getCloudStatus,
  connectCloud,
  disconnectCloud,
  getRanks,
  type CloudStatus,
  type RanksResponse,
} from "../api/cloudAPI"
import { __, _x, sprintf } from '@wordpress/i18n';
import { interpolate } from '../lib/i18n';
import { digispotAppUrl } from '../lib/digispotAppUrl';
import { CrownIcon } from '../components/ui/premium-mark';

/**
 * Digispot AI — Phase 1: connect the WordPress site to the digispot-server
 * platform and surface keyword rank tracking.
 */
export default function DigispotCloud() {
  const [status, setStatus] = useState<CloudStatus | null>(null)
  const [loading, setLoading] = useState(true)
  const [token, setToken] = useState("")
  const [connecting, setConnecting] = useState(false)
  const [error, setError] = useState("")
  const [ranks, setRanks] = useState<RanksResponse | null>(null)
  const [ranksLoading, setRanksLoading] = useState(false)

  useEffect(() => {
    getCloudStatus()
      .then((s) => {
        setStatus(s)
        if (s.connected) loadRanks()
      })
      .catch(() => setError(__('Could not load Digispot AI status.', 'digispot-ai')))
      .finally(() => setLoading(false))
  }, [])

  const loadRanks = () => {
    setRanksLoading(true)
    getRanks()
      .then(setRanks)
      .catch(() => setRanks(null))
      .finally(() => setRanksLoading(false))
  }

  const handleConnect = async () => {
    setError("")
    setConnecting(true)
    try {
      const s = await connectCloud(token.trim())
      setStatus(s)
      setToken("")
      if (s.connected) loadRanks()
    } catch (e: unknown) {
      setError(e instanceof Error ? e.message : __('Failed to connect.', 'digispot-ai'))
    } finally {
      setConnecting(false)
    }
  }

  const handleDisconnect = async () => {
    setConnecting(true)
    try {
      const s = await disconnectCloud()
      setStatus(s)
      setRanks(null)
    } finally {
      setConnecting(false)
    }
  }

  if (loading) {
    return (
      <div className="space-y-4">
        <PageHeader title={__('Digispot AI', 'digispot-ai')} description={__('Rank tracking, backlinks and AI content from the Digispot platform', 'digispot-ai')} icon={<Cloud className="w-5 h-5" />} />
        <div className="text-xs text-gray-500">{__('Loading…', 'digispot-ai')}</div>
      </div>
    )
  }

  const connected = !!status?.connected
  // The managed-AI key (Settings → AI Provider) is standing in: nothing to disconnect here,
  // but a different account can still be connected by pasting its own token below.
  const viaAiKey = connected && status?.token_source === "ai"

  return (
    <div className="space-y-4">
      <PageHeader
        title={__('Digispot AI', 'digispot-ai')}
        description={__('Free keyword demand, Core Web Vitals, domain age and PageSpeed — plus rank tracking, backlinks and AI content from the Digispot platform', 'digispot-ai')}
        icon={connected ? <Cloud className="w-5 h-5" /> : <CloudOff className="w-5 h-5" />}
        actions={
          connected ? (
            <div className="flex items-center gap-2">
              <Badge variant="success">{viaAiKey ? __('Connected via AI key', 'digispot-ai') : __('Connected', 'digispot-ai')}</Badge>
              {viaAiKey ? (
                <Link to="/settings/ai-provider">
                  <Button variant="outline" size="sm">{__('Manage key', 'digispot-ai')}</Button>
                </Link>
              ) : (
                <Button variant="outline" size="sm" onClick={handleDisconnect} disabled={connecting}>
                  <Unlink className="w-4 h-4 mr-1" /> {__('Disconnect', 'digispot-ai')}
                </Button>
              )}
            </div>
          ) : (
            <Badge variant="warning">{__('Not connected', 'digispot-ai')}</Badge>
          )
        }
      />

      {!connected ? (
        <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
          <ConnectPanel
            domain={status?.domain || ""}
            token={token}
            setToken={setToken}
            onConnect={handleConnect}
            connecting={connecting}
            error={error}
          />
          <WhatYouGet />
        </div>
      ) : (
        <>
          {viaAiKey && (
            <AppNotice
              variant="info"
              title={__('Using your Digispot AI key', 'digispot-ai')}
              message={__('The account key saved under Settings → AI Provider also powers these features. To use a different Digispot account for cloud data, paste its extension token in the form at the bottom of this page.', 'digispot-ai')}
            />
          )}
          <FreeLookups cache={status?.lookup_cache ?? {}} />
          <RankTracker
            status={status!}
            ranks={ranks}
            loading={ranksLoading}
            onRefresh={loadRanks}
          />
          {viaAiKey && (
            <div className="max-w-xl">
            <ConnectPanel
              domain={status?.domain || ""}
              token={token}
              setToken={setToken}
              onConnect={handleConnect}
              connecting={connecting}
              error={error}
              heading={__('Use a different Digispot account', 'digispot-ai')}
            />
            </div>
          )}
        </>
      )}
    </div>
  )
}

function ConnectPanel({
  domain,
  token,
  setToken,
  onConnect,
  connecting,
  error,
  heading = __('Connect this site to Digispot AI', 'digispot-ai'),
}: {
  domain: string
  token: string
  setToken: (v: string) => void
  onConnect: () => void
  connecting: boolean
  error: string
  heading?: string
}) {
  const site = domain || __('this site', 'digispot-ai')
  return (
    <Card>
      <CardContent className="p-5 space-y-4">
        <div className="flex items-start gap-3">
          <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-brand-50 text-brand-600">
            <Link2 className="h-4 w-4" />
          </div>
          <div>
            <h3 className="text-base font-semibold text-gray-900">{heading}</h3>
            <p className="mt-0.5 text-sm text-gray-600">
              {interpolate(sprintf(_x('A free Digispot account is enough. Two steps, about a minute, for <span>%s</span>.', '%s: domain', 'digispot-ai'), site), { span: (c) => <span className="font-medium text-gray-800">{c}</span> })}
            </p>
          </div>
        </div>

        <ol className="space-y-4">
          <li className="flex gap-3">
            <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-50 text-xs font-semibold text-brand-700">1</span>
            <div className="min-w-0 flex-1 space-y-2">
              <p className="text-sm font-medium text-gray-900">{__('Copy your extension token from Digispot AI', 'digispot-ai')}</p>
              <a
                href={digispotAppUrl("/settings/chrome-extension", "cloud_page", "connect_key")}
                target="_blank"
                rel="noopener noreferrer"
                className="inline-flex items-center gap-1.5 rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-800 hover:border-brand-300 hover:text-brand-700"
              >
                {__('Open Digispot AI', 'digispot-ai')} <ArrowUpRight className="h-3.5 w-3.5" />
              </a>
              <p className="text-2xs text-gray-500">{__('No account yet? You can sign up free there.', 'digispot-ai')}</p>
            </div>
          </li>
          <li className="flex gap-3">
            <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-50 text-xs font-semibold text-brand-700">2</span>
            <form
              className="min-w-0 flex-1 space-y-2"
              onSubmit={(e) => {
                e.preventDefault()
                if (!connecting && token.trim()) onConnect()
              }}
            >
              <label htmlFor="digispot-token" className="block text-sm font-medium text-gray-900">{__('Paste it here and connect', 'digispot-ai')}</label>
              <div className="flex flex-col gap-2 sm:flex-row">
                <Input
                  id="digispot-token"
                  type="password"
                  placeholder={__('ext_…', 'digispot-ai')}
                  value={token}
                  onChange={(e) => setToken(e.target.value)}
                  autoComplete="off"
                  className="sm:flex-1"
                />
                <Button type="submit" disabled={connecting || !token.trim()}>
                  {connecting ? __('Connecting…', 'digispot-ai') : __('Connect', 'digispot-ai')}
                </Button>
              </div>
            </form>
          </li>
        </ol>

        {error && (
          <AppNotice variant="error" title={__('Connection failed', 'digispot-ai')} message={error} />
        )}
      </CardContent>
    </Card>
  )
}

/** Signed-out: what a connection adds, free first, then what paid plans add. */
function WhatYouGet() {
  const free = [
    { icon: <KeyRound className="h-4 w-4" />, title: __('Keyword demand', 'digispot-ai'), body: __('Monthly searches and CPC for every page and any keyword', 'digispot-ai') },
    { icon: <Activity className="h-4 w-4" />, title: __('Core Web Vitals', 'digispot-ai'), body: __('Real-user speed data from Chrome users (CrUX)', 'digispot-ai') },
    { icon: <Gauge className="h-4 w-4" />, title: __('PageSpeed', 'digispot-ai'), body: __('Lab tests without your own Google key', 'digispot-ai') },
    { icon: <CalendarClock className="h-4 w-4" />, title: __('Domain age', 'digispot-ai'), body: __('Registration date on the dashboard', 'digispot-ai') },
  ]
  return (
    <Card>
      <CardContent className="p-5 space-y-4">
        <div>
          <div className="flex items-center justify-between gap-2">
            <h3 className="text-sm font-semibold text-gray-900">{__('Free with any account', 'digispot-ai')}</h3>
            <span className="text-2xs text-gray-500">{__('No credits used', 'digispot-ai')}</span>
          </div>
          <ul className="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
            {free.map((it) => (
              <li key={it.title} className="flex gap-2.5 rounded-lg border border-gray-200 px-3 py-2.5">
                <span className="mt-0.5 text-brand-600">{it.icon}</span>
                <span className="min-w-0">
                  <span className="block text-xs font-semibold text-gray-900">{it.title}</span>
                  <span className="block text-2xs text-gray-600">{it.body}</span>
                </span>
              </li>
            ))}
          </ul>
        </div>
        <div className="border-t border-gray-100 pt-3">
          <h3 className="flex items-center gap-1.5 text-sm font-semibold text-gray-900"><CrownIcon size={13} /> {__('On paid plans', 'digispot-ai')}</h3>
          <p className="mt-1 text-xs text-gray-600">{__('Keyword research with exact data and difficulty, rank tracking, backlinks and AI content.', 'digispot-ai')}</p>
        </div>
      </CardContent>
    </Card>
  )
}

/** The no-credit lookups every connected site gets, with what is cached locally. */
function FreeLookups({ cache }: { cache: Record<string, number> }) {
  const keywordRows = (cache.keyword_pulse ?? 0) + (cache.keyword_pulse_metric ?? 0)
  const items = [
    { icon: <KeyRound className="w-4 h-4" />, title: __('Keyword demand', 'digispot-ai'), body: __('Searches, CPC, competition, intent', 'digispot-ai'), to: "/search-ai/keywords?tab=check", cached: keywordRows },
    { icon: <Activity className="w-4 h-4" />, title: __('Core Web Vitals', 'digispot-ai'), body: __('Real-user field data (CrUX)', 'digispot-ai'), to: "/performance/web-vitals", cached: cache.crux ?? 0 },
    { icon: <Gauge className="w-4 h-4" />, title: __('PageSpeed', 'digispot-ai'), body: __('Lab runs without your own key', 'digispot-ai'), to: "/performance", cached: cache.pagespeed ?? 0 },
    { icon: <CalendarClock className="w-4 h-4" />, title: __('Domain age', 'digispot-ai'), body: __('Registration date on the dashboard', 'digispot-ai'), to: "/", cached: cache.site_age ?? 0 },
  ]
  return (
    <Card>
      <CardContent className="p-4">
        <div className="flex items-center justify-between mb-3">
          <h3 className="text-sm font-semibold text-gray-900">{__('Free with your account', 'digispot-ai')}</h3>
          <span className="text-2xs text-gray-500">{__('No credits · answers cached on this site', 'digispot-ai')}</span>
        </div>
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2.5">
          {items.map((it) => (
            <Link
              key={it.title}
              to={it.to}
              className="group rounded-xl border border-gray-200 bg-white px-3.5 py-3 hover:border-brand-300 hover:shadow-sm transition-all"
            >
              <div className="flex items-center gap-2 text-brand-600">
                {it.icon}
                <span className="text-xs font-semibold text-gray-900 group-hover:text-brand-700">{it.title}</span>
                <ArrowRight className="w-3 h-3 ml-auto text-gray-300 group-hover:text-brand-500" />
              </div>
              <p className="text-2xs text-gray-500 mt-1">{it.body}</p>
              <p className="text-3xs text-gray-400 mt-1.5 tabular-nums">{it.cached > 0 ? sprintf(_x('%s cached locally', '%s: cached', 'digispot-ai'), it.cached) : __('Nothing cached yet', 'digispot-ai')}</p>
            </Link>
          ))}
        </div>
      </CardContent>
    </Card>
  )
}

function StatCard({ label, value }: { label: string; value: string | number }) {
  return (
    <Card>
      <CardContent className="p-4">
        <div className="text-xs font-medium text-gray-500">{label}</div>
        <div className="text-2xl font-semibold text-gray-900 mt-1">{value}</div>
      </CardContent>
    </Card>
  )
}

function ChangeCell({ change }: { change: number | null }) {
  if (change === null || change === 0) {
    return (
      <span className="inline-flex items-center text-gray-400 text-xs">
        <Minus className="w-3.5 h-3.5" />
      </span>
    )
  }
  // A negative "change" in position is an improvement (moved up the SERP).
  const improved = change < 0
  const Icon = improved ? TrendingUp : TrendingDown
  return (
    <span className={`inline-flex items-center gap-0.5 text-xs font-medium ${improved ? "text-green-600" : "text-red-600"}`}>
      <Icon className="w-3.5 h-3.5" /> {Math.abs(change)}
    </span>
  )
}

function RankTracker({
  status,
  ranks,
  loading,
  onRefresh,
}: {
  status: CloudStatus
  ranks: RanksResponse | null
  loading: boolean
  onRefresh: () => void
}) {
  const summary = ranks?.summary
  const keywords = ranks?.keywords ?? []
  const noProject = ranks?.code === 'no_project'
  const serverError = noProject ? undefined : ranks?.error
  const localSite = /^(localhost|127\.0\.0\.1)$|\.(test|local|localhost)$/.test(status.domain || '')
  const projectsUrl = digispotAppUrl('/settings/projects-integrations/projects', 'cloud_page', 'rank_tracker_project')
  const trackerUrl = digispotAppUrl('/serp/rank-tracker', 'cloud_page', 'rank_tracker_keywords')

  return (
    <div className="mt-0 space-y-4">
      <div className="flex items-center justify-between">
        <div className="text-sm text-gray-500">
          {interpolate(sprintf(_x('Tracking <span>%s</span>', '%s: domain', 'digispot-ai'), status.domain), { span: (c) => <span className="font-medium text-gray-700">{c}</span> })}
          {status.plan && <Badge variant="outline" className="ml-2">{status.plan}</Badge>}
        </div>
        <Button variant="outline" size="sm" onClick={onRefresh} disabled={loading}>
          <RefreshCw className={`w-4 h-4 mr-1 ${loading ? "animate-spin" : ""}`} /> {__('Refresh', 'digispot-ai')}
        </Button>
      </div>

      <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
        <StatCard label={__('Tracked keywords', 'digispot-ai')} value={summary?.tracked ?? 0} />
        <StatCard label={__('Top 3', 'digispot-ai')} value={summary?.top3 ?? 0} />
        <StatCard label={__('Top 10', 'digispot-ai')} value={summary?.top10 ?? 0} />
        <StatCard label={__('Avg. position', 'digispot-ai')} value={summary?.avg_position ?? "—"} />
      </div>

      <p className="text-xs text-gray-500">
        {interpolate(
          sprintf(
            _x('Rankings come from your Digispot AI project for <span>%s</span>. The project’s website address must be this site’s domain (www and https don’t matter; a subdomain counts as a different site). Keywords you track in that project appear here.', '%s: domain', 'digispot-ai'),
            status.domain
          ),
          { span: (c) => <span className="font-medium text-gray-700">{c}</span> }
        )}
      </p>

      {noProject && (
        <div className="space-y-2">
        <AppNotice
          variant="info"
          title={sprintf(_x('Add %s as a project in Digispot AI', '%s: domain', 'digispot-ai'), status.domain)}
          message={
            localSite
              ? __('This is a local site, so it can’t match a project. Rankings work on your live site once its domain is a project in your Digispot account.', 'digispot-ai')
              : sprintf(
                  _x('Your connection works, but no project in your Digispot account has the website address %s. Create the project, track keywords in Rank tracker, then click Refresh.', '%s: domain', 'digispot-ai'),
                  status.domain
                )
          }
        />
        <div className="flex flex-wrap gap-2">
          <Button variant="outline" size="sm" asChild>
            <a href={projectsUrl} target="_blank" rel="noopener noreferrer">
              {__('Add a project', 'digispot-ai')} <ArrowUpRight className="w-3.5 h-3.5" />
            </a>
          </Button>
          <Button variant="outline" size="sm" asChild>
            <a href={trackerUrl} target="_blank" rel="noopener noreferrer">
              {__('Open Rank tracker', 'digispot-ai')} <ArrowUpRight className="w-3.5 h-3.5" />
            </a>
          </Button>
        </div>
        </div>
      )}

      {serverError && (
        <AppNotice
          variant="warning"
          title={__('Could not load ranks', 'digispot-ai')}
          message={String(serverError)}
        />
      )}

      <Card>
        <CardContent className="p-0">
          {loading ? (
            <div className="p-6 text-sm text-gray-500">{__('Loading rankings…', 'digispot-ai')}</div>
          ) : keywords.length === 0 ? (
            <EmptyState
              icon={<TrendingUp className="w-8 h-8" />}
              title={__('No tracked keywords yet', 'digispot-ai')}
              description={
                noProject
                  ? sprintf(_x('Rankings appear here once %s is a project in Digispot AI with tracked keywords.', '%s: domain', 'digispot-ai'), status.domain)
                  : sprintf(_x('Your Digispot AI project for %s has no tracked keywords yet. Track keywords in Rank tracker, then click Refresh.', '%s: domain', 'digispot-ai'), status.domain)
              }
              action={
                noProject ? undefined : (
                  <Button variant="outline" size="sm" asChild>
                    <a href={trackerUrl} target="_blank" rel="noopener noreferrer">
                      {__('Open Rank tracker', 'digispot-ai')} <ArrowUpRight className="w-3.5 h-3.5" />
                    </a>
                  </Button>
                )
              }
            />
          ) : (
            <table className="w-full text-sm">
              <thead>
                <tr className="text-left text-xs text-gray-500 border-b border-gray-100">
                  <th className="px-4 py-2.5 font-medium">{__('Keyword', 'digispot-ai')}</th>
                  <th className="px-4 py-2.5 font-medium">{__('Position', 'digispot-ai')}</th>
                  <th className="px-4 py-2.5 font-medium">{__('Change', 'digispot-ai')}</th>
                  <th className="px-4 py-2.5 font-medium">{__('Volume', 'digispot-ai')}</th>
                  <th className="px-4 py-2.5 font-medium">{__('Ranking URL', 'digispot-ai')}</th>
                </tr>
              </thead>
              <tbody>
                {keywords.map((k, i) => (
                  <tr key={`${k.keyword}-${i}`} className="border-b border-gray-50 hover:bg-gray-50/60">
                    <td className="px-4 py-2.5 font-medium text-gray-800">{k.keyword}</td>
                    <td className="px-4 py-2.5">
                      {k.position === null ? (
                        <span className="text-gray-400">—</span>
                      ) : (
                        <Badge variant={k.position <= 3 ? "success" : k.position <= 10 ? "default" : "outline"}>
                          #{k.position}
                        </Badge>
                      )}
                    </td>
                    <td className="px-4 py-2.5"><ChangeCell change={k.change} /></td>
                    <td className="px-4 py-2.5 text-gray-600">{k.volume ?? "—"}</td>
                    <td className="px-4 py-2.5 text-gray-500 truncate max-w-[260px]">
                      {k.url ? (
                        <a href={k.url} target="_blank" rel="noopener noreferrer" className="text-brand-600 hover:underline">
                          {k.url.replace(/^https?:\/\//, "")}
                        </a>
                      ) : "—"}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </CardContent>
      </Card>
    </div>
  )
}
