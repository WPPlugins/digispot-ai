// Get React (via wp.element) from the global.
declare const wp: any;
const { useState, useEffect, useRef, useCallback } = wp.element;

import { createLiveScoreClient, reconcileSavedScore } from '../../../lib/live-score/client';
import type { LiveScoreClient } from '../../../lib/live-score/client';
import { evaluateInstantHints } from '../../../lib/live-score/instantRules';
import type { DraftSnapshot } from '../../../lib/live-score/instantRules';
import type { InstantHint, LivePreviewResponse, LiveScorePayload, LiveScoreState, LiveScoreBootstrap } from '../../../lib/live-score/types';
import { draftStore } from './draftStore';
import { builderPayload, editorChangeKey } from './builderPayload';
import { collectAcfFields } from '../../../lib/live-score/acf';
import type { EditorBridge } from '../EditorBridge';

interface UseLiveScoreResult {
    state: LiveScoreState;
    result: LivePreviewResponse | null;
    hints: InstantHint[];
    savedScore: number | null;
    lastError: string | null;
    refresh: () => void;
}

function countWords(html: string): number {
    const text = String(html || '').replace(/<[^>]+>/g, ' ');
    return text.trim().length ? text.trim().split(/\s+/).length : 0;
}

function firstParagraph(html: string): string {
    const m = String(html || '').match(/<p[^>]*>(.*?)<\/p>/is);
    return m ? m[1].replace(/<[^>]+>/g, ' ').trim() : '';
}

/**
 * Shared across every editor (Gutenberg and the Elementor/Beaver
 * dock) — everything editor-specific comes through `bridge`
 * (src/editors/shared/EditorBridge.ts) instead of `wp.data`/`core/editor`
 * directly.
 */
export function useLiveScore(bridge: EditorBridge): UseLiveScoreResult {
    const postId = bridge.postId;
    const bootstrap: LiveScoreBootstrap | undefined = (window as any).digispotLiveScore;
    const enabled = !!bootstrap?.enabled;

    // wp.element's hooks are typed `any` (declare const wp: any), so generic
    // type arguments aren't accepted on the call — annotate the destructured
    // tuples/variables instead.
    const [state, setState]: [LiveScoreState, (s: LiveScoreState | ((prev: LiveScoreState) => LiveScoreState)) => void] = useState(enabled ? 'idle' : 'disabled');
    const [result, setResult]: [LivePreviewResponse | null, (r: LivePreviewResponse | null) => void] = useState(null);
    const [hints, setHints]: [InstantHint[], (h: InstantHint[]) => void] = useState([]);
    const [lastError, setLastError]: [string | null, (e: string | null) => void] = useState(null);
    const [savedScore, setSavedScore]: [number | null, (s: number | null) => void] = useState(null);
    const clientRef: { current: LiveScoreClient | null } = useRef(null);

    const buildPayload = useCallback((): LiveScorePayload => {
        const snap = bridge.snapshot();
        const seoMeta: Record<string, any> = (draftStore.get('seoMeta') as Record<string, any>) || {};
        // _digispot_social_unified IS registered post meta (show_in_rest), so
        // Gutenberg's snapshot().editorMeta already reflects SocialCardsUnified's
        // edits directly.
        const editorMeta = snap.editorMeta || {};

        const payload: LiveScorePayload = {
            post_id: postId,
            title: snap.title,
            content: snap.content,
            excerpt: snap.excerpt,
            slug: snap.slug,
            status: snap.status,
            featured_media: snap.featured_media,
            meta: {
                _digispot_meta_title: seoMeta._digispot_meta_title ?? '',
                _digispot_meta_description: seoMeta._digispot_meta_description ?? '',
                _digispot_focus_keyword: seoMeta._digispot_focus_keyword ?? '',
                _digispot_canonical_url: seoMeta._digispot_canonical_url ?? '',
                _digispot_meta_robots: seoMeta._digispot_meta_robots ?? 'index,follow',
                _digispot_social_unified: (editorMeta as any)._digispot_social_unified ?? {},
            },
            schema: {
                schema_mode: seoMeta._digispot_schema_mode ?? 'site_and_page',
                schema_type: seoMeta._digispot_schema_type ?? '',
                auto_generate: seoMeta._digispot_auto_generate_schema !== false,
                page_level_schema: seoMeta._digispot_auto_generate_schema === false ? (seoMeta._digispot_schema_markup?.page_level_schema ?? '') : '',
                fields: seoMeta._digispot_schema_fields ?? {},
            },
            // ACF renders on the classic/Gutenberg edit screen only — a
            // builder's own editor page has no ACF metabox to read.
            acf: bridge.kind === 'gutenberg' ? collectAcfFields() : [],
        };

        const builder = builderPayload(bridge);
        if (builder) {
            payload.builder = builder;
        }

        return payload;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [postId, bridge]);

    // Build the client once per post.
    useEffect(() => {
        if (!enabled) return;
        const client = createLiveScoreClient({
            postId,
            restRoot: bootstrap!.restRoot,
            nonce: bootstrap!.nonce,
            debounceMs: bootstrap!.debounceMs || 800,
        });
        clientRef.current = client;
        const unsubscribe = client.subscribe((event) => {
            if (event.type === 'checking') {
                setState((s: LiveScoreState) => (s === 'saving' ? s : 'checking'));
            } else if (event.type === 'result') {
                setResult(event.data);
                setState('live');
                setLastError(null);
            } else if (event.type === 'error') {
                setLastError(event.message);
                setState('error');
            }
        });
        return () => {
            unsubscribe();
            client.destroy();
            clientRef.current = null;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [postId, enabled]);

    const schedule = useCallback(() => {
        clientRef.current?.schedule(buildPayload);
    }, [buildPayload]);

    // Editor content/title/excerpt/slug/status/featured-image (+ builder
    // draft) changes.
    useEffect(() => {
        if (!enabled) return;
        let lastKey = '';
        const unsubscribe = bridge.subscribe(() => {
            if (bridge.isSaving()) return;
            const key = editorChangeKey(bridge);
            if (key !== lastKey) {
                lastKey = key;
                schedule();
            }
        });
        return unsubscribe;
    }, [enabled, schedule, bridge]);

    // Meta-panel edits (focus keyword, meta title/description, schema, …).
    useEffect(() => {
        if (!enabled) return;
        return draftStore.subscribe(schedule);
    }, [enabled, schedule]);

    // ACF field edits, when ACF is present in the DOM (Gutenberg only).
    useEffect(() => {
        if (!enabled || bridge.kind !== 'gutenberg') return;
        const w = window as any;
        if (!w.jQuery) return;
        const onChange = () => schedule();
        w.jQuery(document).on('change.digispotLiveScore input.digispotLiveScore', '.acf-field', onChange);
        if (w.acf && typeof w.acf.addAction === 'function') {
            w.acf.addAction('wysiwyg_tinymce_init', (ed: any) => {
                if (ed && typeof ed.on === 'function') ed.on('keyup change', onChange);
            });
        }
        return () => {
            w.jQuery(document).off('change.digispotLiveScore input.digispotLiveScore', '.acf-field', onChange);
        };
    }, [enabled, schedule, bridge.kind]);

    // Instant (zero-latency) hints — pure client-side, never a score.
    // Gutenberg only: instant_rules() thresholds are authored against
    // core/editor field names and have no builder-draft equivalent yet.
    useEffect(() => {
        if (!enabled || bridge.kind !== 'gutenberg') return;
        const evaluate = () => {
            const snap = bridge.snapshot();
            const seoMeta: Record<string, any> = (draftStore.get('seoMeta') as Record<string, any>) || {};
            const snapshot: DraftSnapshot = {
                meta_title: seoMeta._digispot_meta_title || snap.title || '',
                meta_description: seoMeta._digispot_meta_description || '',
                slug: snap.slug || '',
                first_paragraph: firstParagraph(snap.content),
                content_words: countWords(snap.content),
                post_type: bootstrap!.postType,
            };
            setHints(evaluateInstantHints(bootstrap!.instantRules || [], snapshot, seoMeta._digispot_focus_keyword || ''));
        };
        evaluate();
        const unsubEditor = bridge.subscribe(evaluate);
        const unsubDraft = draftStore.subscribe(evaluate);
        return () => {
            unsubEditor();
            unsubDraft();
        };
    }, [enabled, bridge]);

    // Save reconciliation: drive the queue once, then poll for the fresh row.
    useEffect(() => {
        if (!enabled) return;
        return bridge.onSaved(reconcileAfterSave);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [enabled, postId, bridge]);

    function reconcileAfterSave() {
        setState('saving');
        reconcileSavedScore({
            restRoot: bootstrap!.restRoot,
            nonce: bootstrap!.nonce,
            postId,
            since: Date.now(),
            onDone: (score) => {
                // null = no fresh info (network failure, or a response with
                // no numeric score) — keep whatever savedScore was showing.
                if (typeof score === 'number') setSavedScore(score);
                setState('saved');
            },
        });
    }

    const refresh = useCallback(() => schedule(), [schedule]);

    return { state, result, hints, savedScore, lastError, refresh };
}
