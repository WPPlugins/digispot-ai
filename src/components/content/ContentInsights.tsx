import { Link } from 'react-router-dom'
import { ArrowRight, CheckCircle } from 'lucide-react'
import { __, _nx, sprintf } from '@wordpress/i18n'
import type { ContentInsight } from '../../api/contentApi'

function insightText(insight: ContentInsight, thinThreshold: number): string {
  const n = insight.count
  switch (insight.id) {
    case 'thin_traffic':
      return sprintf(_nx('%s thin page already gets Google impressions — expand it first', '%s thin pages already get Google impressions — expand them first', n, '%s: number of pages', 'digispot-ai'), n.toLocaleString())
    case 'thin':
      return sprintf(_nx('%1$s page has fewer than %2$s words', '%1$s pages have fewer than %2$s words', n, '%1$s: number of pages, %2$s: word threshold', 'digispot-ai'), n.toLocaleString(), thinThreshold.toLocaleString())
    case 'orphan':
      return sprintf(_nx('%s page has no internal links pointing to it', '%s pages have no internal links pointing to them', n, '%s: number of pages', 'digispot-ai'), n.toLocaleString())
    case 'h1':
      return sprintf(_nx('%s page does not have exactly one H1 heading', '%s pages do not have exactly one H1 heading', n, '%s: number of pages', 'digispot-ai'), n.toLocaleString())
    case 'skipped':
      return sprintf(_nx('%s page skips a heading level', '%s pages skip a heading level', n, '%s: number of pages', 'digispot-ai'), n.toLocaleString())
    case 'mismatch':
      return sprintf(_nx('%s page targets a keyword with a different goal than the page', '%s pages target a keyword with a different goal than the page', n, '%s: number of pages', 'digispot-ai'), n.toLocaleString())
    case 'hard_to_read':
      return sprintf(_nx('%s page is hard to read', '%s pages are hard to read', n, '%s: number of pages', 'digispot-ai'), n.toLocaleString())
    case 'overlap':
      return sprintf(_nx('%s phrase leads on several pages with the same goal — they may compete in search', '%s phrases lead on several pages with the same goal — they may compete in search', n, '%s: number of phrases', 'digispot-ai'), n.toLocaleString())
  }
}

const DOT: Record<ContentInsight['severity'], string> = {
  high: 'bg-red-500',
  medium: 'bg-amber-400',
  low: 'bg-gray-400',
}

/** "What to fix first": ranked by the server, each row opens the filtered page list. */
export function ContentInsights({ insights, thinThreshold }: { insights: ContentInsight[]; thinThreshold: number }) {
  if (!insights.length) {
    return (
      <p className="flex items-center gap-2 text-sm text-gray-600">
        <CheckCircle size={15} className="text-emerald-600" />
        {__('Nothing stands out. Your content has no thin, orphaned or badly structured pages.', 'digispot-ai')}
      </p>
    )
  }
  return (
    <ul className="divide-y divide-gray-100">
      {insights.map((insight) => {
        const to = insight.filter ? `/seo-audit/content/pages?filter=${insight.filter}` : '/search-ai/keywords?tab=potential&source=phrases'
        return (
          <li key={insight.id} className="flex items-center gap-3 py-2">
            <span className={`h-2 w-2 shrink-0 rounded-full ${DOT[insight.severity]}`} aria-hidden />
            <span className="flex-1 text-sm text-gray-800">{insightText(insight, thinThreshold)}</span>
            <Link to={to} className="inline-flex shrink-0 items-center gap-1 text-xs font-semibold text-brand-600 hover:text-brand-700">
              {__('View', 'digispot-ai')} <ArrowRight size={12} />
            </Link>
          </li>
        )
      })}
    </ul>
  )
}
