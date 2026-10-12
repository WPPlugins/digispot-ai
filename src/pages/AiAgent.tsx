import { useCallback, useEffect, useState } from 'react';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { AlertTriangle, Bot, Check, CheckCircle2, ChevronRight, Copy, Download, ExternalLink, Eye, History, PenLine, RefreshCw, XCircle } from 'lucide-react';
import { Link, useNavigate } from 'react-router-dom';
import { PageHeader } from '../components/ui/page-header';
import { Card, CardContent } from '../components/ui/card';
import { Button } from '../components/ui/button';
import { Switch } from '../components/ui/switch';
import AppNotice from '../components/ui/app-notice';
import { Skeleton } from '../components/ui/skeleton';
import { AccessCard } from '../components/ai-agent/AccessCard';
import { AgentActivity } from '../components/ai-agent/AgentActivity';
import { ApprovalsQueue } from '../components/ai-agent/ApprovalsQueue';
import { GuardrailsCard } from '../components/ai-agent/GuardrailsCard';
import { ChangeHistoryList } from '../components/change-history/ChangeHistoryList';
import { AgentAccounts } from '../components/ai-agent/AgentAccounts';
import { getMcpStatus, probeAuthHeader, updateMcpAccess, type McpAccessChange, type McpAgentAccount, type McpAgentAccountRow, type McpStatus, type McpToolGroup } from '../api/mcpApi';

/**
 * AI Agent (MCP): connect Claude, Cursor and other MCP clients to this site,
 * safely. Timed access switch, per-group data sharing, live readiness checks,
 * copy-ready client setup, and the connected-agents / activity log.
 */

type ClientId = 'code' | 'desktop' | 'cursor' | 'other';
type CheckRow = { ok: boolean | 'warn'; label: string; hint?: React.ReactNode };

const SERVER_NAME = 'digispot-wordpress';

/**
 * Claude Desktop key for one site: `wp-<slug>`. The slug is host + port + install path,
 * lowercased, without a leading `www.`, non [a-z0-9] runs as single dashes. Slugs over 15
 * characters become a 10-character prefix plus a 4-character hash, so the key stays at most
 * 18 characters and `mcp__` + key + `__` + the longest tool name (33) fits Cursor's 60.
 */
export function siteServerKey(siteUrl: string): string {
  let site = siteUrl;
  try {
    const u = new URL(siteUrl);
    // The site's identity is host + port + install path (subfolder installs share a host).
    const path = u.pathname.replace(/\/wp-json(\/.*)?$/, '').replace(/\/index\.php$/, '');
    site = `${u.hostname}${u.port ? `-${u.port}` : ''}${path}`;
  } catch {
    // Not a full URL: slug the raw value.
  }
  const full = site
    .toLowerCase()
    .replace(/^www\./, '')
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '');
  if (!full) return 'wp-site';
  if (full.length <= 15) return `wp-${full}`;
  // Too long to show whole: keep a readable prefix plus a hash of the full identity,
  // so two sites that share the prefix (example.com / example.in) never collide.
  let h = 0x811c9dc5;
  for (let i = 0; i < full.length; i++) h = Math.imul(h ^ full.charCodeAt(i), 0x01000193);
  const hash = (h >>> 0).toString(36).padStart(4, '0').slice(-4);
  return `wp-${full.slice(0, 10).replace(/-+$/, '')}-${hash}`;
}

/** Base64 of the UTF-8 bytes, as `printf '%s' … | base64` produces for the Basic header. */
function base64Utf8(value: string): string {
  let bin = '';
  new TextEncoder().encode(value).forEach((b) => (bin += String.fromCharCode(b)));
  return btoa(bin);
}

const PROMPTS_BY_GROUP: Record<string, string[]> = {
  'digispot-search-console': [
    __('Which of my pages are close to page 1 on Google, and what should I change on each to move them up?', 'digispot-ai'),
    __('Which pages are losing search clicks, and what does the audit say is wrong with them?', 'digispot-ai'),
  ],
  'digispot-seo-audit': [
    __('What are the most important SEO issues on my site right now, and which pages have them?', 'digispot-ai'),
  ],
  'digispot-site-graph': [
    __('Using Site Graph, which clusters have no pillar page, and which page should be the pillar for each?', 'digispot-ai'),
    __('List orphan pages that get search clicks and suggest an internal link for each.', 'digispot-ai'),
  ],
  'digispot-analytics': [__('Which pages get the most traffic but have a weak SEO score?', 'digispot-ai')],
  'digispot-cloud': [
    __('Which of my pages have a title or focus keyword that misses a higher-volume search phrase? Suggest a better one for each.', 'digispot-ai'),
  ],
  'digispot-seo-changes': [
    __('Rewrite the meta title and description of my five near-page-1 pages to win more clicks, keeping the queries they already rank for. Preview first, then apply.', 'digispot-ai'),
    __('Find images without alt text on my top pages and add a short, accurate alt text to each.', 'digispot-ai'),
  ],
};

const SOURCE_LABEL: Record<McpToolGroup['source'], string> = {
  ready: '',
  reconnect: __('Google needs reconnecting: agents get the data synced so far.', 'digispot-ai'),
  not_connected: __('Not connected yet: connect Google under Performance to fill this.', 'digispot-ai'),
};

function CopyBlock({ text, label, prose = false, downloadFilename }: { text: string; label: string; prose?: boolean; downloadFilename?: string }) {
  const [copied, setCopied] = useState(false);
  const copy = async () => {
    try {
      await navigator.clipboard.writeText(text);
    } catch {
      const area = document.createElement('textarea');
      area.value = text;
      document.body.appendChild(area);
      area.select();
      document.execCommand('copy');
      area.remove();
    }
    setCopied(true);
    window.setTimeout(() => setCopied(false), 1500);
  };
  const download = () => {
    const blob = new Blob([text], { type: 'text/plain' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = downloadFilename || 'config.txt';
    a.click();
    URL.revokeObjectURL(url);
  };
  return (
    <div className="relative group">
      <pre className={`max-h-56 overflow-auto whitespace-pre-wrap rounded-md border border-gray-200 bg-gray-50 border-gray-200/60 p-3.5 shadow-inner leading-relaxed text-gray-800 ${downloadFilename ? 'pr-32' : 'pr-16'} ${prose ? 'break-words font-sans text-xs' : 'break-all font-mono text-3xs'}`}>{text}</pre>
      <div className="absolute right-1.5 top-1.5 flex items-center gap-1">
        {downloadFilename && (
          <button
            type="button"
            onClick={download}
            aria-label={__('Download config', 'digispot-ai')}
            className="inline-flex items-center gap-1 rounded border border-gray-200 bg-white px-1.5 py-0.5 text-3xs text-gray-700 hover:bg-gray-50 shadow-2xs"
          >
            <Download size={11} />
            {__('Download', 'digispot-ai')}
          </button>
        )}
        <button
          type="button"
          onClick={copy}
          aria-label={label}
          className="inline-flex items-center gap-1 rounded border border-gray-200 bg-white px-1.5 py-0.5 text-3xs text-gray-700 hover:bg-gray-50 shadow-2xs"
        >
          {copied ? <Check size={11} className="text-emerald-500" /> : <Copy size={11} />}
          {copied ? __('Copied', 'digispot-ai') : __('Copy', 'digispot-ai')}
        </button>
      </div>
    </div>
  );
}

function CheckIcon({ ok }: { ok: CheckRow['ok'] }) {
  if (ok === true) return <CheckCircle2 size={15} className="mt-0.5 shrink-0 text-[#00a32a]" />;
  if (ok === 'warn') return <AlertTriangle size={15} className="mt-0.5 shrink-0 text-[#dba617]" />;
  return <XCircle size={15} className="mt-0.5 shrink-0 text-[#d63638]" />;
}

function SectionTitle({ children }: { children: React.ReactNode }) {
  return <h3 className="mb-2 text-sm font-semibold text-gray-900">{children}</h3>;
}

function GroupRow({ group, onToggle }: { group: McpToolGroup; onToggle: (enabled: boolean) => void }) {
  const writes = group.tools.some((t) => !t.readonly);
  return (
    <div className={`rounded-card border shadow-sm transition-colors duration-300 ${writes ? 'border-amber-200 bg-amber-50/30 hover:bg-amber-50/50' : 'border-gray-200 hover:border-gray-300 hover:bg-gray-50/50'}`}>
      <div className="flex items-start justify-between gap-3 p-2.5">
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-1.5 font-medium text-gray-900">
            {group.label}
            {writes && (
              <span className="inline-flex items-center gap-1 rounded bg-amber-50 px-1.5 py-0.5 text-3xs font-medium text-amber-700">
                <PenLine size={11} />
                {__('Can change your site', 'digispot-ai')}
              </span>
            )}
          </div>
          {group.description && <p className="text-xs text-gray-500">{group.description}</p>}
          {group.enabled && SOURCE_LABEL[group.source] && <p className="mt-0.5 text-xs text-amber-700">{SOURCE_LABEL[group.source]}</p>}
        </div>
        <Switch
          checked={group.enabled}
          onCheckedChange={onToggle}
          /* translators: %s: data group name */
          aria-label={sprintf(__('Share %s with AI agents', 'digispot-ai'), group.label)}
        />
      </div>
      <details className="group border-t border-gray-100">
        <summary className="flex cursor-pointer list-none items-center gap-1 px-2.5 py-1.5 text-xs text-gray-600 hover:bg-gray-50">
          <ChevronRight size={12} className="transition-transform group-open:rotate-90" />
          {/* translators: %d: number of tools */ sprintf(_n('%d tool', '%d tools', group.tools.length, 'digispot-ai'), group.tools.length)}
        </summary>
        <ul className="divide-y divide-gray-100">
          {group.tools.map((t) => (
            <li key={t.name} className="flex items-start gap-2 px-2.5 py-1.5" title={t.description}>
              {t.readonly ? (
                <Eye size={13} className="mt-0.5 shrink-0 text-gray-400" aria-label={__('Read-only', 'digispot-ai')} />
              ) : (
                <PenLine size={13} className="mt-0.5 shrink-0 text-amber-500" aria-label={__('Can make changes', 'digispot-ai')} />
              )}
              <div className="min-w-0">
                <div className="text-xs text-gray-900">{t.label}</div>
                <code className="block truncate font-mono text-3xs text-gray-500">{t.name}</code>
              </div>
            </li>
          ))}
        </ul>
      </details>
    </div>
  );
}

/** Install steps for the MCP Adapter, matched to what this site has (missing, inactive, or installed from source). */
function AdapterSetup({ status: s, onRecheck }: { status: McpStatus; onRecheck: () => void }) {
  const state = s.adapter_state ?? 'missing';

  // The install/activate screens open in a new tab; re-check when the user comes back.
  useEffect(() => {
    window.addEventListener('focus', onRecheck);
    return () => window.removeEventListener('focus', onRecheck);
  }, [onRecheck]);

  const linkClass = 'inline-flex items-center gap-1 font-semibold text-brand-700 hover:underline';
  const action = (href: string, label: string) => (
    <a
      href={href}
      target="_blank"
      rel="noreferrer"
      className="inline-flex items-center gap-1.5 rounded-md bg-brand-500 px-3 py-1.5 text-xs font-semibold text-white shadow-xs transition-colors hover:bg-brand-600 hover:text-white focus:text-white"
    >
      {label}
      <ExternalLink size={12} aria-hidden="true" />
    </a>
  );
  const listing = (
    <a href={s.adapter_url} target="_blank" rel="noreferrer" className={linkClass}>
      {__('MCP Adapter on WordPress.org', 'digispot-ai')}
      <ExternalLink size={11} aria-hidden="true" />
    </a>
  );

  // MCP Adapter needs the Abilities API; the WordPress row above carries the update link.
  if (!s.abilities_api) {
    return (
      <p className="mt-1.5 rounded-md border border-amber-200 bg-amber-50 p-3 text-amber-900">
        {__('Update WordPress first: MCP Adapter needs WordPress 6.9 or newer and cannot be installed before that.', 'digispot-ai')}
      </p>
    );
  }

  let intro: string;
  let steps: React.ReactNode[];
  if (state === 'inactive') {
    intro = __('The MCP Adapter plugin is installed but not active.', 'digispot-ai');
    steps = [
      s.activate_url
        ? action(s.activate_url, __('Activate MCP Adapter', 'digispot-ai'))
        : __('Ask an administrator to activate MCP Adapter in Plugins.', 'digispot-ai'),
    ];
  } else if (state === 'broken') {
    intro = __('MCP Adapter is active but could not start. This copy was installed from the GitHub source code, which does not include the files it needs. Reinstall it from WordPress.org:', 'digispot-ai');
    steps = [
      s.plugins_url ? (
        <a href={s.plugins_url} target="_blank" rel="noreferrer" className={linkClass}>
          {__('In Plugins, deactivate and delete MCP Adapter', 'digispot-ai')}
          <ExternalLink size={11} aria-hidden="true" />
        </a>
      ) : (
        __('In Plugins, deactivate and delete MCP Adapter.', 'digispot-ai')
      ),
      s.install_url ? action(s.install_url, __('Install MCP Adapter from WordPress.org', 'digispot-ai')) : listing,
      __('Click "Activate Plugin" on the screen that follows.', 'digispot-ai'),
    ];
  } else {
    intro = __('Agents connect through MCP Adapter, the free official plugin by WordPress.org.', 'digispot-ai');
    steps = [
      s.install_url ? action(s.install_url, __('Install MCP Adapter', 'digispot-ai')) : listing,
      __('Click "Activate Plugin" on the screen that follows.', 'digispot-ai'),
    ];
  }

  return (
    <div className="mt-1.5 space-y-2 rounded-md border border-amber-200 bg-amber-50 p-3 text-amber-900">
      <p className="font-medium">{intro}</p>
      <ol className="ml-5 list-decimal space-y-1.5 text-xs">
        {steps.map((step, i) => (
          <li key={i}>{step}</li>
        ))}
      </ol>
      {state !== 'inactive' && !s.install_url && (
        <p className="text-xs">{__('Installing plugins needs an administrator who can install plugins.', 'digispot-ai')}</p>
      )}
      <p className="text-xs text-amber-800">{__('This page checks again when you come back to it.', 'digispot-ai')}</p>
    </div>
  );
}

type AgentView = 'connect' | 'permissions' | 'activity';

function AiAgentScreen({ view }: { view: AgentView }) {
  const navigate = useNavigate();
  const [status, setStatus] = useState<McpStatus | null>(null);
  const [header, setHeader] = useState<boolean | null | undefined>(undefined);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [client, setClient] = useState<ClientId>('code');
  const [refreshKey, setRefreshKey] = useState(0);
  const [changesKey, setChangesKey] = useState(0);
  // The account whose password was just issued: the password exists only in this state (shown once).
  const [account, setAccount] = useState<McpAgentAccount | null>(null);
  const [selectedId, setSelectedId] = useState<number | null>(null);

  const refreshAccounts = (accounts?: McpAgentAccountRow[]) => {
    if (accounts) {
      setStatus((st) => (st ? { ...st, agent_accounts: accounts } : st));
      setAccount((a) => (a && accounts.some((r) => r.user_id === a.user_id) ? a : null));
    }
    else getMcpStatus().then(setStatus).catch(() => undefined);
  };

  const load = useCallback(() => {
    setLoading(true);
    setError(null);
    getMcpStatus()
      .then(setStatus)
      .catch((e: unknown) => setError(e instanceof Error ? e.message : __('Something went wrong.', 'digispot-ai')))
      .finally(() => setLoading(false));
    probeAuthHeader().then(setHeader);
  }, []);

  useEffect(load, [load, refreshKey]);
  const recheck = useCallback(() => setRefreshKey((n) => n + 1), []);

  const change = async (c: McpAccessChange) => {
    try {
      const r = await updateMcpAccess(c);
      setStatus((s) => (s ? { ...s, access: r.access, groups: s.groups.map((g) => ({ ...g, enabled: r.groups[g.id] ?? g.enabled })) } : s));
      // Local testing changes whether WordPress allows application passwords: read the checks again.
      if ('local_testing' in c) load();
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Something went wrong.', 'digispot-ai'));
    }
  };

  const s = status;
  const toolCount = s ? s.groups.filter((g) => g.enabled).reduce((n, g) => n + g.tools.length, 0) : 0;
  const checks: CheckRow[] = s
    ? [
        {
          ok: s.abilities_api,
          /* translators: %s: WordPress version */
          label: sprintf(__('WordPress 6.9 or newer with the Abilities API (you have %s)', 'digispot-ai'), s.wp_version),
          hint: !s.abilities_api ? (
            s.update_core_url ? (
              <a
                href={s.update_core_url}
                target="_blank"
                rel="noreferrer"
                className="inline-flex items-center gap-1 font-semibold text-brand-600 hover:underline"
              >
                {__('Update WordPress to connect AI agents', 'digispot-ai')}
                <ExternalLink size={11} aria-hidden="true" />
              </a>
            ) : (
              __('Ask an administrator to update WordPress to connect AI agents.', 'digispot-ai')
            )
          ) : s.guard_hooks === false
            ? __('Your guardrails apply to every Digispot tool. To pause or block other plugins’ tools too, update to WordPress 7.1 or newer.', 'digispot-ai')
            : undefined,
        },
        {
          ok: s.adapter_active,
          label: __('MCP Adapter plugin active', 'digispot-ai'),
          hint: s.adapter_active ? undefined : <AdapterSetup status={s} onRecheck={recheck} />,
        },
        {
          ok: s.app_passwords,
          label: __('Application Passwords available', 'digispot-ai'),
          hint: s.local_testing ? (
            <>
              {__('Allowed by local testing mode, only while this site runs on a local address. It never applies on a live domain.', 'digispot-ai')}{' '}
              <button type="button" className="font-medium text-brand-600 hover:underline" onClick={() => change({ local_testing: false })}>
                {__('Turn off', 'digispot-ai')}
              </button>
            </>
          ) : s.app_passwords ? undefined : s.local ? (
            <>
              {__('WordPress turns them off on plain-http sites. To try agents on this local copy before going live, allow them here (local addresses only).', 'digispot-ai')}
              <Button size="sm" variant="outline" className="mt-1.5" onClick={() => change({ local_testing: true })}>
                {__('Allow for local testing', 'digispot-ai')}
              </Button>
            </>
          ) : __('They need HTTPS, or a security plugin may have turned them off.', 'digispot-ai'),
        },
        {
          ok: header === undefined ? 'warn' : header === true ? true : header === false ? false : 'warn',
          label: header === false ? __('Your server strips the Authorization header', 'digispot-ai') : __('Authorization header reaches WordPress', 'digispot-ai'),
          hint:
            header === false
              ? __('Agents cannot log in until it is passed through. On Apache add to .htaccess: SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1 — or ask your host.', 'digispot-ai')
              : header === null
                ? __('Could not test it from here.', 'digispot-ai')
                : undefined,
        },
        {
          ok: s.https ? true : s.local ? 'warn' : false,
          label: s.https ? __('Site uses HTTPS', 'digispot-ai') : __('Site is on plain HTTP', 'digispot-ai'),
          hint: s.https ? undefined : s.local ? __('Fine for a local site; use HTTPS on a live site.', 'digispot-ai') : __('Passwords would travel unencrypted. Switch the site to HTTPS first.', 'digispot-ai'),
        },
        {
          ok: toolCount > 0,
          /* translators: %d: number of tools */
          label: sprintf(_n('%d Digispot tool shared', '%d Digispot tools shared', toolCount, 'digispot-ai'), toolCount),
        },
      ]
    : [];

  const accounts = s?.agent_accounts ?? [];
  const selected = accounts.find((a) => a.user_id === (selectedId ?? account?.user_id)) ?? accounts[0] ?? null;
  // The setup is shown only once a password was issued for the chosen account, so it is always complete.
  const ready = account && (!selected || account.user_id === selected.user_id) ? account : null;
  const user = ready?.username ?? '';
  const password = ready?.app_password ?? '';
  const url = s?.endpoint ?? '';
  // POSIX single-quote a value for the shell (plain-permalink URLs carry ?rest_route=).
  const sh = (v: string) => `'${v.replace(/'/g, "'\\''")}'`;
  // eslint-disable-next-line digispot-i18n/no-untranslated -- a shell command, never translated
  const codeCmd = `claude mcp add --transport http --scope local ${SERVER_NAME} ${sh(url)} \\\n  --header "Authorization: Basic $(printf '%s' ${sh(`${user}:${password}`)} | base64)"`;
  const desktopJson = JSON.stringify(
    {
      mcpServers: {
        [siteServerKey(url)]: {
          command: 'npx',
          args: ['-y', '@automattic/mcp-wordpress-remote@latest'],
          env: { WP_API_URL: url, WP_API_USERNAME: user, WP_API_PASSWORD: password },
        },
      },
    },
    null,
    2,
  );
  // eslint-disable-next-line digispot-i18n/no-untranslated -- an HTTP auth scheme, never translated
  const cursorAuth = `Basic ${base64Utf8(`${user}:${password}`)}`;
  const cursorJson = JSON.stringify({ mcpServers: { [SERVER_NAME]: { url, headers: { Authorization: cursorAuth } } } }, null, 2);
  // eslint-disable-next-line digispot-i18n/no-untranslated -- protocol details, never translated
  const otherText = `Transport:  Streamable HTTP\nURL:        ${url}\nHeader:     Authorization: ${cursorAuth}`;

  const clients: { id: ClientId; label: string; steps: string[]; text: string; copyLabel: string; downloadFilename?: string }[] = [
    {
      id: 'code',
      label: __('Claude Code', 'digispot-ai'),
      steps: [
        __('Open a terminal in the folder you use for this site.', 'digispot-ai'),
        __('Paste the command below and press Enter.', 'digispot-ai'),
        __('Start Claude Code in that folder and ask about your site.', 'digispot-ai'),
      ],
      text: codeCmd,
      copyLabel: __('Copy the Claude Code command', 'digispot-ai'),
    },
    {
      id: 'desktop',
      label: __('Claude Desktop', 'digispot-ai'),
      steps: [
        __('In Claude Desktop open Settings → Developer → Edit config.', 'digispot-ai'),
        __('Paste this into claude_desktop_config.json and save. If the file already has "mcpServers", add only the entry inside it.', 'digispot-ai'),
        __('Quit and reopen Claude Desktop. (Needs Node.js installed.)', 'digispot-ai'),
      ],
      text: desktopJson,
      copyLabel: __('Copy the Claude Desktop config', 'digispot-ai'),
      downloadFilename: 'claude_desktop_config.json',
    },
    {
      id: 'cursor',
      label: __('Cursor', 'digispot-ai'),
      steps: [
        __('In this site’s project folder, create the file .cursor/mcp.json (or click Download and put it there).', 'digispot-ai'),
        __('Paste this and save. It holds the password, so add .cursor/mcp.json to .gitignore.', 'digispot-ai'),
        __('Open Cursor Settings → MCP and switch digispot-wordpress on.', 'digispot-ai'),
      ],
      text: cursorJson,
      copyLabel: __('Copy the Cursor config', 'digispot-ai'),
      downloadFilename: 'mcp.json',
    },
    {
      id: 'other',
      label: __('Other app', 'digispot-ai'),
      steps: [__('In your app, add a remote MCP server (Streamable HTTP) with these details.', 'digispot-ai')],
      text: otherText,
      copyLabel: __('Copy the connection details', 'digispot-ai'),
    },
  ];
  const active = clients.find((c) => c.id === client) ?? clients[0];
  const prompts = s ? s.groups.filter((g) => g.enabled).flatMap((g) => PROMPTS_BY_GROUP[g.id] ?? []) : [];

  const approvalsLink = s && s.approvals > 0 && view !== 'activity' && (
    <AppNotice
      variant="warning"
      message={sprintf(_n('%s agent change is waiting for your approval.', '%s agent changes are waiting for your approval.', s.approvals, 'digispot-ai'), s.approvals)}
      action={{ label: __('Review', 'digispot-ai'), onClick: () => navigate('/ai-agent/activity') }}
    />
  );

  return (
    <div className="space-y-6 pb-12">
      <PageHeader
        title={view === 'permissions' ? __('Permissions', 'digispot-ai') : view === 'activity' ? __('Agent activity', 'digispot-ai') : __('Connect an AI agent', 'digispot-ai')}
        description={view === 'permissions'
          ? __('What agents can read, what they may change, and the guardrails around every change.', 'digispot-ai')
          : view === 'activity'
            ? __('Changes waiting for approval, changes agents made (each one can be undone), and every agent connection.', 'digispot-ai')
            : __('Connect Claude, Cursor or another AI app to your Digispot data in four steps.', 'digispot-ai')}
        icon={<Bot size={16} />}
        actions={
          <Button variant="outline" size="sm" onClick={() => setRefreshKey((n) => n + 1)} disabled={loading}>
            <RefreshCw className={loading ? 'animate-spin' : ''} />
            {__('Check again', 'digispot-ai')}
          </Button>
        }
      />

      {error && <AppNotice variant="error" message={error} action={{ label: __('Try again', 'digispot-ai'), onClick: () => setRefreshKey((n) => n + 1) }} />}

      {!s && !error && (
        <div className="space-y-2">
          <Skeleton className="h-24 w-full" />
          <Skeleton className="h-48 w-full" />
        </div>
      )}

      {s && view === 'connect' && (
        <>
          {approvalsLink}
          <AccessCard access={s.access} onChange={change} onExpired={load} />

          <div className="grid grid-cols-1 gap-6 text-sm lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)] items-start">
            <Card>
              <CardContent className="space-y-4 p-4">
                <section>
                  <SectionTitle>{__('1. Which AI app do you use?', 'digispot-ai')}</SectionTitle>
                  <div className="grid grid-cols-2 gap-2 sm:grid-cols-4" role="tablist">
                    {clients.map((c) => (
                      <button
                        key={c.id}
                        type="button"
                        role="tab"
                        aria-selected={client === c.id}
                        onClick={() => setClient(c.id)}
                        className={`rounded-md border px-3 py-2.5 text-sm font-medium transition-colors ${client === c.id ? 'border-brand-400 bg-brand-50 text-brand-700 ring-1 ring-brand-300' : 'border-gray-200 text-gray-700 hover:border-gray-300 hover:bg-gray-50'}`}
                      >
                        {c.label}
                      </button>
                    ))}
                  </div>
                </section>

                <section>
                  <SectionTitle>{__('2. Choose the account it signs in with', 'digispot-ai')}</SectionTitle>
                  <AgentAccounts
                    accounts={accounts}
                    selectedId={selected?.user_id ?? null}
                    appLabel={active.label}
                    onSelect={setSelectedId}
                    onFresh={(a) => {
                      setAccount(a);
                      setSelectedId(a.user_id);
                    }}
                    onAccounts={refreshAccounts}
                  />
                </section>

                <section>
                  {/* translators: %s: AI app name, e.g. Cursor */}
                  <SectionTitle>{sprintf(__('3. Paste it into %s', 'digispot-ai'), active.label)}</SectionTitle>
                  {ready ? (
                    <div className="space-y-2">
                      <p className="flex items-center gap-1.5 text-xs font-medium text-green-800">
                        <CheckCircle2 size={14} />
                        {__('Ready. Everything is filled in, including the password. Copy it now: the password is shown only once.', 'digispot-ai')}
                      </p>
                      <ol className="list-decimal space-y-0.5 pl-5 text-xs text-gray-700">
                        {active.steps.map((step) => (
                          <li key={step}>{step}</li>
                        ))}
                      </ol>
                      <CopyBlock text={active.text} label={active.copyLabel} downloadFilename={active.downloadFilename} />
                      <p className="text-xs text-gray-500">{__('Lost it later? Click the button in step 2 again for a new one.', 'digispot-ai')}</p>
                      <details className="group">
                        <summary className="inline-flex cursor-pointer list-none items-center gap-1 text-3xs text-gray-500 hover:text-brand-600">
                          <ChevronRight size={12} className="transition-transform group-open:rotate-90" />
                          {__('Show the username and password on their own', 'digispot-ai')}
                        </summary>
                        <div className="mt-1.5 space-y-1.5">
                          <CopyBlock text={ready.username} label={__('Copy the username', 'digispot-ai')} />
                          <CopyBlock text={ready.app_password} label={__('Copy the application password', 'digispot-ai')} />
                        </div>
                      </details>
                    </div>
                  ) : (
                    <p className="rounded-md border border-dashed border-gray-300 p-3 text-xs text-gray-500">
                      {/* translators: %s: AI app name, e.g. Cursor */ sprintf(__('Click “Get my %s setup” above, and the complete setup appears here, ready to copy.', 'digispot-ai'), active.label)}
                    </p>
                  )}
                  <details className="mt-3 group">
                    <summary className="inline-flex cursor-pointer list-none items-center gap-1 text-3xs text-gray-500 hover:text-brand-600">
                      <ChevronRight size={12} className="transition-transform group-open:rotate-90" />
                      {__('Tips', 'digispot-ai')}
                    </summary>
                    <div className="mt-2 space-y-1.5 border-l-2 border-brand-100 pl-4 text-3xs text-gray-500">
                      <p>{__('Connect from the project folder you use for this site, so the AI knows which site it is working on. Agencies: one folder per client site.', 'digispot-ai')}</p>
                      <p>{__('Already connected this site before? Remove the old entry first (claude mcp remove, or delete it from the config) so tools are not listed twice.', 'digispot-ai')}</p>
                      <p>{__('Cursor works best with about 40 tools across all servers: switch off the data groups you do not need under “Data you share”.', 'digispot-ai')}</p>
                      <p>
                        {__('Prefer your own login? Create an application password on your profile and use it instead.', 'digispot-ai')}{' '}
                        <a href={s.profile_url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-brand-600 hover:underline">
                          {__('Your Application Passwords', 'digispot-ai')}
                          <ExternalLink size={11} />
                        </a>
                      </p>
                    </div>
                  </details>
                </section>

                {prompts.length > 0 && (
                  <section>
                    <SectionTitle>{__('4. Ask your AI', 'digispot-ai')}</SectionTitle>
                    <ul className="space-y-1.5">
                      {prompts.map((p) => (
                        <li key={p}>
                          <CopyBlock text={p} label={__('Copy this prompt', 'digispot-ai')} prose />
                        </li>
                      ))}
                    </ul>
                  </section>
                )}
              </CardContent>
            </Card>

            <Card>
              <CardContent className="p-4">
                <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                  <h2 className="text-base font-semibold text-gray-900">{__('Ready check', 'digispot-ai')}</h2>
                  <span className="rounded bg-gray-100 px-1.5 py-0.5 text-3xs text-gray-600">
                    {/* translators: %s: environment type (local, staging, production) */ sprintf(__('Environment: %s', 'digispot-ai'), s.environment)}
                  </span>
                </div>
                <ul className="space-y-1.5">
                  {checks.map((c) => (
                    <li key={c.label} className="flex items-start gap-2">
                      <CheckIcon ok={c.ok} />
                      <div className="min-w-0 flex-1">
                        <div className="text-gray-900">{c.label}</div>
                        {c.hint && <div className="text-xs text-gray-500">{c.hint}</div>}
                      </div>
                    </li>
                  ))}
                </ul>
                <div className="mt-3 text-xs text-gray-500">{__('MCP endpoint', 'digispot-ai')}</div>
                <code className="block truncate font-mono text-2xs text-gray-800">{url}</code>
              </CardContent>
            </Card>

          </div>
        </>
      )}

      {s && view === 'permissions' && (
        <>
          {approvalsLink}
          <div className="grid grid-cols-1 gap-6 text-sm lg:grid-cols-2 items-start">
            <Card>
              <CardContent className="p-4">
                <h2 className="text-base font-semibold text-gray-900">{__('Data you share', 'digispot-ai')}</h2>
                <p className="mb-3 mt-0.5 text-xs text-gray-500">
                  {__('Everything is read-only except SEO changes, which stays off until you turn it on and then follows your guardrails. Turn off anything you would rather keep private.', 'digispot-ai')}
                </p>
                {s.groups.length === 0 ? (
                  <p className="text-xs text-gray-500">
                    {s.abilities_api
                      ? __('No Digispot tools are registered yet.', 'digispot-ai')
                      : __('Tools appear here once WordPress has the Abilities API (6.9 or newer).', 'digispot-ai')}
                  </p>
                ) : (
                  <div className="space-y-2">
                    {s.groups.map((g) => (
                      <GroupRow key={g.id} group={g} onToggle={(enabled) => change({ group: g.id, enabled })} />
                    ))}
                  </div>
                )}
              </CardContent>
            </Card>
            <GuardrailsCard environment={s.environment} />
          </div>
        </>
      )}

      {s && view === 'activity' && (
        <>
          <ApprovalsQueue refreshKey={refreshKey} onDecided={() => setChangesKey((n) => n + 1)} />
          <Card>
            <CardContent className="space-y-4 p-4 sm:p-5">
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="flex min-w-0 items-start gap-3">
                  <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-brand-50 text-brand-600">
                    <History size={18} />
                  </span>
                  <div className="min-w-0">
                    <h2 className="text-base font-semibold text-gray-900">{__('Changes made by agents', 'digispot-ai')}</h2>
                    <p className="mt-0.5 text-xs text-gray-500">
                      {__('Everything an AI agent changed on your site, newest first. Undo any change with one click.', 'digispot-ai')}
                    </p>
                  </div>
                </div>
                <Link to="/seo-audit/changes" className="inline-flex shrink-0 items-center gap-1 text-xs font-medium text-brand-600 hover:underline">
                  {__('Full change history', 'digispot-ai')}
                  <ChevronRight size={14} />
                </Link>
              </div>
              <ChangeHistoryList key={changesKey} source="agent" perPage={8} />
            </CardContent>
          </Card>

          <AgentActivity refreshKey={refreshKey} />
        </>
      )}
    </div>
  );
}

/** The AI Agent screen, or a notice when the ai_agents module is off (its REST routes do not exist then). */
export default function AiAgent({ view = 'connect' }: { view?: AgentView }) {
  const navigate = useNavigate();
  if (window.digispotAiData?.aiAgents !== false) return <AiAgentScreen view={view} />;
  return (
    <div className="space-y-4">
      <PageHeader title={__('AI Agent (MCP)', 'digispot-ai')} icon={<Bot size={16} />} />
      <AppNotice
        variant="info"
        message={__('The AI Agent module is turned off, so AI agents see no Digispot tools. Turn it on in Settings → Modules to connect Claude, Cursor and other agents.', 'digispot-ai')}
        action={{ label: __('Open Modules', 'digispot-ai'), onClick: () => navigate('/settings/modules') }}
      />
    </div>
  );
}
