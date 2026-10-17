import { useCallback, useEffect, useState } from 'react';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { AlertTriangle, Ban, CheckCircle2, Download, Pause, Play, RefreshCw, XCircle } from 'lucide-react';
import { Card, CardContent } from '../ui/card';
import { Button } from '../ui/button';
import AppNotice from '../ui/app-notice';
import { InfoTooltip } from '../ui/info-tooltip';
import { AppSelect } from '../ui/app-select';
import { timeAgo } from '../../lib/time';
import {
  exportMcpActivity,
  getMcpActivity,
  pauseMcpAgent,
  revokeMcpAgent,
  setMcpAgentAccess,
  type McpActivity,
  type McpAgent,
  type McpAgentAccess,
  type McpOAuthApp,
} from '../../api/mcpApi';

const ACTIVE_MS = 5 * 60 * 1000;

const accessLabel = (a: McpAgentAccess) => (a === 'admin' ? __('Full access', 'digispot-ai') : __('SEO auditor', 'digispot-ai'));

/** An app connected with one-URL sign-in: what it may do, until when, and Revoke. */
function AppRow({ app, onRevoked }: { app: McpOAuthApp; onRevoked: () => void }) {
  const [confirm, setConfirm] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [access, setAccess] = useState<McpAgentAccess>(app.access === 'admin' ? 'admin' : 'seo');

  useEffect(() => {
    setAccess(app.access === 'admin' ? 'admin' : 'seo');
  }, [app.access, app.grant_id]);

  const revoke = async () => {
    if (!confirm) {
      setConfirm(true);
      return;
    }
    setBusy(true);
    setError(null);
    try {
      await revokeMcpAgent(app.grant_id, app.user_id);
      onRevoked();
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Could not revoke.', 'digispot-ai'));
      setBusy(false);
      setConfirm(false);
    }
  };

  const changeAccess = async (next: McpAgentAccess) => {
    if (!app.user_id || next === access) return;
    setBusy(true);
    setError(null);
    try {
      await setMcpAgentAccess(app.user_id, next);
      setAccess(next);
      onRevoked();
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Could not change the access.', 'digispot-ai'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <li className="flex flex-wrap items-start justify-between gap-2 px-3 py-2.5">
      <div className="min-w-0">
        <div className="flex flex-wrap items-center gap-2">
          <span className="font-medium text-gray-900">{app.app_name}</span>
          <span className="text-xs text-gray-500">
            {/* translators: %s: agent account name */}
            {sprintf(__('as %s', 'digispot-ai'), app.user)}
          </span>
          <span className="rounded bg-brand-50 px-1.5 py-0.5 text-3xs font-medium text-brand-700">
            {app.kind === 'token' ? __('API token', 'digispot-ai') : __('Signed in', 'digispot-ai')}
          </span>
          <span className={`rounded px-1.5 py-0.5 text-3xs font-medium ${app.write ? 'bg-amber-50 text-amber-700' : 'bg-gray-100 text-gray-600'}`}>
            {app.write ? __('Read + SEO changes', 'digispot-ai') : __('Read only', 'digispot-ai')}
          </span>
          <InfoTooltip
            content={
              app.kind === 'token'
                ? __('An API token you created on the Connect tab. Revoking it stops every app that uses it at once.', 'digispot-ai')
                : __('An app you approved through its sign-in page. Revoking it signs the app out; it can only reconnect if you approve it again.', 'digispot-ai')
            }
          />
        </div>
        <div className="mt-0.5 text-xs text-gray-500">
          {[
            app.expires_at
              ? /* translators: %s: date */ sprintf(__('until %s', 'digispot-ai'), new Date(app.expires_at).toLocaleDateString())
              : __('until you revoke it', 'digispot-ai'),
            /* translators: %s: relative time, e.g. "5 minutes ago" */
            sprintf(__('approved %s', 'digispot-ai'), timeAgo(app.created_at)),
            app.last_used
              ? /* translators: %s: relative time */ sprintf(__('last used %s', 'digispot-ai'), timeAgo(app.last_used))
              : __('not used yet', 'digispot-ai'),
          ].join(' · ')}
        </div>
        {error && <div className="mt-1 text-xs text-red-600">{error}</div>}
      </div>
      <div className="flex flex-wrap items-center gap-2">
        {app.user_id > 0 && (
          <div className="w-40">
            <AppSelect
              size="sm"
              aria-label={__('Account access', 'digispot-ai')}
              value={access}
              disabled={busy}
              onChange={(v) => changeAccess(v as McpAgentAccess)}
              contentClassName="w-72"
              options={[
                {
                  value: 'seo',
                  label: accessLabel('seo'),
                  hint: __('Can update page titles, descriptions, content and links. Cannot manage redirects or Digispot site settings.', 'digispot-ai'),
                },
                {
                  value: 'admin',
                  label: accessLabel('admin'),
                  hint: __('Also redirects, sitemap and Digispot settings. Still under your guardrails and approvals.', 'digispot-ai'),
                },
              ]}
            />
          </div>
        )}
        <Button variant="outline" size="sm" disabled={busy} onClick={revoke} onBlur={() => setConfirm(false)} className={confirm ? 'border-red-400 text-red-700' : ''}>
          <Ban />
          {confirm ? __('Click again to revoke', 'digispot-ai') : __('Revoke', 'digispot-ai')}
        </Button>
      </div>
    </li>
  );
}

function AgentRow({ agent, onRevoked }: { agent: McpAgent; onRevoked: () => void }) {
  const [confirm, setConfirm] = useState(false);
  const [paused, setPaused] = useState(agent.paused);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const active = Date.now() - new Date(agent.last_seen).getTime() < ACTIVE_MS;

  const revoke = async () => {
    if (!confirm) {
      setConfirm(true);
      return;
    }
    setBusy(true);
    setError(null);
    try {
      await revokeMcpAgent(agent.app_uuid, agent.user_id);
      onRevoked();
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Could not revoke.', 'digispot-ai'));
      setBusy(false);
      setConfirm(false);
    }
  };

  const togglePause = async () => {
    setBusy(true);
    setError(null);
    try {
      setPaused((await pauseMcpAgent(agent.key, !paused)).paused);
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Something went wrong.', 'digispot-ai'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <li className="flex flex-wrap items-start justify-between gap-2 px-3 py-2.5">
      <div className="min-w-0">
        <div className="flex flex-wrap items-center gap-2">
          <span className={`h-2 w-2 shrink-0 rounded-full ${active ? 'bg-green-500' : 'bg-gray-300'}`} title={active ? __('Active in the last 5 minutes', 'digispot-ai') : ''} />
          <span className="font-medium text-gray-900">{agent.app_name || __('Signed-in session', 'digispot-ai')}</span>
          <span className="text-xs text-gray-500">
            {/* translators: %s: WordPress username */}
            {sprintf(__('as %s', 'digispot-ai'), agent.user)}
            {agent.roles.length > 0 && ` · ${agent.roles.join(', ')}`}
          </span>
          {agent.is_admin && (
            <span className="rounded bg-amber-50 px-1.5 py-0.5 text-3xs font-medium text-amber-700">{__('Full access', 'digispot-ai')}</span>
          )}
          {agent.revoked && <span className="rounded bg-gray-100 px-1.5 py-0.5 text-3xs text-gray-500">{__('Revoked', 'digispot-ai')}</span>}
          {paused && <span className="rounded bg-amber-50 px-1.5 py-0.5 text-3xs font-medium text-amber-700">{__('Paused', 'digispot-ai')}</span>}
        </div>
        <div className="mt-0.5 text-xs text-gray-500">
          {[
            /* translators: %s: MCP client name and version */
            agent.client && sprintf(__('Client: %s (self-reported)', 'digispot-ai'), agent.client),
            /* translators: %s: IP address */
            agent.ip && sprintf(__('IP %s', 'digispot-ai'), agent.ip),
            /* translators: %d: number of calls */
            sprintf(_n('%d call', '%d calls', agent.calls, 'digispot-ai'), agent.calls),
            /* translators: %d: number of blocked calls */
            agent.blocked > 0 && sprintf(_n('%d blocked', '%d blocked', agent.blocked, 'digispot-ai'), agent.blocked),
            /* translators: %d: number of changes made today */
            agent.writes.day > 0 && sprintf(_n('%d change today', '%d changes today', agent.writes.day, 'digispot-ai'), agent.writes.day),
            /* translators: %s: relative time, e.g. "5 minutes ago" */
            sprintf(__('last seen %s', 'digispot-ai'), timeAgo(agent.last_seen)),
          ]
            .filter(Boolean)
            .join(' · ')}
        </div>
        {error && <div className="mt-1 text-xs text-red-600">{error}</div>}
      </div>
      <div className="flex shrink-0 gap-1.5">
        {!agent.revoked && (
          <Button variant="outline" size="sm" disabled={busy} onClick={togglePause}>
            {paused ? <Play /> : <Pause />}
            {paused ? __('Resume', 'digispot-ai') : __('Pause', 'digispot-ai')}
          </Button>
        )}
        {agent.app_uuid && !agent.revoked && (
          <Button variant="outline" size="sm" disabled={busy} onClick={revoke} onBlur={() => setConfirm(false)} className={confirm ? 'border-red-400 text-red-700' : ''}>
            <Ban />
            {confirm ? __('Click again to revoke', 'digispot-ai') : __('Revoke', 'digispot-ai')}
          </Button>
        )}
      </div>
    </li>
  );
}

/** Apps connected by sign-in, agents (one per application password or sign-in) and the MCP call log. */
export function AgentActivity({ refreshKey }: { refreshKey: number }) {
  const [data, setData] = useState<McpActivity | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);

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

  return (
    <Card>
      <CardContent className="space-y-4 p-4">
        <div className="flex items-center justify-between gap-2">
          <h2 className="text-base font-semibold text-gray-900">{__('Connected agents & activity', 'digispot-ai')}</h2>
          <div className="flex gap-1">
            {(data?.calls.length ?? 0) > 0 && (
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

        {data && (
          <>
            {adminAgent && (
              <div className="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 p-2.5 text-xs text-amber-800">
                <AlertTriangle size={14} className="mt-0.5 shrink-0" />
                <span>
                  {__('An agent is connected as an administrator. It can only use what you share here, but its password could also be used for anything else an administrator can do over the REST API. Prefer a dedicated account you can revoke on its own.', 'digispot-ai')}{' '}
                  <button
                    type="button"
                    onClick={() => document.getElementById('digispot-agent-account')?.scrollIntoView({ behavior: 'smooth', block: 'center' })}
                    className="font-medium underline"
                  >
                    {__('Create a dedicated agent account', 'digispot-ai')}
                  </button>
                </span>
              </div>
            )}

            {(data.apps?.length ?? 0) > 0 && (
              <section>
                <h3 className="mb-1.5 flex items-center gap-1.5 text-sm font-medium text-gray-900">
                  {__('Connected apps', 'digispot-ai')}
                  <InfoTooltip content={__('Apps connected with one-URL sign-in or an API token. They appear here as soon as they are approved or created; their calls show under Agents and Recent calls.', 'digispot-ai')} />
                </h3>
                <ul className="divide-y divide-gray-100 rounded-md border border-gray-200">
                  {data.apps?.map((app) => (
                    <AppRow key={app.grant_id} app={app} onRevoked={load} />
                  ))}
                </ul>
              </section>
            )}

            <section>
              <h3 className="mb-1.5 text-sm font-medium text-gray-900">{__('Agents', 'digispot-ai')}</h3>
              {data.agents.length === 0 ? (
                <p className="text-xs text-gray-500">{__('No agent has connected yet. Agents appear here after their first call.', 'digispot-ai')}</p>
              ) : (
                <ul className="divide-y divide-gray-100 rounded-md border border-gray-200">
                  {data.agents.map((a) => (
                    <AgentRow key={`${a.user_id}:${a.app_uuid}`} agent={a} onRevoked={load} />
                  ))}
                </ul>
              )}
            </section>

            <section>
              <h3 className="mb-1.5 text-sm font-medium text-gray-900">{__('Recent calls', 'digispot-ai')}</h3>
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
      </CardContent>
    </Card>
  );
}
