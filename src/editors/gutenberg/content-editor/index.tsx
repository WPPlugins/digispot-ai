// Declare WordPress global types
declare const wp: any;

// Import our components
import ContentEditor from './ContentEditor';
import { __ } from '@wordpress/i18n';

// Get WordPress components from globals
const { registerPlugin } = wp.plugins;
const { PluginSidebar } = wp.editor;
const { createElement, useState, useEffect } = wp.element;

// Create a wrapper component that doesn't use hooks directly
function ContentEditorWrapper(props: { postId: number, suggested_fix?: any }) {
    return createElement(ContentEditor, props);
}

// Always-mounted sibling that auto-opens the sidebar for pending content
// suggestions — PluginSidebar children only mount once the sidebar is open,
// so the open trigger cannot live inside the panel itself. The item stays in
// sessionStorage; the panel consumes and removes it on mount.
function ContentSuggestionAutoOpener() {
    const postId = wp.data.useSelect((select: any) => select('core/editor').getCurrentPostId(), []);
    useEffect(() => {
        if (!postId) return;
        try {
            const raw = sessionStorage.getItem('digispot_suggestion');
            if (!raw) return;
            const parsed = JSON.parse(raw);
            if (parsed?.pageId !== postId || parsed?.issueType !== 'content_length') return;
        } catch (e) {
            sessionStorage.removeItem('digispot_suggestion');
            return;
        }
        // Plugin sidebars are addressed as "<plugin>/<sidebar>" via the
        // general-sidebar API — openPluginSidebar no longer exists on
        // core/edit-post in current WordPress.
        const SIDEBAR = 'digispot-content-editor-sidebar/digispot-content-editor-sidebar';
        const openSidebar = () => {
            if (wp.data.select('core/edit-post')?.getActiveGeneralSidebarName?.() !== SIDEBAR) {
                wp.data.dispatch('core/edit-post')?.openGeneralSidebar?.(SIDEBAR);
            }
        };
        // Open now, and re-assert once shortly after: Gutenberg restores the
        // user's persisted sidebar during boot, which would otherwise replace
        // ours right after we open it.
        openSidebar();
        const reassert = setTimeout(openSidebar, 1000);
        return () => clearTimeout(reassert);
    }, [postId]);
    return null;
}

// Register our plugin using WordPress's registerPlugin
registerPlugin('digispot-content-editor-sidebar', {
    render: () => [
        createElement(ContentSuggestionAutoOpener, { key: 'auto-opener' }),
        createElement(PluginSidebar, {
            key: 'sidebar',
            name: 'digispot-content-editor-sidebar',
            title: __('Digispot Content Editor', 'digispot-ai'),
            icon: 'edit'
        }, createElement(PostContentEditorSidebar))
    ]
});

// Survives the boot-time unmount/remount (see unified-panel): the consumed
// suggestion is cached at module level so it isn't lost if Gutenberg's
// persisted-sidebar restore briefly unmounts the panel.
let consumedContentSuggestion: any = null;

function PostContentEditorSidebar() {
    const postId = wp.data.select('core/editor').getCurrentPostId();
    const [suggestedFix, setSuggestedFix] = useState(null as any);

    // Consume a pending content suggestion exactly once (see unified-panel:
    // reading + dispatching in the render body re-fired on every re-render
    // because the sessionStorage item was never removed).
    useEffect(() => {
        if (!postId) return;
        try {
            const raw = sessionStorage.getItem('digispot_suggestion');
            if (raw) {
                const parsed = JSON.parse(raw);
                // Only content-related suggestions belong to this sidebar.
                if (parsed?.pageId === postId && parsed?.issueType === 'content_length') {
                    sessionStorage.removeItem('digispot_suggestion');
                    consumedContentSuggestion = parsed;
                }
            }
        } catch (e) {
            sessionStorage.removeItem('digispot_suggestion');
        }
        if (consumedContentSuggestion?.pageId === postId) {
            setSuggestedFix(consumedContentSuggestion);
        }
    }, [postId]);

    if (!postId) return createElement('div', {}, __('Loading...', 'digispot-ai'));
    return createElement(ContentEditorWrapper, { postId, suggested_fix: suggestedFix });
}