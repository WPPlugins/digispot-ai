import { useCallback, useEffect, useState } from 'react'
import { __, _n, _x, sprintf } from '@wordpress/i18n'
import { Ban, Bot, Globe, RefreshCw, ShieldAlert, ShieldCheck, ShieldQuestion, Sparkles, Unlock } from 'lucide-react'
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '../ui/dialog'
import { Button } from '../ui/button'
import { Badge } from '../ui/badge'
import { AppSelect } from '../ui/app-select'
import AppNotice from '../ui/app-notice'
import { InfoTooltip } from '../ui/info-tooltip'
import { timeAgo } from '../../lib/time'
import { getIpIntel, type IpOrigin } from '../../api/crawlLogAPI'
import { blockIps, unblockIp, BLOCK_TTLS, type IpBlockSkip, type IpBlockSource } from '../../api/ipBlocklistApi'
import { asnLabel, countryFlag, isVerified, verificationBadge } from './ipDisplay'

/** "How long" choices shared by every block action. */
export const ttlOptions = () => [
  { value: String(BLOCK_TTLS[0]), label: __('Until I remove it', 'digispot-ai') },
  { value: String(BLOCK_TTLS[1]), label: __('For 24 hours', 'digispot-ai') },
  { value: String(BLOCK_TTLS[2]), label: __('For 7 days', 'digispot-ai') },
  { value: String(BLOCK_TTLS[3]), label: __('For 30 days', 'digispot-ai') },
]

/** The /24 (IPv4) or /48 (IPv6) a masked address stands for. */
const maskedRange = (ip: string) => (ip.includes(':') ? `${ip}/48` : `${ip}/24`)
const isCidr = (v: string) => /^[0-9a-f:.]+\/\d{1,3}$/i.test(v)

/** One sentence an SEO can act on: is this a real crawler, a fake one, or neither? */
function Verdict({ origin }: { origin: IpOrigin }) {
  const bots = origin.insight?.crawl.bots ?? []
  const owner = origin.hosting || origin.org || (origin.asn ? asnLabel(origin.asn) : '')
  const names = (pick: (v: string) => boolean) => Array.from(new Set(bots.filter((b) => pick(b.verification)).map((b) => b.name))).join(', ')
  const spoofed = names((v) => v === 'spoofed')
  const verified = names(isVerified)
  const claimed = names((v) => v === 'claimed' || v === 'pending')

  let tone = 'border-gray-200 bg-gray-50 text-gray-700'
  let Icon = Globe
  let text: string
  if (spoofed) {
    tone = 'border-red-200 bg-red-50 text-red-800'
    Icon = ShieldAlert
    text = owner
      ? sprintf(_x('Fake crawler: claims to be %1$s but is not in its official IP list. It comes from %2$s.', '%1$s: crawler names, %2$s: network owner', 'digispot-ai'), spoofed, owner)
      : sprintf(_x('Fake crawler: claims to be %s but is not in its official IP list.', '%s: crawler names', 'digispot-ai'), spoofed)
  } else if (verified) {
    tone = 'border-green-200 bg-green-50 text-green-800'
    Icon = ShieldCheck
    text = origin.published_range
      ? sprintf(_x('Genuine %1$s: inside the official %2$s list.', '%1$s: crawler names, %2$s: IP list name', 'digispot-ai'), verified, origin.published_range.label)
      : sprintf(_x('Genuine %s: confirmed by the vendor’s documented check.', '%s: crawler names', 'digispot-ai'), verified)
  } else if (claimed) {
    Icon = ShieldQuestion
    text = sprintf(_x('Claims to be %s. This crawler has no public way to verify it, or the check has not run yet.', '%s: crawler names', 'digispot-ai'), claimed)
  } else if (origin.published_range) {
    tone = 'border-green-200 bg-green-50 text-green-800'
    Icon = ShieldCheck
    text = sprintf(_x('Inside the official %1$s list (%2$s).', '%1$s: IP list name, %2$s: operator', 'digispot-ai'), origin.published_range.label, origin.published_range.operator)
  } else if (origin.network_type === 'cloud') {
    Icon = Globe
    text = sprintf(_x('A datacenter address (%s): servers, not people browsing.', '%s: hosting provider', 'digispot-ai'), owner)
  } else if (origin.network_type === 'private') {
    text = __('A private address: usually your own server, proxy or load balancer.', 'digispot-ai')
  } else {
    text = owner ? sprintf(_x('An address on %s’s network.', '%s: network owner', 'digispot-ai'), owner) : __('No crawler activity from this address.', 'digispot-ai')
  }
  return (
    <div className={`flex items-start gap-2 rounded-md border p-2.5 text-sm ${tone}`}>
      <Icon size={16} className="mt-0.5 shrink-0" />
      <span>{text}</span>
    </div>
  )
}

/**
 * Everything about one IP on one panel: where it is from (owner, country,
 * official crawler list), what it did here (crawler requests with verdicts,
 * AI-agent calls) and one-click blocking of the address or its network.
 * Opened from the Crawl Log, the AI Agent connections and the IP lookup box.
 */
export function IpInsightPanel({
  ip,
  masked = false,
  source,
  onClose,
  onChanged,
}: {
  ip: string | null
  /** The IP is a masked network address (agent log with masking on): only its range can be blocked. */
  masked?: boolean
  source: IpBlockSource
  onClose: () => void
  /** The block list changed. */
  onChanged?: () => void
}) {
  const [origin, setOrigin] = useState<IpOrigin | null>(null)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [ttl, setTtl] = useState(String(BLOCK_TTLS[0]))
  const [busy, setBusy] = useState(false)
  const [notice, setNotice] = useState<{ variant: 'success' | 'error'; message: string } | null>(null)
  // A refused range that holds official crawler addresses: blocking needs a second, explicit click.
  const [crawlerWarn, setCrawlerWarn] = useState<{ values: string[]; skip: IpBlockSkip } | null>(null)

  const load = useCallback(
    (refresh = false) => {
      if (!ip) return
      setLoading(true)
      setError(null)
      getIpIntel(ip, refresh)
        .then(setOrigin)
        .catch((e: unknown) => setError(e instanceof Error ? e.message : __('Lookup failed.', 'digispot-ai')))
        .finally(() => setLoading(false))
    },
    [ip],
  )

  useEffect(() => {
    setOrigin(null)
    setNotice(null)
    setCrawlerWarn(null)
    load()
  }, [load])

  const block = async (values: string[], force = false) => {
    setBusy(true)
    setNotice(null)
    setCrawlerWarn(null)
    try {
      const note = [origin?.hosting || origin?.org, origin?.country].filter(Boolean).join(', ')
      const res = await blockIps(values, { note, source, ttl: Number(ttl), force })
      const crawler = res.skipped.find((s) => s.code === 'crawler')
      if (crawler && !force) {
        setCrawlerWarn({ values: [crawler.value], skip: crawler })
      }
      const other = res.skipped.filter((s) => s.code !== 'crawler')
      if (other.length) {
        setNotice({ variant: 'error', message: other.map((s) => s.message).join(' ') })
      } else if (res.added.length) {
        setNotice({
          variant: 'success',
          message: sprintf(_n('Blocked %s. Requests from it now get a 403.', 'Blocked %s. Requests from them now get a 403.', res.added.length, 'digispot-ai'), res.added.join(', ')),
        })
      }
      if (res.added.length) {
        onChanged?.()
        load()
      }
    } catch (e) {
      setNotice({ variant: 'error', message: e instanceof Error ? e.message : __('Could not block the address.', 'digispot-ai') })
    } finally {
      setBusy(false)
    }
  }

  const unblock = async (value: string) => {
    setBusy(true)
    setNotice(null)
    try {
      await unblockIp(value)
      onChanged?.()
      load()
      setNotice({ variant: 'success', message: sprintf(_x('Removed the block on %s.', '%s: IP or range', 'digispot-ai'), value) })
    } catch (e) {
      setNotice({ variant: 'error', message: e instanceof Error ? e.message : __('Could not remove the block.', 'digispot-ai') })
    } finally {
      setBusy(false)
    }
  }

  const insight = origin?.insight
  const network = origin && isCidr(origin.network) ? origin.network : ''
  const ipTarget = ip && !masked ? ip : ''
  const rangeTarget = ip && masked ? maskedRange(ip) : network

  return (
    <Dialog open={!!ip} onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-h-[85vh] max-w-2xl gap-3 overflow-y-auto bg-white p-5">
        <DialogHeader>
          <DialogTitle className="flex flex-wrap items-center gap-2 text-base">
            <span className="font-mono">{ip}</span>
            {origin?.country && <span title={origin.country}>{countryFlag(origin.country)}</span>}
            {masked && <Badge className="bg-gray-100 text-gray-600">{__('masked network', 'digispot-ai')}</Badge>}
            {insight?.blocked && <Badge className="bg-red-100 text-red-800">{__('Blocked', 'digispot-ai')}</Badge>}
          </DialogTitle>
        </DialogHeader>

        {error && <AppNotice variant="error" message={error} action={{ label: __('Try again', 'digispot-ai'), onClick: () => load() }} />}
        {loading && !origin && <p className="text-sm text-gray-500">{__('Looking up who owns this address…', 'digispot-ai')}</p>}

        {origin && (
          <>
            <Verdict origin={origin} />

            <dl className="grid grid-cols-[130px_1fr] gap-x-3 gap-y-1 rounded-md bg-gray-50 p-3 text-xs">
              <dt className="flex items-center gap-1 text-gray-500">
                {__('Network owner', 'digispot-ai')}
                <InfoTooltip content={__('Owner data from Team Cymru IP-to-ASN, with RDAP as the fallback.', 'digispot-ai')} />
              </dt>
              <dd className="flex flex-wrap items-center gap-1.5">
                {origin.org || '—'}
                {origin.asn && <span className="font-mono text-gray-500">{asnLabel(origin.asn)}</span>}
                {origin.hosting && <Badge className="bg-amber-100 text-amber-800">{sprintf(_x('Datacenter · %s', '%s: hosting provider', 'digispot-ai'), origin.hosting)}</Badge>}
              </dd>
              <dt className="text-gray-500">{__('Country', 'digispot-ai')}</dt>
              <dd>{origin.country ? `${countryFlag(origin.country)} ${origin.country}` : '—'}</dd>
              <dt className="text-gray-500">{__('Announced range', 'digispot-ai')}</dt>
              <dd className="font-mono">{origin.network || '—'}</dd>
              <dt className="text-gray-500">{__('Official crawler list', 'digispot-ai')}</dt>
              <dd>{origin.published_range ? <span className="text-green-700">{`${origin.published_range.operator} — ${origin.published_range.label}`}</span> : __('Not in any published crawler list', 'digispot-ai')}</dd>
              <dt className="text-gray-500">{__('Reverse DNS', 'digispot-ai')}</dt>
              <dd className="font-mono">{origin.rdns || __('none (or not forward-confirmed)', 'digispot-ai')}</dd>
            </dl>

            {insight && insight.crawl.bots.length > 0 && (
              <section>
                <h3 className="mb-1 flex items-center gap-1.5 text-sm font-medium text-gray-900">
                  <Bot size={14} />
                  {sprintf(_n('%s crawler request in the last 7 days', '%s crawler requests in the last 7 days', insight.crawl.hits, 'digispot-ai'), insight.crawl.hits.toLocaleString())}
                </h3>
                <ul className="divide-y divide-gray-100 rounded-md border border-gray-200 text-xs">
                  {insight.crawl.bots.map((b) => (
                    <li key={`${b.bot_id}:${b.verification}`} className="flex items-center justify-between gap-2 px-2.5 py-1.5">
                      <span className="flex items-center gap-2">
                        <span className="font-medium text-gray-800">{b.name}</span>
                        {verificationBadge(b.verification)}
                      </span>
                      <span className="text-gray-500">
                        {sprintf(_n('%s hit', '%s hits', b.hits, 'digispot-ai'), b.hits.toLocaleString())}
                        {' · '}
                        {sprintf(_x('last %s', '%s: relative time', 'digispot-ai'), timeAgo(b.last_seen))}
                      </span>
                    </li>
                  ))}
                </ul>
                {insight.crawl.paths.length > 0 && (
                  <p className="mt-1 truncate text-2xs text-gray-500" title={insight.crawl.paths.map((p) => p.path).join('\n')}>
                    {sprintf(_x('Most requested: %s', '%s: list of URL paths', 'digispot-ai'), insight.crawl.paths.map((p) => p.path).join(', '))}
                  </p>
                )}
              </section>
            )}

            {insight?.agents && insight.agents.length > 0 && (
              <section>
                <h3 className="mb-1 flex items-center gap-1.5 text-sm font-medium text-gray-900">
                  <Sparkles size={14} />
                  {__('AI agents calling from here', 'digispot-ai')}
                </h3>
                <ul className="divide-y divide-gray-100 rounded-md border border-gray-200 text-xs">
                  {insight.agents.map((a) => (
                    <li key={a.key} className="flex items-center justify-between gap-2 px-2.5 py-1.5">
                      <span className="font-medium text-gray-800">{a.name || a.user}</span>
                      <span className="text-gray-500">
                        {sprintf(_n('%d call', '%d calls', a.calls, 'digispot-ai'), a.calls)}
                        {a.blocked > 0 && ` · ${sprintf(_n('%d blocked', '%d blocked', a.blocked, 'digispot-ai'), a.blocked)}`}
                        {' · '}
                        {sprintf(_x('last %s', '%s: relative time', 'digispot-ai'), timeAgo(a.last_seen))}
                      </span>
                    </li>
                  ))}
                </ul>
              </section>
            )}

            <section className="space-y-2 border-t border-gray-100 pt-3">
              {insight?.blocked ? (
                <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                  <span className="text-gray-700">
                    {insight.blocked.expires_at
                      ? sprintf(_x('Blocked by %1$s until %2$s.', '%1$s: IP or range, %2$s: date', 'digispot-ai'), insight.blocked.value, new Date(insight.blocked.expires_at * 1000).toLocaleString())
                      : sprintf(_x('Blocked by %s until you remove it.', '%s: IP or range', 'digispot-ai'), insight.blocked.value)}
                  </span>
                  <Button variant="outline" size="sm" className="h-8" disabled={busy} onClick={() => unblock(insight.blocked!.value)}>
                    <Unlock />
                    {__('Unblock', 'digispot-ai')}
                  </Button>
                </div>
              ) : origin.network_type === 'private' ? (
                <p className="text-xs text-gray-500">{__('Private addresses cannot be blocked: that would turn every visitor away.', 'digispot-ai')}</p>
              ) : (
                <div className="flex flex-wrap items-center gap-2">
                  <span className="text-xs text-gray-500">{__('Block', 'digispot-ai')}</span>
                  <div className="w-40">
                    <AppSelect size="sm" aria-label={__('How long', 'digispot-ai')} value={ttl} onChange={setTtl} options={ttlOptions()} />
                  </div>
                  {ipTarget && (
                    <Button size="sm" variant="destructive" className="h-8" disabled={busy} onClick={() => block([ipTarget])}>
                      <Ban />
                      {__('Block this IP', 'digispot-ai')}
                    </Button>
                  )}
                  {rangeTarget && rangeTarget !== ipTarget && (
                    <Button size="sm" variant="outline" className="h-8" disabled={busy} onClick={() => block([rangeTarget])} title={__('Blocks every address in the range this IP belongs to.', 'digispot-ai')}>
                      <Ban />
                      {sprintf(_x('Block range %s', '%s: CIDR range', 'digispot-ai'), rangeTarget)}
                    </Button>
                  )}
                </div>
              )}

              {crawlerWarn && (
                <AppNotice
                  variant="warning"
                  message={crawlerWarn.skip.message}
                  action={{ label: __('Block anyway', 'digispot-ai'), onClick: () => block(crawlerWarn.values, true) }}
                />
              )}
              {notice && <AppNotice variant={notice.variant} message={notice.message} />}
              <div className="flex items-center justify-between gap-2">
                <p className="flex items-center gap-1 text-2xs text-gray-400">
                  {__('Pages served from a page cache skip the block.', 'digispot-ai')}
                  <InfoTooltip content={__('A page-cache plugin or CDN answers those requests before WordPress runs. Copy the list as Cloudflare, Apache or nginx rules from the Blocked IPs card to cover them.', 'digispot-ai')} />
                </p>
                <Button variant="ghost" size="sm" className="h-7 text-xs" disabled={loading} onClick={() => load(true)}>
                  <RefreshCw className={loading ? 'animate-spin' : ''} />
                  {__('Look up again', 'digispot-ai')}
                </Button>
              </div>
            </section>
          </>
        )}
      </DialogContent>
    </Dialog>
  )
}
