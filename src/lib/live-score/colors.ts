/**
 * Score and severity colors for the live-score UI, shared by Gutenberg,
 * Classic and the builder dock: the Classic editor metabox
 * (editors/classic/main.ts) and the shared SEO panel
 * (editors/shared/SeoPanelCore.tsx) — previously duplicated (and drifting).
 */

/** WP-native score-band color: >=90 good, >=60 needs work, >0 poor, else unscored. */
export function scoreColor(score: number): string {
    if (score >= 90) return '#00a32a';
    if (score >= 60) return '#dba617';
    if (score > 0) return '#d63638';
    return '#94a3b8';
}

/** Per-finding severity color. */
export function severityColor(severity: string): string {
    if (severity === 'critical') return '#d63638';
    if (severity === 'warning') return '#dba617';
    if (severity === 'info') return '#2271b1';
    return '#00a32a';
}

/**
 * Audit grade (seo_analysis.grade, Digispot_Audit_Scoring::grade bands) →
 * the same WP-native colours. Used where a grade, not a live score, is shown
 * (Site Graph nodes and dots).
 */
export function gradeColor(grade: string | null | undefined): string {
    // A softer green than scoreColor's #00a32a: a map of mostly good pages
    // should not read as one saturated block; amber and red stay strong.
    if (grade === 'excellent' || grade === 'good') return '#4ab866';
    if (grade === 'needs_improvement') return '#dba617';
    if (grade === 'poor') return '#d63638';
    return '#94a3b8';
}
