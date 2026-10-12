import { SeoMetaFields, SchemaGenerationResult } from '../types/SeoMetaPanel';
import { getAITemplate } from '../../../constants/aiPromptTemplates';
import { inferGenerationMode } from '../../../api/aiApi';
import { isNoOpSuggestion } from '../../../lib/ai-fix-checkers';
import { __ } from '@wordpress/i18n';

// Get the WordPress REST API base URL and nonce from wp global
declare const wp: any;

/** Notice callback every function below falls back to `wp.data.dispatch('core/notices')`
 * for when omitted — a builder editor's dock (no Gutenberg data stores loaded)
 * always passes bridge.notify instead. See EditorBridge.notify(). */
type NotifyFn = (kind: 'success' | 'error' | 'info', message: string) => void;

function defaultNotify(kind: 'success' | 'error' | 'info', message: string): void {
    const dispatch = typeof wp !== 'undefined' && wp.data ? wp.data.dispatch('core/notices') : null;
    if (!dispatch) return;
    const options = { type: 'snackbar', isDismissible: true };
    if (kind === 'success') dispatch.createSuccessNotice(message, options);
    else if (kind === 'error') dispatch.createErrorNotice(message, options);
    else dispatch.createNotice('info', message, options);
}

export async function fetchPageMeta(postId: number, postType: string): Promise<SeoMetaFields> {
    try {
        // Use your custom API endpoint
        const response = await wp.apiRequest({
            path: `/digispot-ai/v1/meta/${postType}/${postId}`,
            method: 'GET'
        });
        
        // Extract meta fields from custom API response
        return {
            _digispot_meta_title: response.title || '',
            _digispot_meta_description: response.description || '',
            _digispot_focus_keyword: response.focus_keyword || '',
            _digispot_canonical_url: response.canonical || '',
            // Default to index,follow when unset so the <select> shows a real
            // selection rather than falling back to its first option by accident.
            _digispot_meta_robots: response.meta_robots || 'index,follow',
            // What is actually stored ('' = none): an untouched default is not
            // saved, so the page keeps following its post type's robots setting.
            _digispot_meta_robots_stored: response.meta_robots || '',
            _digispot_schema_mode: response.schema_mode || 'site_and_page',
            // '' means no page override; the site rule or post-type default applies.
            _digispot_schema_type: response.schema_type || '',
            _digispot_local_location: Number(response.local_location || 0),
            // No stored custom JSON means the page uses the builder (or the automatic default).
            _digispot_auto_generate_schema: !!response.schema?.auto_generate || !response.schema?.page_level_schema,
            _digispot_schema_fields: response.schema_fields && typeof response.schema_fields === 'object' && !Array.isArray(response.schema_fields) ? response.schema_fields : {},
            locations: Array.isArray(response.locations) ? response.locations : [],
            fallback_title: response.fallback_title || (typeof wp !== 'undefined' && wp.data ? wp.data.select('core/editor')?.getEditedPostAttribute('title') : ''),
            fallback_description: response.fallback_description || '',
            fallback_canonical: response.fallback_canonical || '',
            _digispot_schema_markup: {
                site_level_schema: response.schema?.site_level_schema || '',
                page_level_schema: response.schema?.page_level_schema || ''
            }
        };
    } catch (error) {
        console.error('Error fetching page meta:', error);
        throw error;
    }
}

/**
 * Ask the server to AI-fill this page's schema fields for `type`.
 *
 * The server builds the JSON-LD from the model's field values rather than
 * letting the model write markup, so what comes back is always well-formed.
 * `problems` reports required fields the page content could not supply, and
 * `preserved` names fields where an existing editor value displaced the
 * model's — both are surfaced instead of being swallowed.
 */
export async function generateSchemaWithAI(
    postId: number,
    type: string
): Promise<SchemaGenerationResult> {
    const response = await wp.apiRequest({
        path: `/digispot-ai/v1/page-schema/${postId}/ai-generate`,
        method: 'POST',
        data: { type },
    });

    return {
        schema: response.schema || null,
        schema_type: response.schema_type || type,
        problems: Array.isArray(response.problems) ? response.problems : [],
        preserved: Array.isArray(response.preserved) ? response.preserved : [],
        fields: response.fields && typeof response.fields === 'object' && !Array.isArray(response.fields) ? response.fields : {},
    };
}

export async function updatePageMeta(postId: number, meta: SeoMetaFields, postType: string, notify: NotifyFn = defaultNotify): Promise<void> {
    try {
        // Validate schema markups
        const { site_level_schema } = meta._digispot_schema_markup;
        // Builder mode prints the built schema, so no custom JSON is sent.
        const builder = meta._digispot_auto_generate_schema !== false;
        const page_level_schema = builder ? '' : meta._digispot_schema_markup.page_level_schema;

        // Validate site-level schema if present
        if (site_level_schema) {
            try {
                JSON.parse(site_level_schema);
            } catch (e) {
                console.error('Invalid JSON in site-level schema markup:', e);
                notify('error', __('Site-level schema markup contains invalid JSON.', 'digispot-ai'));
                throw new Error(__('Invalid JSON in site-level schema markup', 'digispot-ai'));
            }
        }

        // Validate page-level schema if present and active
        if (page_level_schema && meta._digispot_schema_mode !== 'site_only') {
            try {
                JSON.parse(page_level_schema);
            } catch (e) {
                console.error('Invalid JSON in page-level schema markup:', e);
                notify('error', __('Page-level schema markup contains invalid JSON.', 'digispot-ai'));
                throw new Error(__('Invalid JSON in page-level schema markup', 'digispot-ai'));
            }
        }
        
        // Use your existing update_content endpoint that already handles everything correctly
        await wp.apiRequest({
            path: '/digispot-ai/v1/update-content',
            method: 'POST',
            data: {
                id: postId,
                type: postType,
                change_source: 'editor',
                changes: {
                    meta: {
                        title: meta._digispot_meta_title,
                        description: meta._digispot_meta_description,
                        focus_keyword: meta._digispot_focus_keyword,
                        canonical: meta._digispot_canonical_url,
                        ...(meta._digispot_meta_robots === 'index,follow' && !meta._digispot_meta_robots_stored
                            ? {}
                            : { meta_robots: meta._digispot_meta_robots }),
                        schema_mode: meta._digispot_schema_mode || 'site_and_page',
                        schema_type: meta._digispot_schema_type ?? '',
                        ...(meta.locations && meta.locations.length
                            ? { local_location: Number(meta._digispot_local_location || 0) }
                            : {}),
                        ...(builder ? { schema_fields: meta._digispot_schema_fields || {} } : {}),
                        schema: {
                            site_level_schema: site_level_schema,
                            page_level_schema: page_level_schema,
                            auto_generate: builder,
                        }
                    }
                }
            }
        });
        
        // The robots value now stored (or still none), for the next save.
        if (!(meta._digispot_meta_robots === 'index,follow' && !meta._digispot_meta_robots_stored)) {
            meta._digispot_meta_robots_stored = meta._digispot_meta_robots;
        }

        // Show success notification using WordPress components
        notify('success', __('SEO meta data updated successfully!', 'digispot-ai'));
    } catch (error) {
        console.error('Error updating page meta:', error);

        // Show error notification
        notify('error', __('Failed to update SEO meta data.', 'digispot-ai'));

        throw error;
    }
}

export async function generateSeoContentWithAI(
    templateId: string,
    variables: Record<string, string>,
    postId?: number,
    notify: NotifyFn = defaultNotify
): Promise<string> {
    try {
        const template = getAITemplate(templateId);
        if (!template) throw new Error(__('Template not found', 'digispot-ai'));

        const generationMode = inferGenerationMode(variables);

        const response = await wp.apiRequest({
            path: '/digispot-ai/v1/ai/execute',
            method: 'POST',
            data: {
                template_id: templateId,
                variables,
                generation_mode: generationMode,
                use_registry: true,
                response_format: template.responseFormat,
                post_id: postId || undefined,
                options: {
                    temperature: template.temperature,
                    max_tokens: template.maxTokens,
                    generation_mode: generationMode,
                },
            },
        });

        if (!response?.success) {
            throw new Error(response?.error || __('AI generation failed', 'digispot-ai'));
        }

        const data = typeof response.data === 'string' ? response.data.trim() : String(response.data || '').trim();
        if (!data) {
            throw new Error(__('AI returned an empty suggestion. Try again or check your AI provider.', 'digispot-ai'));
        }

        if (isNoOpSuggestion(variables.currentValue || '', data) && generationMode !== 'preserve_if_good') {
            throw new Error(
                __('AI returned the same value as Current. Add more page context or edit manually.', 'digispot-ai')
            );
        }

        return data;
    } catch (error: any) {
        console.error('Error generating AI content:', error);
        const message =
            (typeof error?.message === 'string' && error.message) ||
            error?.responseJSON?.error ||
            error?.responseJSON?.message ||
            __('Failed to generate content with AI.', 'digispot-ai');
        notify('error', message);
        throw error instanceof Error ? error : new Error(message);
    }
}