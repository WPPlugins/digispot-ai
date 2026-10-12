/**
 * The one abstraction SeoPanelCore depends on instead of `wp.data`/`core/editor`
 * directly — every editor mounting the panel (Gutenberg and the
 * Elementor/Beaver Builder dock) implements this, so the panel body itself
 * never knows which editor it's in.
 *
 * `kind: 'builder'` implementations are read via the in-builder dock
 * (BuilderDock.tsx); `kind: 'gutenberg'` is `gutenbergBridge()`
 * (src/editors/gutenberg/bridge.ts). Optional methods are Gutenberg-only
 * capabilities the panel degrades gracefully without: no `insertHtmlBlock`
 * hides the content-type AI fix button entirely (there's no builder-neutral
 * way to insert a paragraph of body copy), no `savePost` means the "Accept"
 * flow for a fix already applied via `/update-content` has nothing further
 * to trigger.
 */
export interface EditorBridge {
    kind: 'gutenberg' | 'builder';
    /** Set only when kind === 'builder' — 'elementor' | 'beaver-builder'. */
    builderId?: string;
    postId: number;
    postType: string;

    /**
     * The current unsaved draft's user-editable fields. Builders always
     * report `content: ''` here (their real content lives in builderDraft(),
     * scored server-side by the adapter) — the live-score payload's
     * `builder.data` carries the builder's own draft instead.
     */
    snapshot(): {
        title: string;
        content: string;
        excerpt: string;
        slug: string;
        status: string;
        featured_media: number;
        editorMeta: Record<string, unknown>;
    };

    /** Builder-only: the current unsaved builder draft, or null when there is none yet. */
    builderDraft?(): unknown[] | null;

    /**
     * Builder-only, for server-authoritative builders (Beaver) whose
     * builderDraft() never changes client-side: bumps on every save of the
     * builder's own server-side draft, so the live score knows to re-check.
     */
    builderRevision?(): number;

    /** Fires on any draft change (title, content, meta, builder draft, …). */
    subscribe(cb: () => void): () => void;

    /** Fires once an editor/builder save completes successfully. */
    onSaved(cb: () => void): () => void;

    isSaving(): boolean;

    notify(kind: 'success' | 'error' | 'info', message: string): void;

    /**
     * Apply a new rendered-H1 title. Gutenberg: the first level-1 Heading
     * block when the content has one, else `editPost({ title })`.
     * Elementor: patches the first h1-header_size heading widget's title in
     * the editor model (never the DB — the editor's next save would revert a
     * server write). Beaver: POSTs /update-content { h1 } then triggers a
     * layout re-render (the server is authoritative there).
     */
    applyTitle(text: string): Promise<void>;

    /** Gutenberg only — inserts a paragraph block with this HTML. */
    insertHtmlBlock?(html: string): void;

    /** Gutenberg only — triggers the editor's own save. */
    savePost?(): void;
}
