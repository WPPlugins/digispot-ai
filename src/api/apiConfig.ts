/**
 * API Configuration
 * Provides the correct REST API base URL for all API calls
 * Supports both pretty permalinks (/wp-json/) and plain permalinks (?rest_route=)
 */

/**
 * Get REST API root URL from WordPress (without plugin namespace).
 * Works with pretty permalinks and plain `?rest_route=` permalinks.
 */
export const getRestRoot = (): string => {
  const restRoot = (window as any).digispotAiData?.root || '/index.php?rest_route=/';
  return restRoot.replace(/\/$/, '');
};

/**
 * Get REST API base URL for Digispot plugin endpoints
 */
export const getAPIBase = (): string => {
  const explicit = (window as unknown as { digispotAiData?: { apiBase?: string } }).digispotAiData?.apiBase;
  if (typeof explicit === 'string' && explicit.trim() !== '') {
    return explicit.replace(/\/$/, '');
  }
  return `${getRestRoot()}/digispot-ai/v1`;
};

/**
 * Build a plugin REST URL. Query strings must use `&` when the REST root is
 * already a `?rest_route=` URL (plain permalinks).
 */
export const pluginRestUrl = (endpoint: string): string => {
  if (endpoint.startsWith('http://') || endpoint.startsWith('https://')) {
    return endpoint;
  }
  const raw = endpoint.startsWith('/') ? endpoint : `/${endpoint}`;
  const qIndex = raw.indexOf('?');
  const path = qIndex >= 0 ? raw.slice(0, qIndex) : raw;
  const query = qIndex >= 0 ? raw.slice(qIndex + 1) : '';
  let url = `${getAPIBase()}${path}`;
  if (query) {
    url += (url.includes('?') ? '&' : '?') + query;
  }
  return url;
};

/**
 * WordPress core REST API base (wp/v2).
 */
export const getWpApiBase = (): string => {
  return `${getRestRoot()}/wp/v2`;
};

/**
 * Get WordPress nonce for authenticated requests
 */
export const getNonce = (): string => {
  return (window as any).digispotAiData?.nonce || ''
}

/**
 * Get default headers for API requests
 */
export const getDefaultHeaders = (): HeadersInit => {
  return {
    'Content-Type': 'application/json',
    'X-WP-Nonce': getNonce(),
  }
}
