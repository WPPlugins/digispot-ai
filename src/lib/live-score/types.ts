/**
 * Shared types for the live-score client (Gutenberg, Classic and the builder dock).
 * Mirrors the shape POST /digispot-ai/v1/seo-audit/preview returns
 * (Digispot_Preview_Endpoint::compute_response()).
 */

export interface LivePreviewIssue {
    checker_id: string;
    checker_name: string;
    category: 'meta' | 'content' | 'technical' | 'readability' | string;
    /** Server-stamped pack id (1.0.1) -- falls back to `category` via packOfIssue() when absent. */
    pack?: string;
    severity: 'critical' | 'warning' | 'info' | 'success' | string;
    score: number;
    message: string;
    recommendation: string;
    data?: Record<string, unknown>;
    status?: 'preview' | 'ignored' | 'fixed' | string;
    stored?: boolean;
}

export interface LivePreviewResponse {
    fingerprint: string;
    overall_score: number;
    grade: string;
    // NULL when the category has zero results (every checker in a disabled
    // pack) — "not measured", not a scored 0.
    meta_score: number | null;
    content_score: number | null;
    technical_score: number | null;
    readability_score: number | null;
    total_issues: number;
    critical_issues: number;
    warning_issues: number;
    info_issues: number;
    success_issues: number;
    issues: LivePreviewIssue[];
    live_checkers: string[];
    stored_checkers: string[];
    pending_checkers: string[];
    saved_score: number | null;
    saved_at: string | null;
    document_source: 'donor' | 'skeleton';
    head_owner: 'digispot' | 'other';
    acf_fields_scored: number;
    elapsed_ms: number;
    /** Additive (1.0.1) -- absent on a cached/older response; treat as `{ id: 'core', draft_scored: false }`. */
    builder?: {
        id: string;
        /** True when this response scored a live, unsaved builder draft rather than the last saved output. */
        draft_scored: boolean;
    };
}

export type LiveScoreState = 'idle' | 'checking' | 'live' | 'saving' | 'saved' | 'error' | 'disabled';

/** The draft payload the preview endpoint accepts (every key but post_id is optional). */
export interface LiveScorePayload {
    post_id: number;
    fingerprint?: string;
    title?: string;
    content?: string;
    excerpt?: string;
    slug?: string;
    status?: string;
    featured_media?: number;
    meta?: Record<string, unknown>;
    schema?: {
        schema_mode?: string;
        schema_type?: string;
        auto_generate?: boolean;
        page_level_schema?: string;
        /** Unsaved schema builder values (built like the saved page would be). */
        fields?: Record<string, unknown>;
    };
    acf?: Array<{ name: string; type: string; value: unknown }>;
    /**
     * Additive (1.0.1): the current builder's own draft. Only trusted
     * server-side when `id` matches the post's real adapter AND that adapter
     * is writable -- sending it for a page it doesn't belong to is a
     * no-op, never a way to score arbitrary JSON. `data: []` for Beaver
     * (server-authoritative -- it reads its own `_fl_builder_draft`), the
     * `elements` tree for Elementor.
     */
    builder?: {
        id: string;
        data: unknown[] | null;
        /** Client-side only (ignored by the server): changes on each Beaver draft save. */
        revision?: number;
    };
}

/** A single instant-hint rule, as returned by Digispot_SEO_Analyzer::instant_rules(). */
export interface InstantRule {
    id: string;
    kind: 'length_band' | 'keyword_in' | 'count_band';
    field?: string;
    bands?: Array<[number, number | null, string]>;
    targets?: string[];
    bands_by_type?: Record<string, [number, number, number]>;
}

export interface InstantHint {
    id: string;
    label: string;
    tone: 'good' | 'warn' | 'muted';
}

/** window.digispotLiveScore, set by PHP before the editor bundle. */
export interface LiveScoreBootstrap {
    enabled: boolean;
    restRoot: string;
    nonce: string;
    postId: number;
    postType: string;
    debounceMs: number;
    instantRules: InstantRule[];
    isBuilder: boolean | string;
}
