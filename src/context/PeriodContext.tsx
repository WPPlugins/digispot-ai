import { createContext, useCallback, useContext, useMemo, useState, type ReactNode } from 'react';
import { useSearchParams } from 'react-router-dom';
import { PERIOD_DAYS, UI_PERIODS, type TimePeriod } from '../lib/period';

const STORAGE_KEY = 'digispot_period';
const DEFAULT_PERIOD: TimePeriod = '90d';

const isUiPeriod = (v: unknown): v is TimePeriod => typeof v === 'string' && (UI_PERIODS as string[]).includes(v);

function readStored(): TimePeriod | null {
  try {
    const v = window.localStorage.getItem(STORAGE_KEY);
    return isUiPeriod(v) ? v : null;
  } catch {
    return null;
  }
}

interface PeriodValue {
  period: TimePeriod;
  days: number;
  setPeriod: (p: TimePeriod) => void;
}

const PeriodContext = createContext<PeriodValue | null>(null);

/**
 * The one performance period for the whole admin app: Dashboard, Performance
 * tabs and the pages report all read it. `?period=` wins (shareable links),
 * then the viewer's last choice, then 90 days.
 */
export function PeriodProvider({ children }: { children: ReactNode }) {
  const [params, setParams] = useSearchParams();
  const fromUrl = params.get('period');
  const [stored, setStored] = useState<TimePeriod>(() => readStored() ?? DEFAULT_PERIOD);
  const period: TimePeriod = isUiPeriod(fromUrl) ? fromUrl : stored;

  const setPeriod = useCallback(
    (p: TimePeriod) => {
      setStored(p);
      try {
        window.localStorage.setItem(STORAGE_KEY, p);
      } catch {
        /* private mode: the choice lasts for this page only */
      }
      setParams(
        (prev) => {
          const next = new URLSearchParams(prev);
          next.set('period', p);
          return next;
        },
        { replace: true }
      );
    },
    [setParams]
  );

  const value = useMemo(() => ({ period, days: PERIOD_DAYS[period], setPeriod }), [period, setPeriod]);
  return <PeriodContext.Provider value={value}>{children}</PeriodContext.Provider>;
}

export function usePeriod(): PeriodValue {
  const ctx = useContext(PeriodContext);
  // eslint-disable-next-line digispot-i18n/no-untranslated -- developer error, never shown to site users
  if (!ctx) throw new Error('usePeriod must be used inside PeriodProvider');
  return ctx;
}
