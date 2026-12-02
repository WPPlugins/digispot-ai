import { useCallback, useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { AlertTriangle, AlignLeft, ArrowRight, BookOpen, CalendarClock, FileText, Loader, Play, Settings as SettingsIcon, Type, Unlink } from 'lucide-react'
import { __, _x, _nx, sprintf } from '@wordpress/i18n'
import { PageHeader } from '../components/ui/page-header'
import { Card, CardContent, CardHeader, CardTitle } from '../components/ui/card'
import { Button } from '../components/ui/button'
import { Skeleton } from '../components/ui/skeleton'
import { ScoreGauge } from '../components/ui/ScoreGauge'
import { EmptyState } from '../components/ui/empty-state'
import AppNotice from '../components/ui/app-notice'
import QueueStatus from '../components/QueueStatus'
import { ContentInsights } from '../components/content/ContentInsights'
import { TermsTable } from '../components/content/TermsTable'
import { INTENT_BAR, intentHint, intentLabel } from '../lib/content-intent'
import { getContentOverview, runContentBackfill, type ContentOverview as Overview, type Intent } from '../api/contentApi'
import { processBatch, triggerSiteAudit, type QueueStats } from '../api/auditQueueApi'
import { toUserApiMessage } from '../api/apiErrors'

const INTENTS: Intent[] = ['informational', 'commercial', 'transactional', 'navigational', 'unknown']

/**
 * Content → Overview: what the audit already knows about the site's writing.
 * States: no audit yet (run it here), building (reading pages audited before
 * this update), ready, module off, error.
 */
export default function ContentOverview() {
  const [data, setData] = useState<Overview | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [audit, setAudit] = useState<QueueStats | null>(null)
  const [auditError, setAuditError] = useState<string | null>(null)
  const alive = useRef(true)
  const building = useRef(false)

  const load = useCallback(async () => {
    setError(null)
    try {
      const d = await getContentOverview()
      if (alive.current) setData(d)
      return d
    } catch (e) {
      if (alive.current) setError(toUserApiMessage(e))
      return null
    }
  }, [])

  // Pages audited before this update get their facts here, a few at a time;
  // WP-Cron does the same in the background when it runs.
  const buildFacts = useCallback(async () => {
    if (building.current) return
    building.current = true
    try {
      for (let i = 0; i < 400 && alive.current; i++) {
        const r = await runContentBackfill()
        if (i % 4 === 3 || r.remaining === 0) await load()
        if (r.remaining === 0 || r.processed === 0) break
      }
    } catch {
      // Cron keeps going; the overview shows what is ready.
    } finally {
      building.current = false
      if (alive.current) await load()
    }
  }, [load])

  useEffect(() => {
    alive.current = true
    load().then((d) => {
      if (d?.state === 'building') buildFacts()
    })
    return () => {
      alive.current = false
    }
  }, [load, buildFacts])

  const runAudit = async () => {
    setAuditError(null)
    try {
      const { queued } = await triggerSiteAudit()
      setAudit({ pending: queued, processing: 0, completed: 0, failed: 0, total: queued })
      for (let i = 0; i < 2000 && alive.current; i++) {
        const batch = await processBatch()
        setAudit(batch.stats)
        if (batch.stats.pending + batch.stats.processing === 0) break
      }
      setAudit(null)
      const d = await load()
      if (d?.state === 'building') buildFacts()
    } catch (e) {
      setAudit(null)
      setAuditError(toUserApiMessage(e, 'seo-audit'))
    }
  }

  const header = (
    <PageHeader
      title={__('Content', 'digispot-ai')}
      description={__('What the SEO audit found in your writing: length, headings, the phrases you use and what each page is for. Free and read on your site.', 'digispot-ai')}
      icon={<FileText size={16} />}
      actions={
        data?.state === 'ready' || data?.state === 'building' ? (
          <Link to="/seo-audit" className="text-xs font-semibold text-brand-600 hover:text-brand-700">
            {__('Open SEO Audit', 'digispot-ai')}
          </Link>
        ) : undefined
      }
    />
  )

  if (error) {
    return (
      <div className="space-y-4">
        {header}
        <AppNotice variant="error" title={__('Content could not be loaded', 'digispot-ai')} message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: () => load() }} />
      </div>
    )
  }

  if (!data) {
    return (
      <div className="space-y-4">
        {header}
        <div className="grid grid-cols-2 lg:grid-cols-4 gap-2.5">
          {Array.from({ length: 4 }).map((_, i) => (
            <Skeleton key={i} className="h-16" />
          ))}
        </div>
        <Skeleton className="h-40" />
        <Skeleton className="h-32" />
      </div>
    )
  }

  if (data.state === 'module_off') {
    return (
      <div className="space-y-4">
        {header}
        <Card>
          <EmptyState
            icon={<SettingsIcon size={28} />}
            title={__('The SEO audit is switched off', 'digispot-ai')}
            description={__('Content insights come from the SEO audit. Turn it on in Settings → Modules to see them.', 'digispot-ai')}
            action={
              <Link to="/settings/modules" className="inline-flex items-center gap-1 text-sm font-semibold text-brand-600 hover:text-brand-700">
                {__('Open Modules', 'digispot-ai')} <ArrowRight size={14} />
              </Link>
            }
          />
        </Card>
      </div>
    )
  }

  if (data.state === 'no_audit') {
    return (
      <div className="space-y-4">
        {header}
        {auditError && <AppNotice variant="error" message={auditError} />}
        {audit ? (
          <QueueStatus stats={audit} />
        ) : (
          <Card>
            <EmptyState
              icon={<FileText size={28} />}
              title={__('Run the SEO Audit to see your content', 'digispot-ai')}
              description={__('The audit reads every published page once. Then this tab shows thin pages, heading problems, the phrases you use most and what each page is for.', 'digispot-ai')}
              action={
                <Button onClick={runAudit}>
                  <Play size={14} className="mr-1.5" />
                  {__('Run the SEO Audit', 'digispot-ai')}
                </Button>
              }
            />
          </Card>
        )}
      </div>
    )
  }

  const t = data.totals!
  const intent = data.intent!
  const links = data.links!
  const analyzed = data.analyzed ?? 0
  const health = t.pages > 0 && typeof t.healthy === 'number' ? Math.round((t.healthy / t.pages) * 100) : null
  const pct = (n: number) => (t.pages > 0 ? Math.round((n / t.pages) * 100) : 0)

  return (
    <div className="space-y-4">
      {header}

      {data.state === 'building' && (
        <p className="flex items-center gap-2 text-xs text-gray-600">
          <Loader size={13} className="animate-spin text-brand-500" />
          {sprintf(_x('Reading %1$s of %2$s audited pages…', '%1$s: pages read so far, %2$s: audited pages', 'digispot-ai'), (data.with_facts ?? 0).toLocaleString(), analyzed.toLocaleString())}
        </p>
      )}

      <Card className="overflow-hidden">
        <div className="grid gap-5 p-5 md:grid-cols-[minmax(0,240px)_minmax(0,1fr)] md:items-center">
          <div className="flex items-center gap-4 md:flex-col md:items-start md:border-r md:border-gray-100 md:pr-5">
            <ScoreGauge score={health} size={112} strokeWidth={10} />
            <div>
              <div className="text-sm font-semibold text-gray-900">{__('Content health', 'digispot-ai')}</div>
              <p className="mt-0.5 text-xs leading-relaxed text-gray-600">
                {typeof t.healthy === 'number'
                  ? sprintf(
                      _x('%1$s of %2$s pages pass the content checks shown here.', '%1$s: pages passing these content checks, %2$s: all published pages', 'digispot-ai'),
                      t.healthy.toLocaleString(),
                      t.pages.toLocaleString(),
                    )
                  : __('Share of published pages passing these content checks.', 'digispot-ai')}
              </p>
              {data.last_audit_at && (
                <p className="mt-1 flex items-center gap-1 text-2xs text-gray-400">
                  <CalendarClock size={11} />
                  {sprintf(_x('Audited %s', '%s: date', 'digispot-ai'), new Date(data.last_audit_at).toLocaleDateString())}
                </p>
              )}
            </div>
          </div>
          <div className="grid grid-cols-2 gap-2.5 lg:grid-cols-3">
            <Kpi icon={<FileText size={15} />} label={__('Pages', 'digispot-ai')} value={t.pages.toLocaleString()} />
            <Kpi icon={<Type size={15} />} label={__('Words', 'digispot-ai')} value={compact(t.words)} hint={t.words.toLocaleString()} />
            <Kpi
              icon={<AlignLeft size={15} />}
              label={__('Typical page length', 'digispot-ai')}
              value={t.median_words.toLocaleString()}
              sub={__('words (median)', 'digispot-ai')}
            />
            <Kpi
              icon={<AlertTriangle size={15} />}
              label={__('Thin pages', 'digispot-ai')}
              value={t.thin.toLocaleString()}
              tone={t.thin > 0 ? 'warn' : 'good'}
              sub={sprintf(_x('under %s words', '%s: word threshold', 'digispot-ai'), t.thin_threshold.toLocaleString())}
              hint={sprintf(_x('Fewer than %s words, not counting your home page and pages that only help visitors find their way', '%s: word threshold', 'digispot-ai'), t.thin_threshold.toLocaleString())}
              to={t.thin > 0 ? '/seo-audit/content/pages?filter=thin' : undefined}
            />
            <Kpi
              icon={<Unlink size={15} />}
              label={__('Orphan pages', 'digispot-ai')}
              value={links.ready && links.orphans !== null ? links.orphans.toLocaleString() : '—'}
              tone={links.ready && (links.orphans ?? 0) > 0 ? 'warn' : links.ready ? 'good' : undefined}
              sub={links.ready ? __('no links point to them', 'digispot-ai') : __('link map still building', 'digispot-ai')}
              to={links.ready && (links.orphans ?? 0) > 0 ? '/seo-audit/content/pages?filter=orphan' : undefined}
            />
            <Kpi
              icon={<BookOpen size={15} />}
              label={__('Hard to read', 'digispot-ai')}
              value={t.hard_to_read.toLocaleString()}
              tone={t.hard_to_read > 0 ? 'warn' : 'good'}
              sub={__('long sentences or words', 'digispot-ai')}
              to={t.hard_to_read > 0 ? '/seo-audit/content/pages?filter=hard_to_read' : undefined}
            />
          </div>
        </div>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{__('What to fix first', 'digispot-ai')}</CardTitle>
        </CardHeader>
        <CardContent>
          <ContentInsights insights={data.insights ?? []} thinThreshold={t.thin_threshold} />
          {!links.ready && (
            <p className="mt-2 text-2xs text-gray-500">
              {sprintf(_x('Orphan pages show once the link map covers most of your site (%1$s of %2$s pages read).', '%1$s: pages read, %2$s: published pages', 'digispot-ai'), links.scanned.toLocaleString(), links.published.toLocaleString())}
            </p>
          )}
          {!data.gsc && (
            <p className="mt-2 text-2xs text-gray-500">
              {__('Connect Search Console to see which thin pages already get Google impressions.', 'digispot-ai')}
            </p>
          )}
        </CardContent>
      </Card>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
        {data.length && (
          <Card>
            <CardHeader>
              <CardTitle>{__('How long your pages are', 'digispot-ai')}</CardTitle>
            </CardHeader>
            <CardContent>
              <LengthChart buckets={data.length} thin={t.thin_threshold} />
            </CardContent>
          </Card>
        )}
        {data.types && data.types.length > 0 && (
          <Card>
            <CardHeader>
              <CardTitle>{__('What kind of content you have', 'digispot-ai')}</CardTitle>
            </CardHeader>
            <CardContent>
              <ul className="space-y-2.5">
                {data.types.map((row) => (
                  <li key={row.type}>
                    <div className="mb-1 flex items-center justify-between text-xs">
                      <span className="font-medium text-gray-800">{row.label}</span>
                      <span className="tabular-nums text-gray-500">
                        {row.count.toLocaleString()} <span className="text-gray-400">· {pct(row.count)}%</span>
                      </span>
                    </div>
                    <div className="h-2 overflow-hidden rounded-full bg-gray-100">
                      <div className="h-full rounded-full bg-brand-500" style={{ width: `${Math.max(2, pct(row.count))}%` }} />
                    </div>
                  </li>
                ))}
              </ul>
            </CardContent>
          </Card>
        )}
      </div>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <Card>
          <CardHeader>
            <CardTitle>{__('What your pages are for', 'digispot-ai')}</CardTitle>
          </CardHeader>
          <CardContent className="space-y-4">
            <IntentBar intent={intent} total={t.pages} />
            <ul className="grid grid-cols-1 gap-x-5 gap-y-1.5 sm:grid-cols-2">
              {INTENTS.map((i) => (
                <li key={i} className="flex items-center justify-between gap-2 text-xs" title={intentHint(i)}>
                  <span className="flex items-center gap-2 text-gray-700">
                    <span className={`h-2.5 w-2.5 rounded-full ${INTENT_BAR[i]} ${i === 'unknown' ? 'border border-gray-300' : ''}`} aria-hidden />
                    <Link to={`/seo-audit/content/pages?intent=${i}`} className="hover:text-brand-600 hover:underline">{intentLabel(i)}</Link>
                  </span>
                  <span className="tabular-nums text-gray-600">
                    {intent[i].toLocaleString()} <span className="text-gray-400">· {pct(intent[i])}%</span>
                  </span>
                </li>
              ))}
            </ul>
            {t.mismatch > 0 && (
              <Link
                to="/seo-audit/content/pages?filter=mismatch"
                className="flex items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-medium text-amber-800 hover:bg-amber-100"
              >
                <AlertTriangle size={13} className="shrink-0" />
                {sprintf(_nx('%s page targets a keyword with a different goal', '%s pages target a keyword with a different goal', t.mismatch, '%s: number of pages', 'digispot-ai'), t.mismatch.toLocaleString())}
                <ArrowRight size={12} className="ml-auto" />
              </Link>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>{__('Headings', 'digispot-ai')}</CardTitle>
          </CardHeader>
          <CardContent>
            <ul className="space-y-3">
              <HeadingRow label={__('Exactly one H1', 'digispot-ai')} value={Math.max(0, t.pages - t.no_h1 - t.multi_h1)} total={t.pages} good />
              <HeadingRow label={__('No H1', 'digispot-ai')} value={t.no_h1} total={t.pages} to="/seo-audit/content/pages?filter=h1" />
              <HeadingRow label={__('More than one H1', 'digispot-ai')} value={t.multi_h1} total={t.pages} to="/seo-audit/content/pages?filter=h1" />
              <HeadingRow label={__('Skips a heading level', 'digispot-ai')} value={t.skipped} total={t.pages} to="/seo-audit/content/pages?filter=skipped" />
              <HeadingRow label={__('Long page without subheadings', 'digispot-ai')} value={t.no_subheadings} total={t.pages} />
            </ul>
          </CardContent>
        </Card>
      </div>

      <Card>
        <CardHeader className="flex items-center justify-between gap-2">
          <CardTitle>{__('Phrases you use most', 'digispot-ai')}</CardTitle>
          <Link to="/search-ai/keywords?tab=potential&source=phrases" className="inline-flex items-center gap-1 text-xs font-semibold text-brand-600 hover:text-brand-700">
            {__('More phrases', 'digispot-ai')} <ArrowRight size={12} />
          </Link>
        </CardHeader>
        <CardContent>
          <TermsTable initial={data.top_terms} />
        </CardContent>
      </Card>
    </div>
  )
}

/** 12345 → "12K", 1234567 → "1.2M" in the site's locale. */
function compact(n: number): string {
  try {
    return new Intl.NumberFormat(undefined, { notation: 'compact', maximumFractionDigits: 1 }).format(n)
  } catch {
    return n.toLocaleString()
  }
}

const TONE = {
  good: 'bg-emerald-50 text-emerald-600',
  warn: 'bg-amber-50 text-amber-600',
  none: 'bg-brand-50 text-brand-600',
}

function Kpi({
  icon,
  label,
  value,
  sub,
  hint,
  to,
  tone,
}: {
  icon: React.ReactNode
  label: string
  value: string
  sub?: string
  hint?: string
  to?: string
  tone?: 'good' | 'warn'
}) {
  const body = (
    <div className="flex items-start gap-2.5">
      <span className={`mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-lg ${TONE[tone ?? 'none']}`}>{icon}</span>
      <div className="min-w-0">
        <div className="truncate text-2xs font-medium text-gray-500">{label}</div>
        <div className="text-xl font-semibold leading-tight tabular-nums text-gray-900">{value}</div>
        {sub && <div className="truncate text-2xs text-gray-400">{sub}</div>}
      </div>
    </div>
  )
  const cls = 'block rounded-lg border border-gray-100 bg-gray-50/50 px-3 py-2.5 transition-colors'
  return to ? (
    <Link to={to} title={hint} className={`${cls} hover:border-brand-200 hover:bg-white`}>
      {body}
    </Link>
  ) : (
    <div title={hint} className={cls}>
      {body}
    </div>
  )
}

/** Vertical bars per word-count band; bands under the thin threshold are amber. */
function LengthChart({ buckets, thin }: { buckets: { min: number; count: number }[]; thin: number }) {
  const max = Math.max(1, ...buckets.map((b) => b.count))
  const label = (i: number) => {
    const b = buckets[i]
    const next = buckets[i + 1]
    return next
      ? sprintf(_x('%1$s–%2$s', '%1$s: from, %2$s: to (word counts)', 'digispot-ai'), b.min.toLocaleString(), (next.min - 1).toLocaleString())
      : sprintf(_x('%s+', '%s: word count', 'digispot-ai'), b.min.toLocaleString())
  }
  return (
    <div>
      <div className="flex h-36 items-end gap-3" role="img" aria-label={__('Pages by number of words', 'digispot-ai')}>
        {buckets.map((b, i) => {
          const short = (buckets[i + 1]?.min ?? Infinity) <= thin
          return (
            <div key={b.min} className="flex h-full flex-1 flex-col items-center justify-end gap-1">
              <span className="text-2xs font-semibold tabular-nums text-gray-700">{b.count.toLocaleString()}</span>
              <div
                className={`w-full rounded-t-md ${short ? 'bg-amber-400' : 'bg-brand-500'} transition-all`}
                style={{ height: `${Math.max(b.count > 0 ? 4 : 1, (b.count / max) * 100)}%` }}
                title={sprintf(_x('%1$s words: %2$s pages', '%1$s: word range, %2$s: pages', 'digispot-ai'), label(i), b.count.toLocaleString())}
              />
            </div>
          )
        })}
      </div>
      <div className="mt-1.5 flex gap-3 border-t border-gray-100 pt-1.5">
        {buckets.map((b, i) => (
          <span key={b.min} className="flex-1 text-center text-2xs text-gray-500">
            {label(i)}
          </span>
        ))}
      </div>
      <p className="mt-2 flex items-center gap-3 text-2xs text-gray-500">
        <span className="flex items-center gap-1">
          <span className="h-2 w-2 rounded-sm bg-amber-400" aria-hidden /> {__('Short (thin)', 'digispot-ai')}
        </span>
        <span className="flex items-center gap-1">
          <span className="h-2 w-2 rounded-sm bg-brand-500" aria-hidden /> {__('Enough to rank', 'digispot-ai')}
        </span>
        <span className="ml-auto">{__('words per page', 'digispot-ai')}</span>
      </p>
    </div>
  )
}

function IntentBar({ intent, total }: { intent: Record<Intent, number>; total: number }) {
  if (total <= 0) return null
  return (
    <div className="flex h-4 w-full gap-0.5 overflow-hidden rounded-full bg-gray-100" role="img" aria-label={__('Share of pages by purpose', 'digispot-ai')}>
      {INTENTS.map((i) =>
        intent[i] > 0 ? (
          <span
            key={i}
            className={INTENT_BAR[i]}
            style={{ width: `${(intent[i] / total) * 100}%` }}
            title={sprintf(_x('%1$s: %2$s', '%1$s: intent label, %2$s: number of pages', 'digispot-ai'), intentLabel(i), intent[i].toLocaleString())}
          />
        ) : null,
      )}
    </div>
  )
}

function HeadingRow({ label, value, total, to, good = false }: { label: string; value: number; total: number; to?: string; good?: boolean }) {
  const tone = good ? 'text-emerald-700' : value > 0 ? 'text-amber-700' : 'text-gray-400'
  const bar = good ? 'bg-emerald-500' : 'bg-amber-400'
  const share = total > 0 ? Math.round((value / total) * 100) : 0
  const number =
    to && value > 0 ? (
      <Link to={to} className={`font-semibold tabular-nums hover:underline ${tone}`}>
        {value.toLocaleString()}
      </Link>
    ) : (
      <span className={`font-semibold tabular-nums ${tone}`}>{value.toLocaleString()}</span>
    )
  return (
    <li>
      <div className="mb-1 flex items-center justify-between gap-2 text-xs">
        <span className="text-gray-700">{label}</span>
        <span className="flex items-center gap-1.5">
          {number}
          <span className="w-9 text-right text-2xs text-gray-400">{share}%</span>
        </span>
      </div>
      <div className="h-1.5 overflow-hidden rounded-full bg-gray-100">
        <div className={`h-full rounded-full ${value > 0 ? bar : ''}`} style={{ width: `${share}%` }} />
      </div>
    </li>
  )
}
