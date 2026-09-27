import React, { useState, useEffect } from 'react';
import { Settings as SettingsIcon, CheckCircle, AlertCircle, RefreshCw, Eye, EyeOff, Zap } from 'lucide-react';
import { updatePsiApiKey } from '../api/updateApi';
import { getAPIBase, getDefaultHeaders } from '../api/apiConfig';
import { PageHeader } from '../components/ui/page-header';
import { Card, CardContent } from '../components/ui/card';
import { Button } from '../components/ui/button';
import AppNotice from '../components/ui/app-notice';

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

  useEffect(() => {
    const loadSettings = async () => {
      try {
        const response = await fetch(`${getAPIBase()}/settings`, {
          headers: getDefaultHeaders(),
        });
        if (response.ok) {
          const data = await response.json();
          if (data.psi_api_key) {
            setPsiApiKey(data.psi_api_key);
          }
        }
      } catch (err) {
        console.error('Failed to load settings:', err);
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
        setPsiError('Failed to update PageSpeed Insights API key. Please try again.');
      }
    } catch (err) {
      setPsiError('An error occurred while updating the PSI API key.');
      console.error(err);
    } finally {
      setPsiLoading(false);
    }
  };

  return (
    <div className="space-y-4">
      <PageHeader
        title="PageSpeed"
        description="Google PageSpeed Insights API key for Core Web Vitals in audits"
        icon={<SettingsIcon size={16} />}
      />

      <Card>
        <CardContent className="pt-4 space-y-4">
          <div>
            <h2 className="text-sm font-semibold text-gray-900 mb-1 flex items-center gap-2">
              <Zap size={16} className="text-brand-500" />
              Google PageSpeed Insights API
            </h2>
            <p className="text-xs text-gray-500">
              Optional. Enables Core Web Vitals (LCP, INP, CLS) checks in SEO audits.{' '}
              <a
                href="https://developers.google.com/speed/docs/insights/v5/get-started"
                target="_blank"
                rel="noopener noreferrer"
                className="font-medium text-brand-600 hover:text-brand-700 underline"
              >
                Get a free API key
              </a>
            </p>
          </div>

          <div>
            <label htmlFor="psi-api-key" className="block text-xs font-medium text-gray-700 mb-1">
              PageSpeed Insights API Key
            </label>
            <div className="relative">
              <input
                type={showPsiKey ? 'text' : 'password'}
                id="psi-api-key"
                value={psiApiKey}
                onChange={(e) => setPsiApiKey(e.target.value)}
                className="block w-full pr-10 rounded-md border border-gray-300 px-3 py-1.5 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
                placeholder="AIzaSy…"
              />
              <button
                type="button"
                onClick={() => setShowPsiKey(!showPsiKey)}
                className="absolute inset-y-0 right-0 pr-3 flex items-center text-gray-400 hover:text-gray-600"
                aria-label={showPsiKey ? 'Hide key' : 'Show key'}
              >
                {showPsiKey ? <EyeOff size={16} /> : <Eye size={16} />}
              </button>
            </div>
            <p className="mt-1.5 text-2xs text-gray-400">
              Can also be set via <code className="bg-gray-100 px-1 py-0.5 rounded">wp-config.php</code>
            </p>
          </div>

          <Button onClick={handleSavePsiApiKey} disabled={psiLoading || !psiApiKey} size="sm">
            {psiLoading ? (
              <>
                <RefreshCw size={14} className="animate-spin" />
                Saving…
              </>
            ) : (
              'Save PSI API Key'
            )}
          </Button>

          {psiSuccess && (
            <AppNotice
              variant="success"
              title="Saved"
              message="PageSpeed Insights API key saved successfully."
            />
          )}
          {psiError && (
            <AppNotice variant="error" title="Could not save" message={psiError} />
          )}
          {!psiSuccess && !psiError && psiApiKey && (
            <p className="flex items-center gap-1.5 text-2xs text-emerald-600">
              <CheckCircle size={12} /> A key is currently stored for this site.
            </p>
          )}
          {!psiApiKey && !psiError && (
            <p className="flex items-center gap-1.5 text-2xs text-gray-500">
              <AlertCircle size={12} /> No key yet — audits will skip live Core Web Vitals until you add one.
            </p>
          )}
        </CardContent>
      </Card>
    </div>
  );
};

export default APISettings;
