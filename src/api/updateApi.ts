import { apiJson, apiSend } from './getApi';
import { __ } from '@wordpress/i18n';

// Check if we're in development mode
const isDev = import.meta.env.DEV;
// Force dev-mode (mock data) for local testing only. MUST stay false in
// committed code — when true it mocks API writes in production.
const forceDevMode = false;

// Update PageSpeed Insights API key
export const updatePsiApiKey = async (psiApiKey: string): Promise<boolean> => {
    if (isDev || forceDevMode) {
        // Mock success in dev mode
        return new Promise((resolve) => {
            setTimeout(() => resolve(true), 500);
        });
    }

    try {
        await apiSend('/settings', { psi_api_key: psiApiKey }, 'POST', __('Failed to update PageSpeed Insights API key', 'digispot-ai'));
        return true;
    } catch (error) {
        console.error('Error updating PSI API key:', error);
        return false;
    }
};

/** GET /settings: the plugin settings bag (API keys, sitemap_configuration, …). */
export const getPluginSettings = <T = Record<string, unknown>>(): Promise<T> =>
    apiJson<T>('/settings', {}, __('Failed to load settings. Please check your connection and try again.', 'digispot-ai'));

/** POST /settings with a partial settings bag; resolves to the server's reply. */
export const savePluginSettings = (body: Record<string, unknown>): Promise<{ success?: boolean }> =>
    apiSend<{ success?: boolean }>('/settings', body, 'POST', __('Failed to save settings', 'digispot-ai'));

/** Whether WooCommerce is active (drives product sitemap options). False on any error. */
export const getWooCommerceStatus = async (): Promise<boolean> => {
    try {
        const data = await apiJson<{ is_active?: boolean }>('/woocommerce-status');
        return !!data.is_active;
    } catch (error) {
        console.error('Error checking WooCommerce status:', error);
        return false;
    }
};
