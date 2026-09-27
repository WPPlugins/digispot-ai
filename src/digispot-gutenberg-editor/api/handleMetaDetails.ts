import { SeoMetaFields, SchemaGenerationResult } from '../types/SeoMetaPanel';
import { getAITemplate } from '../../constants/aiPromptTemplates';
import { inferGenerationMode } from '../../api/aiApi';
import { isNoOpSuggestion } from '../../lib/ai-fix-checkers';

// Get the WordPress REST API base URL and nonce from wp global
declare const wp: any;

export async function fetchPageMeta(postId: number): Promise<SeoMetaFields> {
    try {
        // Get current post type
        const postType = wp.data.select('core/editor').getCurrentPostType();
        
        // Use your custom API endpoint
        const response = await wp.apiRequest({
            path: `/digispot-ai/v1/meta/${postType}/${postId}`,
            method: 'GET'
        });
        
        // Extract meta fields from custom API response
        return {
            _digispot_meta_title: response.title || '',
            _digispot_meta_description: response.description || '',
            _digispot_canonical_url: response.canonical || '',
            // Default to index,follow when unset so the <select> shows a real
            // selection rather than falling back to its first option by accident.
            _digispot_meta_robots: response.meta_robots || 'index,follow',
            _digispot_schema_mode: response.schema_mode || 'site_and_page',
            // '' means no page override; the site rule or post-type default applies.
            _digispot_schema_type: response.schema_type || '',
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
    };
}

export async function updatePageMeta(postId: number, meta: SeoMetaFields): Promise<void> {
    try {
        // Get current post type
        const postType = wp.data.select('core/editor').getCurrentPostType();
        
        // Validate schema markups
        const { site_level_schema, page_level_schema } = meta._digispot_schema_markup;
        
        // Validate site-level schema if present
        if (site_level_schema) {
            try {
                JSON.parse(site_level_schema);
            } catch (e) {
                console.error('Invalid JSON in site-level schema markup:', e);
                wp.data.dispatch('core/notices').createErrorNotice(
                    'Site-level schema markup contains invalid JSON.',
                    { type: 'snackbar', isDismissible: true }
                );
                throw new Error('Invalid JSON in site-level schema markup');
            }
        }
        
        // Validate page-level schema if present and active
        if (page_level_schema && meta._digispot_schema_mode !== 'site_only') {
            try {
                JSON.parse(page_level_schema);
            } catch (e) {
                console.error('Invalid JSON in page-level schema markup:', e);
                wp.data.dispatch('core/notices').createErrorNotice(
                    'Page-level schema markup contains invalid JSON.',
                    { type: 'snackbar', isDismissible: true }
                );
                throw new Error('Invalid JSON in page-level schema markup');
            }
        }
        
        // Use your existing update_content endpoint that already handles everything correctly
        await wp.apiRequest({
            path: '/digispot-ai/v1/update-content',
            method: 'POST',
            data: {
                id: postId,
                type: postType,
                changes: {
                    meta: {
                        title: meta._digispot_meta_title,
                        description: meta._digispot_meta_description,
                        canonical: meta._digispot_canonical_url,
                        meta_robots: meta._digispot_meta_robots,
                        schema_mode: meta._digispot_schema_mode || 'site_and_page',
                        schema_type: meta._digispot_schema_type ?? '',
                        schema: {
                            site_level_schema: site_level_schema,
                            page_level_schema: page_level_schema
                        }
                    }
                }
            }
        });
        
        // Show success notification using WordPress components
        wp.data.dispatch('core/notices').createSuccessNotice(
            'SEO meta data updated successfully!',
            { type: 'snackbar', isDismissible: true }
        );
    } catch (error) {
        console.error('Error updating page meta:', error);
        
        // Show error notification
        wp.data.dispatch('core/notices').createErrorNotice(
            'Failed to update SEO meta data.',
            { type: 'snackbar', isDismissible: true }
        );
        
        throw error;
    }
}

export async function generateSeoContentWithAI(
    templateId: string,
    variables: Record<string, string>,
    postId?: number
): Promise<string> {
    try {
        const template = getAITemplate(templateId);
        if (!template) throw new Error('Template not found');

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
            throw new Error(response?.error || 'AI generation failed');
        }

        const data = typeof response.data === 'string' ? response.data.trim() : String(response.data || '').trim();
        if (!data) {
            throw new Error('AI returned an empty suggestion. Try again or check your AI provider.');
        }

        if (isNoOpSuggestion(variables.currentValue || '', data) && generationMode !== 'preserve_if_good') {
            throw new Error(
                'AI returned the same value as Current. Add more page context or edit manually.'
            );
        }

        return data;
    } catch (error: any) {
        console.error('Error generating AI content:', error);
        const message =
            (typeof error?.message === 'string' && error.message) ||
            error?.responseJSON?.error ||
            error?.responseJSON?.message ||
            'Failed to generate content with AI.';
        wp.data.dispatch('core/notices').createErrorNotice(message, {
            type: 'snackbar',
            isDismissible: true,
        });
        throw error instanceof Error ? error : new Error(message);
    }
}