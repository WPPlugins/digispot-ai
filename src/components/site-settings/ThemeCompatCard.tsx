/**
 * Settings → Site & Branding → Theme & Cache.
 * What Digispot detected about the theme, page builders and page cache, plus
 * the Title rewrite, "Clear page cache" and headless controls. Free, local.
 */
import React, { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Check, Copy, Database, Globe, Loader, Palette, RefreshCw } from 'lucide-react';
import { AppNotice, type AppNoticeData } from '../ui/app-notice';
import { Badge } from '../ui/badge';
import { Skeleton } from '../ui/skeleton';
import { ToggleSwitch } from '../ui/toggle-switch';
import { Button } from '../ui/button';
import { getHeadCompat, purgeCache, saveHeadCompat, type HeadCompat } from '../../api/headCompatApi';
import { __, _x, sprintf } from '@wordpress/i18n';

function timeAgo(ts: number | null): string {
  if (!ts) return __('Not yet', 'digispot-ai');
  const s = Math.max(0, Math.floor(Date.now() / 1000) - ts);
  if (s < 60) return __('Just now', 'digispot-ai');
  if (s < 3600) return sprintf(_x('%s min ago', '%s: floor', 'digispot-ai'), Math.floor(s / 60));
  if (s < 86400) return sprintf(_x('%s h ago', '%s: floor', 'digispot-ai'), Math.floor(s / 3600));
  return new Date(ts * 1000).toLocaleDateString();
}

const CardSkeleton: React.FC = () => (
  <div className="space-y-5" aria-hidden>
    {Array.from({ length: 4 }).map((_, i) => (
      <div key={i} className="space-y-2">
        <Skeleton className="h-3 w-32" />
        <Skeleton className="h-10 w-full" />
      </div>
    ))}
  </div>
);

export const ThemeCompatCard: React.FC = () => {
  const [data, setData] = useState<HeadCompat | null>(null);
  const [loadError, setLoadError] = useState('');
  const [notice, setNotice] = useState<AppNoticeData | null>(null);
  const [saving, setSaving] = useState<'title_rewrite' | 'headless' | null>(null);
  const [purging, setPurging] = useState(false);
  const [copied, setCopied] = useState(false);

  const load = useCallback(async () => {
    setLoadError('');
    try {
      setData(await getHeadCompat());
    } catch (err) {
      setLoadError(err instanceof Error ? err.message : '');
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  useEffect(() => {
    if (!notice?.autoDismissMs) return;
    const t = window.setTimeout(() => setNotice(null), notice.autoDismissMs);
    return () => window.clearTimeout(t);
  }, [notice]);

  const save = async (key: 'title_rewrite' | 'headless', value: boolean) => {
    setSaving(key);
    setNotice(null);
    try {
      const next = await saveHeadCompat({ [key]: value });
      setData(next);
      setNotice({
        variant: 'success',
        message: key === 'title_rewrite' && next.cache_purged ? __('Saved. Page cache cleared.', 'digispot-ai') : __('Saved.', 'digispot-ai'),
        autoDismissMs: 4000,
      });
    } catch (err) {
      setNotice({ variant: 'error', message: err instanceof Error ? err.message : __('Couldn’t save. Please try again.', 'digispot-ai') });
    } finally {
      setSaving(null);
    }
  };

  const clearCache = async () => {
    setPurging(true);
    setNotice(null);
    try {
      const r = await purgeCache();
      setData((d) => (d ? { ...d, cache: { ...d.cache, last_purge: r.purged_at } } : d));
      setNotice({
        variant: 'success',
        message: r.vendor_names.length
          ? sprintf(_x('Page cache cleared (%s).', '%s: cache plugin names', 'digispot-ai'), r.vendor_names.join(', '))
          : __('Done. WordPress’s own caches were cleared.', 'digispot-ai'),
        autoDismissMs: 5000,
      });
    } catch (err) {
      setNotice({ variant: 'error', message: err instanceof Error ? err.message : __('Couldn’t clear the page cache.', 'digispot-ai') });
    } finally {
      setPurging(false);
    }
  };

  const copyUrl = async (url: string) => {
    try {
      await navigator.clipboard.writeText(url);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 2000);
    } catch {
      setCopied(false);
    }
  };

  if (loadError) {
    return (
      <AppNotice
        variant="error"
        message={__('Couldn’t load theme details.', 'digispot-ai')}
        action={{ label: __('Retry', 'digispot-ai'), onClick: load }}
      />
    );
  }

  if (!data) return <CardSkeleton />;

  const { theme, head_owner: owner, title_rewrite: rewrite, builders, cache, headless } = data;
  const rewriteNotNeeded = theme.supports_title_tag || theme.is_block_theme;

  return (
    <div className="space-y-6 max-w-4xl">
      <div className="mb-4">
        <div className="flex items-center gap-3 mb-2">
          <div className="p-2.5 bg-gradient-to-br from-indigo-500 to-purple-600 rounded-xl shadow-xs">
            <Palette className="h-5 w-5 text-white" />
          </div>
          <div>
            <h2 className="text-base font-semibold text-gray-900">{__('Theme & Cache', 'digispot-ai')}</h2>
            <p className="text-sm text-gray-600">{__('Ensure your SEO tags are correctly rendered and cached for search engines.', 'digispot-ai')}</p>
          </div>
        </div>
      </div>

      {notice && <AppNotice {...notice} onDismiss={() => setNotice(null)} />}

      {/* Theme & Ownership Card */}
      <div className="rounded-card border border-gray-200 bg-white shadow-card overflow-hidden">
        <div className="bg-gray-50/50 border-b border-gray-100 px-5 py-4 flex items-center gap-2">
          <Palette size={16} className="text-indigo-500" />
          <h3 className="text-sm font-semibold text-gray-900">{__('Theme & Tag Ownership', 'digispot-ai')}</h3>
        </div>
        <div className="p-5 space-y-6">
          
          <div className="grid md:grid-cols-2 gap-6">
            {/* Theme Info */}
            <div>
              <p className="text-xs font-semibold uppercase tracking-wide text-gray-500 mb-2">{__('Active Theme', 'digispot-ai')}</p>
              <div className="flex flex-col items-start gap-2">
                <span className="text-sm font-medium text-gray-900">{theme.name}</span>
                <div className="flex flex-wrap gap-2">
                  {theme.is_block_theme ? (
                    <Badge size="xs" variant="outline">{__('Block theme', 'digispot-ai')}</Badge>
                  ) : theme.supports_title_tag ? (
                    <Badge size="xs" variant="success">{__('Supports title tag', 'digispot-ai')}</Badge>
                  ) : (
                    <Badge size="xs" variant="warning">{__('Writes its own title', 'digispot-ai')}</Badge>
                  )}
                  {theme.parent && <span className="text-xs text-gray-500 mt-0.5">{sprintf(_x('Child of %s', '%s: parent', 'digispot-ai'), theme.parent)}</span>}
                </div>
              </div>
            </div>

            {/* Owner Info */}
            <div>
              <p className="text-xs font-semibold uppercase tracking-wide text-gray-500 mb-2">{__('SEO Control', 'digispot-ai')}</p>
              {owner.digispot ? (
                <div className="space-y-1.5">
                  <Badge size="xs" variant="success">Digispot AI</Badge>
                  <p className="text-xs text-gray-600 leading-relaxed">{__('Digispot is outputting Title, description, canonical, robots and social tags on every page.', 'digispot-ai')}</p>
                </div>
              ) : (
                <div className="space-y-1.5">
                  <Badge size="xs" variant="warning">{owner.other_plugin || __('Another plugin', 'digispot-ai')}</Badge>
                  <p className="text-xs text-gray-600 leading-relaxed">
                    {__('Digispot is standing down to avoid duplicate tags.', 'digispot-ai')}
                    <br/>
                    <Link to="/settings/migration" className="text-brand-600 hover:underline font-medium">
                      {owner.other_plugin ? sprintf(_x('Import from %s, then switch it off', '%s: SEO plugin name', 'digispot-ai'), owner.other_plugin) : __('Import data, then switch it off', 'digispot-ai')}
                    </Link>
                  </p>
                </div>
              )}
            </div>
          </div>

          <div className="border-t border-gray-100 pt-5">
            <ToggleSwitch
              id="digispot-title-rewrite"
              label={__('Force Title Rewrite', 'digispot-ai')}
              description={
                rewriteNotNeeded
                  ? __('Not needed on this theme: it already supports and shows the titles you set without forcing a rewrite.', 'digispot-ai')
                  : rewrite.recommended
                    ? __('Use when your theme hardcodes a different title than the one you set in Digispot. Recommended for this theme.', 'digispot-ai')
                    : __('Use when your theme hardcodes a different title than the one you set in Digispot.', 'digispot-ai')
              }
              checked={rewrite.enabled}
              disabled={saving === 'title_rewrite' || (rewriteNotNeeded && !rewrite.enabled) || !owner.digispot}
              onChange={(v) => save('title_rewrite', v)}
            />
          </div>

          {(builders.bricks.active || builders.divi.active || builders.genesis.active) && (
            <div className="rounded-lg bg-amber-50/50 border border-amber-100 p-4 mt-2">
              <h4 className="text-xs font-semibold text-amber-900 mb-2">{__('Page Builder Notes', 'digispot-ai')}</h4>
              <div className="space-y-1">
                {builders.bricks.active && (
                  <p className="text-xs text-amber-800">
                    {__('Bricks has its own SEO tags. Turn them off in Bricks → Settings → SEO to avoid two sets of tags.', 'digispot-ai')}
                  </p>
                )}
                {builders.genesis.active && (
                  <p className="text-xs text-gray-700">{__('Genesis SEO is successfully handed over to Digispot.', 'digispot-ai')}</p>
                )}
                {builders.divi.active &&
                  (builders.divi.seo_options_on ? (
                    <p className="text-xs text-amber-800">
                      {__('Divi’s SEO options are currently ON. Turn them off in Divi → Theme Options → SEO to avoid two sets of tags.', 'digispot-ai')}
                    </p>
                  ) : (
                    <p className="text-xs text-emerald-700">{__('Divi’s SEO options are OFF. Digispot successfully handles your tags.', 'digispot-ai')}</p>
                  ))}
              </div>
            </div>
          )}
        </div>
      </div>

      {/* Page Cache Card */}
      <div className="rounded-card border border-gray-200 bg-white shadow-card overflow-hidden">
        <div className="bg-gray-50/50 border-b border-gray-100 px-5 py-4 flex items-center justify-between">
          <div className="flex items-center gap-2">
            <Database size={16} className="text-sky-500" />
            <h3 className="text-sm font-semibold text-gray-900">{__('Page Cache', 'digispot-ai')}</h3>
          </div>
          <Button
            variant="outline"
            size="sm"
            onClick={clearCache}
            disabled={purging}
          >
            {purging ? <Loader className="h-3.5 w-3.5 animate-spin mr-1.5" /> : <RefreshCw className="h-3.5 w-3.5 mr-1.5" />}
            {__('Clear Cache Now', 'digispot-ai')}
          </Button>
        </div>
        <div className="p-5">
          <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div>
              <p className="text-xs font-semibold uppercase tracking-wide text-gray-500 mb-2">{__('Active Cache Plugins', 'digispot-ai')}</p>
              <div className="flex flex-wrap gap-2">
                {cache.vendors.length ? (
                  cache.vendors.map((v) => (
                    <Badge key={v.id} size="xs" variant="outline" className="bg-sky-50 text-sky-700 border-sky-200">{v.name}</Badge>
                  ))
                ) : (
                  <span className="text-sm text-gray-600">
                    {__('No page cache plugin detected. (WordPress and your host may still cache pages).', 'digispot-ai')}
                  </span>
                )}
              </div>
            </div>
            
            <div className="sm:text-right">
              <p className="text-xs font-semibold uppercase tracking-wide text-gray-500 mb-1">{__('Last Full Clear', 'digispot-ai')}</p>
              <p className="text-sm font-medium text-gray-900">
                {timeAgo(cache.last_purge)}
              </p>
              <p className="text-3xs text-gray-400 mt-1 max-w-[200px]">
                {__('Digispot automatically clears the cache for a page whenever you update its SEO.', 'digispot-ai')}
              </p>
            </div>
          </div>
        </div>
      </div>

      {/* Headless Card */}
      <div className="rounded-card border border-gray-200 bg-white shadow-card overflow-hidden">
        <div className="bg-gray-50/50 border-b border-gray-100 px-5 py-4 flex items-center gap-2">
          <Globe size={16} className="text-emerald-500" />
          <h3 className="text-sm font-semibold text-gray-900">{__('Headless App API', 'digispot-ai')}</h3>
        </div>
        <div className="p-5">
          <ToggleSwitch
            id="digispot-headless-head"
            label={__('Expose SEO tags to Headless Frontends', 'digispot-ai')}
            description={__('For sites whose visitors see a separate app (Next.js, Nuxt, Gatsby, etc.). When enabled, anyone can query the SEO tags of your public pages at the REST endpoint below—the exact same tags already publicly visible in your page source.', 'digispot-ai')}
            checked={headless.enabled}
            disabled={saving === 'headless'}
            onChange={(v) => save('headless', v)}
          />
          {headless.enabled && (
            <div className="mt-4 p-4 bg-gray-50 rounded-lg border border-gray-200">
              <p className="text-xs font-semibold text-gray-700 mb-2">{__('API Endpoint', 'digispot-ai')}</p>
              <div className="flex flex-col sm:flex-row items-stretch gap-2">
                <input
                  readOnly
                  value={`${headless.url}<page_address>`}
                  aria-label={__('Headless address', 'digispot-ai')}
                  className="min-w-0 flex-1 rounded-md border border-gray-300 bg-white px-3 py-2 font-mono text-xs text-gray-800 focus:outline-none focus:ring-2 focus:ring-brand-500/20 shadow-xs"
                  onFocus={(e) => e.currentTarget.select()}
                />
                <Button
                  variant="outline"
                  onClick={() => copyUrl(headless.url)}
                  className="bg-white"
                >
                  {copied ? <Check className="h-4 w-4 text-emerald-600 mr-1.5" /> : <Copy className="h-4 w-4 mr-1.5" />}
                  {copied ? __('Copied', 'digispot-ai') : __('Copy URL', 'digispot-ai')}
                </Button>
              </div>
              <p className="text-3xs text-gray-500 mt-2">
                {__('Replace <page_address> with the relative path of the page you want to fetch tags for.', 'digispot-ai')}
              </p>
            </div>
          )}
        </div>
      </div>

    </div>
  );
};

export default ThemeCompatCard;
