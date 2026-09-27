import { getAPIBase, getDefaultHeaders } from './apiConfig';

// Check if we're in development mode
const isDev = import.meta.env.DEV;
// Force dev-mode (mock data) for local testing only. MUST stay false in
// committed code — when true it mocks API writes in production.
const forceDevMode = false;

// Update API key
export const updateApiKey = async (apiKey: string): Promise<boolean> => {
    if (isDev || forceDevMode) {
        return mockUpdateApiKey(apiKey);
    }

    try {
        const response = await fetch(`${getAPIBase()}/settings`, {
            method: 'POST',
            headers: getDefaultHeaders(),
            body: JSON.stringify({ api_key: apiKey })
        });

        if (!response.ok) {
            throw new Error('Failed to update API key');
        }

        return true;
    } catch (error) {
        console.error('Error updating API key:', error);
        return false;
    }
};

// Update PageSpeed Insights API key
export const updatePsiApiKey = async (psiApiKey: string): Promise<boolean> => {
    if (isDev || forceDevMode) {
        // Mock success in dev mode
        return new Promise((resolve) => {
            setTimeout(() => resolve(true), 500);
        });
    }

    try {
        const response = await fetch(`${getAPIBase()}/settings`, {
            method: 'POST',
            headers: getDefaultHeaders(),
            body: JSON.stringify({ psi_api_key: psiApiKey })
        });

        if (!response.ok) {
            throw new Error('Failed to update PageSpeed Insights API key');
        }

        return true;
    } catch (error) {
        console.error('Error updating PSI API key:', error);
        return false;
    }
};