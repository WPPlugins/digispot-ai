import React, { useEffect, useRef, useState } from 'react';
import { CheckCircle, Loader, Square, XCircle } from 'lucide-react';
import type { RecentCompleted } from '../api/auditQueueApi';
import { addQueueSample, estimateSecondsLeft, type QueueSample } from '../lib/queue-eta';
import { __, _n, _x, sprintf } from '@wordpress/i18n';

interface QueueStatusProps {
  stats: {
    pending: number;
    processing: number;
    completed: number;
    failed: number;
    total: number;
  };
  recentCompleted?: RecentCompleted[];
  /** Shows "Stop audit" (with a confirm step) when given. */
  onCancel?: () => Promise<void> | void;
}

/** Score color for the inline badge. */
function scoreColor(score: number): string {
  if (score >= 80) return 'text-green-600';
  if (score >= 60) return 'text-yellow-600';
  if (score >= 40) return 'text-orange-500';
  return 'text-red-600';
}

/** "about 3 min left" / "less than a minute left" from seconds. */
function etaLabel(seconds: number): string {
  if (seconds < 60) return __('less than a minute left', 'digispot-ai');
  const minutes = Math.round(seconds / 60);
  if (minutes < 60) return sprintf(_n('about %d minute left', 'about %d minutes left', minutes, 'digispot-ai'), minutes);
  const hours = Math.round(minutes / 60);
  return sprintf(_n('about %d hour left', 'about %d hours left', hours, 'digispot-ai'), hours);
}

/**
 * Live progress of the audit queue. Fixed layout (header, bar, one status
 * line, a fixed-height list of finished pages) so nothing below it jumps
 * while pages finish.
 */
const QueueStatus: React.FC<QueueStatusProps> = ({ stats, recentCompleted, onCancel }) => {
  const done = stats.completed + stats.failed;
  const remaining = stats.pending + stats.processing;
  const total = Math.max(stats.total, done + remaining);
  const progressPercentage = total > 0 ? Math.min(100, Math.round((done / total) * 100)) : 0;

  // Pace from what this screen has seen, for a time estimate.
  const samples = useRef<QueueSample[]>([]);
  const [secondsLeft, setSecondsLeft] = useState<number | null>(null);
  const latest = useRef({ done, remaining });
  latest.current = { done, remaining };
  useEffect(() => {
    samples.current = addQueueSample(samples.current, { at: Date.now(), done });
    setSecondsLeft(estimateSecondsLeft(samples.current, remaining));
  }, [done, remaining]);
  // Re-sample on a timer too: when the queue stalls the counts stop changing,
  // and without this the last estimate would stay on screen forever. Repeating
  // the same `done` slows the measured pace and, once nothing has finished
  // inside the window, clears the estimate.
  useEffect(() => {
    const id = window.setInterval(() => {
      samples.current = addQueueSample(samples.current, { at: Date.now(), done: latest.current.done });
      setSecondsLeft(estimateSecondsLeft(samples.current, latest.current.remaining));
    }, 10_000);
    return () => window.clearInterval(id);
  }, []);

  const [confirming, setConfirming] = useState(false);
  const [cancelling, setCancelling] = useState(false);
  const stop = async () => {
    if (!onCancel) return;
    setCancelling(true);
    try {
      await onCancel();
    } finally {
      setCancelling(false);
      setConfirming(false);
    }
  };

  // Up to 5 most recently finished pages (newest first).
  const visibleCompleted = (recentCompleted || []).slice(0, 5);

  return (
    <div className="rounded-xl border border-gray-200 bg-white p-4 shadow-xs" role="status" aria-live="polite">
      {/* Header: what's happening, counts, and the stop control */}
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="flex min-w-0 items-center gap-2">
          <Loader size={16} className="shrink-0 animate-spin text-brand-600" aria-hidden="true" />
          <h3 className="text-sm font-semibold text-gray-900">{__('Running site audit…', 'digispot-ai')}</h3>
          <span className="text-xs font-semibold tabular-nums text-brand-700 ml-1">
            {sprintf(_x('%1$s of %2$s pages · %3$s%%', '%1$s: pages done, %2$s: pages in this audit, %3$s: percent', 'digispot-ai'), done.toLocaleString(), total.toLocaleString(), progressPercentage)}
          </span>
        </div>
        {onCancel && (
          <div className="flex items-center gap-2 text-xs">
            {confirming ? (
              <>
                <span className="text-gray-700">{__('Stop the audit? Pages already audited keep their new scores.', 'digispot-ai')}</span>
                <button
                  type="button"
                  onClick={stop}
                  disabled={cancelling}
                  className="rounded-md border border-red-200 bg-white px-2.5 py-1 font-semibold text-red-700 hover:bg-red-50 disabled:opacity-60"
                >
                  {cancelling ? __('Stopping…', 'digispot-ai') : __('Stop audit', 'digispot-ai')}
                </button>
                <button
                  type="button"
                  onClick={() => setConfirming(false)}
                  disabled={cancelling}
                  className="font-medium text-gray-600 hover:text-gray-900 disabled:opacity-60"
                >
                  {__('Keep running', 'digispot-ai')}
                </button>
              </>
            ) : (
              <button
                type="button"
                onClick={() => setConfirming(true)}
                className="inline-flex items-center gap-1 rounded-md border border-gray-300 bg-white px-2.5 py-1 font-medium text-gray-700 hover:bg-gray-50"
              >
                <Square size={10} aria-hidden="true" />
                {__('Stop', 'digispot-ai')}
              </button>
            )}
          </div>
        )}
      </div>

      {/* Progress bar */}
      <div
        className="mt-3.5 mb-1.5 h-2 w-full overflow-hidden rounded-full bg-gray-100 shadow-inner"
        role="progressbar"
        aria-valuemin={0}
        aria-valuemax={100}
        aria-valuenow={progressPercentage}
        aria-label={__('Audit progress', 'digispot-ai')}
      >
        <div className="h-2 rounded-full bg-brand-500 transition-all duration-700 ease-out relative" style={{ width: `${progressPercentage}%` }}>
          <div className="absolute inset-0 bg-white/20 animate-pulse"></div>
        </div>
      </div>

      {/* One status line: stage, counts and time left */}
      <div className="mt-2 flex min-h-[1.25rem] flex-wrap items-center gap-x-3 gap-y-1 text-xs">
        {stats.processing > 0 && (
          <span className="inline-flex items-center gap-1 text-blue-700">
            <Loader size={12} className="animate-spin" aria-hidden="true" />
            {sprintf(_x('%s auditing now', '%s: pages being audited', 'digispot-ai'), stats.processing)}
          </span>
        )}
        {stats.pending > 0 && (
          <span className="text-blue-700">{sprintf(_x('%s waiting', '%s: pages waiting in the queue', 'digispot-ai'), stats.pending.toLocaleString())}</span>
        )}
        {stats.completed > 0 && (
          <span className="inline-flex items-center gap-1 text-green-700">
            <CheckCircle size={12} aria-hidden="true" />
            {sprintf(_x('%s completed', '%s: completed', 'digispot-ai'), stats.completed.toLocaleString())}
          </span>
        )}
        {stats.failed > 0 && (
          <span className="inline-flex items-center gap-1 text-red-600">
            <XCircle size={12} aria-hidden="true" />
            {sprintf(_x('%s failed', '%s: failed', 'digispot-ai'), stats.failed)}
          </span>
        )}
        <span className="ml-auto text-gray-500">
          {secondsLeft !== null ? etaLabel(secondsLeft) : __('Runs in the background — you can keep working.', 'digispot-ai')}
        </span>
      </div>

      {/* Recently finished pages: fixed height so the page below never shifts */}
      {recentCompleted !== undefined && (
        <div className="mt-3.5 h-[5.75rem] overflow-y-auto rounded-lg border border-gray-100 bg-gray-50/50 px-3 py-2 shadow-inner">
          {visibleCompleted.length === 0 ? (
            <p className="text-xs text-gray-500">{__('Audited pages appear here as they finish.', 'digispot-ai')}</p>
          ) : (
            <ul className="space-y-0.5">
              {visibleCompleted.map((page) => (
                <li key={page.post_id} className="flex items-center gap-2 py-0.5 text-xs">
                  <CheckCircle size={12} className="shrink-0 text-green-500" aria-hidden="true" />
                  <span className="flex-1 truncate text-gray-700">{page.post_title}</span>
                  <span className={`font-semibold tabular-nums ${scoreColor(page.score)}`}>{page.score}/100</span>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </div>
  );
};

export default QueueStatus;
