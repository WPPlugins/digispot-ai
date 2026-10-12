import { apiJson, apiSend } from './getApi';
import { __ } from '@wordpress/i18n';

// Interface for site settings data
interface SiteSettingsData {
    site_title: string;
    site_url: string;
    meta_description: string;
    site_logo: string;
    favicon_logo: string;
    social_media_platforms?: any; // JSON object containing all social media data
    site_level_schema?: any; // JSON object containing schema markup data
}

// Save site settings
export const saveSiteSettings = async (siteData: SiteSettingsData): Promise<boolean> => {
    try {
        const result = await apiSend<{ success?: boolean }>('/site-settings', siteData, 'POST', __('Failed to save site settings', 'digispot-ai'));
        return !!result.success;
    } catch (error) {
        console.error('Error saving site settings:', error);
        return false;
    }
};

// Get site settings
export const getSiteSettings = async (): Promise<SiteSettingsData | null> => {
    try {
        const result = await apiJson<{ success?: boolean; data?: unknown }>('/site-settings', {}, __('Failed to load site settings', 'digispot-ai'));
        // The server is the single source of truth.
        return result.success ? (result.data as SiteSettingsData) : null;
    } catch (error) {
        console.error('Error getting site settings:', error);
        return null;
    }
};

/** Save the site-wide schema source (digispot_schema_config, the live JSON-LD renderer's input). */
export const saveSiteSchemaConfig = (config: Record<string, unknown>): Promise<unknown> =>
    apiSend('/schema/site', config, 'POST', __('Failed to save schema', 'digispot-ai'));
