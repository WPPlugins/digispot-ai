// Get React (via wp.element) and WordPress data from the global.
declare const wp: any;

import type { EditorBridge } from '../shared/EditorBridge';

/**
 * The Gutenberg implementation of EditorBridge — the `core/editor` reads and
 * dispatches that used to live inline in UnifiedSeoPanel.tsx and
 * useLiveScore.ts, moved here so SeoPanelCore/useLiveScore never touch
 * `wp.data` directly (see EditorBridge's docblock).
 */
export function gutenbergBridge(postId: number): EditorBridge {
    const editor = () => wp.data.select('core/editor');
    const postType: string = editor()?.getCurrentPostType() || '';

    return {
        kind: 'gutenberg',
        postId,
        postType,

        snapshot() {
            const ed = editor();
            const content = ed && typeof ed.getEditedPostContent === 'function'
                ? ed.getEditedPostContent()
                : ed?.getEditedPostAttribute('content') || '';
            return {
                title: ed?.getEditedPostAttribute('title') || '',
                content,
                excerpt: ed?.getEditedPostAttribute('excerpt') || '',
                slug: ed?.getEditedPostAttribute('slug') || '',
                status: ed?.getEditedPostAttribute('status') || '',
                featured_media: ed?.getEditedPostAttribute('featured_media') || 0,
                editorMeta: ed?.getEditedPostAttribute('meta') || {},
            };
        },

        // Fires on every wp.data store change — the caller (useLiveScore) is
        // responsible for deciding whether anything it cares about actually
        // changed, same as the pre-extraction inline subscribe() did.
        subscribe(cb: () => void) {
            return wp.data.subscribe(cb);
        },

        // Save edge-detection (saving -> not saving -> succeeded) — the same
        // logic that used to live inline in useLiveScore's own save-reconcile
        // effect, moved here so useLiveScore only needs bridge.onSaved().
        onSaved(cb: () => void) {
            let wasSaving = false;
            return wp.data.subscribe(() => {
                const ed = editor();
                if (!ed) return;
                const isSaving = ed.isSavingPost() && !ed.isAutosavingPost();
                if (isSaving) {
                    wasSaving = true;
                    return;
                }
                if (wasSaving) {
                    wasSaving = false;
                    if (ed.didPostSaveRequestSucceed()) cb();
                }
            });
        },

        isSaving() {
            const ed = editor();
            return !!ed && ed.isSavingPost() && !ed.isAutosavingPost();
        },

        notify(kind: 'success' | 'error' | 'info', message: string) {
            const dispatch = wp.data.dispatch('core/notices');
            if (!dispatch) return;
            const options = { type: 'snackbar', isDismissible: true };
            if (kind === 'success') dispatch.createSuccessNotice(message, options);
            else if (kind === 'error') dispatch.createErrorNotice(message, options);
            else dispatch.createNotice('info', message, options);
        },

        async applyTitle(text: string) {
            // The page's H1 is a level-1 Heading block when the content has one
            // (many block themes hide the title); otherwise the post title.
            const find = (blocks: any[]): any => {
                for (const b of blocks || []) {
                    if (b?.name === 'core/heading' && Number(b.attributes?.level) === 1) return b;
                    const inner = find(b?.innerBlocks);
                    if (inner) return inner;
                }
                return null;
            };
            const h1 = find(wp.data.select('core/block-editor')?.getBlocks?.() ?? []);
            if (h1) {
                wp.data.dispatch('core/block-editor').updateBlockAttributes(h1.clientId, { content: text });
                return;
            }
            wp.data.dispatch('core/editor').editPost({ title: text });
        },

        insertHtmlBlock(html: string) {
            if (!wp.blocks) return;
            const block = wp.blocks.createBlock('core/paragraph', { content: html });
            wp.data.dispatch('core/editor').insertBlocks(block);
        },

        savePost() {
            wp.data.dispatch('core/editor').savePost();
        },
    };
}
