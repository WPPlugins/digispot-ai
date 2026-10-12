/**
 * API Configuration
 * Provides the correct REST API base URL for all API calls
 * Supports both pretty permalinks (/wp-json/) and plain permalinks (?rest_route=)
 */

import { getDefaultHeaders, pluginRestUrl } from './apiConfig';
import { clearSharedGets, sharedGet } from './sharedGet';
import { throwApiError, type ApiErrorContext } from './apiErrors';
import { __, _x, sprintf } from '@wordpress/i18n';

const isDev = import.meta.env.DEV;
const forceDevMode = false;

const HTML_INSTEAD_OF_JSON =
    __('The server did not return the expected data. Reload this page; if it keeps happening, your login may have expired or another plugin is printing an error.', 'digispot-ai');

/** POSTs that only read (lookups) or advance the audit queue: they leave the shared status reads valid. */
const READ_ONLY_POSTS: RegExp[] = [/^\/?seo-audit\/queue\/process-batch/, /^\/?cloud\/keywords\/batch/, /^\/?cloud\/web-vitals/];

/**
 * Wrapper for fetch with WordPress authentication
 */
export const getApi = async (endpoint: string, options: RequestInit = {}): Promise<Response> => {
    const method = (options.method || 'GET').toUpperCase();
    // Plain GETs (no custom headers, body or abort signal) share the batched transport.
    if (method === 'GET' && Object.keys(options).every((k) => k === 'method')) {
        return sharedGet(endpoint);
    }
    const isWrite = method !== 'GET' && method !== 'HEAD' && !READ_ONLY_POSTS.some((re) => re.test(endpoint));
    if (isWrite) {
        clearSharedGets();
    }

    const url = pluginRestUrl(endpoint);

    try {
        return await fetch(url, {
            cache: 'no-store', // Prevent browser from aggressively caching REST API GET requests
            ...options,
            headers: {
                ...getDefaultHeaders(),
                ...options.headers,
            },
        });
    } finally {
        if (isWrite) {
            // Reads started while the write was running may hold the old state.
            clearSharedGets();
        }
    }
};

/** Parse JSON; WordPress/host HTML error pages must not surface as SyntaxError. */
export async function readResponseJson<T = unknown>(response: Response): Promise<T> {
    const text = await response.text();
    const trimmed = text.trim().replace(/^\uFEFF/, '');
    const looksJson = trimmed.startsWith('{') || trimmed.startsWith('[');
    if (!trimmed || trimmed.startsWith('<') || !looksJson) {
        throw new Error(HTML_INSTEAD_OF_JSON);
    }
    try {
        return JSON.parse(trimmed) as T;
    } catch {
        throw new Error(HTML_INSTEAD_OF_JSON);
    }
}

function wpRestErrorMessage(data: unknown): string | null {
    if (!data || typeof data !== 'object') {
        return null;
    }
    const body = data as { message?: unknown; data?: { message?: unknown } };
    if (typeof body.message === 'string' && body.message.trim()) {
        return body.message.trim();
    }
    if (typeof body.data?.message === 'string' && body.data.message.trim()) {
        return body.data.message.trim();
    }
    return null;
}

/** Message for a failed request when the server sent none: fixed text, or built from the status. */
export type ApiFallback = string | ((status: number) => string);

/**
 * Fetch a plugin REST endpoint and parse JSON (never throws Unexpected token). A failed
 * request throws the server's message, else `fallback`, else "Request failed (status)".
 */
export async function apiJson<T = unknown>(endpoint: string, options: RequestInit = {}, fallback?: ApiFallback): Promise<T> {
    const response = await getApi(endpoint, options);
    let data: T | null = null;
    try {
        data = await readResponseJson<T>(response);
    } catch (e) {
        if (response.ok || !fallback) throw e;
    }
    if (!response.ok) {
        const fb = typeof fallback === 'function' ? fallback(response.status) : fallback;
        throw new Error(wpRestErrorMessage(data) || fb || sprintf(_x('Request failed (%s)', '%s: status', 'digispot-ai'), response.status));
    }
    return data as T;
}

/**
 * Like apiJson, but a failed request throws the screen-specific message from
 * apiErrors.throwApiError (friendly status text for `context`, technical server
 * messages hidden).
 */
export async function apiCall<T = unknown>(endpoint: string, options: RequestInit = {}, context: ApiErrorContext = 'generic'): Promise<T> {
    const response = await getApi(endpoint, options);
    if (!response.ok) {
        await throwApiError(response, context);
    }
    return readResponseJson<T>(response);
}

/** Send JSON to a plugin REST endpoint (POST by default) and parse the JSON reply. */
export function apiSend<T = unknown>(endpoint: string, body?: unknown, method: 'POST' | 'PUT' | 'PATCH' | 'DELETE' = 'POST', fallback?: ApiFallback): Promise<T> {
    return apiJson<T>(endpoint, { method, body: body === undefined ? undefined : JSON.stringify(body) }, fallback);
}

/**
 * For callers that act on the HTTP status themselves (e.g. a 403 or 409 with a JSON body):
 * never throws for an HTTP error; `data` is null when the body is not JSON.
 */
export async function apiResponse<T = unknown>(endpoint: string, options: RequestInit = {}): Promise<{ ok: boolean; status: number; data: T | null }> {
    const response = await getApi(endpoint, options);
    let data: T | null = null;
    try {
        data = await readResponseJson<T>(response);
    } catch {
        data = null;
    }
    return { ok: response.ok, status: response.status, data };
}

// Get API key from WordPress
export const getApiKey = async (): Promise<string> => {
    try {
        if (isDev || forceDevMode) {
            console.log('Development mode or forced dev mode active, using mock API key');
            return 'mock-api-key-for-development';
        }

        const data = await apiJson<{ api_key?: string }>('/settings');
        return data.api_key || '';
    } catch (error) {
        console.error('Error getting API key:', error);
        throw new Error(__('API key is missing or invalid. Please enter your Digispot AI API key in Settings.', 'digispot-ai'));
    }
};