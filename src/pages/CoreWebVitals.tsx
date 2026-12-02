import { useCallback, useEffect, useState } from 'react'
import { filterTabClass, filterTabListClass } from '../components/ui/tabs'
import { Link } from 'react-router-dom'
import { Activity, Smartphone, Monitor, RefreshCw, Search, Info, ArrowRight } from 'lucide-react'
import { PageHeader } from '../components/ui/page-header'
import { Card, CardContent } from '../components/ui/card'
import { Button } from '../components/ui/button'
import { Skeleton } from '../components/ui/skeleton'
import AppNotice from '../components/ui/app-notice'
import { CloudFeatureShowcase } from '../components/CloudFeatureShowcase'
import MainImageRules from '../components/performance/MainImageRules'
import { getCloudStatus, getWebVitals, type WebVitalsData, type CruxMetricName } from '../api/cloudAPI'
import { __, _x, sprintf } from '@wordpress/i18n';

type FormFactor = 'PHONE' | 'DESKTOP'

interface MetricSpec {
  name: CruxMetricName
  label: string
  short: string
  unit: 'ms' | 's' | 'score'
  good: number
  poor: number
  core: boolean
}

/** Google's thresholds. p75 ≤ good = pass, > poor = fail. */
const METRICS: MetricSpec[] = [
  { name: 'largest_contentful_paint', label: __('Largest Contentful Paint', 'digispot-ai'), short: 'LCP', unit: 's', good: 2500, poor: 4000, core: true },
  { name: 'interaction_to_next_paint', label: __('Interaction to Next Paint', 'digispot-ai'), short: 'INP', unit: 'ms', good: 200, poor: 500, core: true },
  { name: 'cumulative_layout_shift', label: __('Cumulative Layout Shift', 'digispot-ai'), short: 'CLS', unit: 'score', good: 0.1, poor: 0.25, core: true },
  { name: 'first_contentful_paint', label: __('First Contentful Paint', 'digispot-ai'), short: 'FCP', unit: 's', good: 1800, poor: 3000, core: false },
  { name: 'experimental_time_to_first_byte', label: __('Time to First Byte', 'digispot-ai'), short: 'TTFB', unit: 'ms', good: 800, poor: 1800, core: false },
]

function rate(spec: MetricSpec, p75: number | null): 'good' | 'ni' | 'poor' | 'na' {
  if (p75 === null) return 'na'
  if (p75 <= spec.good) return 'good'
  if (p75 <= spec.poor) return 'ni'
  return 'poor'
}

function fmt(spec: MetricSpec, p75: number | null): string {
  if (p75 === null) return '—'
  if (spec.unit === 's') return `${(p75 / 1000).toFixed(2)} s`
  if (spec.unit === 'ms') return `${Math.round(p75)} ms`
  return p75.toFixed(2)
}

const TONE = {
  good: { text: 'text-emerald-700', bar: 'bg-emerald-500', label: __('Good', 'digispot-ai') },
  ni: { text: 'text-amber-700', bar: 'bg-amber-500', label: __('Needs improvement', 'digispot-ai') },
  poor: { text: 'text-red-700', bar: 'bg-red-500', label: __('Poor', 'digispot-ai') },
  na: { text: 'text-gray-400', bar: 'bg-gray-300', label: __('No data', 'digispot-ai') },
}

function periodLabel(d: WebVitalsData['collection_period']): string {
  if (!d) return ''
  const f = `${d.firstDate.year}-${String(d.firstDate.month).padStart(2, '0')}-${String(d.firstDate.day).padStart(2, '0')}`
  const l = `${d.lastDate.year}-${String(d.lastDate.month).padStart(2, '0')}-${String(d.lastDate.day).padStart(2, '0')}`
  return `${f} → ${l}`
}

/**
 * SEO Audit → Core Web Vitals. With a Digispot account this is real Chrome UX
 * Report field data (what Google actually uses for ranking) for the whole
 * origin and any page on the site; without one it stays the Cloud showcase.
 */
export default function CoreWebVitals() {
  const [connected, setConnected] = useState<boolean | null>(null)

  useEffect(() => {
    getCloudStatus()
      .then((s) => setConnected(s.connected))
      .catch(() => setConnected(false))
  }, [])

  if (connected === null) return <Skeleton className="h-64 w-full rounded-xl" />
  if (!connected) return <CloudFeatureShowcase feature="core-web-vitals" />
  return <FieldDataPanel />
}

function FieldDataPanel() {
  const [formFactor, setFormFactor] = useState<FormFactor>('PHONE')
  const [url, setUrl] = useState('')
  const [subject, setSubject] = useState<string>('')
  const [data, setData] = useState<WebVitalsData | null>(null)
  const [cached, setCached] = useState(false)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<{ title: string; message: string; variant: 'info' | 'warning' | 'error' } | null>(null)

  const load = useCallback(async (u: string, ff: FormFactor) => {
    setLoading(true)
    setError(null)
    try {
      const res = await getWebVitals({ url: u || undefined, formFactor: ff })
      setSubject(res.subject || '')
      setCached(!!res.cached)
      if (!res.ok || !res.data) {
        setData(null)
        setError(
          res.error === 'NOT_FOUND'
            ? { variant: 'info', title: __('Not enough Chrome traffic yet', 'digispot-ai'), message: u ? __('Google publishes field data only for pages with enough real Chrome visits. Try the whole site instead.', 'digispot-ai') : __('Google publishes field data only for sites with enough real Chrome visits over the last 28 days.', 'digispot-ai') }
            : res.error === 'UNAUTHORIZED'
              ? { variant: 'warning', title: __('Reconnect your Digispot AI account', 'digispot-ai'), message: __('The saved account key was not accepted. Connect the account again under Settings → Connections, then check again.', 'digispot-ai') }
            : res.error === 'QUOTA_EXCEEDED'
              ? { variant: 'warning', title: __('Daily lookup limit reached', 'digispot-ai'), message: res.message || __('Try again tomorrow.', 'digispot-ai') }
              : { variant: 'error', title: __('Could not load field data', 'digispot-ai'), message: res.message || __('Try again in a minute.', 'digispot-ai') }
        )
        return
      }
      setData(res.data)
    } catch (e) {
      setData(null)
      setError({ variant: 'error', title: __('Could not load field data', 'digispot-ai'), message: e instanceof Error ? e.message : __('Try again in a minute.', 'digispot-ai') })
    } finally {
      setLoading(false)
    }
  }, [])

  useEffect(() => {
    load('', 'PHONE')
  }, [load])

  const coreMetrics = METRICS.filter((m) => m.core)
  const passes = data ? coreMetrics.every((m) => rate(m, data.metrics[m.name]?.p75 ?? null) === 'good') : null
  const measured = data ? coreMetrics.filter((m) => data.metrics[m.name]).length : 0

  return (
    <div className="space-y-4">
      <PageHeader
        title={__('Core Web Vitals', 'digispot-ai')}
        description={__('Real-user field data from the Chrome UX Report — the numbers Google ranks with', 'digispot-ai')}
        icon={<Activity size={16} />}
        actions={
          <div className={filterTabListClass} role="tablist" aria-label={__('Form factor', 'digispot-ai')}>
            {(['PHONE', 'DESKTOP'] as FormFactor[]).map((ff) => (
              <button
                key={ff}
                type="button"
                role="tab"
                aria-selected={formFactor === ff}
                onClick={() => {
                  setFormFactor(ff)
                  load(url, ff)
                }}
                className={filterTabClass(formFactor === ff)}
              >
                {ff === 'PHONE' ? <Smartphone size={12} /> : <Monitor size={12} />}
                {ff === 'PHONE' ? __('Mobile', 'digispot-ai') : __('Desktop', 'digispot-ai')}
              </button>
            ))}
          </div>
        }
      />

      <Card>
        <CardContent className="p-4">
          <form
            className="flex flex-col sm:flex-row gap-2"
            onSubmit={(e) => {
              e.preventDefault()
              load(url.trim(), formFactor)
            }}
          >
            <div className="relative flex-1">
              <Search size={15} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
              <input
                type="url"
                value={url}
                onChange={(e) => setUrl(e.target.value)}
                placeholder={__('Optional: https://example.com/page/', 'digispot-ai')}
                aria-label={__('Optional page URL', 'digispot-ai')}
                className="digispot-icon-input w-full rounded-md border border-gray-300 pl-9 pr-3 py-2 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
              />
            </div>
            <Button type="submit" disabled={loading}>
              {loading ? <RefreshCw size={14} className="mr-1.5 animate-spin" /> : <Activity size={14} className="mr-1.5" />}
              {__('Check', 'digispot-ai')}
            </Button>
            {url && (
              <Button
                type="button"
                variant="outline"
                onClick={() => {
                  setUrl('')
                  load('', formFactor)
                }}
              >
                {__('Whole site', 'digispot-ai')}
              </Button>
            )}
          </form>
          <p className="mt-2 text-xs text-gray-500">
            {__('Leave blank to check the whole site connected to this WordPress installation. Enter a full public URL to check one page on this site.', 'digispot-ai')}
          </p>
        </CardContent>
      </Card>

      {loading ? (
        <div className="grid grid-cols-1 md:grid-cols-3 gap-2.5">
          {Array.from({ length: 3 }).map((_, i) => (
            <Skeleton key={i} className="h-28 w-full rounded-xl" />
          ))}
        </div>
      ) : error ? (
        <AppNotice variant={error.variant} title={error.title} message={error.message} />
      ) : data ? (
        <>
          <div className="flex flex-wrap items-center justify-between gap-2 px-1">
            <div className="text-sm">
              <span className="font-semibold text-gray-900">{subject}</span>
              <span className="ml-2 text-xs text-gray-500">{formFactor === 'PHONE' ? __('Mobile', 'digispot-ai') : __('Desktop', 'digispot-ai')} {__('· last 28 days', 'digispot-ai')}</span>
            </div>
            <div className="flex items-center gap-2 text-2xs text-gray-500">
              {data.collection_period && <span>{periodLabel(data.collection_period)}</span>}
              {cached && <span>{__('· from local cache', 'digispot-ai')}</span>}
            </div>
          </div>

          <div
            className={`rounded-xl border px-4 py-3 text-sm ${
              passes ? 'border-emerald-200 bg-emerald-50/70 text-emerald-900' : 'border-amber-200 bg-amber-50/70 text-amber-900'
            }`}
          >
            <span className="font-semibold">{passes ? __('Passes Core Web Vitals.', 'digispot-ai') : __('Does not pass Core Web Vitals yet.', 'digispot-ai')}</span>{' '}
            <span className="opacity-80">
              {passes
                ? __('At least 75% of real visits hit the “good” threshold on LCP, INP and CLS.', 'digispot-ai')
                : sprintf(_x('Google needs the 75th percentile of real visits to be “good” on all three core metrics (%s of 3 measured).', '%s: measured', 'digispot-ai'), measured)}
            </span>
          </div>

          <div className="grid grid-cols-1 md:grid-cols-3 gap-2.5">
            {coreMetrics.map((spec) => (
              <MetricCard key={spec.name} spec={spec} metric={data.metrics[spec.name]} />
            ))}
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 gap-2.5">
            {METRICS.filter((m) => !m.core).map((spec) => (
              <MetricCard key={spec.name} spec={spec} metric={data.metrics[spec.name]} compact />
            ))}
          </div>

          <p className="text-xs text-gray-500 flex items-start gap-1.5 px-1">
            <Info size={13} className="mt-px shrink-0 text-gray-400" />
            {__('Field data is what Google uses for the page-experience signal. For lab diagnostics and fix suggestions run', 'digispot-ai')}
            <Link to="/performance" className="text-brand-600 hover:underline inline-flex items-center gap-0.5">
              {__('PageSpeed', 'digispot-ai')} <ArrowRight size={10} />
            </Link>
            . Refreshed daily; cached on this site for a day.
          </p>
        </>
      ) : null}
      <section aria-labelledby="web-vitals-image-settings" className="space-y-2 border-t border-gray-200 pt-5">
        <div>
          <h2 id="web-vitals-image-settings" className="text-sm font-semibold text-gray-900">{__('Image loading settings', 'digispot-ai')}</h2>
          <p className="text-xs text-gray-500">{__('These settings affect how WordPress loads featured images; they are separate from the field data report above.', 'digispot-ai')}</p>
        </div>
        <MainImageRules />
      </section>
    </div>
  )
}

function MetricCard({ spec, metric, compact = false }: { spec: MetricSpec; metric?: { p75: number | null; histogram: number[] }; compact?: boolean }) {
  const p75 = metric?.p75 ?? null
  const r = rate(spec, p75)
  const tone = TONE[r]
  const hist = metric?.histogram ?? []
  return (
    <div className={`rounded-xl border border-gray-200 bg-white ${compact ? 'px-3.5 py-2.5' : 'px-4 py-3.5'}`}>
      <div className="flex items-baseline justify-between gap-2">
        <div>
          <div className="text-3xs font-semibold uppercase tracking-wider text-gray-400">{spec.short}</div>
          {!compact && <div className="text-xs text-gray-600">{spec.label}</div>}
        </div>
        <div className={`${compact ? 'text-base' : 'text-xl'} font-bold tabular-nums ${tone.text}`}>{fmt(spec, p75)}</div>
      </div>
      <div className={`mt-2 flex items-center justify-between text-2xs ${tone.text}`}>
        <span className="font-medium">{tone.label}</span>
        <span className="text-gray-400">
          {sprintf(_x('good ≤ %s', '%s: threshold with its unit, e.g. 2.5s', 'digispot-ai'), spec.unit === 's' ? `${spec.good / 1000}s` : spec.unit === 'ms' ? `${spec.good}ms` : spec.good)}
        </span>
      </div>
      {hist.length === 3 && (
        <div className="mt-1.5 flex h-1.5 w-full overflow-hidden rounded-full bg-gray-100" aria-hidden title={sprintf(_x('Good %1$s%% · Needs improvement %2$s%% · Poor %3$s%%', '%1$s: percent good, %2$s: percent needs improvement, %3$s: percent poor', 'digispot-ai'), Math.round(hist[0] * 100), Math.round(hist[1] * 100), Math.round(hist[2] * 100))}>
          <div className="bg-emerald-500" style={{ width: `${hist[0] * 100}%` }} />
          <div className="bg-amber-400" style={{ width: `${hist[1] * 100}%` }} />
          <div className="bg-red-500" style={{ width: `${hist[2] * 100}%` }} />
        </div>
      )}
      {hist.length === 3 && !compact && (
        <div className="mt-1 flex justify-between text-3xs text-gray-400 tabular-nums">
          <span>{sprintf(_x('%s%% good', '%s: percent of visits', 'digispot-ai'), Math.round(hist[0] * 100))}</span>
          <span>{sprintf(_x('%s%% poor', '%s: percent of visits', 'digispot-ai'), Math.round(hist[2] * 100))}</span>
        </div>
      )}
    </div>
  )
}
