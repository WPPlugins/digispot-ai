import { Link } from 'react-router-dom';
import { Check } from 'lucide-react';
import { __, sprintf, _x } from '@wordpress/i18n';
import type { Overview, SetupId } from '../../api/overviewApi';

const LABEL: Record<SetupId, string> = {
  audit: __('Run the audit', 'digispot-ai'),
  gsc: __('Search Console', 'digispot-ai'),
  ga4: __('Google Analytics', 'digispot-ai'),
  keywords: __('Save keywords', 'digispot-ai'),
  ai: __('AI provider', 'digispot-ai'),
  business: __('Business details', 'digispot-ai'),
  indexing: __('Fast indexing', 'digispot-ai'),
  account: __('Digispot AI account', 'digispot-ai'),
};

/** One row of setup steps; disappears when every step is done. */
export function SetupStrip({ setup }: { setup: Overview['setup'] }) {
  const items = setup.items ?? [];
  if (!items.length || setup.done >= setup.total) return null;
  return (
    <div className="flex flex-wrap items-center gap-x-3 gap-y-1.5 rounded-card border border-gray-200 bg-white px-3 py-2">
      <span className="text-2xs font-semibold uppercase tracking-wide text-gray-500">
        {sprintf(_x('Setup %1$s of %2$s', '%1$s: steps done, %2$s: all steps', 'digispot-ai'), setup.done, setup.total)}
      </span>
      <span className="h-1.5 w-20 overflow-hidden rounded-full bg-gray-100" aria-hidden>
        <span className="block h-full rounded-full bg-brand-500" style={{ width: `${(setup.done / Math.max(1, setup.total)) * 100}%` }} />
      </span>
      <div className="flex flex-wrap gap-1.5">
        {items.map((i) =>
          i.done ? (
            <span key={i.id} className="inline-flex items-center gap-1 rounded-full bg-green-50 px-2 py-0.5 text-2xs font-medium text-green-800">
              <Check size={11} aria-hidden />
              {LABEL[i.id] ?? i.id}
            </span>
          ) : (
            <Link key={i.id} to={i.href} className="inline-flex items-center rounded-full border border-gray-300 px-2 py-0.5 text-2xs font-medium text-gray-700 hover:border-brand-400 hover:text-brand-600">
              {LABEL[i.id] ?? i.id} →
            </Link>
          )
        )}
      </div>
    </div>
  );
}

export default SetupStrip;
