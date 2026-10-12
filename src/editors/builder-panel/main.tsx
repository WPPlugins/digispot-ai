// Vite entry `digispot-ai-builder-panel` — mounts the in-builder SEO dock
// inside the Elementor editor / Beaver Builder UI. See class-builder-panel.php
// for the PHP side (enqueue + window.digispotBuilderPanel bootstrap).
declare const wp: any;

// builder-panel.css @imports the shared panel styles, so this entry emits
// its own complete CSS file (a shared import lands in a chunk CSS nobody loads).
import './builder-panel.css';

import BuilderDock from './BuilderDock';
import { elementorBridge } from './bridges/elementor';
import { beaverBridge } from './bridges/beaver';
import type { EditorBridge } from '../shared/EditorBridge';

interface BuilderPanelBootstrap {
    enabled: boolean;
    restRoot: string;
    nonce: string;
    postId: number;
    postType: string;
    debounceMs: number;
    instantRules: unknown[];
    isBuilder: boolean;
    builderId: string;
    builderLabel: string;
    canWrite: boolean;
    readonlyReason: string;
    adminUrl: string;
    coexist?: { headOwner?: string | null; importUrl?: string | null; imported?: boolean } | null;
}

function mount(flBuilderAttemptsLeft = 100) {
    const bootstrap: BuilderPanelBootstrap | undefined = (window as any).digispotBuilderPanel;
    if (!bootstrap || !bootstrap.builderId) {
        return;
    }

    // useLiveScore() reads window.digispotLiveScore directly (shared with the
    // Gutenberg/Classic bundles) — the builder bootstrap already carries the
    // same fields (digispot_live_score_bootstrap_data()), so alias it rather
    // than duplicating the localize call in PHP.
    (window as any).digispotLiveScore = bootstrap;

    // Beaver Builder's own FLBuilder global isn't guaranteed to exist yet at
    // this point on the front end (verified live: mounting immediately threw
    // "ReferenceError: FLBuilder is not defined" from the bridge's subscribe()
    // call) — wait for it rather than assume load order against Beaver's own
    // script. Elementor's globals are already gated server-side (see
    // class-builder-panel.php's footer()), so this only applies to Beaver.
    if (bootstrap.builderId === 'beaver-builder' && typeof (window as any).FLBuilder === 'undefined') {
        if (flBuilderAttemptsLeft <= 0) return; // Give up quietly — the builder's own editor still works fully without the dock.
        setTimeout(() => mount(flBuilderAttemptsLeft - 1), 50);
        return;
    }

    let bridge: EditorBridge;
    if (bootstrap.builderId === 'elementor') {
        bridge = elementorBridge(bootstrap.postId, bootstrap.postType);
    } else if (bootstrap.builderId === 'beaver-builder') {
        bridge = beaverBridge(bootstrap.postId, bootstrap.postType);
    } else {
        // Read-only builders never mount a dock (class-builder-panel.php
        // only enqueues this bundle for an adapter with editor_hooks()).
        return;
    }

    const root = document.getElementById('digispot-builder-panel-root');
    if (!root) return;

    const el = wp.element.createElement(BuilderDock, {
        bridge,
        builderLabel: bootstrap.builderLabel,
        adminUrl: bootstrap.adminUrl,
        coexist: bootstrap.coexist,
    });

    if (wp.element.createRoot) {
        wp.element.createRoot(root).render(el);
    } else {
        wp.element.render(el, root);
    }
}

// class-builder-panel.php only injects this module's <script> tag once a
// plain (non-module) poll confirms wp.element/wp.components/wp.apiRequest
// already exist — every top-level `const { useState } = wp.element` in this
// bundle's imports (same pattern as every other editor bundle) would
// otherwise throw the instant the module is evaluated. See its footer().
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mount());
} else {
    mount();
}
