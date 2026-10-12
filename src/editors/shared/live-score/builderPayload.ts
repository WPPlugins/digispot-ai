import type { LiveScorePayload } from '../../../lib/live-score/types';
import type { EditorBridge } from '../EditorBridge';

/** The live-score payload's `builder` part, or undefined outside a builder. */
export function builderPayload(bridge: EditorBridge): LiveScorePayload['builder'] {
    if (!bridge.builderId) return undefined;
    const part: NonNullable<LiveScorePayload['builder']> = { id: bridge.builderId, data: bridge.builderDraft?.() ?? null };
    if (bridge.builderRevision) {
        part.revision = bridge.builderRevision();
    }
    return part;
}

/** Everything a bridge change event can alter in the payload; a new key means re-score. */
export function editorChangeKey(bridge: EditorBridge): string {
    const snap = bridge.snapshot();
    return JSON.stringify([
        snap.title,
        snap.content,
        snap.excerpt,
        snap.slug,
        snap.status,
        snap.featured_media,
        (snap.editorMeta as any)?._digispot_social_unified,
        builderPayload(bridge) ?? null,
    ]);
}
