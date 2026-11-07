import { useCallback, useEffect, useMemo, useState } from 'react';
import { __, _n, _nx, _x, sprintf } from '@wordpress/i18n';
import { AlertTriangle, Ban, CheckCircle2, Download, Globe, Pause, Play, RefreshCw, XCircle } from 'lucide-react';
import { Link } from 'react-router-dom';
import { Card, CardContent } from '../ui/card';
import { Button } from '../ui/button';
import AppNotice from '../ui/app-notice';
import { InfoTooltip } from '../ui/info-tooltip';
import { AppSelect } from '../ui/app-select';
import { timeAgo } from '../../lib/time';
import { IpInsightPanel } from '../ip-insight/IpInsightPanel';
import { BlockedIpsCard } from '../ip-insight/BlockedIpsCard';
import {
  exportMcpActivity,
  getMcpActivity,
  pauseMcpAgent,
  setMcpAgentLevel,
  revokeMcpAgent,
  setMcpAgentAccess,
  setMcpAppLevel,
  type McpActivity,
  type McpAppLevel,
  type McpAgent,
  type McpAgentAccess,
  type McpOAuthApp,
} from '../../api/mcpApi';

const ACTIVE_MS = 5 * 60 * 1000;

const accessLabel = (a: McpAgentAccess) => (a === 'admin' ? __('Full access', 'digispot-ai') : __('SEO auditor', 'digispot-ai'));

/** What a connected app may do, in the owner's words. Shared by Connected apps and the API token form. */
export const appLevelOptions = (): Array<{ value: McpAppLevel; label: string; hint: string }> => [
  {
    value: 'read',
    label: __('Read only', 'digispot-ai'),
    hint: __('Sees SEO data and reports. Cannot change anything.', 'digispot-ai'),
  },
  {
    value: 'suggest',
    label: __('Suggest changes', 'digispot-ai'),
    hint: __('Recommended. Proposes changes; each waits for your approval in the queue or the editor.', 'digispot-ai'),
  },
  {
    value: 'write',
    label: __('Make SEO changes', 'digispot-ai'),
    hint: __('Titles, descriptions, focus keywords and image alt text go live at once, with undo. Canonical, indexing, redirect, link, schema and content changes still wait for you.', 'digispot-ai'),
  },
];

/**
 * One connection, whatever its kind: an app signed in through the browser, an API
 * token, an application password or a signed-in session. Everything the owner
 * decides about it sits on this row: what it may do, the account it runs as,
 * where it calls from (the IP opens the IP panel with Block), Pause and Revoke.
 * `app` is the grant (sign-in / API token), `agent` its activity; either may be
 * missing (an app not used yet, an application password).
 */
function ConnectionRow({
  app,
  agent,
  onChanged,
  onOpenIp,
}: {
  app?: McpOAuthApp;
  agent?: McpAgent;
  onChanged: () => void;
  onOpenIp: (ip: string, masked: boolean) => void;
}) {
  const key = app ? app.grant_id.toLowerCase() : agent!.key;
  const uuid = app ? app.grant_id : agent!.app_uuid;
  const userId = app ? app.user_id : agent!.user_id;
  const revoked = !app && !!agent?.revoked;
  // Sign-ins and API tokens keep their level on the grant; application passwords on the guard.
  const levelFrom: McpAppLevel | null = app ? app.level : agent?.level ?? null;
  const [confirm, setConfirm] = useState(false);
  const pausedFrom = !!(agent?.paused ?? app?.paused);
  const [paused, setPaused] = useState(pausedFrom);
  const [level, setLevel] = useState<McpAppLevel | null>(levelFrom);
  const [access, setAccess] = useState<McpAgentAccess>(app?.access === 'admin' ? 'admin' : 'seo');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const active = !!agent && Date.now() - new Date(agent.last_seen).getTime() < ACTIVE_MS;

  useEffect(() => {
    setLevel(levelFrom);
    setPaused(pausedFrom);
    setAccess(app?.access === 'admin' ? 'admin' : 'seo');
  }, [levelFrom, pausedFrom, app?.access, key]);

  const run = async (fn: () => Promise<void>, fallback: string) => {
    setBusy(true);
    setError(null);
    try {
      await fn();
    } catch (e) {
      setError(e instanceof Error ? e.message : fallback);
    } finally {
      setBusy(false);
    }
  };

  const changeLevel = (next: McpAppLevel) =>
    next !== level &&
    run(async () => {
      setLevel(app ? (await setMcpAppLevel(app.grant_id, next)).level : (await setMcpAgentLevel(uuid, next)).level);
    }, __('Could not change what it may do.', 'digispot-ai'));

  const changeAccess = (next: McpAgentAccess) =>
    userId > 0 &&
    next !== access &&
    run(async () => {
      await setMcpAgentAccess(userId, next);
      setAccess(next);
      onChanged();
    }, __('Could not change the access.', 'digispot-ai'));

  const togglePause = () =>
    run(async () => {
      setPaused((await pauseMcpAgent(key, !paused)).paused);
      if (agent?.held) onChanged();
    }, __('Something went wrong.', 'digispot-ai'));

  const revoke = () => {
    if (!confirm) {
      setConfirm(true);
      return;
    }
    run(async () => {
      await revokeMcpAgent(uuid, userId);
      onChanged();
    }, __('Could not revoke.', 'digispot-ai')).finally(() => setConfirm(false));
  };

  const name = app?.app_name || agent?.app_name || __('Signed-in session', 'digispot-ai');
  const kindLabel = app
    ? app.kind === 'token'
      ? __('API token', 'digispot-ai')
      : __('Signed in', 'digispot-ai')
    : agent?.kind === 'app_password'
      ? __('Application password', 'digispot-ai')
      : '';
  const kindTip = app
    ? app.kind === 'token'
      ? __('An API token you created on the Connect tab. Revoking it stops every app that uses it at once.', 'digispot-ai')
      : __('An app you approved through its sign-in page. Revoking it signs the app out; it can only reconnect if you approve it again.', 'digispot-ai')
    : agent?.kind === 'app_password'
      ? __('An application password of an agent account. Revoking it deletes the password.', 'digispot-ai')
      : __('A signed-in WordPress user calling through MCP. Pause stops it; manage the user under Users.', 'digispot-ai');
  const account = app?.user || agent?.user;
  const held = paused && agent?.held ? agent.held : null;

  const meta = [
    agent && sprintf(_nx('%d call', '%d calls', agent.calls, '%d: number of calls', 'digispot-ai'), agent.calls),
    agent && agent.blocked > 0 && sprintf(_nx('%d blocked', '%d blocked', agent.blocked, '%d: number of blocked calls', 'digispot-ai'), agent.blocked),
    agent && agent.writes.day > 0 && sprintf(_nx('%d change today', '%d changes today', agent.writes.day, '%d: number of changes made today', 'digispot-ai'), agent.writes.day),
    app &&
      (app.expires_at
        ? sprintf(_x('until %s', '%s: date', 'digispot-ai'), new Date(app.expires_at).toLocaleDateString())
        : __('until you revoke it', 'digispot-ai')),
    agent
      ? sprintf(_x('last seen %s', '%s: relative time, e.g. "5 minutes ago"', 'digispot-ai'), timeAgo(agent.last_seen))
      : app?.last_used
        ? sprintf(_x('last used %s', '%s: relative time', 'digispot-ai'), timeAgo(app.last_used))
        : __('not used yet', 'digispot-ai'),
  ].filter(Boolean);

  const chip = 'rounded px-1.5 py-0.5 text-3xs font-medium';

  return (
    <li className="px-3 py-2.5">
      <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
        <div className="min-w-0 flex-1">
          <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
            <span className={`h-2 w-2 shrink-0 rounded-full ${active ? 'bg-green-500' : 'bg-gray-300'}`} title={active ? __('Active in the last 5 minutes', 'digispot-ai') : ''} />
            <span className="text-sm font-medium text-gray-900">{name}</span>
            {kindLabel && <span className={`${chip} bg-brand-50 text-brand-700`}>{kindLabel}</span>}
            <InfoTooltip content={kindTip} />
            <span className="text-xs text-gray-500">
              {account ? sprintf(_x('as %s', '%s: WordPress username', 'digispot-ai'), account) : agent ? __('account removed', 'digispot-ai') : ''}
              {agent && agent.roles.length > 0 && ` · ${agent.roles.join(', ')}`}
            </span>
            {agent?.is_admin && <span className={`${chip} bg-amber-50 text-amber-700`}>{__('Full access', 'digispot-ai')}</span>}
            {revoked && <span className={`${chip} bg-gray-100 font-normal text-gray-500`}>{__('Revoked', 'digispot-ai')}</span>}
            {paused && <span className={`${chip} bg-amber-50 text-amber-700`}>{held ? __('Held: new network', 'digispot-ai') : __('Paused', 'digispot-ai')}</span>}
          </div>
          <div className="mt-0.5 flex flex-wrap items-center gap-x-1.5 text-xs text-gray-500">
            {agent?.ip && (
              <>
                <button
                  type="button"
                  className="inline-flex shrink-0 items-center gap-1 font-mono text-brand-700 hover:underline"
                  onClick={() => onOpenIp(agent.ip, !!agent.ip_masked)}
                  title={__('Where is this IP from? Open details and block options', 'digispot-ai')}
                >
                  <Globe size={11} />
                  {agent.ip}
                </button>
                <span aria-hidden>·</span>
              </>
            )}
            {agent?.client && (
              <>
                <span className="max-w-[160px] truncate" title={sprintf(_x('Client: %s (self-reported)', '%s: MCP client name and version', 'digispot-ai'), agent.client)}>
                  {agent.client}
                </span>
                <span aria-hidden>·</span>
              </>
            )}
            <span>{meta.join(' · ')}</span>
          </div>
        </div>
        {!revoked && (
          <div className="flex shrink-0 flex-wrap items-center gap-1.5">
            {level && (
              <div className="w-44">
                <AppSelect size="sm" aria-label={__('It may', 'digispot-ai')} value={level} disabled={busy} onChange={(v) => changeLevel(v as McpAppLevel)} contentClassName="w-80" options={appLevelOptions()} />
              </div>
            )}
            {app && app.user_id > 0 && (
              <div className="w-36">
                <AppSelect
                  size="sm"
                  aria-label={__('Account access', 'digispot-ai')}
                  value={access}
                  disabled={busy}
                  onChange={(v) => changeAccess(v as McpAgentAccess)}
                  contentClassName="w-72"
                  options={[
                    { value: 'seo', label: accessLabel('seo'), hint: __('Can update page titles, descriptions, content and links. Cannot manage redirects or Digispot site settings.', 'digispot-ai') },
                    { value: 'admin', label: accessLabel('admin'), hint: __('Also redirects, sitemap and Digispot settings. Still under your guardrails and approvals.', 'digispot-ai') },
                  ]}
                />
              </div>
            )}
            <Button variant="outline" size="sm" className="h-8" disabled={busy} onClick={togglePause}>
              {paused ? <Play /> : <Pause />}
              {paused ? __('Resume', 'digispot-ai') : __('Pause', 'digispot-ai')}
            </Button>
            {uuid && (
              <Button variant="outline" size="sm" disabled={busy} onClick={revoke} onBlur={() => setConfirm(false)} className={confirm ? 'h-8 border-red-400 text-red-700' : 'h-8'}>
                <Ban />
                {confirm ? __('Click again to revoke', 'digispot-ai') : __('Revoke', 'digispot-ai')}
              </Button>
            )}
          </div>
        )}
      </div>
      {held && (
        <div className="mt-1.5 flex flex-wrap items-center gap-2 rounded border border-amber-200 bg-amber-50 px-2 py-1 text-xs text-amber-800">
          <AlertTriangle size={12} className="shrink-0" />
          {sprintf(
            _x('Called from %1$s, a network it never used, %2$s. Resume if you recognise it; otherwise revoke it or block the address.', '%1$s: network address, %2$s: relative time', 'digispot-ai'),
            held.net,
            timeAgo(new Date(held.at * 1000).toISOString()),
          )}
          <button type="button" className="font-medium underline" onClick={() => onOpenIp(held.ip || held.net, !held.ip || held.ip === held.net)}>
            {__('Where is it from?', 'digispot-ai')}
          </button>
        </div>
      )}
      {error && <div className="mt-1 text-xs text-red-600">{error}</div>}
    </li>
  );
}

/**
 * Apps connected by sign-in or token, agents (one per application password or sign-in)
 * and the MCP call log. `section` picks which half the card shows: Activity's
 * Connections and Call log sub-views each mount one.
 */
export function AgentActivity({ refreshKey, section }: { refreshKey: number; section: 'connections' | 'calls' }) {
  const [data, setData] = useState<McpActivity | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);
  // Revoked credentials are history, not connections: folded away so live rows stand out.
  const [showRevoked, setShowRevoked] = useState(false);

  const load = useCallback(() => {
    setLoading(true);
    setError(null);
    getMcpActivity(50)
      .then(setData)
      .catch((e: unknown) => setError(e instanceof Error ? e.message : __('Something went wrong.', 'digispot-ai')))
      .finally(() => setLoading(false));
  }, []);

  useEffect(load, [load, refreshKey]);

  const [exporting, setExporting] = useState(false);
  const download = async () => {
    setExporting(true);
    setError(null);
    try {
      const { filename, csv } = await exportMcpActivity();
      const a = document.createElement('a');
      a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
      a.download = filename;
      a.click();
      window.setTimeout(() => URL.revokeObjectURL(a.href), 1000);
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Something went wrong.', 'digispot-ai'));
    } finally {
      setExporting(false);
    }
  };

  const adminAgent = data?.agents.some((a) => a.is_admin && !a.revoked);
  const revokedAgents = data?.agents.filter((a) => a.revoked) ?? [];
  // One row per connection: a sign-in or API token joined to its activity (same uuid),
  // then credentials with activity but no grant (application passwords, signed-in sessions).
  const connections = useMemo(() => {
    const live = data?.agents.filter((a) => !a.revoked) ?? [];
    const byKey = new Map(live.map((a) => [a.key, a]));
    const rows: Array<{ app?: McpOAuthApp; agent?: McpAgent; at: number }> = (data?.apps ?? []).map((app) => {
      const agent = byKey.get(app.grant_id.toLowerCase());
      byKey.delete(app.grant_id.toLowerCase());
      return { app, agent, at: new Date(agent?.last_seen ?? app.last_used ?? app.created_at).getTime() };
    });
    for (const agent of byKey.values()) rows.push({ agent, at: new Date(agent.last_seen).getTime() });
    return rows.sort((x, y) => y.at - x.at);
  }, [data]);
  const calls = section === 'calls';
  const [panel, setPanel] = useState<{ ip: string; masked: boolean } | null>(null);
  const [blockVersion, setBlockVersion] = useState(0);
  const openIp = (ip: string, masked: boolean) => setPanel({ ip, masked });

  return (
    <Card>
      <CardContent className="space-y-4 p-4">
        <div className="flex items-center justify-between gap-2">
          <h2 className="flex items-center gap-1.5 text-base font-semibold text-gray-900">
            {calls ? __('Call log', 'digispot-ai') : __('Connections', 'digispot-ai')}
            <InfoTooltip
              content={
                calls
                  ? __('Every MCP request, newest first: who called, which tool, and whether a guardrail blocked it.', 'digispot-ai')
                  : __('Every app and agent that can reach this site, one row each: what it may do, where it calls from, Pause (stops it, keeps the credential) and Revoke (deletes the credential). Click an IP to see who owns it and block it.', 'digispot-ai')
              }
            />
          </h2>
          <div className="flex gap-1">
            {calls && (data?.calls.length ?? 0) > 0 && (
              <Button variant="ghost" size="sm" onClick={download} disabled={exporting} aria-label={__('Download CSV', 'digispot-ai')}>
                <Download />
                <span className="hidden sm:inline">{__('Download CSV', 'digispot-ai')}</span>
              </Button>
            )}
            <Button variant="ghost" size="sm" onClick={load} disabled={loading}>
              <RefreshCw className={loading ? 'animate-spin' : ''} />
              <span className="hidden sm:inline">{__('Refresh', 'digispot-ai')}</span>
            </Button>
          </div>
        </div>

        {error && <AppNotice variant="error" message={error} action={{ label: __('Try again', 'digispot-ai'), onClick: load }} />}

        {data && !calls && (
          <>
            {adminAgent && (
              <div className="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 p-2.5 text-xs text-amber-800">
                <AlertTriangle size={14} className="mt-0.5 shrink-0" />
                <span className="inline-flex flex-wrap items-center gap-1.5">
                  {__('An agent is connected as an administrator. Prefer a dedicated agent account you can revoke on its own.', 'digispot-ai')}
                  <InfoTooltip content={__('It can only use what you share here, but its password could also be used for anything else an administrator can do over the REST API.', 'digispot-ai')} />
                  <Link to="/ai-agent" className="font-medium underline">
                    {__('Create a dedicated agent account', 'digispot-ai')}
                  </Link>
                </span>
              </div>
            )}

            <section>
              {connections.length === 0 ? (
                <p className="text-xs text-gray-500">
                  {revokedAgents.length ? __('No live connection. Every credential so far has been revoked.', 'digispot-ai') : __('Nothing connected yet. Apps and agents appear here once you approve them or they make their first call.', 'digispot-ai')}
                </p>
              ) : (
                <ul className="divide-y divide-gray-100 rounded-md border border-gray-200">
                  {connections.map((c) => (
                    <ConnectionRow key={c.app ? c.app.grant_id : `${c.agent!.user_id}:${c.agent!.app_uuid}`} app={c.app} agent={c.agent} onChanged={load} onOpenIp={openIp} />
                  ))}
                </ul>
              )}
              {revokedAgents.length > 0 && (
                <div className="mt-2">
                  <button type="button" className="text-xs font-medium text-gray-600 hover:text-brand-600" onClick={() => setShowRevoked(!showRevoked)}>
                    {showRevoked
                      ? __('Hide revoked', 'digispot-ai')
                      : sprintf(_nx('Show %d revoked', 'Show %d revoked', revokedAgents.length, '%d: number of revoked agents', 'digispot-ai'), revokedAgents.length)}
                  </button>
                  {showRevoked && (
                    <ul className="mt-1.5 divide-y divide-gray-100 rounded-md border border-gray-200 opacity-75">
                      {revokedAgents.map((a) => (
                        <ConnectionRow key={`${a.user_id}:${a.app_uuid}`} agent={a} onChanged={load} onOpenIp={openIp} />
                      ))}
                    </ul>
                  )}
                </div>
              )}
            </section>

            <BlockedIpsCard source="agent" refreshKey={blockVersion} onOpenIp={(ip) => openIp(ip, false)} onChanged={() => setBlockVersion((v) => v + 1)} />
          </>
        )}

        {data && calls && (
          <>
            <section>
              {data.calls.length === 0 ? (
                <p className="text-xs text-gray-500">{__('No MCP calls yet.', 'digispot-ai')}</p>
              ) : (
                <div className="max-h-80 overflow-auto rounded-md border border-gray-200">
                  <table className="w-full text-left text-xs">
                    <thead className="sticky top-0 bg-gray-50 text-gray-500">
                      <tr>
                        <th className="px-2.5 py-1.5 font-medium">{__('When', 'digispot-ai')}</th>
                        <th className="px-2.5 py-1.5 font-medium">{__('Agent', 'digispot-ai')}</th>
                        <th className="px-2.5 py-1.5 font-medium">{__('Request', 'digispot-ai')}</th>
                        <th className="px-2.5 py-1.5 font-medium">{__('Result', 'digispot-ai')}</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-gray-100">
                      {data.calls.map((c) => (
                        <tr key={c.id}>
                          <td className="whitespace-nowrap px-2.5 py-1.5 text-gray-500" title={new Date(c.created_at).toLocaleString()}>{timeAgo(c.created_at)}</td>
                          <td className="px-2.5 py-1.5 text-gray-800">{c.app_name || c.user}</td>
                          <td className="px-2.5 py-1.5">
                            <code className="font-mono text-3xs text-gray-800">{c.tool || c.rpc_method}</code>
                            {c.session_id && (
                              <span
                                className="ml-1.5 font-mono text-3xs text-gray-400"
                                title={sprintf(_x('Session %s', '%s: MCP session id', 'digispot-ai'), c.session_id)}
                              >
                                {c.session_id.slice(0, 8)}
                              </span>
                            )}
                          </td>
                          <td className="whitespace-nowrap px-2.5 py-1.5">
                            {c.blocked ? (
                              <span className="inline-flex items-center gap-1 text-amber-700"><Ban size={12} /> {c.status === 403 ? __('Blocked (access off)', 'digispot-ai') : __('Blocked by a guardrail', 'digispot-ai')}</span>
                            ) : c.status < 400 ? (
                              <span className="inline-flex items-center gap-1 text-green-700"><CheckCircle2 size={12} /> {/* translators: %d: duration in milliseconds */ sprintf(__('OK · %d ms', 'digispot-ai'), c.duration_ms)}</span>
                            ) : (
                              <span className="inline-flex items-center gap-1 text-red-700"><XCircle size={12} /> {/* translators: %d: HTTP status code */ sprintf(__('Error %d', 'digispot-ai'), c.status)}</span>
                            )}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
              <p className="mt-1 text-3xs text-gray-500">
                {/* translators: %d: number of days */ sprintf(_n('Kept for %d day.', 'Kept for %d days.', data.retention_days, 'digispot-ai'), data.retention_days)}
              </p>
            </section>
          </>
        )}
        <IpInsightPanel ip={panel?.ip ?? null} masked={panel?.masked} source="agent" onClose={() => setPanel(null)} onChanged={() => setBlockVersion((v) => v + 1)} />
      </CardContent>
    </Card>
  );
}
