// Schema builder for the editor SEO panel (Gutenberg, Classic, page-builder docks).
// Uses wp.element like the rest of the panel so it runs inside any editor.
declare const wp: any;
const { createElement: el, useState, useEffect, useRef, Fragment } = wp.element;

import { __, _x, sprintf } from '@wordpress/i18n';
import type { SchemaFieldDef, SchemaFieldValues, SchemaTypeDef, SchemaValidation } from '../../../api/schemaApi';

interface ResolveResult {
    schema_type: string;
    resolved_type: string;
    source: 'page' | 'template' | 'post_type' | 'request';
    reason: string;
    auto: Record<string, unknown>;
}

interface PreviewResult {
    graph: Record<string, unknown> | null;
    validation: SchemaValidation;
}

interface SchemaBuilderProps {
    postId: number;
    permalink?: string;
    /** Page's own type; '' = automatic (template or post-type default). */
    type: string;
    mode: string;
    fields: SchemaFieldValues;
    onTypeChange: (type: string) => void;
    onFieldsChange: (fields: SchemaFieldValues) => void;
    /** Custom JSON-LD mode (the escape hatch) instead of the builder. */
    useCustom: boolean;
    customJson: string;
    onUseCustomChange: (useCustom: boolean) => void;
    onCustomChange: (json: string) => void;
    onGenerateAI?: (type: string) => void;
    isGeneratingAI?: boolean;
}

const GROUP_LABELS: Record<string, string> = {
    content: __('Content', 'digispot-ai'),
    page: __('Page', 'digispot-ai'),
    rich: __('Rich results', 'digispot-ai'),
    business: __('Business', 'digispot-ai'),
    commerce: __('Products & reviews', 'digispot-ai'),
};

let typesCache: Promise<SchemaTypeDef[]> | null = null;
function loadTypes(): Promise<SchemaTypeDef[]> {
    if (!typesCache) {
        typesCache = wp.apiRequest({ path: '/digispot-ai/v1/schema-types' })
            .then((r: { types?: SchemaTypeDef[] }) => (Array.isArray(r.types) ? r.types : []))
            .catch((e: unknown) => {
                typesCache = null;
                throw e;
            });
    }
    return typesCache as Promise<SchemaTypeDef[]>;
}

const box = { marginBottom: 12 };
const labelStyle = { display: 'block', fontSize: 12, fontWeight: 600, marginBottom: 4, color: '#1e1e1e' };
const inputStyle = { width: '100%', fontSize: 12, padding: '4px 8px', border: '1px solid #8c8f94', borderRadius: 4, boxSizing: 'border-box' as const };
const smallBtn = { fontSize: 11, padding: '2px 8px', border: '1px solid #c3c4c7', borderRadius: 4, background: '#fff', cursor: 'pointer' };
const noteStyle = { fontSize: 11, color: '#757575', marginTop: 4, lineHeight: 1.4 };

function asText(v: unknown): string {
    return v === undefined || v === null ? '' : String(v);
}

/** One input for a scalar field; `auto` is the value used while it is empty. */
function ScalarInput(props: { field: SchemaFieldDef; value: unknown; auto: unknown; onChange: (v: string) => void }) {
    const { field, value, auto, onChange } = props;
    const autoText = asText(auto);
    const placeholder = autoText
        ? sprintf(_x('Auto: %s', '%s: value filled in from the page', 'digispot-ai'), autoText.length > 80 ? autoText.slice(0, 80) + '…' : autoText)
        : field.type === 'duration' ? 'PT30M' : '';

    if (field.type === 'select') {
        return el('select', { value: asText(value), onChange: (e: any) => onChange(e.target.value), style: inputStyle }, [
            el('option', { key: '', value: '' }, autoText ? sprintf(_x('Auto (%s)', '%s: value filled in from the page', 'digispot-ai'), autoText) : __('— Not set —', 'digispot-ai')),
            ...(field.options || []).map((o) => el('option', { key: o, value: o }, o)),
        ]);
    }
    if (field.type === 'textarea') {
        return el('textarea', { rows: 3, value: asText(value), placeholder, onChange: (e: any) => onChange(e.target.value), style: inputStyle });
    }
    const htmlType = field.type === 'number' ? 'number' : field.type === 'date' ? 'date' : field.type === 'url' || field.type === 'image' ? 'url' : 'text';
    return el('input', { type: htmlType, step: field.type === 'number' ? 'any' : undefined, value: asText(value), placeholder, onChange: (e: any) => onChange(e.target.value), style: inputStyle });
}

/** Repeater: rows of sub-fields (FAQ questions, how-to steps). */
function RepeaterInput(props: { field: SchemaFieldDef; value: unknown; onChange: (rows: Record<string, string>[]) => void }) {
    const rows: Record<string, string>[] = Array.isArray(props.value) ? (props.value as Record<string, string>[]) : [];
    const subs = props.field.fields || [];
    const update = (i: number, key: string, v: string) => props.onChange(rows.map((r, j) => (j === i ? { ...r, [key]: v } : r)));
    const move = (i: number, d: number) => {
        const next = rows.slice();
        const [row] = next.splice(i, 1);
        next.splice(i + d, 0, row);
        props.onChange(next);
    };

    return el('div', null, [
        ...rows.map((row, i) =>
            el('div', { key: i, style: { border: '1px solid #dcdcde', borderRadius: 4, padding: 8, marginBottom: 6, background: '#fafafa' } }, [
                ...subs.map((sub) =>
                    el('div', { key: sub.key, style: { marginBottom: 4 } }, [
                        el('span', { key: 'l', style: { fontSize: 11, color: '#50575e' } }, sub.label),
                        sub.type === 'textarea'
                            ? el('textarea', { key: 'i', rows: 2, value: row[sub.key] || '', onChange: (e: any) => update(i, sub.key, e.target.value), style: inputStyle })
                            : el('input', { key: 'i', type: 'text', value: row[sub.key] || '', onChange: (e: any) => update(i, sub.key, e.target.value), style: inputStyle }),
                    ])
                ),
                el('div', { key: 'actions', style: { display: 'flex', gap: 4, justifyContent: 'flex-end' } }, [
                    el('button', { key: 'up', type: 'button', style: smallBtn, disabled: i === 0, onClick: () => move(i, -1), 'aria-label': __('Move up', 'digispot-ai') }, '↑'),
                    el('button', { key: 'down', type: 'button', style: smallBtn, disabled: i === rows.length - 1, onClick: () => move(i, 1), 'aria-label': __('Move down', 'digispot-ai') }, '↓'),
                    el('button', { key: 'rm', type: 'button', style: { ...smallBtn, color: '#b32d2e' }, onClick: () => props.onChange(rows.filter((_, j) => j !== i)) }, __('Remove', 'digispot-ai')),
                ]),
            ])
        ),
        el('button', { key: 'add', type: 'button', style: smallBtn, onClick: () => props.onChange([...rows, {}]) }, __('+ Add row', 'digispot-ai')),
    ]);
}

function ValidationList({ report }: { report: SchemaValidation }) {
    const line = (text: string, color: string, mark: string, key: string) =>
        el('li', { key, style: { color, fontSize: 11, marginBottom: 2 } }, mark + ' ' + text);
    const items = [
        ...report.errors.map((t, i) => line(t, '#b32d2e', '✕', 'e' + i)),
        ...report.warnings.map((t, i) => line(t, '#8a6100', '!', 'w' + i)),
        ...report.passes.map((t, i) => line(t, '#007017', '✓', 'p' + i)),
    ];
    return el('ul', { style: { margin: '6px 0', paddingLeft: 0, listStyle: 'none' } }, items);
}

export default function SchemaBuilder(props: SchemaBuilderProps) {
    const [types, setTypes] = useState([] as SchemaTypeDef[]);
    const [resolve, setResolve] = useState(null as ResolveResult | null);
    const [loadError, setLoadError] = useState('');
    const [showPreview, setShowPreview] = useState(false);
    const [preview, setPreview] = useState(null as PreviewResult | null);
    const [previewError, setPreviewError] = useState('');
    const timer = useRef(null as ReturnType<typeof setTimeout> | null);

    useEffect(() => {
        loadTypes().then(setTypes).catch(() => setLoadError(__('Couldn’t load schema types.', 'digispot-ai')));
    }, []);

    // Effective type + auto values (placeholders) for the chosen type.
    useEffect(() => {
        const query = props.type ? `?type=${encodeURIComponent(props.type)}` : '';
        wp.apiRequest({ path: `/digispot-ai/v1/page-schema/${props.postId}/resolve-type${query}` })
            .then((r: ResolveResult) => setResolve(r))
            .catch(() => setResolve(null));
    }, [props.postId, props.type]);

    const effectiveType = props.type || resolve?.resolved_type || '';
    const def = types.find((t: SchemaTypeDef) => t.type === effectiveType);

    // Live preview + validation, debounced while open.
    useEffect(() => {
        if (!showPreview) return;
        if (timer.current) clearTimeout(timer.current);
        timer.current = setTimeout(() => {
            setPreviewError('');
            wp.apiRequest({
                path: `/digispot-ai/v1/page-schema/${props.postId}/preview`,
                method: 'POST',
                data: props.useCustom
                    ? { mode: props.mode, custom: props.customJson }
                    : { mode: props.mode, type: props.type, fields: props.fields },
            })
                .then((r: PreviewResult) => setPreview(r))
                .catch((e: any) => setPreviewError(e?.responseJSON?.error || __('Preview failed.', 'digispot-ai')));
        }, 700);
        return () => {
            if (timer.current) clearTimeout(timer.current);
        };
    }, [showPreview, props.postId, props.mode, props.type, props.fields, props.useCustom, props.customJson]);

    const setField = (key: string, value: unknown) => props.onFieldsChange({ ...props.fields, [key]: value });

    const grouped: Record<string, SchemaTypeDef[]> = {};
    types.forEach((t: SchemaTypeDef) => {
        (grouped[t.group] = grouped[t.group] || []).push(t);
    });

    const autoLabel = resolve && !props.type
        ? sprintf(_x('Automatic (%s)', '%s: schema type', 'digispot-ai'), types.find((t: SchemaTypeDef) => t.type === resolve.resolved_type)?.label || resolve.resolved_type)
        : __('Automatic', 'digispot-ai');

    const renderField = (field: SchemaFieldDef) => {
        const value = props.fields[field.key];
        const auto = resolve && resolve.schema_type === effectiveType ? resolve.auto[field.key] : undefined;
        let input;
        if (field.type === 'repeater') {
            input = el(RepeaterInput, { field, value, onChange: (rows: unknown) => setField(field.key, rows) });
        } else if (field.type === 'list') {
            const text = Array.isArray(value) ? (value as string[]).join('\n') : asText(value);
            input = el('textarea', {
                rows: 4,
                value: text,
                placeholder: __('One per line', 'digispot-ai'),
                onChange: (e: any) => setField(field.key, e.target.value.split('\n')),
                style: inputStyle,
            });
        } else {
            input = el(ScalarInput, { field, value, auto, onChange: (v: string) => setField(field.key, v) });
        }
        return el('div', { key: field.key, style: { marginBottom: 8 } }, [
            el('label', { key: 'l', style: labelStyle }, field.label + (field.required ? ' *' : '')),
            input,
        ]);
    };

    return el('div', { className: 'digispot-schema-builder', style: box }, [
        el('label', { key: 'tl', style: labelStyle, htmlFor: `digispot-schema-type-${props.postId}` }, __('Schema type', 'digispot-ai')),
        el('select', {
            key: 'type',
            id: `digispot-schema-type-${props.postId}`,
            value: props.type,
            onChange: (e: any) => props.onTypeChange(e.target.value),
            style: inputStyle,
        }, [
            el('option', { key: '', value: '' }, autoLabel),
            ...Object.keys(grouped).map((g) =>
                el('optgroup', { key: g, label: GROUP_LABELS[g] || g }, grouped[g].map((t: SchemaTypeDef) =>
                    el('option', { key: t.type, value: t.type }, t.label + (t.rich ? ' ★' : ''))
                ))
            ),
        ]),
        el('div', { key: 'why', style: noteStyle }, props.type
            ? __('Set on this page. ★ = can earn a Google rich result.', 'digispot-ai')
            : (resolve?.reason || '')),
        loadError && el('div', { key: 'err', style: { ...noteStyle, color: '#b32d2e' } }, loadError),

        !props.useCustom && def && el(Fragment, { key: 'form' }, [
            el('div', { key: 'hint', style: { ...noteStyle, margin: '8px 0' } },
                __('Fields left empty fill themselves from the page (title, dates, image, price). Type only what should differ.', 'digispot-ai')),
            ...def.fields.map(renderField),
            def.ai_fillable && props.onGenerateAI && el('button', {
                key: 'ai',
                type: 'button',
                className: 'digispot-ai-pill-btn',
                disabled: props.isGeneratingAI,
                onClick: () => props.onGenerateAI && props.onGenerateAI(effectiveType),
                style: { marginBottom: 8 },
            }, props.isGeneratingAI ? __('Filling…', 'digispot-ai') : __('✨ Fill from page content with AI', 'digispot-ai')),
        ]),

        props.useCustom && el('div', { key: 'custom' }, [
            el('label', { key: 'l', style: labelStyle }, __('Custom JSON-LD', 'digispot-ai')),
            el('textarea', {
                key: 'i',
                rows: 10,
                value: props.customJson,
                onChange: (e: any) => props.onCustomChange(e.target.value),
                placeholder: __('{\n  "@context": "https://schema.org",\n  "@type": "Article"\n}', 'digispot-ai'),
                style: { ...inputStyle, fontFamily: 'monospace' },
            }),
            el('div', { key: 'n', style: noteStyle }, __('Printed exactly as written, instead of the built schema.', 'digispot-ai')),
        ]),

        el(VideosFound, { key: 'videos', postId: props.postId, onUseVideoType: () => props.onTypeChange('VideoObject') }),

        el('div', { key: 'toggles', style: { display: 'flex', gap: 8, flexWrap: 'wrap', margin: '6px 0' } }, [
            el('button', { key: 'p', type: 'button', style: smallBtn, onClick: () => setShowPreview(!showPreview) },
                showPreview ? __('Hide preview', 'digispot-ai') : __('Preview & check', 'digispot-ai')),
            el('button', { key: 'c', type: 'button', style: smallBtn, onClick: () => props.onUseCustomChange(!props.useCustom) },
                props.useCustom ? __('Use the builder', 'digispot-ai') : __('Write custom JSON-LD', 'digispot-ai')),
        ]),

        showPreview && el('div', { key: 'preview', style: { borderTop: '1px solid #dcdcde', paddingTop: 6 } }, [
            previewError && el('div', { key: 'e', style: { ...noteStyle, color: '#b32d2e' } }, previewError),
            !preview && !previewError && el('div', { key: 'l', style: noteStyle }, __('Checking…', 'digispot-ai')),
            preview && el(ValidationList, { key: 'v', report: preview.validation }),
            preview && el('pre', {
                key: 'j',
                style: { margin: 0, padding: 8, maxHeight: 220, overflow: 'auto', background: '#f6f7f7', border: '1px solid #dcdcde', borderRadius: 4, fontSize: 10, lineHeight: 1.4, whiteSpace: 'pre-wrap', wordBreak: 'break-word' },
            }, JSON.stringify(preview.graph, null, 2)),
            props.permalink && el('div', { key: 'links', style: { ...noteStyle, display: 'flex', gap: 10 } }, [
                el('a', { key: 'g', href: 'https://search.google.com/test/rich-results?url=' + encodeURIComponent(props.permalink), target: '_blank', rel: 'noopener noreferrer' }, __('Google Rich Results Test ↗', 'digispot-ai')),
                el('a', { key: 's', href: 'https://validator.schema.org/#url=' + encodeURIComponent(props.permalink), target: '_blank', rel: 'noopener noreferrer' }, __('Schema.org validator ↗', 'digispot-ai')),
            ]),
            el('div', { key: 'saved', style: noteStyle }, __('The preview shows unsaved changes; the live page updates after you save.', 'digispot-ai')),
        ]),
    ]);
}

interface FoundVideo {
    provider: string;
    url: string;
    name: string;
    thumbnail_url: string;
    date_estimated: boolean;
    in_schema: boolean;
}

/** Read-only list of the videos found on the page and whether each is sent to Google as VideoObject. */
function VideosFound(props: { postId: number; onUseVideoType: () => void }) {
    const [data, setData] = useState(null as { auto: boolean; videos: FoundVideo[] } | null);

    useEffect(() => {
        if (!props.postId) return;
        wp.apiRequest({ path: `/digispot-ai/v1/schema/videos/${props.postId}` })
            .then((d: { auto: boolean; videos: FoundVideo[] }) => setData(d))
            .catch(() => setData(null));
    }, [props.postId]);

    if (!data || data.videos.length === 0) return null;
    const note = { fontSize: 11, color: '#646970', margin: '2px 0' };
    return el('div', { style: { borderTop: '1px solid #dcdcde', padding: '6px 0' } }, [
        el('div', { key: 'h', style: { fontSize: 12, fontWeight: 600 } }, __('Videos found', 'digispot-ai')),
        el('ul', { key: 'l', style: { margin: '4px 0', paddingLeft: 16 } }, data.videos.map((v: FoundVideo, i: number) =>
            el('li', { key: i, style: { fontSize: 11, margin: '2px 0' } }, [
                el('span', { key: 'n' }, v.name || v.url),
                el('span', { key: 's', style: { color: v.in_schema ? '#00a32a' : '#b32d2e' } }, ' · ' + (v.in_schema
                    ? __('sent to Google as video schema', 'digispot-ai')
                    : (data.auto ? __('not sent: no thumbnail image', 'digispot-ai') : __('not sent: automatic video schema is off', 'digispot-ai')))),
                v.in_schema && v.date_estimated && el('span', { key: 'd', style: { color: '#646970' } }, ' · ' + __('date estimated from the post date', 'digispot-ai')),
            ]))),
        el('div', { key: 'a', style: note }, [
            __('Added automatically from the page. To set the details yourself, ', 'digispot-ai'),
            el('button', { key: 'b', type: 'button', onClick: props.onUseVideoType, style: { background: 'none', border: 0, padding: 0, color: '#2271b1', cursor: 'pointer', textDecoration: 'underline', fontSize: 11 } }, __('use the Video type', 'digispot-ai')),
            '.',
        ]),
    ]);
}
