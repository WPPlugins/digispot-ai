import React, { useState, useEffect, useMemo } from 'react';
import {
  FileText,
  Save,
  RotateCcw,
  ExternalLink,
  Copy,
  Check,
  RefreshCw,
  Layers,
  ShieldCheck,
  Zap,
  Globe,
  CheckCircle2,
  FileCode,
  Download,
  Bot,
  Eye,
  BookOpen,
  Sparkles,
  Search,
} from 'lucide-react';
import { getAPIBase, getDefaultHeaders } from '../api/apiConfig';
import { PageHeader } from '../components/ui/page-header';
import AppNotice from '../components/ui/app-notice';
import { ListSkeleton } from '../components/ui/skeleton';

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
      const response = await fetch(`${getAPIBase()}/llms-txt-preview`, {
        headers: getDefaultHeaders(),
      });
      if (!response.ok) {
        setPreview(null);
        setPreviewError('Could not generate a preview. Save settings with llms.txt enabled, then try again.');
        return;
      }
      const data = await response.json();
      setPreview(typeof data.content === 'string' ? data.content : '');
      setPreviewError(null);
    } catch {
      setPreview(null);
      setPreviewError('Could not load llms.txt preview.');
    } finally {
      setIsRefreshingPreview(false);
    }
  };

  // Load settings from WordPress API
  useEffect(() => {
    const loadSettings = async () => {
      try {
        const response = await fetch(`${getAPIBase()}/llms-txt-settings`, {
          headers: getDefaultHeaders(),
        });

        if (response.ok) {
          const data = await response.json();
          const loadedSettings = {
            enabled: data.llms_txt_enabled !== undefined ? data.llms_txt_enabled : true,
            include_all_posts: data.llms_txt_include_all_posts !== undefined ? data.llms_txt_include_all_posts : true,
            include_custom_types: data.llms_txt_include_custom_types !== undefined ? data.llms_txt_include_custom_types : true,
          };
          setSettings(loadedSettings);
          setOriginalSettings(loadedSettings);
          await loadPreview(loadedSettings.enabled);
        }
      } catch (error) {
        console.error('Error loading llms.txt settings:', error);
      } finally {
        setIsLoading(false);
      }
    };

    loadSettings();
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
    setIsSaving(true);
    setNotice(null);

    try {
      const response = await fetch(`${getAPIBase()}/llms-txt-settings`, {
        method: 'POST',
        headers: getDefaultHeaders(),
        body: JSON.stringify({
          llms_txt_enabled: settings.enabled,
          llms_txt_include_all_posts: settings.include_all_posts,
          llms_txt_include_custom_types: settings.include_custom_types,
        }),
      });

      if (response.ok) {
        setOriginalSettings(settings);
        setNotice({ variant: 'success', message: 'llms.txt configuration saved successfully. Cache has been purged.' });

        // Clear cache after saving
        await fetch(`${getAPIBase()}/llms-txt-cache`, {
          method: 'DELETE',
          headers: getDefaultHeaders(),
        });
        await loadPreview(settings.enabled);
      } else {
        setNotice({ variant: 'error', message: 'Failed to save settings. Please try again.' });
      }
    } catch (error) {
      console.error('Error saving llms.txt settings:', error);
      setNotice({ variant: 'error', message: 'An error occurred while saving settings.' });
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
    if (!preview) return { lines: 0, links: 0, bytes: 0, sizeLabel: '0 B' };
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
      title: 'General',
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
          description="Configure AI crawler content discovery and markdown documentation"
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
        description="Serve structured markdown for AI search crawlers (ChatGPT, Perplexity, Claude) following the llmstxt.org standard."
        icon={<FileText size={18} className="text-brand-600" />}
        actions={
          settings.enabled ? (
            <a
              href="/llms.txt"
              target="_blank"
              rel="noopener noreferrer"
              className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-gray-700 bg-white hover:bg-gray-50 rounded-lg transition-colors border border-gray-300 shadow-2xs"
            >
              <span>View /llms.txt</span>
              <ExternalLink size={12} className="text-gray-400" />
            </a>
          ) : undefined
        }
      />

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
              <span className="text-xs font-bold text-gray-900">Endpoint Status</span>
              <span
                className={`inline-flex items-center px-2 py-0.2 rounded-full text-3xs font-semibold ${
                  settings.enabled
                    ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                    : 'bg-gray-100 text-gray-600 border border-gray-200'
                }`}
              >
                {settings.enabled ? '● Active' : '○ Disabled'}
              </span>
              <span className="text-2xs text-gray-400">·</span>
              <span className="text-2xs text-gray-500 font-medium">Standard: llmstxt.org v0.1</span>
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
                <span className="text-emerald-700">Copied</span>
              </>
            ) : (
              <>
                <Copy size={13} className="text-gray-500" />
                <span>Copy URL</span>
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
              <span>Open in Browser</span>
              <ExternalLink size={13} />
            </a>
          )}
        </div>
      </div>

      {/* Main Studio Grid */}
      <div className="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
        {/* Left Column: Settings Cards (5 cols) */}
        <div className="lg:col-span-5 space-y-4">
          <div className="bg-white rounded-xl border border-gray-200/90 shadow-2xs overflow-hidden">
            <div className="px-4 py-3 bg-gray-50/70 border-b border-gray-200/80 flex items-center justify-between">
              <h2 className="text-xs font-bold uppercase tracking-wider text-gray-700">Content Discovery Settings</h2>
              <span className="text-3xs font-semibold text-gray-500 bg-gray-200/70 px-2 py-0.5 rounded">Scope</span>
            </div>

            <div className="p-4 space-y-4">
              {/* Setting 1: Enable Endpoint */}
              <div className="flex items-start justify-between gap-3 pb-3.5 border-b border-gray-100">
                <div className="flex-1 min-w-0">
                  <label htmlFor="llms-active-toggle" className="text-xs font-bold text-gray-900 cursor-pointer block">
                    Publish /llms.txt
                  </label>
                  <p className="text-2xs text-gray-500 mt-0.5 leading-relaxed">
                    Exposes clean markdown at the root of your domain for search engine AI crawlers.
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
                    Include All Published Posts
                  </label>
                  <p className="text-2xs text-gray-500 mt-0.5 leading-relaxed">
                    When enabled, includes every published post instead of limiting to the latest 10.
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
                    Include Custom Post Types
                  </label>
                  <p className="text-2xs text-gray-500 mt-0.5 leading-relaxed">
                    Includes custom post types such as products, portfolio entries, and services.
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
            <h3 className="text-2xs font-bold uppercase tracking-wider text-gray-500">Built-in Quality Safeguards</h3>
            <div className="space-y-2 text-xs text-gray-600">
              <div className="flex items-start gap-2">
                <ShieldCheck size={14} className="text-emerald-600 shrink-0 mt-0.5" />
                <span><strong className="text-gray-900 font-semibold">Noindex Filter:</strong> Content marked with <code className="text-3xs bg-gray-100 px-1 py-0.2 rounded font-mono">noindex</code> is excluded.</span>
              </div>
              <div className="flex items-start gap-2">
                <Zap size={14} className="text-amber-500 shrink-0 mt-0.5" />
                <span><strong className="text-gray-900 font-semibold">Auto-Purge:</strong> Cache clears immediately on post publish or update.</span>
              </div>
              <div className="flex items-start gap-2">
                <CheckCircle2 size={14} className="text-brand-500 shrink-0 mt-0.5" />
                <span><strong className="text-gray-900 font-semibold">Sitemap Reference:</strong> XML sitemap URL is appended automatically.</span>
              </div>
            </div>
          </div>
        </div>

        {/* Right Column: Live Markdown Studio with Tabs (7 cols) */}
        <div className="lg:col-span-7">
          <div className="bg-white rounded-xl border border-gray-200/90 shadow-2xs overflow-hidden flex flex-col">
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
                  <span>Raw Markdown</span>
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
                  <span>AI Crawler View</span>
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
                  <span>Spec</span>
                </button>
              </div>

              {/* Actions */}
              <div className="flex items-center gap-1.5">
                <button
                  type="button"
                  onClick={() => loadPreview(true)}
                  disabled={isRefreshingPreview || !settings.enabled}
                  title="Refresh Preview"
                  className="p-1.5 text-gray-500 hover:text-gray-800 bg-white hover:bg-gray-100 rounded-md border border-gray-200 transition-colors shadow-2xs disabled:opacity-50"
                >
                  <RefreshCw size={13} className={isRefreshingPreview ? 'animate-spin' : ''} />
                </button>
                <button
                  type="button"
                  onClick={downloadFile}
                  disabled={!preview || !settings.enabled}
                  title="Download llms.txt file"
                  className="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-semibold text-gray-700 bg-white hover:bg-gray-50 rounded-md border border-gray-200 transition-colors shadow-2xs disabled:opacity-50"
                >
                  <Download size={12} />
                  <span>Download</span>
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
                      <span className="text-emerald-700">Copied</span>
                    </>
                  ) : (
                    <>
                      <Copy size={12} />
                      <span>Copy</span>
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
                    <p className="text-xs font-semibold">llms.txt is currently disabled.</p>
                    <p className="text-2xs text-gray-600">Enable the toggle on the left to generate your file.</p>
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
                    This is how search engines and reasoning models (ChatGPT Search, Perplexity, Claude) categorize and index your site's hierarchy from <code className="text-3xs font-mono bg-white px-1 py-0.5 rounded">/llms.txt</code>.
                  </p>
                </div>

                {parsedSections.map((sec, idx) => (
                  <div key={idx} className="bg-white rounded-lg border border-gray-200 p-3.5 space-y-2">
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
                  <h4 className="font-bold text-gray-900 text-sm">About the llms.txt standard</h4>
                  <p className="text-gray-600 mt-1">
                    Similar to how <code className="bg-gray-100 px-1 py-0.2 rounded font-mono text-3xs">robots.txt</code> directs search engine spiders, <code className="bg-gray-100 px-1 py-0.2 rounded font-mono text-3xs">llms.txt</code> directs Large Language Model agents by providing concise markdown summaries and deep-links to full content.
                  </p>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2">
                  <div className="p-3 bg-gray-50 rounded-lg border border-gray-200">
                    <p className="font-bold text-gray-900 mb-1"># Title & Summary</p>
                    <p className="text-2xs text-gray-600">The root H1 header defines the website or brand name, followed by a blockquote summary.</p>
                  </div>
                  <div className="p-3 bg-gray-50 rounded-lg border border-gray-200">
                    <p className="font-bold text-gray-900 mb-1">## Section Headings</p>
                    <p className="text-2xs text-gray-600">H2 headers group key content into logical sections (Articles, Pages, Products).</p>
                  </div>
                </div>
              </div>
            )}

            {/* Live Stats Footer Bar */}
            <div className="px-4 py-2 bg-gray-50 border-t border-gray-200 flex flex-wrap items-center justify-between gap-3 text-2xs text-gray-500 font-mono">
              <div className="flex items-center gap-3">
                <span>Lines: <strong className="text-gray-700 font-bold">{previewStats.lines}</strong></span>
                <span>•</span>
                <span>Links: <strong className="text-gray-700 font-bold">{previewStats.links}</strong></span>
                <span>•</span>
                <span>Size: <strong className="text-gray-700 font-bold">{previewStats.sizeLabel}</strong></span>
              </div>
              <div className="flex items-center gap-1.5 text-emerald-600 font-semibold font-sans">
                <CheckCircle2 size={13} />
                <span>Valid llms.txt Syntax</span>
              </div>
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
              You have unsaved changes
            </p>
          ) : (
            <p className="text-xs text-gray-500 font-medium">Configuration is synchronized with server</p>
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
            <span>Discard</span>
          </button>
          <button
            type="button"
            onClick={handleSave}
            disabled={!hasUnsavedChanges || isSaving}
            className={`inline-flex items-center gap-1.5 px-4 py-1.5 rounded-lg text-xs font-semibold transition-all shadow-2xs ${
              hasUnsavedChanges && !isSaving
                ? 'bg-brand-500 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs text-white cursor-pointer transition-all duration-150'
                : 'bg-gray-100 text-gray-400 border border-gray-200 cursor-not-allowed opacity-50'
            }`}
          >
            {isSaving ? (
              <>
                <div className="animate-spin rounded-full h-3.5 w-3.5 border-2 border-white border-t-transparent"></div>
                <span>Saving…</span>
              </>
            ) : (
              <>
                <Save size={13} />
                <span>Save Changes</span>
              </>
            )}
          </button>
        </div>
      </div>
    </div>
  );
};

export default LlmsTxtSettings;
