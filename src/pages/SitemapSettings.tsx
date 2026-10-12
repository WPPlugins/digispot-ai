import { useState, useEffect } from 'react';
import { Map, ExternalLink, Copy, CheckCircle2, ShieldCheck, Globe } from 'lucide-react';
import { GeneralSettings } from '../components/sitemap-settings/general-settings';
import { PostTypes } from '../components/sitemap-settings/post-types';
import { Taxonomy } from '../components/sitemap-settings/taxonomy';
import { ActionButtons } from '../components/sitemap-settings/action-buttons';
import { HtmlSitemapCard } from '../components/sitemap-settings/html-sitemap';
import {
  SitemapSectionTabs,
  type SitemapSectionId,
} from '../components/sitemap-settings/sidebar';
import { PageHeader } from '../components/ui/page-header';
import AppNotice from '../components/ui/app-notice';
import { ListSkeleton } from '../components/ui/skeleton';
import {
  loadSettings,
  handleSaveSettings,
  handleResetSettings,
  handleRegenerateSitemap,
  defaultSettings,
} from '../utils/sitemap-utils';
import { __ } from '@wordpress/i18n';
import { interpolate } from '../lib/i18n';

const DEFAULT_SUB_SITEMAPS = [
  { name: 'posts-sitemap.xml', desc: __('Published blog posts', 'digispot-ai') },
  { name: 'pages-sitemap.xml', desc: __('Published site pages', 'digispot-ai') },
  { name: 'categories-sitemap.xml', desc: __('Post categories', 'digispot-ai') },
  { name: 'tags-sitemap.xml', desc: __('Post tags', 'digispot-ai') },
];

function describeSitemapFile(filename: string): string {
  const labels: Record<string, string> = {
    'posts-sitemap.xml': __('Published blog posts', 'digispot-ai'),
    'pages-sitemap.xml': __('Published site pages', 'digispot-ai'),
    'categories-sitemap.xml': __('Post categories', 'digispot-ai'),
    'tags-sitemap.xml': __('Post tags', 'digispot-ai'),
    'local-sitemap.xml': __('Local SEO locations', 'digispot-ai'),
    'news-sitemap.xml': __('Google News', 'digispot-ai'),
    'video-sitemap.xml': __('Video content', 'digispot-ai'),
  };
  if (labels[filename]) return labels[filename];
  return filename.replace(/-sitemap(?:-\d+)?\.xml$/i, '').replace(/[-_]/g, ' ');
}

export default function SitemapSettings() {
  const [activeSection, setActiveSection] = useState<SitemapSectionId>('general');
  const [settings, setSettings] = useState(defaultSettings);
  const [isLoading, setIsLoading] = useState(true);
  const [isSaving, setIsSaving] = useState(false);
  const [isRegenerating, setIsRegenerating] = useState(false);
  const [originalSettings, setOriginalSettings] = useState(defaultSettings);
  const [hasUnsavedChanges, setHasUnsavedChanges] = useState(false);
  const [copied, setCopied] = useState(false);
  const [notice, setNotice] = useState<{ variant: 'success' | 'error'; message: string } | null>(null);
  const [subSitemaps, setSubSitemaps] = useState(DEFAULT_SUB_SITEMAPS);

  const sitemapUrl = `${window.location.origin}/sitemap.xml`;

  useEffect(() => {
    loadSettings(setSettings, setOriginalSettings, setIsLoading);
  }, []);

  useEffect(() => {
    setHasUnsavedChanges(JSON.stringify(settings) !== JSON.stringify(originalSettings));
  }, [settings, originalSettings]);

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

  const handleSettingChange = (key: string, value: unknown) => {
    setSettings((prev) => ({ ...prev, [key]: value }));
    setNotice(null);
  };

  const copySitemapUrl = () => {
    navigator.clipboard.writeText(sitemapUrl);
    setCopied(true);
    setTimeout(() => setCopied(false), 2000);
  };

  const onSave = async () => {
    setNotice(null);
    const ok = await handleSaveSettings(settings, setOriginalSettings, setIsSaving);
    setNotice(
      ok
        ? { variant: 'success', message: __('Sitemap settings saved. Your XML sitemap will automatically regenerate.', 'digispot-ai') }
        : { variant: 'error', message: __('Could not save settings. Please try again.', 'digispot-ai') },
    );
  };

  const onReset = async () => {
    setNotice(null);
    const ok = await handleResetSettings(setSettings, setOriginalSettings, setIsSaving);
    setNotice(
      ok
        ? { variant: 'success', message: __('Settings reset to defaults.', 'digispot-ai') }
        : { variant: 'error', message: __('Could not reset settings. Please try again.', 'digispot-ai') },
    );
  };

  const onRegenerate = async () => {
    setNotice(null);
    setIsRegenerating(true);
    const result = await handleRegenerateSitemap();
    setIsRegenerating(false);
    if (result.ok && result.children && result.children.length > 0) {
      setSubSitemaps(
        result.children.map((c) => ({
          name: c.filename,
          desc: describeSitemapFile(c.filename),
        })),
      );
    }
    setNotice({
      variant: result.ok ? 'success' : 'error',
      message: result.message,
    });
  };

  const renderActiveSection = () => {
    switch (activeSection) {
      case 'post-types':
        return <PostTypes settings={settings} onSettingChange={handleSettingChange} />;
      case 'taxonomy':
        return <Taxonomy settings={settings} onSettingChange={handleSettingChange} />;
      default:
        return <GeneralSettings settings={settings} onSettingChange={handleSettingChange} />;
    }
  };

  if (isLoading) {
    return (
      <div className="space-y-4">
        <PageHeader
          title={__('Sitemaps', 'digispot-ai')}
          description={__('Control what goes into your sitemap and how it is submitted to search engines.', 'digispot-ai')}
          icon={<Map size={16} />}
        />
        <div className="bg-white rounded-card border border-gray-200 p-6 shadow-card">
          <ListSkeleton rows={4} />
        </div>
      </div>
    );
  }

  return (
    <div className="space-y-4 w-full">
      <PageHeader
        title={__('Sitemaps', 'digispot-ai')}
        description={__('Control what goes into your sitemap and how it is submitted to search engines.', 'digispot-ai')}
        icon={<Map size={16} />}
      />

      {notice && (
        <AppNotice
          variant={notice.variant}
          message={notice.message}
          onDismiss={() => setNotice(null)}
        />
      )}

      <div className="grid grid-cols-1 lg:grid-cols-12 gap-4 items-start">
        {/* Main Settings Card + HTML sitemap */}
        <div className="lg:col-span-8 space-y-4">
        <div className="bg-white rounded-xl border border-gray-200/90 p-5 sm:p-6 shadow-xs space-y-4">
          <SitemapSectionTabs activeSection={activeSection} onSectionChange={setActiveSection} />
          <div className="w-full pt-2">{renderActiveSection()}</div>
          <div className="pt-4 border-t border-gray-100">
            <ActionButtons
              onSave={onSave}
              onReset={onReset}
              onRegenerate={onRegenerate}
              isSaving={isSaving}
              isRegenerating={isRegenerating}
              hasUnsavedChanges={hasUnsavedChanges}
            />
          </div>
        </div>
        <HtmlSitemapCard />
        </div>

        {/* Live Sitemap Index Hub */}
        <div className="lg:col-span-4 space-y-4">
          <div className="bg-white rounded-xl border border-gray-200/90 p-5 shadow-xs space-y-4">
            <div className="flex items-center justify-between border-b border-gray-100 pb-3">
              <div className="flex items-center gap-2">
                <Globe size={16} className="text-brand-600" />
                <h3 className="text-xs font-bold text-gray-900 uppercase tracking-wide">
                  {__('Live Sitemap Index', 'digispot-ai')}
                </h3>
              </div>
              <span className="text-3xs font-semibold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200">
                {__('Auto-Generated', 'digispot-ai')}
              </span>
            </div>

            {/* Sitemap URL Box */}
            <div className="space-y-1.5">
              <span className="text-3xs font-semibold text-gray-500 uppercase tracking-wider block">
                {__('Primary Index URL:', 'digispot-ai')}
              </span>
              <div className="flex items-center gap-1.5 p-2 rounded-lg bg-gray-50 border border-gray-200">
                <code className="text-2xs text-gray-800 flex-1 truncate font-mono">{sitemapUrl}</code>
                <button
                  type="button"
                  onClick={copySitemapUrl}
                  className="shrink-0 p-1 text-gray-500 hover:text-brand-600 rounded"
                  title={__('Copy Sitemap URL', 'digispot-ai')}
                >
                  {copied ? <CheckCircle2 size={13} className="text-emerald-600" /> : <Copy size={13} />}
                </button>
                <a
                  href={sitemapUrl}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="shrink-0 p-1 text-gray-500 hover:text-brand-600 rounded"
                  title={__('Open in new window', 'digispot-ai')}
                >
                  <ExternalLink size={13} />
                </a>
              </div>
            </div>

            {/* Sub-sitemaps — Digispot real filenames under /uploads/sitemap/ */}
            <div className="space-y-2 pt-2 border-t border-gray-100">
              <span className="text-3xs font-semibold text-gray-500 uppercase tracking-wider block">
                {__('Active Sub-Sitemaps:', 'digispot-ai')}
              </span>
              {subSitemaps.map((sub) => (
                <div
                  key={sub.name}
                  className="flex items-center justify-between p-2 rounded-lg bg-gray-50/60 border border-gray-100"
                >
                  <div>
                    <p className="text-xs font-semibold text-gray-900 font-mono">{sub.name}</p>
                    <p className="text-3xs text-gray-500">{sub.desc}</p>
                  </div>
                  <a
                    href={`${window.location.origin}/${sub.name}`}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="text-gray-400 hover:text-brand-600 p-1"
                    title={__('View XML', 'digispot-ai')}
                  >
                    <ExternalLink size={12} />
                  </a>
                </div>
              ))}
            </div>

            {/* Ping notice */}
            <div className="p-3 rounded-lg bg-emerald-50/60 border border-emerald-100">
              <div className="flex items-start gap-2">
                <ShieldCheck size={14} className="text-emerald-600 mt-0.5 shrink-0" />
                <p className="text-3xs text-emerald-900 leading-relaxed">
                  {interpolate(__('Sitemap files are rebuilt automatically whenever published content changes; enable IndexNow to notify search engines instantly. Use <strong>Regenerate now</strong> after plugin updates to rebuild posts + pages into the index.', 'digispot-ai'), { strong: (c) => <strong>{c}</strong> })}
                </p>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
