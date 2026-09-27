import React, { useEffect, useMemo, useState } from 'react';
import {
  Sparkles, Check, Loader2, AlertCircle, KeyRound, ShieldCheck, Cpu, Zap, CircleDot,
  ExternalLink, type LucideIcon,
} from 'lucide-react';
import {
  getProviders, selectProvider, saveKey, validateProvider, connectDigispot,
  type AIProvider, type AIProvidersState,
} from '../api/aiSettingsApi';
import { PageHeader } from '../components/ui/page-header';
import AppNotice from '../components/ui/app-notice';

/** Where users create the ext_… key used by managed Digispot AI. */
const DIGISPOT_EXTENSION_KEY_URL = 'https://app.digispot.ai/settings/chrome-extension';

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
      flash('ok', `${p.label} is now the active AI provider.`);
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
      flash('ok', `${p.label} key saved.`);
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
      setState((s) => s ? { ...s, providers: s.providers.map((x) => x.is_digispot ? { ...x, configured: r.connected } : x) } : s);
      setDigispotKey('');
      flash('ok', r.connected ? 'Digispot account connected.' : 'Digispot disconnected.');
    } catch (e: any) { flash('err', e.message); }
    finally { setBusy(null); }
  };

  return (
    <div className="space-y-4 max-w-5xl">
      <PageHeader
        title="AI Provider"
        description="Choose Digispot managed AI (ext_…) or bring your own OpenAI, Anthropic, Gemini, or DeepSeek key."
        icon={<Sparkles size={16} />}
      />

      {toast && (
        <AppNotice
          variant={toast.type === 'err' ? 'error' : 'success'}
          message={toast.msg}
          onDismiss={() => setToast(null)}
        />
      )}

      {loading && <div className="flex items-center gap-2 py-12 text-sm text-gray-500"><Loader2 size={16} className="animate-spin" /> Loading providers…</div>}
      {error && !loading && (
        <AppNotice
          variant="error"
          title="Could not load providers"
          message={error}
          action={{ label: 'Retry', onClick: load }}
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
                      {p.is_digispot && <span className="shrink-0 rounded bg-brand-100 px-1 py-px text-2xs font-semibold text-brand-700">Managed</span>}
                      {p.is_digispot && <span className="shrink-0 rounded-md bg-brand-100 px-1.5 py-px text-2xs font-semibold text-brand-700">Recommended</span>}
                    </span>
                    <span className="text-2xs text-gray-500">
                      {p.is_digispot ? (p.configured ? 'Account connected' : 'Needs account key (ext_…)') : p.configured ? 'Configured' : p.requires_key ? 'No key' : 'Not connected'}
                    </span>
                  </span>
                  {isActive && (
                    <span className="flex items-center gap-1 rounded bg-emerald-100 px-1.5 py-0.5 text-2xs font-semibold text-emerald-700">
                      <Check size={10} /> Active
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
                  </h2>
                  <p className="mt-0.5 text-xs text-gray-500">
                    {active.is_digispot
                      ? 'Managed mode — connect with your Digispot account key (ext_…). Digispot picks the best model per task.'
                      : 'Bring your own key. Requests go directly from your site to the provider.'}
                  </p>
                </div>
                {state.selected !== active.id && (
                  <button
                    onClick={() => handleActivate(active)}
                    disabled={busy === 'activate' || (active.requires_key && !active.configured) || (active.is_digispot && !active.configured)}
                    className="shrink-0 rounded-md bg-brand-500 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-50"
                  >
                    {busy === 'activate' ? 'Activating…' : 'Set as active'}
                  </button>
                )}
              </div>

              {/* Digispot managed connect */}
              {active.is_digispot ? (
                <div className="mt-4 space-y-3">
                  {!active.configured && (
                    <div className="rounded-lg border border-brand-200 bg-brand-50/80 p-3.5">
                      <p className="text-xs font-semibold text-brand-900">How to get your Digispot key</p>
                      <ol className="mt-2 list-decimal space-y-1.5 pl-4 text-2xs leading-relaxed text-brand-900/90">
                        <li>
                          Log in to{' '}
                          <a
                            href="https://app.digispot.ai"
                            target="_blank"
                            rel="noopener noreferrer"
                            className="font-semibold text-brand-700 underline underline-offset-2 hover:text-brand-800"
                          >
                            app.digispot.ai
                          </a>
                        </li>
                        <li>
                          Open{' '}
                          <a
                            href={DIGISPOT_EXTENSION_KEY_URL}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="font-semibold text-brand-700 underline underline-offset-2 hover:text-brand-800"
                          >
                            Settings → Chrome extension & WordPress
                          </a>{' '}
                          and create an API key
                        </li>
                        <li>Copy the key (starts with <code className="rounded bg-white/80 px-1 py-px font-mono text-brand-800">ext_</code>) and paste it below</li>
                        <li>Click <span className="font-semibold">Connect</span>, then <span className="font-semibold">Set as active</span></li>
                      </ol>
                      <a
                        href={DIGISPOT_EXTENSION_KEY_URL}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="mt-3 inline-flex items-center gap-1.5 rounded-md bg-brand-500 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-600"
                      >
                        Open Digispot key settings
                        <ExternalLink size={12} />
                      </a>
                    </div>
                  )}

                  <label className="block text-xs font-medium text-gray-700">Digispot account key</label>
                  <div className="flex gap-2">
                    <input
                      type="password"
                      value={digispotKey}
                      onChange={(e) => setDigispotKey(e.target.value)}
                      placeholder={active.configured ? '•••••••• connected' : 'ext_…'}
                      className="flex-1 rounded-md border border-gray-300 px-3 py-1.5 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
                    />
                    <button onClick={handleConnectDigispot} disabled={busy === 'connect'} className="rounded-md bg-brand-500 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-600 disabled:opacity-50">
                      {busy === 'connect' ? '…' : active.configured ? 'Update' : 'Connect'}
                    </button>
                  </div>
                  <p className="text-2xs text-gray-500">
                    {active.configured ? (
                      <>
                        Key saved encrypted. To rotate it, create a new key in{' '}
                        <a
                          href={DIGISPOT_EXTENSION_KEY_URL}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="font-medium text-brand-600 underline underline-offset-2 hover:text-brand-700"
                        >
                          Digispot → Chrome extension & WordPress
                        </a>
                        .
                      </>
                    ) : (
                      <>
                        Keys are created in Digispot (not WordPress). Need help?{' '}
                        <a
                          href={DIGISPOT_EXTENSION_KEY_URL}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="font-medium text-brand-600 underline underline-offset-2 hover:text-brand-700"
                        >
                          Open key settings
                        </a>
                        .
                      </>
                    )}
                  </p>
                </div>
              ) : (
                <div className="mt-4 space-y-4">
                  {/* API key */}
                  <div>
                    <label className="mb-1 block text-xs font-medium text-gray-700">API key</label>
                    <div className="flex gap-2">
                      <div className="relative flex-1">
                        <KeyRound size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
                        <input
                          type="password"
                          value={keyInput}
                          onChange={(e) => setKeyInput(e.target.value)}
                          placeholder={active.masked_key || 'Paste your API key'}
                          className="digispot-icon-input w-full rounded-md border border-gray-300 py-1.5 pr-3 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
                        />
                      </div>
                      <button onClick={() => handleSaveKey(active)} disabled={busy === 'savekey' || !keyInput.trim()} className="rounded-md bg-brand-500 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-600 disabled:opacity-50">
                        {busy === 'savekey' ? '…' : 'Save'}
                      </button>
                      <button onClick={() => handleValidate(active)} disabled={busy === 'validate' || (!active.configured && !keyInput.trim())} className="rounded-md border border-gray-300 px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50 disabled:opacity-50">
                        {busy === 'validate' ? <Loader2 size={13} className="animate-spin" /> : 'Test'}
                      </button>
                    </div>
                    {active.configured && !keyInput && <p className="mt-1 text-2xs text-emerald-600">Key saved ({active.masked_key}). Stored encrypted.</p>}
                    {validation && (
                      <p className={`mt-1 flex items-center gap-1 text-2xs ${validation.valid ? 'text-emerald-600' : 'text-red-600'}`}>
                        {validation.valid ? <Check size={11} /> : <AlertCircle size={11} />}
                        {validation.valid ? 'Key is valid.' : validation.msg || 'Validation failed.'}
                      </p>
                    )}
                  </div>

                  {/* Model select */}
                  <div>
                    <label className="mb-1 block text-xs font-medium text-gray-700">Model</label>
                    <select
                      value={active.selected_model}
                      onChange={(e) => handleModel(active, e.target.value)}
                      className="w-full rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
                    >
                      {active.models.map((m) => (
                        <option key={m.id} value={m.id}>{m.name}</option>
                      ))}
                    </select>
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
