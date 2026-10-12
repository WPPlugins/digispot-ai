/**
 * Builds browser-opened links to the Digispot web app with campaign tags so a
 * sign-up can be attributed to the plugin screen it came from.
 *
 * - `utm_source` is always `wp_plugin`; it is written only here.
 * - `utm_medium` is the screen the link sits on (snake_case, e.g. `cloud_page`).
 * - `utm_campaign` is the purpose (`signup`, `signin`, `connect_key`, `upgrade`, ...).
 *   It is left off when omitted, so links that never carried one keep their exact URL.
 *
 * Any query already on `path` is kept; the tags are set on top of it.
 * Only for links a person opens in a tab — never for API base URLs.
 */
export const DIGISPOT_APP_ORIGIN = 'https://app.digispot.ai';

const UTM_SOURCE = 'wp_plugin';

export function digispotAppUrl(path: string, medium: string, campaign?: string): string {
  const url = new URL(path, DIGISPOT_APP_ORIGIN);
  const params = new URLSearchParams(url.search);
  params.set('utm_source', UTM_SOURCE);
  params.set('utm_medium', medium);
  if (campaign) params.set('utm_campaign', campaign);
  url.search = params.toString();
  return url.toString();
}
