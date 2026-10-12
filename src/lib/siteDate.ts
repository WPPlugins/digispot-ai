import { _x } from '@wordpress/i18n';

/**
 * Dates shown the way the site owner set them in Settings → General: the
 * site's date and time formats, timezone and language. Uses WordPress's own
 * `wp.date` (core script `wp-date`, a dependency of the admin app); where it
 * isn't loaded (other bundles, tests) it falls back to the browser's locale.
 */
interface WpDate {
  dateI18n: (format: string, value: string | number | Date, timezone?: string) => string;
  getSettings: () => { formats?: { date?: string; time?: string } };
}

// Locals here are never named `wp`: the build rewrites every @wordpress/i18n
// call to the `wp.i18n` global, and a local `wp` would capture it
// (`wp.i18n._x` on wp.date → "Cannot read properties of undefined").
function wpDate(): WpDate | null {
  const g = typeof window !== 'undefined' ? (window as unknown as { wp?: { date?: WpDate } }).wp : undefined;
  return g?.date && typeof g.date.dateI18n === 'function' ? g.date : null;
}

// WordPress's default date format (PHP date codes, not screen text), used only if the setting is missing.
// eslint-disable-next-line digispot-i18n/no-untranslated -- PHP date format code
const DEFAULT_DATE_FORMAT = 'F j, Y';
const DEFAULT_TIME_FORMAT = 'g:i a';

function isValid(value: string | number | Date): boolean {
  return !Number.isNaN(new Date(value).getTime());
}

/**
 * Date and time of an instant (ISO-8601 with Z or an offset, epoch ms, or a
 * Date) in the site's timezone, e.g. "October 5, 2026 6:00 pm".
 */
export function formatSiteDateTime(value: string | number | Date): string {
  if (!isValid(value)) return '';
  const dates = wpDate();
  if (dates) {
    // The site's own two settings; core's `formats.datetime` is a fixed translated string.
    const f = dates.getSettings().formats || {};
    return dates.dateI18n(`${f.date || DEFAULT_DATE_FORMAT} ${f.time || DEFAULT_TIME_FORMAT}`, value);
  }
  return new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}

/** Date of an instant in the site's date format and timezone, e.g. "October 5, 2026". */
export function formatSiteDate(value: string | number | Date): string {
  if (!isValid(value)) return '';
  const dates = wpDate();
  if (dates) return dates.dateI18n(dates.getSettings().formats?.date || DEFAULT_DATE_FORMAT, value);
  return new Date(value).toLocaleDateString(undefined, { dateStyle: 'medium' });
}

/**
 * A calendar day (YYYY-MM-DD) as a short "Sep 24", in the site's language.
 * The day is shown as given: no timezone shift.
 */
export function formatSiteShortDay(ymd: string): string {
  const [y, m, d] = String(ymd).split('-').map(Number);
  if (!y || !m || !d) return String(ymd || '');
  const dates = wpDate();
  if (dates) {
    // Noon UTC rendered in UTC: the same calendar day whatever the site's timezone.
    const iso = `${String(y).padStart(4, '0')}-${String(m).padStart(2, '0')}-${String(d).padStart(2, '0')}T12:00:00Z`;
    return dates.dateI18n(_x('M j', 'short month and day date format, see https://www.php.net/manual/datetime.format.php', 'digispot-ai'), iso, '+00:00');
  }
  return new Date(y, m - 1, d).toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
}

/** A MySQL GMT datetime ("2026-10-05 23:55:11") as ISO-8601 UTC; '' when empty. */
export function gmtMysqlToIso(value: string | null | undefined): string {
  const v = String(value || '').trim();
  if (!v || v.startsWith('0000')) return '';
  return `${v.replace(' ', 'T')}Z`;
}

/** Calendar day key (YYYY-MM-DD) of an instant in the site's timezone, for grouping lists by day. */
export function siteDayKey(value: string | number | Date): string {
  if (!isValid(value)) return '';
  const dates = wpDate();
  if (dates) return dates.dateI18n('Y-m-d', value);
  const dt = new Date(value);
  return `${dt.getFullYear()}-${String(dt.getMonth() + 1).padStart(2, '0')}-${String(dt.getDate()).padStart(2, '0')}`;
}
