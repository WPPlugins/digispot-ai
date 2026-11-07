import { useCallback, useEffect, useState } from 'react'
import { __, _n, _x, sprintf } from '@wordpress/i18n'
import { Ban, ChevronDown, Trash2 } from 'lucide-react'
import { Card, CardContent } from '../ui/card'
import { Button } from '../ui/button'
import { AppSelect } from '../ui/app-select'
import AppNotice from '../ui/app-notice'
import { InfoTooltip } from '../ui/info-tooltip'
import { CopyBlock } from '../ai-agent/CopyBlock'
import { timeAgo } from '../../lib/time'
import { blockRules, type BlockRuleFormat } from '../../lib/ip-block-rules'
import { blockIps, getIpBlocklist, unblockIp, BLOCK_TTLS, type IpBlockSkip, type IpBlockSource, type IpBlocklist } from '../../api/ipBlocklistApi'
import { ttlOptions } from './IpInsightPanel'

const SHOWN = 8

const sourceLabel = (s: IpBlockSource) =>
  s === 'crawl' ? __('Crawl Log', 'digispot-ai') : s === 'agent' ? __('AI agent', 'digispot-ai') : __('Added by hand', 'digispot-ai')

const ruleFormats = (): Array<{ value: BlockRuleFormat; label: string; hint: string }> => [
  { value: 'cloudflare', label: __('Cloudflare', 'digispot-ai'), hint: __('Security → WAF → Custom rules → Create rule → Edit expression; action Block.', 'digispot-ai') },
  { value: 'htaccess', label: __('Apache (.htaccess)', 'digispot-ai'), hint: __('Add at the top of the .htaccess file in the WordPress folder.', 'digispot-ai') },
  { value: 'nginx', label: __('nginx', 'digispot-ai'), hint: __('Add inside the server block of the site, then reload nginx.', 'digispot-ai') },
]

/**
 * The site-wide IP block list: what is blocked, until when, when it last
 * turned a request away; add an address by hand, remove one, and copy the list
 * as Cloudflare / Apache / nginx rules for pages a page cache serves.
 */
export function BlockedIpsCard({
  source,
  refreshKey = 0,
  onOpenIp,
  onChanged,
}: {
  /** Where entries added here are recorded as coming from. */
  source: IpBlockSource
  refreshKey?: number
  /** Open the IP panel for an entry (single IPs only). */
  onOpenIp?: (ip: string) => void
  onChanged?: () => void
}) {
  const [data, setData] = useState<IpBlocklist | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [value, setValue] = useState('')
  const [ttl, setTtl] = useState(String(BLOCK_TTLS[0]))
  const [busy, setBusy] = useState(false)
  const [skip, setSkip] = useState<IpBlockSkip | null>(null)
  const [all, setAll] = useState(false)
  const [rulesOpen, setRulesOpen] = useState(false)
  const [format, setFormat] = useState<BlockRuleFormat>('cloudflare')

  const load = useCallback(() => {
    getIpBlocklist()
      .then(setData)
      .catch((e: unknown) => setError(e instanceof Error ? e.message : __('Could not load the IP block list.', 'digispot-ai')))
  }, [])

  useEffect(load, [load, refreshKey])

  const add = async (ev: React.FormEvent | null, force = false) => {
    ev?.preventDefault()
    const v = value.trim()
    if (!v) return
    setBusy(true)
    setError(null)
    setSkip(null)
    try {
      const res = await blockIps([v], { source, ttl: Number(ttl), force })
      setData(res)
      if (res.skipped.length) {
        setSkip(res.skipped[0])
      } else {
        setValue('')
        onChanged?.()
      }
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Could not block the address.', 'digispot-ai'))
    } finally {
      setBusy(false)
    }
  }

  const remove = async (v: string) => {
    setBusy(true)
    setError(null)
    try {
      setData(await unblockIp(v))
      onChanged?.()
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Could not remove the block.', 'digispot-ai'))
    } finally {
      setBusy(false)
    }
  }

  const items = data?.items ?? []
  const shown = all ? items : items.slice(0, SHOWN)
  const fmt = ruleFormats().find((f) => f.value === format)!

  return (
    <Card>
      <CardContent className="space-y-3 py-3">
        <div className="flex items-center justify-between gap-2">
          <h3 className="flex items-center gap-1.5 text-sm font-medium text-gray-900">
            <Ban size={15} className="text-gray-500" />
            {items.length
              ? sprintf(_n('Blocked IPs (%d)', 'Blocked IPs (%d)', items.length, 'digispot-ai'), items.length)
              : __('Blocked IPs', 'digispot-ai')}
            <InfoTooltip
              content={__('One list for the whole site: crawlers, scrapers and AI agents alike. A blocked address gets a short 403 before WordPress builds the page. Your own address, Cloudflare and private addresses are never accepted, and a signed-in administrator is never blocked.', 'digispot-ai')}
            />
          </h3>
          {data?.your_ip && (
            <span className="text-2xs text-gray-500">
              {sprintf(_x('Your IP: %s', '%s: IP address', 'digispot-ai'), data.your_ip)}
            </span>
          )}
        </div>

        {data && !data.enforced && (
          <AppNotice variant="warning" message={__('Blocking is switched off by DIGISPOT_DISABLE_IP_BLOCKLIST in wp-config.php. The list is kept but not applied.', 'digispot-ai')} />
        )}
        {error && <AppNotice variant="error" message={error} />}

        <form onSubmit={(e) => add(e)} className="flex flex-wrap items-center gap-2">
          <input
            value={value}
            onChange={(e) => {
              setValue(e.target.value)
              setSkip(null)
            }}
            placeholder={__('IP or range, e.g. 203.0.113.7 or 203.0.113.0/24', 'digispot-ai')}
            aria-label={__('IP or range to block', 'digispot-ai')}
            className="h-8 min-w-[260px] flex-1 rounded-lg border border-gray-300 px-3 font-mono text-xs text-gray-900 placeholder:text-gray-400 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-100"
          />
          <div className="w-44">
            <AppSelect size="sm" aria-label={__('How long', 'digispot-ai')} value={ttl} onChange={setTtl} options={ttlOptions()} />
          </div>
          <Button type="submit" size="sm" variant="outline" className="h-8" disabled={busy || !value.trim()}>
            <Ban />
            {__('Block', 'digispot-ai')}
          </Button>
        </form>
        {skip && (
          <AppNotice
            variant={skip.code === 'crawler' ? 'warning' : 'error'}
            message={skip.message}
            action={skip.code === 'crawler' ? { label: __('Block anyway', 'digispot-ai'), onClick: () => add(null, true) } : undefined}
          />
        )}

        {items.length === 0 ? (
          <p className="text-xs text-gray-500">{__('Nothing blocked yet. Click any IP to see where it is from and block it.', 'digispot-ai')}</p>
        ) : (
          <ul className="divide-y divide-gray-100 rounded-md border border-gray-200 text-xs">
            {shown.map((e) => (
              <li key={e.value} className="flex items-center justify-between gap-3 px-2.5 py-1">
                <span className="flex min-w-0 items-center gap-2">
                  {onOpenIp && !e.value.includes('/') ? (
                    <button type="button" className="shrink-0 font-mono text-brand-700 hover:underline" onClick={() => onOpenIp(e.value)} title={__('Where is this IP from? Open details and block options', 'digispot-ai')}>
                      {e.value}
                    </button>
                  ) : (
                    <span className="shrink-0 font-mono text-gray-800">{e.value}</span>
                  )}
                  {e.note && <span className="truncate text-gray-500" title={e.note}>{e.note}</span>}
                </span>
                <span className="flex shrink-0 items-center gap-1 text-gray-500">
                  <span className="whitespace-nowrap">
                    {[
                      sourceLabel(e.source),
                      e.expires_at
                        ? sprintf(_x('until %s', '%s: date', 'digispot-ai'), new Date(e.expires_at * 1000).toLocaleDateString())
                        : __('until removed', 'digispot-ai'),
                      e.last_hit
                        ? sprintf(_x('last blocked %s', '%s: relative time', 'digispot-ai'), timeAgo(new Date(e.last_hit * 1000).toISOString()))
                        : __('no requests blocked yet', 'digispot-ai'),
                    ].join(' · ')}
                  </span>
                  <Button variant="ghost" size="sm" className="h-7 w-7 px-0 text-gray-400 hover:text-red-600" disabled={busy} onClick={() => remove(e.value)} aria-label={sprintf(_x('Unblock %s', '%s: IP or range', 'digispot-ai'), e.value)} title={__('Unblock', 'digispot-ai')}>
                    <Trash2 />
                  </Button>
                </span>
              </li>
            ))}
          </ul>
        )}
        {items.length > SHOWN && (
          <button type="button" className="text-xs font-medium text-gray-600 hover:text-brand-600" onClick={() => setAll(!all)}>
            {all ? __('Show fewer', 'digispot-ai') : sprintf(_n('Show %d more', 'Show %d more', items.length - SHOWN, 'digispot-ai'), items.length - SHOWN)}
          </button>
        )}

        {items.length > 0 && (
          <div>
            <button type="button" className="flex items-center gap-1 text-xs font-medium text-gray-600 hover:text-brand-600" onClick={() => setRulesOpen(!rulesOpen)}>
              <ChevronDown size={14} className={`transition ${rulesOpen ? 'rotate-180' : ''}`} />
              {__('Copy as server or CDN rules', 'digispot-ai')}
              <InfoTooltip content={__('Pages a page-cache plugin or CDN serves never reach WordPress, so the block list cannot see them. The same list as a firewall rule covers those.', 'digispot-ai')} />
            </button>
            {rulesOpen && (
              <div className="mt-2 space-y-1.5">
                <div className="flex items-center gap-2">
                  <div className="w-48">
                    <AppSelect size="sm" aria-label={__('Rule format', 'digispot-ai')} value={format} onChange={(v) => setFormat(v as BlockRuleFormat)} options={ruleFormats()} />
                  </div>
                  <span className="text-2xs text-gray-500">{fmt.hint}</span>
                </div>
                <CopyBlock text={blockRules(items.map((e) => e.value), format)} label={fmt.label} />
              </div>
            )}
          </div>
        )}
      </CardContent>
    </Card>
  )
}
