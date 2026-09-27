// Declare WordPress global types
declare const wp: any;

import SeoMetaPanel from '../seo-meta-panel/SeoMetaPanel';
import SocialCardsUnified from './SocialCardsUnified';
import { generateSeoContentWithAI } from '../api/handleMetaDetails';
import {
    buildAiFixVariables,
    getAiFixCapability,
    isNoOpSuggestion,
} from '../../lib/ai-fix-checkers';

const { createElement, useState, useEffect } = wp.element;

interface AnalysisIssue {
    id: number;
    checker_id: string;
    checker_name: string;
    category: string;
    severity: string;
    score: number;
    message: string;
    recommendation: string;
    data?: Record<string, any>;
}

interface AnalysisData {
    overall_score: number;
    grade: string;
    issues_count: number;
    critical_count: number;
    warning_count: number;
    issues?: AnalysisIssue[];
}

interface UnifiedSeoPanelProps {
    postId: number;
    suggested_fix?: any;
}

// Checkers whose value can be fixed with AI from the sidebar
const AI_FIXABLE_CHECKERS: Record<string, { field: string; templateId: string; label: string; isMeta?: boolean; isPostTitle?: boolean; isContent?: boolean }> = {
    meta_title: { field: 'title', templateId: 'meta-title', label: 'Meta Title', isMeta: true },
    meta_description: { field: 'description', templateId: 'meta-description', label: 'Meta Description', isMeta: true },
    focus_keyword: { field: 'focus_keyword', templateId: 'focus-keyword', label: 'Focus Keyword', isMeta: true },
    h1_tag: { field: 'h1', templateId: 'h1-tag', label: 'H1 Tag', isPostTitle: true },
    og_tags: { field: 'og_title', templateId: 'og-title', label: 'OG Title', isMeta: true },
    word_count: { field: 'content', templateId: 'content-expand', label: 'Word Count', isContent: true },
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

function severityColor(sev: string): string {
    if (sev === 'critical') return '#d63638';
    if (sev === 'warning') return '#dba617';
    if (sev === 'info') return '#2271b1';
    return '#00a32a';
}

function severityIcon(sev: string): string {
    if (sev === 'critical') return '⚠';
    if (sev === 'warning') return '⚡';
    if (sev === 'info') return 'ℹ';
    return '✓';
}

/** Compact SEO Score bar for the Gutenberg sidebar. */
function SeoScoreBar({ analysis, color }: { analysis: AnalysisData; color: string }) {
    const score = analysis.overall_score;
    const grade = analysis.grade || 'N/A';

    // Compute counts from the actual issues array (top-level counts may be stale/zero)
    const issues = analysis.issues || [];
    const criticalCount = issues.filter((i: AnalysisIssue) => i.severity === 'critical' && i.score < 90).length;
    const warningCount = issues.filter((i: AnalysisIssue) => i.severity === 'warning' && i.score < 90).length;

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
            createElement('div', { key: 'grade', style: { fontSize: '13px', fontWeight: '600', color: '#1e293b' } }, [
                'SEO: ',
                createElement('span', { key: 'val', style: { color } }, ucfirst(grade))
            ]),
            createElement('div', { key: 'counts', style: { fontSize: '10px', color: '#64748b', marginTop: '1px' } },
                `${criticalCount} critical · ${warningCount} warnings`
            ),
        ]),
    ]);
}

/** Full issues list with severity badges, recommendations, and AI fix buttons. */
function IssuesList({ issues, postId }: { issues: AnalysisIssue[]; postId: number }) {
    const [expandedId, setExpandedId] = useState(null as number | null);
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

        if (!canOfferAiFix(issue)) {
            const capability = getAiFixCapability(issue.checker_id, issue);
            wp.data.dispatch('core/notices').createNotice(
                'info',
                capability.canFix === false ? capability.userHint : 'AI Fix is not available for this issue.',
                { type: 'snackbar', isDismissible: true }
            );
            return;
        }

        setFixingId(issue.checker_id);
        setFixResult(null);
        try {
            const postTitle = wp.data.select('core/editor').getEditedPostAttribute('title') || '';
            const postContent = wp.data.select('core/editor').getEditedPostAttribute('content') || '';
            const excerpt = postContent.replace(/<[^>]+>/g, '').substring(0, 300);

            // Try to get focus keyword from meta if available
            const meta = wp.data.select('core/editor').getEditedPostAttribute('meta');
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
                        title: meta?._digispot_title || '',
                        description: meta?._digispot_description || '',
                        focus_keyword: focusKeyword,
                        fallback_description: excerpt,
                    },
                    issueData: issue.data as any,
                    reasonCode: capability.canFix ? capability.reasonCode : issue.message,
                });
                variables = { ...variables, ...built.variables };
                variables.currentValue = built.currentValue;
            }

            const generated = await generateSeoContentWithAI(fixInfo.templateId, variables, postId);

            if (generated) {
                if (isNoOpSuggestion(variables.currentValue || '', generated)) {
                    wp.data.dispatch('core/notices').createErrorNotice(
                        `AI returned the same ${fixInfo.label} as current — skipped to avoid a no-op.`,
                        { type: 'snackbar', isDismissible: true }
                    );
                    return;
                }
                if (fixInfo.isContent && wp.blocks && wp.data.select('core/editor')) {
                    const block = wp.blocks.createBlock('core/paragraph', { content: generated });
                    wp.data.dispatch('core/editor').insertBlocks(block);
                    setPendingFixes((prev: Record<string, any>) => ({ ...prev, [issue.checker_id]: { value: generated, clientId: block.clientId } }));
                } else {
                    setPendingFixes((prev: Record<string, any>) => ({ ...prev, [issue.checker_id]: generated }));
                }
            } else {
                wp.data.dispatch('core/notices').createErrorNotice(
                    `Failed to generate ${fixInfo.label}.`,
                    { type: 'snackbar', isDismissible: true }
                );
            }
        } catch (err) {
            // generateSeoContentWithAI already surfaces the snackbar with the real error.
            console.error('Gutenberg AI fix error:', err);
        } finally {
            setFixingId(null);
        }
    }

    async function applyPendingFix(issue: AnalysisIssue) {
        const fixInfo = AI_FIXABLE_CHECKERS[issue.checker_id];
        const pending = pendingFixes[issue.checker_id];
        const generated = typeof pending === 'string' ? pending : pending?.value;
        if (!fixInfo || !generated) return;

        setFixingId(issue.checker_id); // Show applying state
        try {
            const postType = wp.data.select('core/editor').getCurrentPostType();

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
                wp.data.dispatch('core/editor').editPost({ title: generated });
            } else if (fixInfo.isContent) {
                wp.data.dispatch('core/editor').savePost();
            }

            // Remove from pending, show success
            setPendingFixes((prev: Record<string, any>) => {
                const next = { ...prev };
                delete next[issue.checker_id];
                return next;
            });
            setFixResult({ checkerId: issue.checker_id, success: true, value: generated });

            wp.data.dispatch('core/notices').createSuccessNotice(
                `${fixInfo.label} fixed! Please "Update" the post to see your new SEO score.`,
                { type: 'snackbar', isDismissible: true }
            );
        } catch (err) {
            wp.data.dispatch('core/notices').createErrorNotice(
                `Failed to apply ${fixInfo.label}.`,
                { type: 'snackbar', isDismissible: true }
            );
        } finally {
            setFixingId(null);
        }
    }

    function rejectPendingFix(checkerId: string) {
        const pending = pendingFixes[checkerId];
        if (pending && typeof pending !== 'string' && pending.clientId) {
            wp.data.dispatch('core/editor').removeBlock(pending.clientId);
        }
        setPendingFixes((prev: Record<string, any>) => {
            const next = { ...prev };
            delete next[checkerId];
            return next;
        });
    }

    if (actionable.length === 0) {
        return createElement('div', {
            style: { padding: '16px', textAlign: 'center', color: '#00a32a', fontSize: '12px', fontWeight: '500' }
        }, '✓ No issues found. Great SEO!');
    }

    return createElement('div', { style: { padding: '0' } },
        actionable.map((issue: AnalysisIssue) => {
            const isExpanded = expandedId === issue.id;
            const isFixable = canOfferAiFix(issue);
            const isFixing = fixingId === issue.checker_id;
            const wasFixed = fixResult?.checkerId === issue.checker_id && fixResult?.success;

            return createElement('div', {
                key: issue.id,
                style: {
                    borderBottom: '1px solid #f1f5f9',
                    cursor: 'pointer',
                }
            }, [
                // Issue header row (always visible)
                createElement('div', {
                    key: 'header',
                    onClick: () => setExpandedId(isExpanded ? null : issue.id),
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
                    // Checker name
                    createElement('span', {
                        key: 'name',
                        style: { flex: 1, color: '#374151', fontWeight: '500', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }
                    }, issue.checker_name),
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
                            createElement('strong', { key: 'rl' }, 'Fix: '),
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
                                    }, 'Generated Fix Preview:'),
                                    createElement('div', {
                                        key: 'preview-content',
                                        style: { fontSize: '12px', color: '#1e293b', marginBottom: '8px', wordBreak: 'break-word' }
                                    }, typeof pendingFixes[issue.checker_id] === 'string' ? pendingFixes[issue.checker_id] : pendingFixes[issue.checker_id].value),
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
                                        }, isFixing ? '⏳ Saving…' : '✓ Accept'),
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
                                        }, '✕ Reject')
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
                                }, isFixing ? '⏳ Generating…'
                                    : wasFixed ? `✓ Fixed: ${fixResult?.value?.substring(0, 30)}…`
                                        : `✨ AI Fix ${AI_FIXABLE_CHECKERS[issue.checker_id]?.label}`
                                )
                            )
                        ) : null,
                    ].filter(Boolean)),
                ] : []),
            ]);
        })
    );
}

/** Main widget: score bar + full issues list + meta/social tabs */
export default function UnifiedSeoPanel({ postId, suggested_fix }: UnifiedSeoPanelProps) {
    const [activeTab, setActiveTab] = useState('seo' as 'seo' | 'social' | 'issues');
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

    const score = analysis?.overall_score || 0;
    let color = '#94a3b8';
    if (score >= 90) color = '#00a32a';
    else if (score >= 60) color = '#dba617';
    else if (score > 0) color = '#d63638';

    const issues = analysis?.issues || [];
    const actionableCount = issues.filter((i: AnalysisIssue) => i.severity !== 'success').length;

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

    const adminUrl = (window as any).digispotAiData?.adminUrl
        || (window as any).ajaxurl?.replace('/admin-ajax.php', '/')
        || '/wp-admin/';

    return createElement('div', { className: 'digispot-gutenberg-panel', style: { height: '100%', display: 'flex', flexDirection: 'column' } }, [
        // Score bar (compact, always visible)
        ...(analysis && score > 0 ? [
            createElement(SeoScoreBar, { key: 'score', analysis, color }),
        ] : loading ? [
            createElement('div', { key: 'loading', style: { padding: '10px 16px', textAlign: 'center', color: '#6b7280', fontSize: '11px' } }, 'Loading SEO score…'),
        ] : [
            createElement('div', { key: 'no-data', style: { padding: '10px 16px', background: '#f8fafc', borderBottom: '1px solid #e2e8f0', fontSize: '11px', color: '#6b7280', textAlign: 'center' } }, [
                createElement('span', { key: 'ic', className: 'dashicons dashicons-info', style: { fontSize: '13px', verticalAlign: 'middle', marginRight: '4px' } }),
                'SEO analysis runs after publish/update.',
            ]),
        ]),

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
            }, 'SEO Meta'),
            createElement('button', {
                key: 'social-tab',
                onClick: () => setActiveTab('social'),
                style: tabButtonStyle(activeTab === 'social')
            }, 'Social Cards'),
            createElement('button', {
                key: 'issues-tab',
                onClick: () => setActiveTab('issues'),
                style: tabButtonStyle(activeTab === 'issues')
            }, [
                'Issues',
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
                        ? createElement(IssuesList, { key: 'list', issues, postId })
                        : createElement('div', { key: 'empty', style: { padding: '20px 16px', textAlign: 'center', color: '#6b7280', fontSize: '12px' } },
                            loading ? 'Loading…' : 'No analysis data yet. Publish or update the post to trigger analysis.'
                        ),
                    // Full report link at the bottom
                    score > 0 ? createElement('div', {
                        key: 'report-link',
                        style: { padding: '8px 12px', borderTop: '1px solid #f1f5f9', textAlign: 'center' }
                    },
                        createElement('a', {
                            href: `${adminUrl}admin.php?page=digispot-ai#/seo-audit/${postId}`,
                            target: '_blank', rel: 'noopener',
                            style: { fontSize: '11px', color: '#2271b1', textDecoration: 'none', fontWeight: '500' }
                        }, 'View Full Report →')
                    ) : null,
                ])
                : activeTab === 'seo'
                    ? createElement(SeoMetaPanel, { postId, suggested_fix })
                    : createElement(SocialCardsUnified, { postId })
        ),
    ]);
}
