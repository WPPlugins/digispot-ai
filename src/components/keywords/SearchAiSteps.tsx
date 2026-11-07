import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { ChevronRight } from 'lucide-react'
import { __, _n, sprintf } from '@wordpress/i18n'
import { CrownIcon } from '../ui/premium-mark'
import { getSearchAiSummary, type SearchAiSummary } from '../../api/searchAiApi'

export type SearchAiStep = 'keywords' | 'rankings' | 'ai'

const PATHS: Record<SearchAiStep, string> = {
  keywords: '/search-ai/keywords',
  rankings: '/search-ai/rankings',
  ai: '/search-ai/ai-visibility',
}

function day(iso: string | null): string {
  if (!iso) return ''
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? '' : d.toLocaleDateString(undefined, { month: 'short', day: 'numeric' })
}

/**
 * Keywords → Rankings → AI Visibility: one flow, each step a link to its Search & AI tab with
 * its count. A step an add-on does not provide shows the crown and "Pro feature" instead.
 * `refreshKey` re-reads the counts after a change on the host screen.
 */
export function SearchAiSteps({ current, refreshKey = 0 }: { current: SearchAiStep; refreshKey?: number }) {
  const [s, setS] = useState<SearchAiSummary | null>(null)
  const [failed, setFailed] = useState(false)

  useEffect(() => {
    let alive = true
    getSearchAiSummary()
      .then((d) => {
        if (alive) {
          setS(d)
          setFailed(false)
        }
      })
      .catch(() => alive && setFailed(true))
    return () => {
      alive = false
    }
  }, [refreshKey])

  // After a failed read the counts are unknown: a dash, never a spinner that never ends.
  const pending = failed ? '–' : '…'
  const steps: Array<{ key: SearchAiStep; label: string; detail: string; locked: boolean; off: boolean }> = [
    {
      key: 'keywords',
      label: __('Keywords', 'digispot-ai'),
      detail: s ? sprintf(_n('%s saved', '%s saved', s.keywords, 'digispot-ai'), s.keywords.toLocaleString()) : pending,
      locked: false,
      off: false,
    },
    {
      key: 'rankings',
      label: __('Rankings', 'digispot-ai'),
      detail: s?.tracked != null ? sprintf(_n('%s tracked', '%s tracked', s.tracked, 'digispot-ai'), s.tracked.toLocaleString()) : pending,
      locked: s ? s.rankings_locked : false,
      off: !!s?.rankings_off,
    },
    {
      key: 'ai',
      label: __('AI Visibility', 'digispot-ai'),
      detail:
        s?.watched != null
          ? sprintf(_n('%s watched', '%s watched', s.watched, 'digispot-ai'), s.watched.toLocaleString()) + (s.ai_checked_at ? ` · ${sprintf(__('checked %s', 'digispot-ai'), day(s.ai_checked_at))}` : '')
          : pending,
      locked: s ? s.ai_locked : false,
      off: !!s?.ai_off,
    },
  ]

  return (
    <nav aria-label={__('Keywords, rankings and AI visibility', 'digispot-ai')} className="flex flex-wrap items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-2 py-1.5">
      {steps.map((step, i) => (
        <div key={step.key} className="flex min-w-0 items-center gap-1.5">
          {i > 0 && <ChevronRight size={14} className="shrink-0 text-gray-400" aria-hidden />}
          <Link
            to={PATHS[step.key]}
            aria-current={step.key === current ? 'step' : undefined}
            className={`flex min-w-0 items-center gap-2 rounded-md px-2.5 py-1 text-sm transition-colors hover:bg-gray-50 ${step.key === current ? 'bg-brand-50' : ''}`}
          >
            <span className={`flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-2xs font-semibold ${step.key === current ? 'bg-brand-500 text-white' : 'bg-gray-100 text-gray-600'}`}>{i + 1}</span>
            <span className="min-w-0">
              <span className="block truncate font-medium text-gray-900">{step.label}</span>
              <span className="flex items-center gap-1 truncate text-2xs text-gray-500">
                {step.off ? (
                  __('Off in Modules', 'digispot-ai')
                ) : step.locked ? (
                  <>
                    <CrownIcon size={11} className="text-amber-500" />
                    {__('Pro feature', 'digispot-ai')}
                  </>
                ) : (
                  step.detail
                )}
              </span>
            </span>
          </Link>
        </div>
      ))}
    </nav>
  )
}

export default SearchAiSteps
