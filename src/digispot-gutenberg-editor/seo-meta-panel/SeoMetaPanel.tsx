// Get React from WordPress
declare const wp: any;
const { useState, useEffect } = wp.element;

import MetaField from './MetaField';
import { fetchPageMeta, updatePageMeta, generateSeoContentWithAI, generateSchemaWithAI } from '../api/handleMetaDetails';
import { SeoMetaFields } from '../types/SeoMetaPanel';

/**
 * Robots directives offered here. Deliberately the same vocabulary as the Classic
 * metabox (class-seo-metabox.php) so a page edited in either editor round-trips to
 * the same stored value. The server splits this on commas in custom_robots_filter(),
 * so single-directive values such as 'noarchive' are valid too.
 */
const ROBOTS_OPTIONS = [
    { value: 'index,follow', label: 'Index, Follow (Default)' },
    { value: 'noindex,follow', label: 'No Index, Follow' },
    { value: 'index,nofollow', label: 'Index, No Follow' },
    { value: 'noindex,nofollow', label: 'No Index, No Follow' },
    { value: 'noarchive', label: 'No Archive' },
    { value: 'nosnippet', label: 'No Snippet' },
    { value: 'noimageindex', label: 'No Image Index' },
];

const SCHEMA_MODE_OPTIONS = [
    { value: 'site_and_page', label: 'Combine Site & Page Schema (Recommended)' },
    { value: 'page_only', label: 'Page Schema Only (Override Site Schema)' },
    { value: 'site_only', label: 'Site Schema Only (Inherit Global Schema)' },
];

/**
 * Schema types offered per page. The "rich result" group is the set the server
 * can AI-fill (Digispot_Schema_Types::SUPPORTED); the standard group is built
 * from the post itself and has no fields to fill, so the AI button is hidden
 * for it. Keep this list in step with SUPPORTED in class-schema-types.php.
 */
const SCHEMA_TYPE_OPTIONS = [
    { value: '', label: 'Automatic (inherit site rule)' },
    { value: 'Article', label: 'Article' },
    { value: 'WebPage', label: 'WebPage' },
    { value: 'Product', label: 'Product' },
    { value: 'FAQPage', label: 'FAQPage (rich result)' },
    { value: 'HowTo', label: 'HowTo (rich result)' },
    { value: 'Recipe', label: 'Recipe (rich result)' },
    { value: 'Event', label: 'Event (rich result)' },
    { value: 'Course', label: 'Course (rich result)' },
    { value: 'Service', label: 'Service (rich result)' },
];

/** Types the server can AI-fill. Mirrors Digispot_Schema_Types::SUPPORTED. */
const AI_FILLABLE_TYPES = ['FAQPage', 'HowTo', 'Recipe', 'Event', 'Course', 'Service'];

const SCHEMA_MODE_HELP: Record<string, string> = {
    site_and_page: '\u2705 Global site schema is output together with your custom page-level schema.',
    page_only: '\u26a0\ufe0f Page schema overrides site schema. Global site schema will be omitted for this page.',
    site_only: '\u2139\ufe0f Inheriting site schema. No custom page JSON-LD will be output.',
};

/**
 * Pretty-print JSON-LD for the read-only preview. Site schema arrives as a
 * minified string, which is unreadable in a narrow sidebar; fall back to the raw
 * value if it does not parse so the user still sees what is stored.
 */
function formatSchemaPreview(raw?: string): string {
    if (!raw) {
        return 'No site-wide schema configured yet.';
    }

    try {
        return JSON.stringify(JSON.parse(raw), null, 2);
    } catch (e) {
        return raw;
    }
}

interface SeoMetaPanelProps {
    postId: number;
    suggested_fix?: {
        issueType: string;
        currentValue: string;
        suggestion: string;
    };
}

export default function SeoMetaPanel({ postId, suggested_fix }: SeoMetaPanelProps) {
    const [meta, setMeta] = useState({
        _digispot_meta_title: '',
        _digispot_meta_description: '',
        _digispot_canonical_url: '',
        _digispot_meta_robots: 'index,follow',
        _digispot_schema_mode: 'site_and_page',
        _digispot_schema_type: '',
        _digispot_auto_generate_schema: false,
        _digispot_schema_markup: {
            page_level_schema: ''
        },
    });
    const [isLoading, setIsLoading] = useState(true);
    const [isSaving, setIsSaving] = useState(false);
    const [error, setError] = useState(null);
    const [matchedField, setMatchedField] = useState(null as (keyof SeoMetaFields | null));
    const [suggestedFix, setSuggestedFix] = useState(suggested_fix ?? null as (typeof suggested_fix | null));
    const [showSaveReminder, setShowSaveReminder] = useState(false);
    const [isGenerating, setIsGenerating] = useState({} as Record<string, boolean>);
    const [isGeneratingSchema, setIsGeneratingSchema] = useState(false);
    const [schemaNotice, setSchemaNotice] = useState(null as ({ tone: 'warning' | 'error' | 'success'; text: string } | null));

    const fieldToSuggestionTypeMap: Record<string, string> = {
        _digispot_meta_title: 'meta_title',
        _digispot_meta_description: 'meta_description',
        _digispot_canonical_url: 'canonical_url',
        '_digispot_schema_markup.page_level_schema': 'schema_markup',
    };

    // Fetch meta on mount or postId change
    useEffect(() => {
        async function loadMeta() {
            setIsLoading(true);
            setError(null);
            try {
                const fetchedMeta = await fetchPageMeta(postId);
                setMeta(fetchedMeta);
                if (suggested_fix) {
                    for (const field in fetchedMeta) {
                        if (fieldToSuggestionTypeMap[field] === suggested_fix.issueType) {
                            setMatchedField(field as keyof SeoMetaFields);
                            setSuggestedFix(suggested_fix);
                            break;
                        }
                    }
                }
            } catch (e) {
                setError('Failed to load SEO meta');
            } finally {
                setIsLoading(false);
            }
        }
        loadMeta();
    }, [postId]);

    // Save meta handler
    async function handleSave() {
        setIsSaving(true);
        setError(null);
        
        try {
            await updatePageMeta(postId, meta);
            setShowSaveReminder(false);
            setIsSaving(false);
            if (suggestedFix) {
                const storage = localStorage.getItem('digispot_fixed_issues');
                const fixedMap = storage ? JSON.parse(storage) : {};
                fixedMap[`${postId}_${suggestedFix.issueType}`] = true;
                localStorage.setItem('digispot_fixed_issues', JSON.stringify(fixedMap));
            }
            setMatchedField(null);
            setSuggestedFix(null);
            if (typeof wp !== 'undefined' && wp.data && wp.data.dispatch) {
                wp.data.dispatch('core/editor').savePost();
            }
        } catch (e: any) {
            setError('Failed to save SEO meta');
            setIsSaving(false);
        }
    }

    function onApplySuggestion() {
        if (matchedField && suggestedFix) {
            // Show save reminder instead of auto-saving
            setShowSaveReminder(true);
        }
    }

    function onChangeField(field: keyof SeoMetaFields | string, value: string) {
        // Handle nested schema fields
        if (field === 'page_level_schema') {
            // For schema markup, try to format the JSON nicely
            if (value) {
                try {
                    // Try to parse and format the JSON if it's valid
                    const parsedJson = JSON.parse(value);
                    // Format with 2-space indentation
                    const formatted = JSON.stringify(parsedJson, null, 2);
                    // Only update with formatted JSON if it's different
                    if (formatted !== value) {
                        setMeta((prev: any) => ({
                            ...prev,
                            _digispot_schema_markup: {
                                ...prev._digispot_schema_markup,
                                [field]: formatted
                            }
                        }));
                        return;
                    }
                } catch (e) {
                    // It's not valid JSON yet, which is fine during editing
                    // Just store as-is
                }
            }
            
            // Update the nested field
            setMeta((prev: any) => ({
                ...prev,
                _digispot_schema_markup: {
                    ...prev._digispot_schema_markup,
                    [field]: value
                }
            }));
        } else {
            // For all other fields
            setMeta((prev: any) => ({ ...prev, [field]: value }));
        }
        
        // If there was a suggestion, show save reminder
        if (matchedField && suggestedFix) {
            setShowSaveReminder(true);
        }
    }

    /**
     * AI-fill the schema fields for the selected type and drop the built JSON-LD
     * into the editor. The server returns markup assembled by its own builders,
     * never raw model output, so what lands here is always well-formed.
     */
    const selectedSchemaType = meta._digispot_schema_type || '';

    async function handleGenerateSchema() {
        if (!selectedSchemaType) {
            return;
        }
        setIsGeneratingSchema(true);
        setSchemaNotice(null);
        try {
            const result = await generateSchemaWithAI(postId, selectedSchemaType);

            if (result.schema) {
                onChangeField('page_level_schema', JSON.stringify(result.schema, null, 2));
            }

            // A kept-fields note is additive: problems still need reporting when both apply.
            const kept = result.preserved.length
                ? ` Kept your existing ${result.preserved.join(', ')} — your edits are never overwritten.`
                : '';

            if (result.problems.length) {
                setSchemaNotice({
                    tone: 'warning',
                    text: `The page content did not supply everything this type needs: ${result.problems.join(' ')}${kept}`,
                });
            } else {
                setSchemaNotice({
                    tone: 'success',
                    text: `Schema generated. Review it below, then save.${kept}`,
                });
            }
        } catch (e: any) {
            // The server answers an unconfigured provider with 503 and a usable
            // message; show it rather than a generic failure.
            const message = e?.responseJSON?.error || e?.message || 'Schema generation failed.';
            setSchemaNotice({ tone: 'error', text: message });
        } finally {
            setIsGeneratingSchema(false);
        }
    }

    async function handleGenerateWithAI(field: string, templateId: string) {
        setIsGenerating((prev: any) => ({ ...prev, [field]: true }));
        try {
            const title = wp.data.select('core/editor').getEditedPostAttribute('title') || '';
            const content = wp.data.select('core/editor').getEditedPostAttribute('content') || '';
            const editorMeta = wp.data.select('core/editor').getEditedPostAttribute('meta') || {};

            // Clean HTML from content for the prompt
            const cleanContent = content.replace(/<[^>]*>?/gm, '').substring(0, 1000);
            const focusKeyword =
                editorMeta._digispot_focus_keyword ||
                (meta as any)._digispot_focus_keyword ||
                '';
            const currentRaw = String((meta as any)[field] || '').trim();
            const issueReason =
                templateId === 'meta-title'
                    ? currentRaw
                        ? 'improve_meta_title'
                        : 'missing_meta_title'
                    : currentRaw
                      ? 'improve_meta_description'
                      : 'missing_meta_description';

            const generatedText = await generateSeoContentWithAI(
                templateId,
                {
                    title: title,
                    content: cleanContent,
                    focusKeyword: focusKeyword || '(not set)',
                    currentValue: currentRaw || '(none)',
                    description: cleanContent,
                    issueReason,
                    recommendation: '',
                    siblingPages: 'none',
                    url: '',
                },
                postId
            );

            if (generatedText) {
                // Remove surrounding quotes if AI added them
                const cleanText = generatedText.replace(/^["']|["']$/g, '').trim();
                onChangeField(field, cleanText);

                // Show reminder to save
                setShowSaveReminder(true);

                wp.data.dispatch('core/notices').createSuccessNotice(
                    'AI generated content successfully!',
                    { type: 'snackbar', isDismissible: true }
                );
            }
        } catch (error) {
            console.error('AI generation error:', error);
            // Notice already handled by generateSeoContentWithAI
        } finally {
            setIsGenerating((prev: any) => ({ ...prev, [field]: false }));
        }
    }

    // Show a loading state while the initial meta fetch is in flight so fields
    // don't render blank and then visibly backfill.
    if (isLoading) {
        return wp.element.createElement('div', {
            style: { padding: 24, textAlign: 'center', color: '#666' }
        }, [
            wp.element.createElement('div', { key: 'loading-title', style: { marginBottom: 10 } }, 'Loading SEO meta…'),
            wp.element.createElement('div', { key: 'loading-sub', style: { fontSize: 12 } }, 'Fetching this page’s SEO data.'),
        ]);
    }

    return wp.element.createElement('div', { className: 'digispot-gutenberg-panel', style: { padding: 16 } }, [
        wp.element.createElement(MetaField, {
            key: 'meta-title',
            label: 'SEO Meta Title',
            value: meta._digispot_meta_title,
            suggestedValue: matchedField === '_digispot_meta_title' ? suggestedFix?.suggestion : undefined,
            onChange: (v: string) => onChangeField('_digispot_meta_title', v),
            onApplySuggestion: onApplySuggestion,
            onCancelSuggestion: () => {
                setMatchedField(null);
                setSuggestedFix(null);
            },
            onGenerateWithAI: () => handleGenerateWithAI('_digispot_meta_title', 'meta-title'),
            isGenerating: isGenerating['_digispot_meta_title'],
            maxChars: 60,
            placeholder: meta.fallback_title ? `Default: ${meta.fallback_title}` : 'Enter custom SEO title (defaults to post title)'
        }),
        wp.element.createElement(MetaField, {
            key: 'meta-description',
            label: 'SEO Meta Description',
            value: meta._digispot_meta_description,
            suggestedValue: matchedField === '_digispot_meta_description' ? suggestedFix?.suggestion : undefined,
            onChange: (v: string) => onChangeField('_digispot_meta_description', v),
            onApplySuggestion: onApplySuggestion,
            onCancelSuggestion: () => {
                setMatchedField(null);
                setSuggestedFix(null);
            },
            onGenerateWithAI: () => handleGenerateWithAI('_digispot_meta_description', 'meta-description'),
            isGenerating: isGenerating['_digispot_meta_description'],
            textarea: true,
            maxChars: 160,
            placeholder: meta.fallback_description ? `Default: ${meta.fallback_description}` : 'Enter custom SEO description (defaults to post excerpt)'
        }),
        wp.element.createElement(MetaField, {
            key: 'canonical-url',
            label: 'Canonical URL',
            value: meta._digispot_canonical_url,
            suggestedValue: matchedField === '_digispot_canonical_url' ? suggestedFix?.suggestion : undefined,
            onChange: (v: string) => onChangeField('_digispot_canonical_url', v),
            onApplySuggestion: onApplySuggestion,
            onCancelSuggestion: () => {
                setMatchedField(null);
                setSuggestedFix(null);
            },
            placeholder: meta.fallback_canonical ? `Default: ${meta.fallback_canonical}` : 'Enter custom canonical URL (defaults to post permalink)'
        }),
        wp.element.createElement(MetaField, {
            key: 'meta-robots',
            label: 'Search Engine Visibility',
            value: meta._digispot_meta_robots,
            onChange: (v: string) => onChangeField('_digispot_meta_robots', v),
            options: ROBOTS_OPTIONS,
            helpText: 'Controls whether search engines index this page and follow its links.'
        }),
        wp.element.createElement(MetaField, {
            key: 'schema-mode',
            label: 'Schema Markup Strategy',
            value: meta._digispot_schema_mode || 'site_and_page',
            onChange: (v: string) => onChangeField('_digispot_schema_mode', v),
            options: SCHEMA_MODE_OPTIONS,
            helpText: SCHEMA_MODE_HELP[meta._digispot_schema_mode] || SCHEMA_MODE_HELP.site_and_page
        }),

        // Read-only view of the site schema this page inherits, so "page-level" has
        // visible context. Editing it lives in Site Settings (needs manage_options).
        meta._digispot_schema_mode !== 'page_only' && wp.element.createElement('div', {
            key: 'site-schema-preview',
            style: { marginBottom: 12 }
        }, [
            wp.element.createElement('div', {
                key: 'label',
                style: { fontSize: 12, fontWeight: 600, marginBottom: 4, color: '#1e1e1e' }
            }, 'Site-Wide Schema (read-only)'),
            wp.element.createElement('pre', {
                key: 'value',
                style: {
                    margin: 0, padding: 8, maxHeight: 140, overflow: 'auto',
                    background: '#f6f7f7', border: '1px solid #dcdcde', borderRadius: 4,
                    fontSize: 11, lineHeight: 1.4, whiteSpace: 'pre-wrap', wordBreak: 'break-word',
                }
            }, formatSchemaPreview(meta._digispot_schema_markup.site_level_schema)),
            wp.element.createElement('div', {
                key: 'help',
                style: { fontSize: 11, color: '#757575', marginTop: 4 }
            }, meta._digispot_schema_markup.site_level_schema
                ? 'Applies to every page. Edit it in Digispot AI \u2192 Site Settings \u2192 Schema Markup.'
                : 'Set this up once in Digispot AI \u2192 Site Settings \u2192 Schema Markup.')
        ]),

        // Switching to a mode that ignores the page JSON keeps the value (so the
        // choice is reversible) but says so, rather than letting the field vanish
        // and leaving the user to wonder whether their markup was discarded.
        meta._digispot_schema_mode === 'site_only'
            && !!meta._digispot_schema_markup.page_level_schema
            && wp.element.createElement('div', {
                key: 'page-schema-ignored',
                style: {
                    marginBottom: 12, padding: '8px 10px', fontSize: 11, lineHeight: 1.5,
                    background: '#fcf9e8', border: '1px solid #f0e6b8', borderRadius: 4, color: '#674e00',
                }
            }, 'This page has its own schema saved, but \u201cSite Schema Only\u201d ignores it. It is kept \u2014 switch back to \u201cCombine Site & Page Schema\u201d or \u201cPage Schema Only\u201d to use it again.'),
        // Schema type + AI fill. Sits above the JSON-LD field because picking a
        // type is what decides which fields the AI looks for.
        meta._digispot_schema_mode !== 'site_only' && wp.element.createElement(MetaField, {
            key: 'schema-type',
            label: 'Schema Type',
            value: selectedSchemaType,
            onChange: (v: string) => {
                onChangeField('_digispot_schema_type', v);
                setSchemaNotice(null);
            },
            options: SCHEMA_TYPE_OPTIONS,
            helpText: selectedSchemaType
                ? (AI_FILLABLE_TYPES.indexOf(selectedSchemaType) !== -1
                    ? 'Generate below to fill this type\u2019s fields from the page content (including Elementor). FAQPage needs visible Q&A; use Service if this page has none.'
                    : 'Built from the page itself \u2014 no extra fields to fill.')
                : 'Uses the site-wide rule for this post type.'
        }),

        // Only offer generation for types with fields to fill; for Article or
        // WebPage the button would call an endpoint that refuses them.
        meta._digispot_schema_mode !== 'site_only'
            && AI_FILLABLE_TYPES.indexOf(selectedSchemaType) !== -1
            && wp.element.createElement('button', {
                key: 'schema-ai-btn',
                onClick: handleGenerateSchema,
                disabled: isGeneratingSchema,
                className: 'digispot-ai-pill-btn',
                style: { marginBottom: 10 }
            }, isGeneratingSchema ? 'Generating\u2026' : '\u2728 Generate schema with AI'),

        schemaNotice && wp.element.createElement('div', {
            key: 'schema-notice',
            style: {
                marginBottom: 12, padding: '8px 10px', fontSize: 11, lineHeight: 1.5, borderRadius: 4,
                background: schemaNotice.tone === 'success' ? '#edfaef'
                    : schemaNotice.tone === 'warning' ? '#fcf9e8' : '#fcf0f1',
                border: '1px solid ' + (schemaNotice.tone === 'success' ? '#a7e0b0'
                    : schemaNotice.tone === 'warning' ? '#f0e6b8' : '#f0b8bc'),
                color: schemaNotice.tone === 'success' ? '#00450c'
                    : schemaNotice.tone === 'warning' ? '#674e00' : '#8a1f28',
            }
        }, schemaNotice.text),

        meta._digispot_schema_mode !== 'site_only' && wp.element.createElement(MetaField, {
            key: 'page-schema-markup',
            label: 'Page-Level Schema Markup (JSON-LD)',
            value: meta._digispot_schema_markup.page_level_schema,
            suggestedValue: matchedField === '_digispot_schema_markup.page_level_schema' ? suggestedFix?.suggestion : undefined,
            onChange: (v: string) => onChangeField('page_level_schema', v),
            onApplySuggestion: onApplySuggestion,
            onCancelSuggestion: () => {
                setMatchedField(null);
                setSuggestedFix(null);
            },
            textarea: true,
            placeholder: '{\n  "@context": "https://schema.org",\n  "@type": "Article",\n  ...\n}',
            helpText: meta._digispot_schema_mode === 'page_only'
                ? 'Only this schema is output on this page.'
                : 'Added to the site-wide schema above for this page.'
        }),
        error && wp.element.createElement('div', { style: { color: 'red', marginBottom: 8 } }, error),
        wp.element.createElement('button', {
            disabled: isSaving,
            onClick: handleSave,
            className: 'digispot-save-meta-btn',
        }, isSaving ? 'Saving…' : 'Save SEO Meta'),
        // Save reminder UI shown conditionally
        showSaveReminder && wp.element.createElement('div', {
            style: {
                display: 'inline-flex',
                alignItems: 'center',
                marginLeft: 12,
                backgroundColor: '#fff4e5',
                border: '1px solid #ffa726',
                borderRadius: 4,
                padding: '4px 8px',
                color: '#bf360c',
                fontSize: 14,
                fontWeight: 'bold',
                position: 'relative',
            }
        }, [
            wp.element.createElement('div', {
                style: {
                    width: 0,
                    height: 0,
                    borderTop: '10px solid transparent',
                    borderBottom: '10px solid transparent',
                    borderRight: '10px solid #ffa726',
                    position: 'absolute',
                    left: -10,
                    top: '50%',
                    transform: 'translateY(-50%)',
                }
            }),
            'Click Here to Save Your Changes',
        ]),
    ]);
}