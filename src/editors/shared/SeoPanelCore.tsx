// Declare WordPress global types
declare const wp: any;

import { __, _x, _nx, sprintf } from '@wordpress/i18n';
import SeoMetaPanel, { noteMetaFieldSaved } from './seo-meta-panel/SeoMetaPanel';
import SocialCardsUnified from './SocialCardsUnified';
import LinkOpportunities from './LinkOpportunities';
import AgentSuggestions from './AgentSuggestions';
import { coexistCompact } from '../../lib/coexistCopy';

/** Score grade from the server ("excellent") as a translated label. */
function gradeLabel(grade: string): string {
    const labels: Record<string, string> = {
        excellent: __('Excellent', 'digispot-ai'),
        good: __('Good', 'digispot-ai'),
        fair: __('Fair', 'digispot-ai'),
        needs_improvement: __('Needs improvement', 'digispot-ai'),
        poor: __('Poor', 'digispot-ai'),
    };
    return labels[grade.toLowerCase()] ?? ucfirst(grade);
}
import { generateSeoContentWithAI } from './api/handleMetaDetails';
import {
    buildAiFixVariables,
    getAiFixCapability,
    isNoOpSuggestion,
} from '../../lib/ai-fix-checkers';
import { useLiveScore } from './live-score/useLiveScore';
import { draftStore } from './live-score/draftStore';
import type { LiveScoreState } from '../../lib/live-score/types';
import { scoreColor, severityColor } from '../../lib/live-score/colors';
import type { EditorBridge } from './EditorBridge';

const { createElement, useState, useEffect } = wp.element;

interface AnalysisIssue {
    id?: number;
    checker_id: string;
    checker_name: string;
    category: string;
    severity: string;
    score: number;
    message: string;
    recommendation: string;
    data?: Record<string, any>;
    status?: string;
    stored?: boolean;
}

interface AnalysisData {
    overall_score: number;
    grade: string;
    issues_count: number;
    critical_count: number;
    warning_count: number;
    issues?: AnalysisIssue[];
}

/** Maps an AI-fixable checker's field id to the _digispot_* key the live-score
 * draft store tracks, so applying a fix updates the score without waiting for
 * a save (see applyPendingFix()). Fields not listed here (og_title, h1/content
 * — the latter two already flow through the editor bridge) don't move the live
 * score until the next full audit; that's the same gap as before this task. */
// Meta keys, not text: a translation would change the key.
const AI_FIX_DRAFT_META_KEY: Record<string, string> = {
    // eslint-disable-next-line digispot-i18n/no-untranslated
    title: '_digispot_meta_title',
    // eslint-disable-next-line digispot-i18n/no-untranslated
    description: '_digispot_meta_description',
    focus_keyword: '_digispot_focus_keyword',
};

function liveStateLabel(state: LiveScoreState): { label: string; tone: 'good' | 'warn' | 'muted' | 'bad' } | null {
    switch (state) {
        case 'checking':
            return { label: __('Checking…', 'digispot-ai'), tone: 'muted' };
        case 'live':
            return { label: __('Live', 'digispot-ai'), tone: 'good' };
        case 'saving':
            return { label: __('Saving…', 'digispot-ai'), tone: 'muted' };
        case 'saved':
            return { label: __('Saved', 'digispot-ai'), tone: 'good' };
        case 'error':
            return { label: __('Couldn\'t check', 'digispot-ai'), tone: 'bad' };
        default:
            return null;
    }
}

interface SeoPanelCoreProps {
    bridge: EditorBridge;
    suggestedFix?: any;
    adminUrl: string;
    coexist?: { headOwner?: string | null; importUrl?: string | null; imported?: boolean } | null;
    /** Extra content rendered above the score bar (e.g. a builder-specific chip). */
    extraHeader?: any;
    /**
     * Lifts the current score/state up to a caller that needs it OUTSIDE
     * this component (BuilderDock's launcher pill) without instantiating a
     * second useLiveScore() — which would double the preview requests.
     * Fires after every render whose score/state/draft_scored changed.
     */
    onState?: (info: { score: number; color: string; state: LiveScoreState; draftScored: boolean }) => void;
}

// Checkers whose value can be fixed with AI from the sidebar
const AI_FIXABLE_CHECKERS: Record<string, { field: string; templateId: string; label: string; isMeta?: boolean; isPostTitle?: boolean; isContent?: boolean }> = {
    meta_title: { field: 'title', templateId: 'meta-title', label: __('Meta Title', 'digispot-ai'), isMeta: true },
    meta_description: { field: 'description', templateId: 'meta-description', label: __('Meta Description', 'digispot-ai'), isMeta: true },
    focus_keyword: { field: 'focus_keyword', templateId: 'focus-keyword', label: __('Focus Keyword', 'digispot-ai'), isMeta: true },
    h1_tag: { field: 'h1', templateId: 'h1-tag', label: __('H1 Tag', 'digispot-ai'), isPostTitle: true },
    og_tags: { field: 'og_title', templateId: 'og-title', label: __('OG Title', 'digispot-ai'), isMeta: true },
    word_count: { field: 'content', templateId: 'content-expand', label: __('Word Count', 'digispot-ai'), isContent: true },
};

function canOfferAiFix(issue: AnalysisIssue): boolean {
    if (!AI_FIXABLE_CHECKERS[issue.checker_id]) return false;
    // Shared engine checkers — respect audit failure-mode gates (no multiple-H1, etc.)
    if (['meta_title', 'meta_description', 'h1_tag', 'focus_keyword'].includes(issue.checker_id)) {
        return getAiFixCapability(issue.checker_id, issue).canFix;
    }
    return true;
}

function ucfirst(s: string): string {
    return s ? s.charAt(0).toUpperCase() + s.slice(1) : '';
}

function severityIcon(sev: string): string {
    if (sev === 'critical') return '⚠';
    if (sev === 'warning') return '⚡';
    if (sev === 'info') return 'ℹ';
    return '✓';
}

const LIVE_CHIP_COLORS: Record<string, { bg: string; fg: string }> = {
    good: { bg: '#edfaef', fg: '#00450c' },
    warn: { bg: '#fcf9e8', fg: '#674e00' },
    muted: { bg: '#f1f5f9', fg: '#64748b' },
    bad: { bg: '#fcf0f1', fg: '#8a1f28' },
};

/** Compact SEO Score bar. Shows a live-score state chip and, when the live
 * number differs from the last saved one, both. */
function SeoScoreBar({
    analysis,
    color,
    liveState,
    savedScoreForDelta,
}: {
    analysis: AnalysisData;
    color: string;
    liveState?: LiveScoreState;
    savedScoreForDelta?: number | null;
}) {
    const score = analysis.overall_score;
    const grade = analysis.grade || 'N/A';

    // Compute counts from the actual issues array (top-level counts may be stale/zero)
    const issues = analysis.issues || [];
    const criticalCount = issues.filter((i: AnalysisIssue) => i.severity === 'critical' && i.score < 90).length;
    const warningCount = issues.filter((i: AnalysisIssue) => i.severity === 'warning' && i.score < 90).length;

    const chip = liveState ? liveStateLabel(liveState) : null;
    const showDelta = typeof savedScoreForDelta === 'number' && savedScoreForDelta !== score;

    return createElement('div', {
        style: {
            display: 'flex', alignItems: 'center', gap: '10px',
            padding: '10px 16px', background: '#f8fafc', borderBottom: '1px solid #e2e8f0',
        }
    }, [
        // Score circle (small)
        createElement('div', {
            key: 'circle',
            style: {
                width: '40px', height: '40px', borderRadius: '50%', background: color,
                display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'center',
                flexShrink: 0, boxShadow: '0 1px 2px rgba(0,0,0,0.1)',
            }
        }, [
            createElement('span', { key: 'n', style: { fontSize: '15px', fontWeight: '700', color: '#fff', lineHeight: '1' } }, String(score)),
            createElement('span', { key: 'd', style: { fontSize: '8px', color: '#fff', opacity: '0.85' } }, '/100'),
        ]),
        // Grade + counts
        createElement('div', { key: 'info', style: { flex: 1, minWidth: 0 } }, [
            createElement('div', { key: 'grade', style: { fontSize: '13px', fontWeight: '600', color: '#1e293b', display: 'flex', alignItems: 'center', gap: '6px' } }, [
                createElement('span', { key: 'lbl' }, [__('SEO:', 'digispot-ai'), ' ', createElement('span', { key: 'val', style: { color } }, gradeLabel(grade))]),
                chip ? createElement('span', {
                    key: 'chip',
                    style: {
                        fontSize: '9px', fontWeight: 700, padding: '1px 6px', borderRadius: '8px',
                        background: LIVE_CHIP_COLORS[chip.tone].bg, color: LIVE_CHIP_COLORS[chip.tone].fg,
                        display: 'inline-flex', alignItems: 'center', gap: '3px',
                    }
                }, [
                    chip.tone === 'good' ? createElement('span', { key: 'dot', style: { width: 5, height: 5, borderRadius: '50%', background: LIVE_CHIP_COLORS.good.fg, display: 'inline-block' } }) : null,
                    chip.label,
                ]) : null,
            ]),
            createElement('div', { key: 'counts', style: { fontSize: '10px', color: '#64748b', marginTop: '1px' } },
                showDelta
                    ? sprintf(_x('Saved %1$s → Live %2$s', '%1$s: saved score for delta, %2$s: score', 'digispot-ai'), savedScoreForDelta, score)
                    : sprintf(_x('%1$s critical · %2$s warnings', '%1$s: critical count, %2$s: warning count', 'digispot-ai'), criticalCount, warningCount)
            ),
        ]),
    ]);
}

/** Full issues list with severity badges, recommendations, and AI fix buttons. */
function IssuesList({ issues, bridge }: { issues: AnalysisIssue[]; bridge: EditorBridge }) {
    const postId = bridge.postId;
    const [expandedId, setExpandedId] = useState(null as string | null);
    const [fixingId, setFixingId] = useState(null as string | null);
    const [fixResult, setFixResult] = useState(null as { checkerId: string; success: boolean; value?: string } | null);
    const [pendingFixes, setPendingFixes] = useState({} as Record<string, any>);

    // Sort: critical first, then warning, then info, then success
    const severityOrder: Record<string, number> = { critical: 0, warning: 1, info: 2, success: 3 };
    const sorted = [...issues].sort((a: AnalysisIssue, b: AnalysisIssue) => {
        const aOrd = severityOrder[a.severity] ?? 9;
        const bOrd = severityOrder[b.severity] ?? 9;
        return aOrd !== bOrd ? aOrd - bOrd : a.score - b.score;
    });

    // Only show non-success issues (the ones that matter)
    const actionable = sorted.filter((i: AnalysisIssue) => i.severity !== 'success');

    async function generateAiFix(issue: AnalysisIssue) {
        const fixInfo = AI_FIXABLE_CHECKERS[issue.checker_id];
        if (!fixInfo) return;

        // Word-count content fixes need a place to put the generated
        // paragraph — a builder editor has no builder-neutral insertion
        // point (see EditorBridge.insertHtmlBlock's docblock).
        if (fixInfo.isContent && !bridge.insertHtmlBlock) {
            return;
        }

        if (!canOfferAiFix(issue)) {
            const capability = getAiFixCapability(issue.checker_id, issue);
            bridge.notify('info', capability.canFix === false ? capability.userHint : __('AI Fix is not available for this issue.', 'digispot-ai'));
            return;
        }

        setFixingId(issue.checker_id);
        setFixResult(null);
        try {
            const snap = bridge.snapshot();
            const postTitle = snap.title || '';
            const postContent = snap.content || '';
            const excerpt = postContent.replace(/<[^>]+>/g, '').substring(0, 300);

            // Try to get focus keyword from meta if available
            const meta = snap.editorMeta as Record<string, any>;
            const focusKeyword = meta && meta._digispot_focus_keyword ? meta._digispot_focus_keyword : '';

            const capability = getAiFixCapability(issue.checker_id, issue);
            const fieldKey =
                issue.checker_id === 'meta_title'
                    ? 'meta_title'
                    : issue.checker_id === 'meta_description'
                      ? 'meta_description'
                      : issue.checker_id === 'h1_tag'
                        ? 'h1'
                        : issue.checker_id === 'focus_keyword'
                          ? 'focus_keyword'
                          : '';

            let variables: Record<string, string> = {
                title: postTitle,
                description: excerpt,
                content: excerpt,
                currentValue: String(issue.data?.current_value || ''),
                focusKeyword: focusKeyword || '(not set)',
                url: '',
            };

            if (fieldKey) {
                const built = buildAiFixVariables(fieldKey, {
                    title: postTitle,
                    message: issue.message,
                    recommendation: issue.recommendation,
                    enriched: {
                        title: meta?._digispot_meta_title || '',
                        description: meta?._digispot_meta_description || '',
                        focus_keyword: focusKeyword,
                        fallback_description: excerpt,
                    },
                    issueData: issue.data as any,
                    reasonCode: capability.canFix ? capability.reasonCode : issue.message,
                });
                variables = { ...variables, ...built.variables };
                variables.currentValue = built.currentValue;
            }

            const generated = await generateSeoContentWithAI(fixInfo.templateId, variables, postId, bridge.notify);

            if (generated) {
                if (isNoOpSuggestion(variables.currentValue || '', generated)) {
                    bridge.notify('error', sprintf(_x('AI returned the same %s as current — skipped to avoid a no-op.', '%s: label', 'digispot-ai'), fixInfo.label));
                    return;
                }
                // Content fixes are inserted on Accept, not here: Reject can't
                // take a block back out through the editor-neutral bridge.
                setPendingFixes((prev: Record<string, any>) => ({ ...prev, [issue.checker_id]: generated }));
            } else {
                bridge.notify('error', sprintf(_x('Failed to generate %s.', '%s: label', 'digispot-ai'), fixInfo.label));
            }
        } catch (err) {
            // generateSeoContentWithAI already surfaces the snackbar with the real error.
            console.error('SEO panel AI fix error:', err);
        } finally {
            setFixingId(null);
        }
    }

    async function applyPendingFix(issue: AnalysisIssue) {
        const fixInfo = AI_FIXABLE_CHECKERS[issue.checker_id];
        const generated = pendingFixes[issue.checker_id];
        if (!fixInfo || !generated) return;

        setFixingId(issue.checker_id); // Show applying state
        try {
            const postType = bridge.postType;

            const changes: Record<string, any> = {};
            if (fixInfo.isMeta) {
                changes.meta = { [fixInfo.field]: generated };
            } else if (!fixInfo.isContent) {
                changes[fixInfo.field] = generated;
            }

            if (!fixInfo.isContent) {
                await wp.apiRequest({
                    path: '/digispot-ai/v1/update-content',
                    method: 'POST',
                    data: { id: postId, type: postType, changes }
                });
            }

            if (fixInfo.isPostTitle) {
                await bridge.applyTitle(generated);
            } else if (fixInfo.isContent) {
                // Into the editor only; it is saved with the post when the user updates it.
                bridge.insertHtmlBlock?.(generated);
            } else if (fixInfo.isMeta && AI_FIX_DRAFT_META_KEY[fixInfo.field]) {
                // Nudge the live-score draft store so the score refreshes on its
                // own — no more "Update the post to see your new score".
                const current = (draftStore.get('seoMeta') as Record<string, any>) || {};
                draftStore.set('seoMeta', { ...current, [AI_FIX_DRAFT_META_KEY[fixInfo.field]]: generated });
                noteMetaFieldSaved(postId, AI_FIX_DRAFT_META_KEY[fixInfo.field], generated);
            }

            // Remove from pending, show success
            setPendingFixes((prev: Record<string, any>) => {
                const next = { ...prev };
                delete next[issue.checker_id];
                return next;
            });
            setFixResult({ checkerId: issue.checker_id, success: true, value: generated });

            bridge.notify('success', sprintf(_x('%s applied.', '%s: label', 'digispot-ai'), fixInfo.label));
        } catch (err) {
            bridge.notify('error', sprintf(_x('Failed to apply %s.', '%s: label', 'digispot-ai'), fixInfo.label));
        } finally {
            setFixingId(null);
        }
    }

    function rejectPendingFix(checkerId: string) {
        // Nothing was written yet (content fixes are inserted on Accept).
        setPendingFixes((prev: Record<string, any>) => {
            const next = { ...prev };
            delete next[checkerId];
            return next;
        });
    }

    if (actionable.length === 0) {
        return createElement('div', {
            style: { padding: '16px', textAlign: 'center', color: '#00a32a', fontSize: '12px', fontWeight: '500' }
        }, __('✓ No issues found. Great SEO!', 'digispot-ai'));
    }

    return createElement('div', { style: { padding: '0' } },
        actionable.map((issue: AnalysisIssue) => {
            const isExpanded = expandedId === issue.checker_id;
            const isFixable = canOfferAiFix(issue) && !(AI_FIXABLE_CHECKERS[issue.checker_id]?.isContent && !bridge.insertHtmlBlock);
            const isFixing = fixingId === issue.checker_id;
            const wasFixed = fixResult?.checkerId === issue.checker_id && fixResult?.success;

            return createElement('div', {
                key: issue.checker_id,
                style: {
                    borderBottom: '1px solid #f1f5f9',
                    cursor: 'pointer',
                }
            }, [
                // Issue header row (always visible)
                createElement('div', {
                    key: 'header',
                    onClick: () => setExpandedId(isExpanded ? null : issue.checker_id),
                    style: {
                        display: 'flex', alignItems: 'center', gap: '8px',
                        padding: '8px 12px', fontSize: '12px',
                        background: isExpanded ? '#f8fafc' : 'transparent',
                        transition: 'background 0.1s',
                    }
                }, [
                    // Severity icon
                    createElement('span', {
                        key: 'sev',
                        style: { color: severityColor(issue.severity), fontSize: '12px', flexShrink: 0, width: '14px', textAlign: 'center' }
                    }, severityIcon(issue.severity)),
                    // Checker name (+ "after save" for the 7 checkers that only run on the live page)
                    createElement('span', {
                        key: 'name',
                        style: { flex: 1, color: '#374151', fontWeight: '500', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }
                    }, issue.stored ? sprintf(_x('%s · after save', '%s: checker name', 'digispot-ai'), issue.checker_name) : issue.checker_name),
                    // Score badge
                    createElement('span', {
                        key: 'score',
                        style: {
                            fontSize: '10px', fontWeight: '600', color: severityColor(issue.severity),
                            background: issue.severity === 'critical' ? '#fef2f2' : issue.severity === 'warning' ? '#fffbeb' : '#f0f9ff',
                            padding: '2px 6px', borderRadius: '8px', whiteSpace: 'nowrap',
                        }
                    }, `${issue.score}`),
                    // Expand arrow
                    createElement('span', {
                        key: 'arrow',
                        style: { fontSize: '10px', color: '#94a3b8', transition: 'transform 0.15s', transform: isExpanded ? 'rotate(180deg)' : 'rotate(0deg)' }
                    }, '▼'),
                ]),

                // Expanded details
                ...(isExpanded ? [
                    createElement('div', {
                        key: 'details',
                        style: { padding: '0 12px 10px 34px', fontSize: '11px', lineHeight: '1.5' }
                    }, [
                        // Message
                        createElement('div', {
                            key: 'msg',
                            style: { color: '#4b5563', marginBottom: '6px' }
                        }, issue.message),
                        // Recommendation
                        issue.recommendation ? createElement('div', {
                            key: 'rec',
                            style: {
                                color: '#1e40af', background: '#eff6ff', padding: '6px 8px',
                                borderRadius: '4px', fontSize: '11px', marginBottom: '8px',
                                borderLeft: '3px solid #3b82f6'
                            }
                        }, [
                            createElement('strong', { key: 'rl' }, __('Fix:', 'digispot-ai') + ' '),
                            issue.recommendation,
                        ]) : null,
                        // AI Fix or Preview block
                        isFixable ? (
                            pendingFixes[issue.checker_id] ? (
                                // Preview state
                                createElement('div', {
                                    key: 'preview-box',
                                    style: {
                                        background: '#fff', border: '1px solid #cbd5e1', borderRadius: '4px',
                                        padding: '8px', marginTop: '8px'
                                    }
                                }, [
                                    createElement('div', {
                                        key: 'preview-label',
                                        style: { fontSize: '10px', color: '#64748b', fontWeight: '600', marginBottom: '4px', textTransform: 'uppercase' }
                                    }, __('Generated Fix Preview:', 'digispot-ai')),
                                    createElement('div', {
                                        key: 'preview-content',
                                        style: { fontSize: '12px', color: '#1e293b', marginBottom: '8px', wordBreak: 'break-word' }
                                    }, pendingFixes[issue.checker_id]),
                                    createElement('div', {
                                        key: 'actions',
                                        style: { display: 'flex', gap: '8px' }
                                    }, [
                                        createElement('button', {
                                            key: 'accept-btn',
                                            disabled: isFixing,
                                            onClick: (e: Event) => { e.stopPropagation(); applyPendingFix(issue); },
                                            style: {
                                                display: 'inline-flex', alignItems: 'center', gap: '4px',
                                                padding: '4px 10px', fontSize: '11px', fontWeight: '500',
                                                background: '#22c55e', color: '#fff', border: 'none', borderRadius: '4px',
                                                cursor: isFixing ? 'wait' : 'pointer', opacity: isFixing ? 0.7 : 1,
                                            }
                                        }, isFixing ? __('⏳ Saving…', 'digispot-ai') : __('✓ Accept', 'digispot-ai')),
                                        createElement('button', {
                                            key: 'reject-btn',
                                            disabled: isFixing,
                                            onClick: (e: Event) => { e.stopPropagation(); rejectPendingFix(issue.checker_id); },
                                            style: {
                                                display: 'inline-flex', alignItems: 'center', gap: '4px',
                                                padding: '4px 10px', fontSize: '11px', fontWeight: '500',
                                                background: '#fff', color: '#ef4444', border: '1px solid #fca5a5', borderRadius: '4px',
                                                cursor: isFixing ? 'wait' : 'pointer', opacity: isFixing ? 0.7 : 1,
                                            }
                                        }, __('✕ Reject', 'digispot-ai'))
                                    ])
                                ])
                            ) : (
                                // Default AI Fix button
                                createElement('button', {
                                    key: 'fix-btn',
                                    disabled: isFixing,
                                    onClick: (e: Event) => { e.stopPropagation(); generateAiFix(issue); },
                                    style: {
                                        display: 'inline-flex', alignItems: 'center', gap: '4px',
                                        padding: '4px 10px', fontSize: '11px', fontWeight: '500',
                                        background: wasFixed ? '#dcfce7' : '#2271b1', color: wasFixed ? '#166534' : '#fff',
                                        border: 'none', borderRadius: '4px', cursor: isFixing ? 'wait' : 'pointer',
                                        opacity: isFixing ? 0.7 : 1,
                                    }
                                }, isFixing ? __('⏳ Generating…', 'digispot-ai')
                                    : wasFixed ? sprintf(_x('✓ Fixed: %s…', '%s: substring', 'digispot-ai'), fixResult?.value?.substring(0, 30))
                                        : sprintf(_x('✨ AI Fix %s', '%s: label', 'digispot-ai'), AI_FIXABLE_CHECKERS[issue.checker_id]?.label)
                                )
                            )
                        ) : null,
                    ].filter(Boolean)),
                ] : []),
            ]);
        })
    );
}

interface DemandTermLite {
    keyword: string;
    volume: number | null;
    volume_status: string;
    cpc: number | null;
    brand?: boolean;
}

const VOLUME_FORMAT = new Intl.NumberFormat('en-US');

/**
 * Top searched phrases for this page (stored lookups only — opening the editor never
 * spends the account's daily keyword lookups). Hidden when nothing is measured yet.
 */
function SearchedPhrases({ postId, adminUrl }: { postId: number; adminUrl: string }) {
    const [terms, setTerms] = useState([] as DemandTermLite[]);
    const [market, setMarket] = useState('');

    useEffect(() => {
        let cancelled = false;
        wp.apiRequest({ path: `/digispot-ai/v1/cloud/keywords/page/${postId}?cached_only=1`, method: 'GET' })
            .then((d: { connected?: boolean; terms?: DemandTermLite[]; stand_ins?: DemandTermLite[]; market_label?: string } | null) => {
                if (cancelled || !d || !d.connected) return;
                const measured = [...(d.terms || []), ...(d.stand_ins || [])].filter(
                    (t: DemandTermLite) => t.volume_status === 'OK' && (t.volume || 0) > 0
                );
                // Non-brand first: the writer is choosing words strangers search for.
                measured.sort((a: DemandTermLite, b: DemandTermLite) => Number(!!a.brand) - Number(!!b.brand));
                setTerms(measured.slice(0, 3));
                setMarket(d.market_label || '');
            })
            .catch(() => { /* optional block: stay hidden (not published, not connected, offline) */ });
        return () => { cancelled = true; };
    }, [postId]);

    if (terms.length === 0) return null;

    return createElement('div', {
        style: { padding: '8px 12px', borderBottom: '1px solid #e2e8f0', background: '#fff' },
    }, [
        createElement('div', {
            key: 'h',
            style: { display: 'flex', justifyContent: 'space-between', alignItems: 'baseline', marginBottom: '4px' },
        }, [
            createElement('span', { key: 't', style: { fontSize: '11px', fontWeight: 600, color: '#1e293b' } }, __('Searched phrases', 'digispot-ai')),
            createElement('span', { key: 'm', style: { fontSize: '10px', color: '#94a3b8' } }, market ? sprintf(_x('%s · /mo', '%s: market', 'digispot-ai'), market) : '/mo'),
        ]),
        ...terms.map((t: DemandTermLite) => createElement('div', {
            key: t.keyword,
            style: { display: 'flex', alignItems: 'center', gap: '6px', fontSize: '11px', lineHeight: '18px' },
        }, [
            createElement('span', {
                key: 'k', title: t.keyword,
                style: { flex: 1, minWidth: 0, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap', color: '#334155' },
            }, t.keyword),
            createElement('span', { key: 'v', style: { fontWeight: 700, color: '#0f172a', fontVariantNumeric: 'tabular-nums' } },
                VOLUME_FORMAT.format(Math.round(t.volume || 0))),
            t.cpc && t.cpc > 0
                ? createElement('span', { key: 'c', style: { color: '#64748b', fontVariantNumeric: 'tabular-nums', width: '42px', textAlign: 'right' } }, `$${t.cpc.toFixed(2)}`)
                : createElement('span', { key: 'c', style: { width: '42px' } }),
        ])),
        createElement('a', {
            key: 'more',
            href: `${adminUrl}admin.php?page=digispot-ai#/seo-audit/${postId}`,
            target: '_blank', rel: 'noopener',
            style: { display: 'inline-block', marginTop: '2px', fontSize: '10px', color: '#2271b1', textDecoration: 'none' },
        }, __('All phrases, CPC and insights →', 'digispot-ai')),
    ]);
}

/**
 * Editor-agnostic SEO panel body: score bar + full issues list + meta/social
 * tabs — extracted from UnifiedSeoPanel.tsx (1.0.1) so the same component
 * mounts in Gutenberg's sidebar (via UnifiedSeoPanel's thin wrapper) and the
 * Elementor/Beaver Builder in-builder dock (BuilderDock.tsx), differing only
 * in which EditorBridge they pass.
 */
export default function SeoPanelCore({ bridge, suggestedFix, adminUrl, coexist, extraHeader, onState }: SeoPanelCoreProps) {
    const postId = bridge.postId;
    const [activeTab, setActiveTab] = useState('seo' as 'seo' | 'social' | 'issues');
    // Bumped when an agent suggestion is approved in the sidebar: remounting the
    // meta panel re-reads the saved fields and keeps the user's other unsaved edits.
    const [metaVersion, setMetaVersion] = useState(0);
    // The SAVED analysis (GET /seo-audit/analysis/:id) — shown before the first
    // live preview lands, and whenever live scoring is off (module/filter).
    const [analysis, setAnalysis] = useState(null as AnalysisData | null);
    const [loading, setLoading] = useState(true);

    useEffect(() => {
        let cancelled = false;
        async function fetchAnalysis() {
            setLoading(true);
            try {
                const data = await wp.apiRequest({
                    path: `/digispot-ai/v1/seo-audit/analysis/${postId}`,
                    method: 'GET',
                });
                if (!cancelled) setAnalysis(data);
            } catch {
                if (!cancelled) setAnalysis(null);
            } finally {
                if (!cancelled) setLoading(false);
            }
        }
        fetchAnalysis();
        return () => { cancelled = true; };
    }, [postId]);

    const live = useLiveScore(bridge);
    const liveEnabled = live.state !== 'disabled';

    // The live preview wins once one has arrived; the saved analysis is only
    // the fallback shown before the first preview (or when live scoring is off).
    const effective: AnalysisData | null = live.result
        ? {
            overall_score: live.result.overall_score,
            grade: live.result.grade,
            issues_count: live.result.total_issues,
            critical_count: live.result.critical_issues,
            warning_count: live.result.warning_issues,
            issues: live.result.issues as unknown as AnalysisIssue[],
        }
        : analysis;

    const score = effective?.overall_score || 0;
    const color = scoreColor(score);

    const issues = effective?.issues || [];
    const actionableCount = issues.filter((i: AnalysisIssue) => i.severity !== 'success').length;
    const pendingCount = live.result?.pending_checkers?.length || 0;

    let hasDraftContent = true;
    try {
        const snap = bridge.snapshot();
        hasDraftContent = snap.content.replace(/<[^>]+>/g, '').trim().length > 0 || !!snap.title;
    } catch { /* assume non-empty */ }

    const isEmptyState = liveEnabled && !analysis && !live.result && !hasDraftContent && live.state !== 'error';
    const isErrorState = live.state === 'error' && !live.result && !analysis;

    const draftScored = !!live.result?.builder?.draft_scored;
    const displayState: LiveScoreState = liveEnabled ? live.state : 'disabled';
    useEffect(() => {
        onState?.({ score, color, state: displayState, draftScored });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [score, color, displayState, draftScored]);

    const tabButtonStyle = (isActive: boolean) => ({
        flex: 1,
        padding: '10px 8px',
        border: 'none',
        borderBottom: isActive ? '2px solid #2271b1' : '2px solid transparent',
        backgroundColor: isActive ? '#f8fafc' : 'transparent',
        color: isActive ? '#2271b1' : '#64748b',
        cursor: 'pointer',
        fontSize: '12px',
        fontWeight: isActive ? '600' : '500',
        transition: 'all 0.15s ease',
    });

    // Another SEO plugin prints the tags: say so once, with the way out.
    const coexistOwner = coexist?.headOwner || '';

    return createElement('div', { className: 'digispot-gutenberg-panel', style: { height: '100%', display: 'flex', flexDirection: 'column' } }, [
        extraHeader || null,
        ...(coexistOwner ? [
            createElement(wp.components.Notice, { key: 'coexist', status: 'info', isDismissible: false, className: 'digispot-coexist-notice' }, [
                createElement('span', { key: 't' }, coexistCompact(coexistOwner) + ' '),
                coexist?.importUrl ? createElement('a', { key: 'a', href: coexist.importUrl }, coexist?.imported ? sprintf(_x('Switch off %s', '%s: coexist owner', 'digispot-ai'), coexistOwner) : sprintf(_x('Import from %s', '%s: coexist owner', 'digispot-ai'), coexistOwner)) : null,
            ]),
        ] : []),
        // Score bar: four states — loading skeleton, empty (new draft), error
        // (retry, last score kept), populated (score + live chip + hints).
        ...(isErrorState ? [
            createElement('div', { key: 'error', style: { padding: '10px 16px', background: '#fcf0f1', borderBottom: '1px solid #f0b8bc', fontSize: '11px', color: '#8a1f28', display: 'flex', alignItems: 'center', justifyContent: 'space-between' } }, [
                createElement('span', { key: 'msg' }, __('Couldn\'t check this draft', 'digispot-ai')),
                createElement('button', {
                    key: 'retry', onClick: () => live.refresh(),
                    style: { fontSize: '11px', fontWeight: 600, color: '#8a1f28', background: 'transparent', border: '1px solid #8a1f28', borderRadius: 4, padding: '2px 8px', cursor: 'pointer' },
                }, __('Retry', 'digispot-ai')),
            ]),
        ] : isEmptyState ? [
            createElement('div', { key: 'empty-score', style: { padding: '10px 16px', background: '#f8fafc', borderBottom: '1px solid #e2e8f0', fontSize: '11px', color: '#6b7280', textAlign: 'center' } },
                __('Start writing — your score appears as you type.', 'digispot-ai')
            ),
        ] : (effective && score > 0) ? [
            createElement(SeoScoreBar, { key: 'score', analysis: effective, color, liveState: liveEnabled ? live.state : undefined, savedScoreForDelta: live.result?.saved_score ?? null }),
            live.hints.length > 0 ? createElement('div', {
                key: 'hints',
                style: { display: 'flex', flexWrap: 'wrap', gap: '4px', padding: '6px 16px 8px', background: '#f8fafc', borderBottom: '1px solid #e2e8f0' },
            }, live.hints.slice(0, 4).map((h) => createElement('span', {
                key: h.id,
                style: {
                    fontSize: '10px', padding: '2px 6px', borderRadius: '8px',
                    background: LIVE_CHIP_COLORS[h.tone].bg, color: LIVE_CHIP_COLORS[h.tone].fg,
                },
            }, h.label))) : null,
            live.result?.head_owner === 'other' ? createElement('div', {
                key: 'head-owner', style: { padding: '6px 16px', fontSize: '10px', color: '#674e00', background: '#fcf9e8', borderBottom: '1px solid #f0e6b8' },
            }, __('Another SEO plugin controls your tags, so the description, canonical and social tags are scored as that plugin prints them.', 'digispot-ai')) : null,
        ] : loading ? [
            createElement('div', { key: 'loading', style: { padding: '10px 16px', textAlign: 'center', color: '#6b7280', fontSize: '11px' } }, __('Loading SEO score…', 'digispot-ai')),
        ] : [
            createElement('div', { key: 'no-data', style: { padding: '10px 16px', background: '#f8fafc', borderBottom: '1px solid #e2e8f0', fontSize: '11px', color: '#6b7280', textAlign: 'center' } }, [
                createElement('span', { key: 'ic', className: 'dashicons dashicons-info', style: { fontSize: '13px', verticalAlign: 'middle', marginRight: '4px' } }),
                liveEnabled ? __('Start writing — your score appears as you type.', 'digispot-ai') : __('SEO analysis runs after publish/update.', 'digispot-ai'),
            ]),
        ]),

        createElement(AgentSuggestions, { key: 'agent', postId, adminUrl, notify: bridge.notify, onApplied: () => setMetaVersion((n: number) => n + 1) }),
        createElement(SearchedPhrases, { key: 'demand', postId, adminUrl }),
        createElement(LinkOpportunities, { key: 'links', postId, adminUrl }),

        // Tab Navigation (3 tabs: SEO Meta, Social Cards, Issues)
        createElement('div', {
            key: 'tabs',
            style: {
                display: 'flex',
                borderBottom: '1px solid #e2e8f0',
                position: 'sticky', top: 0, backgroundColor: '#fff', zIndex: 10
            }
        }, [
            createElement('button', {
                key: 'seo-tab',
                onClick: () => setActiveTab('seo'),
                style: tabButtonStyle(activeTab === 'seo')
            }, __('SEO Meta', 'digispot-ai')),
            bridge.kind === 'gutenberg' ? createElement('button', {
                key: 'social-tab',
                onClick: () => setActiveTab('social'),
                style: tabButtonStyle(activeTab === 'social')
            }, __('Social Cards', 'digispot-ai')) : null,
            createElement('button', {
                key: 'issues-tab',
                onClick: () => setActiveTab('issues'),
                style: tabButtonStyle(activeTab === 'issues')
            }, [
                __('Issues', 'digispot-ai'),
                actionableCount > 0 ? createElement('span', {
                    key: 'badge',
                    style: {
                        display: 'inline-block', marginLeft: '4px',
                        background: '#d63638', color: '#fff', fontSize: '9px', fontWeight: '700',
                        padding: '1px 5px', borderRadius: '8px', verticalAlign: 'middle',
                    }
                }, String(actionableCount)) : null,
            ]),
        ]),

        // Tab Content
        createElement('div', {
            key: 'content',
            style: { flex: 1, overflowY: 'auto', padding: activeTab === 'seo' ? 0 : activeTab === 'issues' ? 0 : '16px' }
        },
            activeTab === 'issues'
                ? createElement('div', null, [
                    issues.length > 0
                        ? createElement(IssuesList, { key: 'list', issues, bridge })
                        : createElement('div', { key: 'empty', style: { padding: '20px 16px', textAlign: 'center', color: '#6b7280', fontSize: '12px' } },
                            loading && !liveEnabled ? __('Loading…', 'digispot-ai') : liveEnabled ? __('Start writing — your score appears as you type.', 'digispot-ai') : __('No analysis data yet. Publish or update the post to trigger analysis.', 'digispot-ai')
                        ),
                    pendingCount > 0 ? createElement('div', {
                        key: 'pending', style: { padding: '8px 12px', fontSize: '11px', color: '#64748b', borderTop: '1px solid #f1f5f9', textAlign: 'center' },
                    }, sprintf(_nx('%s check run on the live page after you save', '%s checks run on the live page after you save', pendingCount, '%s: pending count', 'digispot-ai'), pendingCount)) : null,
                    // Full report link at the bottom
                    score > 0 ? createElement('div', {
                        key: 'report-link',
                        style: { padding: '8px 12px', borderTop: '1px solid #f1f5f9', textAlign: 'center' }
                    },
                        createElement('a', {
                            href: `${adminUrl}admin.php?page=digispot-ai#/seo-audit/${postId}`,
                            target: '_blank', rel: 'noopener',
                            style: { fontSize: '11px', color: '#2271b1', textDecoration: 'none', fontWeight: '500' }
                        }, __('View Full Report →', 'digispot-ai'))
                    ) : null,
                ])
                : activeTab === 'seo'
                    ? createElement(SeoMetaPanel, { key: `meta-${metaVersion}`, postId, bridge, suggested_fix: suggestedFix })
                    // Social tab is Gutenberg-only (gated at the tab button above): SocialCardsUnified reads core/editor directly, not through the bridge.
                    : createElement(SocialCardsUnified, { postId })
        ),
    ]);
}
