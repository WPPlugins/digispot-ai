/**
 * Counts for the Keywords → Rankings → AI visibility step bar (GET /search-ai/summary).
 * Free fills `keywords`; an add-on fills the rest through `digispot_search_ai_summary`.
 */
import { apiCall } from './getApi'

export interface SearchAiSummary {
  keywords: number
  /** Keywords with live rank checks; null when no add-on provides rankings. */
  tracked: number | null
  /** Keywords watched in AI answers; null when no add-on provides them. */
  watched: number | null
  ai_checked_at: string | null
  rankings_locked: boolean
  ai_locked: boolean
  /** 1.0.3: the add-on is active but the module is off in Modules (absent on older servers). */
  rankings_off?: boolean
  ai_off?: boolean
  /** 1.0.3: Local SEO places Add keywords can localise for (absent on older servers). */
  places?: KeywordPlace[]
  /** 1.0.3: the site's brand words (normalised), left alone when localising. */
  brand_terms?: string[]
}

export interface KeywordPlace {
  /** City, else state, as written in Local SEO. */
  place: string
  country: string
  /** Every place word a keyword may already name (city, state). */
  known: string[]
  /** The location's own page, when only one location sits in that place. */
  page: string | null
}

export function getSearchAiSummary() {
  return apiCall<SearchAiSummary>('/search-ai/summary')
}
