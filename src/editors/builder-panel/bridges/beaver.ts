// Beaver Builder globals (loaded by Beaver Builder itself, not by our bundle).
declare const FLBuilder: any;

import type { EditorBridge } from '../../shared/EditorBridge';

/**
 * Verified against the installed beaver-builder-lite-version 2.11.0.6 in a
 * live editor session (FLBuilder.addHook and FLBuilder.alert both exist as
 * functions). Beaver is server-authoritative — a fix's H1/text write
 * goes straight to the server (POST /update-content, then the executor's
 * set_h1()/patch_text() adapter dispatch) and the layout re-renders from the
 * DB, so applyTitle() posts directly rather than editing a client-side model
 * the way Elementor's bridge does.
 */
const DRAFT_CHANGE_HOOKS = ['didSaveNodeSettingsComplete', 'didPublishLayout', 'didDiscardChanges'];

// FLBuilder.addHook() returns its own unsubscribe function (2.11);
// removeHook() takes (name, callback), not addHook()'s return value.
function addHooks(hooks: string[], cb: () => void): () => void {
    const offs = hooks.map((hook) => FLBuilder.addHook(hook, cb));
    return () => {
        offs.forEach((off: unknown, i: number) => {
            if (typeof off === 'function') {
                off();
            } else if (typeof FLBuilder.removeHook === 'function') {
                FLBuilder.removeHook(hooks[i], cb);
            }
        });
    };
}

export function beaverBridge(postId: number, postType: string): EditorBridge {
    // Registered before any subscribe() so FLBuilder (which runs hooks in
    // registration order) bumps the revision before subscribers read it.
    let revision = 0;
    DRAFT_CHANGE_HOOKS.forEach((hook) => FLBuilder.addHook(hook, () => { revision++; }));

    return {
        kind: 'builder',
        builderId: 'beaver-builder',
        postId,
        postType,

        snapshot() {
            return {
                title: document.title || '',
                // The builder's own content is scored server-side — Beaver
                // reads its own _fl_builder_draft rather than trusting a
                // client payload (see builderDraft() below).
                content: '',
                excerpt: '',
                slug: '',
                status: '',
                featured_media: 0,
                editorMeta: {},
            };
        },

        // Beaver is server-authoritative: the adapter reads _fl_builder_draft
        // itself, so the client never needs to send its own copy.
        builderDraft() {
            return [];
        },

        // builderDraft() is always [], so this is what makes each saved
        // layout edit a new live-score request.
        builderRevision() {
            return revision;
        },

        subscribe(cb: () => void) {
            return addHooks(DRAFT_CHANGE_HOOKS, cb);
        },

        onSaved(cb: () => void) {
            return addHooks(['didSaveNodeSettingsComplete', 'didPublishLayout'], cb);
        },

        isSaving() {
            return false;
        },

        notify(_kind: 'success' | 'error' | 'info', message: string) {
            FLBuilder.alert?.(message);
        },

        async applyTitle(text: string) {
            const wp = (window as any).wp;
            await wp.apiRequest({
                path: '/digispot-ai/v1/update-content',
                method: 'POST',
                data: { id: postId, type: postType, changes: { h1: text } },
            });
            // Re-render the layout from the just-updated DB (server-authoritative).
            if (typeof FLBuilder._updateLayout === 'function') {
                FLBuilder._updateLayout();
            }
        },

        // No builder-neutral insertion point in Beaver either — content-type
        // AI fixes stay hidden here too (insertHtmlBlock absent).
    };
}
