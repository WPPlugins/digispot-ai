/**
 * Each builder's own top bar holds its Publish/Done button; the dock drawer
 * must start below it or it covers that button.
 */
export const TOP_BAR_SELECTORS: Record<string, string> = {
    elementor: '#elementor-editor-wrapper-v2',
    'beaver-builder': '.fl-builder-bar',
};

/** Bottom edge (px from the viewport top) of the builder's top bar; 0 when it has none. */
export function measureTopBar(builderId: string | undefined, doc: Pick<Document, 'querySelector'> = document): number {
    const selector = builderId ? TOP_BAR_SELECTORS[builderId] : undefined;
    const bar = selector ? doc.querySelector(selector) : null;
    if (!bar) return 0;
    const rect = bar.getBoundingClientRect();
    return rect.height > 0 ? Math.max(0, Math.round(rect.bottom)) : 0;
}
