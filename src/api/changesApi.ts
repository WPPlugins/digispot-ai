import { apiCall, apiResponse } from './getApi';
import { __ } from '@wordpress/i18n';

/** Who made a change (the REST `source` values). */
export type ChangeSource =
  | 'editor'
  | 'quick_edit'
  | 'bulk'
  | 'manual'
  | 'ai'
  | 'fix'
  | 'import'
  | 'agent'
  | 'cli'
  | 'system'
  | 'link_suggestion'
  | 'link_health';

export interface ChangeItem {
  id: number;
  batch_id: string;
  /** Applied changes in the same save / fix run (for "Undo all"). */
  batch_size: number;
  fix_id: string;
  object_type: 'post' | 'option' | 'redirect';
  object_id: number;
  object: { title: string; type: string; edit_url: string; exists: boolean };
  field: string;
  field_label: string;
  kind: 'add' | 'update' | 'delete';
  source: ChangeSource;
  /** Application-password name when an AI agent made the change. */
  agent: string;
  note: string;
  before: string | null;
  after: string | null;
  status: 'applied' | 'undone';
  user: { id: number; name: string } | null;
  created_at: string;
  undone_at: string | null;
  can_undo: boolean;
}

export interface ChangeList {
  items: ChangeItem[];
  total: number;
  pages: number;
  page: number;
}

export interface ChangeFilters {
  object_type?: 'post' | 'option' | 'redirect';
  object_id?: number;
  source?: ChangeSource | '';
  status?: 'applied' | 'undone' | '';
  page?: number;
  per_page?: number;
}

/** GET /changes — SEO change history, newest first. */
export function listChanges(filters: ChangeFilters = {}): Promise<ChangeList> {
  const params = new URLSearchParams();
  Object.entries(filters).forEach(([key, value]) => {
    if (value !== undefined && value !== '' && value !== null) params.set(key, String(value));
  });
  return apiCall<ChangeList>(`/changes?${params.toString()}`);
}

export interface UndoOutcome {
  ok: boolean;
  /** The field changed again since; the caller may retry with force. */
  conflict: boolean;
  message: string;
  undone: number[];
}

interface UndoBody {
  ok?: boolean;
  code?: string;
  message?: string;
  undone?: number[];
  conflicts?: { id: number; message: string }[];
  failed?: { id: number; message: string }[];
}

async function sendUndo(endpoint: string, force: boolean): Promise<UndoOutcome> {
  const { ok, data } = await apiResponse<UndoBody>(endpoint, { method: 'POST', body: JSON.stringify({ force }) });
  const conflicts = data?.conflicts ?? [];
  const failed = data?.failed ?? [];
  const conflict = data?.code === 'change_conflict' || conflicts.length > 0;
  const message =
    data?.message ||
    failed[0]?.message ||
    conflicts[0]?.message ||
    (ok ? '' : __('Could not undo this change. Try again.', 'digispot-ai'));
  return { ok: ok && data?.ok !== false, conflict, message, undone: data?.undone ?? [] };
}

/** POST /changes/{id}/undo */
export function undoChange(id: number, force = false): Promise<UndoOutcome> {
  return sendUndo(`/changes/${id}/undo`, force);
}

/** POST /changes/batch/{batch_id}/undo — every change of one save or fix run. */
export function undoChangeBatch(batchId: string, force = false): Promise<UndoOutcome> {
  return sendUndo(`/changes/batch/${encodeURIComponent(batchId)}/undo`, force);
}
