import { apiSend } from './getApi';

/** POST /menu-notice/dismiss: the current user has seen the "what moved" notice. */
export function dismissMenuNotice(): Promise<{ ok: boolean; show: boolean }> {
  return apiSend('/menu-notice/dismiss', {});
}
