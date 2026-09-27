import { useState, useMemo, useCallback, useEffect } from 'react';
import { getApi, readResponseJson } from '../api/getApi';
import { onGoogleConnectionChanged } from '../lib/googleConnectionEvents';

export type SyncServiceType = 'gsc' | 'ga4' | 'gbp';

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

export function useSyncManager(service: SyncServiceType): UseSyncManagerReturn {
  const [syncing, setSyncing] = useState(false);
  const [syncStatus, setSyncStatus] = useState<string | null>(null);
  const [syncError, setSyncError] = useState<string | null>(null);
  const [rateLimited, setRateLimited] = useState(false);
  const [lastSyncTime, setLastSyncTime] = useState<number | null>(null);

  const serviceNames = {
    gsc: 'Search Console',
    ga4: 'Analytics',
    gbp: 'Business Profile'
  };

  // Check for running jobs on mount and poll while running
  useEffect(() => {
    let pollInterval: NodeJS.Timeout | undefined;

    const jobAgeMinutes = (startedAt?: string): number => {
      if (!startedAt) return 0;
      const started = new Date(startedAt.replace(' ', 'T') + 'Z').getTime();
      if (Number.isNaN(started)) return 999;
      return (Date.now() - started) / 60000;
    };

    const clearStuckJobs = async () => {
      try {
        await getApi('/google/clear-stuck-jobs', { method: 'POST' });
      } catch {
        // Non-fatal — UI will still treat old jobs as stale client-side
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
          const ageMin = jobAgeMinutes(activeJob.started_at);
          const isRateLimited = /rate limit|quota/i.test(errMsg);
          // Rate-limited pending jobs wait up to ~15m before we treat them as stuck
          const isStale = ageMin > 10 && !(activeJob.status === 'pending' && isRateLimited && ageMin < 20);

          if (isStale) {
            await clearStuckJobs();
            setSyncing(false);
            setSyncStatus(null);
            setSyncError(
              errMsg && !/rate limit|quota|timed out/i.test(errMsg)
                ? errMsg
                : 'Sync did not complete. Click Sync to try again.'
            );
            if (pollInterval) {
              clearInterval(pollInterval);
              pollInterval = undefined;
            }
            return;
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
              ? `${serviceNames[service]} sync paused (rate limited)...`
              : `${serviceNames[service]} sync waiting to resume...`);
          } else {
            setSyncStatus(`${serviceNames[service]} sync in progress...`);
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

  const triggerSync = useCallback(async () => {
    const serviceName = serviceNames[service];

    setSyncStatus(`Syncing ${serviceName}...`);
    setSyncing(true);
    setSyncError(null);

    try {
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
          setSyncStatus(`Rate limited. Retry in ${minutesLeft} minutes.`);
          setSyncing(false);

          setTimeout(() => {
            setRateLimited(false);
            setSyncStatus(null);
          }, retryAfter);

          const error = new Error('rate_limited');
          (error as any).retryTime = retryTime;
          throw error;
        }

        const errorMsg = data.message || data.code || 'Sync failed';
        throw new Error(errorMsg);
      }

      setLastSyncTime(Date.now());
      setSyncStatus(`${serviceName} synced successfully`);

      setTimeout(() => {
        setSyncStatus(null);
        setSyncing(false);
      }, 3000);

      return data;

    } catch (error: any) {
      setSyncing(false);

      if (error.message !== 'rate_limited') {
        setSyncError(error.message || 'Sync failed');
        setSyncStatus(null);
      }

      throw error;
    }
  }, [service]);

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
