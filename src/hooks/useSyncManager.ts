import { useState, useMemo, useCallback, useEffect } from 'react';
import { getApi, readResponseJson } from '../api/getApi';
import { getLatestSyncJob, startBackgroundSync } from '../api/googleApi';
import { onGoogleConnectionChanged } from '../lib/googleConnectionEvents';
import { canAccess } from '../lib/access';
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

export type SyncServiceType = 'gsc' | 'ga4' | 'gbp';

const BACKGROUND_SYNC_POLL_MS = 5000;
/** No job row by then: WP-Cron is not running on this site. */
const BACKGROUND_SYNC_START_MS = 30000;
const BACKGROUND_SYNC_LIMIT_MS = 10 * 60 * 1000;

export interface UseSyncManagerReturn {
  syncing: boolean;
  syncStatus: string | null;
  syncError: string | null;
  rateLimited: boolean;
  lastSyncTime: number | null;
  shouldHideSyncButton: boolean;
  minutesUntilNextSync: number;
  triggerSync: () => Promise<any>;
  setSyncStatus: (status: string | null) => void;
  clearSyncError: () => void;
}

/**
 * Age of a sync job in minutes.
 *
 * Prefer started_at_unix from the API (UTC seconds). started_at is site-local
 * "Y-m-d H:i:s" with no offset — never append Z, which would treat it as UTC.
 */
export function jobAgeMinutes(
  job: { started_at?: string; started_at_unix?: number | null },
  nowMs: number = Date.now()
): number {
  const unix = job.started_at_unix;
  if (typeof unix === 'number' && Number.isFinite(unix) && unix > 0) {
    return (nowMs - unix * 1000) / 60000;
  }
  const startedAt = job.started_at;
  if (!startedAt) return 0;
  const started = new Date(startedAt.replace(' ', 'T')).getTime();
  if (Number.isNaN(started)) return 999;
  return (nowMs - started) / 60000;
}

/** Whether a clear-stuck POST actually failed rows. Missing or 0 is not a failure. */
export function stuckClearOutcome(
  responseOk: boolean,
  clearedCount: unknown
): 'confirmed' | 'none_cleared' | 'request_failed' {
  if (!responseOk) return 'request_failed';
  const count = typeof clearedCount === 'number' ? clearedCount : Number(clearedCount);
  if (!Number.isFinite(count) || count <= 0) return 'none_cleared';
  return 'confirmed';
}

export function useSyncManager(service: SyncServiceType): UseSyncManagerReturn {
  const [syncing, setSyncing] = useState(false);
  const [syncStatus, setSyncStatus] = useState<string | null>(null);
  const [syncError, setSyncError] = useState<string | null>(null);
  const [rateLimited, setRateLimited] = useState(false);
  const [lastSyncTime, setLastSyncTime] = useState<number | null>(null);

  const serviceNames = {
    gsc: __('Search Console', 'digispot-ai'),
    ga4: 'Analytics',
    gbp: __('Business Profile', 'digispot-ai')
  };

  // Check for running jobs on mount and poll while running
  useEffect(() => {
    let pollInterval: NodeJS.Timeout | undefined;

    const clearStuckJobs = async (): Promise<'confirmed' | 'none_cleared' | 'request_failed'> => {
      try {
        const response = await getApi('/google/clear-stuck-jobs', { method: 'POST' });
        if (!response.ok) return 'request_failed';
        const body = await readResponseJson<{ cleared_count?: unknown }>(response);
        return stuckClearOutcome(true, body?.cleared_count);
      } catch {
        return 'request_failed';
      }
    };

    const checkRunningJobs = async () => {
      try {
        const response = await getApi('/google/sync-history?page=1&per_page=5');

        if (!response.ok) return;

        const data = await readResponseJson<any>(response);

        const activeJob = data.items?.find((job: any) =>
          job.service === service &&
          (job.status === 'running' || job.status === 'pending')
        );

        const recentFailedJob = !activeJob
          ? data.items?.find((job: any) =>
              job.service === service &&
              job.status === 'failed' &&
              job.error &&
              !job.error.includes('Superseded') &&
              !job.error.includes('Manually cleared')
            )
          : null;

        if (activeJob) {
          const errMsg = activeJob.error || '';
          const ageMin = jobAgeMinutes(activeJob);
          const isRateLimited = /rate limit|quota/i.test(errMsg);
          // Rate-limited pending jobs wait up to ~15m before we treat them as stuck
          const isStale = ageMin > 10 && !(activeJob.status === 'pending' && isRateLimited && ageMin < 20);

          if (isStale) {
            const outcome = await clearStuckJobs();
            // Only a POST that cleared at least one row is a real failure.
            // cleared_count 0 (clock skew, job already finished) and transport
            // or permission failures must not stop the poll or show an error.
            if (outcome === 'confirmed') {
              setSyncing(false);
              setSyncStatus(null);
              setSyncError(
                errMsg && !/rate limit|quota|timed out/i.test(errMsg)
                  ? errMsg
                  : __('Sync did not complete. Click Sync to try again.', 'digispot-ai')
              );
              if (pollInterval) {
                clearInterval(pollInterval);
                pollInterval = undefined;
              }
              return;
            }
          }

          if (activeJob.status === 'pending' && errMsg && !isRateLimited) {
            setSyncing(false);
            setSyncStatus(null);
            setSyncError(errMsg);
            if (pollInterval) {
              clearInterval(pollInterval);
              pollInterval = undefined;
            }
            return;
          }

          setSyncing(true);

          if (activeJob.status === 'pending') {
            setSyncStatus(isRateLimited
              ? sprintf(_x('%s sync paused (rate limited)...', '%s: service names', 'digispot-ai'), serviceNames[service])
              : sprintf(_x('%s sync waiting to resume...', '%s: service names', 'digispot-ai'), serviceNames[service]));
          } else {
            setSyncStatus(sprintf(_x('%s sync in progress...', '%s: service names', 'digispot-ai'), serviceNames[service]));
          }

          if (!pollInterval) {
            pollInterval = setInterval(checkRunningJobs, 5000);
          }
        } else if (recentFailedJob?.error) {
          setSyncing(false);
          setSyncStatus(null);
          setSyncError(recentFailedJob.error);
          if (pollInterval) {
            clearInterval(pollInterval);
            pollInterval = undefined;
          }
        } else {
          setSyncing(false);
          setSyncStatus(null);
          if (pollInterval) {
            clearInterval(pollInterval);
            pollInterval = undefined;
          }
        }
      } catch (error) {
        console.error('Failed to check running jobs:', error);
      }
    };

    checkRunningJobs();

    const stop = onGoogleConnectionChanged((detail) => {
      const matches =
        (service === 'gsc' && detail.service === 'gsc') ||
        (service === 'ga4' && detail.service === 'analytics') ||
        (service === 'gbp' && detail.service === 'gbp');
      if (!matches || detail.action !== 'disconnect') {
        return;
      }
      setSyncing(false);
      setSyncStatus(null);
      setSyncError(null);
      setRateLimited(false);
      setLastSyncTime(null);
    });

    return () => {
      stop();
      if (pollInterval) {
        clearInterval(pollInterval);
      }
    };
  }, [service]);

  const shouldHideSyncButton = useMemo(() => {
    if (!canAccess('settings')) return true;
    if (syncError) return false;
    if (syncing || rateLimited) return true;

    if (lastSyncTime) {
      const thirtyMinsAgo = Date.now() - (30 * 60 * 1000);
      return lastSyncTime > thirtyMinsAgo;
    }

    return false;
  }, [syncing, rateLimited, lastSyncTime, syncError]);

  const minutesUntilNextSync = useMemo(() => {
    if (!lastSyncTime) return 0;

    const thirtyMinsInMs = 30 * 60 * 1000;
    const timeSinceSync = Date.now() - lastSyncTime;
    const timeRemaining = thirtyMinsInMs - timeSinceSync;

    return Math.max(0, Math.ceil(timeRemaining / 60000));
  }, [lastSyncTime]);

  /**
   * GSC and GA4 sync in WP-Cron so "Sync now" never hits a host's request
   * time limit. Resolves with the finished job, or null when the background
   * run never started (cron off): the caller then syncs inside the request.
   */
  const runInBackground = useCallback(async (svc: 'gsc' | 'ga4') => {
    const start = await startBackgroundSync(svc);
    const since = (start.requested_at || Math.floor(Date.now() / 1000)) - 5;
    const begun = Date.now();
    let seen = false;
    while (Date.now() - begun < BACKGROUND_SYNC_LIMIT_MS) {
      await new Promise((resolve) => setTimeout(resolve, BACKGROUND_SYNC_POLL_MS));
      const job = await getLatestSyncJob(svc);
      const ours = !!job && (job.started_at_unix ?? 0) >= since;
      if (ours && job.status === 'completed') return job;
      if (ours && job.status === 'failed') throw new Error(job.error || __('Sync failed', 'digispot-ai'));
      seen = seen || ours;
      if (!seen && Date.now() - begun > BACKGROUND_SYNC_START_MS) return null;
    }
    throw new Error(__('The sync is still running in the background. Check back in a few minutes.', 'digispot-ai'));
  }, []);

  const triggerSync = useCallback(async () => {
    const serviceName = serviceNames[service];
    // Pulling fresh data from Google is a site-settings action; the scheduled sync still runs for everyone.
    if (!canAccess('settings')) {
      setSyncError(__('Ask an administrator or SEO Manager to sync now. Data also refreshes on its own about every 12 hours.', 'digispot-ai'));
      return;
    }

    setSyncStatus(sprintf(_x('Syncing %s...', '%s: service name', 'digispot-ai'), serviceName));
    setSyncing(true);
    setSyncError(null);

    try {
      if (service === 'gsc' || service === 'ga4') {
        const job = await runInBackground(service);
        if (job) {
          setLastSyncTime(Date.now());
          setSyncStatus(sprintf(_x('%s synced successfully', '%s: service name', 'digispot-ai'), serviceName));
          setTimeout(() => {
            setSyncStatus(null);
            setSyncing(false);
          }, 3000);
          return { status: 'completed', service, pages_synced: job.pages_synced };
        }
      }

      const response = await getApi(`/google/sync/${service}`, {
        method: 'POST',
      });

      const data = await readResponseJson<any>(response);

      if (!response.ok) {
        if (response.status === 429) {
          const retryAfter = 15 * 60 * 1000;
          const retryTime = Date.now() + retryAfter;

          setRateLimited(true);
          const minutesLeft = Math.ceil(retryAfter / 60000);
          setSyncStatus(sprintf(_nx('Rate limited. Retry in %s minute.', 'Rate limited. Retry in %s minutes.', minutesLeft, '%s: minutes until retry', 'digispot-ai'), minutesLeft));
          setSyncing(false);

          setTimeout(() => {
            setRateLimited(false);
            setSyncStatus(null);
          }, retryAfter);

          const error = new Error('rate_limited');
          (error as any).retryTime = retryTime;
          throw error;
        }

        const errorMsg = data.message || data.code || __('Sync failed', 'digispot-ai');
        throw new Error(errorMsg);
      }

      setLastSyncTime(Date.now());
      setSyncStatus(sprintf(_x('%s synced successfully', '%s: service name', 'digispot-ai'), serviceName));

      setTimeout(() => {
        setSyncStatus(null);
        setSyncing(false);
      }, 3000);

      return data;

    } catch (error: any) {
      setSyncing(false);

      if (error.message !== 'rate_limited') {
        setSyncError(error.message || __('Sync failed', 'digispot-ai'));
        setSyncStatus(null);
      }

      throw error;
    }
  }, [service, runInBackground]);

  const clearSyncError = useCallback(() => {
    setSyncError(null);
  }, []);

  return {
    syncing,
    syncStatus,
    syncError,
    rateLimited,
    lastSyncTime,
    shouldHideSyncButton,
    minutesUntilNextSync,
    triggerSync,
    setSyncStatus,
    clearSyncError
  };
}
