import { apiCall } from './getApi';

export type HtmlSitemapOrder = 'title' | 'date' | 'menu_order';

export interface HtmlSitemapSettings {
  post_types: string[];
  taxonomies: string[];
  order: HtmlSitemapOrder;
  show_dates: boolean;
  page_id: number;
}

export interface HtmlSitemapState {
  settings: HtmlSitemapSettings;
  /** The draft/published page holding the block, or null when none exists. */
  page: { id: number; title: string; status: string; edit_url: string; view_url: string } | null;
  post_types: { name: string; label: string }[];
  taxonomies: { name: string; label: string }[];
}

function request(path: string, init?: RequestInit): Promise<HtmlSitemapState> {
  return apiCall<HtmlSitemapState>(path, init);
}

export const getHtmlSitemap = () => request('/html-sitemap');

export const saveHtmlSitemap = (settings: Partial<Omit<HtmlSitemapSettings, 'page_id'>>) =>
  request('/html-sitemap', { method: 'POST', body: JSON.stringify({ settings }) });

export const createHtmlSitemapPage = () => request('/html-sitemap/page', { method: 'POST' });
