/**
 * Analytics tag (module analytics_tag). Server: includes/analytics-tag/init.php.
 * Responses carry flags and codes; every label lives in the components.
 */
import { apiCall, apiResponse, apiSend } from './getApi'

export type AnalyticsTagBlock = '' | 'off' | 'no_id' | 'other_tag' | 'environment'

export interface AnalyticsTagSettings {
  enabled: boolean
  measurement_id: string
  exclude_roles: string[]
  consent_mode: boolean
  events: { contact_clicks: boolean; forms: boolean; shop: boolean }
  detected: { checked_at: string; ok: boolean; found: boolean; source: string; gtm?: boolean }
}

export interface AnalyticsTagStatus {
  module_enabled: boolean
  analytics_connected: boolean
  environment: string
  blocked_by: AnalyticsTagBlock
  /** Slugs of supported form plugins active on the site (cf7, wpforms, elementor). */
  forms: string[]
  shop: boolean
  consent_api: boolean
  roles: Record<string, string>
}

export interface AnalyticsTagPayload {
  settings: AnalyticsTagSettings
  status: AnalyticsTagStatus
}

export type AnalyticsTagInput = Partial<Omit<AnalyticsTagSettings, 'detected' | 'events'>> & {
  events?: Partial<AnalyticsTagSettings['events']>
}

export function getAnalyticsTag(): Promise<AnalyticsTagPayload> {
  return apiCall<AnalyticsTagPayload>('/analytics-tag')
}

/** Save; a rejected measurement ID (400) comes back as `{ ok: false, message }`. */
export async function saveAnalyticsTag(input: AnalyticsTagInput): Promise<{ ok: true; data: AnalyticsTagPayload } | { ok: false; message: string }> {
  const res = await apiResponse<AnalyticsTagPayload & { message?: string }>('/analytics-tag', {
    method: 'POST',
    body: JSON.stringify(input),
  })
  if (res.ok && res.data) return { ok: true, data: res.data }
  return { ok: false, message: res.data?.message ?? '' }
}

export function detectAnalyticsTag(): Promise<AnalyticsTagPayload> {
  return apiSend<AnalyticsTagPayload>('/analytics-tag/detect')
}

/** Read the measurement ID from the connected property; 404 → `{ ok: false, message }`. */
export async function lookupMeasurementId(): Promise<{ ok: true; data: AnalyticsTagPayload } | { ok: false; message: string }> {
  const res = await apiResponse<AnalyticsTagPayload & { message?: string }>('/analytics-tag/lookup', { method: 'POST' })
  if (res.ok && res.data) return { ok: true, data: res.data }
  return { ok: false, message: res.data?.message ?? '' }
}
