// Get React from WordPress
declare const wp: any;
const { useState, useEffect } = wp.element;

import MetaField from './MetaField';
import SchemaBuilder from './SchemaBuilder';
import { __, _x, sprintf } from '@wordpress/i18n';
import { fetchPageMeta, updatePageMeta, generateSeoContentWithAI, generateSchemaWithAI } from '../api/handleMetaDetails';
import { SeoMetaFields } from '../types/SeoMetaPanel';
import { draftStore } from '../live-score/draftStore';
import type { EditorBridge } from '../EditorBridge';

/**
 * Robots directives offered here. Deliberately the same vocabulary as the Classic
 * metabox (class-seo-metabox.php) so a page edited in either editor round-trips to
 * the same stored value. The server splits this on commas in custom_robots_filter(),
 * so single-directive values such as 'noarchive' are valid too.
 */
const ROBOTS_OPTIONS = [
    { value: 'index,follow', label: __('Index, Follow (Default)', 'digispot-ai') },
    { value: 'noindex,follow', label: __('No Index, Follow', 'digispot-ai') },
    { value: 'index,nofollow', label: __('Index, No Follow', 'digispot-ai') },
    { value: 'noindex,nofollow', label: __('No Index, No Follow', 'digispot-ai') },
    { value: 'noarchive', label: __('No Archive', 'digispot-ai') },
    { value: 'nosnippet', label: __('No Snippet', 'digispot-ai') },
    { value: 'noimageindex', label: __('No Image Index', 'digispot-ai') },
];

const SCHEMA_MODE_OPTIONS = [
    { value: 'site_and_page', label: __('Combine Site & Page Schema (Recommended)', 'digispot-ai') },
    { value: 'page_only', label: __('Page Schema Only (Override Site Schema)', 'digispot-ai') },
    { value: 'site_only', label: __('Site Schema Only (Inherit Global Schema)', 'digispot-ai') },
];

const SCHEMA_MODE_HELP: Record<string, string> = {
    site_and_page: __('✅ Global site schema is output together with your custom page-level schema.', 'digispot-ai'),
    page_only: __('⚠️ Page schema overrides site schema. Global site schema will be omitted for this page.', 'digispot-ai'),
    site_only: '\u2139\ufe0f Inheriting site schema. No custom page JSON-LD will be output.',
};

/**
 * Pretty-print JSON-LD for the read-only preview. Site schema arrives as a
 * minified string, which is unreadable in a narrow sidebar; fall back to the raw
 * value if it does not parse so the user still sees what is stored.
 */
function formatSchemaPreview(raw?: string): string {
    if (!raw) {
        return __('No site-wide schema configured yet.', 'digispot-ai');
    }

    try {
        return JSON.stringify(JSON.parse(raw), null, 2);
    } catch (e) {
        return raw;
    }
}

/**
 * These fields are not registered post meta, so the editor's own save never
 * sends them. Unsaved edits are tracked here, outside the component, because
 * switching tabs or closing the sidebar unmounts the panel while the editor's
 * Save/Update must still save them.
 */
const unsaved = {
    postId: 0,
    /** JSON of the values last loaded from / written to the server; '' until loaded. */
    saved: '',
    /** The values as currently edited. */
    meta: null as SeoMetaFields | null,
    panelSaving: false,
    watching: false,
};

/**
 * A field was written to the server outside the panel (an accepted AI fix):
 * record it as both saved and edited, so the save-with-the-post watcher
 * doesn't send the older value back over it.
 */
export function noteMetaFieldSaved(postId: number, key: string, value: unknown): void {
    if (unsaved.postId !== postId) return;
    if (unsaved.meta) unsaved.meta = { ...unsaved.meta, [key]: value } as SeoMetaFields;
    if (unsaved.saved) unsaved.saved = JSON.stringify({ ...JSON.parse(unsaved.saved), [key]: value });
}

function hasUnsavedMeta(): boolean {
    return unsaved.saved !== '' && unsaved.meta !== null && JSON.stringify(unsaved.meta) !== unsaved.saved;
}

/** Fields the user changed relative to the last saved values. */
function changedFields(): Partial<SeoMetaFields> {
    if (!hasUnsavedMeta()) return {};
    const saved = JSON.parse(unsaved.saved);
    const edited = unsaved.meta as unknown as Record<string, unknown>;
    return Object.fromEntries(Object.keys(edited).filter((k) => JSON.stringify(edited[k]) !== JSON.stringify(saved[k])).map((k) => [k, edited[k]]));
}

function watchEditorSave(postId: number, bridge: EditorBridge): void {
    if (unsaved.watching) return;
    unsaved.watching = true;

    bridge.onSaved(() => {
        if (unsaved.panelSaving || unsaved.postId !== postId || !hasUnsavedMeta()) return;
        const current = unsaved.meta as SeoMetaFields;
        updatePageMeta(postId, current, bridge.postType, (kind, message) => {
            if (kind === 'error') bridge.notify(kind, message);
        })
            .then(() => {
                unsaved.saved = JSON.stringify(current);
            })
            .catch(() => { /* updatePageMeta already reported it */ });
    });

    window.addEventListener('beforeunload', (e: BeforeUnloadEvent) => {
        if (!hasUnsavedMeta()) return;
        e.preventDefault();
        e.returnValue = '';
    });
}

interface SeoMetaPanelProps {
    postId: number;
    bridge: EditorBridge;
    suggested_fix?: {
        issueType: string;
        currentValue: string;
        suggestion: string;
    };
}

export default function SeoMetaPanel({ postId, bridge, suggested_fix }: SeoMetaPanelProps) {
    const [meta, setMeta] = useState({
        _digispot_meta_title: '',
        _digispot_meta_description: '',
        _digispot_focus_keyword: '',
        _digispot_canonical_url: '',
        _digispot_meta_robots: 'index,follow',
        _digispot_schema_mode: 'site_and_page',
        _digispot_schema_type: '',
        _digispot_auto_generate_schema: true,
        _digispot_schema_fields: {} as Record<string, unknown>,
        _digispot_local_location: 0,
        locations: [] as Array<{ id: number; name: string; site: boolean }>,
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

    useEffect(() => watchEditorSave(postId, bridge), [postId, bridge]);
    useEffect(() => {
        if (!isLoading && unsaved.postId === postId) unsaved.meta = meta;
    }, [meta, isLoading, postId]);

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
                const fetchedMeta = await fetchPageMeta(postId, bridge.postType);
                // Edits left unsaved when the panel last unmounted come back on
                // top of the fresh values (only the fields the user changed).
                const pending = unsaved.postId === postId ? changedFields() : {};
                const shown = { ...fetchedMeta, ...pending };
                unsaved.postId = postId;
                unsaved.saved = JSON.stringify(fetchedMeta);
                unsaved.meta = shown;
                setMeta(shown);
                // Seed the live-score draft store so the first preview (before
                // any edit) matches what the panel shows.
                draftStore.set('seoMeta', shown);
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
                setError(__('Failed to load SEO meta', 'digispot-ai'));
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
        unsaved.panelSaving = true;

        try {
            await updatePageMeta(postId, meta, bridge.postType, bridge.notify);
            unsaved.saved = JSON.stringify(meta);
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
            bridge.savePost?.();
        } catch (e: any) {
            setError(__('Failed to save SEO meta', 'digispot-ai'));
            setIsSaving(false);
        } finally {
            unsaved.panelSaving = false;
        }
    }

    function onApplySuggestion() {
        if (matchedField && suggestedFix) {
            // Show save reminder instead of auto-saving
            setShowSaveReminder(true);
        }
    }

    function onChangeField(field: keyof SeoMetaFields | string, value: unknown) {
        // Handle nested schema fields
        if (field === 'page_level_schema' && typeof value === 'string') {
            // For schema markup, try to format the JSON nicely
            if (value) {
                try {
                    // Try to parse and format the JSON if it's valid
                    const parsedJson = JSON.parse(value);
                    // Format with 2-space indentation
                    const formatted = JSON.stringify(parsedJson, null, 2);
                    // Only update with formatted JSON if it's different
                    if (formatted !== value) {
                        setMeta((prev: any) => {
                            const next = { ...prev, _digispot_schema_markup: { ...prev._digispot_schema_markup, [field]: formatted } };
                            draftStore.set('seoMeta', next); // live score: draft schema JSON
                            return next;
                        });
                        return;
                    }
                } catch (e) {
                    // It's not valid JSON yet, which is fine during editing
                    // Just store as-is
                }
            }

            // Update the nested field
            setMeta((prev: any) => {
                const next = { ...prev, _digispot_schema_markup: { ...prev._digispot_schema_markup, [field]: value } };
                draftStore.set('seoMeta', next); // live score: draft schema JSON
                return next;
            });
        } else {
            // For all other fields
            setMeta((prev: any) => {
                const next = { ...prev, [field]: value };
                draftStore.set('seoMeta', next); // live score: draft title/description/focus keyword/canonical/robots/schema mode+type
                return next;
            });
        }

        // If there was a suggestion, show save reminder
        if (matchedField && suggestedFix) {
            setShowSaveReminder(true);
        }
    }

    /**
     * AI-fill the builder's fields for `type` from the page content. The
     * server returns field values only (never markup), and anything the
     * editor already typed wins over the model.
     */
    async function handleGenerateSchema(type: string) {
        if (!type) {
            return;
        }
        setIsGeneratingSchema(true);
        setSchemaNotice(null);
        try {
            const result = await generateSchemaWithAI(postId, type);
            const current = meta._digispot_schema_fields || {};
            const typed = Object.fromEntries(Object.entries(current).filter(([, v]) => v !== '' && v !== null && !(Array.isArray(v) && v.length === 0)));
            const { type: _ignored, ...filled } = result.fields as Record<string, unknown>;
            onChangeField('_digispot_schema_fields', { ...filled, ...typed });

            // A kept-fields note is additive: problems still need reporting when both apply.
            const kept = result.preserved.join(', ');

            if (result.problems.length) {
                setSchemaNotice({
                    tone: 'warning',
                    text: kept
                        ? sprintf(_x('The page content did not supply everything this type needs: %1$s Kept your existing %2$s — your edits are never overwritten.', '%1$s: list of problems, %2$s: names of fields kept', 'digispot-ai'), result.problems.join(' '), kept)
                        : sprintf(_x('The page content did not supply everything this type needs: %s', '%s: list of problems', 'digispot-ai'), result.problems.join(' ')),
                });
            } else {
                setSchemaNotice({
                    tone: 'success',
                    text: kept
                        ? sprintf(_x('Fields filled. Review them, then save. Kept your existing %s — your edits are never overwritten.', '%s: names of fields kept', 'digispot-ai'), kept)
                        : __('Fields filled. Review them, then save.', 'digispot-ai'),
                });
            }
        } catch (e: any) {
            // The server answers an unconfigured provider with 503 and a usable
            // message; show it rather than a generic failure.
            const message = e?.responseJSON?.error || e?.message || __('Schema generation failed.', 'digispot-ai');
            setSchemaNotice({ tone: 'error', text: message });
        } finally {
            setIsGeneratingSchema(false);
        }
    }

    async function handleGenerateWithAI(field: string, templateId: string) {
        setIsGenerating((prev: any) => ({ ...prev, [field]: true }));
        try {
            const snap = bridge.snapshot();
            const title = snap.title || '';
            const content = snap.content || '';

            // Clean HTML from content for the prompt
            const cleanContent = content.replace(/<[^>]*>?/gm, '').substring(0, 1000);
            // Focus keyword lives in this panel's own local state (not registered
            // post meta, so core/editor never has it — see SeoMetaFields).
            const focusKeyword = meta._digispot_focus_keyword || '';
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
                postId,
                bridge.notify
            );

            if (generatedText) {
                // Remove surrounding quotes if AI added them
                const cleanText = generatedText.replace(/^["']|["']$/g, '').trim();
                onChangeField(field, cleanText);

                // Show reminder to save
                setShowSaveReminder(true);

                bridge.notify('success', __('AI generated content successfully!', 'digispot-ai'));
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
            wp.element.createElement('div', { key: 'loading-title', style: { marginBottom: 10 } }, __('Loading SEO meta…', 'digispot-ai')),
            wp.element.createElement('div', { key: 'loading-sub', style: { fontSize: 12 } }, __('Fetching this page’s SEO data.', 'digispot-ai')),
        ]);
    }

    return wp.element.createElement('div', { className: 'digispot-gutenberg-panel', style: { padding: 16 } }, [
        wp.element.createElement(MetaField, {
            key: 'focus-keyword',
            label: __('Focus keyword', 'digispot-ai'),
            value: meta._digispot_focus_keyword,
            onChange: (v: string) => onChangeField('_digispot_focus_keyword', v),
            placeholder: __('e.g. teeth whitening Bengaluru', 'digispot-ai'),
            helpText: __('The search phrase this page should rank for.', 'digispot-ai'),
        }),
        wp.element.createElement(MetaField, {
            key: 'meta-title',
            label: __('SEO Meta Title', 'digispot-ai'),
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
            placeholder: meta.fallback_title ? sprintf(_x('Default: %s', '%s: fallback title', 'digispot-ai'), meta.fallback_title) : __('Enter custom SEO title (defaults to post title)', 'digispot-ai')
        }),
        wp.element.createElement(MetaField, {
            key: 'meta-description',
            label: __('SEO Meta Description', 'digispot-ai'),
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
            placeholder: meta.fallback_description ? sprintf(_x('Default: %s', '%s: fallback description', 'digispot-ai'), meta.fallback_description) : __('Enter custom SEO description (defaults to post excerpt)', 'digispot-ai')
        }),
        wp.element.createElement(MetaField, {
            key: 'canonical-url',
            label: __('Canonical URL', 'digispot-ai'),
            value: meta._digispot_canonical_url,
            suggestedValue: matchedField === '_digispot_canonical_url' ? suggestedFix?.suggestion : undefined,
            onChange: (v: string) => onChangeField('_digispot_canonical_url', v),
            onApplySuggestion: onApplySuggestion,
            onCancelSuggestion: () => {
                setMatchedField(null);
                setSuggestedFix(null);
            },
            placeholder: meta.fallback_canonical ? sprintf(_x('Default: %s', '%s: fallback canonical', 'digispot-ai'), meta.fallback_canonical) : __('Enter custom canonical URL (defaults to post permalink)', 'digispot-ai')
        }),
        wp.element.createElement(MetaField, {
            key: 'meta-robots',
            label: __('Search Engine Visibility', 'digispot-ai'),
            value: meta._digispot_meta_robots,
            onChange: (v: string) => onChangeField('_digispot_meta_robots', v),
            options: ROBOTS_OPTIONS,
            helpText: __('Controls whether search engines index this page and follow its links.', 'digispot-ai')
        }),
        wp.element.createElement(MetaField, {
            key: 'schema-mode',
            label: __('Schema Markup Strategy', 'digispot-ai'),
            value: meta._digispot_schema_mode || 'site_and_page',
            onChange: (v: string) => onChangeField('_digispot_schema_mode', v),
            options: SCHEMA_MODE_OPTIONS,
            helpText: SCHEMA_MODE_HELP[meta._digispot_schema_mode] || SCHEMA_MODE_HELP.site_and_page
        }),

        // Branch page: add that location's LocalBusiness to this page's schema.
        meta.locations && meta.locations.length > 0 && wp.element.createElement(MetaField, {
            key: 'local-location',
            label: __('Location', 'digispot-ai'),
            value: String(meta._digispot_local_location || 0),
            onChange: (v: string) => onChangeField('_digispot_local_location', v),
            options: meta.locations.map((l: { id: number; name: string; site: boolean }) => ({
                value: String(l.id),
                label: l.site ? sprintf(_x('Site default (%s)', '%s: location name', 'digispot-ai'), l.name) : l.name,
            })),
            helpText: __('For a branch page: adds that location’s LocalBusiness (address, hours, phone) to this page’s schema.', 'digispot-ai')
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
            }, __('Site-Wide Schema (read-only)', 'digispot-ai')),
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
                ? __('Applies to every page. Edit it in Digispot AI → Site Settings → Schema Markup.', 'digispot-ai')
                : __('Set this up once in Digispot AI → Site Settings → Schema Markup.', 'digispot-ai'))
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
            }, __('This page has its own schema saved, but “Site Schema Only” ignores it. It is kept — switch back to “Combine Site & Page Schema” or “Page Schema Only” to use it again.', 'digispot-ai')),
        // Schema builder: type, fields (auto-filled from the page), AI fill,
        // live preview + validation, and the custom JSON-LD escape hatch.
        meta._digispot_schema_mode !== 'site_only' && wp.element.createElement(SchemaBuilder, {
            key: 'schema-builder',
            postId,
            permalink: meta.fallback_canonical || '',
            type: meta._digispot_schema_type || '',
            mode: meta._digispot_schema_mode || 'site_and_page',
            fields: meta._digispot_schema_fields || {},
            onTypeChange: (v: string) => {
                onChangeField('_digispot_schema_type', v);
                setSchemaNotice(null);
            },
            onFieldsChange: (fields: Record<string, unknown>) => onChangeField('_digispot_schema_fields', fields),
            useCustom: meta._digispot_auto_generate_schema === false,
            customJson: meta._digispot_schema_markup.page_level_schema || '',
            onUseCustomChange: (custom: boolean) => onChangeField('_digispot_auto_generate_schema', !custom),
            onCustomChange: (v: string) => onChangeField('page_level_schema', v),
            onGenerateAI: handleGenerateSchema,
            isGeneratingAI: isGeneratingSchema,
        }),

        // An audit fix that suggests JSON-LD lands in the custom JSON-LD field.
        matchedField === '_digispot_schema_markup.page_level_schema' && suggestedFix && wp.element.createElement('div', {
            key: 'schema-suggestion',
            style: { marginBottom: 12, padding: '8px 10px', fontSize: 11, background: '#f0f6fc', border: '1px solid #c5d9ed', borderRadius: 4 },
        }, [
            wp.element.createElement('div', { key: 't', style: { marginBottom: 6 } }, __('Suggested JSON-LD from the audit is ready.', 'digispot-ai')),
            wp.element.createElement('button', {
                key: 'b',
                type: 'button',
                className: 'digispot-ai-pill-btn',
                onClick: () => {
                    onChangeField('_digispot_auto_generate_schema', false);
                    onChangeField('page_level_schema', suggestedFix.suggestion);
                    setMatchedField(null);
                    setShowSaveReminder(true);
                },
            }, __('Use suggested JSON-LD', 'digispot-ai')),
        ]),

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

        error && wp.element.createElement('div', { style: { color: 'red', marginBottom: 8 } }, error),
        wp.element.createElement('button', {
            disabled: isSaving,
            onClick: handleSave,
            className: 'digispot-save-meta-btn',
        }, isSaving ? __('Saving…', 'digispot-ai') : __('Save SEO Meta', 'digispot-ai')),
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
            __('Click Here to Save Your Changes', 'digispot-ai'),
        ]),
    ]);
}