// Get React from WordPress
declare const wp: any;

import { ContentSuggestion } from '../types/ContentEditor';
import { getCurrentEditorContent, updateEditorContent } from '../api/handleContentDetails';
import ContentField from './ContentField';
import { ContentHighlighter } from './ContentHighlighter';
import { __ } from '@wordpress/i18n';

interface ContentEditorProps {
    postId: number;
    suggested_fix?: ContentSuggestion;
}

export default function ContentEditor({ postId, suggested_fix }: ContentEditorProps) {
    const el = wp.element.createElement;
    const { useState, useEffect } = wp.element;

    const [state, setState] = useState({
        originalContent: '',
        currentContent: '',
        suggestedContent: '',
        isContentModified: false,
        highlightedRanges: []
    });

    const [isLoading, setIsLoading] = useState(true);
    const [error, setError] = useState(null);

    // Load current content on mount
    useEffect(() => {
        loadCurrentContent();
    }, [postId]);

    // Handle suggested fix
    useEffect(() => {
        if (suggested_fix && suggested_fix.issueType === 'content_length') {
            setState((prev: any) => ({
                ...prev,
                suggestedContent: suggested_fix.suggestion
            }));
        }
    }, [suggested_fix]);

    const loadCurrentContent = async () => {
        try {
            setIsLoading(true);
            setError(null);
            
            const content = await getCurrentEditorContent();
            
            setState((prev: any) => ({
                ...prev,
                originalContent: content,
                currentContent: content
            }));
        } catch (err) {
            setError(__('Failed to load content', 'digispot-ai'));
            console.error('Error loading content:', err);
        } finally {
            setIsLoading(false);
        }
    };

    const handleApplyContent = async (newContent: string) => {
        try {
            setIsLoading(true);
            
            // Update the editor content
            await updateEditorContent(newContent, state.originalContent);
            
            // Calculate highlight ranges
            const ranges = ContentHighlighter.findDifferences(state.originalContent, newContent);
            
            // Update state
            setState((prev: any) => ({
                ...prev,
                currentContent: newContent,
                isContentModified: true,
                highlightedRanges: ranges
            }));
            
            // Show success message
            wp.data.dispatch('core/notices').createSuccessNotice(
                __('Content applied successfully! The editor content has been updated.', 'digispot-ai'),
                { type: 'snackbar', isDismissible: true }
            );
            
        } catch (err) {
            setError(__('Failed to apply content', 'digispot-ai'));
            console.error('Error applying content:', err);
        } finally {
            setIsLoading(false);
        }
    };

    const handleCancelContent = () => {
        setState((prev: any) => ({
            ...prev,
            suggestedContent: '',
            isContentModified: false,
            highlightedRanges: []
        }));
        
        // Clear suggestion from sessionStorage
        sessionStorage.removeItem('digispot_suggestion');
    };

    if (isLoading) {
        return el('div', { style: { padding: '20px', textAlign: 'center' } }, [
            el('div', { style: { marginBottom: '10px' } }, __('Loading content...', 'digispot-ai')),
            el('div', { style: { fontSize: '12px', color: '#666' } }, __('Please wait while we fetch the current content.', 'digispot-ai'))
        ]);
    }

    if (error) {
        return el('div', { 
            style: { 
                padding: '20px', 
                backgroundColor: '#fee2e2', 
                border: '1px solid #fecaca', 
                borderRadius: '6px',
                color: '#dc2626'
            } 
        }, [
            el('div', { style: { fontWeight: 'bold', marginBottom: '8px' } }, 'Error'),
            el('div', {}, error),
            el('button', {
                onClick: loadCurrentContent,
                style: {
                    marginTop: '10px',
                    padding: '6px 12px',
                    backgroundColor: '#dc2626',
                    color: 'white',
                    border: 'none',
                    borderRadius: '4px',
                    cursor: 'pointer'
                }
            }, 'Retry')
        ]);
    }

    return el('div', { style: { padding: '16px' } }, [
        el('div', { style: { marginBottom: '20px' } }, [
            el('h3', { 
                style: { 
                    margin: '0 0 8px 0', 
                    fontSize: '18px', 
                    fontWeight: 'bold',
                    color: '#1f2937'
                } 
            }, __('Content Editor', 'digispot-ai')),
            el('p', { 
                style: { 
                    margin: '0', 
                    fontSize: '14px', 
                    color: '#6b7280' 
                } 
            }, __('Review and apply suggested content improvements.', 'digispot-ai'))
        ]),

        el(ContentField, {
            label: __('Page Content', 'digispot-ai'),
            originalContent: state.originalContent,
            currentContent: state.currentContent,
            suggestedContent: state.suggestedContent,
            onApply: handleApplyContent,
            onCancel: handleCancelContent,
            isModified: state.isContentModified,
            highlightedRanges: state.highlightedRanges
        }),

        state.isContentModified && el('div', {
            style: {
                backgroundColor: '#fef3c7',
                padding: '12px',
                borderRadius: '6px',
                border: '1px solid #fbbf24',
                marginTop: '16px'
            }
        }, [
            el('div', { 
                style: { 
                    fontWeight: 'bold', 
                    color: '#92400e',
                    marginBottom: '4px'
                } 
            }, __('Content Updated', 'digispot-ai')),
            el('div', { 
                style: { 
                    fontSize: '14px', 
                    color: '#92400e' 
                } 
            }, __('The content has been updated in the editor. You can continue editing or save the post.', 'digispot-ai'))
        ])
    ]);
} 