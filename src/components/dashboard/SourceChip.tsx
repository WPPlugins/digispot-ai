import { __, sprintf, _x } from '@wordpress/i18n';
import type { CellSource } from '../../api/overviewApi';

/** Where a number comes from: gray = this site, blue = Google, deep blue = Digispot AI. */

const DOT: Record<CellSource, string> = {
  audit: 'bg-gray-500',
  audit_gsc: 'bg-gray-500',
  site: 'bg-gray-500',
  local: 'bg-gray-500',
  gsc: 'bg-brand-500',
  ga4: 'bg-brand-500',
  cloud: 'bg-brand-800',
};

const NAME: Record<CellSource, string> = {
  audit: __('Audit', 'digispot-ai'),
  audit_gsc: __('Audit + GSC', 'digispot-ai'),
  site: __('Site health', 'digispot-ai'),
  local: __('This site', 'digispot-ai'),
  gsc: __('GSC', 'digispot-ai'),
  ga4: __('GA4', 'digispot-ai'),
  cloud: __('Digispot AI', 'digispot-ai'),
};

export function sourceLabel(source: CellSource, windowDays?: number): string {
  return windowDays ? sprintf(_x('%1$s %2$sd', '%1$s: data source, %2$s: days', 'digispot-ai'), NAME[source], windowDays) : NAME[source];
}

export function SourceChip({ source, windowDays, label, warn, className = '' }: { source: CellSource; windowDays?: number; label?: string; warn?: boolean; className?: string }) {
  return (
    <span
      className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2 py-px text-2xs font-medium ${
        warn ? 'bg-amber-50 text-amber-800' : 'bg-gray-100 text-gray-600'
      } ${className}`}
    >
      <span className={`h-1.5 w-1.5 rounded-full ${warn ? 'bg-amber-500' : DOT[source]}`} aria-hidden />
      {label ?? sourceLabel(source, windowDays)}
    </span>
  );
}

export default SourceChip;
