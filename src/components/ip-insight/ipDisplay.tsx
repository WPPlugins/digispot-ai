import { __, _x, sprintf } from '@wordpress/i18n'
import { Badge } from '../ui/badge'
import type { IpOrigin, Verification } from '../../api/crawlLogAPI'

/** Autonomous-system label, e.g. AS15169. */
export const asnLabel = (n: number) => sprintf(_x('AS%s', '%s: autonomous system number', 'digispot-ai'), n)

/** Regional-indicator flag for an ISO-3166 alpha-2 code ('' when unknown). */
export function countryFlag(cc: string): string {
  if (!/^[A-Z]{2}$/.test(cc || '')) return ''
  return String.fromCodePoint(...[...cc].map((c) => 0x1f1a5 + c.charCodeAt(0)))
}

export const isVerified = (v: string) => v.startsWith('verified_')

export const verificationBadge = (v: Verification | string) => {
  if (isVerified(v)) return <Badge className="bg-green-100 text-green-800">{__('Verified', 'digispot-ai')}</Badge>
  switch (v) {
    case 'spoofed':
      return <Badge className="bg-red-100 text-red-800">{__('Spoofed', 'digispot-ai')}</Badge>
    case 'pending':
      return <Badge className="bg-gray-100 text-gray-600">{__('Verifying…', 'digispot-ai')}</Badge>
    default:
      return <Badge className="bg-gray-100 text-gray-600">{__('Claimed', 'digispot-ai')}</Badge>
  }
}

/** One-line origin under an IP: official crawler range, or who owns the network. */
export function OriginLine({ origin }: { origin: IpOrigin }) {
  const owner = origin.hosting || origin.org
  const label = origin.published_range
    ? sprintf(_x('%s range', '%s: crawler list, e.g. Googlebot', 'digispot-ai'), origin.published_range.label)
    : origin.network_type === 'cloud'
      ? sprintf(_x('Datacenter · %s', '%s: hosting provider', 'digispot-ai'), owner)
      : origin.network_type === 'private'
        ? __('Private network', 'digispot-ai')
        : owner || ''
  const tone = origin.published_range ? 'text-green-700' : origin.network_type === 'cloud' ? 'text-amber-700' : ''
  return (
    <span className="flex items-center gap-1 whitespace-nowrap text-2xs text-gray-500">
      {countryFlag(origin.country) && <span className="shrink-0">{countryFlag(origin.country)}</span>}
      {label && (
        <span className={`max-w-[200px] truncate ${tone}`} title={label}>
          {label}
        </span>
      )}
      {origin.asn && <span className="shrink-0 font-mono text-gray-400">{asnLabel(origin.asn)}</span>}
    </span>
  )
}

/**
 * An IP as a button that opens the IP panel, with its origin line underneath
 * (or "Not looked up yet" until the background lookup reaches it).
 */
export function IpButton({ ip, origin, onOpen }: { ip: string | null; origin?: IpOrigin | null; onOpen: (ip: string) => void }) {
  if (!ip) return <span className="text-xs text-gray-400">—</span>
  return (
    <button type="button" onClick={() => onOpen(ip)} className="group space-y-0.5 whitespace-nowrap text-left" title={__('Where is this IP from? Open details and block options', 'digispot-ai')}>
      <span className="block font-mono text-xs text-brand-700 group-hover:underline">{ip}</span>
      {origin ? <OriginLine origin={origin} /> : <span className="block text-2xs text-gray-400">{__('Not looked up yet', 'digispot-ai')}</span>}
    </button>
  )
}
