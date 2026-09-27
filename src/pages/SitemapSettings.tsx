import { useState, useEffect } from 'react';
import { Map, ExternalLink, Copy, CheckCircle2, ShieldCheck, Globe } from 'lucide-react';
import { GeneralSettings } from '../components/sitemap-settings/general-settings';
import { PostTypes } from '../components/sitemap-settings/post-types';
import { Taxonomy } from '../components/sitemap-settings/taxonomy';
import { ActionButtons } from '../components/sitemap-settings/action-buttons';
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

const DEFAULT_SUB_SITEMAPS = [
  { name: 'posts-sitemap.xml', desc: 'Published blog posts' },
  { name: 'pages-sitemap.xml', desc: 'Published site pages' },
  { name: 'categories-sitemap.xml', desc: 'Post categories' },
  { name: 'tags-sitemap.xml', desc: 'Post tags' },
];

function describeSitemapFile(filename: string): string {
  const labels: Record<string, string> = {
    'posts-sitemap.xml': 'Published blog posts',
    'pages-sitemap.xml': 'Published site pages',
    'categories-sitemap.xml': 'Post categories',
    'tags-sitemap.xml': 'Post tags',
    'local-sitemap.xml': 'Local SEO locations',
    'news-sitemap.xml': 'Google News',
    'video-sitemap.xml': 'Video content',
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
        ? { variant: 'success', message: 'Sitemap settings saved. Your XML sitemap will automatically regenerate.' }
        : { variant: 'error', message: 'Could not save settings. Please try again.' },
    );
  };

  const onReset = async () => {
    setNotice(null);
    const ok = await handleResetSettings(setSettings, setOriginalSettings, setIsSaving);
    setNotice(
      ok
        ? { variant: 'success', message: 'Settings reset to defaults.' }
        : { variant: 'error', message: 'Could not reset settings. Please try again.' },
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
          title="XML Sitemap"
          description="Control what goes into your sitemap and how it is submitted to search engines."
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
        title="XML Sitemap"
        description="Control what goes into your sitemap and how it is submitted to search engines."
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
        {/* Main Settings Card */}
        <div className="lg:col-span-8 bg-white rounded-xl border border-gray-200/90 p-5 sm:p-6 shadow-xs space-y-4">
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

        {/* Live Sitemap Index Hub */}
        <div className="lg:col-span-4 space-y-4">
          <div className="bg-white rounded-xl border border-gray-200/90 p-5 shadow-xs space-y-4">
            <div className="flex items-center justify-between border-b border-gray-100 pb-3">
              <div className="flex items-center gap-2">
                <Globe size={16} className="text-brand-600" />
                <h3 className="text-xs font-bold text-gray-900 uppercase tracking-wide">
                  Live Sitemap Index
                </h3>
              </div>
              <span className="text-3xs font-semibold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200">
                Auto-Generated
              </span>
            </div>

            {/* Sitemap URL Box */}
            <div className="space-y-1.5">
              <span className="text-3xs font-semibold text-gray-500 uppercase tracking-wider block">
                Primary Index URL:
              </span>
              <div className="flex items-center gap-1.5 p-2 rounded-lg bg-gray-50 border border-gray-200">
                <code className="text-2xs text-gray-800 flex-1 truncate font-mono">{sitemapUrl}</code>
                <button
                  type="button"
                  onClick={copySitemapUrl}
                  className="shrink-0 p-1 text-gray-500 hover:text-brand-600 rounded"
                  title="Copy Sitemap URL"
                >
                  {copied ? <CheckCircle2 size={13} className="text-emerald-600" /> : <Copy size={13} />}
                </button>
                <a
                  href={sitemapUrl}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="shrink-0 p-1 text-gray-500 hover:text-brand-600 rounded"
                  title="Open in new window"
                >
                  <ExternalLink size={13} />
                </a>
              </div>
            </div>

            {/* Sub-sitemaps — Digispot real filenames under /uploads/sitemap/ */}
            <div className="space-y-2 pt-2 border-t border-gray-100">
              <span className="text-3xs font-semibold text-gray-500 uppercase tracking-wider block">
                Active Sub-Sitemaps:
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
                    title="View XML"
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
                  Sitemap files are rebuilt automatically whenever published content changes; enable IndexNow to notify search engines instantly.
                  Use <strong>Regenerate now</strong> after plugin updates to rebuild posts + pages into the index.
                </p>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
