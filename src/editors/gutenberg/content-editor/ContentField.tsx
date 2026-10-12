// Get React from WordPress
declare const wp: any;

import { ContentFieldProps } from '../types/ContentEditor';
import { __ } from '@wordpress/i18n';

export default function ContentField({ 
    label, 
    originalContent: _originalContent, // Prefixed with _ to indicate intentionally unused
    currentContent,
    suggestedContent,
    onApply,
    onCancel,
    isModified,
    highlightedRanges = []
}: ContentFieldProps) {

    const el = wp.element.createElement;

    // Helper function to render content with highlighting
    const renderContentWithHighlights = (content: string) => {
        if (highlightedRanges.length === 0) {
            return content;
        }
        
        // For now, just return the content - highlighting will be enhanced later
        return content;
    };

    const contentDisplay = el('div', {
        style: {
            backgroundColor: '#f8f9fa',
            padding: '12px',
            borderRadius: '6px',
            border: '1px solid #e5e7eb',
            minHeight: '120px',
            fontSize: '14px',
            lineHeight: '1.6',
            fontFamily: 'system-ui, -apple-system, sans-serif',
            whiteSpace: 'pre-wrap',
            overflow: 'auto',
            maxHeight: '300px'
        }
    }, renderContentWithHighlights(currentContent));

    const suggestionBox = suggestedContent && suggestedContent !== currentContent
        ? el('div', {
            style: {
                backgroundColor: '#f0fdf4',
                padding: 16,
                border: '1px solid #4ade80',
                borderRadius: 8,
                marginTop: 16,
            }
        }, [
            el('div', {
                style: { 
                    fontWeight: 600, 
                    marginBottom: 12,
                    color: '#166534'
                }
            }, __('Suggested Content:', 'digispot-ai')),

            el('div', {
                style: { 
                    marginBottom: 16, 
                    whiteSpace: 'pre-wrap', 
                    backgroundColor: '#dcfce7',
                    padding: '12px',
                    borderRadius: '6px',
                    fontSize: '14px',
                    lineHeight: '1.6',
                    border: '1px solid #bbf7d0',
                    maxHeight: '200px',
                    overflow: 'auto'
                }
            }, suggestedContent),

            el('div', {
                style: {
                    display: 'flex',
                    gap: '8px',
                    alignItems: 'center'
                }
            }, [
                el('button', {
                    onClick: () => onApply(suggestedContent),
                    style: {
                        backgroundColor: '#22c55e',
                        color: '#fff',
                        padding: '8px 16px',
                        borderRadius: 6,
                        border: 'none',
                        cursor: 'pointer',
                        fontSize: '14px',
                        fontWeight: 500,
                        transition: 'background-color 0.2s'
                    }
                }, __('Apply Content', 'digispot-ai')),

                el('button', {
                    onClick: onCancel,
                    style: {
                        backgroundColor: '#e5e7eb',
                        color: '#374151',
                        padding: '8px 16px',
                        borderRadius: 6,
                        border: 'none',
                        cursor: 'pointer',
                        fontSize: '14px',
                        fontWeight: 500,
                        transition: 'background-color 0.2s'
                    }
                }, 'Cancel')
            ])
        ])
        : null;

    const statusIndicator = isModified 
        ? el('div', {
            style: {
                fontSize: '12px',
                color: '#f59e0b',
                marginTop: '8px',
                fontStyle: 'italic'
            }
        }, __('✓ Content will be updated in editor', 'digispot-ai'))
        : null;

    return el('div', { style: { marginBottom: 24 } }, [
        el('label', {
            style: {
                display: 'block',
                fontWeight: 600,
                marginBottom: 12,
                fontSize: '16px',
                color: '#1f2937'
            }
        }, label),
        
        el('div', {
            style: {
                marginBottom: 12
            }
        }, [
            el('div', {
                style: {
                    fontSize: '14px',
                    color: '#6b7280',
                    marginBottom: '8px',
                    fontWeight: 500
                }
            }, __('Current Content:', 'digispot-ai')),
            contentDisplay
        ]),

        statusIndicator,
        suggestionBox
    ]);
} 