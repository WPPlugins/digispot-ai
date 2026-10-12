/**
 * Audit packs, Site health and Site health alerts — GET /seo-audit/packs,
 * /seo-audit/site-health, /seo-audit/alerts and their write routes.
 * See includes/audit/class-audit-packs-endpoint.php.
 */
import { apiCall } from './getApi';

export interface AuditPack {
  id: string;
  label: string;
  description: string;
  weight: number;
  enabled: boolean;
  active: boolean;
  can_disable: boolean;
  requires_module: string | null;
  module_enabled: boolean;
  checkers: string[];
  page_checks: number;
  site_checks: number;
  available: boolean;
  note?: string;
}

export interface SiteFinding {
  checker_id: string;
  checker_name: string;
  category: string;
  pack: string;
  severity: 'critical' | 'warning' | 'info' | 'success';
  status: 'active' | 'ignored';
  score: number;
  message: string;
  recommendation: string;
  data?: Record<string, unknown>;
}

export interface SiteHealthSnapshot {
  run_id: string;
  trigger: string;
  /** 'no_content': a brand-new site with no published content yet — score/grade are null, show the empty state, not a 0 "poor". */
  status: 'ok' | 'no_content';
  /** UTC (current_time('mysql', true) on the server) — parse with a trailing 'Z' or ' UTC', never as site-local time. */
  started_at: string;
  finished_at: string;
  score: number | null;
  grade: string | null;
  counts: { critical: number; warning: number; info: number; success: number };
  results: SiteFinding[];
}

export interface SiteHealthHistoryEntry {
  finished_at: string;
  score: number;
  counts: { critical: number; warning: number; info: number; success: number };
}

export interface SiteHealth {
  status: 'never' | 'ok';
  latest: SiteHealthSnapshot | null;
  history: SiteHealthHistoryEntry[];
  stale: boolean;
  next_daily: number | null;
  note?: string;
}

export interface AlertsSettings {
  enabled: boolean;
  recipients: string[];
  effective_recipients: string[];
  last_sent_at: string | null;
}

export interface PackScore {
  pack: string;
  score: number;
  checks: number;
  issues: number;
  created_at?: string;
}

function getJson<T>(path: string): Promise<T> {
  return apiCall<T>(path, {}, 'seo-audit');
}

function postJson<T>(path: string, body?: Record<string, unknown>): Promise<T> {
  return apiCall<T>(path, { method: 'POST', body: JSON.stringify(body ?? {}) }, 'seo-audit');
}

export async function fetchPacks(): Promise<AuditPack[]> {
  const data = await getJson<{ packs: AuditPack[] }>('/seo-audit/packs');
  return Array.isArray(data.packs) ? data.packs : [];
}

export async function togglePack(id: string, enabled: boolean): Promise<AuditPack> {
  return postJson<AuditPack>(`/seo-audit/packs/${id}`, { enabled });
}

export async function fetchSiteHealth(): Promise<SiteHealth> {
  return getJson<SiteHealth>('/seo-audit/site-health');
}

export async function runSiteHealth(): Promise<SiteHealth> {
  return postJson<SiteHealth>('/seo-audit/site-health/run');
}

export async function ignoreSiteFinding(checkerId: string): Promise<SiteHealth> {
  return postJson<SiteHealth>(`/seo-audit/site-health/${checkerId}/ignore`);
}

export async function restoreSiteFinding(checkerId: string): Promise<SiteHealth> {
  return postJson<SiteHealth>(`/seo-audit/site-health/${checkerId}/restore`);
}

export interface SiteFixResult {
  applied: boolean;
  message: string;
  site_health: SiteHealth;
}

export async function fixSiteFinding(checkerId: string): Promise<SiteFixResult> {
  return postJson<SiteFixResult>(`/seo-audit/site-health/${checkerId}/fix`);
}

export async function fetchAlerts(): Promise<AlertsSettings> {
  return getJson<AlertsSettings>('/seo-audit/alerts');
}

export async function saveAlerts(patch: { enabled?: boolean; recipients?: string[] }): Promise<AlertsSettings> {
  return postJson<AlertsSettings>('/seo-audit/alerts', patch);
}

export async function sendTestAlert(): Promise<{ sent: boolean }> {
  return postJson<{ sent: boolean }>('/seo-audit/alerts/test');
}
