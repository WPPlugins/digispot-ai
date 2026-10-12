// Elementor globals (loaded by Elementor itself, not by our bundle).
declare const elementor: any;
declare const $e: any;

import type { EditorBridge } from '../../shared/EditorBridge';
import { __ } from '@wordpress/i18n';

/**
 * Verified against the installed Elementor 3.33.2 in a live editor session
 * (elementor.documents.getCurrent().container walk, elementor.elements.toJSON(),
 * $e.run('document/elements/settings', …) round-tripped an actual widget
 * title). elementor.saver.isSaving is not a function in this version —
 * isSaving() below degrades to false rather than throwing, same as the
 * optional-chaining fallback the spec calls for.
 */
export function elementorBridge(postId: number, postType: string): EditorBridge {
    let lastSavedAt = 0;

    function currentContainer(): any {
        const doc = elementor.documents?.getCurrent?.();
        return doc ? doc.container : null;
    }

    /** Depth-first search for the first heading widget container with header_size h1. */
    function findFirstH1Container(container: any, depth = 0): any {
        if (!container || depth > 12) return null;
        if (container.model?.get('widgetType') === 'heading' && container.settings?.get('header_size') === 'h1') {
            return container;
        }
        const children = container.children || [];
        for (const child of children) {
            const found = findFirstH1Container(child, depth + 1);
            if (found) return found;
        }
        return null;
    }

    return {
        kind: 'builder',
        builderId: 'elementor',
        postId,
        postType,

        snapshot() {
            return {
                title: elementor.settings?.page?.model?.get('post_title') || '',
                // The builder's own content is scored server-side via
                // builderDraft() — never through this field for a builder.
                content: '',
                excerpt: '',
                slug: '',
                status: '',
                featured_media: 0,
                editorMeta: {},
            };
        },

        builderDraft() {
            try {
                return elementor.elements?.toJSON?.({ remove: ['default'] }) ?? null;
            } catch (e) {
                return null;
            }
        },

        subscribe(cb: () => void) {
            elementor.channels.editor.on('change', cb);
            elementor.channels.data.on('element:after:add element:after:remove', cb);
            return () => {
                elementor.channels.editor.off('change', cb);
                elementor.channels.data.off('element:after:add element:after:remove', cb);
            };
        },

        onSaved(cb: () => void) {
            const wrapped = () => {
                // Dedupe within 500ms so one save runs the live-score
                // reconcile once.
                const now = Date.now();
                if (now - lastSavedAt < 500) return;
                lastSavedAt = now;
                cb();
            };
            // Real saves only: "Save Draft" on a published page is an autosave
            // (status 'autosave'), and the live page's SEO meta must wait for Update.
            const events = ['publish', 'private', 'future', 'pending', 'draft'].map((st) => 'after:save:' + st);
            events.forEach((ev) => elementor.saver?.on?.(ev, wrapped));
            return () => {
                events.forEach((ev) => elementor.saver?.off?.(ev, wrapped));
            };
        },

        isSaving() {
            return elementor.saver?.isSaving?.() ?? false;
        },

        notify(_kind: 'success' | 'error' | 'info', message: string) {
            elementor.notifications?.showToast?.({ message });
        },

        async applyTitle(text: string) {
            const container = currentContainer();
            const h1 = container ? findFirstH1Container(container) : null;
            if (h1) {
                $e.run('document/elements/settings', { container: h1, settings: { title: text } });
            } else {
                elementor.notifications?.showToast?.({ message: __('Add a Heading widget set to H1, then apply this fix again.', 'digispot-ai') });
            }
        },

        // No builder-neutral insertion point inside Elementor either —
        // content-type AI fixes stay hidden here too (insertHtmlBlock absent).
    };
}
