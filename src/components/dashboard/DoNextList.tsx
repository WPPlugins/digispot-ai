import { CheckCircle2 } from 'lucide-react';
import { __ } from '@wordpress/i18n';
import type { DoNextItem, Severity } from '../../api/overviewApi';
import { CELL, CellHead, HUE, OLink } from './Band';
import { SourceChip } from './SourceChip';

export const SEVERITY: Record<Severity, { label: string; color: string; chip: string }> = {
  critical: { label: __('Critical', 'digispot-ai'), color: HUE.red, chip: 'bg-red-50 text-red-700' },
  high: { label: __('High', 'digispot-ai'), color: '#e26f56', chip: 'bg-orange-50 text-orange-800' },
  medium: { label: __('Medium', 'digispot-ai'), color: HUE.amber, chip: 'bg-amber-50 text-amber-800' },
  low: { label: __('Low', 'digispot-ai'), color: HUE.gray, chip: 'bg-gray-100 text-gray-700' },
};

/** Up to six next steps, ranked by severity and reach. */
/** `audited` false: nothing has been audited yet, so an empty list means "not looked yet", not "all good" (OVW-7). */
export function DoNextList({ items, audited = true }: { items: DoNextItem[]; audited?: boolean }) {
  return (
    <div className={`${CELL} flex h-full flex-col`}>
      <CellHead label={__('Do next', 'digispot-ai')} info={__('The highest-impact fixes across the audit, site health, Search Console, Analytics and links, ranked by severity and how many pages they touch.', 'digispot-ai')} to="/seo-audit/issues" cta={__('All issues', 'digispot-ai')} />
      {items.length === 0 && !audited ? (
        <p className="mt-3 text-xs text-gray-600">
          {__('Nothing to rank yet: no page has been audited.', 'digispot-ai')}{' '}
          <OLink to="/seo-audit">{__('Run the first audit', 'digispot-ai')}</OLink>
        </p>
      ) : items.length === 0 ? (
        <p className="mt-3 flex items-center gap-1.5 text-xs text-gray-600">
          <CheckCircle2 size={14} className="text-green-600" aria-hidden />
          {__('Nothing urgent right now.', 'digispot-ai')}
        </p>
      ) : (
        <ol className="mt-2 divide-y divide-gray-100">
          {items.map((it) => {
            const sev = SEVERITY[it.severity] ?? SEVERITY.low;
            const body = (
              <>
                <span className={`inline-flex h-5 w-[58px] flex-none items-center justify-center rounded-full text-2xs font-semibold ${sev.chip}`}>{sev.label}</span>
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-xs font-medium leading-5 text-gray-900" title={it.text}>
                    {it.text}
                  </span>
                  {it.meta && <span className="block text-2xs text-gray-500">{it.meta}</span>}
                </span>
                {it.href && <span className="flex-none whitespace-nowrap text-2xs font-medium leading-5 text-brand-600">{__('Fix', 'digispot-ai')} →</span>}
              </>
            );
            return (
              <li key={it.id}>
                {it.href ? (
                  <OLink to={it.href} className="-mx-1 flex items-start gap-2.5 rounded px-1 py-1.5 hover:bg-gray-50">
                    {body}
                  </OLink>
                ) : (
                  <div className="flex items-start gap-2.5 py-1.5">{body}</div>
                )}
              </li>
            );
          })}
        </ol>
      )}
      <div className="mt-auto pt-2">
        <SourceChip source="local" label={__('Audit · Google · Links', 'digispot-ai')} />
      </div>
    </div>
  );
}

export default DoNextList;
