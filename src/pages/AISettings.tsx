import React, { useEffect, useMemo, useState } from 'react';
import {
  Sparkles, Check, Loader2, AlertCircle, KeyRound, ShieldCheck, Cpu, Zap, CircleDot,
  type LucideIcon,
} from 'lucide-react';
import {
  getProviders, selectProvider, saveKey, validateProvider, connectDigispot, getDigispotUsage,
  type AIProvider, type AIProvidersState, type DigispotUsage,
} from '../api/aiSettingsApi';
import { PageHeader } from '../components/ui/page-header';
import { InfoTooltip } from '../components/ui/info-tooltip';
import { Button } from '../components/ui/button';
import { AppSelect } from '../components/ui/app-select';
import AppNotice from '../components/ui/app-notice';
import { __, _x, sprintf } from '@wordpress/i18n';
import { interpolate } from '../lib/i18n';
import { digispotAppUrl } from '../lib/digispotAppUrl';

/** Where users create the ext_… key used by managed Digispot AI. */
const DIGISPOT_EXTENSION_KEY_URL = digispotAppUrl('/settings/connected-apps/wordpress', 'ai_settings', 'connect_key');
const DIGISPOT_LOGIN_URL = digispotAppUrl('/', 'ai_settings', 'signin');
const DIGISPOT_BILLING_URL = digispotAppUrl('/settings/billing', 'ai_settings');

const PROVIDER_ICON: Record<string, LucideIcon> = {
  digispot: Sparkles,
  openai: Cpu,
  anthropic: ShieldCheck,
  gemini: Zap,
  deepseek: CircleDot,
};

const AISettings: React.FC = () => {
  const [state, setState] = useState<AIProvidersState | null>(null);
  const [activeId, setActiveId] = useState<string>('');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [toast, setToast] = useState<{ type: 'ok' | 'err'; msg: string } | null>(null);

  // local editable fields
  const [keyInput, setKeyInput] = useState('');
  const [digispotKey, setDigispotKey] = useState('');
  const [validation, setValidation] = useState<{ valid: boolean; msg?: string } | null>(null);
  const [usage, setUsage] = useState<DigispotUsage | null>(null);

  const load = async () => {
    setLoading(true); setError(null);
    try {
      const s = await getProviders();
      setState(s);
      setActiveId((prev) => prev || s.selected || s.providers[0]?.id || '');
    } catch (e: any) { setError(e.message); }
    finally { setLoading(false); }
  };

  useEffect(() => { load(); }, []);
  // Credits are the managed plan's currency: show them whenever Digispot is connected.
  const digispotConnected = !!state?.providers.find((p) => p.is_digispot)?.configured;
  useEffect(() => {
    if (!digispotConnected) { setUsage(null); return; }
    getDigispotUsage().then(setUsage).catch(() => setUsage(null));
  }, [digispotConnected]);
  useEffect(() => { if (!toast) return; const t = setTimeout(() => setToast(null), 3000); return () => clearTimeout(t); }, [toast]);
  useEffect(() => { setKeyInput(''); setValidation(null); }, [activeId]);

  const active = useMemo(
    () => state?.providers.find((p) => p.id === activeId) || null,
    [state, activeId]
  );

  const flash = (type: 'ok' | 'err', msg: string) => setToast({ type, msg });

  const handleActivate = async (p: AIProvider) => {
    setBusy('activate');
    try {
      await selectProvider(p.id, p.selected_model);
      setState((s) => (s ? { ...s, selected: p.id } : s));
      flash('ok', sprintf(_x('%s is now the active AI provider.', '%s: label', 'digispot-ai'), p.label));
    } catch (e: any) { flash('err', e.message); }
    finally { setBusy(null); }
  };

  const handleModel = async (p: AIProvider, model: string) => {
    setState((s) => s ? { ...s, providers: s.providers.map((x) => x.id === p.id ? { ...x, selected_model: model } : x) } : s);
    // Persist the model only when this provider is the active one (the select
    // endpoint stores selected provider + its model together). For inactive
    // providers the choice is applied on activation.
    if (state?.selected === p.id) {
      try { await selectProvider(p.id, model); } catch (e: any) { flash('err', e.message); }
    }
  };

  const handleSaveKey = async (p: AIProvider) => {
    if (!keyInput.trim()) return;
    setBusy('savekey');
    try {
      const r = await saveKey(p.id, keyInput.trim());
      setState((s) => s ? { ...s, providers: s.providers.map((x) => x.id === p.id ? { ...x, configured: r.configured, masked_key: r.masked_key } : x) } : s);
      setKeyInput('');
      flash('ok', sprintf(_x('%s key saved.', '%s: label', 'digispot-ai'), p.label));
    } catch (e: any) { flash('err', e.message); }
    finally { setBusy(null); }
  };

  const handleValidate = async (p: AIProvider) => {
    setBusy('validate'); setValidation(null);
    try {
      const r = await validateProvider(p.id, p.selected_model, keyInput.trim() || undefined);
      setValidation({ valid: r.valid, msg: r.message });
    } catch (e: any) { setValidation({ valid: false, msg: e.message }); }
    finally { setBusy(null); }
  };

  const handleConnectDigispot = async () => {
    setBusy('connect');
    try {
      const r = await connectDigispot(digispotKey.trim());
      setState((s) => s ? {
        ...s,
        selected: r.selected ?? s.selected,
        providers: s.providers.map((x) => x.is_digispot ? { ...x, configured: r.connected, via_cloud: false } : x),
      } : s);
      setDigispotKey('');
      flash('ok', r.connected
        ? (r.selected === 'digispot' ? __('Digispot account connected and set as your active AI provider.', 'digispot-ai') : __('Digispot account connected.', 'digispot-ai'))
        : __('Digispot key removed.', 'digispot-ai'));
    } catch (e: any) { flash('err', e.message); }
    finally { setBusy(null); }
  };

  return (
    <div className="space-y-4 max-w-5xl">
      <PageHeader
        title={__('AI Provider', 'digispot-ai')}
        description={__('Choose Digispot managed AI (ext_…) or bring your own OpenAI, Anthropic, Gemini, or DeepSeek key.', 'digispot-ai')}
        icon={<Sparkles size={16} />}
      />

      {toast && (
        <AppNotice
          variant={toast.type === 'err' ? 'error' : 'success'}
          message={toast.msg}
          onDismiss={() => setToast(null)}
        />
      )}

      {loading && <div className="flex items-center gap-2 py-12 text-sm text-gray-500"><Loader2 size={16} className="animate-spin" /> {__('Loading providers…', 'digispot-ai')}</div>}
      {error && !loading && (
        <AppNotice
          variant="error"
          title={__('Could not load providers', 'digispot-ai')}
          message={error}
          action={{ label: __('Retry', 'digispot-ai'), onClick: load }}
        />
      )}

      {!loading && !error && state && (
        <div className="grid grid-cols-1 gap-4 md:grid-cols-[260px_1fr]">
          {/* Provider list */}
          <nav className="space-y-1.5">
            {state.providers.map((p) => {
              const Icon = PROVIDER_ICON[p.id] ?? Cpu;
              const isActive = state.selected === p.id;
              const isOpen = activeId === p.id;
              return (
                <button
                  key={p.id}
                  onClick={() => setActiveId(p.id)}
                  className={`flex w-full items-center gap-2.5 rounded-md border px-3 py-2.5 text-left transition-colors ${isOpen ? 'border-brand-300 bg-brand-50' : 'border-gray-200 bg-white hover:bg-gray-50'}`}
                >
                  <span className={`flex h-7 w-7 shrink-0 items-center justify-center rounded-md ${p.configured ? 'bg-brand-100 text-brand-600' : 'bg-gray-100 text-gray-400'}`}>
                    <Icon size={15} />
                  </span>
                  <span className="min-w-0 flex-1">
                    <span className="flex flex-wrap items-center gap-1.5 text-sm font-medium text-gray-900">
                      <span className="truncate">{p.label}</span>
                      {p.is_digispot && <span className="shrink-0 rounded bg-brand-100 px-1 py-px text-2xs font-semibold text-brand-700">{__('Managed', 'digispot-ai')}</span>}
                      {p.is_digispot && <span className="shrink-0 rounded-md bg-brand-100 px-1.5 py-px text-2xs font-semibold text-brand-700">{__('Recommended', 'digispot-ai')}</span>}
                    </span>
                    <span className="text-2xs text-gray-500">
                      {p.is_digispot ? (p.configured ? (p.via_cloud ? __('Connected via Cloud', 'digispot-ai') : __('Account connected', 'digispot-ai')) : __('Needs account key (ext_…)', 'digispot-ai')) : p.configured ? __('Configured', 'digispot-ai') : p.requires_key ? __('No key', 'digispot-ai') : __('Not connected', 'digispot-ai')}
                    </span>
                  </span>
                  {isActive && (
                    <span className="flex items-center gap-1 rounded bg-emerald-100 px-1.5 py-0.5 text-2xs font-semibold text-emerald-700">
                      <Check size={10} /> {__('Active', 'digispot-ai')}
                    </span>
                  )}
                </button>
              );
            })}
          </nav>

          {/* Config panel */}
          {active && (
            <div className="rounded-card border border-gray-200 bg-white p-4 shadow-card">
              <div className="flex items-start justify-between gap-3 border-b border-gray-100 pb-3">
                <div>
                  <h2 className="flex items-center gap-2 text-sm font-semibold text-gray-900">
                    {React.createElement(PROVIDER_ICON[active.id] ?? Cpu, { size: 16, className: 'text-brand-500' })}
                    {active.label}
                    <InfoTooltip content={active.is_digispot
                      ? __('Managed mode — connect with your Digispot account key (ext_…). Digispot picks the best model per task.', 'digispot-ai')
                      : __('Bring your own key. Requests go directly from your site to the provider.', 'digispot-ai')} />
                  </h2>
                </div>
                {state.selected !== active.id && (
                  <Button
                    onClick={() => handleActivate(active)}
                    disabled={busy === 'activate' || (active.requires_key && !active.configured) || (active.is_digispot && !active.configured)}
                  >
                    {busy === 'activate' ? __('Activating…', 'digispot-ai') : __('Set as active', 'digispot-ai')}
                  </Button>
                )}
              </div>

              {active.key_unreadable && (
                <div className="mt-3">
                  <AppNotice
                    variant="warning"
                    title={__('Saved key can\'t be read', 'digispot-ai')}
                    message={__('This site\'s security keys (AUTH_KEY / AUTH_SALT in wp-config.php) changed, so the stored key can no longer be decrypted. Paste the key again to reconnect.', 'digispot-ai')}
                  />
                </div>
              )}

              {/* Digispot managed connect */}
              {active.is_digispot ? (
                <div className="mt-4 space-y-4">
                  {active.configured && usage && usage.limit > 0 && (
                    <div className="rounded-xl border border-gray-200 bg-gray-50/70 p-4">
                      <div className="flex items-baseline justify-between gap-2">
                        <p className="text-xs font-semibold text-gray-900">{__('AI actions this month', 'digispot-ai')}</p>
                        <p className="text-2xs text-gray-500">{usage.plan ? sprintf(_x('%s plan', '%s: plan name, e.g. Starter', 'digispot-ai'), usage.plan.charAt(0) + usage.plan.slice(1).toLowerCase()) : ''}</p>
                      </div>
                      <p className="mt-1 text-sm tabular-nums text-gray-800">
                        {interpolate(
                          sprintf(_x('<b>%1$s</b> of %2$s used · <r>%3$s left</r>', '%1$s: actions used, %2$s: monthly limit, %3$s: actions left', 'digispot-ai'), usage.used.toLocaleString(), usage.limit.toLocaleString(), usage.remaining.toLocaleString()),
                          {
                            b: (c) => <span className="font-bold">{c}</span>,
                            r: (c) => <span className={usage.remaining <= Math.max(5, usage.limit * 0.05) ? 'font-semibold text-amber-700' : 'text-gray-600'}>{c}</span>,
                          },
                        )}
                      </p>
                      <div className="mt-2 h-2 w-full overflow-hidden rounded-full bg-gray-200" aria-hidden>
                        <div
                          className={`h-full ${usage.remaining <= usage.limit * 0.05 ? 'bg-amber-500' : 'bg-brand-500'}`}
                          style={{ width: `${Math.min(100, (usage.used / usage.limit) * 100)}%` }}
                        />
                      </div>
                      <p className="mt-2 text-2xs text-gray-500">
                        {__('Free lookups (keyword demand, Core Web Vitals, domain age, PageSpeed) don\'t use AI actions.', 'digispot-ai')}
                        {usage.remaining === 0 && (
                          <>
                            {interpolate(__('Out of actions — <a>upgrade</a> or switch to your own key below.', 'digispot-ai'), { a: (c) => <a href={DIGISPOT_BILLING_URL} target="_blank" rel="noopener noreferrer" className="font-medium text-brand-600 underline underline-offset-2">{c}</a> })}
                          </>
                        )}
                      </p>
                    </div>
                  )}
                  {active.configured && active.via_cloud && (
                    <p className="text-xs text-gray-600">
                      {interpolate(__('Connected through <span>Settings → Cloud</span>. Paste a key here only to use a different Digispot account for AI.', 'digispot-ai'), { span: (c) => <span className="font-medium">{c}</span> })}
                    </p>
                  )}
                  {!active.configured && (
                    <div className="rounded-xl border border-brand-200 bg-brand-50/80 p-4 shadow-xs">
                      <p className="text-sm font-semibold text-brand-900 flex items-center gap-2"><KeyRound size={16}/> {__('How to get your Digispot key', 'digispot-ai')}</p>
                      <ol className="mt-3 list-decimal space-y-2.5 pl-4 text-xs leading-relaxed text-brand-900/90 marker:text-brand-500 marker:font-semibold">
                        <li>
                          {interpolate(__('Log in to <a>app.digispot.ai</a>', 'digispot-ai'), { a: (c) => <a
                            href={DIGISPOT_LOGIN_URL}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex items-center gap-1 font-bold text-blue-700 bg-blue-50 hover:bg-blue-100 px-2 py-0.5 rounded-md border border-blue-200 transition-colors shadow-xs"
                          >{c}</a> })}
                        </li>
                        <li>
                          {interpolate(__('Go to <a>Connected Apps → WordPress</a> and generate an API key', 'digispot-ai'), { a: (c) => <a
                            href={DIGISPOT_EXTENSION_KEY_URL}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex items-center gap-1 font-bold text-blue-700 bg-blue-50 hover:bg-blue-100 px-2 py-0.5 rounded-md border border-blue-200 transition-colors shadow-xs"
                          >{c}</a> })}
                        </li>
                        <li>{interpolate(__('Copy the key (starts with <code>ext_</code>) and paste it below', 'digispot-ai'), { code: (c) => <code className="rounded-md border border-brand-200 bg-white/80 px-1.5 py-0.5 font-mono text-3xs text-brand-800">{c}</code> })}</li>
                        <li>{interpolate(__('Click <span>Connect</span>, then <span2>Set as active</span2>', 'digispot-ai'), { span: (c) => <span className="font-semibold">{c}</span>, span2: (c) => <span className="font-semibold">{c}</span> })}</li>
                      </ol>
                    </div>
                  )}

                  <label className="block text-xs font-medium text-gray-700">{__('Digispot account key', 'digispot-ai')}</label>
                  <div className="flex gap-2">
                    <div className="relative flex-1">
                      <KeyRound size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
                      <input
                        type="password"
                        value={digispotKey}
                        onChange={(e) => setDigispotKey(e.target.value)}
                        placeholder={active.configured ? __('•••••••• connected', 'digispot-ai') : __('ext_…', 'digispot-ai')}
                        className="digispot-icon-input w-full rounded-md border border-gray-300 pl-9 py-1.5 pr-3 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
                      />
                    </div>
                    <Button onClick={handleConnectDigispot} disabled={busy === 'connect'}>
                      {busy === 'connect' ? <Loader2 size={13} className="animate-spin" /> : active.configured ? __('Update', 'digispot-ai') : __('Connect', 'digispot-ai')}
                    </Button>
                  </div>
                  <p className="text-2xs text-gray-500">
                    {active.configured ? (
                      <>
                        {interpolate(__('Key saved encrypted. To rotate it, create a new key in <a>Connected Apps → WordPress</a>.', 'digispot-ai'), { a: (c) => <a
                          href={DIGISPOT_EXTENSION_KEY_URL}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="font-medium text-brand-600 underline underline-offset-2 hover:text-brand-700"
                        >{c}</a> })}
                      </>
                    ) : (
                      <>
                        {interpolate(__('Keys are created in Digispot (not WordPress). Need help? <a>Open key settings</a>.', 'digispot-ai'), { a: (c) => <a
                          href={DIGISPOT_EXTENSION_KEY_URL}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="font-medium text-brand-600 underline underline-offset-2 hover:text-brand-700"
                        >{c}</a> })}
                      </>
                    )}
                  </p>
                </div>
              ) : (
                <div className="mt-4 space-y-4">
                  {/* API key */}
                  <div>
                    <label className="mb-1 block text-xs font-medium text-gray-700">{__('API key', 'digispot-ai')}</label>
                    <div className="flex gap-2">
                      <div className="relative flex-1">
                        <KeyRound size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
                        <input
                          type="password"
                          value={keyInput}
                          onChange={(e) => setKeyInput(e.target.value)}
                          placeholder={active.masked_key || __('Paste your API key', 'digispot-ai')}
                          className="digispot-icon-input w-full rounded-md border border-gray-300 pl-9 py-1.5 pr-3 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
                        />
                      </div>
                      <Button onClick={() => handleSaveKey(active)} disabled={busy === 'savekey' || !keyInput.trim()}>
                        {busy === 'savekey' ? <Loader2 size={13} className="animate-spin" /> : __('Save', 'digispot-ai')}
                      </Button>
                      <Button variant="outline" onClick={() => handleValidate(active)} disabled={busy === 'validate' || (!active.configured && !keyInput.trim())}>
                        {busy === 'validate' ? <Loader2 size={13} className="animate-spin" /> : __('Test', 'digispot-ai')}
                      </Button>
                    </div>
                    {active.configured && !keyInput && !validation && (
                      <div className="mt-2.5 inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-700 ring-1 ring-emerald-600/20">
                        <Check size={12} className="text-emerald-600" />
                        {sprintf(_x('Key saved (%s) · Stored encrypted', '%s: masked key', 'digispot-ai'), active.masked_key)}
                      </div>
                    )}
                    {validation && (
                      <div className={`mt-2.5 inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium ${validation.valid ? 'bg-emerald-50 text-emerald-700 ring-1 ring-emerald-600/20' : 'bg-red-50 text-red-700 ring-1 ring-red-600/20'}`}>
                        {validation.valid ? <Check size={12} className={validation.valid ? 'text-emerald-600' : ''} /> : <AlertCircle size={12} className="text-red-600" />}
                        {validation.valid ? __('Key is valid and active', 'digispot-ai') : validation.msg || __('Validation failed', 'digispot-ai')}
                      </div>
                    )}
                  </div>

                  {/* Model select */}
                  <div>
                    <label htmlFor="digispot-ai-model" className="mb-1 block text-xs font-medium text-gray-700">{__('Model', 'digispot-ai')}</label>
                    <AppSelect
                      id="digispot-ai-model"
                      value={active.selected_model}
                      onChange={(v) => handleModel(active, v)}
                      options={active.models.map((m) => ({ value: m.id, label: m.name }))}
                    />
                  </div>
                </div>
              )}
            </div>
          )}
        </div>
      )}
    </div>
  );
};

export default AISettings;
