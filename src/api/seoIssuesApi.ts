import { getAPIBase, getDefaultHeaders } from './apiConfig';

async function post(path: string, body?: unknown) {
  const res = await fetch(`${getAPIBase()}${path}`, {
    method: 'POST',
    headers: getDefaultHeaders(),
    credentials: 'same-origin',
    ...(body ? { body: JSON.stringify(body) } : {}),
  });
  if (!res.ok) {
    throw new Error(`Request failed (${res.status})`);
  }
  return res.json();
}

export const markIssueFixed = (id: number) =>
  post(`/seo-audit/issues/${id}/mark-fixed`);

export const ignoreIssue = (id: number, reason?: string) =>
  post(`/seo-audit/issues/${id}/ignore`, { reason: reason ?? '' });
