import { useEffect, useMemo, useState } from 'react'
import {
  batchKeywordMetrics,
  normalizeKeyword,
  KEYWORD_BATCH_MAX,
  type KeywordMetrics,
} from '../../api/keywordPulseApi'

export interface KeywordVolumesState {
  /** Metrics keyed by normalised keyword; `null` = looked up, no data. Missing = not requested/failed. */
  byKeyword: Record<string, KeywordMetrics | null>
  /** False until the first response says a Digispot account is connected. */
  connected: boolean
  loading: boolean
  market: string | null
  /** Server-side error (e.g. QUOTA_EXCEEDED) for the last batch, if any. */
  error: string | null
}

/**
 * Enrich a list of keywords (GSC queries, focus keywords…) with dataset demand.
 * Batches in chunks of 20, dedupes, and stays quiet when not connected so the
 * host table renders exactly as before.
 */
export function useKeywordVolumes(keywords: string[], market?: string): KeywordVolumesState {
  const [state, setState] = useState<KeywordVolumesState>({
    byKeyword: {},
    connected: false,
    loading: false,
    market: null,
    error: null,
  })

  const key = useMemo(() => {
    const norm = Array.from(new Set(keywords.map(normalizeKeyword).filter((k) => k.length >= 3)))
    return norm.join('\n')
  }, [keywords])

  useEffect(() => {
    const list = key ? key.split('\n') : []
    if (list.length === 0) return
    let cancelled = false
    setState((s) => ({ ...s, loading: true, error: null }))
    ;(async () => {
      const merged: Record<string, KeywordMetrics | null> = {}
      let connected = false
      let resolvedMarket: string | null = null
      let error: string | null = null
      for (let i = 0; i < list.length; i += KEYWORD_BATCH_MAX) {
        const chunk = list.slice(i, i + KEYWORD_BATCH_MAX)
        try {
          const res = await batchKeywordMetrics(chunk, market)
          if (cancelled) return
          connected = res.connected
          if (!res.connected) break
          resolvedMarket = res.market ?? resolvedMarket
          for (const item of res.items) {
            merged[normalizeKeyword(item.keyword)] = item.found ? item.metrics : null
          }
          if (!res.ok) {
            error = res.error ?? 'SERVICE_UNAVAILABLE'
            break
          }
        } catch {
          error = 'SERVICE_UNAVAILABLE'
          break
        }
      }
      if (!cancelled) {
        setState({ byKeyword: merged, connected, loading: false, market: resolvedMarket, error })
      }
    })()
    return () => {
      cancelled = true
    }
  }, [key, market])

  return state
}
