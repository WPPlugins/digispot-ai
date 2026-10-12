import { apiJson, apiSend } from './getApi';
import { __ } from '@wordpress/i18n';

/** Stored llms.txt options, as the REST route names them. */
export interface LlmsTxtSettingsPayload {
    llms_txt_enabled?: boolean;
    llms_txt_include_all_posts?: boolean;
    llms_txt_include_custom_types?: boolean;
}

export const getLlmsTxtSettings = (): Promise<LlmsTxtSettingsPayload> =>
    apiJson<LlmsTxtSettingsPayload>('/llms-txt-settings', {}, __('Could not load llms.txt settings.', 'digispot-ai'));

export const saveLlmsTxtSettings = (settings: LlmsTxtSettingsPayload): Promise<unknown> =>
    apiSend('/llms-txt-settings', settings, 'POST', __('Failed to save settings. Please try again.', 'digispot-ai'));

/** The llms.txt the site would serve now. */
export const getLlmsTxtPreview = async (): Promise<string> => {
    const data = await apiJson<{ content?: unknown }>(
        '/llms-txt-preview',
        {},
        __('Could not generate a preview. Save settings with llms.txt enabled, then try again.', 'digispot-ai'),
    );
    return typeof data.content === 'string' ? data.content : '';
};

/** Drop the cached llms.txt so the next request rebuilds it. */
export const purgeLlmsTxtCache = (): Promise<unknown> => apiSend('/llms-txt-cache', undefined, 'DELETE');
