/**
 * Localise keywords by putting the place in the keyword text (tracking stays country level), the
 * way the Spider desktop app's Add keywords does it. Places come from Local SEO
 * (`GET /search-ai/summary` → `places`): one variant per place. A keyword that already names a
 * place is left as is, and "near me" becomes the place, never kept. Brand searches and questions
 * are not localised by default.
 */
import type { KeywordPlace } from '../api/searchAiApi'

const NEAR_ME = /\bnear\s+me\b/i
const QUESTION_START = /^(what|how|why|when|who|which|is|are|does|do|can|should)\b/i

/** Above this many places the owner picks which to localise for; the first few are on. */
export const DEFAULT_PLACE_CAP = 5

/** Places for a market: a location in another country than the market is left out (one with no recognisable country stays). */
export function placesFor(places: KeywordPlace[] | undefined, opts: { market?: string; countries?: Array<{ code: string; name: string }> } = {}): KeywordPlace[] {
  const list = places ?? []
  if (!opts.market || !opts.countries?.length) return list
  const byName = new Map(opts.countries.map((c) => [c.name.toLowerCase(), c.code.toUpperCase()]))
  return list.filter((p) => {
    const raw = p.country.trim()
    const iso = raw.length === 2 ? raw.toUpperCase() : byName.get(raw.toLowerCase())
    return !iso || iso === opts.market!.toUpperCase()
  })
}

/** Brand searches (any brand word in the keyword, spaces ignored) and English questions are not localised. */
export function shouldLocalise(keyword: string, opts: { brandTerms?: string[]; language?: string } = {}): boolean {
  const k = keyword.toLowerCase()
  const squeezed = k.replace(/\s+/g, '')
  if ((opts.brandTerms ?? []).some((b) => b && (` ${k} `.includes(` ${b} `) || (!b.includes(' ') && squeezed.includes(b))))) return false
  const english = !opts.language || opts.language.toLowerCase().startsWith('en')
  return !(english && QUESTION_START.test(keyword.trim()))
}

function escape(s: string): string {
  return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
}

export function namesPlace(keyword: string, places: string[]): boolean {
  return places.some((p) => new RegExp(`(^|[^\\p{L}\\p{N}])${escape(p)}($|[^\\p{L}\\p{N}])`, 'iu').test(keyword))
}

/** `known` widens the "already names a place" check (states) without adding variants. */
export function localiseKeywords(keywords: string[], places: string[], known: string[] = []): string[] {
  const clean = places.map((p) => p.trim()).filter(Boolean)
  const named = [...clean, ...known.map((p) => p.trim()).filter(Boolean)]
  const seen = new Set<string>()
  const out: string[] = []
  const push = (k: string) => {
    const v = k.replace(/\s+/g, ' ').trim()
    if (v && !seen.has(v.toLowerCase())) {
      seen.add(v.toLowerCase())
      out.push(v)
    }
  }
  for (const raw of keywords) {
    const k = raw.replace(/\s+/g, ' ').trim()
    if (!k) continue
    if (clean.length === 0 || namesPlace(k, named)) {
      push(k)
      continue
    }
    for (const p of clean) push(NEAR_ME.test(k) ? k.replace(NEAR_ME, p) : `${k} ${p}`)
  }
  return out
}

function samePage(a: string, b: string): boolean {
  const parse = (u: string) => {
    try {
      const x = new URL(u, 'https://relative.invalid')
      return { host: x.hostname === 'relative.invalid' ? null : x.hostname.replace(/^www\./, '').toLowerCase(), path: x.pathname.replace(/\/+$/, '').toLowerCase() }
    } catch {
      return { host: null, path: u.trim().replace(/\/+$/, '').toLowerCase() }
    }
  }
  const x = parse(a)
  const y = parse(b)
  return x.path === y.path && (!x.host || !y.host || x.host === y.host)
}

/** The place whose location page is this URL, else null: a keyword from a branch page is localised for that branch only. */
export function placeForPage(places: KeywordPlace[], url: string | null | undefined): string | null {
  if (!url) return null
  return places.find((p) => p.page && samePage(p.page, url))?.place ?? null
}
