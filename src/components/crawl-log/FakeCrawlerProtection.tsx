import { useEffect, useState } from 'react'
import { __, _n, sprintf } from '@wordpress/i18n'
import { ShieldBan } from 'lucide-react'
import { Card, CardContent } from '../ui/card'
import { Button } from '../ui/button'
import { Switch } from '../ui/switch'
import { Textarea } from '../ui/textarea'
import AppNotice from '../ui/app-notice'
import { InfoTooltip } from '../ui/info-tooltip'
import { toUserApiMessage } from '../../api/apiErrors'
import { updateCrawlSettings, type CrawlProtect } from '../../api/crawlLogAPI'

/** Why blocking is not running yet: a short line, with the detail on hover. */
const PAUSED: Record<Exclude<CrawlProtect['health']['reason'], ''>, { text: string; tip: string }> = {
  no_ranges: {
    text: __('Paused: crawler IP lists not downloaded yet.', 'digispot-ai'),
    tip: __('They download automatically within a day.', 'digispot-ai'),
  },
  stale_ranges: {
    text: __('Paused: crawler IP lists are over 7 days old.', 'digispot-ai'),
    tip: __('Old lists could turn a real crawler away. They refresh daily when WordPress cron runs.', 'digispot-ai'),
  },
  proxy: {
    text: __('Paused: every recent Googlebot looks fake. Check your proxy setting.', 'digispot-ai'),
    tip: __('The site is likely behind a proxy or CDN and sees its address, not the crawler\'s. Turn on "Trust proxy headers" below, or name the proxy under AI Agent → Guardrails.', 'digispot-ai'),
  },
  unconfirmed: {
    text: __('Waiting for a verified Googlebot visit before blocking starts.', 'digispot-ai'),
    tip: __('A verified visit in the last 7 days proves this site sees crawlers\' real addresses, so a real crawler is never blocked by mistake.', 'digispot-ai'),
  },
}

/**
 * Crawl Log: turn away requests that claim to be a crawler with a published IP list
 * but come from somewhere else. Off by default; the 7-day count is the preview.
 */
export function FakeCrawlerProtection({ protect, onSaved }: { protect: CrawlProtect; onSaved: (p: CrawlProtect) => void }) {
  const [allow, setAllow] = useState(protect.allow.join('\n'))
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const on = protect.mode === 'block'
  const paused = on && !protect.health.ok && protect.health.reason ? PAUSED[protect.health.reason] : null

  useEffect(() => setAllow(protect.allow.join('\n')), [protect.allow])

  const save = async (patch: { mode?: CrawlProtect['mode']; allow?: string[] }) => {
    setBusy(true)
    setError(null)
    try {
      onSaved((await updateCrawlSettings({ protect: patch })).protect)
    } catch (e) {
      setError(toUserApiMessage(e))
    } finally {
      setBusy(false)
    }
  }

  const allowList = allow.split(/[\s,]+/).filter(Boolean)
  const allowChanged = allowList.join('\n') !== protect.allow.join('\n')

  return (
    <Card>
      <CardContent className="space-y-3 py-3">
        <div className="flex items-start justify-between gap-4">
          <div className="flex min-w-0 items-start gap-3">
            <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-red-50 text-red-600">
              <ShieldBan size={16} />
            </span>
            <div className="min-w-0">
              <div className="flex items-center gap-1.5 text-sm font-medium text-gray-900">
                {__('Block fake crawlers', 'digispot-ai')}
                <InfoTooltip
                  content={__('Applies to crawlers with a published IP list (Googlebot, Bingbot, GPTBot, ClaudeBot and others); crawlers checked by network or DNS are logged, never blocked. Real crawlers, visitors and logged-in users are never blocked. Pages served from a cache or CDN never reach WordPress; use your CDN\'s rules for those.', 'digispot-ai')}
                />
              </div>
              <p className="mt-0.5 text-xs text-gray-500">
                {__('Answers 403 to requests that claim to be a crawler but come from outside its published IPs.', 'digispot-ai')}
              </p>
              <p className="mt-1 flex flex-wrap items-center gap-x-1.5 text-xs font-medium text-gray-700">
                {protect.preview_7d > 0
                  ? sprintf(
                      /* translators: %s: number of requests */
                      _n('Last 7 days: %s fake request would have been blocked.', 'Last 7 days: %s fake requests would have been blocked.', protect.preview_7d, 'digispot-ai'),
                      protect.preview_7d.toLocaleString()
                    )
                  : __('Last 7 days: no fake crawler requests.', 'digispot-ai')}
                {paused && (
                  <span className="inline-flex items-center gap-1 font-normal text-amber-700">
                    {paused.text}
                    <InfoTooltip content={paused.tip} />
                  </span>
                )}
                {on && protect.health.ok && <span className="font-normal text-emerald-700">{__('On. Blocked requests show in the log as 403.', 'digispot-ai')}</span>}
              </p>
            </div>
          </div>
          <Switch
            checked={on}
            disabled={busy}
            onCheckedChange={(v) => save({ mode: v ? 'block' : 'off' })}
            aria-label={__('Block fake crawlers', 'digispot-ai')}
          />
        </div>

        {error && <AppNotice variant="error" message={error} onDismiss={() => setError(null)} />}

        <div className="flex flex-wrap items-end gap-3 pl-11">
          <label className="block min-w-64 max-w-md flex-1 text-xs">
            <span className="mb-1 flex items-center gap-1.5 font-medium text-gray-700">
              {__('Never block', 'digispot-ai')}
              <InfoTooltip content={__('IPs or CIDR ranges, one per line. Always allowed, even when they claim to be a crawler.', 'digispot-ai')} />
            </span>
            <Textarea
              rows={2}
              value={allow}
              onChange={(e) => setAllow(e.target.value)}
              placeholder={'203.0.113.7\n198.51.100.0/24'}
              aria-label={__('Never block', 'digispot-ai')}
              className="font-mono text-xs"
              style={{ minHeight: 56 }}
            />
          </label>
          <Button size="sm" variant="outline" disabled={busy || !allowChanged} onClick={() => save({ allow: allowList })}>
            {__('Save list', 'digispot-ai')}
          </Button>
        </div>
      </CardContent>
    </Card>
  )
}
