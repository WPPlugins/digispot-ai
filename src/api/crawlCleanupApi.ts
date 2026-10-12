import { apiCall } from './getApi';

/** Mirrors Digispot_Crawl_Cleanup::DEFAULTS (PHP). */
export interface CrawlCleanupSettings {
  attachment_redirect: boolean;
  replytocom: boolean;
  strip_tracking: boolean;
  tracking_params: string[];
  feed_noindex: boolean;
  feed_links_extra: boolean;
  head_cleanup: boolean;
  rest_link: boolean;
  oembed_links: boolean;
  search_guard: boolean;
  search_max_length: number;
  search_block_emoji: boolean;
  search_block_links: boolean;
  category_base: boolean;
}

export interface CrawlCleanupState {
  module_enabled: boolean;
  /** Name of another active SEO plugin, '' when none. */
  other_seo_plugin: string;
  settings: CrawlCleanupSettings;
  counts_7d: {
    attachment: number;
    replytocom: number;
    tracking: number;
    search_blocked: number;
    total: number;
  };
  top_params: { param: string; hits: number }[];
  category_conflicts: { category: string; path: string; page_id: number }[];
  category_base_available: boolean;
  category_base_reason: string;
}

export async function getCrawlCleanup(): Promise<CrawlCleanupState> {
  return apiCall('/crawl-cleanup');
}

export async function saveCrawlCleanup(
  settings: Partial<CrawlCleanupSettings>,
): Promise<CrawlCleanupState> {
  return apiCall('/crawl-cleanup', { method: 'POST', body: JSON.stringify({ settings }) });
}
