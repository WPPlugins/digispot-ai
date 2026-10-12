import { apiResponse } from './getApi';
import { invalidateAccess } from '../hooks/useAccess';
import { _x, sprintf } from '@wordpress/i18n';

export interface AIModel {
  id: string;
  name: string;
  max_tokens: number;
  default_tokens: number;
}

export interface AIProvider {
  id: string;
  label: string;
  requires_key: boolean;
  is_digispot: boolean;
  configured: boolean;
  masked_key: string;
  models: AIModel[];
  selected_model: string;
  /** Digispot only: connected through Settings → Cloud rather than a key saved on this screen. */
  via_cloud?: boolean;
  /** A key is saved but can't be decrypted any more (site security keys changed). */
  key_unreadable?: boolean;
}

export interface DigispotUsage {
  plan: string;
  used: number;
  limit: number;
  remaining: number;
}

export interface AIProvidersState {
  providers: AIProvider[];
  selected: string;
}

interface Envelope<T> {
  ok: boolean;
  data?: T;
  message?: string;
}

async function call<T>(path: string, method: 'GET' | 'POST', body?: unknown): Promise<T> {
  const res = await apiResponse<Envelope<T>>(path, {
    method,
    credentials: 'same-origin',
    ...(body ? { body: JSON.stringify(body) } : {}),
  });
  const json: Envelope<T> = res.data ?? ({ ok: false } as Envelope<T>);
  if (!res.ok || !json.ok) throw new Error(json.message || sprintf(_x('Request failed (%s)', '%s: status', 'digispot-ai'), res.status));
  return json.data as T;
}

export const getProviders = () => call<AIProvidersState>('/ai/providers', 'GET');

export const selectProvider = (provider: string, model?: string) =>
  call<{ selected: string; model: string }>('/ai/providers/select', 'POST', { provider, model });

export const saveKey = (id: string, api_key: string) =>
  call<{ masked_key: string; configured: boolean }>(`/ai/providers/${id}/key`, 'POST', { api_key });

export const validateProvider = (id: string, model?: string, api_key?: string) =>
  call<{ valid: boolean; message?: string }>(`/ai/providers/${id}/validate`, 'POST', { model, api_key });

export const connectDigispot = (account_key: string) =>
  call<{ connected: boolean; selected?: string }>('/ai/digispot/connect', 'POST', { account_key }).then((r) => {
    invalidateAccess(); // the managed-AI key also signs the site in to Digispot AI Cloud
    return r;
  });

/** Managed AI actions used this month; null when unknown (not connected / server unreachable). */
export const getDigispotUsage = () => call<DigispotUsage | null>('/ai/digispot/usage', 'GET');
