/** Google reporting periods shared by the API client, the period context and the selector. */

/** Every window the Google endpoints accept. 14d stays for older callers; the UI offers 7/30/60/90. */
export type TimePeriod = '7d' | '14d' | '30d' | '60d' | '90d';

export const PERIOD_DAYS: Record<TimePeriod, number> = { '7d': 7, '14d': 14, '30d': 30, '60d': 60, '90d': 90 };

/** The periods offered in the dropdown, in order. */
export const UI_PERIODS: TimePeriod[] = ['7d', '30d', '60d', '90d'];

export function isTimePeriod(value: unknown): value is TimePeriod {
  return typeof value === 'string' && value in PERIOD_DAYS;
}

/** Nearest offered period for a day count (charts that take `days`). */
export function periodForDays(days: number): TimePeriod {
  return UI_PERIODS.find((p) => PERIOD_DAYS[p] >= days) ?? '90d';
}
