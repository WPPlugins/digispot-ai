import { useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { MapPin } from 'lucide-react'
import { __, _x, sprintf } from '@wordpress/i18n'
import type { KeywordPlace } from '../../api/searchAiApi'
import { DEFAULT_PLACE_CAP, localiseKeywords, placeForPage, placesFor, shouldLocalise } from '../../lib/keyword-localise'

/**
 * "Localise for …" in Add keywords (Keywords and, through the UI kit, the add-on's Rankings
 * dialog), as the Spider desktop app shows it: the Local SEO places, a place picker above five
 * places, and one tick per keyword (brand searches and questions start unticked). `onChange`
 * receives the final list (each ticked keyword once per place). Without places it links to Local
 * SEO; while `places` is undefined (loading) it renders nothing and passes `base` through.
 */
export function LocalisePanel({
  base,
  places: allPlaces,
  market,
  countries,
  brandTerms,
  language,
  pageOf,
  onChange,
}: {
  base: string[]
  places: KeywordPlace[] | undefined
  /** The country tracked in: places in another country are left out (needs `countries` to read names). */
  market?: string
  countries?: Array<{ code: string; name: string }>
  brandTerms?: string[]
  language?: string
  /** Keyword → the page it came from (a suggestion's page): a branch page localises for its own place only. */
  pageOf?: Record<string, string>
  onChange: (keywords: string[]) => void
}) {
  /** Per-keyword override of the default (true = add the place). */
  const [override, setOverride] = useState<Map<string, boolean>>(new Map())
  /** Places picked in the picker (only shown above the cap); null = the first few. */
  const [pick, setPick] = useState<Set<string> | null>(null)
  const places = useMemo(() => (allPlaces === undefined ? undefined : placesFor(allPlaces, { market, countries })), [allPlaces, market, countries])
  const all = useMemo(() => (places ?? []).map((p) => p.place), [places])
  const known = useMemo(() => (places ?? []).flatMap((p) => p.known), [places])
  const needsPicker = all.length > DEFAULT_PLACE_CAP
  const selected = needsPicker ? all.filter((p) => (pick ?? new Set(all.slice(0, DEFAULT_PLACE_CAP))).has(p)) : all

  useEffect(() => setPick(null), [places])

  const isOn = (k: string) => override.get(k) ?? shouldLocalise(k, { brandTerms, language })
  const variantsOf = (k: string, on: boolean): string[] => {
    if (!on) return [k]
    const own = placeForPage(places ?? [], pageOf?.[k])
    return localiseKeywords([k], own ? [own] : selected, known)
  }
  const keywords = useMemo(() => {
    const out = new Set<string>()
    for (const k of base) for (const v of variantsOf(k, all.length > 0 && isOn(k))) out.add(v)
    return Array.from(out)
    // eslint-disable-next-line react-hooks/exhaustive-deps -- derived from these inputs only.
  }, [base, override, pick, places, brandTerms, language, pageOf])

  const key = keywords.join('\n')
  useEffect(() => {
    onChange(keywords)
    // eslint-disable-next-line react-hooks/exhaustive-deps -- fire when the list itself changes.
  }, [key])

  if (places === undefined) return null
  if (all.length === 0) {
    return (
      <p className="text-xs text-gray-500">
        <Link to="/appearance/local-seo" className="font-medium text-brand-600 hover:text-brand-700">
          {__('Add your business locations', 'digispot-ai')}
        </Link>{' '}
        {__('to localise keywords.', 'digispot-ai')}
      </p>
    )
  }
  return (
    <div className="space-y-2">
      <p className="flex items-center gap-1 text-sm font-medium text-gray-900">
        <MapPin size={14} aria-hidden />
        {sprintf(_x('Localise for %s', '%s: list of places', 'digispot-ai'), selected.join(', ') || __('no place', 'digispot-ai'))}
      </p>
      <p className="text-xs text-gray-500">
        {__('Adds the place to the keyword text (tracking stays country level). Brand and question searches are left alone, as are keywords already naming a place.', 'digispot-ai')}
      </p>
      {needsPicker && (
        <div className="flex flex-wrap gap-1.5">
          {all.map((p) => {
            const on = selected.includes(p)
            return (
              <button
                key={p}
                type="button"
                aria-pressed={on}
                onClick={() =>
                  setPick((prev) => {
                    const next = new Set(prev ?? all.slice(0, DEFAULT_PLACE_CAP))
                    if (next.has(p)) next.delete(p)
                    else next.add(p)
                    return next
                  })
                }
                className={`rounded-full border px-2 py-0.5 text-xs ${on ? 'border-brand-300 bg-brand-50 text-gray-900' : 'border-gray-200 text-gray-500'}`}
              >
                {p}
              </button>
            )
          })}
        </div>
      )}
      {base.length > 0 && (
        <div className="max-h-40 divide-y divide-gray-100 overflow-y-auto rounded-md border border-gray-200">
          {base.slice(0, 30).map((k) => {
            const on = isOn(k)
            return (
              <label key={k} className="flex cursor-pointer items-center gap-2 px-2 py-1 text-xs">
                <input
                  type="checkbox"
                  className="h-3.5 w-3.5"
                  checked={on}
                  aria-label={sprintf(_x('Localise %s', '%s: keyword', 'digispot-ai'), k)}
                  onChange={() => setOverride((prev) => new Map(prev).set(k, !on))}
                />
                <span className="min-w-0 flex-1 truncate text-gray-900">{variantsOf(k, on).join(' · ')}</span>
              </label>
            )
          })}
        </div>
      )}
    </div>
  )
}
