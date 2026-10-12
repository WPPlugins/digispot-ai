import React, { useCallback, useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { Filter, Info } from 'lucide-react';
import { PageHeader } from '../components/ui/page-header';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../components/ui/card';
import { ToggleSwitch } from '../components/ui/toggle-switch';
import { ListSkeleton } from '../components/ui/skeleton';
import { EmptyState } from '../components/ui/empty-state';
import AppNotice from '../components/ui/app-notice';
import { toUserApiMessage } from '../api/apiErrors';
import {
  getCrawlCleanup,
  saveCrawlCleanup,
  type CrawlCleanupSettings,
  type CrawlCleanupState,
} from '../api/crawlCleanupApi';
import { __, _x, sprintf } from '@wordpress/i18n';
import { interpolate } from '../lib/i18n';

type BoolKey = {
  [K in keyof CrawlCleanupSettings]: CrawlCleanupSettings[K] extends boolean ? K : never;
}[keyof CrawlCleanupSettings];

const RULE_LABELS: { key: keyof CrawlCleanupState['counts_7d']; label: string }[] = [
  { key: 'attachment', label: __('Attachment pages', 'digispot-ai') },
  { key: 'replytocom', label: __('Reply links', 'digispot-ai') },
  { key: 'tracking', label: __('Tracking parameters', 'digispot-ai') },
  { key: 'search_blocked', label: __('Spam searches', 'digispot-ai') },
];

const inputClass =
  'rounded-md border border-gray-300 bg-white px-2.5 py-1.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20 disabled:bg-gray-50 disabled:text-gray-400';

const CrawlCleanup: React.FC = () => {
  const navigate = useNavigate();
  const [state, setState] = useState<CrawlCleanupState | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [saveError, setSaveError] = useState<string | null>(null);
  const [paramsDraft, setParamsDraft] = useState('');
  const [lengthDraft, setLengthDraft] = useState('');
  const [savingParams, setSavingParams] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setLoadError(null);
    try {
      const next = await getCrawlCleanup();
      setState(next);
      setParamsDraft(next.settings.tracking_params.join(', '));
      setLengthDraft(String(next.settings.search_max_length));
    } catch (e) {
      setLoadError(toUserApiMessage(e));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  /** Optimistic save of a partial change; reverts and explains on failure. */
  const save = async (patch: Partial<CrawlCleanupSettings>) => {
    if (!state) return;
    const previous = state;
    setSaveError(null);
    setState({ ...state, settings: { ...state.settings, ...patch } });
    try {
      const next = await saveCrawlCleanup(patch);
      setState(next);
      setParamsDraft(next.settings.tracking_params.join(', '));
      setLengthDraft(String(next.settings.search_max_length));
    } catch (e) {
      setState(previous);
      setSaveError(toUserApiMessage(e));
    }
  };

  const saveParams = async () => {
    setSavingParams(true);
    const list = paramsDraft
      .split(/[\s,]+/)
      .map((p) => p.trim())
      .filter(Boolean);
    await save({ tracking_params: list });
    setSavingParams(false);
  };

  const saveLength = () => {
    const n = Number(lengthDraft);
    if (!state || !Number.isFinite(n) || n === state.settings.search_max_length) return;
    save({ search_max_length: n });
  };

  if (loading && !state) {
    return (
      <div className="space-y-4">
        <PageHeaderBlock />
        <ListSkeleton rows={6} />
      </div>
    );
  }

  if (loadError || !state) {
    return (
      <div className="space-y-4">
        <PageHeaderBlock />
        <AppNotice
          variant="error"
          title={__('Could not load crawl cleanup', 'digispot-ai')}
          message={loadError || __('Something went wrong.', 'digispot-ai')}
          action={{ label: __('Retry', 'digispot-ai'), onClick: load }}
        />
      </div>
    );
  }

  if (!state.module_enabled) {
    return (
      <div className="space-y-4">
        <PageHeaderBlock />
        <Card>
          <EmptyState
            icon={<Filter size={36} />}
            title={__('Crawl cleanup is turned off', 'digispot-ai')}
            action={
              <Link
                to="/settings/modules"
                className="inline-flex items-center rounded-md bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600"
              >
                {__('Turn on in Modules', 'digispot-ai')}
              </Link>
            }
          />
        </Card>
      </div>
    );
  }

  const s = state.settings;
  const locked = !!state.other_seo_plugin;
  const toggle = (key: BoolKey, label: string, description?: string, disabled = false) => (
    <ToggleSwitch
      id={`crawl-cleanup-${key}`}
      label={label}
      description={description}
      checked={!!s[key]}
      disabled={locked || disabled}
      onChange={(checked) => save({ [key]: checked } as Partial<CrawlCleanupSettings>)}
    />
  );
  const topParams = state.top_params.slice(0, 3);

  return (
    <div className="space-y-4 max-w-full mx-auto">
      <PageHeaderBlock />

      {locked && (
        <AppNotice
          variant="warning"
          message={sprintf(_x('%s is active, so Digispot leaves crawl cleanup to it.', '%s: other seo plugin', 'digispot-ai'), state.other_seo_plugin)}
          action={{ label: __('Switch over', 'digispot-ai'), onClick: () => navigate('/settings/migration') }}
        />
      )}
      {saveError && (
        <AppNotice variant="error" title={__('Not saved', 'digispot-ai')} message={saveError} onDismiss={() => setSaveError(null)} />
      )}

      {/* What it cleaned */}
      <Card>
        <CardHeader>
          <CardTitle>
            {interpolate(sprintf(_x('<span>%s</span> crawler requests cleaned up in the last 7 days', '%s: total', 'digispot-ai'), state.counts_7d.total.toLocaleString()), { span: (c) => <span className="tabular-nums">{c}</span> })}
          </CardTitle>
          <CardDescription>{__('Counted when a search engine or AI crawler hits a rule below.', 'digispot-ai')}</CardDescription>
        </CardHeader>
        <CardContent>
          <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
            {RULE_LABELS.map((r) => (
              <div key={r.key} className="rounded-xl border border-gray-100 bg-gray-50/80 px-4 py-3 shadow-inner">
                <p className="text-2xs font-medium text-gray-500">{r.label}</p>
                <p className="mt-0.5 text-lg font-semibold tabular-nums text-gray-900">
                  {state.counts_7d[r.key].toLocaleString()}
                </p>
              </div>
            ))}
          </div>
          {topParams.length > 0 && (
            <p className="mt-3 text-xs text-gray-600">
              {__('Most removed parameters:', 'digispot-ai')}
              {topParams.map((p, i) => (
                <span key={p.param}>
                  {i > 0 && ', '}
                  <code className="rounded bg-gray-100 px-1 text-2xs">{p.param}</code>{' '}
                  <span className="tabular-nums text-gray-500">({p.hits})</span>
                </span>
              ))}
            </p>
          )}
        </CardContent>
      </Card>

      {/* Duplicate URLs */}
      <Card>
        <CardHeader>
          <CardTitle>{__('Duplicate URLs', 'digispot-ai')}</CardTitle>
          <CardDescription>{__('Send crawlers from copies of a page to the page itself.', 'digispot-ai')}</CardDescription>
        </CardHeader>
        <CardContent className="divide-y divide-gray-100">
          {toggle('attachment_redirect', __('Send attachment pages to their post', 'digispot-ai'), __('Image and file pages redirect to the post they belong to, or to the file.', 'digispot-ai'))}
          {toggle('replytocom', __('Send comment-reply links to the comment', 'digispot-ai'), __('Stops every reply link from creating another copy of the post.', 'digispot-ai'))}
          <div>
            {toggle('strip_tracking', __('Remove tracking parameters', 'digispot-ai'), __('Redirects links like ?utm_source=… to the clean address. Never applies to logged-in users.', 'digispot-ai'))}
            {s.strip_tracking && (
              <div className="mb-2 ml-1 space-y-2">
                <AppNotice
                  variant="warning"
                  message={__('Campaign and ad click tracking (utm_, gclid, fbclid) stops working for redirected visits. Turn on only if you don\'t rely on it.', 'digispot-ai')}
                />
                <label htmlFor="crawl-cleanup-params" className="block text-xs font-semibold text-gray-700">
                  {__('Parameters to remove', 'digispot-ai')}
                </label>
                <textarea
                  id="crawl-cleanup-params"
                  rows={3}
                  value={paramsDraft}
                  disabled={locked}
                  onChange={(e) => setParamsDraft(e.target.value)}
                  className={`${inputClass} w-full font-mono text-xs`}
                />
                <div className="flex items-center gap-2">
                  <button
                    type="button"
                    onClick={saveParams}
                    disabled={locked || savingParams || paramsDraft === s.tracking_params.join(', ')}
                    className="rounded-md bg-brand-500 px-3 py-1.5 text-xs font-medium text-white hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-50"
                  >
                    {savingParams ? __('Saving…', 'digispot-ai') : __('Save parameters', 'digispot-ai')}
                  </button>
                  <span className="text-2xs text-gray-500">{__('Separate with commas. Names starting with utm_ cover every utm_ parameter.', 'digispot-ai')}</span>
                </div>
              </div>
            )}
          </div>
          <div>
            {toggle(
              'category_base',
              __('Remove /category/ from category links', 'digispot-ai'),
              state.category_base_available
                ? __('Category pages move to shorter addresses; old links redirect.', 'digispot-ai')
                : state.category_base_reason,
              !state.category_base_available,
            )}
            {state.category_conflicts.length > 0 && (
              <p className="mb-2 ml-1 flex items-start gap-1.5 text-xs text-gray-600" data-testid="category-conflicts">
                <Info size={13} className="mt-0.5 shrink-0 text-gray-400" aria-hidden />
                <span>
                  {__('These keep the prefix because a page uses the same address:', 'digispot-ai')}
                  {state.category_conflicts.map((c, i) => (
                    <span key={c.path}>
                      {i > 0 && ', '}
                      <strong className="font-medium">{c.category}</strong>{' '}
                      <code className="text-2xs text-gray-500">/{c.path}/</code>
                    </span>
                  ))}
                </span>
              </p>
            )}
          </div>
        </CardContent>
      </Card>

      {/* Feeds and head */}
      <Card>
        <CardHeader>
          <CardTitle>{__('Feeds and page head', 'digispot-ai')}</CardTitle>
          <CardDescription>{__('Fewer extra URLs for crawlers to follow.', 'digispot-ai')}</CardDescription>
        </CardHeader>
        <CardContent className="divide-y divide-gray-100">
          {toggle('feed_noindex', __('Keep RSS feeds out of search results', 'digispot-ai'), __('Feed readers still work.', 'digispot-ai'))}
          {toggle('feed_links_extra', __('Remove category, tag and comment feed links', 'digispot-ai'))}
          {toggle('head_cleanup', __('Remove unused head links (RSD, generator, shortlink)', 'digispot-ai'))}
          {toggle('rest_link', __('Remove the REST API link', 'digispot-ai'), __('Only if nothing embeds or reads your posts.', 'digispot-ai'))}
          {toggle('oembed_links', __('Remove oEmbed discovery links', 'digispot-ai'), __('Only if nothing embeds or reads your posts.', 'digispot-ai'))}
        </CardContent>
      </Card>

      {/* Site search */}
      <Card>
        <CardHeader>
          <CardTitle>{__('Site search', 'digispot-ai')}</CardTitle>
          <CardDescription>{__('Spam searches get a "not found" page instead of a results page.', 'digispot-ai')}</CardDescription>
        </CardHeader>
        <CardContent className="divide-y divide-gray-100">
          <div>
            {toggle('search_guard', __('Block spam searches', 'digispot-ai'))}
            {s.search_guard && (
              <div className="mb-2 ml-1 flex flex-wrap items-center gap-x-5 gap-y-2 text-sm text-gray-700">
                <label className="flex items-center gap-2">
                  {__('Longest search', 'digispot-ai')}
                  <input
                    type="number"
                    min={20}
                    max={500}
                    value={lengthDraft}
                    disabled={locked}
                    onChange={(e) => setLengthDraft(e.target.value)}
                    onBlur={saveLength}
                    className={`${inputClass} w-20`}
                    aria-label={__('Longest allowed search, in characters', 'digispot-ai')}
                  />
                  {__('characters', 'digispot-ai')}
                </label>
                <label className="flex items-center gap-2">
                  <input
                    type="checkbox"
                    checked={s.search_block_emoji}
                    disabled={locked}
                    onChange={(e) => save({ search_block_emoji: e.target.checked })}
                  />
                  {__('Block emoji', 'digispot-ai')}
                </label>
                <label className="flex items-center gap-2">
                  <input
                    type="checkbox"
                    checked={s.search_block_links}
                    disabled={locked}
                    onChange={(e) => save({ search_block_links: e.target.checked })}
                  />
                  {__('Block links', 'digispot-ai')}
                </label>
              </div>
            )}
          </div>
          <p className="flex items-center gap-1.5 py-2.5 px-1 text-xs text-gray-600">
            <Info size={13} className="shrink-0 text-gray-400" aria-hidden />
            {__('Search result pages stay out of search results (WordPress does this).', 'digispot-ai')}
          </p>
        </CardContent>
      </Card>
    </div>
  );
};

function PageHeaderBlock() {
  return (
    <PageHeader
      title={__('Crawl cleanup', 'digispot-ai')}
      description={__('Stop search engines wasting visits on URLs that don\'t matter.', 'digispot-ai')}
      icon={<Filter size={16} />}
    />
  );
}

export default CrawlCleanup;
