import { useEffect, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { ChevronLeft, ChevronRight, FileText, X, AlertTriangle, Loader } from 'lucide-react'
import { __, _x, _nx, sprintf } from '@wordpress/i18n'
import { PageHeader } from '../components/ui/page-header'
import { InfoTooltip } from '../components/ui/info-tooltip'
import { Card } from '../components/ui/card'
import { SearchInput } from '../components/ui/search-input'
import { AppSelect, type AppSelectOption } from '../components/ui/app-select'
import { TableSkeleton } from '../components/ui/skeleton'
import { EmptyState } from '../components/ui/empty-state'
import AppNotice from '../components/ui/app-notice'
import { IntentChip } from '../components/content/IntentChip'
import { intentLabel } from '../lib/content-intent'
import { valueLabel } from '../lib/i18n'
import {
  getContentPages,
  type ContentFilter,
  type ContentPageRow,
  type ContentPagesResponse,
  type Intent,
  type PriorityReason,
} from '../api/contentApi'
import { toUserApiMessage } from '../api/apiErrors'

const FILTERS: ContentFilter[] = ['thin_traffic', 'thin', 'orphan', 'h1', 'skipped', 'mismatch', 'hard_to_read']
const INTENTS: Intent[] = ['informational', 'commercial', 'transactional', 'navigational', 'unknown']
const PER_PAGE = 25
const POST_TYPES = ['page', 'post']

function filterLabel(f: ContentFilter): string {
  switch (f) {
    case 'thin_traffic':
      return __('Thin, already getting impressions', 'digispot-ai')
    case 'thin':
      return __('Thin pages', 'digispot-ai')
    case 'orphan':
      return __('No internal links in', 'digispot-ai')
    case 'h1':
      return __('Not exactly one H1', 'digispot-ai')
    case 'skipped':
      return __('Skips a heading level', 'digispot-ai')
    case 'mismatch':
      return __('Keyword has a different goal', 'digispot-ai')
    case 'hard_to_read':
      return __('Hard to read', 'digispot-ai')
  }
}

function reasonLabel(r: PriorityReason): string {
  switch (r) {
    case 'critical':
      return __('Critical audit issues', 'digispot-ai')
    case 'thin_traffic':
      return __('Thin, but Google already shows it', 'digispot-ai')
    case 'thin':
      return __('Thin content', 'digispot-ai')
    case 'warning':
      return __('Audit warnings', 'digispot-ai')
    case 'h1':
      return __('Not exactly one H1', 'digispot-ai')
    case 'skipped':
      return __('Skips a heading level', 'digispot-ai')
    case 'mismatch':
      return __('Focus keyword has a different goal', 'digispot-ai')
    case 'orphan':
      return __('No internal links point here', 'digispot-ai')
  }
}

const PRIORITY_STYLE = {
  high: 'bg-red-50 text-red-700 border-red-200',
  medium: 'bg-amber-50 text-amber-800 border-amber-200',
  low: 'bg-gray-50 text-gray-600 border-gray-200',
}

function isFilter(v: string | null): v is ContentFilter {
  return !!v && (FILTERS as string[]).includes(v)
}
function isIntent(v: string | null): v is Intent {
  return !!v && (INTENTS as string[]).includes(v)
}

/**
 * Content → Pages: one row per audited page with words, purpose, headings,
 * lead phrase, links in and out, issues and a priority. Filters live in the
 * URL so Overview links and bookmarks land on the same view.
 */
export default function ContentPages() {
  const [params, setParams] = useSearchParams()
  const navigate = useNavigate()
  const filter = isFilter(params.get('filter')) ? (params.get('filter') as ContentFilter) : ''
  const intent = isIntent(params.get('intent')) ? (params.get('intent') as Intent) : ''
  const postType = params.get('type') ?? ''
  const term = params.get('term') ?? ''
  const n = (['1', '2', '3'].includes(params.get('n') ?? '') ? Number(params.get('n')) : 2) as 1 | 2 | 3
  const page = Math.max(1, Number(params.get('page')) || 1)
  const [search, setSearch] = useState(params.get('search') ?? '')
  const [debounced, setDebounced] = useState(search)
  const [data, setData] = useState<ContentPagesResponse | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [reload, setReload] = useState(0)

  useEffect(() => {
    const t = setTimeout(() => setDebounced(search.trim()), 300)
    return () => clearTimeout(t)
  }, [search])

  const update = (patch: Record<string, string>) => {
    const next = new URLSearchParams(params)
    for (const [k, v] of Object.entries(patch)) {
      if (v) next.set(k, v)
      else next.delete(k)
    }
    if (!('page' in patch)) next.delete('page')
    setParams(next, { replace: true })
  }

  useEffect(() => {
    if ((params.get('search') ?? '') !== debounced) update({ search: debounced })
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [debounced])

  useEffect(() => {
    let alive = true
    setData(null)
    setError(null)
    getContentPages({
      page,
      per_page: PER_PAGE,
      filter,
      intent,
      post_type: postType || undefined,
      search: params.get('search') || undefined,
      term: term || undefined,
      n: term ? n : undefined,
    })
      .then((d) => alive && setData(d))
      .catch((e) => alive && setError(toUserApiMessage(e)))
    return () => {
      alive = false
    }
  }, [page, filter, intent, postType, term, n, params, reload])

  const hasFilters = !!(filter || intent || postType || term || params.get('search'))
  const clearAll = () => {
    setSearch('')
    setDebounced('')
    setParams(new URLSearchParams(), { replace: true })
  }

  const open = (row: ContentPageRow) => navigate(`/seo-audit/${row.post_id}?section=content`)

  const moduleOff = data?.state === 'module_off'

  return (
    <div className="space-y-4">
      <PageHeader
        title={__('Pages', 'digispot-ai')}
        description={__('Every audited page with what it needs most. Select a page to open its report.', 'digispot-ai')}
        icon={<FileText size={16} />}
      />

      <div className="flex flex-wrap items-center gap-2">
        <div className="w-full sm:w-64">
          <SearchInput value={search} onChange={setSearch} placeholder={__('Search page titles', 'digispot-ai')} />
        </div>
        <Select
          label={__('Show', 'digispot-ai')}
          value={filter}
          onChange={(v) => update({ filter: v })}
          options={[
            { value: '', label: __('All pages', 'digispot-ai') },
            ...FILTERS.filter((f) => f !== 'thin_traffic' || data?.gsc !== false).map((f) => ({ value: f, label: filterLabel(f) })),
          ]}
        />
        <Select
          label={__('Purpose', 'digispot-ai')}
          value={intent}
          onChange={(v) => update({ intent: v })}
          options={[{ value: '', label: __('Any purpose', 'digispot-ai') }, ...INTENTS.map((i) => ({ value: i, label: intentLabel(i) }))]}
        />
        <Select
          label={__('Type', 'digispot-ai')}
          value={postType}
          onChange={(v) => update({ type: v })}
          options={[{ value: '', label: __('All types', 'digispot-ai') }, ...POST_TYPES.map((pt) => ({ value: pt, label: valueLabel(pt) }))]}
        />
        {term && (
          <span className="inline-flex items-center gap-1 rounded-full border border-brand-200 bg-brand-50 px-2 py-0.5 text-xs text-brand-700">
            {sprintf(_x('Uses “%s”', '%s: a phrase', 'digispot-ai'), term)}
            <button type="button" onClick={() => update({ term: '', n: '' })} aria-label={__('Remove phrase filter', 'digispot-ai')}>
              <X size={12} />
            </button>
          </span>
        )}
        {hasFilters && (
          <button type="button" onClick={clearAll} className="text-xs font-semibold text-gray-600 hover:text-gray-900">
            {__('Clear filters', 'digispot-ai')}
          </button>
        )}
      </div>

      {filter === 'orphan' && data?.links && !data.links.ready && (
        <AppNotice variant="info" message={__('The internal link map is still being built, so pages without links in are not listed yet.', 'digispot-ai')} />
      )}

      {error ? (
        <AppNotice variant="error" title={__('Pages could not be loaded', 'digispot-ai')} message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: () => setReload((r) => r + 1) }} />
      ) : moduleOff ? (
        <Card>
          <EmptyState
            title={__('The SEO audit is switched off', 'digispot-ai')}
            description={__('Turn it on in Settings → Modules to see your pages here.', 'digispot-ai')}
            action={<Link to="/settings/modules" className="text-sm font-semibold text-brand-600">{__('Open Modules', 'digispot-ai')}</Link>}
          />
        </Card>
      ) : !data ? (
        <Card>
          <TableSkeleton rows={8} showSearch={false} columns={8} />
        </Card>
      ) : data.state === 'building' && data.items.length === 0 ? (
        <Card>
          <EmptyState
            icon={<Loader className="animate-spin text-brand-500" size={28} />}
            title={__('Analyzing your pages…', 'digispot-ai')}
            description={__('We are reading your content to find thin pages, check headings, and identify keyword intent. This can take a few minutes.', 'digispot-ai')}
          />
        </Card>
      ) : data.state === 'no_audit' && data.items.length === 0 ? (
        <Card>
          <EmptyState
            icon={<FileText size={28} />}
            title={__('Run the SEO Audit to see your pages', 'digispot-ai')}
            description={__('The audit reads every published page once. Run the SEO audit and your pages will appear here.', 'digispot-ai')}
            action={
              <Link to="/seo-audit" className="text-sm font-semibold text-brand-600">
                {__('Go to SEO Audit', 'digispot-ai')}
              </Link>
            }
          />
        </Card>
      ) : data.items.length === 0 ? (
        <Card>
          <EmptyState
            icon={<FileText size={28} />}
            title={hasFilters ? __('No page matches these filters', 'digispot-ai') : __('No audited pages yet', 'digispot-ai')}
            description={hasFilters ? undefined : __('Run the SEO audit and your pages appear here.', 'digispot-ai')}
            action={
              hasFilters ? (
                <button type="button" onClick={clearAll} className="text-sm font-semibold text-brand-600">
                  {__('Clear filters', 'digispot-ai')}
                </button>
              ) : (
                <Link to="/seo-audit" className="text-sm font-semibold text-brand-600">
                  {__('Go to SEO Audit', 'digispot-ai')}
                </Link>
              )
            }
          />
        </Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="border-b border-gray-200 bg-gray-50/60 px-4 py-2 text-2xs font-medium text-gray-500">
            {sprintf(_nx('%s page', '%s pages', data.total, '%s: number of pages', 'digispot-ai'), data.total.toLocaleString())}
          </div>

          {/* Phones: one card per page. */}
          <ul className="divide-y divide-gray-100 sm:hidden">
            {data.items.map((row) => (
              <li key={row.post_id}>
                <button type="button" onClick={() => open(row)} className="w-full px-4 py-3 text-left">
                  <div className="flex items-start justify-between gap-2">
                    <span className="text-sm font-medium text-gray-900">{row.title || __('(no title)', 'digispot-ai')}</span>
                    <PriorityBadge row={row} />
                  </div>
                  <div className="mt-1 flex flex-wrap items-center gap-2 text-2xs text-gray-500">
                    <IntentChip intent={row.intent} />
                    <span>{sprintf(_nx('%s word', '%s words', row.word_count, '%s: word count', 'digispot-ai'), row.word_count.toLocaleString())}</span>
                  </div>
                </button>
              </li>
            ))}
          </ul>

          <div className="hidden overflow-x-auto sm:block">
            <table className="min-w-full divide-y divide-gray-200 text-sm">
              <thead className="bg-gray-50/80">
                <tr className="text-left text-2xs font-semibold uppercase tracking-wider text-gray-500">
                  <th scope="col" className="px-4 py-2.5">{__('Page', 'digispot-ai')}</th>
                  <th scope="col" className="px-3 py-2.5 text-right">{__('Words', 'digispot-ai')}</th>
                  <th scope="col" className="px-3 py-2.5">
                    <div className="flex items-center gap-1">
                      {__('Purpose', 'digispot-ai')}
                      <InfoTooltip content={__('The search intent of the page (e.g. Informational, Commercial).', 'digispot-ai')} />
                    </div>
                  </th>
                  <th scope="col" className="px-3 py-2.5">{__('Headings', 'digispot-ai')}</th>
                  <th scope="col" className="px-3 py-2.5">
                    <div className="flex items-center gap-1">
                      {__('Lead phrase', 'digispot-ai')}
                      <InfoTooltip content={__('The most prominent topic or keyword phrase extracted from this page.', 'digispot-ai')} />
                    </div>
                  </th>
                  <th scope="col" className="px-3 py-2.5">
                    <div className="flex items-center justify-end gap-1">
                      <InfoTooltip content={__('Internal links pointing to this page / from this page.', 'digispot-ai')} />
                      {__('Links in / out', 'digispot-ai')}
                    </div>
                  </th>
                  <th scope="col" className="px-3 py-2.5 text-right">{__('Issues', 'digispot-ai')}</th>
                  <th scope="col" className="px-4 py-2.5">
                    <div className="flex items-center gap-1">
                      {__('Priority', 'digispot-ai')}
                      <InfoTooltip content={__('Calculated urgency based on audit issues, traffic, and content health.', 'digispot-ai')} />
                    </div>
                  </th>
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-100 bg-white">
                {data.items.map((row) => (
                  <tr key={row.post_id} onClick={() => open(row)} className="cursor-pointer hover:bg-gray-50">
                    <td className="max-w-[18rem] px-4 py-2.5">
                      <Link
                        to={`/seo-audit/${row.post_id}?section=content`}
                        onClick={(e) => e.stopPropagation()}
                        className="block truncate font-medium text-gray-900 hover:text-brand-600"
                      >
                        {row.title || __('(no title)', 'digispot-ai')}
                      </Link>
                      <span className="block truncate text-2xs text-gray-500">{row.url}</span>
                    </td>
                    <td className={`px-3 py-2.5 text-right tabular-nums ${row.is_thin ? 'font-semibold text-amber-700' : 'text-gray-700'}`}>
                      {row.word_count.toLocaleString()}
                    </td>
                    <td className="px-3 py-2.5">
                      <div className="flex items-center gap-1">
                        <IntentChip intent={row.intent} />
                        {row.intent_mismatch && (
                          <span
                            className="text-amber-600"
                            title={sprintf(_x('The focus keyword reads as %s', '%s: intent label', 'digispot-ai'), intentLabel(row.keyword_intent))}
                          >
                            <AlertTriangle size={13} />
                          </span>
                        )}
                      </div>
                    </td>
                    <td className="px-3 py-2.5 text-xs whitespace-nowrap">
                      <HeadingsCell row={row} />
                    </td>
                    <td className="max-w-[12rem] truncate px-3 py-2.5 text-xs text-gray-600">{row.top_term ?? '—'}</td>
                    <td className="px-3 py-2.5 text-right text-xs tabular-nums whitespace-nowrap">
                      {row.is_orphan ? (
                        <span className="font-semibold text-amber-700" title={__('No other page links here. Add a link from a related page so visitors and search engines can find it.', 'digispot-ai')}>0</span>
                      ) : (
                        <span className="text-gray-700">{row.inbound ?? '—'}</span>
                      )}
                      <span className="text-gray-400"> / {row.outbound ?? '—'}</span>
                    </td>
                    <td className="px-3 py-2.5 text-right text-xs tabular-nums whitespace-nowrap">
                      {row.issues.critical > 0 && <span className="font-semibold text-red-600">{row.issues.critical}</span>}
                      {row.issues.critical > 0 && row.issues.warning > 0 && <span className="text-gray-400"> · </span>}
                      {row.issues.warning > 0 && <span className="text-amber-700">{row.issues.warning}</span>}
                      {row.issues.critical + row.issues.warning === 0 && <span className="text-gray-400">0</span>}
                    </td>
                    <td className="px-4 py-2.5">
                      <PriorityBadge row={row} />
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          {data.pages > 1 && (
            <div className="flex items-center justify-between border-t border-gray-200 px-4 py-2 text-xs text-gray-600">
              <span>{sprintf(_x('Page %1$s of %2$s', '%1$s: current page, %2$s: total pages', 'digispot-ai'), data.page, data.pages)}</span>
              <div className="flex gap-1">
                <button
                  type="button"
                  disabled={data.page <= 1}
                  onClick={() => update({ page: String(data.page - 1) })}
                  className="rounded border border-gray-200 p-1 disabled:opacity-40"
                  aria-label={__('Previous page', 'digispot-ai')}
                >
                  <ChevronLeft size={14} />
                </button>
                <button
                  type="button"
                  disabled={data.page >= data.pages}
                  onClick={() => update({ page: String(data.page + 1) })}
                  className="rounded border border-gray-200 p-1 disabled:opacity-40"
                  aria-label={__('Next page', 'digispot-ai')}
                >
                  <ChevronRight size={14} />
                </button>
              </div>
            </div>
          )}
        </Card>
      )}
    </div>
  )
}

function Select({ label, value, onChange, options }: { label: string; value: string; onChange: (v: string) => void; options: AppSelectOption[] }) {
  return (
    <div className="flex items-center gap-1.5 text-2xs text-gray-500">
      <span>{label}</span>
      <AppSelect value={value} onChange={onChange} options={options} size="sm" aria-label={label} className="w-auto min-w-[9rem]" />
    </div>
  )
}

function HeadingsCell({ row }: { row: ContentPageRow }) {
  if (row.h1_count === 1 && row.skipped_levels === 0) {
    return <span className="text-emerald-700">{__('H1 ✓', 'digispot-ai')}</span>
  }
  return (
    <span className="text-amber-700">
      {row.h1_count === 0
        ? __('No H1', 'digispot-ai')
        : row.h1_count > 1
          ? sprintf(_x('%s × H1', '%s: number of H1 headings', 'digispot-ai'), row.h1_count)
          : __('H1 ✓', 'digispot-ai')}
      {row.skipped_levels > 0 && <span className="ml-1">{__('· skips a level', 'digispot-ai')}</span>}
    </span>
  )
}

function PriorityBadge({ row }: { row: ContentPageRow }) {
  return (
    <span
      title={row.priority_reasons.map(reasonLabel).join('\n')}
      className={`inline-flex items-center rounded border px-1.5 py-0.5 text-2xs font-semibold ${PRIORITY_STYLE[row.priority]}`}
    >
      {valueLabel(row.priority)}
    </span>
  )
}
