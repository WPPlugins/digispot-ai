/** Audit issues across the site: summary, affected pages, fixed/ignored state, image alt text. */
import { apiCall, apiSend } from './getApi';
import { getNonce, pluginRestUrl } from './apiConfig';

function post(path: string, body?: unknown) {
  return apiSend(path, body);
}

export const markIssueFixed = (id: number) =>
  post(`/seo-audit/issues/${id}/mark-fixed`);

export const ignoreIssue = (id: number, reason?: string) =>
  post(`/seo-audit/issues/${id}/ignore`, { reason: reason ?? '' });

/** GET /seo-audit/issues/summary — issue rows grouped by checker (shape per caller). */
export function getIssuesSummary<T = { issues?: any[] }>(): Promise<T> {
  return apiCall<T>('/seo-audit/issues/summary', {}, 'issues');
}

/** GET /seo-audit/pages/by-issue — one page of pages with an open issue from `checkerId`. */
export function getPagesByIssue<T = { items?: any[]; total?: number }>(
  checkerId: string,
  opts: { severity?: string; page?: number; perPage?: number } = {},
): Promise<T> {
  const q = new URLSearchParams({ checker_id: checkerId, per_page: String(opts.perPage ?? 100), page: String(opts.page ?? 1) });
  if (opts.severity) q.set('severity', opts.severity);
  return apiCall<T>(`/seo-audit/pages/by-issue?${q.toString()}`, {}, 'pages');
}

/** GET /seo-audit/images-without-alt — images flagged by the images checker. */
export function getImagesWithoutAlt<T = { items?: any[] }>(): Promise<T> {
  return apiCall<T>('/seo-audit/images-without-alt', {}, 'issues');
}

/** POST /image-alt — write attachment alt text and re-queue the named pages. */
export function saveImageAlts<T = unknown>(updates: Array<{ attachment_id: number; alt: string }>, postIds: number[]): Promise<T> {
  return apiCall<T>('/image-alt', { method: 'POST', body: JSON.stringify({ updates, post_ids: postIds }) }, 'ai-fix');
}

/** Download URL for GET /seo-audit/export (CSV); nonce in the query since it's a navigation. */
export function issuesExportUrl(filter: string): string {
  const q = new URLSearchParams({ filter });
  const nonce = getNonce();
  if (nonce) q.set('_wpnonce', nonce);
  return pluginRestUrl(`/seo-audit/export?${q.toString()}`);
}
