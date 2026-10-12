import React, { useEffect, useRef, useState } from 'react';
import { Loader2 } from 'lucide-react';
import { __, _x, sprintf } from '@wordpress/i18n';
import { subscribeLoadActivity, type LoadActivity } from '../api/sharedGet';

const SHOW_BAR_AFTER_MS = 300;
const SHOW_NOTE_AFTER_MS = 2500;

/**
 * Real loading progress for the screen's data: a thin bar under the header
 * (reads done / reads started in this burst) and, when a load runs long, a
 * small "x of y loaded" note so nobody is left staring at skeletons.
 */
export function useLoadActivity(): { activity: LoadActivity; showBar: boolean; showNote: boolean } {
  const [activity, setActivity] = useState<LoadActivity>({ started: 0, done: 0 });
  const [elapsed, setElapsed] = useState(0);
  const burstStart = useRef<number | null>(null);

  useEffect(() => subscribeLoadActivity(setActivity), []);

  const busy = activity.started > activity.done;
  useEffect(() => {
    if (!busy) {
      burstStart.current = null;
      setElapsed(0);
      return;
    }
    if (burstStart.current === null) {
      burstStart.current = Date.now();
    }
    const tick = setInterval(() => setElapsed(Date.now() - (burstStart.current ?? Date.now())), 150);
    return () => clearInterval(tick);
  }, [busy]);

  return { activity, showBar: busy && elapsed >= SHOW_BAR_AFTER_MS, showNote: busy && elapsed >= SHOW_NOTE_AFTER_MS };
}

/** The bar; place it inside a positioned container (it sits on the container's bottom edge). */
export const LoadProgressBar: React.FC<{ activity: LoadActivity; visible: boolean }> = ({ activity, visible }) => {
  // Never show 0% (there is always work in flight) or 100% (that is the moment it disappears).
  const pct = activity.started > 0 ? Math.min(92, Math.max(12, Math.round((activity.done / activity.started) * 100))) : 0;
  return (
    <div
      className={`pointer-events-none absolute inset-x-0 bottom-0 h-0.5 overflow-hidden transition-opacity duration-300 ${visible ? 'opacity-100' : 'opacity-0'}`}
      role="progressbar"
      aria-label={__('Loading data', 'digispot-ai')}
      aria-valuemin={0}
      aria-valuemax={100}
      aria-valuenow={visible ? pct : undefined}
      aria-hidden={!visible}
    >
      <div className="ds-progress-fill h-full bg-gradient-to-r from-brand-400 via-brand-500 to-brand-600 transition-[width] duration-300 ease-out" style={{ width: `${visible ? pct : 0}%` }} />
    </div>
  );
};

/** "Loading your data… 12 of 18 ready" for slow loads. */
export const SlowLoadNote: React.FC<{ activity: LoadActivity; visible: boolean }> = ({ activity, visible }) => {
  if (!visible) {
    return null;
  }
  return (
    <div
      className="ds-fade-up fixed bottom-4 right-4 z-50 flex items-center gap-2 rounded-full border border-brand-200 bg-white/95 px-3 py-1.5 text-xs text-gray-700 shadow-card backdrop-blur"
      role="status"
      aria-live="polite"
    >
      <Loader2 size={14} className="animate-spin text-brand-600" aria-hidden="true" />
      <span>
        {sprintf(
          _x('Loading your data… %1$s of %2$s ready', '%1$s: finished requests, %2$s: total requests', 'digispot-ai'),
          activity.done,
          activity.started,
        )}
      </span>
    </div>
  );
};
