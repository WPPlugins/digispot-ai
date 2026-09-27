import { getAPIBase, getDefaultHeaders, getNonce } from './apiConfig';

export interface Monitor404Stats {
  total_urls: number;
  total_hits: number;
  redirected: number;
  needs_review: number;
  bot_probes: number;
}

export interface Monitor404Entry {
  id: number;
  url: string;
  referrer: string | null;
  user_agent: string | null;
  hits: number;
  redirected: number;
  first_seen: string;
  last_seen: string;
  category: 'content' | 'bot_probe' | 'protocol';
  badge_label: string;
  recommendation: string;
  is_bot: boolean;
}

export interface Monitor404ListResponse {
  items: Monitor404Entry[];
  total: number;
  page: number;
  per_page: number;
}

const apiFetch = async (path: string, options: RequestInit = {}) => {
  const response = await fetch(`${getAPIBase()}${path}`, {
    ...options,
    headers: {
      ...getDefaultHeaders(),
      ...(options.headers || {}),
    },
  });
  if (!response.ok) {
    const err = await response.json().catch(() => ({}));
    throw new Error(err.message || response.statusText);
  }
  return response.json();
};

export const get404Stats = (): Promise<Monitor404Stats> =>
  apiFetch('/404-monitor/stats');

export const get404Logs = (
  page = 1,
  perPage = 25,
  includeRedirected = false,
  filter: 'all' | 'needs_review' | 'bots' = 'needs_review'
): Promise<Monitor404ListResponse> => {
  const params = new URLSearchParams({
    page: String(page),
    per_page: String(perPage),
    include_redirected: includeRedirected ? '1' : '0',
    filter,
  });
  return apiFetch(`/404-monitor?${params}`);
};

export const delete404Log = (id: number): Promise<{ success: boolean }> =>
  apiFetch(`/404-monitor/${id}`, { method: 'DELETE' });

export const clearBotLogs = (): Promise<{ success: boolean; deleted: number }> =>
  apiFetch('/404-monitor/clear-bots', { method: 'POST' });

export const createRedirectFrom404 = (
  id: number,
  newUrl: string,
  redirectType = 301
): Promise<{ success: boolean; source: string }> =>
  apiFetch(`/404-monitor/${id}/redirect`, {
    method: 'POST',
    body: JSON.stringify({ new_url: newUrl, redirect_type: redirectType }),
  });

