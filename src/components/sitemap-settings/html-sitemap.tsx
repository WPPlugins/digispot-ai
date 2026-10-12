import { useCallback, useEffect, useState } from 'react';
import { ExternalLink, List, Pencil } from 'lucide-react';
import { ToggleSwitch } from '../ui/toggle-switch';
import { AppSelect } from '../ui/app-select';
import { ListSkeleton } from '../ui/skeleton';
import AppNotice from '../ui/app-notice';
import { toUserApiMessage } from '../../api/apiErrors';
import {
  createHtmlSitemapPage,
  getHtmlSitemap,
  saveHtmlSitemap,
  type HtmlSitemapOrder,
  type HtmlSitemapSettings,
  type HtmlSitemapState,
} from '../../api/htmlSitemapApi';
import { __, _x, sprintf } from '@wordpress/i18n';
import { interpolate } from '../../lib/i18n';

const ORDER_LABELS: Record<HtmlSitemapOrder, string> = {
  title: __('Title (A–Z)', 'digispot-ai'),
  date: __('Newest first', 'digispot-ai'),
  menu_order: __('Page order', 'digispot-ai'),
};

/** HTML sitemap for visitors: what it lists, and a one-click draft page with the block. */
export function HtmlSitemapCard() {
  const [state, setState] = useState<HtmlSitemapState | null>(null);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [creating, setCreating] = useState(false);

  const load = useCallback(async () => {
    setLoadError(null);
    try {
      setState(await getHtmlSitemap());
    } catch (e) {
      setLoadError(toUserApiMessage(e));
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const save = async (patch: Partial<Omit<HtmlSitemapSettings, 'page_id'>>) => {
    if (!state) return;
    const previous = state;
    setError(null);
    setState({ ...state, settings: { ...state.settings, ...patch } });
    try {
      setState(await saveHtmlSitemap(patch));
    } catch (e) {
      setState(previous);
      setError(toUserApiMessage(e));
    }
  };

  const toggleIn = (list: string[], name: string, on: boolean) =>
    on ? [...list.filter((n) => n !== name), name] : list.filter((n) => n !== name);

  const createPage = async () => {
    setCreating(true);
    setError(null);
    try {
      setState(await createHtmlSitemapPage());
    } catch (e) {
      setError(toUserApiMessage(e));
      load();
    } finally {
      setCreating(false);
    }
  };

  return (
    <section className="bg-white rounded-xl border border-gray-200/90 p-5 sm:p-6 shadow-xs space-y-4" data-testid="html-sitemap-card">
      <div className="flex items-start gap-2.5">
        <List size={16} className="mt-0.5 shrink-0 text-brand-600" aria-hidden />
        <div>
          <h3 className="text-sm font-semibold text-gray-900">{__('HTML sitemap', 'digispot-ai')}</h3>
          <p className="mt-0.5 text-xs text-gray-600">
            {interpolate(__('A page that lists your content for visitors. Add it with the HTML Sitemap block or the <code>[digispot_html_sitemap]</code> shortcode.', 'digispot-ai'), { code: (c) => <code className="rounded bg-gray-100 px-1 text-2xs">{c}</code> })}
          </p>
        </div>
      </div>

      {loadError ? (
        <AppNotice
          variant="error"
          title={__('Could not load the HTML sitemap settings', 'digispot-ai')}
          message={loadError}
          action={{ label: __('Retry', 'digispot-ai'), onClick: load }}
        />
      ) : !state ? (
        <ListSkeleton rows={3} />
      ) : (
        <>
          {error && <AppNotice variant="error" message={error} onDismiss={() => setError(null)} />}

          <div className="grid gap-4 sm:grid-cols-2">
            <fieldset>
              <legend className="mb-1.5 text-xs font-semibold text-gray-700">{__('Content to list', 'digispot-ai')}</legend>
              <div className="space-y-1">
                {state.post_types.map((t) => (
                  <label key={t.name} className="flex items-center gap-2 text-sm text-gray-700">
                    <input
                      type="checkbox"
                      checked={state.settings.post_types.includes(t.name)}
                      onChange={(e) => save({ post_types: toggleIn(state.settings.post_types, t.name, e.target.checked) })}
                    />
                    {t.label}
                  </label>
                ))}
              </div>
            </fieldset>
            <fieldset>
              <legend className="mb-1.5 text-xs font-semibold text-gray-700">{__('Groups to list', 'digispot-ai')}</legend>
              <div className="space-y-1">
                {state.taxonomies.map((t) => (
                  <label key={t.name} className="flex items-center gap-2 text-sm text-gray-700">
                    <input
                      type="checkbox"
                      checked={state.settings.taxonomies.includes(t.name)}
                      onChange={(e) => save({ taxonomies: toggleIn(state.settings.taxonomies, t.name, e.target.checked) })}
                    />
                    {t.label}
                  </label>
                ))}
              </div>
            </fieldset>
          </div>

          <div className="flex flex-wrap items-center gap-x-6 gap-y-2 border-t border-gray-100 pt-3">
            <div className="flex items-center gap-2 text-sm text-gray-700">
              <span id="html-sitemap-order-label">{__('Order', 'digispot-ai')}</span>
              <AppSelect
                aria-labelledby="html-sitemap-order-label"
                value={state.settings.order}
                onChange={(v) => save({ order: v as HtmlSitemapOrder })}
                options={(Object.keys(ORDER_LABELS) as HtmlSitemapOrder[]).map((o) => ({ value: o, label: ORDER_LABELS[o] }))}
                className="w-auto min-w-[10rem]"
              />
            </div>
            <div className="min-w-[12rem] flex-1">
              <ToggleSwitch
                id="html-sitemap-show-dates"
                label={__('Show dates', 'digispot-ai')}
                checked={state.settings.show_dates}
                onChange={(checked) => save({ show_dates: checked })}
              />
            </div>
          </div>

          <div className="flex flex-wrap items-center gap-2 border-t border-gray-100 pt-3">
            {state.page ? (
              <>
                <span className="mr-1 text-xs text-gray-600">
                  {interpolate(sprintf(_x('Your sitemap page: <strong>%s</strong>', '%s: title', 'digispot-ai'), state.page.title), { strong: (c) => <strong className="font-medium text-gray-900">{c}</strong> })}
                  <span className="text-gray-500">({state.page.status === 'publish' ? 'published' : state.page.status})</span>
                </span>
                <a
                  href={state.page.edit_url}
                  className="inline-flex items-center gap-1.5 rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50"
                >
                  <Pencil size={12} aria-hidden /> {__('Edit page', 'digispot-ai')}
                </a>
                <a
                  href={state.page.view_url}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="inline-flex items-center gap-1.5 rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50"
                >
                  <ExternalLink size={12} aria-hidden /> {__('View page', 'digispot-ai')}
                </a>
              </>
            ) : (
              <button
                type="button"
                onClick={createPage}
                disabled={creating}
                className="inline-flex items-center rounded-md bg-brand-500 px-3 py-1.5 text-xs font-medium text-white hover:bg-brand-600 disabled:opacity-60"
              >
                {creating ? __('Creating…', 'digispot-ai') : __('Create a draft sitemap page', 'digispot-ai')}
              </button>
            )}
          </div>
        </>
      )}
    </section>
  );
}
