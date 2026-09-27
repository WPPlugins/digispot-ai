import { getAPIBase, getDefaultHeaders } from './apiConfig';

export interface ModuleInfo {
  id: string;
  name: string;
  description: string;
  category: string;
  icon: string;
  enabled: boolean;
  default_enabled: boolean;
  can_disable: boolean;
  dependencies: string[];
}

interface Envelope<T> {
  ok: boolean;
  data?: T;
  error?: string;
  message?: string;
}

export async function fetchModules(): Promise<ModuleInfo[]> {
  const res = await fetch(`${getAPIBase()}/modules`, {
    method: 'GET',
    headers: getDefaultHeaders(),
    credentials: 'same-origin',
  });
  const json: Envelope<ModuleInfo[]> = await res.json();
  if (!res.ok || !json.ok) {
    throw new Error(json.message || `Failed to load modules (${res.status})`);
  }
  return json.data ?? [];
}

export async function toggleModule(id: string, enabled: boolean): Promise<{ id: string; enabled: boolean }> {
  const res = await fetch(`${getAPIBase()}/modules/${id}/toggle`, {
    method: 'POST',
    headers: getDefaultHeaders(),
    credentials: 'same-origin',
    body: JSON.stringify({ enabled }),
  });
  const json: Envelope<{ id: string; enabled: boolean }> = await res.json();
  if (!res.ok || !json.ok) {
    // Surface the server's human message (e.g. dependency blockers).
    throw new Error(json.message || `Failed to toggle module (${res.status})`);
  }
  return json.data!;
}
