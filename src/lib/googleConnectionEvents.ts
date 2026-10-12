import { clearSharedGets } from '../api/sharedGet';

/** Fired after Google Search Console / Analytics / GBP connect or disconnect. */
export const GOOGLE_CONNECTION_CHANGED = 'digispot-google-connection-changed';

export type GoogleConnectionService = 'gsc' | 'analytics' | 'gbp';

export type GoogleConnectionChangedDetail = {
  service: GoogleConnectionService;
  action: 'connect' | 'disconnect';
};

export function emitGoogleConnectionChanged(detail: GoogleConnectionChangedDetail): void {
  clearSharedGets();
  window.dispatchEvent(new CustomEvent(GOOGLE_CONNECTION_CHANGED, { detail }));
}

export function onGoogleConnectionChanged(
  handler: (detail: GoogleConnectionChangedDetail) => void,
): () => void {
  const listener = (event: Event) => {
    const detail = (event as CustomEvent<GoogleConnectionChangedDetail>).detail;
    if (detail?.service && detail?.action) {
      handler(detail);
    }
  };
  window.addEventListener(GOOGLE_CONNECTION_CHANGED, listener);
  return () => window.removeEventListener(GOOGLE_CONNECTION_CHANGED, listener);
}
