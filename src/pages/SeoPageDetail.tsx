import React, { useEffect, useState, useCallback, useMemo } from 'react';
import { useParams, Link } from 'react-router-dom';
import {
  ArrowLeft,
  AlertTriangle,
  CheckCircle,
  AlertCircle,
  Info,
  RefreshCw,
  ExternalLink,
  Wand2,
  Edit,
  ChevronDown,
  Check,
  Monitor,
  Smartphone,
  Search,
  FileText,
  ShieldCheck,
  BookOpen,
  Layers,
  Sparkles,
  Globe,
  Tag,
  Hash,
  Activity,
  Ban,
  CheckCheck,
} from 'lucide-react';
import QuickEditSEO from '../components/QuickEditSEO';
import AIActionModal from '../components/AIActionModal';
import IssueEvidencePanel from '../components/IssueEvidencePanel';
import type { AIActionItem } from '../components/AIActionModal';
import {
  AI_FIXABLE_CHECKERS,
  buildUpdateChanges,
  isAiFixableChecker,
  isActionableIssue,
  buildAiFixVariables,
  getAiFixCapability,
  getAiFixUserHint,
  getIssueUiCategory,
  isNoOpSuggestion,
  type PageEnrichment,
} from '../lib/ai-fix-checkers';
import { getAPIBase, getDefaultHeaders } from '../api/apiConfig';
import { readApiErrorMessage, throwApiError, toUserApiMessage } from '../api/apiErrors';
import { triggerPageAudit } from '../api/auditQueueApi';
import { markIssueFixed, ignoreIssue } from '../api/seoIssuesApi';
import { ScoreGauge } from '../components/page-details/score-gauge';
import { Badge } from '../components/ui/badge';
import { Button } from '../components/ui/button';
import { EmptyState } from '../components/ui/empty-state';
import AppNotice from '../components/ui/app-notice';

interface SeoAnalysis {
  // Summary data
  id: number;
  post_id: number;
  post_type: string;
  post_title: string;
  post_status: string;
  post_url: string;
  post_slug: string;

  // Scores
  overall_score: number;
  meta_score: number;
  content_score: number;
  technical_score: number;
  readability_score: number;
  grade: string;

  // Issue counts
  total_issues: number;
  critical_issues: number;
  warning_issues: number;
  info_issues: number;

  // Flags
  has_title: boolean;
  has_description: boolean;
  has_focus_keyword: boolean;
  has_og_image: boolean;
  has_schema: boolean;
  has_canonical: boolean;

  // Keyword metrics
  focus_keyword: string;
  keyword_in_title: boolean;
  keyword_in_description: boolean;
  keyword_in_content: boolean;
  keyword_density: number;
  word_count: number;

  // Metadata
  last_analyzed: string;

  // Issues (from joined query)
  issues: SeoIssue[];
}

interface SeoIssue {
  id: number;
  checker_id: string;
  checker_name: string;
  category: string;
  severity: string;
  score: number;
  message: string;
  recommendation: string;
  data: any;
  status?: string;
}

interface PageEnrichedData extends PageEnrichment {
  meta_title?: string;
  meta_description?: string;
  content?: string;
  excerpt?: string;
}

const CATEGORY_TABS = [
  { id: 'all', label: 'All Checks', icon: Layers },
  { id: 'meta', label: 'Meta & Social', icon: Search },
  { id: 'content', label: 'Content Quality', icon: FileText },
  { id: 'technical', label: 'Technical SEO', icon: ShieldCheck },
  { id: 'readability', label: 'Readability', icon: BookOpen },
] as const;

const SeoPageDetail: React.FC = () => {
  const { id } = useParams<{ id: string }>();
  const [analysis, setAnalysis] = useState<SeoAnalysis | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const [showQuickEdit, setShowQuickEdit] = useState(false);
  const [pageData, setPageData] = useState<PageEnrichedData | null>(null);
  const [aiFixModal, setAiFixModal] = useState<{
    isOpen: boolean;
    templateId: string;
    field: string;
    checkerName: string;
    checkerId: string;
    issue: SeoIssue;
  } | null>(null);
  const [loadingAiFix, setLoadingAiFix] = useState(false);
  const [applyingAiFix, setApplyingAiFix] = useState(false);

  // Filters & State
  const [selectedCategory, setSelectedCategory] = useState<string>('all');
  const [selectedSeverity, setSelectedSeverity] = useState<string>('all');
  const [serpPreviewMode, setSerpPreviewMode] = useState<'desktop' | 'mobile'>('desktop');
  const [expandedEvidence, setExpandedEvidence] = useState<Record<number, boolean>>({});
  const [showPassedAccordion, setShowPassedAccordion] = useState<boolean>(false);
  const [issueActionId, setIssueActionId] = useState<number | null>(null);
  const [toast, setToast] = useState<{ type: 'error' | 'success'; msg: string } | null>(null);

  useEffect(() => {
    if (!toast) return;
    const t = window.setTimeout(() => setToast(null), 3500);
    return () => window.clearTimeout(t);
  }, [toast]);

  const fetchData = async () => {
    if (!id) return;

    setLoading(true);
    setError(null);

    try {
      const response = await fetch(`${getAPIBase()}/seo-audit/analysis/${id}`, {
        headers: getDefaultHeaders(),
      });

      if (!response.ok) {
        await throwApiError(response, 'seo-analysis');
      }

      const data = await response.json();
      setAnalysis(data);
    } catch (err) {
      setError(toUserApiMessage(err, 'seo-analysis'));
      console.error(err);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchData();
  }, [id]);

  const handleRefresh = async () => {
    setRefreshing(true);
    await fetchData();
    setTimeout(() => setRefreshing(false), 600);
  };

  const applyIssueStatusLocally = (issueId: number, status: 'fixed' | 'ignored') => {
    setAnalysis((prev) => {
      if (!prev) return prev;
      return {
        ...prev,
        issues: (prev.issues || []).map((i) =>
          i.id === issueId ? { ...i, status } : i
        ),
      };
    });
  };

  const handleMarkFixed = async (issue: SeoIssue) => {
    if (!issue?.id) return;
    setIssueActionId(issue.id);
    try {
      await markIssueFixed(issue.id);
      applyIssueStatusLocally(issue.id, 'fixed');
      setToast({ type: 'success', msg: 'Issue marked as fixed.' });
    } catch (err) {
      setToast({ type: 'error', msg: toUserApiMessage(err, 'seo-analysis') });
    } finally {
      setIssueActionId(null);
    }
  };

  const handleIgnoreIssue = async (issue: SeoIssue) => {
    if (!issue?.id) return;
    setIssueActionId(issue.id);
    try {
      await ignoreIssue(issue.id);
      applyIssueStatusLocally(issue.id, 'ignored');
      setToast({ type: 'success', msg: 'Issue ignored.' });
    } catch (err) {
      setToast({ type: 'error', msg: toUserApiMessage(err, 'seo-analysis') });
    } finally {
      setIssueActionId(null);
    }
  };

  const loadPageData = useCallback(async (postId: number, postType = 'page'): Promise<PageEnrichedData | null> => {
    try {
      const response = await fetch(
        `${getAPIBase()}/meta/${encodeURIComponent(postType)}/${postId}`,
        { headers: getDefaultHeaders() },
      );
      if (!response.ok) return null;
      const data = (await response.json()) as PageEnrichedData;
      // Normalize: /meta returns title/description keys for meta fields.
      setPageData({
        ...data,
        meta_title: data.meta_title || data.title,
        meta_description: data.meta_description || data.description,
      });
      return data;
    } catch {
      return null;
    }
  }, []);

  const reanalyzeAndRefresh = async (postId: number) => {
    try {
      await triggerPageAudit(postId);
    } catch {
      // Re-queue is best-effort; still refresh current analysis snapshot.
    }
    await fetchData();
  };

  const openAiFix = async (issue: SeoIssue) => {
    const config = AI_FIXABLE_CHECKERS[issue.checker_id];
    if (!config || !analysis) return;

    const capability = getAiFixCapability(issue.checker_id, issue);
    if (!capability.canFix) {
      alert(capability.userHint);
      return;
    }

    setLoadingAiFix(true);
    try {
      if (!pageData) {
        await loadPageData(analysis.post_id, analysis.post_type || 'page');
      }
      setAiFixModal({
        isOpen: true,
        templateId: config.templateId,
        field: config.field,
        checkerName: issue.checker_name,
        checkerId: issue.checker_id,
        issue,
      });
    } finally {
      setLoadingAiFix(false);
    }
  };

  const handleAiFixApply = async (results: Array<{ id: number | string; value: string }>) => {
    if (!analysis || !aiFixModal || results.length === 0) return;

    const item = buildAiFixItem();
    const value = results[0]?.value || '';
    if (item && isNoOpSuggestion(item.currentValue || '', value)) {
      alert('AI suggestion matches the current value — nothing to apply.');
      return;
    }

    setApplyingAiFix(true);
    try {
      const result = results[0];
      const changes = buildUpdateChanges(aiFixModal.field, result.value);

      const response = await fetch(`${getAPIBase()}/update-content`, {
        method: 'POST',
        headers: getDefaultHeaders(),
        body: JSON.stringify({
          id: analysis.post_id,
          type: analysis.post_type,
          changes,
        }),
      });

      if (!response.ok) {
        throw new Error(await readApiErrorMessage(response, 'ai-fix'));
      }

      setAiFixModal(null);
      setPageData(null);
      await reanalyzeAndRefresh(analysis.post_id);
    } catch (err) {
      console.error('AI fix apply failed:', err);
      alert(toUserApiMessage(err, 'ai-fix'));
    } finally {
      setApplyingAiFix(false);
    }
  };

  const buildAiFixItem = (): AIActionItem | null => {
    if (!analysis || !aiFixModal) return null;
    const enriched: PageEnrichment = {
      ...(pageData || {}),
      title: pageData?.meta_title || pageData?.title,
      description: pageData?.meta_description || pageData?.description || pageData?.fallback_description,
      focus_keyword: pageData?.focus_keyword || analysis.focus_keyword,
    };
    const capability = getAiFixCapability(aiFixModal.checkerId, aiFixModal.issue);
    const built = buildAiFixVariables(aiFixModal.field, {
      title: analysis.post_title,
      url: analysis.post_url,
      message: aiFixModal.issue.message,
      recommendation: aiFixModal.issue.recommendation,
      enriched,
      issueData: aiFixModal.issue.data,
      reasonCode: capability.canFix ? capability.reasonCode : aiFixModal.issue.message,
    });

    return {
      id: analysis.post_id,
      title: analysis.post_title,
      currentValue: built.currentValue,
      variables: built.variables,
    };
  };

  const fixableIssueCount = useMemo(() => {
    const issues = Array.isArray(analysis?.issues) ? analysis.issues : [];
    return issues.filter(
      (i) =>
        i &&
        isAiFixableChecker(i.checker_id) &&
        isActionableIssue(i) &&
        getAiFixCapability(i.checker_id, i).canFix
    ).length;
  }, [analysis]);

  const getScoreColor = (score?: number | null) => {
    const safe = Number(score) || 0;
    if (safe >= 80) return 'text-emerald-700 bg-emerald-50 border-emerald-200';
    if (safe >= 60) return 'text-brand-700 bg-brand-50 border-brand-200';
    if (safe >= 40) return 'text-amber-800 bg-amber-50 border-amber-200';
    return 'text-rose-700 bg-rose-50 border-rose-200';
  };

  const getSeverityIcon = (severity?: string) => {
    const sev = (severity || '').toLowerCase();
    switch (sev) {
      case 'critical':
        return <AlertTriangle size={16} className="text-rose-600 shrink-0" />;
      case 'warning':
        return <AlertCircle size={16} className="text-amber-600 shrink-0" />;
      case 'info':
        return <Info size={16} className="text-brand-600 shrink-0" />;
      default:
        return <CheckCircle size={16} className="text-emerald-600 shrink-0" />;
    }
  };

  const getSeverityBadgeClass = (severity?: string) => {
    const sev = (severity || '').toLowerCase();
    switch (sev) {
      case 'critical':
        return 'bg-rose-50 text-rose-700 border-rose-200';
      case 'warning':
        return 'bg-amber-50 text-amber-700 border-amber-200';
      case 'info':
        return 'bg-brand-50 text-brand-700 border-brand-200';
      default:
        return 'bg-emerald-50 text-emerald-700 border-emerald-200';
    }
  };

  // Separate issues into actionable issues (critical, warning, info) and passed checks (success / score >= 80)
  const { actionableIssues, passedIssues } = useMemo(() => {
    const issues = Array.isArray(analysis?.issues) ? analysis.issues : [];
    const actionable: SeoIssue[] = [];
    const passed: SeoIssue[] = [];

    issues.forEach((issue) => {
      if (!issue) return;
      const status = (issue.status || '').toLowerCase();
      // Fixed / ignored are handled — keep them out of the active attention list.
      if (status === 'fixed' || status === 'ignored') return;

      const issueCat = getIssueUiCategory(issue.checker_id, issue.category || '').toLowerCase();
      const matchCategory =
        selectedCategory === 'all' || issueCat === selectedCategory.toLowerCase();
      if (!matchCategory) return;

      const issueSev = (issue.severity || '').toLowerCase();
      const isPassed =
        issueSev === 'success' ||
        (issue.score >= 80 && issueSev !== 'critical' && issueSev !== 'warning');

      if (isPassed) {
        passed.push(issue);
      } else {
        actionable.push(issue);
      }
    });

    return { actionableIssues: actionable, passedIssues: passed };
  }, [analysis?.issues, selectedCategory]);

  const passedCount = useMemo(() => {
    const issues = Array.isArray(analysis?.issues) ? analysis.issues : [];
    return issues.filter(
      (i) =>
        i &&
        ((i.severity || '').toLowerCase() === 'success' ||
          (i.score >= 80 &&
            (i.severity || '').toLowerCase() !== 'critical' &&
            (i.severity || '').toLowerCase() !== 'warning')),
    ).length;
  }, [analysis?.issues]);

  // Filtered issues for the main display list
  const filteredIssues = useMemo(() => {
    if (selectedSeverity === 'critical') {
      return actionableIssues.filter((i) => (i.severity || '').toLowerCase() === 'critical');
    }
    if (selectedSeverity === 'warning') {
      return actionableIssues.filter((i) => (i.severity || '').toLowerCase() === 'warning');
    }
    if (selectedSeverity === 'info') {
      return actionableIssues.filter(
        (i) =>
          (i.severity || '').toLowerCase() === 'info' || (i.severity || '').toLowerCase() === 'notice',
      );
    }
    if (selectedSeverity === 'success') {
      return passedIssues;
    }
    // 'all': shows actionable issues; passed checks are grouped into the collapsible accordion below
    return actionableIssues;
  }, [actionableIssues, passedIssues, selectedSeverity]);

  // Issue counts per category
  const categoryCounts = useMemo(() => {
    const issues = Array.isArray(analysis?.issues) ? analysis.issues : [];
    const counts: Record<string, number> = { all: issues.length, meta: 0, content: 0, technical: 0, readability: 0 };
    issues.forEach((i) => {
      if (!i) return;
      const cat = (i.category || 'meta').toLowerCase();
      if (counts[cat] !== undefined) counts[cat]++;
    });
    return counts;
  }, [analysis?.issues]);

  const toggleEvidence = (issueId: number) => {
    setExpandedEvidence((prev) => ({ ...prev, [issueId]: !prev[issueId] }));
  };

  const effectiveOverallScore = useMemo(() => {
    if (!analysis) return 0;
    const raw = Number(analysis.overall_score) || 0;
    if (raw > 0) return raw;
    const meta = Number(analysis.meta_score) || 0;
    const content = Number(analysis.content_score) || 0;
    const tech = Number(analysis.technical_score) || 0;
    const read = Number(analysis.readability_score) || 0;
    if (meta > 0 || content > 0 || tech > 0 || read > 0) {
      return Math.round((meta * 0.30) + (content * 0.35) + (tech * 0.25) + (read * 0.10));
    }
    return 0;
  }, [analysis]);

  if (loading && !analysis) {
    return (
      <div className="flex justify-center items-center h-72">
        <div className="flex flex-col items-center p-8 bg-white rounded-2xl border border-gray-200/90 shadow-xs">
          <div className="animate-spin rounded-full h-10 w-10 border-2 border-brand-500 border-t-transparent mb-3.5"></div>
          <p className="text-xs text-gray-600 font-semibold">Running full on-page SEO diagnostics...</p>
        </div>
      </div>
    );
  }

  if (error || !analysis) {
    return (
      <EmptyState
        icon={<AlertTriangle size={36} />}
        title="Could not load analysis"
        description={error || 'No analysis found for this page. Run an audit, then open the page again.'}
        action={
          <div className="flex justify-center gap-2.5">
            <Button size="sm" onClick={fetchData}>
              <RefreshCw size={13} />
              Try again
            </Button>
            <Button variant="outline" size="sm" asChild>
              <Link to="/seo-audit">
                <ArrowLeft size={13} />
                Back to SEO Audit
              </Link>
            </Button>
          </div>
        }
      />
    );
  }

  const crawlStatus = analysis.last_analyzed
    ? {
        status: 'Success' as const,
        label: new Date(analysis.last_analyzed).toLocaleString(undefined, {
          month: 'short',
          day: 'numeric',
          hour: '2-digit',
          minute: '2-digit',
        }),
      }
    : {
        status: 'Pending' as const,
        label: 'Not analyzed yet',
      };

  return (
    <div className="space-y-4 w-full pb-12">
      {toast && (
        <AppNotice
          variant={toast.type === 'error' ? 'error' : 'success'}
          message={toast.msg}
          onDismiss={() => setToast(null)}
        />
      )}
      {/* Sticky Header Toolbar */}
      <div className="sticky top-0 z-20 px-4 py-2.5 bg-white/95 backdrop-blur-md rounded-xl border border-gray-200/90 shadow-xs flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-center gap-3 min-w-0">
          <Link
            to="/seo-audit"
            className="inline-flex items-center text-xs font-semibold text-gray-700 hover:text-brand-600 bg-gray-100 hover:bg-gray-200 rounded-lg px-3 py-1.5 transition-colors"
          >
            <ArrowLeft size={13} className="mr-1" />
            All Pages
          </Link>
          <div className="min-w-0">
            <h1 className="text-sm font-bold text-gray-900 truncate">
              {analysis.post_title || '(Untitled)'}
            </h1>
            <p className="text-2xs text-gray-400 truncate">{analysis.post_url}</p>
          </div>
        </div>

        <div className="flex items-center gap-2">
          {fixableIssueCount > 0 && (
            <span className="hidden sm:inline-flex items-center gap-1.5 text-2xs font-semibold text-brand-700 bg-brand-50 border border-brand-200 rounded-lg px-2.5 py-1">
              <Sparkles size={12} className="text-brand-600" />
              {fixableIssueCount} Fixable with AI
            </span>
          )}
          <button
            type="button"
            onClick={() => setShowQuickEdit(true)}
            className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg text-xs font-semibold border border-gray-300/90 bg-white text-gray-700 hover:bg-gray-50 shadow-2xs transition-colors"
          >
            <Edit size={12} />
            Quick Edit Meta
          </button>
          <button
            type="button"
            onClick={handleRefresh}
            disabled={refreshing}
            className={`inline-flex items-center px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-all shadow-2xs ${
              refreshing
                ? 'bg-gray-200 text-gray-500 cursor-not-allowed'
                : 'bg-brand-500 text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs hover:cursor-pointer'
            }`}
          >
            <RefreshCw size={12} className={`mr-1.5 ${refreshing ? 'animate-spin' : ''}`} />
            Re-Audit
          </button>
        </div>
      </div>

      {/* Top Hero Section: Score Gauge + Category Breakdown */}
      <div className="bg-white rounded-xl border border-gray-200/90 p-4 shadow-xs">
        <div className="grid grid-cols-1 lg:grid-cols-[240px_1fr] gap-6 items-center">
          {/* Gauge */}
          <div className="flex flex-col items-center justify-center border-b lg:border-b-0 lg:border-r border-gray-100 pb-4 lg:pb-0 lg:pr-4">
            <ScoreGauge
              score={effectiveOverallScore}
              issuesCount={analysis.total_issues}
              compact
            />
            <span className="text-3xs font-semibold uppercase tracking-wider text-gray-400 mt-2">
              Overall Page Health
            </span>
          </div>

          {/* Details & Category Scores */}
          <div className="space-y-3.5 min-w-0">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="flex items-center gap-2">
                <span className="text-2xs px-2 py-0.5 bg-gray-100 text-gray-700 font-semibold rounded-md capitalize border border-gray-200">
                  {analysis.post_type}
                </span>
                <span className="text-2xs px-2 py-0.5 bg-gray-100 text-gray-700 font-semibold rounded-md capitalize border border-gray-200">
                  {analysis.post_status}
                </span>
                <a
                  href={analysis.post_url}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="inline-flex items-center text-xs font-medium text-brand-600 hover:text-brand-700 ml-1"
                >
                  Visit Live Page <ExternalLink size={11} className="ml-1" />
                </a>
              </div>

              <div className="flex items-center gap-2">
                <Badge variant={crawlStatus.status === 'Success' ? 'success' : 'warning'} size="sm">
                  <Check size={11} className="mr-1" />
                  Audited: {crawlStatus.label}
                </Badge>
              </div>
            </div>

            {/* 4 Category Score Pills */}
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
              {[
                { label: 'Meta & Social', score: analysis.meta_score, id: 'meta' },
                { label: 'Content Quality', score: analysis.content_score, id: 'content' },
                { label: 'Technical SEO', score: analysis.technical_score, id: 'technical' },
                { label: 'Readability', score: analysis.readability_score, id: 'readability' },
              ].map((item) => (
                <button
                  key={item.label}
                  type="button"
                  onClick={() => setSelectedCategory(item.id)}
                  className={`text-left p-3 rounded-xl border transition-all shadow-2xs ${
                    selectedCategory === item.id
                      ? 'border-brand-500 bg-brand-50/50 ring-2 ring-blue-200/80 shadow-xs'
                      : 'border-gray-200 bg-gray-50/60 hover:bg-gray-100/80'
                  }`}
                >
                  <p className="text-2xs font-semibold text-gray-500 uppercase tracking-wider truncate">
                    {item.label}
                  </p>
                  <p className={`text-lg font-bold tabular-nums mt-0.5 ${getScoreColor(item.score).split(' ')[0]}`}>
                    {item.score}<span className="text-2xs font-normal text-gray-400">/100</span>
                  </p>
                </button>
              ))}
            </div>

            {/* Micro Stats Row */}
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5 pt-1">
              <div className="px-3 py-2 bg-gray-50/70 border border-gray-100 rounded-xl">
                <span className="text-3xs font-semibold uppercase tracking-wider text-gray-400 flex items-center gap-1">
                  <Tag size={10} /> Focus Keyword
                </span>
                <span className="text-xs font-bold text-gray-800 truncate block mt-0.5">
                  {analysis.focus_keyword || 'None Set'}
                </span>
              </div>
              <div className="px-3 py-2 bg-gray-50/70 border border-gray-100 rounded-xl">
                <span className="text-3xs font-semibold uppercase tracking-wider text-gray-400 flex items-center gap-1">
                  <Activity size={10} /> Keyword Density
                </span>
                <span className="text-xs font-bold text-gray-800 block mt-0.5">
                  {analysis.keyword_density}%
                </span>
              </div>
              <div className="px-3 py-2 bg-gray-50/70 border border-gray-100 rounded-xl">
                <span className="text-3xs font-semibold uppercase tracking-wider text-gray-400 flex items-center gap-1">
                  <Hash size={10} /> Word Count
                </span>
                <span className="text-xs font-bold text-gray-800 block mt-0.5">
                  {analysis.word_count} words
                </span>
              </div>
              <div className="px-3 py-2 bg-rose-50/60 border border-rose-100 rounded-xl">
                <span className="text-3xs font-semibold uppercase tracking-wider text-rose-500 flex items-center gap-1">
                  <AlertTriangle size={10} /> Actionable Issues
                </span>
                <span className="text-xs font-bold text-rose-700 block mt-0.5">
                  {analysis.critical_issues + analysis.warning_issues} issues
                </span>
              </div>
            </div>
          </div>
        </div>
      </div>

      {/* Google SERP Snippet Preview (Interactive Desktop & Mobile) */}
      <div className="bg-white rounded-xl border border-gray-200/90 p-4 shadow-xs">
        <div className="flex items-center justify-between pb-3 border-b border-gray-100 mb-3">
          <div className="flex items-center gap-2">
            <Search size={14} className="text-brand-600" />
            <h2 className="text-xs font-bold text-gray-900 uppercase tracking-wider">
              Google Search Snippet Preview
            </h2>
          </div>
          <div className="flex items-center gap-1 bg-gray-100 p-0.5 rounded-lg border border-gray-200">
            <button
              type="button"
              onClick={() => setSerpPreviewMode('desktop')}
              className={`flex items-center gap-1 px-2.5 py-1 rounded-md text-2xs font-semibold transition-colors ${
                serpPreviewMode === 'desktop'
                  ? 'bg-white text-gray-900 shadow-xs'
                  : 'text-gray-500 hover:text-gray-800'
              }`}
            >
              <Monitor size={12} /> Desktop
            </button>
            <button
              type="button"
              onClick={() => setSerpPreviewMode('mobile')}
              className={`flex items-center gap-1 px-2.5 py-1 rounded-md text-2xs font-semibold transition-colors ${
                serpPreviewMode === 'mobile'
                  ? 'bg-white text-gray-900 shadow-xs'
                  : 'text-gray-500 hover:text-gray-800'
              }`}
            >
              <Smartphone size={12} /> Mobile
            </button>
          </div>
        </div>

        <div
          className={`p-4 bg-gray-50/70 rounded-xl border border-gray-100 ${
            serpPreviewMode === 'mobile' ? 'max-w-md mx-auto shadow-xs' : 'w-full'
          }`}
        >
          {/* Breadcrumb / URL */}
          <div className="flex items-center gap-2 text-2xs text-gray-600 mb-1">
            <div className="w-4 h-4 rounded-full bg-brand-500 text-white flex items-center justify-center font-bold text-[9px]">
              <Globe size={10} />
            </div>
            <div className="flex items-center gap-1 truncate">
              <span className="font-semibold text-gray-900">
                {window.location.hostname || 'mysite.com'}
              </span>
              <span className="text-gray-400">›</span>
              <span className="truncate text-gray-500">{analysis.post_slug || 'page-slug'}</span>
            </div>
          </div>

          {/* Title */}
          <h3 className="text-base font-medium text-brand-800 hover:underline cursor-pointer leading-tight mb-1 truncate">
            {analysis.post_title}
          </h3>

          {/* Description */}
          <p className="text-xs text-gray-600 leading-snug line-clamp-2">
            {analysis.has_description
              ? analysis.focus_keyword
                ? `Learn all about ${analysis.focus_keyword} on ${analysis.post_title}. Read comprehensive insights, best practices, and details.`
                : 'Comprehensive guide and overview for this page. Read now for complete details.'
              : 'No meta description set. Search engines will automatically generate a snippet from page content.'}
          </p>
        </div>
      </div>

      {/* Issues Navigation Bar: Category Tabs + Severity Filters */}
      <div className="space-y-2.5">
        {/* Category Tabs */}
        <div className="flex items-center gap-1.5 border-b border-gray-200 overflow-x-auto pb-px">
          {CATEGORY_TABS.map((tab) => {
            const Icon = tab.icon;
            const count = categoryCounts[tab.id] ?? 0;
            const isSelected = selectedCategory === tab.id;
            return (
              <button
                key={tab.id}
                type="button"
                onClick={() => setSelectedCategory(tab.id)}
                className={`flex items-center gap-1.5 px-3.5 py-2 text-xs font-semibold border-b-2 transition-all whitespace-nowrap ${
                  isSelected
                    ? 'border-brand-500 text-brand-600 bg-brand-50/50 rounded-t-xl'
                    : 'border-transparent text-gray-500 hover:text-gray-800 hover:border-gray-300'
                }`}
              >
                <Icon size={14} />
                <span>{tab.label}</span>
                <span
                  className={`px-1.5 py-0.2 rounded-full text-2xs ${
                    isSelected
                      ? 'bg-brand-100 text-brand-700 font-bold'
                      : 'bg-gray-100 text-gray-600'
                  }`}
                >
                  {count}
                </span>
              </button>
            );
          })}
        </div>

        {/* Severity Filter Chips */}
        <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
          <div className="flex flex-wrap items-center gap-1.5">
            <span className="text-2xs font-semibold uppercase tracking-wider text-gray-400 mr-1">
              Filter by:
            </span>
            {[
              { id: 'all', label: `Needs Attention (${actionableIssues.length})` },
              { id: 'critical', label: `🔴 Critical (${analysis.critical_issues})` },
              { id: 'warning', label: `🟡 Warnings (${analysis.warning_issues})` },
              { id: 'info', label: `🔵 Notices (${analysis.info_issues})` },
              { id: 'success', label: `🟢 Passed (${passedCount})` },
            ].map((sev) => (
              <button
                key={sev.id}
                type="button"
                onClick={() => setSelectedSeverity(sev.id)}
                className={`px-2.5 py-1 text-2xs font-semibold rounded-lg border transition-all ${
                  selectedSeverity === sev.id
                    ? 'bg-gray-900 border-gray-900 text-white shadow-xs'
                    : 'bg-white border-gray-200/90 text-gray-600 hover:bg-gray-50'
                }`}
              >
                {sev.label}
              </button>
            ))}
          </div>

          <div className="text-2xs text-gray-500 font-medium">
            Showing <strong className="text-gray-800">{filteredIssues.length}</strong> of{' '}
            {analysis?.issues?.length ?? filteredIssues.length} checks
          </div>
        </div>
      </div>

      {/* Issues List Cards */}
      {filteredIssues.length === 0 ? (
        <div className="bg-white rounded-xl border border-emerald-200 bg-emerald-50/30 p-6 text-center shadow-xs">
          <div className="inline-flex h-10 w-10 items-center justify-center rounded-full bg-emerald-100 text-emerald-600 mb-2">
            <CheckCircle size={22} />
          </div>
          <h3 className="text-sm font-bold text-gray-900 mb-0.5">No Actionable Issues in This View</h3>
          <p className="text-xs text-gray-600">
            All checks in this category are fully optimized with passing scores!
          </p>
        </div>
      ) : (
        <div className="space-y-2.5">
          {filteredIssues.map((issue) => {
            const hasEvidence = !!issue.data && Object.keys(issue.data).length > 0;
            const isEvidenceOpen = expandedEvidence[issue.id] ?? false;

            return (
              <div
                key={issue.id}
                className="bg-white rounded-xl border border-gray-200/90 shadow-xs hover:border-gray-300 transition-colors p-4"
              >
                <div className="flex items-start gap-3">
                  <div className="mt-0.5">{getSeverityIcon(issue.severity)}</div>

                  <div className="flex-1 min-w-0">
                    <div className="flex flex-wrap items-center justify-between gap-2 mb-1.5">
                      <div className="flex items-center gap-2 min-w-0">
                        <h3 className="text-sm font-bold text-gray-900 truncate">
                          {issue.checker_name}
                        </h3>
                        <span className="text-2xs text-gray-500 capitalize bg-gray-100 border border-gray-200 px-1.5 py-0.2 rounded font-medium">
                          {getIssueUiCategory(issue.checker_id, issue.category)}
                        </span>
                        {issue.data?.confidence === 'low' && (
                          <span className="text-2xs font-semibold rounded bg-amber-50 text-amber-700 border border-amber-200 px-1.5 py-0.2">
                            Limited Read
                          </span>
                        )}
                      </div>

                      <div className="flex items-center gap-2">
                        <span
                          className={`px-2 py-0.5 text-2xs font-bold rounded uppercase tracking-wider border ${getSeverityBadgeClass(
                            issue.severity,
                          )}`}
                        >
                          {issue.severity}
                        </span>
                        <span
                          className={`text-xs font-bold tabular-nums px-2 py-0.5 rounded-lg border ${getScoreColor(
                            issue.score,
                          )}`}
                        >
                          {issue.score}/100
                        </span>
                      </div>
                    </div>

                    <p className="text-xs text-gray-700 leading-relaxed mb-2.5">{issue.message}</p>

                    {issue.recommendation && (
                      <div className="text-xs text-brand-950 bg-brand-50/80 border border-brand-100 rounded-lg p-3 mb-3">
                        <p className="font-medium leading-relaxed">
                          <span className="font-bold text-brand-700 mr-1">💡 Recommended Fix:</span>
                          {issue.recommendation}
                        </p>
                      </div>
                    )}

                    {/* Action Bar & Evidence Toggle */}
                    <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-gray-100">
                      <div className="flex flex-wrap items-center gap-2">
                        {isAiFixableChecker(issue.checker_id) &&
                          isActionableIssue(issue) &&
                          getAiFixCapability(issue.checker_id, issue).canFix && (
                          <button
                            type="button"
                            onClick={() => openAiFix(issue)}
                            disabled={loadingAiFix || applyingAiFix}
                            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-brand-700 bg-brand-50 border border-brand-200/90 rounded-lg hover:bg-brand-100 shadow-2xs transition-colors disabled:opacity-50"
                          >
                            <Wand2 size={12} />
                            Fix with AI
                          </button>
                        )}
                        {isAiFixableChecker(issue.checker_id) &&
                          isActionableIssue(issue) &&
                          !getAiFixCapability(issue.checker_id, issue).canFix && (
                          <span
                            className="inline-flex max-w-xs items-center px-2.5 py-1.5 text-2xs font-medium text-amber-800 bg-amber-50 border border-amber-200 rounded-lg"
                            title={getAiFixUserHint(getAiFixCapability(issue.checker_id, issue))}
                          >
                            Requires manual review
                          </span>
                        )}
                        <button
                          type="button"
                          onClick={() => handleMarkFixed(issue)}
                          disabled={issueActionId === issue.id}
                          className="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-emerald-700 bg-emerald-50 border border-emerald-200/90 rounded-lg hover:bg-emerald-100 transition-colors shadow-2xs disabled:opacity-50"
                        >
                          <CheckCheck size={12} />
                          {issueActionId === issue.id ? 'Saving…' : 'Mark fixed'}
                        </button>
                        <button
                          type="button"
                          onClick={() => handleIgnoreIssue(issue)}
                          disabled={issueActionId === issue.id}
                          className="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-gray-600 bg-white border border-gray-200/90 rounded-lg hover:bg-gray-50 transition-colors shadow-2xs disabled:opacity-50"
                        >
                          <Ban size={12} />
                          Ignore
                        </button>
                        <button
                          type="button"
                          onClick={() => setShowQuickEdit(true)}
                          className="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-gray-700 bg-gray-50 border border-gray-200/90 rounded-lg hover:bg-gray-100 transition-colors shadow-2xs"
                        >
                          <Edit size={12} />
                          Quick Edit Field
                        </button>
                      </div>

                      {hasEvidence && (
                        <button
                          type="button"
                          onClick={() => toggleEvidence(issue.id)}
                          className="inline-flex items-center gap-1 text-2xs font-semibold text-gray-500 hover:text-gray-800 transition-colors py-1 px-2 rounded-lg hover:bg-gray-100"
                        >
                          <span>{isEvidenceOpen ? 'Hide Detected Evidence' : 'View Detected Evidence'}</span>
                          <ChevronDown
                            size={13}
                            className={`transition-transform duration-200 ${
                              isEvidenceOpen ? 'rotate-180' : ''
                            }`}
                          />
                        </button>
                      )}
                    </div>

                    {/* Collapsible Evidence Panel */}
                    {hasEvidence && isEvidenceOpen && (
                      <div className="mt-3 pt-3 border-t border-gray-100">
                        <div className="max-h-64 overflow-y-auto rounded-xl border border-gray-200 bg-gray-50/60 p-3 text-xs">
                          <IssueEvidencePanel data={issue.data} />
                        </div>
                      </div>
                    )}
                  </div>
                </div>
              </div>
            );
          })}
        </div>
      )}

      {/* Collapsible Passed Checks Accordion (Prevents excessive page scrolling) */}
      {selectedSeverity === 'all' && passedIssues.length > 0 && (
        <div className="rounded-xl border border-emerald-200/90 bg-white overflow-hidden shadow-2xs mt-4">
          <button
            type="button"
            onClick={() => setShowPassedAccordion((v) => !v)}
            className="w-full flex items-center justify-between p-3.5 bg-gradient-to-r from-emerald-50/80 via-white to-emerald-50/50 hover:bg-emerald-50 transition-colors text-left"
          >
            <div className="flex items-center gap-2.5 min-w-0">
              <div className="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-emerald-100 text-emerald-700">
                <CheckCircle size={16} />
              </div>
              <div className="min-w-0">
                <div className="flex items-center gap-2">
                  <h4 className="text-xs font-bold text-gray-900 truncate">
                    Passed Checks & Best Practices
                  </h4>
                  <span className="rounded-full bg-emerald-100 px-2 py-0.5 text-3xs font-bold text-emerald-800 border border-emerald-200">
                    {passedIssues.length} Passed
                  </span>
                </div>
                <p className="text-2xs text-gray-500 mt-0.5 truncate">
                  {showPassedAccordion
                    ? 'Click to collapse passed checks view'
                    : 'All these checks scored 100/100 — click to expand and review'}
                </p>
              </div>
            </div>

            <div className="flex items-center gap-1.5 text-xs font-semibold text-emerald-700 bg-white border border-emerald-200/90 rounded-lg px-2.5 py-1 shadow-3xs shrink-0">
              <span>{showPassedAccordion ? 'Hide Passed' : `Expand (${passedIssues.length})`}</span>
              <ChevronDown
                size={13}
                className={`transition-transform duration-200 ${showPassedAccordion ? 'rotate-180' : ''}`}
              />
            </div>
          </button>

          {showPassedAccordion && (
            <div className="p-2.5 bg-gray-50/50 border-t border-emerald-100 divide-y divide-gray-100">
              {passedIssues.map((issue) => (
                <div
                  key={issue.id}
                  className="py-2 px-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2 hover:bg-white rounded-lg transition-colors"
                >
                  <div className="flex items-center gap-2.5 min-w-0">
                    <CheckCircle size={15} className="text-emerald-500 shrink-0" />
                    <div className="min-w-0">
                      <div className="flex items-center gap-2">
                        <span className="text-xs font-semibold text-gray-900 truncate">
                          {issue.checker_name}
                        </span>
                        <span className="text-3xs px-1.5 py-0.2 rounded bg-gray-100 text-gray-600 font-medium capitalize">
                          {getIssueUiCategory(issue.checker_id, issue.category)}
                        </span>
                      </div>
                      <p className="text-2xs text-gray-500 truncate mt-0.5">
                        {issue.message}
                      </p>
                    </div>
                  </div>

                  <div className="flex items-center gap-2 shrink-0 self-end sm:self-auto">
                    <span className="inline-flex items-center text-3xs font-bold text-emerald-700 bg-emerald-50 border border-emerald-200 rounded-md px-2 py-0.5">
                      {issue.score}/100
                    </span>
                    {issue.data && Object.keys(issue.data).length > 0 && (
                      <button
                        type="button"
                        onClick={() => toggleEvidence(issue.id)}
                        className="text-3xs text-gray-400 hover:text-gray-700 p-1 rounded hover:bg-gray-100"
                        title="Toggle Evidence"
                      >
                        <ChevronDown
                          size={12}
                          className={`transition-transform ${expandedEvidence[issue.id] ? 'rotate-180' : ''}`}
                        />
                      </button>
                    )}
                  </div>

                  {expandedEvidence[issue.id] && issue.data && (
                    <div className="w-full mt-2 pt-2 border-t border-gray-100 text-xs">
                      <IssueEvidencePanel data={issue.data} />
                    </div>
                  )}
                </div>
              ))}
            </div>
          )}
        </div>
      )}

      {/* Quick Edit Modal */}
      {showQuickEdit && analysis && (
        <QuickEditSEO
          postId={analysis.post_id}
          postTitle={analysis.post_title}
          postUrl={analysis.post_url}
          onClose={() => setShowQuickEdit(false)}
          onSave={() => {
            setShowQuickEdit(false);
            setPageData(null);
            reanalyzeAndRefresh(analysis.post_id);
          }}
        />
      )}

      {/* AI Fix Modal */}
      {aiFixModal?.isOpen && buildAiFixItem() && (
        <AIActionModal
          isOpen={aiFixModal.isOpen}
          onClose={() => {
            if (!applyingAiFix) setAiFixModal(null);
          }}
          templateId={aiFixModal.templateId}
          title={`Fix: ${aiFixModal.checkerName}`}
          description="Review the AI suggestion before applying it to this page."
          items={[buildAiFixItem()!]}
          onApply={handleAiFixApply}
        />
      )}
    </div>
  );
};

export default SeoPageDetail;
