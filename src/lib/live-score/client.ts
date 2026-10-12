/**
 * Live-score client: debounces edits, fingerprints the payload so an
 * unchanged draft (cursor move, focus change) never sends a request, aborts
 * an in-flight request on a new edit, retries a 429 after retry_after_ms,
 * backs off on a slow host, and keeps the last good result on failure.
 * Plain fetch (not wp.apiRequest — no AbortController support there).
 */
import type { LivePreviewResponse, LiveScorePayload } from './types';
import { __, _x, sprintf } from '@wordpress/i18n';

export type LiveScoreListener = (event: LiveScoreEvent) => void;

export type LiveScoreEvent =
    | { type: 'checking' }
    | { type: 'result'; data: LivePreviewResponse }
    | { type: 'error'; message: string };

export interface LiveScoreClientOptions {
    postId: number;
    restRoot: string; // e.g. https://site/wp-json/digispot-ai/v1/
    nonce: string;
    debounceMs?: number;
    minIntervalMs?: number;
}

/** FNV-1a over the JSON-stringified payload — cheap, stable, no crypto dependency. */
function fingerprint(payload: LiveScorePayload): string {
    const json = JSON.stringify(payload);
    let hash = 0x811c9dc5;
    for (let i = 0; i < json.length; i++) {
        hash ^= json.charCodeAt(i);
        hash = Math.imul(hash, 0x01000193);
    }
    return (hash >>> 0).toString(16);
}

export function createLiveScoreClient(opts: LiveScoreClientOptions) {
    const baseDebounce = opts.debounceMs ?? 800;
    const minInterval = opts.minIntervalMs ?? 1000;

    let debounceMs = baseDebounce;
    let fastStreak = 0;
    let timer: ReturnType<typeof setTimeout> | null = null;
    let controller: AbortController | null = null;
    let lastFingerprint = '';
    let lastSentAt = 0;
    let destroyed = false;
    const listeners = new Set<LiveScoreListener>();

    function emit(event: LiveScoreEvent) {
        listeners.forEach((l) => l(event));
    }

    function url() {
        const root = opts.restRoot.endsWith('/') ? opts.restRoot : opts.restRoot + '/';
        return `${root}seo-audit/preview`;
    }

    async function send(payload: LiveScorePayload) {
        if (controller) controller.abort();
        controller = new AbortController();
        const fp = payload.fingerprint || '';
        lastSentAt = Date.now();

        emit({ type: 'checking' });
        const startedAt = performance.now();

        try {
            const res = await fetch(url(), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': opts.nonce },
                body: JSON.stringify(payload),
                signal: controller.signal,
                credentials: 'same-origin',
            });

            if (429 === res.status) {
                let retryAfterMs = 600;
                try {
                    const body = await res.json();
                    retryAfterMs = Number(body?.data?.retry_after_ms || body?.retry_after_ms || retryAfterMs);
                } catch {
                    /* ignore */
                }
                setTimeout(() => {
                    if (!destroyed) send(payload);
                }, retryAfterMs);
                return;
            }

            if (!res.ok) {
                const body = await res.json().catch(() => null);
                emit({ type: 'error', message: body?.message || sprintf(_x('Request failed (%s)', '%s: status', 'digispot-ai'), res.status) });
                return;
            }

            const data: LivePreviewResponse = await res.json();
            if (data.fingerprint && data.fingerprint !== fp) {
                // A newer request already superseded this one; drop a stale reply.
                return;
            }

            const roundTrip = performance.now() - startedAt;
            adjustDebounce(data.elapsed_ms, roundTrip);

            lastFingerprint = fp;
            emit({ type: 'result', data });
        } catch (err: unknown) {
            if (err instanceof DOMException && err.name === 'AbortError') return;
            emit({ type: 'error', message: __('Network error', 'digispot-ai') });
            // One automatic retry after 5s, then wait for the next edit.
            setTimeout(() => {
                if (!destroyed) send(payload);
            }, 5000);
        }
    }

    function adjustDebounce(serverMs: number, roundTripMs: number) {
        if (serverMs > 1500 || roundTripMs > 2500) {
            debounceMs = Math.min(4000, Math.max(debounceMs, baseDebounce) * 2);
            fastStreak = 0;
        } else {
            fastStreak++;
            if (fastStreak >= 3 && debounceMs > baseDebounce) {
                debounceMs = Math.max(baseDebounce, Math.round(debounceMs / 2));
                fastStreak = 0;
            }
        }
    }

    function schedule(buildPayload: () => LiveScorePayload) {
        if (destroyed) return;
        if (timer) clearTimeout(timer);
        timer = setTimeout(() => {
            timer = null;
            const payload = buildPayload();
            const fp = fingerprint(payload);
            if (fp === lastFingerprint) return; // nothing actually changed
            payload.fingerprint = fp;

            const sinceLast = Date.now() - lastSentAt;
            if (sinceLast < minInterval) {
                setTimeout(() => send(payload), minInterval - sinceLast);
            } else {
                send(payload);
            }
        }, debounceMs);
    }

    function cancel() {
        if (timer) {
            clearTimeout(timer);
            timer = null;
        }
        if (controller) {
            controller.abort();
            controller = null;
        }
    }

    function subscribe(listener: LiveScoreListener) {
        listeners.add(listener);
        return () => listeners.delete(listener);
    }

    function destroy() {
        destroyed = true;
        cancel();
        listeners.clear();
    }

    return { schedule, cancel, subscribe, destroy };
}

export type LiveScoreClient = ReturnType<typeof createLiveScoreClient>;

export interface ReconcileSavedScoreOptions {
    restRoot: string;
    nonce: string;
    postId: number;
    /** An analysis is "fresh enough" once its last_analyzed is at or after this epoch ms — each caller computes its own reference point. */
    since: number;
    /** Called once, with the freshest known overall_score, or null when the poll gave up without ever reading one (network failure, or a response with no numeric score) — callers should leave any previously-shown score alone on null. */
    onDone: (score: number | null) => void;
    maxAttempts?: number;
    intervalMs?: number;
}

/**
 * Shared "did the save actually get re-analyzed yet" poll, used by Gutenberg,
 * Classic and the builder dock (useLiveScore.ts and the Classic editor
 * metabox, editors/classic/main.ts) — previously two near-identical
 * implementations. Kicks the queue once (best-effort — cron picks it up
 * either way), then polls GET /seo-audit/analysis/{postId} every
 * `intervalMs` up to `maxAttempts` times until its last_analyzed is at or
 * after `since`.
 */
export function reconcileSavedScore(opts: ReconcileSavedScoreOptions): void {
    const root = opts.restRoot.endsWith('/') ? opts.restRoot : opts.restRoot + '/';
    const maxAttempts = opts.maxAttempts ?? 10;
    const intervalMs = opts.intervalMs ?? 3000;
    const headers: Record<string, string> = { 'X-WP-Nonce': opts.nonce };

    fetch(`${root}seo-audit/queue/process-batch`, { method: 'POST', headers }).catch(() => {
        /* cron will still pick it up */
    });

    let attempts = 0;
    const poll = () => {
        attempts++;
        fetch(`${root}seo-audit/analysis/${opts.postId}`, { headers })
            .then((res) => (res.ok ? res.json() : Promise.reject(new Error(String(res.status)))))
            .then((data: any) => {
                // last_analyzed is site-local time; last_analyzed_gmt is UTC.
                const stamp = data?.last_analyzed_gmt || data?.last_analyzed;
                const lastAnalyzed = stamp ? Date.parse(String(stamp).replace(' ', 'T') + 'Z') : 0;
                if (lastAnalyzed >= opts.since || attempts >= maxAttempts) {
                    opts.onDone(typeof data?.overall_score === 'number' ? data.overall_score : null);
                } else {
                    setTimeout(poll, intervalMs);
                }
            })
            .catch(() => {
                if (attempts < maxAttempts) {
                    setTimeout(poll, intervalMs);
                } else {
                    opts.onDone(null);
                }
            });
    };
    setTimeout(poll, intervalMs); // give the queue a moment to actually run
}
