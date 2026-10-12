/**
 * Module-level observable for draft values that live outside `core/editor`:
 * our `_digispot_*` meta fields, schema, and social-unified — none of which
 * are registered post meta with `show_in_rest`, so `wp.data.select('core/editor')`
 * never sees them (see SeoMetaPanel's own local-state comment). SeoMetaPanel
 * and SocialCardsUnified call `set()` from their existing onChange handlers;
 * useLiveScore subscribes so a preview always reflects the latest unsaved
 * value, and seed() primes it with the fetched (saved) values on load so the
 * FIRST preview matches the saved meta rather than treating everything as
 * "cleared".
 */

type DraftState = Record<string, unknown>;

let state: DraftState = {};
const listeners = new Set<() => void>();

function notify() {
    listeners.forEach((fn) => fn());
}

export const draftStore = {
    get(key: string): unknown {
        return state[key];
    },
    all(): DraftState {
        return state;
    },
    set(key: string, value: unknown): void {
        state = { ...state, [key]: value };
        notify();
    },
    /** Bulk-set without individually notifying per key (initial load). */
    seed(initial: DraftState): void {
        state = { ...state, ...initial };
        notify();
    },
    subscribe(fn: () => void): () => void {
        listeners.add(fn);
        return () => listeners.delete(fn);
    },
};
