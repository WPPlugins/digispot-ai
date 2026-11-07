import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { CheckCircle2, KeyRound } from 'lucide-react';
import { Button } from '../ui/button';
import AppNotice from '../ui/app-notice';
import { InfoTooltip } from '../ui/info-tooltip';
import { CopyBlock } from './CopyBlock';
import { apiTokenSnippets } from './connectConfig';
import { appLevelOptions } from './AgentActivity';
import { createMcpApiToken, type McpAgentAccess, type McpApiTokenResult, type McpAppLevel } from '../../api/mcpApi';

const LIFETIMES: { value: number; label: string }[] = [
  { value: 86400, label: __('1 day', 'digispot-ai') },
  { value: 2592000, label: __('30 days', 'digispot-ai') },
  { value: 0, label: __('Until I revoke it', 'digispot-ai') },
];

/**
 * API tokens for apps that cannot open a browser to sign in: the OpenAI API
 * (Responses / Agents SDK), n8n, Zapier, scripts and CI. The token is shown
 * once; it runs as an AI agent account under the same guardrails and is listed
 * (and revoked) under Activity → Connections.
 */
export function ApiTokenSetup({ url, defaultLevel = 'suggest', onCreated }: { url: string; defaultLevel?: McpAppLevel; onCreated: () => void }) {
  const [name, setName] = useState(__('Automation', 'digispot-ai'));
  const [access, setAccess] = useState<McpAppLevel>(defaultLevel);
  const [accountAccess, setAccountAccess] = useState<McpAgentAccess>('seo');
  const [lifetime, setLifetime] = useState(2592000);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [result, setResult] = useState<McpApiTokenResult | null>(null);

  const create = async () => {
    setBusy(true);
    setError(null);
    try {
      const r = await createMcpApiToken({ name: name.trim(), access, lifetime, account_access: accountAccess });
      if (!r?.token) throw new Error(__('The site did not return a token. Try again.', 'digispot-ai'));
      setResult(r);
      onCreated();
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Could not create the token.', 'digispot-ai'));
    } finally {
      setBusy(false);
    }
  };

  if (result) {
    const s = apiTokenSnippets(url, result.token);
    return (
      <div className="space-y-2">
        <p className="flex items-center gap-1.5 text-xs font-medium text-green-800">
          <CheckCircle2 size={14} />
          {__('Token created. Copy it now: it is shown only once and cannot be read back.', 'digispot-ai')}
        </p>
        <CopyBlock text={result.token} label={__('Copy the API token', 'digispot-ai')} />
        <div className="flex items-center gap-1.5 text-xs font-medium text-gray-700">
          {__('Header to send', 'digispot-ai')}
          <InfoTooltip content={__('Send this header with every request to the URL below. It works only on this site’s Digispot AI agent endpoint, not on the rest of WordPress.', 'digispot-ai')} />
        </div>
        <CopyBlock text={`${url}\n${s.header}`} label={__('Copy the URL and header', 'digispot-ai')} />
        <details className="group">
          <summary className="cursor-pointer text-xs text-gray-600 hover:text-brand-600">{__('OpenAI API (Responses / Agents SDK) tool', 'digispot-ai')}</summary>
          <div className="mt-1.5 space-y-1">
            <p className="text-xs text-gray-500">{__('Add this to the tools of your request. OpenAI calls your site from its servers, so the site must be public and on HTTPS. require_approval "always" makes your app confirm each call; change it if you want.', 'digispot-ai')}</p>
            <CopyBlock text={s.openai} label={__('Copy the OpenAI tool', 'digispot-ai')} />
          </div>
        </details>
        <details className="group">
          <summary className="cursor-pointer text-xs text-gray-600 hover:text-brand-600">{__('Check it from a terminal', 'digispot-ai')}</summary>
          <div className="mt-1.5 space-y-1">
            <p className="text-xs text-gray-500">{__('A working token answers with the server name. 401 means the token is wrong or revoked; 403 with “access is off” means agent access is turned off above.', 'digispot-ai')}</p>
            <CopyBlock text={s.curl} label={__('Copy the check command', 'digispot-ai')} />
          </div>
        </details>
        <Button variant="outline" size="sm" onClick={() => setResult(null)}>
          {__('Done, hide the token', 'digispot-ai')}
        </Button>
      </div>
    );
  }

  return (
    <div className="space-y-3">
      <p className="text-xs text-gray-600">
        {__('For apps that cannot open a browser to sign in: the OpenAI API, n8n, Zapier, scripts and CI. The token runs as an AI agent account, so your guardrails, approvals and activity log apply.', 'digispot-ai')}
      </p>
      <label className="block text-xs">
        <span className="mb-1 flex items-center gap-1.5 font-medium text-gray-700">
          {__('Name', 'digispot-ai')}
          <InfoTooltip content={__('Shown in the activity log and under Connected apps. Using the same name again reuses its agent account.', 'digispot-ai')} />
        </span>
        <input
          type="text"
          value={name}
          maxLength={60}
          onChange={(e) => setName(e.target.value)}
          className="w-full max-w-xs rounded-md border border-gray-300 px-2.5 py-1.5 text-sm focus:border-brand-400 focus:outline-none focus:ring-1 focus:ring-brand-300"
        />
      </label>
      <fieldset className="space-y-1.5 text-xs">
        <legend className="mb-1 flex items-center gap-1.5 font-medium text-gray-700">
          {__('Account access', 'digispot-ai')}
          <InfoTooltip content={__('SEO auditor: page SEO and content through Digispot tools. Full access: also redirects and Digispot site settings. Both stay under your guardrails and approvals.', 'digispot-ai')} />
        </legend>
        <label className="flex cursor-pointer items-start gap-2 rounded-md border border-gray-200 p-2 has-[:checked]:border-brand-300 has-[:checked]:bg-brand-50/50">
          <input type="radio" name="digispot-token-account" className="mt-0.5" checked={accountAccess === 'seo'} onChange={() => setAccountAccess('seo')} />
          <span>
            <span className="font-medium text-gray-900">{__('SEO auditor (recommended)', 'digispot-ai')}</span>
            <span className="mt-0.5 block text-xs text-gray-500">{__('Page SEO and content through Digispot tools, under your approvals. Cannot manage redirects or Digispot site settings.', 'digispot-ai')}</span>
          </span>
        </label>
        <label className="flex cursor-pointer items-start gap-2 rounded-md border border-gray-200 p-2 has-[:checked]:border-brand-300 has-[:checked]:bg-brand-50/50">
          <input type="radio" name="digispot-token-account" className="mt-0.5" checked={accountAccess === 'admin'} onChange={() => setAccountAccess('admin')} />
          <span>
            <span className="font-medium text-gray-900">{__('Full access', 'digispot-ai')}</span>
            <span className="mt-0.5 block text-xs text-gray-500">{__('Also redirects, sitemap and Digispot settings. Still limited to Digispot AI agent tools under your guardrails.', 'digispot-ai')}</span>
          </span>
        </label>
      </fieldset>
      <fieldset className="space-y-1 text-xs">
        <legend className="mb-1 flex items-center gap-1.5 font-medium text-gray-700">
          {__('It may', 'digispot-ai')}
          <InfoTooltip content={__('Every change stays within your limits and protected pages, and can be undone. Redirects need Full access. Change this later under Activity → Connections.', 'digispot-ai')} />
        </legend>
        {appLevelOptions().map((o) => (
          <label key={o.value} className="flex cursor-pointer items-start gap-2">
            <input type="radio" name="digispot-token-access" className="mt-0.5" checked={access === o.value} onChange={() => setAccess(o.value)} />
            <span>
              <span className="font-medium text-gray-900">{o.label}</span>
              <span className="mt-0.5 block text-xs text-gray-500">{o.hint}</span>
            </span>
          </label>
        ))}
      </fieldset>
      <label className="block text-xs">
        <span className="mb-1 flex items-center gap-1.5 font-medium text-gray-700">
          {__('Works for', 'digispot-ai')}
          <InfoTooltip content={__('After this the token stops working by itself. You can revoke it earlier under Activity → Connections.', 'digispot-ai')} />
        </span>
        <select value={lifetime} onChange={(e) => setLifetime(Number(e.target.value))} className="rounded-md border border-gray-300 px-2 py-1.5 text-sm">
          {LIFETIMES.map((l) => (
            <option key={l.value} value={l.value}>
              {l.label}
            </option>
          ))}
        </select>
      </label>
      {error && <AppNotice variant="error" message={error} />}
      <Button size="sm" onClick={create} disabled={busy || !name.trim()}>
        <KeyRound />
        {busy ? __('Creating…', 'digispot-ai') : __('Create API token', 'digispot-ai')}
      </Button>
    </div>
  );
}
