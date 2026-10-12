// Declare WordPress global types
declare const wp: any;

import SeoPanelCore from '../../shared/SeoPanelCore';
import { gutenbergBridge } from '../bridge';

const { createElement, useMemo } = wp.element;

interface UnifiedSeoPanelProps {
    postId: number;
    suggested_fix?: any;
}

/**
 * Gutenberg's own thin wrapper around the editor-agnostic SeoPanelCore
 * (1.0.1 — see src/editors/shared/SeoPanelCore.tsx). Builds the
 * gutenbergBridge and sources adminUrl/coexist from the window globals
 * class-digispot-ai.php's enqueue already localizes; everything else (score
 * bar, issues list, meta/social tabs) lives in SeoPanelCore. Sidebar
 * plugin id/name and this component's own props are unchanged so
 * unified-panel/index.tsx needs no changes.
 */
export default function UnifiedSeoPanel({ postId, suggested_fix }: UnifiedSeoPanelProps) {
    const bridge = useMemo(() => gutenbergBridge(postId), [postId]);

    const adminUrl = (window as any).digispotAiData?.adminUrl
        || (window as any).ajaxurl?.replace('/admin-ajax.php', '/')
        || '/wp-admin/';

    // Another SEO plugin prints the tags: say so once, with the way out
    // (same copy as the admin app's prompt; data comes inline from PHP).
    const coexist = (window as any).digispotEditorCoexist as { headOwner?: string | null; importUrl?: string | null; imported?: boolean } | undefined;

    return createElement(SeoPanelCore, { bridge, suggestedFix: suggested_fix, adminUrl, coexist });
}
