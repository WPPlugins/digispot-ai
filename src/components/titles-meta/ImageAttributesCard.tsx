import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Image as ImageIcon, Wand2 } from 'lucide-react';
import { Card, CardContent } from '../ui/card';
import { Button } from '../ui/button';
import { ToggleSwitch } from '../ui/toggle-switch';
import { AppSelect } from '../ui/app-select';
import { ListSkeleton } from '../ui/skeleton';
import AppNotice from '../ui/app-notice';
import { toUserApiMessage } from '../../api/apiErrors';
import { getImagesWithoutAlt } from '../../api/seoIssuesApi';
import {
  getImageAttributes,
  previewImageAttributes,
  saveImageAttributes,
  type ImageAttributesPreview,
  type ImageAttributesSettings,
  type ImageAttributesState,
} from '../../api/titlesMetaApi';

const inputClass =
  'block w-full rounded-md border border-gray-300 bg-white px-2.5 py-1.5 font-mono text-xs text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20';

type TemplateField = 'alt_template' | 'title_template';

const CASING_LABELS: Record<ImageAttributesSettings['casing'], string> = {
  title: __('Title Case', 'digispot-ai'),
  sentence: __('Sentence case', 'digispot-ai'),
  none: __('Keep as it is', 'digispot-ai'),
};

/**
 * Technical SEO → Titles & meta → Images: automatic alt and title text for
 * images that have none (Digispot_Image_SEO). Nothing is written to images.
 */
const ImageAttributesCard: React.FC = () => {
  const [state, setState] = useState<ImageAttributesState | null>(null);
  const [draft, setDraft] = useState<ImageAttributesSettings | null>(null);
  const [preview, setPreview] = useState<ImageAttributesPreview | null>(null);
  const [missing, setMissing] = useState<number | null>(null);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const focused = useRef<{ field: TemplateField; el: HTMLInputElement | null }>({ field: 'alt_template', el: null });

  const load = useCallback(() => {
    setLoadError(null);
    getImageAttributes()
      .then((s) => {
        setState(s);
        setDraft(s.settings);
        setPreview(s.preview);
      })
      .catch((e: unknown) => setLoadError(toUserApiMessage(e)));
    // The AI link count is a nice-to-have: hide it when the audit data can't load.
    getImagesWithoutAlt<{ total?: number; items?: unknown[] }>()
      .then((d) => setMissing(typeof d.total === 'number' ? d.total : (d.items?.length ?? 0)))
      .catch(() => setMissing(null));
  }, []);
  useEffect(load, [load]);

  // Live preview, debounced.
  useEffect(() => {
    if (!draft || !state) return;
    const t = window.setTimeout(() => {
      previewImageAttributes(draft)
        .then(setPreview)
        .catch(() => undefined);
    }, 350);
    return () => window.clearTimeout(t);
  }, [draft, state]);

  if (loadError) {
    return (
      <AppNotice
        variant="error"
        title={__('Could not load image settings', 'digispot-ai')}
        message={loadError}
        action={{ label: __('Try again', 'digispot-ai'), onClick: load }}
      />
    );
  }
  if (!state || !draft) {
    return (
      <Card className="relative overflow-hidden group shadow-sm hover:shadow-md transition-all duration-500 border-gray-200/80 bg-white/95 backdrop-blur-sm">
        <CardContent className="p-4">
          <ListSkeleton rows={3} />
        </CardContent>
      </Card>
    );
  }

  const set = (patch: Partial<ImageAttributesSettings>) => setDraft((d) => (d ? { ...d, ...patch } : d));
  const dirty = JSON.stringify(draft) !== JSON.stringify(state.settings);
  const isDefault = JSON.stringify(draft) === JSON.stringify(state.defaults);

  const insert = (token: string) => {
    const { field, el } = focused.current;
    const value = draft[field];
    const start = el?.selectionStart ?? value.length;
    const end = el?.selectionEnd ?? value.length;
    set({ [field]: `${value.slice(0, start)}${token}${value.slice(end)}` } as Partial<ImageAttributesSettings>);
    window.requestAnimationFrame(() => {
      el?.focus();
      el?.setSelectionRange(start + token.length, start + token.length);
    });
  };

  const templateProps = (field: TemplateField) => ({
    value: draft[field],
    maxLength: 300,
    onChange: (e: React.ChangeEvent<HTMLInputElement>) => set({ [field]: e.target.value } as Partial<ImageAttributesSettings>),
    onFocus: (e: React.FocusEvent<HTMLInputElement>) => {
      focused.current = { field, el: e.currentTarget };
    },
    onSelect: (e: React.SyntheticEvent<HTMLInputElement>) => {
      focused.current = { field, el: e.currentTarget };
    },
    className: `mt-1 ${inputClass}`,
  });

  const save = async () => {
    setBusy(true);
    setError(null);
    setNotice(null);
    try {
      const next = await saveImageAttributes(draft);
      setState(next);
      setDraft(next.settings);
      setNotice(__('Saved. Visitors see the new image text on their next page view.', 'digispot-ai'));
    } catch (e) {
      setError(toUserApiMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const showChips = draft.alt_fallback || draft.title_fallback;

  return (
    <Card className="relative overflow-hidden group shadow-sm hover:shadow-md transition-all duration-500 border-gray-200/80 bg-white/95 backdrop-blur-sm">
      <CardContent className="space-y-4 p-4">
        <div className="flex items-start gap-2">
          <ImageIcon size={16} className="mt-0.5 shrink-0 text-gray-500" aria-hidden />
          <div>
            <h2 className="text-base flex items-center font-semibold text-gray-900"><span className="w-1 h-4 bg-gradient-to-b from-brand-500 to-brand-700 rounded-full mr-2 shadow-sm"></span>{__('Images', 'digispot-ai')}</h2>
            <p className="text-xs text-gray-600">
              {__('Alt text tells search engines and screen readers what an image shows. When an image has none, Digispot adds it as the page is shown. Your images and pages are not changed.', 'digispot-ai')}
            </p>
          </div>
        </div>

        {notice && <AppNotice variant="success" message={notice} onDismiss={() => setNotice(null)} />}
        {error && <AppNotice variant="error" message={error} onDismiss={() => setError(null)} />}

        <div className="space-y-3">
          <ToggleSwitch
            id="img-alt-fallback"
            label={__('Add alt text to images that have none', 'digispot-ai')}
            checked={draft.alt_fallback}
            onChange={(v) => set({ alt_fallback: v })}
          />
          {draft.alt_fallback && (
            <label className="block text-xs font-semibold text-gray-700">
              {__('Alt text template', 'digispot-ai')}
              <input {...templateProps('alt_template')} />
              <span className="mt-1 block font-normal text-gray-500">
                {__('The image’s own alt text from the media library is used first. Camera file names such as IMG_2034 use the page title instead.', 'digispot-ai')}
              </span>
            </label>
          )}

          <ToggleSwitch
            id="img-title-fallback"
            label={__('Add a title to images that have none', 'digispot-ai')}
            checked={draft.title_fallback}
            onChange={(v) => set({ title_fallback: v })}
          />
          {draft.title_fallback && (
            <label className="block text-xs font-semibold text-gray-700">
              {__('Title template', 'digispot-ai')}
              <input {...templateProps('title_template')} />
            </label>
          )}

          {showChips && (
            <div>
              <div className="mb-1 text-xs text-gray-500">{__('Click a variable to insert it where the cursor is:', 'digispot-ai')}</div>
              <div className="flex flex-wrap gap-1">
                {state.variables.map((v) => (
                  <button
                    key={v.name}
                    type="button"
                    title={v.label}
                    onClick={() => insert(`%${v.name}%`)}
                    className="rounded border border-gray-200 bg-gray-50 px-1.5 py-0.5 font-mono text-3xs text-gray-700 hover:border-brand-300 hover:bg-brand-50"
                  >
                    %{v.name}%
                  </button>
                ))}
              </div>
            </div>
          )}

          {showChips && (
            <div className="block max-w-xs text-xs font-semibold text-gray-700">
              <span id="img-casing-label">{__('Capitalise file names', 'digispot-ai')}</span>
              <AppSelect
                aria-labelledby="img-casing-label"
                value={draft.casing}
                onChange={(v) => set({ casing: v as ImageAttributesSettings['casing'] })}
                options={(Object.keys(CASING_LABELS) as ImageAttributesSettings['casing'][]).map((c) => ({ value: c, label: CASING_LABELS[c] }))}
                className="mt-1 font-normal"
              />
            </div>
          )}

          <ToggleSwitch
            id="img-respect-decorative"
            label={__('Leave decorative images without alt text', 'digispot-ai')}
            description={__('An image you marked decorative in its HTML (alt="") is left empty, so screen readers skip it. Media library images whose alt field is blank still get alt text. Turn off to fill decorative images too.', 'digispot-ai')}
            checked={draft.respect_decorative}
            onChange={(v) => set({ respect_decorative: v })}
          />
        </div>

        {showChips && (
          <div className="rounded-md border border-gray-200 bg-white p-3">
            {preview ? (
              <div className="flex items-start gap-3">
                {preview.image_url && (
                  <img src={preview.image_url} alt="" className="h-14 w-14 shrink-0 rounded border border-gray-200 object-cover" />
                )}
                <div className="min-w-0 space-y-0.5 text-xs">
                  <div className="text-3xs uppercase tracking-wide text-gray-500">
                    {preview.page_title
                      ? sprintf(
                          /* translators: 1: image file name, 2: page title */
                          __('Preview: %1$s on “%2$s”, if it had no alt text', 'digispot-ai'),
                          preview.file,
                          preview.page_title,
                        )
                      : sprintf(
                          /* translators: %s: image file name */
                          __('Preview: %s, if it had no alt text', 'digispot-ai'),
                          preview.file,
                        )}
                  </div>
                  {draft.alt_fallback && (
                    <div className="break-words">
                      <span className="text-gray-500">{__('Alt:', 'digispot-ai')}</span> {preview.alt || <span className="text-gray-400">{__('(none)', 'digispot-ai')}</span>}
                    </div>
                  )}
                  {draft.title_fallback && (
                    <div className="break-words">
                      <span className="text-gray-500">{__('Title:', 'digispot-ai')}</span> {preview.title || <span className="text-gray-400">{__('(none)', 'digispot-ai')}</span>}
                    </div>
                  )}
                  {draft.alt_fallback && preview.library_alt && (
                    <div className="text-xs text-gray-500">
                      {sprintf(
                        /* translators: %s: the image's alt text from the media library */
                        __('This image has its own alt text in the media library (“%s”), so that is used on your pages.', 'digispot-ai'),
                        preview.library_alt,
                      )}
                    </div>
                  )}
                </div>
              </div>
            ) : (
              <div className="text-xs text-gray-500">{__('Upload an image to the media library to see a preview.', 'digispot-ai')}</div>
            )}
          </div>
        )}

        <div className="flex flex-wrap items-center gap-2">
          <Button disabled={busy || !dirty} onClick={save}>
            {__('Save', 'digispot-ai')}
          </Button>
          {!isDefault && (
            <Button variant="outline" disabled={busy} onClick={() => setDraft(state.defaults)}>
              {__('Use recommended', 'digispot-ai')}
            </Button>
          )}
          {missing !== null && missing > 0 && (
            <Link
              to="/seo-audit/issues?issue=images&fix=image-alt"
              className="ml-auto inline-flex items-center gap-1.5 text-xs font-medium text-brand-600 hover:underline"
            >
              <Wand2 size={13} aria-hidden />
              {sprintf(
                /* translators: %d: number of images without alt text */
                _n('Write alt text with AI (%d image)', 'Write alt text with AI (%d images)', missing, 'digispot-ai'),
                missing,
              )}
            </Link>
          )}
        </div>
        <p className="text-xs text-gray-500">
          {__('Automatic alt text is a safety net. The SEO audit still lists images without their own alt text, so you can write real descriptions.', 'digispot-ai')}
        </p>
      </CardContent>
    </Card>
  );
};

export default ImageAttributesCard;
