import { __ } from '@wordpress/i18n';
import { apiCall, apiResponse, getApi } from './getApi';

export interface McpTool {
  name: string;
  label: string;
  description: string;
  readonly: boolean;
}

export interface McpToolGroup {
  id: string;
  label: string;
  description: string;
  /** Shared with AI agents (owner toggle). */
  enabled: boolean;
  /** Whether data is behind the group: Google groups can need a (re)connect. */
  source: 'ready' | 'reconnect' | 'not_connected';
  tools: McpTool[];
}

export interface McpAccess {
  on: boolean;
  /** On until an administrator turns it off (no end time). */
  forever?: boolean;
  /** ISO time access switches itself off; null when off or forever. */
  until: string | null;
  /** Seconds left by the server's clock (0 when off, null when forever). */
  remaining?: number | null;
  turned_on_by: string;
  /** all = block every plugin's MCP tools while off; digispot = only Digispot's. */
  scope: 'all' | 'digispot';
  hours: number[];
}

/** Mirrors digispot_mcp_status_callback() (includes/mcp/init.php). */
export interface McpStatus {
  wp_version: string;
  environment: 'local' | 'development' | 'staging' | 'production';
  abilities_api: boolean;
  /** WordPress runs the ability guard hooks (7.1+); before that, guardrails cover Digispot tools only. */
  guard_hooks?: boolean;
  /** What a new connection may do unless the owner picks otherwise. */
  default_level?: McpAppLevel;
  adapter_active: boolean;
  app_passwords: boolean;
  https: boolean;
  /** localhost / .test / .local: plain http is fine there. */
  local: boolean;
  /** Local testing mode is on (and the site is local): Digispot allows application passwords here. */
  local_testing: boolean;
  access: McpAccess;
  /** Agent changes waiting for approval. */
  approvals: number;
  groups: McpToolGroup[];
  endpoint: string;
  site_name: string;
  username: string;
  profile_url: string;
  new_user_url: string;
  update_core_url?: string;
  adapter_url: string;
  /** 'broken': active in Plugins but its code did not load (installed from the GitHub source zip). */
  adapter_state?: 'active' | 'broken' | 'inactive' | 'missing';
  /** One-click install from WordPress.org (nonce'd); empty when the user cannot install plugins. */
  install_url?: string;
  /** One-click activation (nonce'd); set only when the adapter is installed but inactive. */
  activate_url?: string;
  /** Plugins screen filtered to the adapter; empty when the user cannot manage plugins. */
  plugins_url?: string;
  /** Accounts created on this screen, newest first. */
  agent_accounts?: McpAgentAccountRow[];
  /** One-URL sign-in (OAuth): the URL to paste and how apps find the sign-in. */
  oauth?: { url: string; issuer_mode: 'site' | 'broker'; apps: number };
}

/** 'seo': Digispot Agent role (content + Digispot SEO). 'admin': Administrator (adds redirects and site settings). */
export type McpAgentAccess = 'seo' | 'admin';

/** An app connected with one-URL sign-in (Digispot_Mcp_Access::oauth_apps()). */
export interface McpOAuthApp {
  grant_id: string;
  /** token = API token made in wp-admin; oauth = an app that signed in through the browser. */
  kind: 'token' | 'oauth';
  app_name: string;
  user_id: number;
  /** Display name of the agent account it runs as. */
  user: string;
  /** Role of that agent account: seo (no redirects) or admin (redirects + settings). */
  access?: McpAgentAccess;
  /** What the owner approved: read only, suggest (every change waits for approval) or make changes. */
  level: McpAppLevel;
  /** ISO end of the approval; null = until revoked. */
  expires_at: string | null;
  created_at: string;
  last_used: string | null;
  /** Paused on the guard (agent key = grant id). */
  paused?: boolean;
}

/** What a connected app may do. Mirrors Digispot_Mcp_OAuth_Store::LEVELS. */
export type McpAppLevel = 'read' | 'suggest' | 'write';

/** Change what a connected app (sign-in or API token) may do. Owner only. */
export const setMcpAppLevel = (grantId: string, level: McpAppLevel) =>
  request<{ level: McpAppLevel }>(`/mcp/apps/${grantId}/level`, { method: 'POST', body: JSON.stringify({ level }) });

export interface McpAgentAccountRow {
  user_id: number;
  username: string;
  display_name: string;
  access: McpAgentAccess;
  created_at: string;
  edit_url: string;
  passwords: { uuid: string; name: string; last_used: string | null }[];
}

export interface McpAgent {
  /** Application-password or OAuth grant uuid, or user-{id} for signed-in / WP-CLI sessions. */
  key: string;
  /** How the agent signed in: application password or one-URL sign-in (OAuth); '' when unknown. */
  kind?: 'app_password' | 'oauth' | '';
  paused: boolean;
  /** Set when "hold new networks" paused it: the network it called from and when (Unix seconds). */
  held?: { net: string; ip: string; at: number } | null;
  /** `ip` is a masked network address (IP masking is on). */
  ip_masked?: boolean;
  /** What an application password may do; null for sign-ins (their level is on the app row). */
  level?: McpAppLevel | null;
  /** Writes used in the current hour / day (rate limits). */
  writes: { hour: number; day: number; lookups?: number };
  user_id: number;
  user: string;
  roles: string[];
  is_admin: boolean;
  app_uuid: string;
  app_name: string;
  revoked: boolean;
  client: string;
  ip: string;
  calls: number;
  blocked: number;
  first_seen: string;
  last_seen: string;
}

export interface McpCall {
  id: number;
  created_at: string;
  user: string;
  app_uuid: string;
  app_name: string;
  client: string;
  ip: string;
  rpc_method: string;
  tool: string;
  /** MCP session (Mcp-Session-Id); '' for calls without one. */
  session_id: string;
  status: number;
  blocked: boolean;
  duration_ms: number;
}

export interface McpActivity {
  agents: McpAgent[];
  /** Apps approved with one-URL sign-in, including ones that have not called yet. */
  apps?: McpOAuthApp[];
  calls: McpCall[];
  retention_days: number;
}

function request<T>(path: string, init?: RequestInit): Promise<T> {
  return apiCall<T>(path, init);
}

export const getMcpStatus = () => request<McpStatus>('/mcp/status');

export const getMcpActivity = (limit = 50) => request<McpActivity>(`/mcp/activity?limit=${limit}`);

export type McpAccessChange =
  | { action: 'on'; hours: number }
  | { action: 'off' }
  | { scope: McpAccess['scope'] }
  | { group: string; enabled: boolean }
  | { local_testing: boolean };

export const updateMcpAccess = (change: McpAccessChange) =>
  request<{ access: McpAccess; groups: Record<string, boolean> }>('/mcp/access', { method: 'POST', body: JSON.stringify(change) });

export const revokeMcpAgent = (uuid: string, userId: number) =>
  request<{ revoked: boolean }>(`/mcp/agents/${uuid}?user_id=${userId}`, { method: 'DELETE' });

/** Requests that change agent access give up after this long instead of spinning forever. */
const WRITE_TIMEOUT_MS = 20000;

/** Run a request with a timeout; a timeout or dropped connection becomes a readable error. */
async function withTimeout<T>(path: string, init: RequestInit, ms = WRITE_TIMEOUT_MS): Promise<T> {
  try {
    return await request<T>(path, { ...init, signal: AbortSignal.timeout(ms) });
  } catch (e) {
    const name = e instanceof Error ? e.name : '';
    if (name === 'TimeoutError' || name === 'AbortError') {
      throw new Error(__('The site took too long to answer. Check your connection and try again; nothing was created if this keeps happening.', 'digispot-ai'));
    }
    if (e instanceof TypeError) {
      throw new Error(__('Could not reach the site. Check your connection and try again.', 'digispot-ai'));
    }
    throw e;
  }
}

export interface McpApiTokenResult {
  /** The token itself: shown once, never stored in readable form. */
  token: string;
  grant_id: string;
  app: McpOAuthApp | null;
}

/** Create an API token for apps that cannot open a browser (OpenAI API, n8n, scripts). */
export const createMcpApiToken = (params: {
  name: string;
  access: McpAppLevel;
  lifetime: number;
  /** SEO auditor (default) or Full access (redirects + Digispot settings). */
  account_access?: McpAgentAccess;
}) => withTimeout<McpApiTokenResult>('/mcp/api-tokens', { method: 'POST', body: JSON.stringify(params) });

/** Mirrors Digispot_Agent_Guard::settings(). */
export interface McpGuardSettings {
  /** What a connection without its own level may do; preselected on sign-in and API-token forms. */
  default_level: McpAppLevel;
  /** Application password uuid => its level. */
  levels: Record<string, McpAppLevel>;
  /** Pause a credential the first time it calls a tool from a network it never used. */
  hold_new_network: boolean;
  /** Agent key => the network that held it. */
  held: Record<string, { net: string; ip: string; at: number }>;
  hourly_limit: number;
  daily_limit: number;
  /** Digispot Cloud lookups (keyword demand, Web Vitals) per agent per day; 0 = no limit. */
  lookup_limit: number;
  deny: string[];
  paused: string[];
  /** Protect the front page and privacy policy page. */
  protect_core: boolean;
  protected_ids: number[];
  protected_types: string[];
  alerts: { enabled: boolean; email: string };
  /** Store and show only the network part of agent IPs (IPv4 /24, IPv6 /48). */
  mask_ip: boolean;
  /** Trust CF-Connecting-IP from Cloudflare's published ranges. */
  cloudflare: boolean;
  /** Proxy IPs/CIDRs whose X-Forwarded-For is believed (max 50). */
  trusted_proxies: string[];
}

export interface McpAbility {
  name: string;
  label: string;
  /** Plugin that registered it (namespace-based). */
  source: string;
  readonly: boolean;
  denied: boolean;
  /** MCP Adapter plumbing cannot be denied. */
  deniable: boolean;
}

export interface McpGuard {
  settings: McpGuardSettings;
  abilities: McpAbility[];
  core_pages: { id: number; title: string }[];
  post_types: { name: string; label: string }[];
  admin_email: string;
}

export type McpApprovalStatus = 'pending' | 'approved' | 'rejected' | 'expired' | 'failed';

/** A fix-engine result row inside a preview / result. */
export interface McpFixResult {
  operation: string;
  post_id?: number | null;
  status: string;
  message: string;
  before?: unknown;
  after?: unknown;
  /** Readable field name, e.g. "Focus keyword" (added by the approvals list). */
  field_label?: string;
  page_title?: string;
  page_url?: string;
  /** create_redirect: existing redirects it re-points to skip a hop. */
  repointed?: { id: number; source: string; target: string; new_target: string }[];
}

export interface McpApproval {
  id: number;
  created_at: string;
  agent_key: string;
  agent_name: string;
  user: string;
  ability: string;
  reason: 'high_impact' | 'suggest' | 'approval';
  args: Record<string, unknown> | null;
  preview: {
    results?: McpFixResult[];
    force?: boolean;
    undo?: { id: number; field_label: string; object: { title: string }; before: string | null; after: string | null }[];
    /** What a content rewrite removes (update-post-content). */
    content_checks?: { risk: 'none' | 'review' | 'high'; warnings: string[] };
  } | null;
  status: McpApprovalStatus;
  decided_by: string;
  decided_at: string | null;
  result: { success?: boolean; error?: string; batch_id?: string } | null;
  batch_id: string;
}

export const getMcpGuard = () => request<McpGuard>('/mcp/guard');

export const updateMcpGuard = (patch: Partial<Omit<McpGuardSettings, 'paused'>>) =>
  request<McpGuard>('/mcp/guard', { method: 'POST', body: JSON.stringify(patch) });

export const setMcpAgentLevel = (uuid: string, level: McpAppLevel) =>
  request<{ level: McpAppLevel }>(`/mcp/agents/${encodeURIComponent(uuid)}/level`, { method: 'POST', body: JSON.stringify({ level }) });
export const pauseMcpAgent = (key: string, paused: boolean) =>
  request<{ paused: boolean }>(`/mcp/agents/${encodeURIComponent(key)}/pause`, { method: 'POST', body: JSON.stringify({ paused }) });

/** The whole activity log (retention window) as CSV. */
export const exportMcpActivity = () => request<{ filename: string; csv: string }>('/mcp/activity/export');

export interface McpAgentAccount {
  user_id: number;
  username: string;
  /** Shown once; WordPress stores only its hash. */
  app_password: string;
  app_name: string;
  access?: McpAgentAccess;
}

type AccountResult = { account: McpAgentAccount | null; code: string; message: string };

async function accountRequest(path: string, body: Record<string, unknown>): Promise<AccountResult> {
  const res = await apiResponse<McpAgentAccount & { code?: string; message?: string }>(path, { method: 'POST', body: JSON.stringify(body) });
  if (res.ok && res.data?.app_password) return { account: res.data, code: '', message: '' };
  return { account: null, code: res.data?.code ?? '', message: res.data?.message ?? '' };
}

/** Create a user + application password for an agent. `code` is set on failure (e.g. app_passwords_off). */
export const createMcpAgentUser = (name: string, access: McpAgentAccess = 'seo') =>
  accountRequest('/mcp/agent-user', { name, access });

/** A new application password for an existing agent account (shown once). */
export const newMcpAgentPassword = (userId: number, name: string) =>
  accountRequest(`/mcp/agent-user/${userId}/password`, { name });

export const getMcpAgentAccounts = () => request<{ accounts: McpAgentAccountRow[] }>('/mcp/agent-user');

/** Delete an agent account and all its passwords. */
export const deleteMcpAgentUser = (userId: number) =>
  request<{ accounts: McpAgentAccountRow[] }>(`/mcp/agent-user/${userId}`, { method: 'DELETE' });

export const setMcpAgentAccess = (userId: number, access: McpAgentAccess) =>
  request<{ accounts: McpAgentAccountRow[] }>(`/mcp/agent-user/${userId}/access`, { method: 'POST', body: JSON.stringify({ access }) });

export const getMcpApprovals = () => request<{ items: McpApproval[]; pending: number }>('/mcp/approvals');

/** Lightweight queue count for the persistent admin navigation indicator. */
export const getMcpApprovalCount = () => request<{ pending: number }>('/mcp/approvals?count_only=1');

export const decideMcpApproval = (id: number, decision: 'approve' | 'reject') =>
  request<McpApproval>(`/mcp/approvals/${id}`, { method: 'POST', body: JSON.stringify({ decision }) });

/**
 * Does an Authorization header reach PHP? Many hosts strip it, which silently
 * breaks application-password logins for every MCP client. Sends a throwaway
 * Basic header for a user that does not exist: WordPress rejecting it (401)
 * proves the header arrived; a 200 reports what PHP saw.
 */
export async function probeAuthHeader(): Promise<boolean | null> {
  try {
    const res = await getApi('/mcp/auth-probe', {
      // eslint-disable-next-line digispot-i18n/no-untranslated -- HTTP auth scheme name, not UI text
      headers: { Authorization: `Basic ${btoa('digispot-header-probe:probe')}` },
    });
    if (res.status === 401) return true;
    if (!res.ok) return null;
    const data = (await res.json()) as { header?: boolean };
    return !!data.header;
  } catch {
    return null;
  }
}
