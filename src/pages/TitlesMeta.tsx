import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { __, sprintf } from '@wordpress/i18n';
import { AlertTriangle, CheckCircle2, ChevronDown, EyeOff, Heading, Info, Plus, Sparkles } from 'lucide-react';
import { PageHeader } from '../components/ui/page-header';
import { Card, CardContent } from '../components/ui/card';
import { Button } from '../components/ui/button';
import { ToggleSwitch } from '../components/ui/toggle-switch';
import { ListSkeleton } from '../components/ui/skeleton';
import AppNotice from '../components/ui/app-notice';
import { AppSelect } from '../components/ui/app-select';
import { toUserApiMessage } from '../api/apiErrors';
import ImageAttributesCard from '../components/titles-meta/ImageAttributesCard';
import {
  getTitlesMeta,
  previewTitlesMeta,
  resetTitlesMeta,
  saveSeparator,
  saveTitlesMeta,
  type TitlesMetaObject,
  type TitlesMetaSettings,
  type TitlesMetaState,
  type TitlesMetaVariable,
} from '../api/titlesMetaApi';

const GROUP_LABELS: Record<TitlesMetaObject['group'], string> = {
  singular: __('Content', 'digispot-ai'),
  taxonomy: __('Categories & tags', 'digispot-ai'),
  archive: __('Archives', 'digispot-ai'),
  special: __('Other pages', 'digispot-ai'),
};

/** Google cuts titles near 60 characters and descriptions near 160. */
const TITLE_LIMIT = 60;
const DESCRIPTION_LIMIT = 160;

/** Short button names for variables; the full description shows on hover. */
const SHORT: Record<string, string> = {
  title: __('Title', 'digispot-ai'),
  sitename: __('Site name', 'digispot-ai'),
  sitedesc: __('Tagline', 'digispot-ai'),
  sep: __('Separator', 'digispot-ai'),
  page: __('Page number', 'digispot-ai'),
  pagenumber: __('Current page', 'digispot-ai'),
  pagetotal: __('Total pages', 'digispot-ai'),
  excerpt: __('Excerpt', 'digispot-ai'),
  excerpt_only: __('Excerpt only', 'digispot-ai'),
  post_content: __('Content start', 'digispot-ai'),
  category: __('Category', 'digispot-ai'),
  tag: __('Tag', 'digispot-ai'),
  focuskw: __('Focus keyword', 'digispot-ai'),
  parent_title: __('Parent page', 'digispot-ai'),
  date: __('Date', 'digispot-ai'),
  modified: __('Last updated', 'digispot-ai'),
  id: __('Post ID', 'digispot-ai'),
  author: __('Author', 'digispot-ai'),
  author_description: __('Author bio', 'digispot-ai'),
  term_title: __('Term name', 'digispot-ai'),
  term_description: __('Term description', 'digispot-ai'),
  pt_single: __('Type (singular)', 'digispot-ai'),
  pt_plural: __('Type (plural)', 'digispot-ai'),
  searchphrase: __('Search terms', 'digispot-ai'),
  currentyear: __('Year', 'digispot-ai'),
  currentmonth: __('Month', 'digispot-ai'),
  currenttime: __('Today’s date', 'digispot-ai'),
  'customfield(key)': __('Custom field', 'digispot-ai'),
};

/** Shown first; everything else sits under "More". */
const COMMON: Record<'singular' | 'archive', string[]> = {
  singular: ['title', 'sep', 'sitename', 'category', 'excerpt', 'focuskw', 'currentyear', 'page'],
  archive: ['title', 'sep', 'sitename', 'term_title', 'term_description', 'searchphrase', 'currentyear', 'page'],
};

type Field = 'title' | 'description';
type FieldEl = HTMLInputElement | HTMLTextAreaElement;

function VariableButton({ v, onInsert }: { v: TitlesMetaVariable; onInsert: (token: string) => void }) {
  return (
    <button
      type="button"
      title={`${v.label} — %${v.name}%`}
      onClick={() => onInsert(`%${v.name}%`)}
      className="inline-flex items-center gap-1 rounded-full border border-gray-200 bg-white px-2.5 py-1 text-xs text-gray-700 shadow-[0_1px_1px_rgba(16,24,40,0.04)] transition-colors hover:border-brand-300 hover:bg-brand-50 hover:text-brand-700"
    >
      <Plus size={11} className="text-gray-400" />
      {SHORT[v.name] ?? v.name}
    </button>
  );
}

/** Variable buttons: common ones first, the rest behind "More". Inserts at the cursor of the last focused field. */
function VariablePicker({ state, object, target, onInsert }: { state: TitlesMetaState; object: TitlesMetaObject; target: Field; onInsert: (token: string) => void }) {
  const [more, setMore] = useState(false);
  const scope = object.group === 'singular' ? 'singular' : 'archive';
  const list = state.variables.filter((v) => v.scope === 'any' || v.scope === scope);
  const common = COMMON[scope].map((n) => list.find((v) => v.name === n)).filter((v): v is TitlesMetaVariable => !!v);
  const rest = list.filter((v) => !COMMON[scope].includes(v.name));
  return (
    <div className="rounded-lg border border-dashed border-gray-200 bg-gray-50/60 p-3">
      <div className="mb-2 text-xs text-gray-600">
        {sprintf(
          /* translators: %s: "title" or "description" */
          __('Click to add to the %s, where your cursor is:', 'digispot-ai'),
          target === 'title' ? __('title', 'digispot-ai') : __('description', 'digispot-ai'),
        )}
      </div>
      <div className="flex flex-wrap gap-1.5">
        {common.map((v) => (
          <VariableButton key={v.name} v={v} onInsert={onInsert} />
        ))}
        {rest.length > 0 && (
          <button type="button" onClick={() => setMore((m) => !m)} className="inline-flex items-center gap-1 rounded-full px-2 py-1 text-xs font-medium text-brand-600 hover:bg-brand-50">
            {more ? __('Fewer', 'digispot-ai') : sprintf(/* translators: %d: number of more variables */ __('More (%d)', 'digispot-ai'), rest.length)}
            <ChevronDown size={12} className={more ? 'rotate-180' : ''} />
          </button>
        )}
      </div>
      {more && (
        <div className="mt-2 flex flex-wrap gap-1.5 border-t border-gray-200 pt-2">
          {rest.map((v) => (
            <VariableButton key={v.name} v={v} onInsert={onInsert} />
          ))}
        </div>
      )}
    </div>
  );
}

/** Length of the filled-in text against Google's cut-off. */
function LengthBar({ length, limit }: { length: number; limit: number }) {
  const over = length > limit;
  const short = length > 0 && length < limit * 0.4;
  const pct = Math.min(100, Math.round((length / limit) * 100));
  return (
    <div className="mt-1.5 flex items-center gap-2">
      <div className="h-1.5 flex-1 overflow-hidden rounded-full bg-gray-100">
        <div className={`h-full rounded-full transition-all ${over ? 'bg-amber-500' : short ? 'bg-gray-300' : 'bg-emerald-500'}`} style={{ width: `${pct}%` }} />
      </div>
      <span className={`w-28 text-right text-2xs ${over ? 'font-medium text-amber-700' : 'text-gray-500'}`}>
        {over
          ? __('Too long: Google cuts it', 'digispot-ai')
          : /* translators: 1: characters used, 2: recommended maximum */ sprintf(__('%1$d / %2$d characters', 'digispot-ai'), length, limit)}
      </span>
    </div>
  );
}

function Editor({
  state,
  object,
  onSaved,
  onDirty,
}: {
  state: TitlesMetaState;
  object: TitlesMetaObject;
  onSaved: (o: TitlesMetaObject) => void;
  onDirty: (dirty: boolean) => void;
}) {
  const [draft, setDraft] = useState<TitlesMetaSettings>(object.settings);
  const [preview, setPreview] = useState<{ example: string; title: string; description: string } | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [target, setTarget] = useState<Field>('title');
  const focused = useRef<{ field: Field; el: FieldEl | null }>({ field: 'title', el: null });

  // Reset the draft only when the type or its saved settings change. A separator save returns
  // fresh objects with the same settings, and must not wipe edits in progress.
  const savedKey = `${object.id}:${JSON.stringify(object.settings)}`;
  useEffect(() => {
    setDraft(object.settings);
    setNotice(null);
    setError(null);
    // eslint-disable-next-line react-hooks/exhaustive-deps -- savedKey stands for object.id + object.settings.
  }, [savedKey]);

  // Live preview on a real example, debounced.
  useEffect(() => {
    const t = window.setTimeout(() => {
      previewTitlesMeta(object.id, draft.title, draft.description)
        .then(setPreview)
        .catch(() => setPreview(null));
    }, 350);
    return () => window.clearTimeout(t);
  }, [object.id, draft.title, draft.description]);

  const changed = JSON.stringify(draft) !== JSON.stringify(object.settings);
  useEffect(() => onDirty(changed), [changed, onDirty]);

  const insert = (token: string) => {
    const { field, el } = focused.current;
    const value = draft[field];
    const start = el?.selectionStart ?? value.length;
    const end = el?.selectionEnd ?? value.length;
    const next = `${value.slice(0, start)}${token}${value.slice(end)}`;
    setDraft((d) => ({ ...d, [field]: next }));
    window.requestAnimationFrame(() => {
      el?.focus();
      el?.setSelectionRange(start + token.length, start + token.length);
    });
  };

  const run = async (fn: () => Promise<TitlesMetaObject>, done: string) => {
    setBusy(true);
    setError(null);
    setNotice(null);
    try {
      const saved = await fn();
      onSaved(saved);
      setNotice(done);
    } catch (e) {
      setError(toUserApiMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const canSave = changed || !object.saved;
  const isRecommended = JSON.stringify(draft) === JSON.stringify(object.recommended);
  const fieldProps = (field: Field) => ({
    value: draft[field],
    onChange: (e: React.ChangeEvent<FieldEl>) => setDraft((d) => ({ ...d, [field]: e.target.value })),
    onFocus: (e: React.FocusEvent<FieldEl>) => {
      focused.current = { field, el: e.currentTarget };
      setTarget(field);
    },
    onSelect: (e: React.SyntheticEvent<FieldEl>) => {
      focused.current = { field, el: e.currentTarget };
    },
    maxLength: 300,
    className:
      'block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 font-mono text-xs text-gray-800 shadow-[0_1px_2px_rgba(16,24,40,0.05)] focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-100',
  });

  return (
    <div className="min-w-0 space-y-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 className="text-base font-semibold text-gray-900">{object.label}</h2>
          <p className="text-xs text-gray-500">
            {sprintf(
              /* translators: %s: page type, e.g. Posts */
              __('How every page of type “%s” appears in Google, unless a page has its own SEO title or description.', 'digispot-ai'),
              object.label,
            )}
          </p>
        </div>
      </div>

      {object.saved ? (
        <div className="flex items-center gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-800">
          <CheckCircle2 size={14} className="shrink-0" />
          {__('Your template is active for this page type.', 'digispot-ai')}
        </div>
      ) : (
        <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-brand-200 bg-brand-50 px-3 py-2.5">
          <span className="flex items-center gap-2 text-xs text-brand-800">
            <Info size={14} className="shrink-0" />
            {__('Not set up yet: WordPress’s default title is used. Start from our recommended template, then adjust it if you like.', 'digispot-ai')}
          </span>
          {!isRecommended && (
            <Button size="sm" variant="outline" onClick={() => setDraft(object.recommended)}>
              <Sparkles />
              {__('Use recommended', 'digispot-ai')}
            </Button>
          )}
        </div>
      )}

      {notice && <AppNotice variant="success" message={notice} onDismiss={() => setNotice(null)} />}
      {error && <AppNotice variant="error" message={error} onDismiss={() => setError(null)} />}

      <div className="space-y-4">
        <div>
          <label htmlFor={`tm-title-${object.id}`} className="mb-1 block text-sm font-medium text-gray-800">
            {__('Search title', 'digispot-ai')}
          </label>
          <input id={`tm-title-${object.id}`} {...fieldProps('title')} />
          <LengthBar length={preview?.title.length ?? 0} limit={TITLE_LIMIT} />
        </div>
        <div>
          <label htmlFor={`tm-desc-${object.id}`} className="mb-1 block text-sm font-medium text-gray-800">
            {__('Search description', 'digispot-ai')}
          </label>
          <textarea
            id={`tm-desc-${object.id}`}
            rows={3}
            {...fieldProps('description')}
            className={`${fieldProps('description').className} resize-y`}
            placeholder={__('Leave empty to use each page’s own description or excerpt.', 'digispot-ai')}
          />
          <LengthBar length={preview?.description.length ?? 0} limit={DESCRIPTION_LIMIT} />
        </div>
        <VariablePicker state={state} object={object} target={target} onInsert={insert} />
      </div>

      <div>
        <div className="mb-1.5 text-sm font-medium text-gray-800">{__('Google preview', 'digispot-ai')}</div>
        <div className="rounded-xl border border-gray-200 bg-white p-4 shadow-[0_1px_3px_rgba(16,24,40,0.06)]">
          {preview?.example && (
            <div className="mb-2 text-2xs uppercase tracking-wide text-gray-400">
              {/* translators: %s: title of the example post or term */ sprintf(__('Example: “%s”', 'digispot-ai'), preview.example)}
            </div>
          )}
          <div className="truncate text-[19px] leading-snug text-[#1a0dab]">{preview?.title || __('Your title appears here', 'digispot-ai')}</div>
          <div className="mt-1 line-clamp-2 text-xs leading-relaxed text-[#4d5156]">
            {preview?.description || __('Your description appears here.', 'digispot-ai')}
          </div>
        </div>
      </div>

      <div>
        <div className="mb-1.5 text-sm font-medium text-gray-800">{__('Search visibility', 'digispot-ai')}</div>
        <div className="space-y-3 rounded-lg border border-gray-200 p-3">
          <ToggleSwitch
            id={`tm-noindex-${object.id}`}
            label={__('Hide these pages from Google (noindex)', 'digispot-ai')}
            description={__('Usually off. Turn on only for pages people should not find in search, like thin archives.', 'digispot-ai')}
            checked={draft.noindex}
            onChange={(v) => setDraft((d) => ({ ...d, noindex: v }))}
          />
          {draft.noindex && (
            <div className="flex items-start gap-2 rounded-md bg-amber-50 px-2.5 py-2 text-xs text-amber-800">
              <AlertTriangle size={14} className="mt-px shrink-0" />
              {sprintf(
                /* translators: %s: page type, e.g. Posts */
                __('Every page of type “%s” will drop out of Google after you save.', 'digispot-ai'),
                object.label,
              )}
            </div>
          )}
          <ToggleSwitch
            id={`tm-nofollow-${object.id}`}
            label={__('Don’t follow links on these pages (nofollow)', 'digispot-ai')}
            description={__('Usually off. Tells search engines not to follow the links on these pages.', 'digispot-ai')}
            checked={draft.nofollow}
            onChange={(v) => setDraft((d) => ({ ...d, nofollow: v }))}
          />
        </div>
      </div>

      <div className="sticky bottom-0 z-10 flex flex-wrap items-center justify-between gap-2 border-t border-gray-200 bg-white/95 py-3 backdrop-blur">
        <span className="text-xs text-gray-500">
          {changed ? __('You have unsaved changes.', 'digispot-ai') : object.saved ? __('All changes saved.', 'digispot-ai') : __('Save to start using this template.', 'digispot-ai')}
        </span>
        <div className="flex flex-wrap gap-2">
          {object.saved && !changed && (
            <Button variant="ghost" size="sm" disabled={busy} onClick={() => run(() => resetTitlesMeta(object.id), __('Back to WordPress defaults.', 'digispot-ai'))}>
              {__('Stop using a template', 'digispot-ai')}
            </Button>
          )}
          {changed && (
            <Button variant="outline" size="sm" disabled={busy} onClick={() => setDraft(object.settings)}>
              {__('Discard', 'digispot-ai')}
            </Button>
          )}
          <Button size="sm" disabled={busy || !canSave} onClick={() => run(() => saveTitlesMeta(object.id, draft), __('Saved. Your template is live.', 'digispot-ai'))}>
            {busy ? __('Saving…', 'digispot-ai') : __('Save', 'digispot-ai')}
          </Button>
        </div>
      </div>
    </div>
  );
}

/** Technical SEO → Titles & meta: title/description templates per page type. */
const TitlesMeta: React.FC = () => {
  const navigate = useNavigate();
  const [state, setState] = useState<TitlesMetaState | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [active, setActive] = useState<string>('pt_post');
  const [dirty, setDirty] = useState(false);

  const load = useCallback(() => {
    setError(null);
    getTitlesMeta()
      .then(setState)
      .catch((e: unknown) => setError(toUserApiMessage(e)));
  }, []);
  useEffect(load, [load]);

  const groups = useMemo(() => {
    const out = new Map<TitlesMetaObject['group'], TitlesMetaObject[]>();
    for (const o of state?.objects ?? []) out.set(o.group, [...(out.get(o.group) ?? []), o]);
    return [...out.entries()];
  }, [state]);

  const current = state?.objects.find((o) => o.id === active) ?? state?.objects[0];

  const replaceObject = (o: TitlesMetaObject) =>
    setState((s) => (s ? { ...s, objects: s.objects.map((x) => (x.id === o.id ? o : x)) } : s));

  const select = (id: string) => {
    if (id === current?.id) return;
    if (dirty && !window.confirm(__('You have unsaved changes. Leave them and switch?', 'digispot-ai'))) return;
    setDirty(false);
    setActive(id);
  };

  const changeSeparator = async (sep: string) => {
    try {
      setState(await saveSeparator(sep));
    } catch (e) {
      setError(toUserApiMessage(e));
    }
  };

  const customCount = state?.objects.filter((o) => o.saved).length ?? 0;

  return (
    <div className="space-y-4">
      <PageHeader
        title={__('Titles & meta', 'digispot-ai')}
        description={__('Set how each type of page appears in Google, once: posts, pages, categories, archives and search. Pages with their own SEO title keep it.', 'digispot-ai')}
        icon={<Heading size={16} />}
      />
      {error && <AppNotice variant="error" message={error} action={{ label: __('Try again', 'digispot-ai'), onClick: load }} />}
      {state?.head_owner && (
        <AppNotice
          variant="warning"
          message={sprintf(
            /* translators: %s: name of another SEO plugin */
            __('%s is printing your SEO tags, so these templates are saved but not used until you switch to Digispot.', 'digispot-ai'),
            state.head_owner,
          )}
        />
      )}
      {state && !state.module_enabled && (
        <AppNotice
          variant="warning"
          message={__('The Titles & meta module is turned off, so these templates are not used.', 'digispot-ai')}
          action={{ label: __('Open Modules', 'digispot-ai'), onClick: () => navigate('/settings/modules') }}
        />
      )}

      {!state && !error && <ListSkeleton rows={6} />}

      {state && current && (
        <Card className="overflow-visible border-gray-200 bg-white shadow-sm">
          <div className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-4 py-3">
            <div className="text-xs text-gray-600">
              {sprintf(
                /* translators: 1: number of page types with a template, 2: total page types */
                __('%1$d of %2$d page types use a template', 'digispot-ai'),
                customCount,
                state.objects.length,
              )}
            </div>
            <div className="flex flex-wrap items-center gap-2">
              <span className="text-xs font-medium text-gray-700">{__('Separator', 'digispot-ai')}</span>
              <div className="flex flex-wrap gap-1" role="group" aria-label={__('Separator', 'digispot-ai')}>
                {state.separators.map((sep) => (
                  <button
                    key={sep}
                    type="button"
                    aria-pressed={sep === state.separator}
                    onClick={() => changeSeparator(sep)}
                    className={`h-7 min-w-[1.75rem] rounded-md border px-1.5 text-sm transition-colors ${sep === state.separator ? 'border-brand-500 bg-brand-50 font-semibold text-brand-700' : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}
                  >
                    {sep}
                  </button>
                ))}
              </div>
              <span className="hidden text-2xs text-gray-400 sm:inline">
                {/* translators: %s: the separator character */ sprintf(__('e.g. Post title %s Site name', 'digispot-ai'), state.separator)}
              </span>
            </div>
          </div>
          <CardContent className="grid gap-6 p-4 md:grid-cols-[230px_minmax(0,1fr)]">
            <nav aria-label={__('Page types', 'digispot-ai')}>
              <div className="md:hidden">
                <AppSelect
                  value={current.id}
                  onChange={select}
                  aria-label={__('Page type', 'digispot-ai')}
                  options={state.objects.map((o) => ({ value: o.id, label: o.label, group: GROUP_LABELS[o.group] }))}
                />
              </div>
              <div className="hidden space-y-4 md:block">
                {groups.map(([group, list]) => (
                  <div key={group}>
                    <div className="mb-1 px-2 text-2xs font-semibold uppercase tracking-wide text-gray-400">{GROUP_LABELS[group]}</div>
                    <ul className="space-y-0.5">
                      {list.map((o) => {
                        const on = o.id === current.id;
                        return (
                          <li key={o.id}>
                            <button
                              type="button"
                              onClick={() => select(o.id)}
                              aria-current={on ? 'page' : undefined}
                              className={`flex w-full items-center justify-between gap-2 rounded-md px-2.5 py-1.5 text-left text-xs transition-colors ${on ? 'bg-brand-50 font-medium text-brand-700' : 'text-gray-700 hover:bg-gray-50'}`}
                            >
                              <span className="truncate">{o.label}</span>
                              <span className="flex shrink-0 items-center gap-1">
                                {o.saved && o.settings.noindex && (
                                  <EyeOff size={12} className="text-amber-600" aria-label={__('Hidden from Google', 'digispot-ai')} />
                                )}
                                {o.saved && (
                                  <span className="rounded-full bg-emerald-50 px-1.5 py-px text-2xs font-medium text-emerald-700">{__('Custom', 'digispot-ai')}</span>
                                )}
                              </span>
                            </button>
                          </li>
                        );
                      })}
                    </ul>
                  </div>
                ))}
              </div>
            </nav>
            <Editor state={state} object={current} onSaved={replaceObject} onDirty={setDirty} />
          </CardContent>
        </Card>
      )}
      <ImageAttributesCard />
      <p className="text-xs text-gray-500">
        {__('Every template change is recorded in SEO change history, where you can undo it.', 'digispot-ai')}{' '}
        <Link to="/seo-audit/changes" className="text-brand-600 hover:underline">
          {__('Open change history', 'digispot-ai')}
        </Link>
      </p>
    </div>
  );
};

export default TitlesMeta;
