/**
 * One-click "Turn on Title rewrite" for the audit finding "Your theme is
 * showing a different title than the one you set" (evidence.fix).
 */
import React, { useEffect, useState } from 'react';
import { CheckCircle2, Loader, RefreshCw } from 'lucide-react';
import { getHeadCompat, saveHeadCompat, HEAD_COMPAT_EVENT, type HeadCompat } from '../../api/headCompatApi';
import { triggerPageAudit } from '../../api/auditQueueApi';
import { __, _nx } from '@wordpress/i18n';
import { canAccess } from '../../lib/access';

/** One settings fetch per screen load, shared by every row that needs it. */
let compatPromise: Promise<HeadCompat> | null = null;
function loadCompat(): Promise<HeadCompat> {
  if (!compatPromise) {
    compatPromise = getHeadCompat().catch((err) => {
      compatPromise = null;
      throw err;
    });
  }
  return compatPromise;
}

interface TitleRewriteActionProps {
  /** Pages to re-check after turning it on. */
  postIds: number[];
  onDone?: () => void;
}

export const TitleRewriteAction: React.FC<TitleRewriteActionProps> = (props) =>
  // Title rewrite is a site setting: only people who can change it see the button.
  canAccess('settings') ? <TitleRewriteActionInner {...props} /> : null;

const TitleRewriteActionInner: React.FC<TitleRewriteActionProps> = ({ postIds, onDone }) => {
  const [state, setState] = useState<'checking' | 'ready' | 'saving' | 'done' | 'hidden' | 'error'>('checking');
  const [error, setError] = useState('');

  useEffect(() => {
    let alive = true;
    loadCompat()
      .then((compat) => {
        if (alive) setState(compat.title_rewrite.enabled ? 'hidden' : 'ready');
      })
      .catch(() => {
        if (alive) setState('ready');
      });
    // Turned on elsewhere (another row, the fix results, Settings): hide this button too.
    const onChange = (e: Event) => {
      const compat = (e as CustomEvent<HeadCompat>).detail;
      compatPromise = Promise.resolve(compat);
      if (alive && compat?.title_rewrite?.enabled) {
        setState((s) => (s === 'done' ? s : 'hidden'));
      }
    };
    window.addEventListener(HEAD_COMPAT_EVENT, onChange);
    return () => {
      alive = false;
      window.removeEventListener(HEAD_COMPAT_EVENT, onChange);
    };
  }, []);

  const enable = async () => {
    setState('saving');
    setError('');
    try {
      const compat = await saveHeadCompat({ title_rewrite: true });
      compatPromise = Promise.resolve(compat);
      await Promise.allSettled(postIds.map((id) => triggerPageAudit(id)));
      setState('done');
      onDone?.();
    } catch (err) {
      setError(err instanceof Error ? err.message : __('Could not turn on Title rewrite.', 'digispot-ai'));
      setState('error');
    }
  };

  if (state === 'hidden' || state === 'checking') return null;

  if (state === 'done') {
    return (
      <p className="mt-2 inline-flex items-center gap-1.5 text-2xs font-medium text-emerald-800">
        <CheckCircle2 className="h-3.5 w-3.5 text-emerald-600" aria-hidden />
        {_nx('Title rewrite is on. Re-checking your page…', 'Title rewrite is on. Re-checking your pages…', postIds.length, 'count', 'digispot-ai')}
      </p>
    );
  }

  return (
    <div className="mt-2 flex flex-wrap items-center gap-2">
      <button
        type="button"
        onClick={enable}
        disabled={state === 'saving'}
        className="inline-flex items-center gap-1.5 rounded-md bg-brand-500 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-600 hover:text-white disabled:opacity-60"
      >
        {state === 'saving' ? <Loader className="h-3.5 w-3.5 animate-spin" /> : <RefreshCw className="h-3.5 w-3.5" />}
        {__('Turn on Title rewrite', 'digispot-ai')}
      </button>
      {state === 'error' && <span className="text-2xs text-red-700">{error}</span>}
    </div>
  );
};

export default TitleRewriteAction;
