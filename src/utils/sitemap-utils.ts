import { getAPIBase, getDefaultHeaders } from '../api/apiConfig';

export const defaultSettings = {
    linksPerSitemap: 1000,
    includeImages: false,
    includeFeaturedImages: false,
    excludePosts: [] as Array<number | { id: string; title: string }>,
    includePosts: true,
    includePages: true,
    includeProducts: true,
    includeLocalSitemap: true,
    includeNewsSitemap: false,
    includeVideoSitemap: false,
    newsPublicationName: '',
    includeCategories: true,
    includeTags: true,
    includeProductCategories: true,
    includeProductTags: true,
};

/** Normalize exclude list from UI objects or raw IDs for the REST API. */
export function normalizeExcludePostsForSave(
    excludePosts: Array<number | { id: string; title: string }> | undefined,
): number[] {
    return (excludePosts || [])
        .map((item) => {
            if (typeof item === 'object' && item !== null && 'id' in item) {
                return parseInt(String(item.id), 10);
            }
            return parseInt(String(item), 10);
        })
        .filter((id) => !Number.isNaN(id));
}

function mapBackendConfig(backendConfig: Record<string, unknown>) {
    return {
        ...defaultSettings,
        linksPerSitemap: Number(backendConfig.links_per_sitemap) || 1000,
        includeImages: !!backendConfig.include_images,
        includeFeaturedImages: !!backendConfig.include_featured_images,
        excludePosts: (backendConfig.exclude_posts as number[]) || [],
        includePosts: backendConfig.include_posts !== undefined ? !!backendConfig.include_posts : true,
        includePages:
            backendConfig.include_pages !== undefined ? !!backendConfig.include_pages : true,
        includeProducts: !!backendConfig.include_products,
        includeLocalSitemap:
            backendConfig.include_local_sitemap !== undefined
                ? !!backendConfig.include_local_sitemap
                : true,
        includeNewsSitemap: !!backendConfig.include_news_sitemap,
        includeVideoSitemap: !!backendConfig.include_video_sitemap,
        newsPublicationName: String(backendConfig.news_publication_name || ''),
        includeCategories:
            backendConfig.include_categories !== undefined ? !!backendConfig.include_categories : true,
        includeTags: backendConfig.include_tags !== undefined ? !!backendConfig.include_tags : true,
        includeProductCategories:
            backendConfig.include_product_categories !== undefined
                ? !!backendConfig.include_product_categories
                : true,
        includeProductTags:
            backendConfig.include_product_tags !== undefined ? !!backendConfig.include_product_tags : true,
    };
}

function buildBackendPayload(settings: typeof defaultSettings) {
    return {
        sitemap_configuration: {
            links_per_sitemap: settings.linksPerSitemap,
            include_images: settings.includeImages,
            include_featured_images: settings.includeFeaturedImages,
            exclude_posts: normalizeExcludePostsForSave(settings.excludePosts),
            include_posts: settings.includePosts,
            include_pages: settings.includePages !== undefined ? settings.includePages : true,
            include_products: settings.includeProducts !== undefined ? settings.includeProducts : true,
            include_local_sitemap:
                settings.includeLocalSitemap !== undefined ? settings.includeLocalSitemap : true,
            include_news_sitemap: !!settings.includeNewsSitemap,
            include_video_sitemap: !!settings.includeVideoSitemap,
            news_publication_name: settings.newsPublicationName || '',
            include_categories: settings.includeCategories !== undefined ? settings.includeCategories : true,
            include_tags: settings.includeTags !== undefined ? settings.includeTags : true,
            include_product_categories:
                settings.includeProductCategories !== undefined ? settings.includeProductCategories : true,
            include_product_tags:
                settings.includeProductTags !== undefined ? settings.includeProductTags : true,
        },
    };
}

export const loadSettings = async (
    setSettings: (settings: typeof defaultSettings) => void,
    setOriginalSettings: (settings: typeof defaultSettings) => void,
    setIsLoading: (isLoading: boolean) => void,
) => {
    try {
        setIsLoading(true);

        const response = await fetch(`${getAPIBase()}/settings`, {
            method: 'GET',
            headers: getDefaultHeaders(),
        });

        if (response.ok) {
            const data = await response.json();

            if (data.sitemap_configuration) {
                const loadedSettings = mapBackendConfig(data.sitemap_configuration);
                setSettings(loadedSettings);
                setOriginalSettings(loadedSettings);
            }
        } else {
            console.error('Failed to load settings:', response.statusText);
        }
    } catch (error) {
        console.error('Error loading settings:', error);
    } finally {
        setIsLoading(false);
    }
};

export const handleSaveSettings = async (
    settings: typeof defaultSettings,
    setOriginalSettings: (settings: typeof defaultSettings) => void,
    setIsSaving: (isSaving: boolean) => void,
): Promise<boolean> => {
    try {
        setIsSaving(true);

        const response = await fetch(`${getAPIBase()}/settings`, {
            method: 'POST',
            headers: getDefaultHeaders(),
            body: JSON.stringify(buildBackendPayload(settings)),
        });

        if (response.ok) {
            const result = await response.json();
            if (result.success) {
                setOriginalSettings(settings);
                return true;
            }
            console.error('Save failed:', result);
            return false;
        }
        console.error('HTTP error:', response.statusText);
        return false;
    } catch (error) {
        console.error('Error saving settings:', error);
        return false;
    } finally {
        setIsSaving(false);
    }
};

export const handleResetSettings = async (
    setSettings: (settings: typeof defaultSettings) => void,
    setOriginalSettings: (settings: typeof defaultSettings) => void,
    setIsSaving: (isSaving: boolean) => void,
): Promise<boolean> => {
    try {
        setIsSaving(true);

        setSettings(defaultSettings);

        const response = await fetch(`${getAPIBase()}/settings`, {
            method: 'POST',
            headers: getDefaultHeaders(),
            body: JSON.stringify(buildBackendPayload(defaultSettings)),
        });

        if (response.ok) {
            const result = await response.json();
            if (result.success) {
                setOriginalSettings(defaultSettings);
                return true;
            }
            console.error('Reset save failed:', result);
            return false;
        }
        console.error('HTTP error during reset:', response.statusText);
        return false;
    } catch (error) {
        console.error('Error resetting settings:', error);
        return false;
    } finally {
        setIsSaving(false);
    }
};

/** Force a full Digispot XML sitemap rebuild (posts + pages + taxonomies index). */
export const handleRegenerateSitemap = async (): Promise<{
    ok: boolean;
    message: string;
    children?: Array<{ filename: string; url: string }>;
}> => {
    try {
        const response = await fetch(`${getAPIBase()}/sitemap/regenerate`, {
            method: 'POST',
            headers: getDefaultHeaders(),
            body: JSON.stringify({}),
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok || !data?.success) {
            return {
                ok: false,
                message:
                    (typeof data?.message === 'string' && data.message) ||
                    'Could not regenerate sitemap. Please try again.',
            };
        }
        return {
            ok: true,
            message: data.message || 'Sitemap regenerated successfully.',
            children: Array.isArray(data.children) ? data.children : [],
        };
    } catch (error) {
        console.error('Error regenerating sitemap:', error);
        return { ok: false, message: 'Could not regenerate sitemap. Please try again.' };
    }
};
