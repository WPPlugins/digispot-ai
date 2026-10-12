import { useCallback, useEffect, useState } from 'react';
import { getGoogleIncidents, type GoogleIncidentsResponse } from '../api/googleApi';
import type { TimePeriod } from '../lib/period';

const EMPTY: GoogleIncidentsResponse = { incidents: [], active: [], window: '', since: '', gsc_connected: false, fetch: {} };

// One request per period, shared by the status card and every chart on screen.
const inflight = new Map<TimePeriod, Promise<GoogleIncidentsResponse>>();

function load(period: TimePeriod): Promise<GoogleIncidentsResponse> {
  let p = inflight.get(period);
  if (!p) {
    p = getGoogleIncidents(period).catch(() => {
      inflight.delete(period);
      return EMPTY;
    });
    inflight.set(period, p);
  }
  return p;
}

/** Forget cached responses (after "Check now" refreshed the feed). */
export function invalidateGoogleIncidents(): void {
  inflight.clear();
}

/** Google Search incidents overlapping `period`. Never throws; empty on error. */
export function useGoogleIncidents(period: TimePeriod) {
  const [data, setData] = useState<GoogleIncidentsResponse>(EMPTY);
  const [loading, setLoading] = useState(true);
  const [version, setVersion] = useState(0);

  useEffect(() => {
    let alive = true;
    setLoading(true);
    load(period).then((d) => {
      if (!alive) return;
      setData(d);
      setLoading(false);
    });
    return () => {
      alive = false;
    };
  }, [period, version]);

  const reload = useCallback(() => {
    invalidateGoogleIncidents();
    setVersion((v) => v + 1);
  }, []);

  return { data, loading, reload };
}
