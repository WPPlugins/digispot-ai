// Get React from WordPress
import { __ } from '@wordpress/i18n';
declare const wp: any;

interface MetaFieldProps {
    label: string;
    value: string;
    suggestedValue?: string;
    onChange: (value: string) => void;
    onCancelSuggestion?: () => void;
    onApplySuggestion?: () => void;
    onGenerateWithAI?: () => void;
    isGenerating?: boolean;
    textarea?: boolean;
    placeholder?: string;
    helpText?: string;
    maxChars?: number;
    /**
     * Render a <select> instead of a text input. Used for fixed-vocabulary fields
     * such as meta robots, where free text would let a user write a directive
     * search engines silently ignore.
     */
    options?: Array<{ value: string; label: string }>;
}

export default function MetaField({
    label,
    value,
    onChange,
    textarea = false,
    placeholder = '',
    suggestedValue = '',
    onCancelSuggestion = () => { },
    onApplySuggestion,
    onGenerateWithAI,
    isGenerating = false,
    helpText = '',
    maxChars,
    options
}: MetaFieldProps) {

    const el = wp.element.createElement;
    const currentLen = (value || '').length;

    // Character status & color calculation
    let countColor = '#64748b';
    let progressPct = 0;
    let progressBarColor = '#2271b1';

    if (maxChars) {
        progressPct = Math.min(100, Math.round((currentLen / maxChars) * 100));
        if (currentLen === 0) {
            countColor = '#94a3b8';
            progressBarColor = '#cbd5e1';
        } else if (currentLen <= maxChars) {
            countColor = '#16a34a';
            progressBarColor = '#16a34a';
        } else if (currentLen <= maxChars + 15) {
            countColor = '#d97706';
            progressBarColor = '#d97706';
        } else {
            countColor = '#dc2626';
            progressBarColor = '#dc2626';
        }
    }

    const selectField = options
        ? el('select', {
            value: value,
            onChange: (e: any) => onChange(e.target.value),
            className: 'digispot-meta-select',
        }, options.map((opt) => el('option', { key: opt.value, value: opt.value }, opt.label)))
        : null;

    const inputField = selectField ? selectField : textarea
        ? el('textarea', {
            value: value,
            placeholder: placeholder,
            onChange: (e: any) => onChange(e.target.value),
            className: 'digispot-meta-textarea',
            rows: 3,
        })
        : el('input', {
            type: 'text',
            value: value,
            placeholder: placeholder,
            onChange: (e: any) => onChange(e.target.value),
            className: 'digispot-meta-input',
        });

    const suggestionBox = suggestedValue && suggestedValue !== value
        ? el('div', {
            style: {
                backgroundColor: '#f0fdf4',
                padding: '10px 12px',
                border: '1px solid #86efac',
                borderRadius: '6px',
                marginTop: '8px',
            }
        }, [
            el('div', {
                style: { fontWeight: 600, fontSize: '12px', color: '#166534', marginBottom: '4px' }
            }, __('💡 Suggested Fix:', 'digispot-ai')),

            el('div', {
                style: { marginBottom: '8px', whiteSpace: 'pre-wrap', fontFamily: 'monospace', fontSize: '12px', color: '#14532d', background: '#ffffff', padding: '6px 8px', borderRadius: '4px', border: '1px solid #bbf7d0' }
            }, suggestedValue),

            el('div', { style: { display: 'flex', gap: '6px' } }, [
                el('button', {
                    onClick: () => {
                        onChange(suggestedValue);
                        if (onApplySuggestion) onApplySuggestion();
                    },
                    style: {
                        backgroundColor: '#16a34a',
                        color: '#fff',
                        fontSize: '11px',
                        fontWeight: 600,
                        padding: '4px 10px',
                        borderRadius: '4px',
                        border: 'none',
                        cursor: 'pointer'
                    }
                }, __('Apply Fix', 'digispot-ai')),

                el('button', {
                    onClick: () => {
                        if (onCancelSuggestion) onCancelSuggestion();
                    },
                    style: {
                        backgroundColor: '#f1f5f9',
                        color: '#475569',
                        fontSize: '11px',
                        fontWeight: 500,
                        padding: '4px 10px',
                        borderRadius: '4px',
                        border: '1px solid #cbd5e1',
                        cursor: 'pointer'
                    }
                }, 'Dismiss')
            ])
        ])
        : null;

    return el('div', { style: { marginBottom: '18px' } }, [
        el('div', {
            style: {
                display: 'flex',
                justifyContent: 'space-between',
                alignItems: 'center',
                marginBottom: '5px'
            }
        }, [
            el('div', { style: { display: 'flex', alignItems: 'center', gap: '6px' } }, [
                el('label', {
                    style: { fontWeight: 600, fontSize: '12px', color: '#1e293b' }
                }, label),
                maxChars && el('span', {
                    style: {
                        fontSize: '11px',
                        fontWeight: 500,
                        color: countColor,
                        backgroundColor: '#f8fafc',
                        padding: '1px 5px',
                        borderRadius: '4px',
                        border: '1px solid #e2e8f0',
                    }
                }, `${currentLen}/${maxChars}`)
            ]),
            onGenerateWithAI && el('button', {
                onClick: (e: any) => {
                    e.preventDefault();
                    onGenerateWithAI();
                },
                disabled: isGenerating,
                title: __('Generate with AI', 'digispot-ai'),
                className: 'digispot-ai-pill-btn',
            }, [
                el('svg', {
                    width: 12, height: 12, viewBox: '0 0 24 24', fill: 'none',
                    stroke: 'currentColor', strokeWidth: 2, strokeLinecap: 'round', strokeLinejoin: 'round',
                }, [
                    el('path', { d: 'M9.937 15.5A2 2 0 0 0 8.5 14.063l-6.135-1.582a.5.5 0 0 1 0-.962L8.5 9.936A2 2 0 0 0 9.937 8.5l1.582-6.135a.5.5 0 0 1 .963 0L14.063 8.5A2 2 0 0 0 15.5 9.937l6.135 1.581a.5.5 0 0 1 0 .964L15.5 14.063a2 2 0 0 0-1.437 1.437l-1.582 6.135a.5.5 0 0 1-.963 0z' }),
                    el('path', { d: 'M20 3v4' }),
                    el('path', { d: 'M22 5h-4' }),
                    el('path', { d: 'M4 17v2' }),
                    el('path', { d: 'M5 18H3' })
                ]),
                isGenerating ? 'Generating…' : __('Generate with AI', 'digispot-ai')
            ])
        ]),
        inputField,
        maxChars && currentLen > 0 && el('div', {
            style: {
                height: '3px',
                width: '100%',
                backgroundColor: '#f1f5f9',
                borderRadius: '2px',
                marginTop: '3px',
                overflow: 'hidden'
            }
        }, [
            el('div', {
                style: {
                    height: '100%',
                    width: `${progressPct}%`,
                    backgroundColor: progressBarColor,
                    transition: 'width 0.2s ease, background-color 0.2s ease'
                }
            })
        ]),
        helpText && el('div', {
            style: {
                fontSize: '11px',
                color: '#64748b',
                marginTop: '4px',
                lineHeight: '1.4'
            }
        }, helpText),
        suggestionBox
    ]);
}