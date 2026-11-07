declare const wp: any;
import { __, _n, sprintf } from '@wordpress/i18n';
import { noteMetaFieldSaved } from './seo-meta-panel/SeoMetaPanel';
import { draftStore } from './live-score/draftStore';

const { createElement, useState, useEffect } = wp.element;

interface PreviewRow {
    post_id?: number;
    operation?: string;
    field_label?: string;
    before?: unknown;
    after?: unknown;
}

interface Suggestion {
    id: number;
    ability?: string;
    args?: Record<string, unknown> | null;
    agent_name: string;
    created_at: string;
    reason: string;
    preview?: { results?: PreviewRow[] } | null;
}

/** update-page-seo arguments that can be approved here: their meta keys (keys, not text). */
const EDITOR_META: Record<string, string> = {
    meta_title: '_digispot_meta_title',
    meta_description: '_digispot_meta_description',
    focus_keyword: '_digispot_focus_keyword',
};

/**
 * Title, description or focus keyword for this page only: approving saves them the same
 * way the sidebar's own AI fixes do, so the fields stay in step with unsaved edits.
 * Anything else (canonical, robots, content, other pages) is approved in the queue.
 */
function approvableHere(item: Suggestion, postId: number): boolean {
    const args = item.args || {};
    const keys = Object.keys(args).filter((k) => k !== 'post_id');
    return item.ability === 'digispot/update-page-seo'
        && Number(args.post_id) === postId
        && keys.length > 0
        && keys.every((k) => k in EDITOR_META);
}

/** Operations whose before/after is a whole page body: named, not shown, in the sidebar. */
const CONTENT_OPERATIONS = new Set(['patch_content', 'update_post_content', 'add_internal_link']);

const text = (v: unknown) => (typeof v === 'string' ? v : v == null ? '' : JSON.stringify(v));
const clip = (s: string) => (s.length > 140 ? `${s.slice(0, 140)}…` : s);

/**
 * Editor panel: changes an AI agent asked to make to this page that are waiting for
 * the owner. Title, description and focus keyword suggestions can be approved here
 * (see approvableHere()); the rest link to the approvals queue, since approving a
 * content or canonical change from the editor would fight unsaved edits. Shown only
 * to people who can approve (the route is admin-only) and only when something is waiting.
 */
export default function AgentSuggestions({ postId, adminUrl, notify, onApplied }: {
    postId: number;
    adminUrl: string;
    notify?: (kind: 'success' | 'error', message: string) => void;
    /** Called after an approval here saved fields, so the meta panel shows them. */
    onApplied?: () => void;
}) {
    const [items, setItems] = useState([] as Suggestion[]);
    const [open, setOpen] = useState(true);
    const [busyId, setBusyId] = useState(0);
    const [error, setError] = useState('');
    const [reload, setReload] = useState(0);

    useEffect(() => {
        let cancelled = false;
        wp.apiRequest({ path: `/digispot-ai/v1/mcp/approvals?post_id=${postId}`, method: 'GET' })
            .then((d: { items?: Suggestion[] } | null) => {
                if (!cancelled && d && Array.isArray(d.items)) setItems(d.items);
            })
            .catch(() => { /* optional block: stay hidden (not an administrator, module off, offline) */ });
        return () => { cancelled = true; };
    }, [postId, reload]);

    const approve = (item: Suggestion) => {
        setBusyId(item.id);
        setError('');
        wp.apiRequest({ path: `/digispot-ai/v1/mcp/approvals/${item.id}`, method: 'POST', data: { decision: 'approve' } })
            .then(() => {
                const args = item.args || {};
                const current = (draftStore.get('seoMeta') as Record<string, unknown>) || {};
                const next = { ...current };
                Object.keys(EDITOR_META).forEach((k) => {
                    if (k in args) {
                        next[EDITOR_META[k]] = args[k];
                        noteMetaFieldSaved(postId, EDITOR_META[k], args[k]);
                    }
                });
                draftStore.set('seoMeta', next);
                setItems((list: Suggestion[]) => list.filter((x) => x.id !== item.id));
                setBusyId(0);
                onApplied?.();
                notify?.('success', __('Suggestion approved and saved.', 'digispot-ai'));
            })
            .catch((e: { message?: string; responseJSON?: { message?: string } }) => {
                // A stale suggestion comes back with a refreshed preview: show it again.
                setError(e?.responseJSON?.message || e?.message || __('Could not approve this suggestion.', 'digispot-ai'));
                setBusyId(0);
                setReload((n: number) => n + 1);
            });
    };

    if (items.length === 0) return null;

    const rows = items.flatMap((item: Suggestion) => {
        const results = (item.preview?.results || []).filter((r: PreviewRow) => !r.post_id || Number(r.post_id) === postId);
        const list = results.length ? results : [{} as PreviewRow];
        return list.map((r: PreviewRow, i: number) => ({ item, r, key: `${item.id}-${i}`, last: i === list.length - 1, count: list.length }));
    });

    // "Now" / "After" value line: a small fixed-width tag keeps the two readable side by side.
    const valueLine = (key: string, tag: string, value: string, tone: 'before' | 'after') => createElement('div', {
        key, style: { display: 'flex', gap: '6px', alignItems: 'baseline', marginTop: '2px' },
    }, [
        createElement('span', {
            key: 'k',
            style: { flex: '0 0 34px', fontSize: '10px', fontWeight: 600, letterSpacing: '0.02em', textTransform: 'uppercase', color: tone === 'before' ? '#b45309' : '#047857' },
        }, tag),
        createElement('span', {
            key: 'v',
            style: tone === 'before'
                ? { flex: 1, minWidth: 0, fontSize: '12px', lineHeight: '17px', color: '#64748b', textDecoration: 'line-through', textDecorationColor: '#cbd5e1' }
                : { flex: 1, minWidth: 0, fontSize: '12px', lineHeight: '17px', color: '#1e293b' },
        }, value || __('(empty)', 'digispot-ai')),
    ]);

    return createElement('div', {
        style: { padding: '8px 12px', borderBottom: '1px solid #e2e8f0', background: '#f5f3ff' },
    }, [
        createElement('button', {
            key: 'h', type: 'button', onClick: () => setOpen(!open), 'aria-expanded': open,
            title: __('Nothing has changed on this page yet. Approve or reject under AI Agent → Activity.', 'digispot-ai'),
            style: { display: 'flex', width: '100%', justifyContent: 'space-between', alignItems: 'center', background: 'none', border: 0, padding: 0, cursor: 'pointer', fontSize: '11px', fontWeight: 600, color: '#3730a3' },
        }, [
            createElement('span', { key: 't' }, sprintf(
                /* translators: %d: number of changes waiting for approval */
                _n('AI suggestion waiting for you (%d)', 'AI suggestions waiting for you (%d)', items.length, 'digispot-ai'),
                items.length
            )),
            createElement('span', { key: 'c', className: `dashicons dashicons-arrow-${open ? 'up' : 'down'}-alt2`, style: { fontSize: '14px', color: '#6366f1' } }),
        ]),
        open ? createElement('div', { key: 'list', style: { marginTop: '6px' } }, [
            error ? createElement('div', { key: 'err', style: { marginTop: '4px', fontSize: '11px', color: '#b91c1c' } }, error) : null,
            ...rows.map(({ item, r, key, last, count }: { item: Suggestion; r: PreviewRow; key: string; last: boolean; count: number }) => {
                const isContent = CONTENT_OPERATIONS.has(String(r.operation || ''));
                const before = clip(text(r.before));
                const after = clip(text(r.after));
                const showValues = !isContent && (before || after);
                return createElement('div', {
                    key,
                    style: { padding: '6px 0', borderTop: '1px solid #e0e7ff', fontSize: '11px', lineHeight: '16px' },
                }, [
                    createElement('div', { key: 'f', style: { display: 'flex', justifyContent: 'space-between', gap: '8px', alignItems: 'baseline' } }, [
                        createElement('span', { key: 'l', style: { fontWeight: 600, color: '#1e293b' } },
                            isContent ? __('Page content edit', 'digispot-ai') : (r.field_label || __('SEO change', 'digispot-ai'))),
                        createElement('span', { key: 'a', style: { color: '#64748b', whiteSpace: 'nowrap' } },
                            /* translators: %s: AI agent name */
                            sprintf(__('by %s', 'digispot-ai'), item.agent_name || __('an AI agent', 'digispot-ai'))),
                    ]),
                    showValues ? valueLine('b', __('Now', 'digispot-ai'), before, 'before') : null,
                    showValues ? valueLine('a', __('After', 'digispot-ai'), after, 'after') : null,
                    last && approvableHere(item, postId) ? createElement('button', {
                        key: 'ok', type: 'button', disabled: busyId !== 0, onClick: () => approve(item),
                        title: __('Saves this change now. It is logged in the change history and can be undone.', 'digispot-ai'),
                        style: { marginTop: '4px', padding: '2px 10px', fontSize: '11px', fontWeight: 600, color: '#fff', background: busyId === item.id ? '#a5b4fc' : '#4f46e5', border: 0, borderRadius: '4px', cursor: busyId ? 'default' : 'pointer' },
                    }, busyId === item.id
                        ? __('Approving…', 'digispot-ai')
                        /* translators: %d: number of field changes in one AI suggestion */
                        : (count > 1 ? sprintf(_n('Approve %d change', 'Approve these %d changes', count, 'digispot-ai'), count) : __('Approve', 'digispot-ai'))) : null,
                ]);
            }),
            createElement('a', {
                key: 'go', href: `${adminUrl}admin.php?page=digispot-ai#/ai-agent/activity`, target: '_blank', rel: 'noopener',
                title: __('Opens the approvals queue. After approving, reload this editor so your next save keeps the change.', 'digispot-ai'),
                style: { display: 'inline-block', marginTop: '6px', fontSize: '11px', fontWeight: 600, color: '#4f46e5', textDecoration: 'none' },
            }, __('Review and approve →', 'digispot-ai')),
        ]) : null,
    ]);
}
