import { apiResponse } from './getApi';
import type { AccessRequirement } from './accessApi';
import { _x, sprintf } from '@wordpress/i18n';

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
  /** Access tier: '' free, 'account', or 'credits:<pool>' (see Digispot_Access). */
  requires: AccessRequirement;
  /** True while no Digispot AI account is connected — the module cannot be enabled. */
  locked: boolean;
  /** Add-on that provides the module ('' / absent = built in). */
  addon?: string;
  /** App path where the module is configured, when it has one. */
  path?: string;
}

interface Envelope<T> {
  ok: boolean;
  data?: T;
  error?: string;
  message?: string;
}

export async function fetchModules(): Promise<ModuleInfo[]> {
  const { ok, status, data } = await apiResponse<Envelope<ModuleInfo[]>>('/modules');
  const json: Envelope<ModuleInfo[]> = data ?? ({ ok: false } as Envelope<ModuleInfo[]>);
  if (!ok || !json.ok) {
    throw new Error(json.message || sprintf(_x('Failed to load modules (%s)', '%s: status', 'digispot-ai'), status));
  }
  return json.data ?? [];
}

export async function toggleModule(id: string, enabled: boolean): Promise<{ id: string; enabled: boolean }> {
  const { ok, status, data } = await apiResponse<Envelope<{ id: string; enabled: boolean }>>(`/modules/${id}/toggle`, {
    method: 'POST',
    body: JSON.stringify({ enabled }),
  });
  const json: Envelope<{ id: string; enabled: boolean }> = data ?? ({ ok: false } as Envelope<{ id: string; enabled: boolean }>);
  if (!ok || !json.ok) {
    // Surface the server's human message (e.g. dependency blockers).
    throw new Error(json.message || sprintf(_x('Failed to toggle module (%s)', '%s: status', 'digispot-ai'), status));
  }
  return json.data!;
}
