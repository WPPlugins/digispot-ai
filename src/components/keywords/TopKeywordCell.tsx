import { formatCpc, formatTermVolume, type PageDemandRow } from '../../api/keywordPulseApi';
import { __, _x, sprintf } from '@wordpress/i18n';

/** keyword · searches/mo · CPC, with a "not in title" flag; quiet when not looked up yet. */
export function TopKeywordCell({ row }: { row?: PageDemandRow }) {
  if (!row || row.status === 'pending' || row.status === 'error') {
    return <span className="text-2xs text-gray-400">{__('Not looked up yet', 'digispot-ai')}</span>;
  }
  if (row.status === 'unsupported') {
    return <span className="text-2xs text-gray-400">{__('Market not covered', 'digispot-ai')}</span>;
  }
  if (!row.top_keyword) {
    return <span className="text-2xs text-gray-500">{__('No measured demand', 'digispot-ai')}</span>;
  }
  return (
    <div className="min-w-0">
      <div className="font-medium text-gray-800 truncate" title={row.top_keyword}>
        {row.top_keyword}
      </div>
      <div className="mt-0.5 flex flex-wrap items-center gap-x-2 text-2xs tabular-nums">
        <span className="font-bold text-gray-900">{formatTermVolume(row.top_volume)}/mo</span>
        {formatCpc(row.top_cpc) !== '—' && <span className="text-gray-500">{sprintf(_x('CPC %s', '%s: top cpc', 'digispot-ai'), formatCpc(row.top_cpc))}</span>}
        {row.title_gap && <span className="rounded bg-amber-50 px-1 font-semibold text-amber-700">{__('Not in title', 'digispot-ai')}</span>}
      </div>
    </div>
  );
}
