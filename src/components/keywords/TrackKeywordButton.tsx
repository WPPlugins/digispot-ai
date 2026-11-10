import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Check, Loader2, Plus } from 'lucide-react'
import { __, _x, sprintf } from '@wordpress/i18n'
import { normalizeTracked, trackKeywords, type TrackedSource } from '../../api/trackedKeywordsApi'
import { markTracked, useTrackedSet } from './useTrackedSet'

interface TrackKeywordButtonProps {
  keyword: string
  /** Page the owner wants to rank for it (page detail). */
  postId?: number
  source?: TrackedSource
  className?: string
}

/** "Save" on a keyword row; turns into a "Saved" link to Search & AI → Keywords → Your keywords. */
export function TrackKeywordButton({ keyword, postId, source = 'suggested', className = '' }: TrackKeywordButtonProps) {
  const tracked = useTrackedSet()
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const key = normalizeTracked(keyword)

  if (tracked.status !== 'ready' || key.length < 2) return null

  if (tracked.set.has(key)) {
    return (
      <Link
        to="/search-ai/keywords?tab=saved"
        className={`inline-flex items-center gap-0.5 rounded px-1.5 py-px text-2xs font-semibold text-green-700 hover:bg-green-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 ${className}`}
        title={__('Saved: see it under Keywords → Your keywords', 'digispot-ai')}
      >
        <Check size={11} aria-hidden /> {__('Saved', 'digispot-ai')}
      </Link>
    )
  }

  const onSave = async () => {
    setBusy(true)
    setError(null)
    try {
      const res = await trackKeywords([keyword], { postId, source })
      if (res.added + res.existing > 0) {
        markTracked(key)
      } else if (res.over_cap > 0) {
        setError(sprintf(_x('Your keywords already holds %s keywords, the most one site can save.', '%s: keyword limit', 'digispot-ai'), res.cap))
      }
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Could not save this keyword.', 'digispot-ai'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <button
      type="button"
      onClick={onSave}
      disabled={busy}
      title={error ?? sprintf(_x('Save “%s” to Your keywords: Search Console position, clicks and impressions over time. Free.', '%s: keyword', 'digispot-ai'), keyword)}
      aria-label={sprintf(_x('Save %s', '%s: keyword', 'digispot-ai'), keyword)}
      className={`inline-flex items-center gap-0.5 rounded border px-1.5 py-px text-2xs font-semibold disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 ${
        error ? 'border-red-200 text-red-700' : 'border-gray-200 text-gray-600 hover:border-brand-300 hover:text-brand-700'
      } ${className}`}
    >
      {busy ? <Loader2 size={11} className="animate-spin" aria-hidden /> : <Plus size={11} aria-hidden />}
      {error ? __('Retry', 'digispot-ai') : __('Save', 'digispot-ai')}
    </button>
  )
}

export default TrackKeywordButton
