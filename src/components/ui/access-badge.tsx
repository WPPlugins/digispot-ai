import { Link } from 'react-router-dom';
import { Coins, Lock, UserRound, ChevronRight } from 'lucide-react';
import { POOL_LABEL, POOL_UNIT, isPoolLow, poolOf, type AccessRequirement, type AccessSummary, type CreditPool } from '../../api/accessApi';
import { __, _x, sprintf } from '@wordpress/i18n';
import { interpolate } from '../../lib/i18n';
import { CrownIcon } from './premium-mark';

/**
 * The one marker for what a feature needs from Digispot AI Cloud. Free features carry none.
 *   account          → "Free account"  (lock while not connected)
 *   credits:<pool>   → "<Pool> credits" (lock while not connected)
 */
export function AccessBadge({ requires, locked }: { requires: AccessRequirement | string; locked: boolean }) {
  if (!requires) return null;
  if (requires === 'pro') {
    return (
      <span
        className={`inline-flex items-center gap-1 rounded px-1.5 py-px text-2xs font-medium ${locked ? 'bg-gray-100 text-gray-500' : 'bg-brand-50 text-brand-600'}`}
        title={__('Part of Digispot AI Pro', 'digispot-ai')}
      >
        <CrownIcon size={10} /> {__('Pro', 'digispot-ai')}
      </span>
    );
  }
  const pool = poolOf(requires);
  const label = pool ? POOL_LABEL[pool] ?? __('Credits', 'digispot-ai') : __('Free account', 'digispot-ai');
  const title = pool
    ? sprintf(_x('Uses %s from your Digispot account — free or paid plan', '%s: pool unit', 'digispot-ai'), POOL_UNIT[pool])
    : __('Needs a Digispot account — the free plan is enough', 'digispot-ai');
  const Icon = locked ? Lock : pool ? Coins : UserRound;
  return (
    <span
      className={`inline-flex items-center gap-1 rounded px-1.5 py-px text-2xs font-medium ${locked ? 'bg-gray-100 text-gray-500' : pool ? 'bg-amber-50 text-amber-700' : 'bg-brand-50 text-brand-600'
        }`}
      title={title}
    >
      <Icon size={10} /> {label}
    </span>
  );
}

/**
 * Slim account strip: tells a free user what signing up unlocks, and a connected user their plan
 * and live balances per pool. Balances are display only — the cloud decides every spend.
 */
export function AccessStrip({ access, pools }: { access: AccessSummary | null; pools?: CreditPool[] }) {
  if (!access) return null;

  if (!access.account) {
    return (
      <div className="flex flex-wrap items-center gap-x-3 gap-y-1.5 rounded-card border border-brand-100 bg-brand-50/50 px-3.5 py-2.5">
        <UserRound size={15} className="shrink-0 text-brand-500" />
        <p className="min-w-0 flex-1 basis-48 text-xs text-gray-600">
          {interpolate(__('<span>Everything free stays free.</span> A free Digispot account unlocks the modules marked below and gives you monthly credits for AI and keyword data.', 'digispot-ai'), { span: (c) => <span className="font-medium text-gray-900">{c}</span> })}
        </p>
        <Link
          to={access.connect_path}
          className="inline-flex w-full shrink-0 items-center gap-0.5 pl-6 text-xs font-semibold text-brand-600 hover:text-brand-700 sm:w-auto sm:pl-0"
        >
          {__('Connect free account', 'digispot-ai')} <ChevronRight size={13} />
        </Link>
      </div>
    );
  }

  const shown = (pools ?? (Object.keys(access.pools) as CreditPool[])).filter((p) => access.pools[p]);
  return (
    <div className="flex flex-wrap items-center gap-x-4 gap-y-1.5 rounded-card border border-gray-200 bg-white px-3.5 py-2 text-xs text-gray-600">
      <span className="inline-flex items-center gap-1.5">
        <span className="h-1.5 w-1.5 rounded-full bg-emerald-500" aria-hidden />
        {__('Digispot AI connected', 'digispot-ai')}
        {access.plan && <span className="rounded bg-gray-100 px-1.5 py-px text-2xs font-medium capitalize text-gray-600">{access.plan}</span>}
      </span>
      {shown.map((p) => {
        const b = access.pools[p]!;
        const low = isPoolLow(b);
        return (
          <span key={p} className="inline-flex items-center gap-1 tabular-nums" title={sprintf(_x('%1$s of %2$s used', '%1$s: used, %2$s: limit', 'digispot-ai'), b.used.toLocaleString(), b.limit.toLocaleString())}>
            <Coins size={12} className={low ? 'text-amber-500' : 'text-gray-400'} />
            {interpolate(sprintf(_x('<span>%1$s</span> %2$s left', '%1$s: amount left, %2$s: credit type, e.g. data credits', 'digispot-ai'), b.remaining.toLocaleString(), POOL_UNIT[p]), { span: (c) => <span className={low ? 'font-medium text-amber-700' : 'font-medium text-gray-900'}>{c}</span> })}
          </span>
        );
      })}
      <a
        href={access.billing_url}
        target="_blank"
        rel="noreferrer"
        className="ml-auto inline-flex items-center gap-0.5 font-medium text-gray-500 hover:text-brand-600"
      >
        {__('Top up', 'digispot-ai')} <ChevronRight size={13} />
      </a>
    </div>
  );
}
