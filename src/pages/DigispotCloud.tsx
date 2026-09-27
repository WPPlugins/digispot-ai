"use client"

import { useEffect, useState } from "react"
import { Cloud, CloudOff, TrendingUp, TrendingDown, Minus, ArrowUpRight, RefreshCw, Link2, Unlink } from "lucide-react"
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

/**
 * Digispot Cloud — Phase 1: connect the WordPress site to the digispot-server
 * platform and surface keyword rank tracking (the gap Rank Math charges Pro for).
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
      .catch(() => setError("Could not load Digispot Cloud status."))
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
      setError(e instanceof Error ? e.message : "Failed to connect.")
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
        <PageHeader title="Digispot Cloud" description="Rank tracking, backlinks and AI content from the Digispot platform" icon={<Cloud className="w-5 h-5" />} />
        <div className="text-xs text-gray-500">Loading…</div>
      </div>
    )
  }

  const connected = !!status?.connected

  return (
    <div className="space-y-4">
      <PageHeader
        title="Digispot Cloud"
        description="Rank tracking, backlinks and AI content — powered by the Digispot platform"
        icon={connected ? <Cloud className="w-5 h-5" /> : <CloudOff className="w-5 h-5" />}
        actions={
          connected ? (
            <div className="flex items-center gap-2">
              <Badge variant="success">Connected</Badge>
              <Button variant="outline" size="sm" onClick={handleDisconnect} disabled={connecting}>
                <Unlink className="w-4 h-4 mr-1" /> Disconnect
              </Button>
            </div>
          ) : (
            <Badge variant="warning">Not connected</Badge>
          )
        }
      />

      {!connected ? (
        <ConnectPanel
          domain={status?.domain || ""}
          token={token}
          setToken={setToken}
          onConnect={handleConnect}
          connecting={connecting}
          error={error}
        />
      ) : (
        <RankTracker
          status={status!}
          ranks={ranks}
          loading={ranksLoading}
          onRefresh={loadRanks}
        />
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
}: {
  domain: string
  token: string
  setToken: (v: string) => void
  onConnect: () => void
  connecting: boolean
  error: string
}) {
  return (
    <div className="mt-6 max-w-xl">
      <Card>
        <CardContent className="p-6 space-y-4">
          <div className="flex items-start gap-3">
            <div className="rounded-lg bg-brand-50 p-2 text-brand-600">
              <Link2 className="w-5 h-5" />
            </div>
            <div>
              <h3 className="text-sm font-semibold text-gray-900">Connect this site to Digispot Cloud</h3>
              <p className="text-sm text-gray-500 mt-1">
                Paste an extension token from your Digispot account to unlock keyword rank
                tracking, backlinks and AI content for <span className="font-medium text-gray-700">{domain || "this site"}</span>.
              </p>
            </div>
          </div>

          <div className="space-y-1.5">
            <label className="text-xs font-medium text-gray-600">Extension token</label>
            <Input
              type="password"
              placeholder="ext_…"
              value={token}
              onChange={(e) => setToken(e.target.value)}
              autoComplete="off"
            />
          </div>

          {error && (
            <AppNotice variant="error" title="Connection failed" message={error} />
          )}

          <div className="flex items-center gap-3">
            <Button onClick={onConnect} disabled={connecting || !token.trim()}>
              {connecting ? "Connecting…" : "Connect"}
            </Button>
            <a
              href="https://app.digispot.ai/settings/chrome-extension"
              target="_blank"
              rel="noopener noreferrer"
              className="text-sm text-brand-600 hover:underline inline-flex items-center gap-1"
            >
              Get a key from Digispot <ArrowUpRight className="w-3.5 h-3.5" />
            </a>
          </div>
        </CardContent>
      </Card>
    </div>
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
  const serverError = ranks?.error

  return (
    <div className="mt-0 space-y-4">
      <div className="flex items-center justify-between">
        <div className="text-sm text-gray-500">
          Tracking <span className="font-medium text-gray-700">{status.domain}</span>
          {status.plan && <Badge variant="outline" className="ml-2">{status.plan}</Badge>}
        </div>
        <Button variant="outline" size="sm" onClick={onRefresh} disabled={loading}>
          <RefreshCw className={`w-4 h-4 mr-1 ${loading ? "animate-spin" : ""}`} /> Refresh
        </Button>
      </div>

      <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
        <StatCard label="Tracked keywords" value={summary?.tracked ?? 0} />
        <StatCard label="Top 3" value={summary?.top3 ?? 0} />
        <StatCard label="Top 10" value={summary?.top10 ?? 0} />
        <StatCard label="Avg. position" value={summary?.avg_position ?? "—"} />
      </div>

      {serverError && (
        <AppNotice
          variant="warning"
          title="Could not load ranks"
          message={String(serverError)}
        />
      )}

      <Card>
        <CardContent className="p-0">
          {loading ? (
            <div className="p-6 text-sm text-gray-500">Loading rankings…</div>
          ) : keywords.length === 0 ? (
            <EmptyState
              icon={<TrendingUp className="w-8 h-8" />}
              title="No tracked keywords yet"
              description={`Add keywords in your Digispot project for ${status.domain}, then refresh to see rankings here.`}
              action={
                <Button variant="outline" size="sm" asChild>
                  <a href="https://app.digispot.ai" target="_blank" rel="noopener noreferrer">
                    Open Digispot <ArrowUpRight className="w-3.5 h-3.5" />
                  </a>
                </Button>
              }
            />
          ) : (
            <table className="w-full text-sm">
              <thead>
                <tr className="text-left text-xs text-gray-500 border-b border-gray-100">
                  <th className="px-4 py-2.5 font-medium">Keyword</th>
                  <th className="px-4 py-2.5 font-medium">Position</th>
                  <th className="px-4 py-2.5 font-medium">Change</th>
                  <th className="px-4 py-2.5 font-medium">Volume</th>
                  <th className="px-4 py-2.5 font-medium">Ranking URL</th>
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
