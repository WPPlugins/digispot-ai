import { useEffect, useState } from 'react';
import { ImageIcon } from 'lucide-react';
import { __, _x, sprintf } from '@wordpress/i18n';
import { Card, CardContent } from '../ui/card';
import { Button } from '../ui/button';
import AppNotice, { type AppNoticeData } from '../ui/app-notice';
import { toUserApiMessage } from '../../api/apiErrors';
import { getLcp, setLcp, testLcp, type LcpPayload } from '../../api/lcpImageApi';

/**
 * Page report → Main image: the image the page's Largest Contentful Paint
 * waits for, with a one-click "load it first" fix, another-image picker and
 * a before/after PageSpeed test. Hidden when there is nothing to say.
 */
export default function MainImageCard({ postId }: { postId: number }) {
  const [data, setData] = useState<LcpPayload | null>(null);
  const [busy, setBusy] = useState('');
  const [picking, setPicking] = useState(false);
  const [notice, setNotice] = useState<AppNoticeData | null>(null);
  const [test, setTest] = useState<{ before: number | null; after: number | null } | null>(null);

  useEffect(() => {
    getLcp(postId)
      .then(setData)
      .catch(() => setData(null));
  }, [postId]);

  if (!data) return null;
  const el = data.element;
  const slowImage = !!el && (el.type === 'image' || el.type === 'background') && (data.lcp ?? 0) > 2.5;
  // Nothing to show: no chosen image, no slow image found, no images to pick from.
  if (!data.chosen && !slowImage && !data.rule && data.candidates.length === 0) return null;

  const apply = async (input: Parameters<typeof setLcp>[1], key: string) => {
    setBusy(key);
    const res = await setLcp(postId, input);
    setBusy('');
    if (!res.ok) {
      setNotice({ variant: 'error', message: res.message || __('The change could not be saved. Please try again.', 'digispot-ai') });
      return;
    }
    setData(res.state);
    setPicking(false);
    setTest(null);
    setNotice({ variant: 'success', message: res.message, autoDismissMs: 5000 });
  };

  const runTest = async () => {
    setBusy('test');
    try {
      const r = await testLcp(postId);
      setTest({ before: r.before, after: r.after });
    } catch (e) {
      setNotice({ variant: 'error', message: toUserApiMessage(e) });
    } finally {
      setBusy('');
    }
  };

  const reasons: string[] = [];
  if (el?.is_lazy) reasons.push(__('It is lazy-loaded.', 'digispot-ai'));
  if (el && !el.has_priority) reasons.push(__('The browser is not told to load it first.', 'digispot-ai'));
  const fmt = (s: number | null) => (s === null ? '—' : sprintf(_x('%ss', '%s: seconds', 'digispot-ai'), s.toFixed(1)));

  return (
    <Card>
      <CardContent className="space-y-3 p-4">
        <div className="flex items-center gap-2">
          <ImageIcon size={16} className="text-brand-600" />
          <h2 className="text-sm font-semibold text-gray-900">{__('Main image', 'digispot-ai')}</h2>
          {data.lcp !== null && <span className="text-xs text-gray-500">{sprintf(_x('Largest Contentful Paint %s (lab)', '%s: seconds', 'digispot-ai'), fmt(data.lcp))}</span>}
        </div>

        {notice && <AppNotice {...notice} onDismiss={() => setNotice(null)} />}

        {data.manager ? (
          <p className="text-sm text-gray-600">{sprintf(_x('%s already manages image loading. We left it in charge.', '%s: plugin name', 'digispot-ai'), data.manager)}</p>
        ) : data.chosen ? (
          <div className="flex flex-wrap items-center gap-3">
            <p className="min-w-0 flex-1 text-sm text-gray-700">
              {__('Loads first on this page:', 'digispot-ai')}{' '}
              <a href={data.chosen.url} target="_blank" rel="noreferrer" className="break-all text-brand-600 hover:text-brand-700">{data.chosen.url.split('/').pop()}</a>
            </p>
            <Button size="sm" variant="outline" disabled={!!busy} onClick={runTest}>{busy === 'test' ? __('Testing…', 'digispot-ai') : __('Test again', 'digispot-ai')}</Button>
            <Button size="sm" variant="ghost" disabled={!!busy} onClick={() => apply({ clear: true }, 'clear')}>{__('Stop', 'digispot-ai')}</Button>
          </div>
        ) : slowImage && el ? (
          <div className="space-y-2">
            <p className="text-sm font-medium text-amber-800">{__('The main image loads late', 'digispot-ai')}</p>
            <p className="break-all text-xs text-gray-600">{el.url || el.selector}</p>
            {reasons.length > 0 && <p className="text-xs text-gray-600">{reasons.join(' ')}</p>}
            {el.url ? (
              <Button size="sm" disabled={!!busy} onClick={() => apply({ url: el.url, type: el.type === 'background' ? 'background' : 'image', source: 'psi' }, 'fix')}>
                {busy === 'fix' ? __('Fixing…', 'digispot-ai') : __('Fix it', 'digispot-ai')}
              </Button>
            ) : (
              <p className="text-xs text-gray-500">{__('PageSpeed did not give the image address. Choose the image below.', 'digispot-ai')}</p>
            )}
          </div>
        ) : data.rule ? (
          <p className="text-sm text-gray-600">{__('The featured image loads first on pages of this type (Core Web Vitals → Main image rules).', 'digispot-ai')}</p>
        ) : (
          <p className="text-sm text-gray-600">{__('Pick the image visitors see first to make it load before everything else.', 'digispot-ai')}</p>
        )}

        {test && (
          <p className="text-sm text-gray-700">
            {sprintf(_x('Before %1$s → now %2$s', '%1$s, %2$s: seconds', 'digispot-ai'), fmt(test.before), fmt(test.after))}
          </p>
        )}

        {!data.manager && data.candidates.length > 0 && (
          <div>
            <button type="button" className="text-xs font-medium text-brand-600 hover:text-brand-700" onClick={() => setPicking(!picking)} aria-expanded={picking}>
              {data.chosen || slowImage ? __('Choose a different image', 'digispot-ai') : __('Choose the main image', 'digispot-ai')}
            </button>
            {picking && (
              <ul className="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4">
                {data.candidates.map((c) => (
                  <li key={c.attachment_id}>
                    <button
                      type="button"
                      disabled={!!busy}
                      onClick={() => apply({ attachment_id: c.attachment_id, type: 'image', source: 'manual' }, 'pick')}
                      className={`w-full rounded-md border p-1 text-left hover:border-brand-400 ${data.chosen?.attachment_id === c.attachment_id ? 'border-brand-500' : 'border-gray-200'}`}
                    >
                      {c.thumb ? <img src={c.thumb} alt="" className="h-20 w-full rounded object-cover" loading="lazy" /> : <div className="h-20 rounded bg-gray-100" />}
                      <span className="mt-1 block truncate text-2xs text-gray-600">{c.label}</span>
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </div>
        )}
      </CardContent>
    </Card>
  );
}
