import { getAPIBase, getDefaultHeaders } from './apiConfig';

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
  const res = await fetch(`${getAPIBase()}${path}`, {
    method,
    headers: getDefaultHeaders(),
    credentials: 'same-origin',
    ...(body ? { body: JSON.stringify(body) } : {}),
  });
  const json: Envelope<T> = await res.json();
  if (!res.ok || !json.ok) throw new Error(json.message || `Request failed (${res.status})`);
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
  call<{ connected: boolean }>('/ai/digispot/connect', 'POST', { account_key });
