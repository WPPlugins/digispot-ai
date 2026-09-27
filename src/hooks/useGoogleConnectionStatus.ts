import { useCallback, useEffect, useState } from 'react';
import { apiJson } from '../api/getApi';
import type { GoogleServicesStatus } from '../components/GoogleConnectionPills';
import { onGoogleConnectionChanged } from '../lib/googleConnectionEvents';

const DEFAULT_STATUS: GoogleServicesStatus = {
  gsc: false,
  analytics: false,
  gbp: false,
};

/**
 * Google status for Header, Dashboard, and Connections.
 * `gsc` / `analytics` are true only when a matching property is selected
 * (metrics-ready). OAuth-only setup stays on Performance.
 */
export function useGoogleConnectionStatus(pollMs = 30000) {
  const [status, setStatus] = useState<GoogleServicesStatus>(DEFAULT_STATUS);
  const [loading, setLoading] = useState(true);

  const refresh = useCallback(async () => {
    try {
      const data = await apiJson<{ gsc?: boolean; analytics?: boolean; gbp?: boolean }>(
        '/google/connection-status',
      );
      setStatus({
        gsc: !!data.gsc,
        analytics: !!data.analytics,
        gbp: !!data.gbp,
      });
    } catch (error) {
      console.error('Failed to load Google connection status:', error);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    refresh();
    const stop = onGoogleConnectionChanged(() => {
      refresh();
    });
    if (pollMs <= 0) {
      return stop;
    }
    const interval = setInterval(refresh, pollMs);
    return () => {
      stop();
      clearInterval(interval);
    };
  }, [pollMs, refresh]);

  const totalServices = 2;
  const connectedCount = Number(status.gsc) + Number(status.analytics);

  return { status, loading, connectedCount, totalServices, refresh };
}
