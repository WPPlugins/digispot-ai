import { getAPIBase, getDefaultHeaders } from './apiConfig';

export interface IndexNowConfig {
  enabled: boolean;
  key: string;
  key_file_url: string;
}

export interface IndexNowSubmitResult {
  status: string;
  message: string;
  submitted: number;
  host: string;
  http_code: number | null;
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

export const getIndexNowConfig = (): Promise<IndexNowConfig> =>
  apiFetch('/indexnow');

export const saveIndexNowConfig = (enabled: boolean): Promise<IndexNowConfig> =>
  apiFetch('/indexnow', {
    method: 'POST',
    body: JSON.stringify({ enabled }),
  });

export const submitIndexNowUrls = (
  urls: string[],
  dryRun = false
): Promise<IndexNowSubmitResult> =>
  apiFetch('/indexnow/submit', {
    method: 'POST',
    body: JSON.stringify({ urls, dry_run: dryRun }),
  });
