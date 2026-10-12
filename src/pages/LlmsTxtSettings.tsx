import React, { useState, useEffect, useMemo } from 'react';
import {
  FileText,
  Save,
  RotateCcw,
  ExternalLink,
  Copy,
  Check,
  RefreshCw,
  ShieldCheck,
  Zap,
  Globe,
  CheckCircle2,
  FileCode,
  Download,
  Bot,
  BookOpen,
} from 'lucide-react';
import { toUserApiMessage } from '../api/apiErrors';
import { getLlmsTxtPreview, getLlmsTxtSettings, purgeLlmsTxtCache, saveLlmsTxtSettings } from '../api/llmsTxtApi';
import { PageHeader } from '../components/ui/page-header';
import AppNotice from '../components/ui/app-notice';
import { ListSkeleton } from '../components/ui/skeleton';
import { __, _x, sprintf } from '@wordpress/i18n';
import { interpolate } from '../lib/i18n';

interface LlmsTxtSettings {
  enabled: boolean;
  include_all_posts: boolean;
  include_custom_types: boolean;
}

type PreviewTab = 'raw' | 'crawler' | 'spec';

const LlmsTxtSettings: React.FC = () => {
  const [settings, setSettings] = useState<LlmsTxtSettings>({
    enabled: true,
    include_all_posts: true,
    include_custom_types: true,
  });
  const [originalSettings, setOriginalSettings] = useState<LlmsTxtSettings>({
    enabled: true,
    include_all_posts: true,
    include_custom_types: true,
  });
  const [isLoading, setIsLoading] = useState(true);
  const [isSaving, setIsSaving] = useState(false);
  const [isRefreshingPreview, setIsRefreshingPreview] = useState(false);
  const [copiedUrl, setCopiedUrl] = useState(false);
  const [copiedContent, setCopiedContent] = useState(false);
  const [hasUnsavedChanges, setHasUnsavedChanges] = useState(false);
  const [notice, setNotice] = useState<{ variant: 'success' | 'error'; message: string } | null>(null);
  const [preview, setPreview] = useState<string | null>(null);
  const [previewError, setPreviewError] = useState<string | null>(null);
  // Set when the saved settings could not be read: the page then shows defaults,
  // so saving is blocked until a retry succeeds (it would overwrite real settings).
  const [loadError, setLoadError] = useState<string | null>(null);
  const [activeTab, setActiveTab] = useState<PreviewTab>('raw');

  const llmsUrl = `${window.location.origin}/llms.txt`;

  const loadPreview = async (enabled: boolean) => {
    if (!enabled) {
      setPreview(null);
      setPreviewError(null);
      return;
    }
    setIsRefreshingPreview(true);
    try {
      setPreview(await getLlmsTxtPreview());
      setPreviewError(null);
    } catch (error) {
      setPreview(null);
      setPreviewError(toUserApiMessage(error));
    } finally {
      setIsRefreshingPreview(false);
    }
  };

  // Load settings from WordPress API
  const loadSettings = async () => {
    setIsLoading(true);
    try {
      const data = await getLlmsTxtSettings();
      const loadedSettings = {
        enabled: data.llms_txt_enabled !== undefined ? data.llms_txt_enabled : true,
        include_all_posts: data.llms_txt_include_all_posts !== undefined ? data.llms_txt_include_all_posts : true,
        include_custom_types: data.llms_txt_include_custom_types !== undefined ? data.llms_txt_include_custom_types : true,
      };
      setSettings(loadedSettings);
      setOriginalSettings(loadedSettings);
      setLoadError(null);
      await loadPreview(loadedSettings.enabled);
    } catch (error) {
      console.error('Error loading llms.txt settings:', error);
      const message = toUserApiMessage(error);
      setLoadError(message);
      setPreviewError(message);
    } finally {
      setIsLoading(false);
    }
  };

  useEffect(() => {
    loadSettings();
    // eslint-disable-next-line react-hooks/exhaustive-deps -- load once on mount; Retry calls it again.
  }, []);

  // Detect changes
  useEffect(() => {
    setHasUnsavedChanges(JSON.stringify(settings) !== JSON.stringify(originalSettings));
  }, [settings, originalSettings]);

  // Warn before leaving with unsaved changes
  useEffect(() => {
    const handleBeforeUnload = (e: BeforeUnloadEvent) => {
      if (hasUnsavedChanges) {
        e.preventDefault();
        e.returnValue = '';
      }
    };

    window.addEventListener('beforeunload', handleBeforeUnload);
    return () => window.removeEventListener('beforeunload', handleBeforeUnload);
  }, [hasUnsavedChanges]);

  const handleSave = async () => {
    if (loadError) return;
    setIsSaving(true);
    setNotice(null);

    try {
      await saveLlmsTxtSettings({
        llms_txt_enabled: settings.enabled,
        llms_txt_include_all_posts: settings.include_all_posts,
        llms_txt_include_custom_types: settings.include_custom_types,
      });
      setOriginalSettings(settings);
      setNotice({ variant: 'success', message: __('llms.txt configuration saved successfully. Cache has been purged.', 'digispot-ai') });

      // Clear cache after saving (best effort: the save already succeeded).
      await purgeLlmsTxtCache().catch((error) => console.error('Error purging llms.txt cache:', error));
      await loadPreview(settings.enabled);
    } catch (error) {
      console.error('Error saving llms.txt settings:', error);
      setNotice({ variant: 'error', message: toUserApiMessage(error) });
    } finally {
      setIsSaving(false);
    }
  };

  const handleReset = () => {
    setSettings(originalSettings);
    setNotice(null);
  };

  const handleToggle = (key: keyof LlmsTxtSettings) => {
    setSettings(prev => ({ ...prev, [key]: !prev[key] }));
    setNotice(null);
  };

  const copyUrlToClipboard = () => {
    navigator.clipboard.writeText(llmsUrl);
    setCopiedUrl(true);
    setTimeout(() => setCopiedUrl(false), 2000);
  };

  const copyContentToClipboard = () => {
    if (!preview) return;
    navigator.clipboard.writeText(preview);
    setCopiedContent(true);
    setTimeout(() => setCopiedContent(false), 2000);
  };

  const downloadFile = () => {
    if (!preview) return;
    const element = document.createElement('a');
    const file = new Blob([preview], { type: 'text/plain;charset=utf-8' });
    element.href = URL.createObjectURL(file);
    element.download = 'llms.txt';
    document.body.appendChild(element);
    element.click();
    document.body.removeChild(element);
  };

  // Compute live statistics from preview text
  const previewStats = useMemo(() => {
    if (!preview) return { lines: 0, links: 0, bytes: 0, sizeLabel: __('0 B', 'digispot-ai') };
    const lines = preview.split('\n').length;
    const linkMatches = preview.match(/\[.*?\]\((https?:\/\/.*?)\)/g) || [];
    const bytes = new Blob([preview]).size;
    const sizeLabel = bytes < 1024 ? `${bytes} B` : `${(bytes / 1024).toFixed(1)} KB`;
    return {
      lines,
      links: linkMatches.length,
      bytes,
      sizeLabel,
    };
  }, [preview]);

  // Parse sections for AI Crawler view
  const parsedSections = useMemo(() => {
    if (!preview) return [];
    const lines = preview.split('\n');
    const sections: Array<{ title: string; desc?: string; links: Array<{ title: string; url: string; desc?: string }> }> = [];
    let currentSection: { title: string; desc?: string; links: Array<{ title: string; url: string; desc?: string }> } = {
      title: __('General', 'digispot-ai'),
      links: [],
    };

    lines.forEach((line) => {
      const trimmed = line.trim();
      if (trimmed.startsWith('# ')) {
        currentSection.title = trimmed.replace('# ', '');
      } else if (trimmed.startsWith('## ')) {
        if (currentSection.links.length > 0 || currentSection.desc) {
          sections.push(currentSection);
        }
        currentSection = {
          title: trimmed.replace('## ', ''),
          links: [],
        };
      } else if (trimmed.startsWith('> ')) {
        currentSection.desc = trimmed.replace('> ', '');
      } else if (trimmed.startsWith('- [')) {
        const linkMatch = trimmed.match(/- \[(.*?)\]\((.*?)\)(?:: (.*))?/);
        if (linkMatch) {
          currentSection.links.push({
            title: linkMatch[1],
            url: linkMatch[2],
            desc: linkMatch[3],
          });
        }
      }
    });

    if (currentSection.links.length > 0 || currentSection.desc) {
      sections.push(currentSection);
    }
    return sections;
  }, [preview]);

  if (isLoading) {
    return (
      <div className="space-y-4">
        <PageHeader
          title="llms.txt"
          description={__('Configure AI crawler content discovery and markdown documentation', 'digispot-ai')}
          icon={<FileText size={18} className="text-brand-600" />}
        />
        <div className="bg-white rounded-xl border border-gray-200/90 p-6 shadow-2xs">
          <ListSkeleton rows={4} />
        </div>
      </div>
    );
  }

  return (
    <div className="space-y-4">
      <PageHeader
        title="llms.txt"
        description={__('Serve a markdown index of your site at /llms.txt, following the llmstxt.org proposal. Optional: AI search engines rely on your pages, sitemap and robots.txt; few say they read llms.txt yet.', 'digispot-ai')}
        icon={<FileText size={18} className="text-brand-600" />}
        actions={
          settings.enabled ? (
            <a
              href="/llms.txt"
              target="_blank"
              rel="noopener noreferrer"
              className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-gray-700 bg-white hover:bg-gray-50 rounded-lg transition-colors border border-gray-300 shadow-2xs"
            >
              <span>{__('View /llms.txt', 'digispot-ai')}</span>
              <ExternalLink size={12} className="text-gray-400" />
            </a>
          ) : undefined
        }
      />

      {loadError && (
        <AppNotice
          variant="error"
          title={__('Could not load your llms.txt settings', 'digispot-ai')}
          message={sprintf(_x('%s. Saving is paused so the defaults shown here cannot replace your real settings.', '%s: error message', 'digispot-ai'), loadError.replace(/[.\s]+$/, ''))}
          action={{ label: __('Retry', 'digispot-ai'), onClick: loadSettings }}
        />
      )}

      {notice && (
        <AppNotice
          variant={notice.variant}
          message={notice.message}
          onDismiss={() => setNotice(null)}
        />
      )}

      {/* Endpoint Live Status Strip */}
      <div className="bg-white rounded-xl border border-gray-200/90 p-4 shadow-2xs flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div className="flex items-center gap-3.5 min-w-0">
          <div className="w-10 h-10 rounded-lg bg-brand-50 text-brand-600 flex items-center justify-center shrink-0 border border-brand-100/80">
            <Globe size={20} />
          </div>
          <div className="min-w-0">
            <div className="flex items-center gap-2">
              <span className="text-xs font-bold text-gray-900">{__('Endpoint Status', 'digispot-ai')}</span>
              <span
                className={`inline-flex items-center px-2 py-0.2 rounded-full text-3xs font-semibold ${
                  settings.enabled
                    ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                    : 'bg-gray-100 text-gray-600 border border-gray-200'
                }`}
              >
                {settings.enabled ? __('● Active', 'digispot-ai') : __('○ Disabled', 'digispot-ai')}
              </span>
              <span className="text-2xs text-gray-400">·</span>
              <span className="text-2xs text-gray-500 font-medium">{__('Standard: llmstxt.org v0.1', 'digispot-ai')}</span>
            </div>
            <p className="text-xs font-mono text-gray-600 truncate mt-0.5 select-all">{llmsUrl}</p>
          </div>
        </div>
        <div className="flex items-center gap-2 shrink-0 self-end sm:self-center">
          <button
            type="button"
            onClick={copyUrlToClipboard}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-gray-700 bg-gray-50 hover:bg-gray-100 rounded-lg transition-colors border border-gray-200 shadow-2xs"
          >
            {copiedUrl ? (
              <>
                <Check size={13} className="text-emerald-600" />
                <span className="text-emerald-700">{__('Copied', 'digispot-ai')}</span>
              </>
            ) : (
              <>
                <Copy size={13} className="text-gray-500" />
                <span>{__('Copy URL', 'digispot-ai')}</span>
              </>
            )}
          </button>
          {settings.enabled && (
            <a
              href="/llms.txt"
              target="_blank"
              rel="noopener noreferrer"
              className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-brand-700 bg-brand-50 hover:bg-brand-100 rounded-lg transition-colors border border-brand-200 shadow-2xs"
            >
              <span>{__('Open in Browser', 'digispot-ai')}</span>
              <ExternalLink size={13} />
            </a>
          )}
        </div>
      </div>

      {/* Main Studio Grid */}
      <div className="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
        {/* Left Column: Settings Cards (5 cols) */}
        <div className="lg:col-span-5 space-y-4">
          <div className="bg-white rounded-card border border-gray-200 shadow-card overflow-hidden">
            <div className="px-4 py-3 bg-gray-50/70 border-b border-gray-200/80 flex items-center justify-between">
              <h2 className="text-xs font-bold uppercase tracking-wider text-gray-700">{__('Content Discovery Settings', 'digispot-ai')}</h2>
              <span className="text-3xs font-semibold text-gray-500 bg-gray-200/70 px-2 py-0.5 rounded">{__('Scope', 'digispot-ai')}</span>
            </div>

            <div className="p-4 space-y-4">
              {/* Setting 1: Enable Endpoint */}
              <div className="flex items-start justify-between gap-3 pb-3.5 border-b border-gray-100">
                <div className="flex-1 min-w-0">
                  <label htmlFor="llms-active-toggle" className="text-xs font-bold text-gray-900 cursor-pointer block">
                    {__('Publish /llms.txt', 'digispot-ai')}
                  </label>
                  <p className="text-2xs text-gray-500 mt-0.5 leading-relaxed">
                    {__('Serves /llms.txt (a short index of your key pages with descriptions) and /llms-full.txt (the text of those pages) for AI tools that read them.', 'digispot-ai')}
                  </p>
                </div>
                <button
                  id="llms-active-toggle"
                  type="button"
                  role="switch"
                  aria-checked={settings.enabled}
                  onClick={() => handleToggle('enabled')}
                  className={`relative inline-flex h-5 w-9 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-hidden ${
                    settings.enabled ? 'bg-brand-500' : 'bg-gray-200'
                  }`}
                >
                  <span
                    className={`pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow-xs transition duration-200 ease-in-out ${
                      settings.enabled ? 'translate-x-4' : 'translate-x-0'
                    }`}
                  />
                </button>
              </div>

              {/* Setting 2: Include All Posts */}
              <div className="flex items-start justify-between gap-3 pb-3.5 border-b border-gray-100">
                <div className="flex-1 min-w-0">
                  <label htmlFor="llms-posts-toggle" className="text-xs font-bold text-gray-900 cursor-pointer block">
                    {__('Include All Published Posts', 'digispot-ai')}
                  </label>
                  <p className="text-2xs text-gray-500 mt-0.5 leading-relaxed">
                    {__('llms.txt always lists your newest 50 posts. When on, llms-full.txt carries the text of every published post instead of the newest 50.', 'digispot-ai')}
                  </p>
                </div>
                <button
                  id="llms-posts-toggle"
                  type="button"
                  role="switch"
                  aria-checked={settings.include_all_posts}
                  disabled={!settings.enabled}
                  onClick={() => handleToggle('include_all_posts')}
                  className={`relative inline-flex h-5 w-9 shrink-0 rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-hidden ${
                    settings.enabled
                      ? settings.include_all_posts
                        ? 'bg-brand-500 cursor-pointer'
                        : 'bg-gray-200 cursor-pointer'
                      : 'bg-gray-100 cursor-not-allowed opacity-50'
                  }`}
                >
                  <span
                    className={`pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow-xs transition duration-200 ease-in-out ${
                      settings.include_all_posts ? 'translate-x-4' : 'translate-x-0'
                    }`}
                  />
                </button>
              </div>

              {/* Setting 3: Include Custom Post Types */}
              <div className="flex items-start justify-between gap-3">
                <div className="flex-1 min-w-0">
                  <label htmlFor="llms-cpt-toggle" className="text-xs font-bold text-gray-900 cursor-pointer block">
                    {__('Include Custom Post Types', 'digispot-ai')}
                  </label>
                  <p className="text-2xs text-gray-500 mt-0.5 leading-relaxed">
                    {__('Includes custom post types such as portfolio entries and services. WooCommerce products are always listed.', 'digispot-ai')}
                  </p>
                </div>
                <button
                  id="llms-cpt-toggle"
                  type="button"
                  role="switch"
                  aria-checked={settings.include_custom_types}
                  disabled={!settings.enabled}
                  onClick={() => handleToggle('include_custom_types')}
                  className={`relative inline-flex h-5 w-9 shrink-0 rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-hidden ${
                    settings.enabled
                      ? settings.include_custom_types
                        ? 'bg-brand-500 cursor-pointer'
                        : 'bg-gray-200 cursor-pointer'
                      : 'bg-gray-100 cursor-not-allowed opacity-50'
                  }`}
                >
                  <span
                    className={`pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow-xs transition duration-200 ease-in-out ${
                      settings.include_custom_types ? 'translate-x-4' : 'translate-x-0'
                    }`}
                  />
                </button>
              </div>
            </div>
          </div>

          {/* Automated Guardrails & Quality Controls */}
          <div className="bg-white rounded-xl border border-gray-200/90 p-4 shadow-2xs space-y-3">
            <h3 className="text-2xs font-bold uppercase tracking-wider text-gray-500">{__('Built-in Quality Safeguards', 'digispot-ai')}</h3>
            <div className="space-y-2 text-xs text-gray-600">
              <div className="flex items-start gap-2">
                <ShieldCheck size={14} className="text-emerald-600 shrink-0 mt-0.5" />
                <span>{interpolate(__('<strong>Noindex Filter:</strong> Lists only what your XML sitemap lists: <code>noindex</code>, canonicalised and excluded pages stay out.', 'digispot-ai'), { strong: (c) => <strong className="text-gray-900 font-semibold">{c}</strong>, code: (c) => <code className="text-3xs bg-gray-100 px-1 py-0.2 rounded font-mono">{c}</code> })}</span>
              </div>
              <div className="flex items-start gap-2">
                <Zap size={14} className="text-amber-500 shrink-0 mt-0.5" />
                <span>{interpolate(__('<strong>Auto-Purge:</strong> Rebuilt after you publish, update or unpublish content.', 'digispot-ai'), { strong: (c) => <strong className="text-gray-900 font-semibold">{c}</strong> })}</span>
              </div>
              <div className="flex items-start gap-2">
                <CheckCircle2 size={14} className="text-brand-500 shrink-0 mt-0.5" />
                <span>{interpolate(__('<strong>Sitemap Reference:</strong> Your XML sitemap and llms-full.txt are linked under Optional.', 'digispot-ai'), { strong: (c) => <strong className="text-gray-900 font-semibold">{c}</strong> })}</span>
              </div>
            </div>
          </div>
        </div>

        {/* Right Column: Live Markdown Studio with Tabs (7 cols) */}
        <div className="lg:col-span-7">
          <div className="bg-white rounded-card border border-gray-200 shadow-card overflow-hidden flex flex-col">
            {/* Studio Header Toolbar */}
            <div className="px-4 py-2.5 bg-gray-50/80 border-b border-gray-200/80 flex flex-wrap items-center justify-between gap-2">
              {/* Tab Selector */}
              <div className="flex items-center gap-1 bg-gray-200/60 p-0.5 rounded-lg">
                <button
                  type="button"
                  onClick={() => setActiveTab('raw')}
                  className={`inline-flex items-center gap-1 px-2.5 py-1 rounded-md text-xs font-semibold transition-all ${
                    activeTab === 'raw'
                      ? 'bg-white text-gray-900 shadow-2xs'
                      : 'text-gray-600 hover:text-gray-900'
                  }`}
                >
                  <FileCode size={12} />
                  <span>{__('Raw Markdown', 'digispot-ai')}</span>
                </button>
                <button
                  type="button"
                  onClick={() => setActiveTab('crawler')}
                  className={`inline-flex items-center gap-1 px-2.5 py-1 rounded-md text-xs font-semibold transition-all ${
                    activeTab === 'crawler'
                      ? 'bg-white text-gray-900 shadow-2xs'
                      : 'text-gray-600 hover:text-gray-900'
                  }`}
                >
                  <Bot size={12} />
                  <span>{__('AI Crawler View', 'digispot-ai')}</span>
                </button>
                <button
                  type="button"
                  onClick={() => setActiveTab('spec')}
                  className={`inline-flex items-center gap-1 px-2.5 py-1 rounded-md text-xs font-semibold transition-all ${
                    activeTab === 'spec'
                      ? 'bg-white text-gray-900 shadow-2xs'
                      : 'text-gray-600 hover:text-gray-900'
                  }`}
                >
                  <BookOpen size={12} />
                  <span>{__('Spec', 'digispot-ai')}</span>
                </button>
              </div>

              {/* Actions */}
              <div className="flex items-center gap-1.5">
                <button
                  type="button"
                  onClick={() => loadPreview(true)}
                  disabled={isRefreshingPreview || !settings.enabled}
                  title={__('Refresh Preview', 'digispot-ai')}
                  className="p-1.5 text-gray-500 hover:text-gray-800 bg-white hover:bg-gray-100 rounded-md border border-gray-200 transition-colors shadow-2xs disabled:opacity-50"
                >
                  <RefreshCw size={13} className={isRefreshingPreview ? 'animate-spin' : ''} />
                </button>
                <button
                  type="button"
                  onClick={downloadFile}
                  disabled={!preview || !settings.enabled}
                  title={__('Download llms.txt file', 'digispot-ai')}
                  className="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-semibold text-gray-700 bg-white hover:bg-gray-50 rounded-md border border-gray-200 transition-colors shadow-2xs disabled:opacity-50"
                >
                  <Download size={12} />
                  <span>{__('Download', 'digispot-ai')}</span>
                </button>
                <button
                  type="button"
                  onClick={copyContentToClipboard}
                  disabled={!preview || !settings.enabled}
                  className="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-semibold text-brand-700 bg-brand-50 hover:bg-brand-100 rounded-md border border-brand-200 transition-colors shadow-2xs disabled:opacity-50"
                >
                  {copiedContent ? (
                    <>
                      <Check size={12} className="text-emerald-600" />
                      <span className="text-emerald-700">{__('Copied', 'digispot-ai')}</span>
                    </>
                  ) : (
                    <>
                      <Copy size={12} />
                      <span>{__('Copy', 'digispot-ai')}</span>
                    </>
                  )}
                </button>
              </div>
            </div>

            {/* Tab 1: Raw Markdown Editor Preview with Line Numbers */}
            {activeTab === 'raw' && (
              <div className="bg-gray-900 text-gray-200 font-mono text-xs leading-relaxed min-h-[340px] max-h-[480px] overflow-auto scrollbar-thin p-4">
                {previewError ? (
                  <div className="flex flex-col items-center justify-center py-16 text-center text-amber-400 gap-2 font-sans">
                    <p className="text-xs">{previewError}</p>
                  </div>
                ) : !settings.enabled ? (
                  <div className="flex flex-col items-center justify-center py-16 text-center text-gray-500 gap-2 font-sans">
                    <FileText size={28} className="text-gray-600" />
                    <p className="text-xs font-semibold">{__('llms.txt is currently disabled.', 'digispot-ai')}</p>
                    <p className="text-2xs text-gray-600">{__('Enable the toggle on the left to generate your file.', 'digispot-ai')}</p>
                  </div>
                ) : preview ? (
                  <div className="flex">
                    <div className="select-none pr-4 text-gray-600 text-right border-r border-gray-800 font-mono text-xs space-y-0">
                      {preview.split('\n').map((_, index) => (
                        <div key={index} className="leading-relaxed">{index + 1}</div>
                      ))}
                    </div>
                    <div className="pl-4 whitespace-pre-wrap break-words flex-1 font-mono text-xs text-gray-200">
                      {preview}
                    </div>
                  </div>
                ) : (
                  <div className="flex justify-center items-center py-16 text-gray-500">
                    <div className="animate-spin rounded-full h-6 w-6 border-2 border-gray-400 border-t-transparent"></div>
                  </div>
                )}
              </div>
            )}

            {/* Tab 2: AI Crawler Simulator (Semantic Structured View) */}
            {activeTab === 'crawler' && (
              <div className="p-4 bg-gray-50/50 min-h-[340px] max-h-[480px] overflow-auto space-y-4">
                <div className="bg-brand-50/70 border border-brand-100 rounded-lg p-3 text-xs text-brand-900 flex items-start gap-2">
                  <Bot size={16} className="text-brand-600 shrink-0 mt-0.5" />
                  <p>
                    {interpolate(__('This is the structure an AI tool that reads <code>/llms.txt</code> sees: sections and the pages in each.', 'digispot-ai'), { code: (c) => <code className="text-3xs font-mono bg-white px-1 py-0.5 rounded">{c}</code> })}
                  </p>
                </div>

                {parsedSections.map((sec, idx) => (
                  <div key={idx} className="bg-white border border-gray-200 rounded-card shadow-card p-3.5 space-y-2">
                    <h4 className="text-xs font-bold text-gray-900">{sec.title}</h4>
                    {sec.desc && <p className="text-2xs text-gray-600 italic bg-gray-50 p-2 rounded">{sec.desc}</p>}
                    {sec.links.length > 0 && (
                      <ul className="space-y-1.5 pt-1">
                        {sec.links.map((link, lIdx) => (
                          <li key={lIdx} className="text-xs flex items-baseline justify-between gap-2 border-b border-gray-100 pb-1">
                            <span className="font-semibold text-brand-600 truncate">{link.title}</span>
                            <span className="text-3xs font-mono text-gray-400 truncate max-w-[200px]">{link.url}</span>
                          </li>
                        ))}
                      </ul>
                    )}
                  </div>
                ))}
              </div>
            )}

            {/* Tab 3: Spec Guidelines */}
            {activeTab === 'spec' && (
              <div className="p-5 bg-white min-h-[340px] max-h-[480px] overflow-auto space-y-4 text-xs text-gray-700 leading-relaxed">
                <div>
                  <h4 className="font-bold text-gray-900 text-sm">{__('About the llms.txt standard', 'digispot-ai')}</h4>
                  <p className="text-gray-600 mt-1">
                    {interpolate(__('A proposed companion to <code>robots.txt</code>: <code2>llms.txt</code2> gives AI tools a short markdown map of your site with links to its key pages. It does not control crawling; use robots.txt for that.', 'digispot-ai'), { code: (c) => <code className="bg-gray-100 px-1 py-0.2 rounded font-mono text-3xs">{c}</code>, code2: (c) => <code className="bg-gray-100 px-1 py-0.2 rounded font-mono text-3xs">{c}</code> })}
                  </p>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2">
                  <div className="p-3 bg-gray-50 rounded-lg border border-gray-200">
                    <p className="font-bold text-gray-900 mb-1">{__('# Title & Summary', 'digispot-ai')}</p>
                    <p className="text-2xs text-gray-600">{__('The root H1 header defines the website or brand name, followed by a blockquote summary.', 'digispot-ai')}</p>
                  </div>
                  <div className="p-3 bg-gray-50 rounded-lg border border-gray-200">
                    <p className="font-bold text-gray-900 mb-1">{__('## Section Headings', 'digispot-ai')}</p>
                    <p className="text-2xs text-gray-600">{__('H2 headers group key content into logical sections (Articles, Pages, Products).', 'digispot-ai')}</p>
                  </div>
                </div>
              </div>
            )}

            {/* Live Stats Footer Bar */}
            <div className="px-4 py-2 bg-gray-50 border-t border-gray-200 flex flex-wrap items-center justify-between gap-3 text-2xs text-gray-500 font-mono">
              <div className="flex items-center gap-3">
                <span>{interpolate(sprintf(_x('Lines: <strong>%s</strong>', '%s: lines', 'digispot-ai'), previewStats.lines), { strong: (c) => <strong className="text-gray-700 font-bold">{c}</strong> })}</span>
                <span>•</span>
                <span>{interpolate(sprintf(_x('Links: <strong>%s</strong>', '%s: links', 'digispot-ai'), previewStats.links), { strong: (c) => <strong className="text-gray-700 font-bold">{c}</strong> })}</span>
                <span>•</span>
                <span>{interpolate(sprintf(_x('Size: <strong>%s</strong>', '%s: size label', 'digispot-ai'), previewStats.sizeLabel), { strong: (c) => <strong className="text-gray-700 font-bold">{c}</strong> })}</span>
              </div>
              {preview && (
                <div className="flex items-center gap-1.5 text-emerald-600 font-semibold font-sans">
                  <CheckCircle2 size={13} />
                  <span>{__('Valid llms.txt Syntax', 'digispot-ai')}</span>
                </div>
              )}
            </div>
          </div>
        </div>
      </div>

      {/* Bottom Sticky Action Strip when unsaved changes exist */}
      <div className="bg-white rounded-xl border border-gray-200/90 p-3.5 shadow-2xs flex items-center justify-between gap-4">
        <div>
          {hasUnsavedChanges ? (
            <p className="text-xs text-amber-600 font-semibold flex items-center gap-1.5">
              <span className="w-2 h-2 rounded-full bg-amber-500 animate-pulse"></span>
              {__('You have unsaved changes', 'digispot-ai')}
            </p>
          ) : loadError ? (
            <p className="text-xs text-red-700 font-medium">{__('Settings could not be loaded', 'digispot-ai')}</p>
          ) : (
            <p className="text-xs text-gray-500 font-medium">{__('Configuration is synchronized with server', 'digispot-ai')}</p>
          )}
        </div>
        <div className="flex items-center gap-2">
          <button
            type="button"
            onClick={handleReset}
            disabled={!hasUnsavedChanges || isSaving}
            className={`inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-colors ${
              hasUnsavedChanges && !isSaving
                ? 'text-gray-700 bg-gray-50 hover:bg-gray-100 border border-gray-300 shadow-2xs cursor-pointer'
                : 'text-gray-400 bg-gray-50 border border-gray-200 cursor-not-allowed opacity-50'
            }`}
          >
            <RotateCcw size={13} />
            <span>{__('Discard', 'digispot-ai')}</span>
          </button>
          <button
            type="button"
            onClick={handleSave}
            disabled={!hasUnsavedChanges || isSaving || !!loadError}
            className={`inline-flex items-center gap-1.5 px-4 py-1.5 rounded-lg text-xs font-semibold transition-all shadow-2xs ${
              hasUnsavedChanges && !isSaving
                ? 'bg-brand-500 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs text-white cursor-pointer transition-all duration-150'
                : 'bg-gray-100 text-gray-400 border border-gray-200 cursor-not-allowed opacity-50'
            }`}
          >
            {isSaving ? (
              <>
                <div className="animate-spin rounded-full h-3.5 w-3.5 border-2 border-white border-t-transparent"></div>
                <span>{__('Saving…', 'digispot-ai')}</span>
              </>
            ) : (
              <>
                <Save size={13} />
                <span>{__('Save Changes', 'digispot-ai')}</span>
              </>
            )}
          </button>
        </div>
      </div>
    </div>
  );
};

export default LlmsTxtSettings;
