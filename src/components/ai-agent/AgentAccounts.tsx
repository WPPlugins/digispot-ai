import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { ExternalLink, ShieldCheck, Sparkles, Trash2, UserPlus } from 'lucide-react';
import { Button } from '../ui/button';
import AppNotice from '../ui/app-notice';
import { AppSelect } from '../ui/app-select';
import {
  createMcpAgentUser,
  deleteMcpAgentUser,
  newMcpAgentPassword,
  setMcpAgentAccess,
  type McpAgentAccess,
  type McpAgentAccount,
  type McpAgentAccountRow,
} from '../../api/mcpApi';

const ACCESS: { id: McpAgentAccess; label: string; hint: string }[] = [
  {
    id: 'seo',
    label: __('SEO auditor (recommended)', 'digispot-ai'),
    hint: __('Page SEO and content through Digispot tools, under your approvals. Cannot manage redirects or Digispot site settings.', 'digispot-ai'),
  },
  {
    id: 'admin',
    label: __('Full access', 'digispot-ai'),
    hint: __('Also redirects, sitemap and Digispot settings. Still limited to Digispot AI agent tools under your guardrails and approvals.', 'digispot-ai'),
  },
];

const accessLabel = (a: McpAgentAccess) => (a === 'admin' ? __('Full access', 'digispot-ai') : __('SEO auditor', 'digispot-ai'));

/**
 * Step 2 of connecting: pick an existing agent account or create one, then one
 * button issues a fresh application password so the setup can be shown whole.
 */
export function AgentAccounts({
  accounts,
  selectedId,
  appLabel,
  onSelect,
  onFresh,
  onAccounts,
}: {
  accounts: McpAgentAccountRow[];
  selectedId: number | null;
  /** The AI app being connected; also names the password, so it shows under Connected agents. */
  appLabel: string;
  onSelect: (id: number) => void;
  onFresh: (account: McpAgentAccount) => void;
  onAccounts: (accounts?: McpAgentAccountRow[]) => void;
}) {
  const [creating, setCreating] = useState(accounts.length === 0);
  const [access, setAccess] = useState<McpAgentAccess>('seo');
  const [busy, setBusy] = useState(false);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [error, setError] = useState<{ code: string; message: string } | null>(null);
  const selected = accounts.find((a) => a.user_id === selectedId) ?? null;
  const showCreate = creating || accounts.length === 0;

  const run = async (fn: () => Promise<{ account: McpAgentAccount | null; code: string; message: string }>) => {
    setBusy(true);
    setError(null);
    try {
      const r = await fn();
      if (r.account) {
        onFresh(r.account);
        setCreating(false);
        onAccounts();
      } else setError({ code: r.code, message: r.message || __('Something went wrong. Try again.', 'digispot-ai') });
    } catch (e) {
      setError({ code: '', message: e instanceof Error ? e.message : __('Something went wrong. Try again.', 'digispot-ai') });
    } finally {
      setBusy(false);
    }
  };

  const remove = async () => {
    if (!selected) return;
    if (!confirmDelete) {
      setConfirmDelete(true);
      return;
    }
    setBusy(true);
    setError(null);
    try {
      const r = await deleteMcpAgentUser(selected.user_id);
      onAccounts(r.accounts);
      if (r.accounts[0]) onSelect(r.accounts[0].user_id);
    } catch (e) {
      setError({ code: '', message: e instanceof Error ? e.message : __('The account could not be deleted.', 'digispot-ai') });
    } finally {
      setBusy(false);
      setConfirmDelete(false);
    }
  };

  const changeAccess = async (next: McpAgentAccess) => {
    if (!selected) return;
    setBusy(true);
    setError(null);
    try {
      onAccounts((await setMcpAgentAccess(selected.user_id, next)).accounts);
    } catch (e) {
      setError({ code: '', message: e instanceof Error ? e.message : __('Could not change the access.', 'digispot-ai') });
    } finally {
      setBusy(false);
    }
  };

  /* translators: %s: AI app name, e.g. Cursor */
  const getLabel = sprintf(__('Get my %s setup', 'digispot-ai'), appLabel);

  return (
    <div id="digispot-agent-account" className="space-y-3">
      {showCreate ? (
        <div className="space-y-2">
          <p className="text-xs text-gray-600">{__('We create a separate WordPress user for the AI, so you can switch it off any time without touching your own login. What may it do?', 'digispot-ai')}</p>
          {ACCESS.map((a) => (
            <label key={a.id} className={`flex cursor-pointer items-start gap-2 rounded-md border p-2.5 ${access === a.id ? 'border-brand-300 bg-brand-50/60' : 'border-gray-200'}`}>
              <input type="radio" name="digispot-agent-access" className="mt-0.5" checked={access === a.id} onChange={() => setAccess(a.id)} />
              <span>
                <span className="flex items-center gap-1 text-sm font-medium text-gray-900">
                  {a.id === 'admin' && <ShieldCheck size={13} className="text-amber-600" />}
                  {a.label}
                </span>
                <span className="block text-xs text-gray-500">{a.hint}</span>
              </span>
            </label>
          ))}
          <div className="flex flex-wrap items-center gap-2 pt-1">
            <Button onClick={() => run(() => createMcpAgentUser(appLabel, access))} disabled={busy}>
              <Sparkles />
              {getLabel}
            </Button>
            {accounts.length > 0 && (
              <Button variant="ghost" size="sm" onClick={() => setCreating(false)}>
                {__('Use an existing account', 'digispot-ai')}
              </Button>
            )}
          </div>
        </div>
      ) : (
        <div className="space-y-2">
          <div className="grid gap-3 sm:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
            <div>
              <span id="digispot-agent-account-label" className="mb-1 block text-xs font-medium text-gray-700">
                {__('Account', 'digispot-ai')}
              </span>
              <AppSelect
                aria-labelledby="digispot-agent-account-label"
                value={String(selectedId ?? '')}
                onChange={(v) => onSelect(Number(v))}
                options={accounts.map((a) => ({
                  value: String(a.user_id),
                  label: (
                    <span className="inline-flex items-center gap-2">
                      <span className="font-mono">{a.username}</span>
                      <span className={`rounded-full px-1.5 py-px text-2xs font-medium ${a.access === 'admin' ? 'bg-amber-50 text-amber-700' : 'bg-gray-100 text-gray-600'}`}>
                        {accessLabel(a.access)}
                      </span>
                    </span>
                  ),
                }))}
              />
            </div>
            {selected && (
              <div>
                <span id="digispot-agent-access-label" className="mb-1 block text-xs font-medium text-gray-700">
                  {__('What it may do', 'digispot-ai')}
                </span>
                <AppSelect
                  aria-labelledby="digispot-agent-access-label"
                  value={selected.access}
                  disabled={busy}
                  onChange={(v) => changeAccess(v as McpAgentAccess)}
                  contentClassName="w-80"
                  options={ACCESS.map((a) => ({ value: a.id, label: accessLabel(a.id), hint: a.hint }))}
                />
              </div>
            )}
          </div>
          {selected && (
            <div className="space-y-1">
              <p className="text-3xs text-gray-500">
                {__('Change Account access here (SEO auditor ↔ Full access). That is how you allow redirects — you do not need to edit the WordPress user.', 'digispot-ai')}
              </p>
              <div className="flex flex-wrap items-center gap-3 text-xs">
                <a href={selected.edit_url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-gray-500 hover:text-brand-600">
                  <ExternalLink size={12} />
                  {__('Open in WordPress Users', 'digispot-ai')}
                </a>
                <button
                  type="button"
                  disabled={busy}
                  onBlur={() => setConfirmDelete(false)}
                  onClick={remove}
                  className={`inline-flex items-center gap-1 ${confirmDelete ? 'font-medium text-red-700' : 'text-gray-500 hover:text-red-700'}`}
                >
                  <Trash2 size={12} />
                  {confirmDelete ? __('Click again to delete this account', 'digispot-ai') : __('Delete account', 'digispot-ai')}
                </button>
              </div>
            </div>
          )}
          <div className="flex flex-wrap items-center gap-2">
            <Button onClick={() => selected && run(() => newMcpAgentPassword(selected.user_id, appLabel))} disabled={busy || !selected}>
              <Sparkles />
              {getLabel}
            </Button>
            <Button variant="ghost" size="sm" onClick={() => setCreating(true)}>
              <UserPlus />
              {__('New account', 'digispot-ai')}
            </Button>
          </div>
        </div>
      )}

      {error && <AppNotice variant={error.code === 'app_passwords_off' ? 'warning' : 'error'} message={error.message} onDismiss={() => setError(null)} />}
    </div>
  );
}
