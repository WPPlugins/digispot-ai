import { Crown } from 'lucide-react'
import { __, _x, sprintf } from '@wordpress/i18n';
import { isPoolLow } from '../../api/accessApi';

/**
 * The one visual marker for paid Digispot Cloud data. Keyword Pulse (free, estimates)
 * never carries it; anything that costs or came from data credits always does — so a
 * reader can tell an estimate from exact data at a glance on every screen.
 */
export function CrownIcon({ size = 12, className = '' }: { size?: number; className?: string }) {
  return <Crown size={size} className={`shrink-0 text-amber-500 ${className}`} aria-hidden strokeWidth={2.25} />
}

/**
 * Quiet "♛ Premium" chip for the paid section. The balance lives in the tooltip; it only
 * becomes visible text when it is low or used up — the one time a user needs it.
 */
export function PremiumChip({ credits }: { credits?: { remaining: number; limit: number } | null }) {
  const low = isPoolLow(credits)
  const out = !!credits && credits.remaining <= 0
  return (
    <span
      className={`inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-2xs font-semibold ${
        low || out ? 'border-amber-300 bg-amber-50 text-amber-800' : 'border-amber-200/80 bg-amber-50/50 text-amber-800'
      }`}
      title={credits ? sprintf(_x('Premium keyword research: more accurate, up-to-date data from Digispot AI · %1$s of %2$s data credits left this month', '%1$s: remaining, %2$s: limit', 'digispot-ai'), credits.remaining.toLocaleString(), credits.limit.toLocaleString()) : __('Premium keyword research: more accurate, up-to-date data from Digispot AI', 'digispot-ai')}
    >
      <CrownIcon size={11} />
      {__('Premium', 'digispot-ai')}
      {out ? <span className="font-normal">{__('· credits used up', 'digispot-ai')}</span> : low ? <span className="font-normal tabular-nums">{sprintf(_x('· %s credits left', '%s: remaining', 'digispot-ai'), credits!.remaining.toLocaleString())}</span> : null}
    </span>
  )
}
