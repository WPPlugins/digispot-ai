import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { __, sprintf } from '@wordpress/i18n';
import { Bot, ExternalLink, Trash2 } from 'lucide-react';
import { Button } from '../ui/button';
import AppNotice from '../ui/app-notice';
import { AppSelect } from '../ui/app-select';
import { deleteMcpAgentUser, getMcpAgentAccounts, setMcpAgentAccess, type McpAgentAccess, type McpAgentAccountRow } from '../../api/mcpApi';

const accessLabel = (a: McpAgentAccess) => (a === 'admin' ? __('Full access', 'digispot-ai') : __('SEO auditor', 'digispot-ai'));

/** Team access: every AI agent account, with its access, apps, last use, and delete. */
export function AgentAccountsTable({ onChanged }: { onChanged?: () => void }) {
  const [accounts, setAccounts] = useState<McpAgentAccountRow[] | null>(null);
  const [busy, setBusy] = useState<number | null>(null);
  const [confirm, setConfirm] = useState<number | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    getMcpAgentAccounts()
      .then((r) => setAccounts(r.accounts))
      .catch((e: unknown) => setError(e instanceof Error ? e.message : __('Could not load the AI agent accounts.', 'digispot-ai')));
  }, []);

  const act = async (id: number, fn: () => Promise<{ accounts: McpAgentAccountRow[] }>) => {
    setBusy(id);
    setError('');
    try {
      setAccounts((await fn()).accounts);
      onChanged?.();
    } catch (e) {
      setError(e instanceof Error ? e.message : __('The change could not be saved.', 'digispot-ai'));
    } finally {
      setBusy(null);
      setConfirm(null);
    }
  };

  return (
    <div className="bg-white border border-gray-200 rounded-card shadow-card">
      <div className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-3">
        <div>
          <h2 className="flex items-center gap-1.5 text-sm font-semibold text-gray-900">
            <Bot size={15} />
            {__('AI agent accounts', 'digispot-ai')}
          </h2>
          <p className="text-xs text-gray-500">
            {__('Accounts made for Claude, Cursor and other AI apps. Change SEO auditor ↔ Full access in the list (needed for redirects). They only change the site through agent tools, under your guardrails.', 'digispot-ai')}
          </p>
        </div>
        <Link to="/ai-agent" className="text-xs font-medium text-brand-600 hover:underline">
          {__('Connect a new AI app', 'digispot-ai')}
        </Link>
      </div>
      {error && <AppNotice className="m-3" variant="error" message={error} onDismiss={() => setError('')} />}
      {accounts === null ? (
        <p className="px-4 py-3 text-xs text-gray-500">{__('Loading…', 'digispot-ai')}</p>
      ) : accounts.length === 0 ? (
        <p className="px-4 py-3 text-xs text-gray-500">{__('No AI agent accounts yet.', 'digispot-ai')}</p>
      ) : (
        <ul className="divide-y divide-gray-100">
          {accounts.map((a) => {
            const used = a.passwords.map((p) => p.last_used).filter(Boolean).sort().pop();
            const apps = a.passwords.map((p) => p.name).join(', ');
            return (
              <li key={a.user_id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-2.5">
                <div className="min-w-0">
                  <div className="flex items-center gap-1.5">
                    <span className="font-mono text-xs text-gray-900">{a.username}</span>
                    <a href={a.edit_url} target="_blank" rel="noreferrer" className="text-gray-400 hover:text-brand-600" aria-label={__('Open the WordPress user', 'digispot-ai')}>
                      <ExternalLink size={11} />
                    </a>
                  </div>
                  <div className="text-2xs text-gray-500">
                    {[
                      /* translators: %s: app names, e.g. "Cursor, Claude" */
                      apps ? sprintf(__('Apps: %s', 'digispot-ai'), apps) : __('No password', 'digispot-ai'),
                      /* translators: %s: date and time */
                      sprintf(__('last used %s', 'digispot-ai'), used ? new Date(used).toLocaleString() : __('never', 'digispot-ai')),
                    ].join(' · ')}
                  </div>
                </div>
                <div className="flex items-center gap-2">
                  <AppSelect
                    size="sm"
                    className="w-36"
                    aria-label={__('What it may do', 'digispot-ai')}
                    value={a.access}
                    disabled={busy !== null}
                    onChange={(v) => act(a.user_id, () => setMcpAgentAccess(a.user_id, v as McpAgentAccess))}
                    options={(['seo', 'admin'] as McpAgentAccess[]).map((v) => ({ value: v, label: accessLabel(v) }))}
                  />
                  <Link to="/ai-agent" className="text-xs text-brand-600 hover:underline">
                    {__('Activity', 'digispot-ai')}
                  </Link>
                  <Button
                    size="sm"
                    variant="outline"
                    disabled={busy !== null}
                    onBlur={() => setConfirm(null)}
                    onClick={() => (confirm === a.user_id ? act(a.user_id, () => deleteMcpAgentUser(a.user_id)) : setConfirm(a.user_id))}
                    className={confirm === a.user_id ? 'border-red-400 text-red-700' : ''}
                  >
                    <Trash2 />
                    {confirm === a.user_id ? __('Click again to delete', 'digispot-ai') : __('Delete', 'digispot-ai')}
                  </Button>
                </div>
              </li>
            );
          })}
        </ul>
      )}
    </div>
  );
}
