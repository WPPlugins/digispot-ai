// Declare WordPress global types
declare const wp: any;

// Import our unified component
import UnifiedSeoPanel from './UnifiedSeoPanel';
import { __ } from '@wordpress/i18n';

// Get WordPress components from globals
const { registerPlugin } = wp.plugins;
const { PluginSidebar, PluginSidebarMoreMenuItem } = wp.editor;
const { createElement, useState, useEffect } = wp.element;

// This panel owns every suggestion type EXCEPT content_length, which belongs
// to the content editor sidebar (both consume the same sessionStorage key).
// A whitelist here would silently ignore types the analysis API also emits
// (e.g. 'title', 'h1'), leaving the user with no feedback after clicking
// "Apply Fix" — the panel simply shows no suggestion box for unmapped types.
const isSeoSuggestion = (issueType: unknown) => issueType !== 'content_length';

// Survives the boot-time unmount/remount: Gutenberg may restore the user's
// persisted sidebar right after ours opens, unmounting the wrapper AFTER it
// consumed the sessionStorage item; the ~1s re-assert then remounts a fresh
// wrapper, which recovers the already-consumed suggestion from here.
let consumedSuggestion: any = null;

// Digispot brand mark (matches includes/assets/images/digispot-ai-logo.svg —
// the old inline icon here was a dark-navy circle from a previous branding).
const DigispotIcon = () => createElement(
    'svg',
    { xmlns: "http://www.w3.org/2000/svg", viewBox: "0 0 346 346", width: 20, height: 20 },
    createElement('rect', { x: 0, y: 0, width: 346, height: 346, rx: 54, fill: "#4E68F0" }),
    createElement('path', {
        fill: "#FFFFFF",
        fillRule: "evenodd",
        d: "M161.4 283.7H103.5V248.8H159.1Q184.1 248.8 200.4 239.4Q216.7 230 224.7 212Q232.7 194.1 232.7 168.6Q232.7 143.2 224.7 125.4Q216.8 107.6 200.8 98.2Q184.7 88.9 160.4 88.9H102.3V54H163.1Q197.3 54 222.1 67.9Q246.9 81.8 260.3 107.5Q273.7 133.2 273.7 168.6Q273.7 204.1 260.3 229.9Q246.8 255.7 221.8 269.7Q196.7 283.7 161.4 283.7ZM124.6 54V283.7H83.7V54Z"
    })
);

// Auto-opens the sidebar when a matching suggestion is pending. This must be
// a sibling of PluginSidebar (always mounted): the sidebar's children only
// mount once it is OPEN, so an effect inside the panel can never auto-open it.
// The pending item stays in sessionStorage here — the panel wrapper consumes
// and removes it when it mounts.
function SuggestionAutoOpener() {
    const postId = wp.data.useSelect((select: any) => select('core/editor').getCurrentPostId(), []);
    useEffect(() => {
        if (!postId) return;
        try {
            const raw = sessionStorage.getItem('digispot_suggestion');
            if (!raw) return;
            const parsed = JSON.parse(raw);
            if (parsed?.pageId !== postId || !isSeoSuggestion(parsed?.issueType)) return;
        } catch (e) {
            sessionStorage.removeItem('digispot_suggestion');
            return;
        }
        // Plugin sidebars are addressed as "<plugin>/<sidebar>" via the
        // general-sidebar API — openPluginSidebar no longer exists on
        // core/edit-post in current WordPress.
        const SIDEBAR = 'digispot-seo-unified/digispot-seo-unified';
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

// Register our unified plugin with Digispot branding
registerPlugin('digispot-seo-unified', {
    icon: DigispotIcon,
    render: () => [
        createElement(SuggestionAutoOpener, { key: 'auto-opener' }),
        createElement(
            PluginSidebarMoreMenuItem,
            {
                key: 'menu-item',
                target: "digispot-seo-unified",
                icon: DigispotIcon
            },
            __('Digispot SEO', 'digispot-ai')
        ),
        createElement(
            PluginSidebar,
            {
                key: 'sidebar',
                name: 'digispot-seo-unified',
                title: __('Digispot SEO', 'digispot-ai'),
                icon: DigispotIcon
            },
            createElement(UnifiedSeoPanelWrapper)
        )
    ]
});

function UnifiedSeoPanelWrapper() {
    const postId = wp.data.select('core/editor').getCurrentPostId();
    const [suggestedFix, setSuggestedFix] = useState(null as any);

    // Consume a pending suggestion exactly once (the old code read storage in
    // the render body without ever removing the item, trapping the user in a
    // sidebar that kept stealing focus). The consumed value is kept in the
    // module-level cache so a boot-time unmount/remount doesn't lose it.
    useEffect(() => {
        if (!postId) return;
        try {
            const raw = sessionStorage.getItem('digispot_suggestion');
            if (raw) {
                const parsed = JSON.parse(raw);
                if (parsed?.pageId === postId && isSeoSuggestion(parsed?.issueType)) {
                    sessionStorage.removeItem('digispot_suggestion');
                    consumedSuggestion = parsed;
                }
            }
        } catch (e) {
            // Corrupt payload — drop it so it can't re-trigger anything.
            sessionStorage.removeItem('digispot_suggestion');
        }
        if (consumedSuggestion?.pageId === postId) {
            setSuggestedFix(consumedSuggestion);
        }
    }, [postId]);

    if (!postId) return createElement('div', {}, __('Loading...', 'digispot-ai'));
    return createElement(UnifiedSeoPanel, { postId, suggested_fix: suggestedFix });
}
