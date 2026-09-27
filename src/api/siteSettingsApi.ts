import { getAPIBase, getDefaultHeaders } from './apiConfig';

// Check if we're in development mode
const isDev = import.meta.env.DEV;
// Force dev-mode (localStorage instead of API) for local testing only. MUST
// stay false in committed code — when true it never persists to the backend.
const forceDevMode = false;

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

// Local storage key used for persisting settings during development
const DEV_STORAGE_KEY = 'digispot-ai.site-settings';

// Save site settings
export const saveSiteSettings = async (siteData: SiteSettingsData): Promise<boolean> => {
    try {
        if (isDev || forceDevMode) {
            // Persist to localStorage for reliable dev experience
            try {
                const serialized = JSON.stringify(siteData);
                window.localStorage.setItem(DEV_STORAGE_KEY, serialized);
                console.log('Development mode: Persisted site settings to localStorage');
                // Simulate API delay
                await new Promise(resolve => setTimeout(resolve, 200));
                return true;
            } catch (e) {
                console.error('Development mode: Failed to persist site settings', e);
                return false;
            }
        }

        const response = await fetch(`${getAPIBase()}/site-settings`, {
            method: 'POST',
            headers: getDefaultHeaders(),
            body: JSON.stringify(siteData)
        });

        if (!response.ok) {
            throw new Error('Failed to save site settings');
        }

        const result = await response.json();
        return result.success;
    } catch (error) {
        console.error('Error saving site settings:', error);
        return false;
    }
};

// Get site settings
export const getSiteSettings = async (): Promise<SiteSettingsData | null> => {
    try {
        if (isDev || forceDevMode) {
            // Load from localStorage for reliable dev experience
            try {
                const raw = window.localStorage.getItem(DEV_STORAGE_KEY);
                if (raw) {
                    const parsed = JSON.parse(raw);
                    console.log('Development mode: Loaded site settings from localStorage');
                    return parsed as SiteSettingsData;
                }
            } catch (e) {
                console.warn('Development mode: Failed to read site settings from localStorage', e);
            }
            // Fallback empty structure
            return {
                site_title: '',
                site_url: '',
                meta_description: '',
                site_logo: '',
                favicon_logo: ''
            };
        }

        const response = await fetch(`${getAPIBase()}/site-settings`, {
            headers: getDefaultHeaders()
        });

        if (!response.ok) {
            throw new Error('Failed to load site settings');
        }

        const result = await response.json();
        // The server is the single source of truth. The old localStorage
        // "resilience" merge resurrected stale cached values under partial
        // server responses, making saved options visibly change after load.
        return result.success ? (result.data as SiteSettingsData) : null;
    } catch (error) {
        console.error('Error getting site settings:', error);
        return null;
    }
};