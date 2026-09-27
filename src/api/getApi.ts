/**
 * API Configuration
 * Provides the correct REST API base URL for all API calls
 * Supports both pretty permalinks (/wp-json/) and plain permalinks (?rest_route=)
 */

import { getDefaultHeaders, pluginRestUrl } from './apiConfig';

const isDev = import.meta.env.DEV;
const forceDevMode = false;

const HTML_INSTEAD_OF_JSON =
    'The server returned a web page instead of data. Refresh the admin page and try connecting again.';

/**
 * Wrapper for fetch with WordPress authentication
 */
export const getApi = async (endpoint: string, options: RequestInit = {}): Promise<Response> => {
    const url = pluginRestUrl(endpoint);

    return fetch(url, {
        cache: 'no-store', // Prevent browser from aggressively caching REST API GET requests
        ...options,
        headers: {
            ...getDefaultHeaders(),
            ...options.headers,
        },
    });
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

/** Fetch a plugin REST endpoint and parse JSON (never throws Unexpected token). */
export async function apiJson<T = unknown>(endpoint: string, options: RequestInit = {}): Promise<T> {
    const response = await getApi(endpoint, options);
    const data = await readResponseJson<T>(response);
    if (!response.ok) {
        throw new Error(wpRestErrorMessage(data) || `Request failed (${response.status})`);
    }
    return data;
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
        throw new Error('API key is missing or invalid. Please enter your Digispot AI API key in Settings.');
    }
};