/**
 * AI visibility overview (GET /ai-visibility): a read-only summary of AI
 * crawler access, llms.txt, AI crawler visits/referrals and AI agent access.
 * Each part is managed on its own screen.
 */
import { apiJson } from './getApi'

export interface AiCrawlerAccess {
  id: string
  name: string
  allowed: boolean
}

export interface AiVisibility {
  site_public: boolean
  crawlers: {
    /** false: Digispot does not write robots.txt here (module off, another plugin, physical file). */
    managed: boolean
    /** Crawlers that fetch pages so AI assistants can cite them. */
    search: AiCrawlerAccess[]
    /** Crawlers that collect content for model training. */
    training: AiCrawlerAccess[]
  }
  llms_txt: { module_enabled: boolean; enabled: boolean; url: string }
  crawl_log: {
    module_enabled: boolean
    /** AI crawler requests in the last ~7 days. */
    ai_crawls: number
    /** Visits from AI assistants in the last ~7 days. */
    referrals: number
    by_platform: { platform: string; label: string; color: string; hits: number }[]
  }
  agent: { module_enabled: boolean; on: boolean; until: number }
}

export const getAiVisibility = (): Promise<AiVisibility> => apiJson<AiVisibility>('/ai-visibility')
