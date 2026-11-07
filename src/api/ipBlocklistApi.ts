/**
 * IP block list (Digispot_Ip_Blocklist): addresses and ranges turned away site-wide.
 * The Crawl Log, AI Agent activity and the IP panel all read and add to this one list.
 */
import { __ } from '@wordpress/i18n'
import { apiJson } from './getApi'

export type IpBlockSource = 'crawl' | 'agent' | 'manual'

export interface IpBlockEntry {
  /** An IP or CIDR range. */
  value: string
  note: string
  source: IpBlockSource
  /** Unix seconds. */
  created_at: number
  /** Unix seconds; 0 = until removed. */
  expires_at: number
  /** Display name of who added it. */
  by: string
  /** Unix seconds of the last request it turned away (updated at most every 5 minutes); 0 = none yet. */
  last_hit: number
}

/** Why one value was not added. `crawler` is the only refusal `force` lifts. */
export interface IpBlockSkip {
  value: string
  code: 'invalid' | 'private' | 'cloudflare' | 'too_wide' | 'self' | 'crawler'
  message: string
  crawlers?: string[]
}

export interface IpBlocklist {
  items: IpBlockEntry[]
  /** The address this browser reaches the site from (never blockable). */
  your_ip: string
  /** False while DIGISPOT_DISABLE_IP_BLOCKLIST is set in wp-config.php. */
  enforced: boolean
  max: number
}

export interface IpBlockResult extends IpBlocklist {
  added: string[]
  skipped: IpBlockSkip[]
}

/** Lifetimes the server accepts, seconds; 0 = until removed. */
export const BLOCK_TTLS = [0, 86400, 604800, 2592000] as const

export function getIpBlocklist(): Promise<IpBlocklist> {
  return apiJson('/ip-blocklist', {}, __('Could not load the IP block list.', 'digispot-ai'))
}

export function blockIps(
  values: string[],
  opts: { note?: string; source?: IpBlockSource; ttl?: number; force?: boolean } = {},
): Promise<IpBlockResult> {
  return apiJson(
    '/ip-blocklist',
    { method: 'POST', body: JSON.stringify({ values, ...opts }) },
    __('Could not block the address.', 'digispot-ai'),
  )
}

export function unblockIp(value: string): Promise<IpBlocklist> {
  return apiJson(
    `/ip-blocklist?${new URLSearchParams({ value }).toString()}`,
    { method: 'DELETE' },
    __('Could not remove the block.', 'digispot-ai'),
  )
}
