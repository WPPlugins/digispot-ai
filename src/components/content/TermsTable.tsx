import { useEffect, useState } from 'react'
import { filterTabClass, filterTabListClass } from '../ui/tabs'
import { Link } from 'react-router-dom'
import { AlertTriangle } from 'lucide-react'
import { __, _x, sprintf } from '@wordpress/i18n'
import { getContentTerms, type TermRow } from '../../api/contentApi'
import { SearchInput } from '../ui/search-input'
import { Skeleton } from '../ui/skeleton'
import AppNotice from '../ui/app-notice'
import { EmptyState } from '../ui/empty-state'
import { TrackKeywordButton } from '../keywords/TrackKeywordButton'

type N = 1 | 2 | 3

const N_LABEL: Record<N, string> = {
  1: __('1 word', 'digispot-ai'),
  2: __('2 words', 'digispot-ai'),
  3: __('3 words', 'digispot-ai'),
}

/** 1/2/3-word switch shared by the compact and full tables. */
function NToggle({ n, onChange }: { n: N; onChange: (n: N) => void }) {
  return (
    <div className={filterTabListClass} role="tablist" aria-label={__('Phrase length', 'digispot-ai')}>
      {([1, 2, 3] as N[]).map((v) => (
        <button
          key={v}
          type="button"
          role="tab"
          aria-selected={n === v}
          onClick={() => onChange(v)}
          className={filterTabClass(n === v)}
        >
          {N_LABEL[v]}
        </button>
      ))}
    </div>
  )
}

function Rows({ rows, n, showOverlap, trackable = false }: { rows: TermRow[]; n: N; showOverlap: boolean; trackable?: boolean }) {
  return (
    <table className="min-w-full text-sm">
      <thead>
        <tr className="border-b border-gray-200 text-left text-2xs font-semibold uppercase tracking-wider text-gray-500">
          <th scope="col" className="py-2 pr-3">{__('Phrase', 'digispot-ai')}</th>
          <th scope="col" className="py-2 px-3 text-right" title={__('Times used across your pages', 'digispot-ai')}>{__('Uses', 'digispot-ai')}</th>
          <th scope="col" className="py-2 pl-3 text-right">{__('Pages', 'digispot-ai')}</th>
        </tr>
      </thead>
      <tbody className="divide-y divide-gray-100">
        {rows.map((r) => (
          <tr key={r.term}>
            <td className="py-1.5 pr-3">
              <Link to={`/seo-audit/content/pages?term=${encodeURIComponent(r.term)}&n=${n}`} className="text-gray-800 hover:text-brand-600 hover:underline">
                {r.term}
              </Link>
              {trackable && <TrackKeywordButton keyword={r.term} source="suggested" className="ml-2" />}
              {showOverlap && r.overlap && (
                <span
                  className="ml-2 inline-flex items-center gap-1 rounded bg-amber-50 px-1.5 py-0.5 text-3xs font-semibold text-amber-800"
                  title={__('This phrase leads on several pages with the same goal. They may compete for the same search; make one the main page and link to it from the others.', 'digispot-ai')}
                >
                  <AlertTriangle size={10} /> {__('Overlap', 'digispot-ai')}
                </span>
              )}
            </td>
            <td className="py-1.5 px-3 text-right tabular-nums text-gray-600">{r.frequency.toLocaleString()}</td>
            <td className="py-1.5 pl-3 text-right tabular-nums text-gray-600">{r.pages.toLocaleString()}</td>
          </tr>
        ))}
      </tbody>
    </table>
  )
}

/**
 * Phrases used across the site. Compact: the overview's top five per length
 * (passed in, no request). Full: searchable, with the overlap flag.
 */
export function TermsTable({ full = false, initial }: { full?: boolean; initial?: Record<'1' | '2' | '3', TermRow[]> }) {
  const [n, setN] = useState<N>(2)
  const [search, setSearch] = useState('')
  const [rows, setRows] = useState<TermRow[] | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [reload, setReload] = useState(0)

  useEffect(() => {
    if (!full) return
    let alive = true
    setRows(null)
    setError(null)
    const t = setTimeout(() => {
      getContentTerms({ n, limit: 100, search: search.trim() || undefined })
        .then((d) => alive && setRows(d.items))
        .catch((e) => alive && setError(e instanceof Error ? e.message : String(e)))
    }, search ? 300 : 0)
    return () => {
      alive = false
      clearTimeout(t)
    }
  }, [full, n, search, reload])

  if (!full) {
    const list = initial?.[String(n) as '1' | '2' | '3'] ?? []
    return (
      <div className="space-y-2">
        <NToggle n={n} onChange={setN} />
        {list.length ? (
          <Rows rows={list} n={n} showOverlap={false} />
        ) : (
          <p className="text-xs text-gray-500">{__('No phrase is repeated often enough to list yet.', 'digispot-ai')}</p>
        )}
      </div>
    )
  }

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <NToggle n={n} onChange={setN} />
        <div className="w-full sm:w-64">
          <SearchInput value={search} onChange={setSearch} placeholder={__('Find a phrase', 'digispot-ai')} />
        </div>
      </div>
      {error ? (
        <AppNotice variant="error" message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: () => setReload((r) => r + 1) }} />
      ) : rows === null ? (
        <div className="space-y-2">
          {Array.from({ length: 6 }).map((_, i) => (
            <Skeleton key={i} className="h-6 w-full" />
          ))}
        </div>
      ) : rows.length === 0 ? (
        <EmptyState
          title={search ? __('No phrase matches your search', 'digispot-ai') : __('No phrases yet', 'digispot-ai')}
          description={search ? undefined : __('Phrases appear once your pages have been audited. A phrase needs at least two uses on a page to count.', 'digispot-ai')}
        />
      ) : (
        <>
          <div className="overflow-x-auto">
            <Rows rows={rows} n={n} showOverlap trackable />
          </div>
          <p className="text-2xs text-gray-500">
            {sprintf(_x('Showing the top %s phrases. Select a phrase to see the pages that use it. Common English words are left out.', '%s: number of phrases', 'digispot-ai'), rows.length.toLocaleString())}
          </p>
        </>
      )}
    </div>
  )
}
