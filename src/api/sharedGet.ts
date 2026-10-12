/**
 * Shared transport for plugin GET requests.
 *
 * Every plugin REST request pays a full WordPress boot (all active plugins'
 * `init`), usually 200-500 ms, while our endpoints answer in a few ms. Screens
 * read 10-40 endpoints, so they were spending seconds booting WordPress and
 * queueing behind each other on the PHP workers. This module:
 *
 * - batches GETs issued together into a few POST /batch calls (each request
 *   still runs its own route and permission check on the server), and falls
 *   back to normal requests if the batch call fails;
 * - shares one request between callers asking for the same URL at once;
 * - keeps a few slow-changing status reads for a short time so moving between
 *   screens does not ask again. Any write clears them.
 *
 * Callers still receive a normal `Response` per request.
 */

import { getDefaultHeaders, pluginRestUrl } from './apiConfig';

interface Snapshot {
    status: number;
    statusText: string;
    headers: Record<string, string>;
    body: string;
}

interface Pending {
    key: string;
    resolve: (s: Snapshot) => void;
    reject: (e: unknown) => void;
}

const BATCH_WINDOW_MS = 10;
const BATCH_SIZE = 8;
const SHORT_CACHE_MS = 15000;

/** Live calls to Google or the Digispot server, and downloads: never held up by (or holding up) other reads. */
const UNBATCHED: RegExp[] = [
    /^\/cloud\/(?!status$|keywords\/pages\b|keywords\/site-map$)/,
    /^\/google\/[^/?]+\/properties/,
    /^\/google\/gbp\/(accounts|locations)/,
    /pagespeed/,
    /export|download/,
];

/** Status reads several screens repeat; safe to reuse briefly because every write clears them. */
const SHORT_CACHED: RegExp[] = [
    /^\/google\/connection-status$/,
    /^\/google\/status\/(gsc|analytics|gbp)$/,
    /^\/cloud\/status$/,
    /^\/onboarding$/,
    /^\/migration\/sources$/,
];

const inflight = new Map<string, Promise<Snapshot>>();
const shortCache = new Map<string, { at: number; snap: Snapshot }>();
let generation = 0;
let queue: Pending[] = [];
let timer: ReturnType<typeof setTimeout> | null = null;
let batchUnavailable = false;

function normalize(endpoint: string): string {
    const raw = endpoint.startsWith('/') ? endpoint : `/${endpoint}`;
    return raw.replace(/[?&]+$/, '');
}

const NULL_BODY = new Set([101, 204, 205, 304]);

function toResponse(s: Snapshot): Response {
    return new Response(NULL_BODY.has(s.status) ? null : s.body, {
        status: s.status,
        statusText: s.statusText,
        headers: s.headers,
    });
}

async function fetchSnapshot(key: string): Promise<Snapshot> {
    const res = await fetch(pluginRestUrl(key), { cache: 'no-store', headers: getDefaultHeaders() });
    const headers: Record<string, string> = {};
    res.headers.forEach((v, k) => {
        headers[k] = v;
    });
    return { status: res.status, statusText: res.statusText, headers, body: await res.text() };
}

function sendSeparately(items: Pending[]): void {
    for (const it of items) {
        fetchSnapshot(it.key).then(it.resolve, it.reject);
    }
}

async function sendBatch(items: Pending[]): Promise<void> {
    if (items.length === 1 || batchUnavailable) {
        sendSeparately(items);
        return;
    }
    try {
        const res = await fetch(pluginRestUrl('/batch'), {
            method: 'POST',
            cache: 'no-store',
            headers: getDefaultHeaders(),
            body: JSON.stringify({ requests: items.map((it) => ({ path: it.key })) }),
        });
        if (res.status === 404) {
            // Older server code without the batch route.
            batchUnavailable = true;
        }
        if (!res.ok) {
            throw new Error();
        }
        const data = (await res.json()) as { responses?: Array<{ status: number; headers?: Record<string, string>; body: unknown }> };
        const out = data?.responses;
        if (!Array.isArray(out) || out.length !== items.length) {
            throw new Error();
        }
        items.forEach((it, i) => {
            const r = out[i];
            const headers: Record<string, string> = { 'content-type': 'application/json; charset=UTF-8' };
            for (const [k, v] of Object.entries(r.headers || {})) {
                headers[k.toLowerCase()] = String(v);
            }
            it.resolve({ status: Number(r.status) || 200, statusText: '', headers, body: JSON.stringify(r.body ?? null) });
        });
    } catch {
        // Anything wrong with the batch itself (fatal in one handler, proxy, old nonce): ask one by one.
        sendSeparately(items);
    }
}

function flush(): void {
    const items = queue;
    queue = [];
    timer = null;
    for (let i = 0; i < items.length; i += BATCH_SIZE) {
        void sendBatch(items.slice(i, i + BATCH_SIZE));
    }
}

function enqueue(key: string): Promise<Snapshot> {
    return new Promise<Snapshot>((resolve, reject) => {
        queue.push({ key, resolve, reject });
        if (!timer) {
            timer = setTimeout(flush, BATCH_WINDOW_MS);
        }
    });
}

/** Reads in the current loading burst: how many started and how many are done (for the progress bar). */
export interface LoadActivity {
    started: number;
    done: number;
}

let activity: LoadActivity = { started: 0, done: 0 };
const activityListeners = new Set<(a: LoadActivity) => void>();

function emitActivity(): void {
    activityListeners.forEach((l) => l(activity));
}

function track<T>(p: Promise<T>): Promise<T> {
    activity = { started: activity.started + 1, done: activity.done };
    emitActivity();
    const settle = () => {
        activity = { started: activity.started, done: activity.done + 1 };
        if (activity.done >= activity.started) {
            activity = { started: 0, done: 0 };
        }
        emitActivity();
    };
    p.then(settle, settle);
    return p;
}

export function subscribeLoadActivity(listener: (a: LoadActivity) => void): () => void {
    activityListeners.add(listener);
    listener(activity);
    return () => {
        activityListeners.delete(listener);
    };
}

/** GET a plugin endpoint through the shared transport. */
export async function sharedGet(endpoint: string): Promise<Response> {
    const key = normalize(endpoint);
    const cached = shortCache.get(key);
    if (cached && Date.now() - cached.at < SHORT_CACHE_MS) {
        return toResponse(cached.snap);
    }
    let pending = inflight.get(key);
    if (!pending) {
        const gen = generation;
        const p = (UNBATCHED.some((re) => re.test(key)) ? fetchSnapshot(key) : enqueue(key)).finally(() => {
            if (inflight.get(key) === p) {
                inflight.delete(key);
            }
        });
        pending = p;
        inflight.set(key, p);
        track(p);
        if (SHORT_CACHED.some((re) => re.test(key))) {
            p.then((snap) => {
                if (snap.status === 200 && gen === generation) {
                    shortCache.set(key, { at: Date.now(), snap });
                }
            }, () => undefined);
        }
    }
    return toResponse(await pending);
}

/** Forget shared reads (called on every write, and when another tab or flow changes state). */
export function clearSharedGets(): void {
    generation++;
    shortCache.clear();
    inflight.clear();
}
