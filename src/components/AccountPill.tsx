import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { ChevronDown, Coins, Crown, ExternalLink, RefreshCw, UserRound } from 'lucide-react';
import { __, _x, sprintf } from '@wordpress/i18n';
import { POOL_LABEL, isPoolLow, type CreditPool } from '../api/accessApi';
import { invalidateAccess, useAccess } from '../hooks/useAccess';

const POOLS: CreditPool[] = ['ai', 'data', 'pulse'];

/** "AGENCY_MONTHLY" → "Agency monthly". Plan codes come from the cloud as keys. */
function planName(code: string | null): string {
  if (!code) return __('Free', 'digispot-ai');
  const words = code.toLowerCase().split(/[_\s-]+/).filter(Boolean);
  const text = words.join(' ');
  return text.charAt(0).toUpperCase() + text.slice(1);
}


/**
 * Digispot AI account in the header, on every screen: plan and live credit
 * balances when connected, and a clear connection prompt when not. Balances
 * are display only — the cloud decides every spend.
 */
export default function AccountPill() {
  const { access, loading } = useAccess();
  const [open, setOpen] = useState(false);
  const [refreshing, setRefreshing] = useState(false);
  const ref = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!open) return;
    const onDoc = (e: MouseEvent) => {
      if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false);
    };
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && setOpen(false);
    document.addEventListener('mousedown', onDoc);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('mousedown', onDoc);
      document.removeEventListener('keydown', onKey);
    };
  }, [open]);

  // A reload hands back a new object; that's when the spinner stops.
  useEffect(() => setRefreshing(false), [access]);

  if (loading || !access) {
    return <div className="h-7 w-28 shrink-0 rounded-full bg-gray-100 animate-pulse" aria-hidden />;
  }

  const pools = POOLS.filter((p) => access.pools[p]);
  const ai = access.pools.ai;
  const anyLow = pools.some((p) => isPoolLow(access.pools[p]!));
  const proActive = access.pro === true;

  return (
    <div ref={ref} className="relative shrink-0">
      <button
        type="button"
        onClick={() => setOpen((v) => !v)}
        aria-expanded={open}
        aria-haspopup="dialog"
        className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium transition-colors ${
          access.account ? 'border-emerald-200 bg-emerald-50/70 text-emerald-900 hover:bg-emerald-50' : 'border-gray-200 bg-white text-gray-600 hover:border-brand-300 hover:bg-brand-50/50'
        }`}
      >
        {access.account ? (
          <>
            <span className={`h-1.5 w-1.5 rounded-full ${anyLow ? 'bg-amber-500' : 'bg-emerald-500'}`} aria-hidden />
            <span className="hidden sm:inline">{sprintf(_x('%s plan', '%s: Digispot AI plan name', 'digispot-ai'), planName(access.plan))}</span>
            {ai && (
              <span className="inline-flex items-center gap-0.5 tabular-nums text-gray-700" title={POOL_LABEL.ai}>
                <Coins size={11} className={isPoolLow(ai) ? 'text-amber-500' : 'text-gray-400'} />
                {ai.remaining.toLocaleString()}
              </span>
            )}
          </>
        ) : proActive ? (
          <>
            <Crown size={12} className="text-brand-600" />
            <span>{__('Digispot AI Pro · Connect account', 'digispot-ai')}</span>
          </>
        ) : (
          <>
            <UserRound size={12} className="text-brand-500" />
            <span>{__('Connect Digispot AI account', 'digispot-ai')}</span>
          </>
        )}
        <ChevronDown size={12} className="text-gray-400" />
      </button>

      {open && (
        <div role="dialog" aria-label={__('Digispot account', 'digispot-ai')} className="absolute right-0 top-full z-50 mt-1.5 w-80 rounded-xl border border-gray-200 bg-white p-3.5 text-xs shadow-lg">
          {access.account ? (
            <>
              <div className="flex items-center justify-between gap-2">
                <span className="inline-flex items-center gap-1.5 font-semibold text-gray-900">
                  <span className="h-1.5 w-1.5 rounded-full bg-emerald-500" aria-hidden />
                  {__('Digispot AI connected', 'digispot-ai')}
                </span>
                <span className="rounded bg-gray-100 px-1.5 py-px text-2xs font-medium text-gray-700">{planName(access.plan)}</span>
              </div>
              {pools.length === 0 ? (
                <p className="mt-2 text-gray-500">{__('Balances are unavailable right now. Your features keep working.', 'digispot-ai')}</p>
              ) : (
                <ul className="mt-3 space-y-2.5">
                  {pools.map((p) => {
                    const b = access.pools[p]!;
                    const pct = b.limit > 0 ? Math.min(100, Math.round((b.used / b.limit) * 100)) : 0;
                    return (
                      <li key={p}>
                        <div className="flex items-baseline justify-between">
                          <span className="font-medium text-gray-800">{POOL_LABEL[p]}</span>
                          <span className={`tabular-nums ${isPoolLow(b) ? 'font-semibold text-amber-700' : 'text-gray-600'}`}>
                            {sprintf(_x('%1$s of %2$s left', '%1$s: remaining, %2$s: limit', 'digispot-ai'), b.remaining.toLocaleString(), b.limit.toLocaleString())}
                          </span>
                        </div>
                        <div className="mt-1 h-1.5 overflow-hidden rounded-full bg-gray-100">
                          <div className={`h-full rounded-full ${isPoolLow(b) ? 'bg-amber-500' : 'bg-brand-500'}`} style={{ width: `${pct}%` }} />
                        </div>
                      </li>
                    );
                  })}
                </ul>
              )}
              <p className="mt-3 text-2xs leading-relaxed text-gray-500">
                {__('Free features never use credits. Credits are spent only by premium actions such as AI fixes and keyword research, and Digispot AI confirms every spend.', 'digispot-ai')}
              </p>
              <div className="mt-3 flex items-center gap-3 border-t border-gray-100 pt-2.5">
                <button
                  type="button"
                  disabled={refreshing}
                  onClick={() => {
                    setRefreshing(true);
                    invalidateAccess();
                  }}
                  className="inline-flex items-center gap-1 font-medium text-gray-600 hover:text-gray-900 disabled:opacity-50"
                >
                  <RefreshCw size={11} className={refreshing ? 'animate-spin' : ''} /> {__('Refresh', 'digispot-ai')}
                </button>
                <Link to={access.connect_path} onClick={() => setOpen(false)} className="font-medium text-gray-600 hover:text-gray-900">
                  {__('Manage connection', 'digispot-ai')}
                </Link>
                <a href={access.billing_url} target="_blank" rel="noopener noreferrer" className="ml-auto inline-flex items-center gap-1 font-semibold text-brand-600 hover:text-brand-700">
                  {__('Top up', 'digispot-ai')} <ExternalLink size={10} />
                </a>
              </div>
            </>
          ) : (
            <>
              <p className="font-semibold text-gray-900">
                {proActive ? __('Digispot AI Pro is active', 'digispot-ai') : __('No Digispot AI account connected', 'digispot-ai')}
              </p>
              {proActive && (
                <p className="mt-1 text-gray-600">
                  {__('Pro is installed and active. Connect your Digispot AI account to check your plan and unlock the cloud features included with it.', 'digispot-ai')}
                </p>
              )}
              <ul className="mt-2 space-y-1.5 text-gray-600">
                <li>
                  <span className="font-medium text-gray-800">{__('Community', 'digispot-ai')}</span>
                  {' — '}
                  {__('no login: the SEO audit, on-page tools, sitemaps, redirects, Google Search Console and Analytics, and Google Search status.', 'digispot-ai')}
                </li>
                {!proActive && <li>
                  <span className="font-medium text-gray-800">{__('Free account', 'digispot-ai')}</span>
                  {' — '}
                  {__('cloud lookups like keyword demand, Core Web Vitals and domain age. Signing up keeps usage fair and stops abuse.', 'digispot-ai')}
                </li>}
                <li>
                  <span className="font-medium text-gray-800">{__('Premium', 'digispot-ai')}</span>
                  {' — '}
                  {__('any paid account. AI fixes, keyword research and rank tracking use credits; every account, even free, gets monthly credits.', 'digispot-ai')}
                </li>
              </ul>
              <Link
                to={access.connect_path}
                onClick={() => setOpen(false)}
                className="mt-3 inline-flex w-full items-center justify-center rounded-md bg-brand-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-700"
              >
                {proActive ? __('Connect Digispot AI account', 'digispot-ai') : __('Connect free account', 'digispot-ai')}
              </Link>
            </>
          )}
        </div>
      )}
    </div>
  );
}
