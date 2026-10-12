import React, { useState, useEffect } from 'react';
import { Settings as SettingsIcon, CheckCircle, AlertCircle, Loader2, Eye, EyeOff, Zap } from 'lucide-react';
import { getPluginSettings, updatePsiApiKey } from '../api/updateApi';
import { toUserApiMessage } from '../api/apiErrors';
import { PageHeader } from '../components/ui/page-header';

import { Button } from '../components/ui/button';
import AppNotice from '../components/ui/app-notice';
import { __, _x, sprintf } from '@wordpress/i18n';
import { interpolate } from '../lib/i18n';

/**
 * PageSpeed Insights API key only.
 * Digispot managed AI / BYO keys live under Settings → AI Provider.
 */
const APISettings: React.FC = () => {
  const [psiApiKey, setPsiApiKey] = useState('');
  const [showPsiKey, setShowPsiKey] = useState(false);
  const [psiLoading, setPsiLoading] = useState(false);
  const [psiSuccess, setPsiSuccess] = useState(false);
  const [psiError, setPsiError] = useState<string | null>(null);
  const [psiSource, setPsiSource] = useState<'google_key' | 'digispot' | ''>('');
  // The saved state could not be read: never claim "no key yet" in that case.
  const [loadError, setLoadError] = useState<string | null>(null);

  useEffect(() => {
    const loadSettings = async () => {
      try {
        const data = await getPluginSettings<{ psi_api_key?: string; pagespeed_available?: boolean; pagespeed_source?: 'google_key' | 'digispot' | '' }>();
        if (data.pagespeed_source === 'digispot') {
          setPsiSource('digispot');
        }
        if (data.psi_api_key) {
          setPsiApiKey(data.psi_api_key);
        }
      } catch (err) {
        console.error('Failed to load settings:', err);
        setLoadError(toUserApiMessage(err));
      }
    };
    loadSettings();
  }, []);

  useEffect(() => {
    if (psiSuccess || psiError) {
      const timer = setTimeout(() => {
        setPsiSuccess(false);
        setPsiError(null);
      }, 3000);
      return () => clearTimeout(timer);
    }
  }, [psiSuccess, psiError]);

  const handleSavePsiApiKey = async () => {
    setPsiLoading(true);
    setPsiError(null);
    try {
      const result = await updatePsiApiKey(psiApiKey);
      if (result) {
        setPsiSuccess(true);
      } else {
        setPsiError(__('Failed to update PageSpeed Insights API key. Please try again.', 'digispot-ai'));
      }
    } catch (err) {
      setPsiError(__('An error occurred while updating the PSI API key.', 'digispot-ai'));
      console.error(err);
    } finally {
      setPsiLoading(false);
    }
  };

  return (
    <div className="space-y-4 max-w-5xl">
      <PageHeader
        title={__('PageSpeed', 'digispot-ai')}
        description={__('Optional Google PageSpeed Insights API key — connected Digispot accounts already get PageSpeed for free', 'digispot-ai')}
        icon={<SettingsIcon size={16} />}
      />

      <div className="grid gap-4 md:grid-cols-[1fr_300px]">
        {/* Main Settings Panel */}
        <div className="rounded-card border border-gray-200 bg-white p-4 shadow-card">
          <div className="flex items-start justify-between gap-3 border-b border-gray-100 pb-3">
            <div>
              <h2 className="flex items-center gap-2 text-sm font-semibold text-gray-900">
                <Zap size={16} className="text-brand-500" />
                {__('Google PageSpeed Insights API', 'digispot-ai')}
              </h2>
              <p className="mt-0.5 text-xs text-gray-500">
                {interpolate(__('Add your own key only to use your own Google quota. Enables Core Web Vitals (LCP, INP, CLS) checks in SEO audits. <a>Get a free API key</a>', 'digispot-ai'), { a: (c) => <a
                  href="https://developers.google.com/speed/docs/insights/v5/get-started"
                  target="_blank"
                  rel="noopener noreferrer"
                  className="font-medium text-brand-600 hover:text-brand-700 underline"
                >{c}</a> })}
              </p>
            </div>
          </div>

          <div className="mt-4 space-y-4">
            <div>
              <label htmlFor="psi-api-key" className="mb-1 block text-xs font-medium text-gray-700">
                {__('PageSpeed Insights API Key', 'digispot-ai')}
              </label>
              <div className="flex gap-2">
                <div className="relative flex-1">
                  <input
                    type={showPsiKey ? 'text' : 'password'}
                    id="psi-api-key"
                    value={psiApiKey}
                    onChange={(e) => setPsiApiKey(e.target.value)}
                    className="block w-full pr-10 rounded-md border border-gray-300 py-1.5 px-3 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
                    placeholder={__('AIzaSy…', 'digispot-ai')}
                  />
                  <button
                    type="button"
                    onClick={() => setShowPsiKey(!showPsiKey)}
                    className="absolute inset-y-0 right-0 pr-3 flex items-center text-gray-400 hover:text-gray-600"
                    aria-label={showPsiKey ? __('Hide key', 'digispot-ai') : __('Show key', 'digispot-ai')}
                  >
                    {showPsiKey ? <EyeOff size={16} /> : <Eye size={16} />}
                  </button>
                </div>
                <Button onClick={handleSavePsiApiKey} disabled={psiLoading || !psiApiKey}>
                  {psiLoading ? <Loader2 size={13} className="animate-spin" /> : __('Save', 'digispot-ai')}
                </Button>
              </div>
              <p className="mt-1.5 text-2xs text-gray-400">
                {interpolate(__('Can also be set via <code>wp-config.php</code>', 'digispot-ai'), { code: (c) => <code className="bg-gray-100 px-1 py-0.5 rounded">{c}</code> })}
              </p>
            </div>

            {psiSuccess && (
              <AppNotice
                variant="success"
                title={__('Saved', 'digispot-ai')}
                message={__('PageSpeed Insights API key saved successfully.', 'digispot-ai')}
              />
            )}
            {psiError && (
              <AppNotice variant="error" title={__('Could not save', 'digispot-ai')} message={psiError} />
            )}
          </div>
        </div>

        {/* Status Panel */}
        <div className="rounded-card border border-gray-200 bg-gray-50/50 p-4">
          <h3 className="mb-3 text-xs font-semibold uppercase tracking-wider text-gray-500">{__('Status', 'digispot-ai')}</h3>
          
          <div className="space-y-4">
            {loadError ? (
              <div className="flex items-start gap-2 rounded-md bg-red-50 p-2.5 text-red-800 ring-1 ring-red-600/20">
                <AlertCircle size={16} className="mt-0.5 shrink-0 text-red-600" />
                <p className="text-xs font-medium">
                  {sprintf(_x('Could not read the saved PageSpeed setting. %s', '%s: error message', 'digispot-ai'), loadError)}
                </p>
              </div>
            ) : !psiSuccess && !psiError && psiApiKey ? (
              <div className="flex items-start gap-2 rounded-md bg-emerald-50 p-2.5 text-emerald-800 ring-1 ring-emerald-600/20">
                <CheckCircle size={16} className="mt-0.5 shrink-0 text-emerald-600" />
                <p className="text-xs font-medium">
                  {__('A key is currently stored for this site and will be used for live Core Web Vitals checks.', 'digispot-ai')}
                </p>
              </div>
            ) : psiSource === 'digispot' ? (
              <div className="flex items-start gap-2 rounded-md bg-emerald-50 p-2.5 text-emerald-800 ring-1 ring-emerald-600/20">
                <CheckCircle size={16} className="mt-0.5 shrink-0 text-emerald-600" />
                <p className="text-xs font-medium">
                  {__('Connected via Digispot AI — you are receiving free PageSpeed Insights and Core Web Vitals tests.', 'digispot-ai')}
                </p>
              </div>
            ) : !psiApiKey && !psiError ? (
              <div className="flex items-start gap-2 rounded-md bg-amber-50 p-2.5 text-amber-800 ring-1 ring-amber-600/20">
                <AlertCircle size={16} className="mt-0.5 shrink-0 text-amber-600" />
                <p className="text-xs font-medium">
                  {__('No key yet — audits will skip live Core Web Vitals unless you have a connected Digispot account.', 'digispot-ai')}
                </p>
              </div>
            ) : null}

            <div className="border-t border-gray-200 pt-3">
              <p className="text-xs text-gray-600">
                {interpolate(__('<strong>Did you know?</strong> If you connect a Digispot account in the AI Provider settings, PageSpeed tests are already included for free—no API key required!', 'digispot-ai'), { strong: (c) => <strong className="font-semibold text-gray-900">{c}</strong> })}
              </p>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
};

export default APISettings;
