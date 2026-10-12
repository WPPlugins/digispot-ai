declare const wp: any;
const { createElement, useState, useEffect } = wp.element;

import SeoPanelCore from '../shared/SeoPanelCore';
import type { EditorBridge } from '../shared/EditorBridge';
import type { LiveScoreState } from '../../lib/live-score/types';
import { __ } from '@wordpress/i18n';
import { measureTopBar } from './topBar';

const STORAGE_KEY = 'digispot_builder_dock';

interface PillState {
    score: number;
    color: string;
    state: LiveScoreState;
    draftScored: boolean;
}

interface BuilderDockProps {
    bridge: EditorBridge;
    builderLabel: string;
    adminUrl: string;
    coexist?: { headOwner?: string | null; importUrl?: string | null; imported?: boolean } | null;
}

function readOpenState(): boolean {
    try {
        return window.localStorage.getItem(STORAGE_KEY) === '1';
    } catch {
        return false;
    }
}

function writeOpenState(open: boolean): void {
    try {
        window.localStorage.setItem(STORAGE_KEY, open ? '1' : '0');
    } catch { /* private browsing / storage blocked — the dock still works, just doesn't remember */ }
}

/**
 * The in-builder SEO dock (1.0.1): a launcher pill fixed
 * bottom-left of the Elementor/Beaver Builder UI that expands into a 360px
 * drawer holding the same SeoPanelCore the Gutenberg sidebar uses.
 * SeoPanelCore (and its useLiveScore subscription) stays mounted at all
 * times — the drawer's open/closed state only toggles CSS visibility, so
 * the pill's score keeps updating while the drawer is collapsed.
 */
export default function BuilderDock({ bridge, builderLabel, adminUrl, coexist }: BuilderDockProps) {
    const [open, setOpen] = useState(readOpenState());
    const [pill, setPill] = useState({ score: 0, color: '#8c8f94', state: 'idle', draftScored: true } as PillState);
    const [topOffset, setTopOffset] = useState(0);

    useEffect(() => {
        if (!open) return;
        const update = () => setTopOffset(measureTopBar(bridge.builderId));
        update();
        // The builder may still be mounting its top bar when the dock opens.
        const retry = window.setTimeout(update, 1000);
        window.addEventListener('resize', update);
        return () => {
            window.clearTimeout(retry);
            window.removeEventListener('resize', update);
        };
    }, [open, bridge.builderId]);

    function toggle() {
        setOpen((prev: boolean) => {
            const next = !prev;
            writeOpenState(next);
            return next;
        });
    }

    const isChecking = pill.state === 'checking';
    const isError = pill.state === 'error';
    const hasScore = pill.state !== 'idle' && pill.state !== 'disabled';
    const dotColor = isError ? '#d63638' : isChecking ? '#dba617' : hasScore ? '#00a32a' : '#c3c4c7';

    // draft_scored:false on Elementor -- the live preview fell back to the
    // last saved layout (see Digispot_Preview_Source::content_html()).
    const showSavedLayoutChip = bridge.builderId === 'elementor' && hasScore && !pill.draftScored;

    const extraHeader = createElement('div', { key: 'dock-extra' }, [
        bridge.builderId === 'elementor' ? createElement('div', {
            key: 'generate-page',
            style: { padding: '8px 16px', borderBottom: '1px solid #e2e8f0', fontSize: 11 },
        },
            createElement('a', {
                href: '#',
                onClick: (e: Event) => {
                    e.preventDefault();
                    window.dispatchEvent(new CustomEvent('digispot-ai-open-page-generator'));
                },
                style: { color: '#2271b1', textDecoration: 'none', fontWeight: 500 },
            }, __('✨ Generate a page with AI', 'digispot-ai'))
        ) : null,
        showSavedLayoutChip ? createElement('div', {
            key: 'saved-layout',
            style: { padding: '8px 16px', background: '#fcf9e8', borderBottom: '1px solid #f0e6b8', fontSize: 11, color: '#674e00' },
        }, [
            createElement('strong', { key: 'chip', style: { marginRight: 6 } }, __('Saved layout', 'digispot-ai')),
            __('Scoring your last save. Save to update.', 'digispot-ai'),
        ]) : null,
    ]);

    return createElement('div', { className: 'digispot-builder-dock' }, [
        createElement('button', {
            key: 'pill',
            type: 'button',
            className: 'digispot-builder-dock-pill' + (isChecking ? ' is-checking' : ''),
            onClick: toggle,
            'aria-expanded': open,
            'aria-label': __('Digispot SEO score', 'digispot-ai'),
        }, [
            createElement('span', { key: 'mark', className: 'digispot-builder-dock-mark' }, __('D', 'digispot-ai')),
            createElement('span', {
                key: 'score',
                className: 'digispot-builder-dock-score',
                style: { color: hasScore ? pill.color : '#c3c4c7' },
            }, hasScore ? String(pill.score) : '—'),
            createElement('span', { key: 'dot', className: 'digispot-builder-dock-dot', style: { background: dotColor } }),
        ]),
        createElement('div', {
            key: 'drawer',
            className: 'digispot-builder-dock-drawer' + (open ? ' is-open' : ''),
            style: topOffset ? { top: topOffset } : undefined,
        }, [
            createElement('div', { key: 'header', className: 'digispot-builder-dock-header' }, [
                createElement('span', { key: 'title', className: 'digispot-builder-dock-title' }, __('Digispot SEO', 'digispot-ai')),
                createElement('span', { key: 'chip', className: 'digispot-builder-dock-builder-chip' }, builderLabel),
                createElement('button', {
                    key: 'close', type: 'button', className: 'digispot-builder-dock-close',
                    onClick: toggle, 'aria-label': __('Close', 'digispot-ai'),
                }, '✕'),
            ]),
            createElement('div', { key: 'body', className: 'digispot-builder-dock-body' },
                createElement(SeoPanelCore, { bridge, adminUrl, coexist, extraHeader, onState: setPill })
            ),
        ]),
    ]);
}
