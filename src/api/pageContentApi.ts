/**
 * One page's SEO fields: GET /meta/{type}/{id} and the canonical write,
 * POST /update-content (see AGENTS.md → Fix / apply flow). Admin app only;
 * the editor bundles use wp.apiFetch in src/editors/shared/api/.
 */
import { apiCall, getApi } from './getApi';
import { readApiErrorMessage, type ApiErrorContext } from './apiErrors';

/** A failed update-content call; `status` 422 means the page's builder can't take the change. */
export class UpdateContentError extends Error {
  status: number;
  constructor(message: string, status: number) {
    super(message);
    this.status = status;
  }
}

export interface UpdateContentPayload {
  id: number | string;
  type?: string;
  changes: Record<string, unknown>;
  /** Who made the change, for SEO change history (default: Digispot screen). */
  change_source?: 'ai' | 'quick_edit' | 'editor' | 'bulk';
  /** Shared id for one run across many pages, so it can be undone in one step. */
  change_batch?: string;
}

/** A batch id for one multi-page run (SEO change history "Undo all"). */
export function newChangeBatch(): string {
  return typeof crypto !== 'undefined' && 'randomUUID' in crypto
    ? crypto.randomUUID()
    : `run-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
}

/** Stored SEO meta for one page (shape per caller). */
export function getPageMeta<T = unknown>(postType: string, postId: number | string, context: ApiErrorContext = 'generic'): Promise<T> {
  return apiCall<T>(`/meta/${encodeURIComponent(postType || 'page')}/${postId}`, {}, context);
}

/** Apply changes to one page; resolves with the server reply (incl. `verification`). */
export async function updateContent<T = any>(payload: UpdateContentPayload, context: ApiErrorContext = 'ai-fix'): Promise<T> {
  const response = await getApi('/update-content', { method: 'POST', body: JSON.stringify(payload) });
  if (!response.ok) {
    throw new UpdateContentError(await readApiErrorMessage(response, context), response.status);
  }
  return response.json() as Promise<T>;
}
