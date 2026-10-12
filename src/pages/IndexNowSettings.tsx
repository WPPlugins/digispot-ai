import { useEffect, useState } from 'react';
import { Loader2, Zap, Copy, CheckCircle, ShieldCheck, CheckCircle2, Info } from 'lucide-react';
import {
  getIndexNowConfig,
  saveIndexNowConfig,
  submitIndexNowUrls,
  type IndexNowConfig,
} from '../api/indexnowApi';
import { PageHeader } from '../components/ui/page-header';
import { Switch } from '../components/ui/switch';
import AppNotice from '../components/ui/app-notice';
import { toUserApiMessage } from '../api/apiErrors';
import { __, _x, sprintf } from '@wordpress/i18n';

export default function IndexNowSettings() {
  const [config, setConfig] = useState<IndexNowConfig | null>(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [urlInput, setUrlInput] = useState('');
  const [submitResult, setSubmitResult] = useState<{ success: boolean; text: string } | null>(null);
  const [copied, setCopied] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [saveError, setSaveError] = useState<string | null>(null);
  const [reload, setReload] = useState(0);

  useEffect(() => {
    setLoading(true);
    setLoadError(null);
    getIndexNowConfig()
      .then(setConfig)
      .catch((e) => setLoadError(toUserApiMessage(e)))
      .finally(() => setLoading(false));
  }, [reload]);

  const toggleEnabled = async (enabled: boolean) => {
    setSaving(true);
    setSaveError(null);
    try {
      const updated = await saveIndexNowConfig(enabled);
      setConfig(updated);
    } catch (e) {
      setSaveError(toUserApiMessage(e));
    } finally {
      setSaving(false);
    }
  };

  const copyKeyUrl = () => {
    if (config?.key_file_url) {
      navigator.clipboard.writeText(config.key_file_url);
      setCopied(true);
      setTimeout(() => setCopied(false), 2000);
    }
  };

  const handleSubmit = async () => {
    const urls = urlInput
      .split('\n')
      .map((u) => u.trim())
      .filter(Boolean);
    if (!urls.length) {
      setSubmitResult({ success: false, text: __('Enter at least one URL (one per line).', 'digispot-ai') });
      return;
    }
    setSaving(true);
    setSubmitResult(null);
    try {
      const result = await submitIndexNowUrls(urls, false);
      setSubmitResult({
        success: true,
        text: result.message || sprintf(_x('Successfully submitted %s URL(s) to search engines.', '%s: submitted', 'digispot-ai'), result.submitted),
      });
      setUrlInput('');
    } catch (e) {
      setSubmitResult({
        success: false,
        text: e instanceof Error ? e.message : __('Submit failed', 'digispot-ai'),
      });
    } finally {
      setSaving(false);
    }
  };

  if (loading) {
    return (
      <div className="flex justify-center py-20">
        <Loader2 className="w-8 h-8 animate-spin text-brand-600" />
      </div>
    );
  }

  return (
    <div className="space-y-4 w-full">
      <PageHeader
        title="IndexNow"
        description={__('Instantly notify Bing, Yandex, Seznam, and other search engines whenever pages are published or updated.', 'digispot-ai')}
        icon={<Zap size={18} />}
      />

      {loadError && (
        <AppNotice
          variant="error"
          title={__('IndexNow settings could not be loaded', 'digispot-ai')}
          message={loadError}
          action={{ label: __('Retry', 'digispot-ai'), onClick: () => setReload((r) => r + 1) }}
        />
      )}
      {saveError && <AppNotice variant="error" message={saveError} onDismiss={() => setSaveError(null)} />}

      <div className="grid grid-cols-1 lg:grid-cols-12 gap-4 items-start">
        {/* Main Controls Card */}
        <div className="lg:col-span-8 bg-white border border-gray-200/90 rounded-xl p-5 sm:p-6 shadow-xs space-y-6">
          {/* Auto-submit Toggle */}
          <div className="flex items-center justify-between gap-4 p-4 rounded-xl bg-gray-50/80 border border-gray-200/70">
            <div>
              <div className="flex items-center gap-2 mb-1">
                <h3 className="text-xs font-bold text-gray-900">{__('Auto-Submit on Publish', 'digispot-ai')}</h3>
                <span
                  className={`px-2 py-0.2 text-3xs font-bold rounded-full ${
                    config?.enabled
                      ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                      : 'bg-gray-100 text-gray-600'
                  }`}
                >
                  {config?.enabled ? __('Active', 'digispot-ai') : __('Disabled', 'digispot-ai')}
                </span>
              </div>
              <p className="text-xs text-gray-500">
                {__('Automatically ping IndexNow search engines whenever posts or pages are created or modified.', 'digispot-ai')}
              </p>
            </div>
            <Switch checked={!!config?.enabled} onCheckedChange={toggleEnabled} disabled={saving || !config} />
          </div>

          {/* Verification Key */}
          <div className="space-y-2">
            <h3 className="text-xs font-bold text-gray-900 uppercase tracking-wide">{__('Verification Key URL', 'digispot-ai')}</h3>
            <p className="text-xs text-gray-500">
              {__('Search engines verify domain ownership via your automatically hosted key file:', 'digispot-ai')}
            </p>
            <div className="flex items-center gap-2 bg-gray-50 border border-gray-200 rounded-lg p-2.5">
              <code className="text-xs text-gray-800 flex-1 break-all font-mono">
                {config?.key_file_url || 'https://yoursite.com/key.txt'}
              </code>
              <button
                type="button"
                onClick={copyKeyUrl}
                className="shrink-0 inline-flex items-center gap-1 px-2.5 py-1 text-2xs font-semibold bg-white text-gray-700 border border-gray-200 rounded-md hover:bg-gray-50 hover:text-brand-600 transition-colors shadow-2xs"
                title={__('Copy Key URL', 'digispot-ai')}
              >
                {copied ? <CheckCircle size={13} className="text-emerald-600" /> : <Copy size={13} />}
                {copied ? __('Copied', 'digispot-ai') : __('Copy', 'digispot-ai')}
              </button>
            </div>
          </div>

          {/* Manual URL Submission */}
          <div className="space-y-2 pt-4 border-t border-gray-100">
            <div className="flex items-center justify-between">
              <h3 className="text-xs font-bold text-gray-900 uppercase tracking-wide">{__('Manual URL Submission', 'digispot-ai')}</h3>
              <span className="text-3xs text-gray-400">{__('One URL per line', 'digispot-ai')}</span>
            </div>
            <textarea
              rows={4}
              value={urlInput}
              onChange={(e) => setUrlInput(e.target.value)}
              placeholder="https://yoursite.com/new-blog-post&#10;https://yoursite.com/updated-service-page"
              className="w-full border border-gray-300 rounded-lg px-3 py-2 text-xs font-mono focus:outline-none focus:ring-2 focus:ring-brand-500/30 focus:border-brand-500 text-gray-800 placeholder-gray-400"
            />
            <div className="flex items-center justify-between pt-1">
              <button
                type="button"
                onClick={handleSubmit}
                disabled={saving || !urlInput.trim()}
                className="inline-flex items-center gap-1.5 px-4 py-2 bg-brand-500 text-white text-xs font-semibold rounded-lg hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs disabled:opacity-50 transition-all duration-150 shadow-2xs cursor-pointer"
              >
                {saving ? <Loader2 size={13} className="animate-spin" /> : <Zap size={13} />}
                {__('Submit URLs to IndexNow', 'digispot-ai')}
              </button>
            </div>

            {submitResult && (
              <div
                className={`mt-3 p-3 rounded-lg text-xs font-medium border flex items-center gap-2 ${
                  submitResult.success
                    ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                    : 'bg-rose-50 text-rose-800 border-rose-200'
                }`}
              >
                {submitResult.success ? (
                  <CheckCircle2 size={15} className="text-emerald-600 shrink-0" />
                ) : (
                  <Info size={15} className="text-rose-600 shrink-0" />
                )}
                <span>{submitResult.text}</span>
              </div>
            )}
          </div>
        </div>

        {/* Right Info & Status Card */}
        <div className="lg:col-span-4 space-y-4">
          <div className="bg-white border border-gray-200/90 rounded-xl p-5 shadow-xs space-y-4">
            <div className="flex items-center justify-between border-b border-gray-100 pb-3">
              <div className="flex items-center gap-2">
                <ShieldCheck size={16} className="text-brand-600" />
                <h3 className="text-xs font-bold text-gray-900 uppercase tracking-wide">{__('Connected Search Engines', 'digispot-ai')}</h3>
              </div>
              <span className="text-3xs font-semibold px-2 py-0.5 rounded-full bg-brand-50 text-brand-700 border border-brand-200">
                {__('IndexNow Protocol', 'digispot-ai')}
              </span>
            </div>

            <p className="text-2xs text-gray-600 leading-relaxed">
              {__('When you submit a URL to IndexNow, it is instantly shared across all participating search engines:', 'digispot-ai')}
            </p>

            <div className="space-y-2">
              {[
                { name: __('Microsoft Bing', 'digispot-ai'), status: __('Active & Pinging', 'digispot-ai'), region: 'Global' },
                { name: 'Yandex', status: __('Active & Pinging', 'digispot-ai'), region: 'Global' },
                { name: 'Seznam.cz', status: __('Active & Pinging', 'digispot-ai'), region: 'Europe' },
                { name: 'Naver', status: __('Active & Pinging', 'digispot-ai'), region: 'Asia' },
              ].map((engine) => (
                <div
                  key={engine.name}
                  className="flex items-center justify-between p-2.5 rounded-lg bg-gray-50/80 border border-gray-100"
                >
                  <div className="flex items-center gap-2">
                    <span className="h-2 w-2 rounded-full bg-emerald-500 animate-pulse" />
                    <div>
                      <p className="text-xs font-bold text-gray-900">{engine.name}</p>
                      <p className="text-3xs text-gray-500">{engine.region}</p>
                    </div>
                  </div>
                  <span className="text-3xs font-semibold text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded border border-emerald-200">
                    {engine.status}
                  </span>
                </div>
              ))}
            </div>

            <div className="p-3 rounded-lg bg-brand-50/60 border border-brand-100">
              <div className="flex items-start gap-2">
                <Info size={14} className="text-brand-600 mt-0.5 shrink-0" />
                <p className="text-3xs text-brand-900 leading-relaxed">
                  {__('IndexNow eliminates the delay of waiting for search engine crawlers to discover new content. Changes are indexed within minutes.', 'digispot-ai')}
                </p>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
