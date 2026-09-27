/**
 * Digispot Cloud API client.
 *
 * Talks to the plugin's own /cloud/* REST routes, which proxy the digispot-server
 * platform (rank tracking, etc.) using the stored extension token. All calls are
 * admin-gated server-side and degrade gracefully when not connected.
 */
import { getAPIBase, getDefaultHeaders } from './apiConfig'

export interface CloudStatus {
  connected: boolean
  base_url: string
  domain: string
  masked_token: string
  plan: string | null
  connected_at: string | null
}

export interface RankKeyword {
  keyword: string
  position: number | null
  url: string
  change: number | null
  volume: number | null
}

export interface RankSummary {
  tracked: number
  top3: number
  top10: number
  avg_position: number | null
}

export interface RanksResponse {
  connected: boolean
  domain: string
  keywords: RankKeyword[]
  summary: RankSummary | null
  message?: string
  error?: string
  code?: string
}

const base = () => getAPIBase()

export async function getCloudStatus(): Promise<CloudStatus> {
  const res = await fetch(`${base()}/cloud/status`, { headers: getDefaultHeaders() })
  if (!res.ok) throw new Error(`status ${res.status}`)
  return res.json()
}

export async function connectCloud(token: string): Promise<CloudStatus> {
  const res = await fetch(`${base()}/cloud/connect`, {
    method: 'POST',
    headers: getDefaultHeaders(),
    body: JSON.stringify({ token }),
  })
  const data = await res.json()
  if (!res.ok) {
    throw new Error(data?.message || 'Failed to connect. Check the token and try again.')
  }
  return data
}

export async function disconnectCloud(): Promise<CloudStatus> {
  const res = await fetch(`${base()}/cloud/disconnect`, {
    method: 'POST',
    headers: getDefaultHeaders(),
  })
  if (!res.ok) throw new Error(`status ${res.status}`)
  return res.json()
}

export async function getRanks(): Promise<RanksResponse> {
  const res = await fetch(`${base()}/cloud/ranks`, { headers: getDefaultHeaders() })
  if (!res.ok) throw new Error(`status ${res.status}`)
  return res.json()
}
