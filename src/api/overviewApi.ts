import { apiJson, apiSend } from './getApi';

/** GET /overview: one aggregate read of local data. Older or partial payloads are tolerated by every reader. */

/** `off`: the module that feeds the cell is switched off in Settings → Modules (`data.module` names it). */
export type CellState = 'ok' | 'empty' | 'not_connected' | 'no_audit' | 'error' | 'off';
export type CellSource = 'gsc' | 'ga4' | 'audit' | 'audit_gsc' | 'site' | 'local' | 'cloud';

/** A null data field means "unknown", never zero. */
export interface Cell<T> {
  state: CellState;
  source: CellSource;
  window_days?: 7 | 28 | 90;
  data: T | null;
}

export interface Buckets {
  top3: number;
  p4_10: number;
  p11_20: number;
  p21: number;
}

export type SummaryTopic = 'traffic' | 'conversions' | 'rankings' | 'backlinks' | 'content' | 'technical';

export interface SummaryItem {
  id: string;
  type: 'risk' | 'win';
  topic: SummaryTopic;
  text: string;
  href: string | null;
}

export type Severity = 'critical' | 'high' | 'medium' | 'low';

export interface DoNextItem {
  id: string;
  source: 'audit' | 'site' | 'gsc' | 'ga4' | 'index' | 'links' | 'addon';
  severity: Severity;
  text: string;
  meta: string;
  href: string | null;
  score: number;
}

export type SetupId = 'audit' | 'gsc' | 'ga4' | 'keywords' | 'ai' | 'business' | 'indexing' | 'account';

export interface Overview {
  generated_at: string;
  cached: boolean;
  site: { name: string; domain: string; home_url: string; last_audit_at: string | null };
  connections: { gsc: boolean; ga4: boolean; account: boolean; pro: boolean; teasers: boolean };
  summary: { headline: string | null; items: SummaryItem[]; sources: Array<'audit' | 'gsc' | 'ga4' | 'site' | 'addon'> };
  kpi: {
    clicks: Cell<{ clicks: number; prev: number | null; delta_pct: number | null; impressions: number; ctr: number; position: number; non_brand_share: number | null; through: string }>;
    queries: Cell<{ total: number; meaningful: number; min_impressions: number; all: Buckets; seen: Buckets; brand_top3: number }>;
    pages: Cell<{ published: number; indexable: number; inspected: number | null; indexed: number | null; not_indexed: number | null; in_search: number | null; with_clicks: number | null }>;
    domain_age: Cell<{ age_days: number | null; birth_at: string | null; expiry_date: string | null }>;
    key_events: Cell<{ key_events: number; prev: number | null; delta_pct: number | null; sessions: number }>;
  };
  setup: { items: Array<{ id: SetupId; done: boolean; href: string }>; done: number; total: number };
  audience: {
    channels: Cell<{ rows: Array<{ channel: string; sessions: number; share: number }>; organic_share: number; paid_share: number; sessions: number }>;
    devices: Cell<{ rows: Array<{ device: string; sessions: number | null; clicks: number | null; share: number }> }>;
    places: Cell<{ level: 'city' | 'country'; rows: Array<{ name: string; country: string; sessions: number; share: number }> }>;
  };
  do_next: DoNextItem[];
  health: {
    site: { score: number | null; grade: string | null; checked_at: string | null; failing: number };
    audit: { score: number | null; grade: string | null; analyzed: number; total: number; delta_28d: number | null };
  };
  issues: Cell<{ bands: Record<Severity, { issues: number; types: number; pages: number }>; packs: Array<{ id: string; label: string; score: number | null; issues: number }> }>;
  keywords: Cell<{ quick_wins: Array<{ query: string; position: number; impressions: number; clicks: number; post_id: number | null }>; total: number }>;
  engagement: Cell<{
    rate: number;
    avg_seconds: number | null;
    bounce: number;
    sessions: number;
    delta: { rate_pts: number; avg_seconds: number | null; bounce_pts: number } | null;
    low_pages: Array<{ path: string; post_id: number | null; rate: number; sessions: number }>;
  }>;
  local: null | {
    locations: number;
    with_page: number;
    local_issues: number;
    area_sessions: number | null;
    area_share: number | null;
    area_queries: number | null;
    area_clicks: number | null;
    places: string[];
  };
  across: {
    keywords: Cell<{ saved: number; top3: number; striking: number; no_page: number; not_checked: number }>;
    structure: Cell<{ orphans: number; internal_links: number; broken_links: number; clusters: number | null }>;
    links: Cell<{ opportunities: number | null }>;
  };
  /**
   * What only WordPress knows (1.0.3). Optional: payloads cached before it existed lack the key.
   * Settings-level cells are null for users who cannot open those sections; `migration` is null
   * for non-admins and when nothing was imported.
   */
  site_data?: {
    crawlers: Cell<{ google: number; bing: number; ai: number; total: number; referrals: number | null; module?: string }> | null;
    indexing: Cell<{
      sitemap: { on: boolean; urls: number | null; built_at: string | null };
      indexnow: { on: boolean; sent_7d: number | null; last_at: string | null };
    }> | null;
    changes: Cell<{ changes: number; pages: number; fixes: number; by_hand: number }>;
    content: Cell<{ pages: number; thin: number; h1: number; hard_to_read: number; skipped: number }>;
    not_found: Cell<{ unresolved: number | null; hits: number | null; redirects: number | null; added_month: number | null; module?: string }> | null;
    appearance: Cell<{ pages: number; title: number | null; description: number | null; schema: number | null; title_templates: number; llms: boolean | null }> | null;
    migration: null | { source: string; label: string; finished_at: string; status: 'done' | 'partly_undone'; posts: number; redirects: number; changes: number };
  };
  trends: {
    snapshots: Array<{ date: string; audit_score: number | null; site_score: number | null; critical: number | null; high: number | null; medium: number | null; low: number | null; pages_indexed: number | null }>;
    clicks: Array<{ date: string; clicks: number }>;
    sessions: Array<{ date: string; organic: number; paid: number; other: number }> | null;
    sessions_total: Array<{ date: string; sessions: number }>;
  };
}

export function getOverview(refresh = false): Promise<Overview> {
  return apiJson<Overview>(`/overview${refresh ? '?refresh=1' : ''}`);
}

export function dismissSummaryItem(id: string): Promise<{ ok: boolean; dismissed: string[] }> {
  return apiSend('/overview/dismiss', { id });
}
