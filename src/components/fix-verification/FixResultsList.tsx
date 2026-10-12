/**
 * Results step shown after fixes are applied: one card per page with the live
 * check outcome ("Verified live", "Theme overrides this", …).
 */
import { canAccess } from '../../lib/access';
import React from 'react';
import { AlertTriangle, CheckCircle2, Circle, Loader, RefreshCw, XCircle } from 'lucide-react';
import { outcomeLabel, type ApplyOutcome, type OutcomeTone } from '../../lib/fixVerification';
import { __ } from '@wordpress/i18n';


const FIELD_LABELS: Record<string, string> = {
  title: __('Title', 'digispot-ai'),
  description: __('Description', 'digispot-ai'),
  canonical: 'Canonical',
  robots: 'Robots',
  h1: __('Main heading', 'digispot-ai'),
};

const TONE_STYLES: Record<OutcomeTone, { chip: string; card: string; icon: React.ReactNode }> = {
  good: {
    chip: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    card: 'border-gray-200 bg-white',
    icon: <CheckCircle2 className="h-3.5 w-3.5 text-emerald-600" aria-hidden />,
  },
  attention: {
    chip: 'bg-amber-50 text-amber-900 border-amber-200',
    card: 'border-amber-200 bg-amber-50/40',
    icon: <AlertTriangle className="h-3.5 w-3.5 text-amber-600" aria-hidden />,
  },
  neutral: {
    chip: 'bg-gray-100 text-gray-700 border-gray-200',
    card: 'border-gray-200 bg-white',
    icon: <Circle className="h-3.5 w-3.5 text-gray-400" aria-hidden />,
  },
  bad: {
    chip: 'bg-red-50 text-red-800 border-red-200',
    card: 'border-red-200 bg-red-50/40',
    icon: <XCircle className="h-3.5 w-3.5 text-red-600" aria-hidden />,
  },
};

interface FixResultsListProps {
  items: Array<{ id: number | string; title: string }>;
  outcomes: Map<number | string, ApplyOutcome>;
  /** Shown when any page's title is overridden by a theme that needs Title rewrite. */
  onEnableTitleRewrite?: () => void;
  enablingTitleRewrite?: boolean;
}

export const FixResultsList: React.FC<FixResultsListProps> = ({
  items,
  outcomes,
  onEnableTitleRewrite,
  enablingTitleRewrite = false,
}) => {
  const shown = items.filter((item) => outcomes.has(item.id));
  const needsRewrite = shown.some((item) => outcomes.get(item.id)?.verification?.fix === 'enable_title_rewrite');

  return (
    <div className="space-y-3">
      {needsRewrite && onEnableTitleRewrite && (
        <div className="flex flex-col sm:flex-row sm:items-center gap-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5">
          <p className="flex-1 text-xs text-amber-900">
            {__('Your theme writes its own page title, so it hides the title you set. Title rewrite fixes this for every page.', 'digispot-ai')}
          </p>
          {canAccess('settings') ? (
          <button
            type="button"
            onClick={onEnableTitleRewrite}
            disabled={enablingTitleRewrite}
            className="inline-flex items-center justify-center gap-1.5 rounded-md bg-brand-500 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-600 hover:text-white disabled:opacity-60 shrink-0"
          >
            {enablingTitleRewrite ? <Loader className="h-3.5 w-3.5 animate-spin" /> : <RefreshCw className="h-3.5 w-3.5" />}
            {__('Turn on Title rewrite', 'digispot-ai')}
          </button>
          ) : (
            <span className="text-xs text-amber-900 shrink-0">{__('Ask an administrator to turn on Title rewrite.', 'digispot-ai')}</span>
          )}
        </div>
      )}

      {shown.map((item) => {
        const outcome = outcomes.get(item.id) as ApplyOutcome;
        const { label, tone } = outcomeLabel(outcome);
        const styles = TONE_STYLES[tone];
        const v = outcome.verification;
        const wrong = v ? Object.entries(v.fields || {}).filter(([, f]) => !f.ok) : [];
        const hint = outcome.status === 'failed' ? outcome.error : v?.hint;

        return (
          <div key={item.id} className={`rounded-lg border p-3 ${styles.card}`}>
            <div className="flex items-start justify-between gap-3">
              <h3 className="min-w-0 flex-1 text-xs font-semibold text-gray-900 break-words">{item.title}</h3>
              <span className={`inline-flex shrink-0 items-center gap-1 rounded-full border px-2 py-0.5 text-2xs font-medium ${styles.chip}`}>
                {styles.icon}
                {label}
              </span>
            </div>
            {hint && <p className="mt-1.5 text-2xs text-gray-600">{hint}</p>}
            {v && (v.status === 'mismatch' || v.status === 'stale_cache') && wrong.length > 0 && (
              <dl className="mt-2 space-y-1 rounded-md border border-gray-200 bg-white p-2 text-2xs">
                {wrong.map(([field, f]) => (
                  <div key={field} className="grid grid-cols-[5.5rem_1fr] gap-x-2 gap-y-0.5">
                    <dt className="font-semibold text-gray-500">{FIELD_LABELS[field] || field}</dt>
                    <dd className="text-gray-900 break-words">
                      <span className="text-gray-500">{__('You set:', 'digispot-ai')} </span>
                      {f.expected}
                    </dd>
                    <dt className="sr-only">{__('Live page', 'digispot-ai')}</dt>
                    <dd className="col-start-2 text-gray-900 break-words">
                      <span className="text-gray-500">{__('Live page:', 'digispot-ai')} </span>
                      {f.actual || __('(nothing)', 'digispot-ai')}
                    </dd>
                  </div>
                ))}
              </dl>
            )}
          </div>
        );
      })}
    </div>
  );
};

export default FixResultsList;
