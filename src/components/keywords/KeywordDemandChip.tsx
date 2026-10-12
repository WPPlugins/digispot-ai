import React, { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { Activity, ArrowRight, Sparkles } from 'lucide-react'
import {
  lookupKeyword,
  normalizeKeyword,
  formatVolume,
  demandErrorMessage,
  type KeywordLookupResponse,
} from '../../api/keywordPulseApi'
import { __, _x, sprintf } from '@wordpress/i18n';

interface KeywordDemandChipProps {
  keyword: string
  /** Called with the dataset's closest keyword when the user clicks "Use". */
  onApplyClosest?: (keyword: string) => void
  className?: string
}

type State =
  | { kind: 'idle' }
  | { kind: 'loading' }
  | { kind: 'disconnected' }
  | { kind: 'error'; message: string; quota?: boolean }
  | { kind: 'ready'; res: KeywordLookupResponse }

const cache = new Map<string, KeywordLookupResponse>()

/**
 * Inline demand hint under a focus-keyword field: monthly searches for the
 * typed keyword (CPC and competition live on Keyword research), or the closest keyword the
 * dataset knows when there is no exact row. Debounced; one lookup per keyword
 * per session on top of the plugin's day-long cache.
 */
export const KeywordDemandChip: React.FC<KeywordDemandChipProps> = ({ keyword, onApplyClosest, className = '' }) => {
  const norm = normalizeKeyword(keyword)
  const [state, setState] = useState<State>({ kind: 'idle' })

  useEffect(() => {
    if (norm.length < 3) {
      setState({ kind: 'idle' })
      return
    }
    const hit = cache.get(norm)
    if (hit) {
      setState({ kind: 'ready', res: hit })
      return
    }
    let cancelled = false
    setState({ kind: 'loading' })
    const timer = setTimeout(async () => {
      try {
        const res = await lookupKeyword(norm)
        if (cancelled) return
        if (!res.connected) {
          setState({ kind: 'disconnected' })
          return
        }
        if (!res.ok && res.error !== 'NOT_FOUND') {
          setState({ kind: 'error', message: demandErrorMessage(res.error), quota: res.error === 'QUOTA_EXCEEDED' })
          return
        }
        cache.set(norm, res)
        setState({ kind: 'ready', res })
      } catch {
        if (!cancelled) setState({ kind: 'error', message: __('Keyword demand unavailable.', 'digispot-ai') })
      }
    }, 600)
    return () => {
      cancelled = true
      clearTimeout(timer)
    }
  }, [norm])

  if (state.kind === 'idle') return null

  const shell = `flex flex-wrap items-center gap-x-2 gap-y-1 text-2xs leading-tight ${className}`

  if (state.kind === 'loading') {
    return (
      <div className={shell} aria-live="polite">
        <span className="inline-flex items-center gap-1 text-gray-400">
          <Activity size={11} className="animate-pulse" /> {__('Checking demand…', 'digispot-ai')}
        </span>
      </div>
    )
  }

  if (state.kind === 'disconnected') {
    return (
      <div className={shell}>
        <Link to="/settings/cloud" className="inline-flex items-center gap-1 text-brand-600 hover:underline">
          <Sparkles size={11} /> {__('See how many people search for this — free with a Digispot account', 'digispot-ai')}
          <ArrowRight size={10} />
        </Link>
      </div>
    )
  }

  if (state.kind === 'error') {
    return (
      <div className={shell}>
        <span className={state.quota ? 'text-amber-700' : 'text-gray-400'}>{state.message}</span>
      </div>
    )
  }

  const { res } = state
  if (!res.ok || !res.data) {
    return (
      <div className={shell}>
        <span className="text-gray-400">{sprintf(_x('No demand data for this keyword in %s.', '%s: market', 'digispot-ai'), res.market || __('this market', 'digispot-ai'))}</span>
      </div>
    )
  }

  const { match, market } = res.data
  const m = match.metrics
  const closest = match.type === 'closest'

  return (
    <div className={shell} aria-live="polite">
      {closest && (
        <span className="text-gray-500">
          {__('No exact data. Closest:', 'digispot-ai')} <span className="font-semibold text-gray-800">“{m.keyword}”</span>
        </span>
      )}
      <span className="inline-flex items-center gap-1 rounded border border-gray-200 bg-gray-50 px-1.5 py-0.5 font-semibold text-gray-800 tabular-nums">
        {formatVolume(m)}<span className="font-normal text-gray-500">/mo · {market}</span>
      </span>
      {closest && onApplyClosest && (
        <button
          type="button"
          onClick={() => onApplyClosest(m.keyword)}
          className="inline-flex items-center gap-0.5 font-semibold text-brand-600 hover:underline"
        >
          {__('Use this', 'digispot-ai')} <ArrowRight size={10} />
        </button>
      )}
    </div>
  )
}

export default KeywordDemandChip
