import { apiJson, apiSend } from './getApi';

/** GET /pro/status: the Pro add-on's state on this site (Settings → Pro). */
export interface ProStatus {
  installed: boolean;
  active: boolean;
  /** Pro registered itself with this plugin (the add-on API matched). */
  registered: boolean;
  version: string;
  /** null while Pro is not active; false = active but could not register (needs an update). */
  api_ok: boolean | null;
  /** Why an active Pro stayed dormant, or ''. */
  dormant_reason?: string;
  plugins_url?: string;
  /** The user may activate plugins (Pro is uploaded under Plugins → Add New, never downloaded by this plugin). */
  can_activate: boolean;
  download_url: string;
  pro_url: string;
  /** The locked Pro tabs and cards are shown. */
  teasers: boolean;
}

export type ProActivateResult =
  | { action: 'activated' | 'already_active' }
  | { action: 'manual'; message: string; download_url: string; steps: string[] };

export const fetchProStatus = (): Promise<ProStatus> =>
  apiJson<{ data: ProStatus }>('/pro/status').then((r) => r.data);

export const activatePro = (): Promise<ProActivateResult> =>
  apiSend<{ data: ProActivateResult }>('/pro/activate').then((r) => r.data);

export const setProTeasers = (enabled: boolean): Promise<{ teasers: boolean }> =>
  apiSend<{ data: { teasers: boolean } }>('/pro/teasers', { enabled }).then((r) => r.data);
