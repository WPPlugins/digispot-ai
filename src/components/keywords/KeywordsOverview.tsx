import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { Crosshair, ExternalLink, FileText } from 'lucide-react'
import { __, _n, _x, sprintf } from '@wordpress/i18n'
import { Card, CardContent } from '../ui/card'
import { Button } from '../ui/button'
import { Skeleton } from '../ui/skeleton'
import AppNotice from '../ui/app-notice'
import { EmptyState } from '../ui/empty-state'
import { filterTabClass, filterTabListClass } from '../ui/tabs'
import { decodeEntities } from '../../lib/utils'
import { STANDINGS, STANDING_COPY } from '../../lib/keyword-standing'
import {
  getKeywordsOverview,
  type KeywordStanding,
  type KeywordsOverview as OverviewData,
  type OverviewKeyword,
  type OverviewTopPage,
  type TrackedWindow,
} from '../../api/trackedKeywordsApi'

const fmt = (n: number) => n.toLocaleString()
const pos = (p: number) => `#${Math.round(p * 10) / 10}`

function pathOf(url: string): string {
  try {
    const u = new URL(url)
    return u.pathname === '/' ? __('Home page', 'digispot-ai') : decodeURIComponent(u.pathname)
  } catch {
    return url
  }
}

function OverviewSkeleton() {
  const list = (
    <Card>
      <CardContent className="space-y-3 p-4">
        <Skeleton className="h-4 w-44" />
        {Array.from({ length: 4 }, (_, i) => (
          <div key={i} className="flex items-center gap-4">
            <Skeleton className="h-4 flex-1" />
            <Skeleton className="h-4 w-16" />
            <Skeleton className="h-4 w-20" />
            <Skeleton className="h-4 w-40" />
          </div>
        ))}
      </CardContent>
    </Card>
  )
  return (
    <div className="space-y-4" aria-busy="true">
      <Card>
        <CardContent className="space-y-3 p-4">
          <Skeleton className="h-4 w-56" />
          <Skeleton className="h-4 w-full rounded-full" />
          <div className="flex gap-6">{Array.from({ length: 5 }, (_, i) => <Skeleton key={i} className="h-4 w-24" />)}</div>
        </CardContent>
      </Card>
      {list}
      {list}
    </div>
  )
}

function Section({ title, sub, children }: { title: string; sub?: string; children: React.ReactNode }) {
  return (
    <Card>
      <CardContent className="p-4">
        <div className="flex flex-wrap items-baseline gap-x-3">
          <h3 className="text-sm font-semibold text-gray-900">{title}</h3>
          {sub && <span className="text-xs text-gray-500">{sub}</span>}
        </div>
        <div className="mt-3">{children}</div>
      </CardContent>
    </Card>
  )
}

function CoverageBar({ data, onOpen }: { data: OverviewData; onOpen: (s: KeywordStanding) => void }) {
  const shown = STANDINGS.filter((s) => data.counts[s] > 0)
  return (
    <div>
      <div className="flex h-4 w-full gap-0.5 overflow-hidden rounded-full bg-gray-100" role="group" aria-label={__('Where your keywords stand', 'digispot-ai')}>
        {shown.map((s) => (
          <button
            key={s}
            type="button"
            onClick={() => onOpen(s)}
            title={`${STANDING_COPY[s].label}: ${fmt(data.counts[s])}. ${STANDING_COPY[s].tip}`}
            aria-label={sprintf(_x('%1$s, %2$s keywords', '%1$s: standing, %2$s: count', 'digispot-ai'), STANDING_COPY[s].label, fmt(data.counts[s]))}
            style={{ flexGrow: data.counts[s], flexBasis: 0, backgroundColor: STANDING_COPY[s].color }}
            className="min-w-[6px] transition-opacity hover:opacity-80 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/60"
          />
        ))}
      </div>
      <ul className="mt-3 flex flex-wrap gap-x-6 gap-y-1.5">
        {STANDINGS.map((s) => (
          <li key={s}>
            <button
              type="button"
              disabled={data.counts[s] === 0}
              onClick={() => onOpen(s)}
              title={STANDING_COPY[s].tip}
              className="flex items-center gap-2 rounded text-left text-sm enabled:hover:underline disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40"
            >
              <span className="h-2.5 w-2.5 shrink-0 rounded-full" style={{ backgroundColor: STANDING_COPY[s].color }} aria-hidden />
              <span className="text-gray-600">{STANDING_COPY[s].label}</span>
              <span className="font-semibold tabular-nums text-gray-900">{fmt(data.counts[s])}</span>
            </button>
          </li>
        ))}
      </ul>
    </div>
  )
}

/** Monthly searches when this site already holds the estimate, else Search Console impressions. */
function Demand({ searches, impressions }: { searches: number | null; impressions: number | null }) {
  if (searches !== null) return <span className="font-semibold tabular-nums text-gray-900" title={__('Estimated monthly searches', 'digispot-ai')}>{sprintf(_x('%s/mo', '%s: monthly searches', 'digispot-ai'), fmt(searches))}</span>
  if (impressions !== null && impressions > 0) return <span className="tabular-nums text-gray-600" title={__('Times your site showed in Google results (Search Console)', 'digispot-ai')}>{sprintf(_x('%s impr.', '%s: impressions', 'digispot-ai'), fmt(impressions))}</span>
  return <span className="text-gray-400">—</span>
}

function PageAction({ postId, url, label }: { postId: number | null; url: string; label: string }) {
  if (postId) {
    return (
      <Link to={`/seo-audit/${postId}`} className="inline-flex items-center gap-1 whitespace-nowrap text-xs font-semibold text-brand-600 hover:text-brand-700" title={__('Open this page in SEO Audit', 'digispot-ai')}>
        <FileText size={13} aria-hidden /> {label}
      </Link>
    )
  }
  return (
    <a href={url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 whitespace-nowrap text-xs font-semibold text-gray-600 hover:text-gray-900">
      <ExternalLink size={13} aria-hidden /> {__('View page', 'digispot-ai')}
    </a>
  )
}

function Opportunities({ rows, data }: { rows: OverviewKeyword[]; data: OverviewData }) {
  if (rows.length === 0) {
    return (
      <Section title={__('Best opportunities', 'digispot-ai')}>
        <p className="text-sm text-gray-500">
          {!data.search_data
            ? __('Once Search Console data arrives, keywords close to page one show up here.', 'digispot-ai')
            : __('No close wins right now. Keywords on positions 4–20, or with a page that is not ranking yet, will appear here.', 'digispot-ai')}
        </p>
      </Section>
    )
  }
  return (
    <Section title={__('Best opportunities', 'digispot-ai')} sub={__('The biggest searches closest to a win.', 'digispot-ai')}>
      <div className="overflow-x-auto rounded-lg border border-gray-200">
        <table className="w-full text-sm">
          <thead className="border-b border-gray-200 bg-gray-50 text-xs text-gray-600">
            <tr>
              <th className="px-3 py-2 text-left font-semibold">{__('Keyword', 'digispot-ai')}</th>
              <th className="px-3 py-2 text-right font-semibold" title={__('Average position in Google Search Console over the period. A rank check in Rankings is a single live search, so the two can differ.', 'digispot-ai')}>{__('Avg. position', 'digispot-ai')}</th>
              <th className="px-3 py-2 text-right font-semibold">{__('Demand', 'digispot-ai')}</th>
              <th className="px-3 py-2 text-left font-semibold">{__('Page', 'digispot-ai')}</th>
              <th className="px-3 py-2"><span className="sr-only">{__('Next step', 'digispot-ai')}</span></th>
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {rows.map((r) => (
              <tr key={r.id} className="hover:bg-gray-50">
                <td className="max-w-[18rem] px-3 py-2">
                  <div className="truncate font-medium text-gray-900" title={r.keyword}>{r.keyword}</div>
                  <div className="text-2xs text-gray-500">{STANDING_COPY[r.standing].label}</div>
                </td>
                <td className="px-3 py-2 text-right tabular-nums">{r.position === null ? <span className="text-gray-400">—</span> : pos(r.position)}</td>
                <td className="px-3 py-2 text-right"><Demand searches={r.searches} impressions={r.impressions} /></td>
                <td className="max-w-[16rem] px-3 py-2">
                  {r.page ? (
                    <span className="block truncate text-gray-700" title={r.page.url}>{decodeEntities(r.page.title) || pathOf(r.page.url)}</span>
                  ) : (
                    <span className="text-gray-400">{__('No page yet', 'digispot-ai')}</span>
                  )}
                </td>
                <td className="px-3 py-2 text-right">
                  {r.page && <PageAction postId={r.page.post_id} url={r.page.url} label={__('Improve page', 'digispot-ai')} />}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </Section>
  )
}

function TopPages({ pages, data }: { pages: OverviewTopPage[]; data: OverviewData }) {
  if (pages.length === 0) {
    return (
      <Section title={__('Pages carrying the most demand', 'digispot-ai')}>
        <p className="text-sm text-gray-500">
          {data.site_indexed || data.search_data
            ? __('None of your keywords are matched to a page yet. Set focus keywords on your pages or pick a target page when you track a keyword.', 'digispot-ai')
            : __('Run the site audit so we can match your keywords to your pages.', 'digispot-ai')}
        </p>
      </Section>
    )
  }
  const anySearches = pages.some((p) => p.searches !== null)
  return (
    <Section
      title={__('Pages carrying the most demand', 'digispot-ai')}
      sub={anySearches ? __('Monthly searches of the keywords each page ranks for or targets.', 'digispot-ai') : __('Search Console impressions of the keywords each page ranks for or targets.', 'digispot-ai')}
    >
      <div className="overflow-x-auto rounded-lg border border-gray-200">
        <table className="w-full text-sm">
          <thead className="border-b border-gray-200 bg-gray-50 text-xs text-gray-600">
            <tr>
              <th className="px-3 py-2 text-left font-semibold">{__('Page', 'digispot-ai')}</th>
              <th className="px-3 py-2 text-right font-semibold">{__('Keywords', 'digispot-ai')}</th>
              <th className="px-3 py-2 text-right font-semibold">{__('Searches/mo', 'digispot-ai')}</th>
              <th className="px-3 py-2 text-right font-semibold">{__('Impressions', 'digispot-ai')}</th>
              <th className="px-3 py-2 text-right font-semibold">{__('Best position', 'digispot-ai')}</th>
              <th className="px-3 py-2"><span className="sr-only">{__('Open', 'digispot-ai')}</span></th>
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {pages.map((p) => (
              <tr key={p.post_id ?? p.url} className="hover:bg-gray-50">
                <td className="max-w-[22rem] px-3 py-2">
                  <div className="truncate font-medium text-gray-900" title={p.url}>{decodeEntities(p.title) || pathOf(p.url)}</div>
                  <div className="truncate text-2xs text-gray-500" title={p.top_keyword}>{pathOf(p.url)} · {p.top_keyword}</div>
                </td>
                <td className="px-3 py-2 text-right tabular-nums">{fmt(p.keywords)}</td>
                <td className="px-3 py-2 text-right tabular-nums">{p.searches === null ? <span className="text-gray-400">—</span> : <span className="font-semibold text-gray-900">{fmt(p.searches)}</span>}</td>
                <td className="px-3 py-2 text-right tabular-nums text-gray-600">{p.impressions === null ? <span className="text-gray-400">—</span> : fmt(p.impressions)}</td>
                <td className="px-3 py-2 text-right tabular-nums">{p.best_position === null ? <span className="text-gray-400">—</span> : pos(p.best_position)}</td>
                <td className="px-3 py-2 text-right"><PageAction postId={p.post_id} url={p.url} label={__('Open page', 'digispot-ai')} /></td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </Section>
  )
}

/**
 * Search & AI → Keywords → Overview (free): where every tracked keyword stands, the best
 * opportunities and the pages carrying the most demand. Clicking a standing opens the
 * Your keywords tab filtered to it.
 */
export default function KeywordsOverview({ onOpen }: { onOpen: (standing: KeywordStanding | null) => void }) {
  const [windowDays, setWindowDays] = useState<TrackedWindow>(28)
  const [data, setData] = useState<OverviewData | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [loading, setLoading] = useState(true)

  const load = useCallback(async () => {
    setLoading(true)
    setError(null)
    try {
      setData(await getKeywordsOverview(windowDays))
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Could not load your keyword overview.', 'digispot-ai'))
    } finally {
      setLoading(false)
    }
  }, [windowDays])

  useEffect(() => {
    load()
  }, [load])

  if (!data && loading) return <OverviewSkeleton />
  if (!data) {
    return <AppNotice variant="error" message={error ?? __('Could not load your keyword overview.', 'digispot-ai')} action={{ label: __('Retry', 'digispot-ai'), onClick: load }} />
  }
  if (!data.available) {
    return <AppNotice variant="info" message={__('Keyword tracking is switched off. Turn on Google services in Settings to use it.', 'digispot-ai')} />
  }
  if (data.tracked === 0) {
    return (
      <Card>
        <EmptyState
          icon={<Crosshair size={28} />}
          title={__('No keywords yet', 'digispot-ai')}
          description={__('Track the searches you care about. This page then shows where you stand and what to fix first.', 'digispot-ai')}
          action={<Button type="button" onClick={() => onOpen(null)}>{__('Add keywords', 'digispot-ai')}</Button>}
        />
      </Card>
    )
  }

  const total = data.tracked
  return (
    <div className={`space-y-4 ${loading ? 'opacity-60' : ''}`}>
      {error && <AppNotice variant="error" message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: load }} />}
      <Card>
        <CardContent className="space-y-3 p-4">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div className="flex flex-wrap items-baseline gap-x-3">
              <h3 className="text-sm font-semibold text-gray-900">
                {sprintf(_n('Where your %s keyword stands', 'Where your %s keywords stand', total, 'digispot-ai'), fmt(total))}
              </h3>
              <span className="text-xs text-gray-500">{__('Click a colour to see those keywords.', 'digispot-ai')}</span>
            </div>
            <div className={filterTabListClass} role="tablist" aria-label={__('Period', 'digispot-ai')}>
              {([7, 28] as TrackedWindow[]).map((w) => (
                <button key={w} type="button" role="tab" aria-selected={windowDays === w} onClick={() => setWindowDays(w)} className={filterTabClass(windowDays === w)}>
                  {sprintf(_x('%s days', '%s: number of days', 'digispot-ai'), w)}
                </button>
              ))}
            </div>
          </div>
          <CoverageBar data={data} onOpen={onOpen} />
          {!data.gsc_connected ? (
            <p className="text-xs text-gray-500">
              {__('Connect Search Console to see your Google positions.', 'digispot-ai')}{' '}
              <Link to="/settings/connections" className="font-semibold text-brand-600 hover:text-brand-700">{__('Connect (free)', 'digispot-ai')}</Link>
            </p>
          ) : !data.site_indexed ? (
            <p className="text-xs text-gray-500">
              {__('Run the site audit so we can check which keywords already have a page.', 'digispot-ai')}{' '}
              <Link to="/seo-audit" className="font-semibold text-brand-600 hover:text-brand-700">{__('Open SEO Audit', 'digispot-ai')}</Link>
            </p>
          ) : null}
        </CardContent>
      </Card>
      <Opportunities rows={data.opportunities} data={data} />
      <TopPages pages={data.pages} data={data} />
    </div>
  )
}
