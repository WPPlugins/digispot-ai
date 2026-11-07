import { useCallback, useEffect, useRef, useState } from 'react';
import { getQueueStats, processBatch, triggerSiteAudit, type QueueStats } from '../api/auditQueueApi';

/**
 * Audit queue progress for a screen that shows it inline.
 *
 * WP-Cron works the queue; while pages are waiting the open screen also
 * processes a small batch per tick so progress moves on hosts where cron is
 * slow. Nothing waiting: a cheap stats read, and the poll stops once the
 * queue is idle. `onDone` fires when a running audit finishes.
 */
export function useAuditProgress(onDone?: () => void) {
  const [stats, setStats] = useState<QueueStats | null>(null);
  const [starting, setStarting] = useState(false);
  const [startError, setStartError] = useState<string | null>(null);
  const doneRef = useRef(onDone);
  doneRef.current = onDone;
  const kickRef = useRef<() => void>(() => {});

  useEffect(() => {
    let timer: ReturnType<typeof setInterval> | undefined;
    let prevActive = 0;
    let inFlight = false;
    let pending = 0;
    let alive = true;

    const tick = async () => {
      if (inFlight || !alive) return;
      inFlight = true;
      try {
        const s = pending > 0 ? (await processBatch()).stats : await getQueueStats();
        if (!alive) return;
        setStats(s);
        pending = s.pending;
        const active = s.pending + s.processing;
        if (prevActive > 0 && active === 0) {
          doneRef.current?.();
        }
        prevActive = active;
        if (active > 0 && !timer) {
          timer = setInterval(tick, 3000);
        } else if (active === 0 && timer) {
          clearInterval(timer);
          timer = undefined;
        }
      } catch {
        // best-effort
      } finally {
        inFlight = false;
      }
    };

    kickRef.current = () => {
      pending = 1;
      tick();
    };
    tick();
    return () => {
      alive = false;
      if (timer) clearInterval(timer);
    };
  }, []);

  const start = useCallback(async () => {
    setStarting(true);
    setStartError(null);
    try {
      await triggerSiteAudit();
      kickRef.current();
    } catch (e) {
      setStartError(e instanceof Error ? e.message : String(e));
    } finally {
      setStarting(false);
    }
  }, []);

  const running = !!stats && stats.pending + stats.processing > 0;
  const done = stats ? stats.completed + stats.failed : 0;
  const total = stats ? Math.max(stats.total, done + stats.pending + stats.processing) : 0;
  const percent = total > 0 ? Math.min(100, Math.round((done / total) * 100)) : 0;

  return { stats, running, percent, start, starting, startError };
}
