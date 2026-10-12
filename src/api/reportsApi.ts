/**
 * Scheduled SEO report email — GET/POST /reports/email, /preview, /test.
 * Server: includes/reports/init.php.
 */
import { apiCall, apiSend } from './getApi'

export type ReportFrequency = 'weekly' | 'biweekly' | 'monthly'
export type ReportSection = 'summary' | 'keywords' | 'pages' | 'fixes' | 'health' | 'next'

export interface ReportEmailSettings {
  enabled: boolean
  frequency: ReportFrequency
  recipients: string[]
  effective_recipients: string[]
  sections: Record<ReportSection, boolean>
  /** ISO times (UTC); null when not applicable. */
  next_send_at: string | null
  last_sent_at: string | null
  last_error_at: string | null
  last_skipped_at: string | null
  max_recipients: number
}

export interface ReportEmailPreview {
  subject: string
  html: string
  text: string
  has_content: boolean
  sections: ReportSection[]
}

export type ReportEmailPatch = Partial<Pick<ReportEmailSettings, 'enabled' | 'frequency' | 'recipients'>> & {
  sections?: Partial<Record<ReportSection, boolean>>
}

export function getReportEmail(): Promise<ReportEmailSettings> {
  return apiCall<ReportEmailSettings>('/reports/email')
}

export function saveReportEmail(patch: ReportEmailPatch): Promise<ReportEmailSettings> {
  return apiSend<ReportEmailSettings>('/reports/email', patch)
}

export function previewReportEmail(): Promise<ReportEmailPreview> {
  return apiCall<ReportEmailPreview>('/reports/email/preview')
}

export function sendTestReportEmail(): Promise<{ sent: boolean; recipients: number }> {
  return apiSend('/reports/email/test')
}
