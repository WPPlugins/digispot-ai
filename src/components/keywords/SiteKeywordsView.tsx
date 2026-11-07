import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { AlertTriangle, ChevronLeft, ChevronRight, FileText, Layers } from 'lucide-react'
import {
  getPageDemandList,
  getSiteKeywordMap,
  formatCpc,
  formatTermVolume,
  type KeywordQuota,
  type PageDemandFilter,
  type PageDemandList,
  type PageDemandOrder,
  type SiteKeywordMap,
} from '../../api/keywordPulseApi'
import { Skeleton } from '../ui/skeleton'
import { AppSelect } from '../ui/app-select'
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

const PER_PAGE = 25

const FILTERS: Array<{ id: PageDemandFilter; label: string }> = [
  { id: 'with_demand', label: __('With demand', 'digispot-ai') },
  { id: 'title_gap', label: __('Main phrase not in title', 'digispot-ai') },
  { id: 'focus_gap', label: __('Focus keyword not searched', 'digispot-ai') },
  { id: 'no_demand', label: __('No measured demand', 'digispot-ai') },
  { id: 'pending', label: __('Not looked up yet', 'digispot-ai') },
]

/**
 * Search & AI → Keywords → Potential → Page demand: every audited page's main searched phrase
 * (searches/mo, CPC in USD) and a keyword map that shows which pages share a
 * headline keyword. Reads stored rows only — lookups happen when a page is opened
 * and in the background within a quarter of the daily allowance.
 */
export default function SiteKeywordsView({ marketLabel, quota }: { marketLabel: string; quota?: KeywordQuota | null }) {
  const [mode, setMode] = useState<'pages' | 'keywords'>('pages')
  const [filter, setFilter] = useState<PageDemandFilter>('with_demand')
  const [orderby, setOrderby] = useState<PageDemandOrder>('volume')
  const [page, setPage] = useState(1)
  const [list, setList] = useState<PageDemandList | null>(null)
  const [map, setMap] = useState<SiteKeywordMap | null>(null)
  const [loading, setLoading] = useState(true)
  // A failed read says so with a retry; it never reads as "nothing here yet" (KW-15).
  const [failed, setFailed] = useState(false)
  const [tick, setTick] = useState(0)

  useEffect(() => {
    if (mode !== 'pages') return
    let cancelled = false
    setLoading(true)
    setFailed(false)
    getPageDemandList({ filter, orderby, page, perPage: PER_PAGE })
      .then((res) => !cancelled && setList(res))
      .catch(() => {
        if (!cancelled) {
          setList(null)
          setFailed(true)
        }
      })
      .finally(() => !cancelled && setLoading(false))
    return () => {
      cancelled = true
    }
  }, [mode, filter, orderby, page, tick])

  useEffect(() => {
    if (mode !== 'keywords' || map) return
    let cancelled = false
    setLoading(true)
    setFailed(false)
    getSiteKeywordMap()
      .then((res) => !cancelled && setMap(res))
      .catch(() => {
        if (!cancelled) {
          setMap(null)
          setFailed(true)
        }
      })
      .finally(() => !cancelled && setLoading(false))
    return () => {
      cancelled = true
    }
  }, [mode, map, tick])

  const loadFailed = (
    <p className="rounded-xl border border-dashed border-red-200 px-4 py-8 text-center text-sm text-gray-600">
      {__('This list could not be loaded.', 'digispot-ai')}{' '}
      <button type="button" onClick={() => setTick((t) => t + 1)} className="font-medium text-brand-600 hover:underline">
        {__('Try again', 'digispot-ai')}
      </button>
    </p>
  )

  const totalPages = list ? Math.max(1, Math.ceil(list.total / PER_PAGE)) : 1

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="inline-flex rounded-lg border border-gray-200 bg-gray-100 p-0.5 text-xs font-semibold">
          {(['pages', 'keywords'] as const).map((m) => (
            <button
              key={m}
              type="button"
              onClick={() => setMode(m)}
              className={`inline-flex items-center gap-1 rounded-md px-3 py-1 ${mode === m ? 'bg-white text-gray-900 shadow-xs' : 'text-gray-500 hover:text-gray-800'}`}
            >
              {m === 'pages' ? <FileText size={12} /> : <Layers size={12} />}
              {m === 'pages' ? __('By page', 'digispot-ai') : __('By keyword', 'digispot-ai')}
            </button>
          ))}
        </div>
        <div className="flex flex-wrap items-center gap-x-3 text-2xs text-gray-500">
          {list && (
            <span>
              {sprintf(_x('%1$s of %2$s pages looked up', '%1$s: computed, %2$s: pages', 'digispot-ai'), list.coverage.computed, list.coverage.pages)}
            </span>
          )}
          {quota && (
            <span title={__('Daily keyword lookups on your Digispot account (shared with the Chrome extension)', 'digispot-ai')}>
              {sprintf(_x('%1$s of %2$s lookups left today', '%1$s: remaining, %2$s: limit', 'digispot-ai'), quota.remaining.toLocaleString(), quota.limit.toLocaleString())}
            </span>
          )}
          <span>{sprintf(_x('%s · monthly estimates · CPC in USD', '%s: market label', 'digispot-ai'), marketLabel)}</span>
        </div>
      </div>

      {mode === 'pages' ? (
        <>
          <div className="flex flex-wrap items-center gap-1.5">
            {FILTERS.map((f) => (
              <button
                key={f.id}
                type="button"
                onClick={() => {
                  setFilter(f.id)
                  setPage(1)
                }}
                className={`rounded-full border px-2.5 py-0.5 text-2xs font-semibold ${
                  filter === f.id ? 'border-brand-300 bg-brand-50 text-brand-700' : 'border-gray-200 bg-white text-gray-600 hover:border-gray-300'
                }`}
              >
                {f.label}
              </button>
            ))}
            <AppSelect
              value={orderby}
              onChange={(v) => {
                setOrderby(v as PageDemandOrder)
                setPage(1)
              }}
              aria-label={__('Sort pages', 'digispot-ai')}
              size="sm"
              className="ml-auto w-auto min-w-[10rem]"
              options={[
                { value: 'volume', label: __('Most searched first', 'digispot-ai') },
                { value: 'cpc', label: __('Highest CPC first', 'digispot-ai') },
                { value: 'title', label: __('Page title A–Z', 'digispot-ai') },
                { value: 'updated', label: __('Recently looked up', 'digispot-ai') },
              ]}
            />
          </div>

          {loading && !list ? (
            <Skeleton className="h-48 w-full rounded-xl" />
          ) : failed && !list ? (
            loadFailed
          ) : !list || list.rows.length === 0 ? (
            <p className="rounded-xl border border-dashed border-gray-200 px-4 py-8 text-center text-sm text-gray-500">
              {filter === 'pending'
                ? __('Every audited page has been looked up.', 'digispot-ai')
                : __('No pages here yet. Pages are looked up when you open them in SEO Audit, and in the background a few at a time.', 'digispot-ai')}
            </p>
          ) : (
            <div className="overflow-x-auto rounded-xl border border-gray-200 bg-white">
              <table className="w-full text-sm">
                <thead className="border-b border-gray-200 bg-gray-50 text-xs text-gray-600">
                  <tr>
                    <th className="px-4 py-2 text-left font-semibold">{__('Page', 'digispot-ai')}</th>
                    <th className="px-3 py-2 text-left font-semibold">{__('Main searched phrase', 'digispot-ai')}</th>
                    <th className="px-3 py-2 text-right font-semibold whitespace-nowrap">{__('Searches/mo', 'digispot-ai')}</th>
                    <th className="px-3 py-2 text-right font-semibold">{__('CPC', 'digispot-ai')}</th>
                    <th className="px-3 py-2 text-left font-semibold">{__('Flags', 'digispot-ai')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-gray-100">
                  {list.rows.map((r) => (
                    <tr key={r.post_id} className="hover:bg-gray-50">
                      <td className="px-4 py-2 max-w-xs">
                        <Link to={`/seo-audit/${r.post_id}`} className="block truncate font-medium text-gray-900 hover:text-brand-700" title={r.title}>
                          {r.title || __('(Untitled)', 'digispot-ai')}
                        </Link>
                        <div className="truncate text-2xs text-gray-400">/{r.slug}</div>
                      </td>
                      <td className="px-3 py-2 text-gray-800">
                        {r.top_keyword || <span className="text-xs text-gray-400">{r.status === 'ok' || r.status === 'stale' ? __('No measured demand', 'digispot-ai') : __('Not looked up yet', 'digispot-ai')}</span>}
                      </td>
                      <td className="px-3 py-2 text-right font-bold tabular-nums text-gray-900">{r.top_keyword ? formatTermVolume(r.top_volume) : '—'}</td>
                      <td className="px-3 py-2 text-right tabular-nums text-gray-600">{formatCpc(r.top_cpc)}</td>
                      <td className="px-3 py-2">
                        <div className="flex flex-wrap gap-1">
                          {r.title_gap && <span className="rounded bg-amber-50 px-1.5 py-px text-2xs font-semibold text-amber-700">{__('Not in title', 'digispot-ai')}</span>}
                          {r.focus_gap && <span className="rounded bg-amber-50 px-1.5 py-px text-2xs font-semibold text-amber-700">{__('Focus not searched', 'digispot-ai')}</span>}
                          {r.status === 'stale' && <span className="rounded bg-gray-100 px-1.5 py-px text-2xs text-gray-500">{__('Page changed', 'digispot-ai')}</span>}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
              {totalPages > 1 && (
                <div className="flex items-center justify-between border-t border-gray-100 px-4 py-2 text-xs text-gray-600">
                  <span>
                    {sprintf(_x('Page %1$s of %2$s (%3$s pages)', '%1$s: page, %2$s: total pages, %3$s: total', 'digispot-ai'), page, totalPages, list.total)}
                  </span>
                  <div className="flex gap-1">
                    <button type="button" disabled={page <= 1} onClick={() => setPage(page - 1)} className="rounded p-1 hover:bg-gray-100 disabled:opacity-40" aria-label={__('Previous page', 'digispot-ai')}>
                      <ChevronLeft size={14} />
                    </button>
                    <button type="button" disabled={page >= totalPages} onClick={() => setPage(page + 1)} className="rounded p-1 hover:bg-gray-100 disabled:opacity-40" aria-label={__('Next page', 'digispot-ai')}>
                      <ChevronRight size={14} />
                    </button>
                  </div>
                </div>
              )}
            </div>
          )}
        </>
      ) : loading && !map ? (
        <Skeleton className="h-48 w-full rounded-xl" />
      ) : failed && !map ? (
        loadFailed
      ) : !map || map.keywords.length === 0 ? (
        <p className="rounded-xl border border-dashed border-gray-200 px-4 py-8 text-center text-sm text-gray-500">
          {__('The keyword map fills in as pages are looked up.', 'digispot-ai')}
        </p>
      ) : (
        <div className="space-y-2">
          {map.cannibalized > 0 && (
            <p className="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50/70 px-3 py-2 text-xs text-amber-900">
              <AlertTriangle size={14} className="mt-px shrink-0 text-amber-600" />
              {sprintf(_nx('%s keyword is the main phrase of more than one page. Those pages compete for the same search — give each a distinct phrase, or merge them.', '%s keywords are the main phrase of more than one page. Those pages compete for the same search — give each a distinct phrase, or merge them.', map.cannibalized, '%s: cannibalized', 'digispot-ai'), map.cannibalized)}
            </p>
          )}
          <div className="overflow-x-auto rounded-xl border border-gray-200 bg-white">
            <table className="w-full text-sm">
              <thead className="border-b border-gray-200 bg-gray-50 text-xs text-gray-600">
                <tr>
                  <th className="px-4 py-2 text-left font-semibold">{__('Keyword', 'digispot-ai')}</th>
                  <th className="px-3 py-2 text-right font-semibold whitespace-nowrap">{__('Searches/mo', 'digispot-ai')}</th>
                  <th className="px-3 py-2 text-right font-semibold">{__('CPC', 'digispot-ai')}</th>
                  <th className="px-3 py-2 text-left font-semibold">{__('Pages', 'digispot-ai')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-100">
                {map.keywords.map((k) => (
                  <tr key={k.keyword} className={k.cannibalized ? 'bg-amber-50/40' : 'hover:bg-gray-50'}>
                    <td className="px-4 py-2 align-top font-medium text-gray-900">
                      {k.keyword}
                      {k.cannibalized && <div className="text-2xs font-semibold text-amber-700">{sprintf(_x('%s pages compete', '%s: top pages', 'digispot-ai'), k.top_pages)}</div>}
                    </td>
                    <td className="px-3 py-2 text-right align-top font-bold tabular-nums text-gray-900">{formatTermVolume(k.volume)}</td>
                    <td className="px-3 py-2 text-right align-top tabular-nums text-gray-600">{formatCpc(k.cpc)}</td>
                    <td className="px-3 py-2">
                      <ul className="space-y-0.5">
                        {k.pages.map((p) => (
                          <li key={p.post_id} className="text-xs">
                            <Link to={`/seo-audit/${p.post_id}`} className="text-gray-800 hover:text-brand-700">
                              {p.title || __('(Untitled)', 'digispot-ai')}
                            </Link>
                            <span className="ml-1.5 text-2xs text-gray-400">
                              {p.is_top ? __('main phrase', 'digispot-ai') : p.source === 'gsc' ? __('ranks for it', 'digispot-ai') : __('targets it', 'digispot-ai')}
                              {p.gsc?.position ? ' · ' + sprintf(_x('Google #%s', '%s: average position in Google', 'digispot-ai'), p.gsc.position) : ''}
                            </span>
                          </li>
                        ))}
                      </ul>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {map.total > map.keywords.length && (
            <p className="text-2xs text-gray-500">{sprintf(_x('Showing the top %1$s of %2$s keywords.', '%1$s: keywords count, %2$s: total', 'digispot-ai'), map.keywords.length, map.total)}</p>
          )}
        </div>
      )}
    </div>
  )
}
