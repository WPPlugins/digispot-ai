declare const wp: any;
import { __, _x, sprintf } from '@wordpress/i18n';

const { createElement, useState, useEffect } = wp.element;

interface Row {
    target_id: number;
    title: string;
    url: string;
    anchor: string;
    sentence: string;
}

/**
 * Editor panel: where this page could link to, from its saved text. Read-only
 * with Copy link — inserting from here would fight unsaved edits, so the insert
 * action lives on the page's audit screen. Hidden when there is nothing to show.
 */
export default function LinkOpportunities({ postId, adminUrl }: { postId: number; adminUrl: string }) {
    const [rows, setRows] = useState([] as Row[]);
    const [open, setOpen] = useState(false);
    const [copied, setCopied] = useState(0);

    useEffect(() => {
        let cancelled = false;
        wp.apiRequest({ path: `/digispot-ai/v1/links/suggestions/${postId}?direction=outbound`, method: 'GET' })
            .then((d: { state?: string; rows?: Row[] } | null) => {
                if (!cancelled && d && d.state === 'ready') setRows((d.rows || []).slice(0, 5));
            })
            .catch(() => { /* optional block: stay hidden (draft, no rights, offline) */ });
        return () => { cancelled = true; };
    }, [postId]);

    if (rows.length === 0) return null;

    const copy = (row: Row) => {
        const done = () => { setCopied(row.target_id); window.setTimeout(() => setCopied(0), 1500); };
        if (navigator.clipboard?.writeText) {
            navigator.clipboard.writeText(row.url).then(done).catch(() => window.prompt(__('Copy this link:', 'digispot-ai'), row.url));
        } else {
            window.prompt(__('Copy this link:', 'digispot-ai'), row.url);
        }
    };

    return createElement('div', {
        style: { padding: '8px 12px', borderBottom: '1px solid #e2e8f0', background: '#fff' },
    }, [
        createElement('button', {
            key: 'h', type: 'button', onClick: () => setOpen(!open), 'aria-expanded': open,
            style: { display: 'flex', width: '100%', justifyContent: 'space-between', alignItems: 'center', background: 'none', border: 0, padding: 0, cursor: 'pointer', fontSize: '11px', fontWeight: 600, color: '#1e293b' },
        }, [
            createElement('span', { key: 't' }, sprintf(_x('Link opportunities (%d)', '%d: number of suggestions', 'digispot-ai'), rows.length)),
            createElement('span', { key: 'c', className: `dashicons dashicons-arrow-${open ? 'up' : 'down'}-alt2`, style: { fontSize: '14px', color: '#64748b' } }),
        ]),
        open ? createElement('div', { key: 'list', style: { marginTop: '6px' } }, [
            ...rows.map((row: Row) => createElement('div', {
                key: row.target_id,
                style: { padding: '6px 0', borderTop: '1px solid #f1f5f9', fontSize: '11px', lineHeight: '16px' },
            }, [
                createElement('div', { key: 's', style: { color: '#334155' } }, highlight(row)),
                createElement('div', { key: 'm', style: { display: 'flex', alignItems: 'center', gap: '6px', marginTop: '3px' } }, [
                    createElement('span', {
                        key: 't', title: row.url,
                        style: { flex: 1, minWidth: 0, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap', color: '#2271b1' },
                    }, `→ ${row.title}`),
                    createElement('button', {
                        key: 'copy', type: 'button', onClick: () => copy(row),
                        style: { border: '1px solid #dcdcde', borderRadius: '4px', background: '#fff', padding: '1px 6px', fontSize: '10px', cursor: 'pointer', color: '#1e1e1e' },
                    }, copied === row.target_id ? __('Copied', 'digispot-ai') : __('Copy link', 'digispot-ai')),
                ]),
            ])),
            createElement('a', {
                key: 'more',
                href: `${adminUrl}admin.php?page=digispot-ai#/seo-audit/${postId}`,
                target: '_blank', rel: 'noopener',
                style: { display: 'inline-block', marginTop: '4px', fontSize: '10px', color: '#2271b1', textDecoration: 'none' },
            }, __('Insert links from the page audit →', 'digispot-ai')),
        ]) : null,
    ]);
}

function highlight(row: Row) {
    const i = row.sentence.toLowerCase().indexOf(row.anchor.toLowerCase());
    if (i < 0) return row.sentence;
    return [
        row.sentence.slice(0, i),
        createElement('strong', { key: 'a', style: { color: '#1e1e1e' } }, row.sentence.slice(i, i + row.anchor.length)),
        row.sentence.slice(i + row.anchor.length),
    ];
}
