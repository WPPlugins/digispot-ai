/**
 * Digispot AI API client.
 *
 * Talks to the plugin's own /cloud/* REST routes, which proxy the digispot-server
 * platform (rank tracking, etc.) using the stored extension token. All calls are
 * admin-gated server-side and degrade gracefully when not connected.
 */
import { apiJson, apiSend } from './getApi'
import { invalidateAccess } from '../hooks/useAccess'
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

export interface CloudStatus {
  connected: boolean
  /** 'cloud' = token pasted on this page, 'ai' = the managed-AI key stands in, 'constant' = wp-config, '' = none. */
  token_source: 'cloud' | 'ai' | 'constant' | ''
  /** Locally cached free-lookup answers per type (keyword_pulse, site_age, crux, pagespeed…). */
  lookup_cache: Record<string, number>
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


export function getCloudStatus(): Promise<CloudStatus> {
  return apiJson('/cloud/status')
}

export async function connectCloud(token: string): Promise<CloudStatus> {
  const data = await apiSend<CloudStatus>('/cloud/connect', { token }, 'POST', __('Failed to connect. Check the token and try again.', 'digispot-ai'))
  invalidateAccess()
  return data
}

export async function disconnectCloud(): Promise<CloudStatus> {
  const data = await apiSend<CloudStatus>('/cloud/disconnect')
  invalidateAccess()
  return data
}

export function getRanks(): Promise<RanksResponse> {
  return apiJson('/cloud/ranks')
}

// ---- Free lookups (any Digispot account, no credits) ----------------------

export interface SiteAgeData {
  domain: string
  birth_at: string
  age_days: number
  status?: string
  registrar?: string
  registrar_url?: string
  expiry_date?: string
  dnssec?: string
  source?: string
}

export interface SiteAgeResponse {
  connected: boolean
  ok: boolean
  cached?: boolean
  fetched_at?: string
  domain: string
  data?: SiteAgeData
  error?: string
  message?: string
}

/** CrUX metric names as the API spells them. */
export type CruxMetricName =
  | 'largest_contentful_paint'
  | 'interaction_to_next_paint'
  | 'cumulative_layout_shift'
  | 'first_contentful_paint'
  | 'experimental_time_to_first_byte'
  | 'round_trip_time'
  | 'form_factors'
  | 'navigation_types'

export interface CruxMetric {
  p75: number | null
  /** Density shares in [good, needs improvement, poor] order. */
  histogram: number[]
}

export interface WebVitalsData {
  key: { origin?: string; url?: string; formFactor?: string }
  collection_period: {
    firstDate: { year: number; month: number; day: number }
    lastDate: { year: number; month: number; day: number }
  } | null
  metrics: Partial<Record<CruxMetricName, CruxMetric>>
}

export interface WebVitalsResponse {
  connected: boolean
  ok: boolean
  cached?: boolean
  fetched_at?: string
  subject?: string
  data?: WebVitalsData
  error?: string
  message?: string
}

export function getSiteAge(): Promise<SiteAgeResponse> {
  return apiJson('/cloud/site-age')
}

/** Field data for this site: omit `url` for the whole origin. */
export async function getWebVitals(opts: { url?: string; formFactor?: 'PHONE' | 'DESKTOP' | 'TABLET' } = {}): Promise<WebVitalsResponse> {
  const body: Record<string, string> = {}
  if (opts.url) body.url = opts.url
  if (opts.formFactor) body.form_factor = opts.formFactor
  return apiSend<WebVitalsResponse>('/cloud/web-vitals', body)
}

/** "4.2 years" / "8 months" / "12 days" from a day count. */
export function formatAge(days: number): string {
  if (days >= 365) {
    const y = days / 365
    return sprintf(_nx('%s year', '%s years', Number(y >= 10 ? Math.round(y) : y.toFixed(1)), '%s: number of years', 'digispot-ai'), y >= 10 ? Math.round(y) : y.toFixed(1))
  }
  if (days >= 60) return sprintf(_nx('%s month', '%s months', Math.round(days / 30), '%s: number of months', 'digispot-ai'), Math.round(days / 30))
  return sprintf(_nx('%s day', '%s days', days, '%s: number of days', 'digispot-ai'), days)
}
