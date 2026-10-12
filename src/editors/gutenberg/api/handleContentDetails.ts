// Content API utilities

// Get the WordPress REST API base URL and nonce from wp global
import { __ } from '@wordpress/i18n';
declare const wp: any;

export async function fetchPageContent(postId: number): Promise<string> {
    try {
        // Get current post type
        const postType = wp.data.select('core/editor').getCurrentPostType();
        
        // Use WordPress core API to get post content
        const response = await wp.apiRequest({
            path: `/wp/v2/${postType}s/${postId}`,
            method: 'GET'
        });
        
        return response.content?.rendered || '';
    } catch (error) {
        console.error('Error fetching page content:', error);
        throw error;
    }
}

export async function updatePageContent(postId: number, content: string): Promise<void> {
    try {
        // Get current post type
        const postType = wp.data.select('core/editor').getCurrentPostType();
        
        // Use your existing update_content endpoint
        await wp.apiRequest({
            path: '/digispot-ai/v1/update-content',
            method: 'POST',
            data: {
                id: postId,
                type: postType,
                changes: {
                    content: content
                }
            }
        });
        
        // Show success notification using WordPress components
        wp.data.dispatch('core/notices').createSuccessNotice(
            __('Content updated successfully!', 'digispot-ai'),
            { type: 'snackbar', isDismissible: true }
        );
    } catch (error) {
        console.error('Error updating page content:', error);
        
        // Show error notification
        wp.data.dispatch('core/notices').createErrorNotice(
            __('Failed to update content.', 'digispot-ai'),
            { type: 'snackbar', isDismissible: true }
        );
        
        throw error;
    }
}

export async function getCurrentEditorContent(): Promise<string> {
    try {
        // Get content from the current editor
        const content = wp.data.select('core/editor').getEditedPostContent();
        return content || '';
    } catch (error) {
        console.error('Error getting current editor content:', error);
        return '';
    }
}

export async function updateEditorContent(newContent: string, originalContent?: string): Promise<void> {
    try {
        console.log('🔍 Starting content update:', {
            newContent: newContent.substring(0, 100) + '...',
            originalContent: originalContent?.substring(0, 100) + '...'
        });
        
        // Get current blocks from the editor
        const blocks = wp.data.select('core/block-editor').getBlocks();
        console.log('📋 Total blocks found:', blocks.length);
        
        // Find the specific block to update
        const targetBlock = findTargetBlock(blocks, originalContent);
        
        if (targetBlock) {
            console.log('🎯 Found target block:', targetBlock.clientId);
            
            // Update just this specific block
            wp.data.dispatch('core/block-editor').updateBlockAttributes(
                targetBlock.clientId,
                {
                    content: newContent
                }
            );
            
            // Highlight the updated block
            highlightUpdatedBlock(targetBlock.clientId);
            
            // Show success notification
            wp.data.dispatch('core/notices').createSuccessNotice(
                __('Content updated successfully! The block has been highlighted in the editor.', 'digispot-ai'),
                { 
                    type: 'snackbar', 
                    isDismissible: true,
                    actions: [
                        {
                            label: __('View Block', 'digispot-ai'),
                            onClick: () => {
                                wp.data.dispatch('core/block-editor').selectBlock(targetBlock.clientId);
                            }
                        }
                    ]
                }
            );
            
            console.log('✅ Block updated successfully!');
        } else {
            console.log('❌ No matching block found');
            throw new Error(__('Could not find the target block to update', 'digispot-ai'));
        }
    } catch (error) {
        console.error('Error updating editor content:', error);
        throw error;
    }
}

function findTargetBlock(blocks: any[], originalContent?: string): any | null {
    for (const block of blocks) {
        console.log('🔍 Checking block:', {
            name: block.name,
            clientId: block.clientId,
            hasContent: !!block.attributes?.content
        });
        
        // Check if this is a paragraph block with content
        if (block.name === 'core/paragraph' && block.attributes?.content) {
            const currentContent = block.attributes.content;
            
            console.log('📝 Block content analysis:', {
                blockId: block.clientId,
                currentContent: currentContent.substring(0, 150) + '...',
                originalContent: originalContent?.substring(0, 150) + '...'
            });
            
            if (originalContent) {
                // Clean both contents for comparison (remove HTML tags, extra whitespace)
                const cleanCurrent = currentContent.replace(/<[^>]*>/g, '').trim();
                const cleanOriginal = originalContent.replace(/<[^>]*>/g, '').trim();
                
                console.log('🧼 Cleaned content comparison:', {
                    blockId: block.clientId,
                    cleanCurrent: cleanCurrent.substring(0, 100) + '...',
                    cleanOriginal: cleanOriginal.substring(0, 100) + '...',
                    exactMatch: cleanCurrent === cleanOriginal,
                    containsMatch: cleanCurrent.includes(cleanOriginal),
                    reverseContains: cleanOriginal.includes(cleanCurrent)
                });
                
                // Try multiple matching strategies
                if (cleanCurrent === cleanOriginal || 
                    cleanCurrent.includes(cleanOriginal) ||
                    cleanOriginal.includes(cleanCurrent)) {
                    console.log('✅ FOUND TARGET BLOCK!');
                    return block;
                }
                
                // Additional fallback: check if first 50 characters match
                const currentStart = cleanCurrent.substring(0, 50);
                const originalStart = cleanOriginal.substring(0, 50);
                if (currentStart === originalStart) {
                    console.log('✅ FOUND TARGET BLOCK (by start match)!');
                    return block;
                }
            }
        }
        
        // If block has inner blocks, recursively search them
        if (block.innerBlocks && block.innerBlocks.length > 0) {
            const found = findTargetBlock(block.innerBlocks, originalContent);
            if (found) return found;
        }
    }
    
    console.log('❌ No target block found');
    return null;
}

export function highlightContentChanges(originalContent: string, newContent: string): string {
    // Simple highlighting - wrap changed content in spans
    // This is a basic implementation, can be enhanced later
    if (originalContent === newContent) {
        return newContent;
    }
    
    // For now, just highlight the entire content if it's different
    return `<span style="background-color: rgba(34, 197, 94, 0.2); padding: 2px 4px; border-radius: 3px;">${newContent}</span>`;
}

function highlightUpdatedBlock(blockClientId: string): void {
    try {
        // 1. Select the updated block to focus attention
        wp.data.dispatch('core/block-editor').selectBlock(blockClientId);
        
        // 2. Add temporary highlight styling
        setTimeout(() => {
            console.log('🔍 Searching for block element with ID:', blockClientId);
            
            let blockElement = null;
            
            // Method 1: Search in the main document
            const mainSelectors = [
                `#block-${blockClientId}`,
                `[data-block="${blockClientId}"]`,
                `.wp-block[data-block="${blockClientId}"]`
            ];
            
            for (const selector of mainSelectors) {
                blockElement = document.querySelector(selector);
                if (blockElement) {
                    console.log('✨ Found block element in main document:', selector);
                    break;
                }
            }
            
            // Method 2: Search in the Gutenberg editor iframe (if it exists)
            if (!blockElement) {
                console.log('🔍 Searching in Gutenberg editor iframe...');
                const editorIframes = document.querySelectorAll('iframe[name="editor-canvas"]') as NodeListOf<HTMLIFrameElement>;
                for (const iframe of editorIframes) {
                    try {
                        const iframeDoc = iframe.contentDocument || iframe.contentWindow?.document;
                        if (iframeDoc) {
                            for (const selector of mainSelectors) {
                                blockElement = iframeDoc.querySelector(selector);
                                if (blockElement) {
                                    console.log('✨ Found block element in iframe:', selector);
                                    break;
                                }
                            }
                            if (blockElement) break;
                        }
                    } catch (e) {
                        console.log('Cannot access iframe content:', e);
                    }
                }
            }
            
            // Method 3: Search for the block using WordPress block editor DOM
            if (!blockElement) {
                console.log('🔍 Searching in WordPress block editor areas...');
                const editorAreas = [
                    '.editor-styles-wrapper',
                    '.block-editor-block-list__layout',
                    '.wp-block-post-content',
                    '.editor-post-text-editor',
                    '.edit-post-visual-editor'
                ];
                
                for (const areaSelector of editorAreas) {
                    const area = document.querySelector(areaSelector);
                    if (area) {
                        console.log('🔍 Found editor area:', areaSelector);
                        for (const selector of mainSelectors) {
                            blockElement = area.querySelector(selector);
                            if (blockElement) {
                                console.log('✨ Found block element in editor area:', selector);
                                break;
                            }
                        }
                        if (blockElement) break;
                    }
                }
            }
            
            // Method 4: Try using WordPress internal methods
            if (!blockElement) {
                console.log('🔍 Trying WordPress internal DOM methods...');
                try {
                    // Try to get the block element using WordPress APIs
                    const blockRefs = wp.data.select('core/block-editor').getBlockRefs();
                    if (blockRefs && blockRefs[blockClientId]) {
                        blockElement = blockRefs[blockClientId];
                        console.log('✨ Found block element via WordPress refs');
                    }
                } catch (e) {
                    console.log('WordPress refs method failed:', e);
                }
            }
            
            // Method 5: Final fallback - comprehensive search
            if (!blockElement) {
                console.log('🔍 Final comprehensive search...');
                const allDivs = document.querySelectorAll('div, p, section, article');
                for (const element of allDivs) {
                    if (element.getAttribute('data-block') === blockClientId ||
                        element.getAttribute('id') === `block-${blockClientId}` ||
                        element.getAttribute('id') === blockClientId ||
                        element.getAttribute('data-block-client-id') === blockClientId) {
                        blockElement = element;
                        console.log('✨ Found block element via comprehensive search:', element.tagName);
                        break;
                    }
                }
            }
            
            if (blockElement) {
                console.log('✨ Found block element, adding highlight');
                
                // Add both CSS class and inline styles (for iframe compatibility)
                blockElement.classList.add('digispot-content-updated');
                
                // Add inline styles as backup (works in iframes)
                const originalStyles = {
                    backgroundColor: blockElement.style.backgroundColor,
                    transform: blockElement.style.transform,
                    transition: blockElement.style.transition,
                    border: blockElement.style.border
                };
                
                blockElement.style.backgroundColor = 'rgba(34, 197, 94, 0.4)';
                blockElement.style.transform = 'scale(1.02)';
                blockElement.style.transition = 'all 0.3s ease-in-out';
                blockElement.style.border = '2px solid #22c55e';
                blockElement.style.borderRadius = '6px';
                
                console.log('✨ Inline styles applied for iframe compatibility');
                
                // Remove highlight after 3 seconds
                setTimeout(() => {
                    blockElement.classList.remove('digispot-content-updated');
                    
                    // Restore original styles
                    blockElement.style.backgroundColor = originalStyles.backgroundColor;
                    blockElement.style.transform = originalStyles.transform;
                    blockElement.style.transition = originalStyles.transition;
                    blockElement.style.border = originalStyles.border;
                    blockElement.style.borderRadius = '';
                    
                    console.log('✨ Highlight removed and styles restored');
                }, 3000);
            } else {
                console.log('⚠️ Could not find block element to highlight');
                // Log detailed debugging info
                console.log('🔍 Editor areas found:', document.querySelectorAll('.editor-styles-wrapper, .block-editor-block-list__layout, .wp-block-post-content').length);
                console.log('🔍 Iframes found:', document.querySelectorAll('iframe').length);
                console.log('🔍 Elements with data-block:', document.querySelectorAll('[data-block]').length);
                console.log('🔍 Elements with block in ID:', document.querySelectorAll('[id*="block"]').length);
            }
        }, 1000); // Even longer delay to ensure DOM is fully rendered
        
        console.log('✨ Block selection and highlighting initiated!');
    } catch (error) {
        console.error('Error highlighting block:', error);
    }
} 