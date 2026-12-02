import React, { useEffect, useState, useCallback, useMemo, useRef } from 'react';
import { __, _x, _n, _nx, sprintf } from '@wordpress/i18n';
import { MigrationBanner } from '../components/migration/MigrationBanner';
import { useParams, useSearchParams, Link } from 'react-router-dom';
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
  Braces,
  Share2,
  Gauge as GaugeIcon,
} from 'lucide-react';
import QuickEditSEO from '../components/QuickEditSEO';
import KeywordDemandChip from '../components/keywords/KeywordDemandChip';
import { TrackKeywordButton } from '../components/keywords/TrackKeywordButton';
import PageSearchDemand from '../components/keywords/PageSearchDemand';
import { getGSCPageCannibalization, getIndexStatusForPost, type PageCannibalizationResponse, type IndexStatusRow } from '../api/googleApi';
import AIActionModal from '../components/AIActionModal';
import IssueEvidencePanel from '../components/IssueEvidencePanel';
import type { AIActionItem, ApplyOutcome } from '../components/AIActionModal';
import TitleRewriteAction from '../components/fix-verification/TitleRewriteAction';
import { needsTitleRewrite } from '../lib/fixVerification';
import { verificationFromUpdate } from '../api/headCompatApi';
import {
  AI_FIXABLE_CHECKERS,
  buildUpdateChanges,
  isAiFixableChecker,
  isActionableIssue,
  buildAiFixVariables,
  getAiFixCapability,
  getAiFixUserHint,
  isNoOpSuggestion,
  type PageEnrichment,
} from '../lib/ai-fix-checkers';
import { toUserApiMessage } from '../api/apiErrors';
import { getSeoAnalysis } from '../api/fetchPages';
import { getPageMeta, updateContent } from '../api/pageContentApi';
import { triggerPageAudit } from '../api/auditQueueApi';
import { markIssueFixed, ignoreIssue } from '../api/seoIssuesApi';
import { ScoreGauge } from '../components/page-details/score-gauge';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../components/ui/select';
import { decodeEntities } from '../lib/utils';
import { PagePerformance } from '../components/page-details/page-performance';
import { PageContentPanel } from '../components/page-details/PageContentPanel';
import LinkSuggestionsPanel from '../components/links/LinkSuggestionsPanel';
import MainImageCard from '../components/performance/MainImageCard';
import { AddonSlot } from '../sdk/AddonSlot';
import ProPageTeaser from '../components/pro/ProPageTeaser';
import { ScoreDisclaimer } from '../components/audit/ScoreDisclaimer';
import { getCloudStatus } from '../api/cloudAPI';
import { Badge } from '../components/ui/badge';
import { Button } from '../components/ui/button';
import { EmptyState } from '../components/ui/empty-state';
import { CollapsibleSection } from '../components/ui/collapsible-section';
import AppNotice from '../components/ui/app-notice';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '../components/ui/tabs';
import { formatSiteDateTime, gmtMysqlToIso } from '../lib/siteDate';
import { ChangeHistoryList } from '../components/change-history/ChangeHistoryList';
import PackScores from '../components/audit/PackScores';
import { fetchSiteHealth } from '../api/auditPacksApi';
import { packOfIssue, effectivePackScores, packLabel, sortPackIds } from '../lib/audit-packs';
import { builderNote, fixAllowedForBuilder, type PageBuilderInfo } from '../lib/builder-support';
import { interpolate, valueLabel } from '../lib/i18n';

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
  // A category with zero results (e.g. every checker in a disabled pack)
  // is stored NULL — "not measured", not a scored 0.
  meta_score: number | null;
  content_score: number | null;
  technical_score: number | null;
  readability_score: number | null;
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
  /** Same moment in UTC (added by the REST response), for site-timezone display. */
  last_analyzed_gmt?: string;

  // Issues (from joined query)
  issues: SeoIssue[];

  // Pack scores (includes/audit/packs.php) — empty for a page not yet
  // re-audited since packs shipped; the SPA derives chips from the 4
  // legacy score columns above in that case (see lib/audit-packs.ts).
  pack_scores?: Array<{ pack: string; score: number; checks: number; issues: number }>;

  /** Additive (1.0.1) — absent on a cached/older response; treat as writable. */
  builder?: PageBuilderInfo;
}

interface SeoIssue {
  id: number;
  checker_id: string;
  checker_name: string;
  category: string;
  pack?: string;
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

/** Icon per pack (includes/audit/packs.php) — 'all' is the synthetic "every check" tab. */
const PACK_ICONS: Record<string, React.ElementType> = {
  all: Layers,
  seo: Search,
  content: FileText,
  technical: ShieldCheck,
  readability: BookOpen,
  schema: Braces,
  social: Share2,
  performance: GaugeIcon,
  aeo: Sparkles,
  geo: Globe,
  local: Tag,
};

const SeoPageDetail: React.FC = () => {
  const { id } = useParams<{ id: string }>();
  // ?section=performance comes from the Performance cell on the Posts/Pages lists.
  const [searchParams] = useSearchParams();
  const [analysis, setAnalysis] = useState<SeoAnalysis | null>(null);
  const [competes, setCompetes] = useState<PageCannibalizationResponse | null>(null);
  const [indexStatus, setIndexStatus] = useState<IndexStatusRow | null>(null);
  useEffect(() => {
    if (!id) return;
    let cancelled = false;
    getGSCPageCannibalization(Number(id))
      .then((r) => {
        if (!cancelled) setCompetes(r);
      })
      .catch(() => {});
    getIndexStatusForPost(Number(id))
      .then((r) => {
        if (!cancelled) setIndexStatus(r.status);
      })
      .catch(() => {});
    return () => {
      cancelled = true;
    };
  }, [id]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const [showQuickEdit, setShowQuickEdit] = useState(false);
  // The report's sections. ?section=content (Content → Pages) opens on the content tab.
  const sectionParam = searchParams.get('section');
  const [activeTab, setActiveTab] = useState<string>(sectionParam === 'content' ? 'content' : 'issues');
  useEffect(() => {
    if (sectionParam === 'content') setActiveTab('content');
  }, [sectionParam]);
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
  const [toast, setToast] = useState<{ type: 'error' | 'success' | 'info'; msg: string } | null>(null);
  const [cloudConnected, setCloudConnected] = useState(false);

  useEffect(() => {
    getCloudStatus()
      .then((s) => setCloudConnected(!!s.connected))
      .catch(() => setCloudConnected(false));
  }, []);

  useEffect(() => {
    if (!toast) return;
    const t = window.setTimeout(() => setToast(null), 3500);
    return () => window.clearTimeout(t);
  }, [toast]);

  // The page this screen shows now. Moving between reports reuses the component, so a
  // response or poll that started for an earlier page must not land on this one.
  const currentIdRef = useRef(id);

  const fetchData = async () => {
    if (!id) return;
    const requestedId = id;

    setLoading(true);
    setError(null);

    try {
      const data = await getSeoAnalysis(requestedId);
      if (currentIdRef.current !== requestedId) return;
      // post_title comes from get_the_title(), which HTML-encodes dashes and quotes.
      setAnalysis({ ...data, post_title: decodeEntities(data.post_title || '') });
    } catch (err) {
      if (currentIdRef.current !== requestedId) return;
      setError(toUserApiMessage(err, 'seo-analysis'));
      console.error(err);
    } finally {
      if (currentIdRef.current === requestedId) setLoading(false);
    }
  };

  useEffect(() => {
    currentIdRef.current = id;
    fetchData();
  }, [id]);

  // A page nobody has audited yet (the list's "Audit ›" link adds ?audit=1):
  // queue the audit, then poll until the result lands.
  const [auditing, setAuditing] = useState(false);
  const auditNow = useCallback(async () => {
    if (!id) return;
    setAuditing(true);
    try {
      await triggerPageAudit(Number(id));
      for (let i = 0; i < 20; i++) {
        await new Promise((r) => setTimeout(r, 3000));
        if (currentIdRef.current !== id) return; // Moved to another report.
        const landed = await getSeoAnalysis(id).then(() => true, () => false);
        if (landed) {
          await fetchData();
          break;
        }
      }
    } catch (err) {
      setError(toUserApiMessage(err, 'audit-queue'));
    } finally {
      setAuditing(false);
    }
    // fetchData is re-created each render; the id is what matters here.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id]);

  const autoAuditRequested = searchParams.get('audit') === '1';
  useEffect(() => {
    if (autoAuditRequested && !loading && !analysis && !auditing) {
      void auditNow();
    }
    // Run once when the empty state first appears.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [autoAuditRequested, loading]);

  // The snippet preview needs the real SEO title/description, so load them
  // with the report rather than only when an AI fix opens.
  useEffect(() => {
    // Drop the previous page's meta first: moving between reports reuses this component.
    setPageData(null);
    if (analysis?.post_id) {
      void loadPageData(analysis.post_id, analysis.post_type || 'page');
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [analysis?.post_id]);

  // Queue a fresh audit, then poll until a newer result lands.
  const handleRefresh = async () => {
    if (!id) return;
    setRefreshing(true);
    const before = analysis?.last_analyzed;
    try {
      await triggerPageAudit(Number(id));
      let landed = false;
      for (let i = 0; i < 20 && !landed; i++) {
        await new Promise((r) => setTimeout(r, 3000));
        if (currentIdRef.current !== id) return; // Moved to another report.
        const latest = await getSeoAnalysis<SeoAnalysis>(id).catch(() => null);
        landed = !!latest && latest.last_analyzed !== before;
      }
      await fetchData();
      if (!landed) {
        setToast({ type: 'info', msg: __('Re-audit queued. The new score will appear here in a minute or two.', 'digispot-ai') });
      }
    } catch (err) {
      setToast({ type: 'error', msg: toUserApiMessage(err, 'audit-queue') });
    } finally {
      setRefreshing(false);
    }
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
      setToast({ type: 'success', msg: __('Issue marked as fixed.', 'digispot-ai') });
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
      setToast({ type: 'success', msg: __('Issue ignored.', 'digispot-ai') });
    } catch (err) {
      setToast({ type: 'error', msg: toUserApiMessage(err, 'seo-analysis') });
    } finally {
      setIssueActionId(null);
    }
  };

  const loadPageData = useCallback(async (postId: number, postType = 'page'): Promise<PageEnrichedData | null> => {
    try {
      const data = await getPageMeta<PageEnrichedData>(postType, postId);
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
      setToast({ type: 'info', msg: capability.userHint });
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

  const handleAiFixApply = async (
    results: Array<{ id: number | string; value: string }>,
  ): Promise<ApplyOutcome[] | void> => {
    if (!analysis || !aiFixModal || results.length === 0) return;

    const item = buildAiFixItem();
    const value = results[0]?.value || '';
    if (item && isNoOpSuggestion(item.currentValue || '', value)) {
      setToast({ type: 'info', msg: __('AI suggestion matches the current value — nothing to apply.', 'digispot-ai') });
      return;
    }

    setApplyingAiFix(true);
    try {
      const result = results[0];
      const changes = buildUpdateChanges(aiFixModal.field, result.value);

      const json = await updateContent({ id: analysis.post_id, type: analysis.post_type, changes, change_source: 'ai' });
      setPageData(null);
      await reanalyzeAndRefresh(analysis.post_id);
      // Keep the modal open on its results step: the live check for this page.
      return [{ id: result.id, status: 'success', verification: verificationFromUpdate(json) }];
    } catch (err) {
      console.error('AI fix apply failed:', err);
      setToast({ type: 'error', msg: toUserApiMessage(err, 'ai-fix') });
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
        getAiFixCapability(i.checker_id, i).canFix &&
        fixAllowedForBuilder(analysis?.builder, AI_FIXABLE_CHECKERS[i.checker_id]?.field || '')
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

  // Keep passive voice as optional editorial guidance rather than an SEO issue.
  const { actionableIssues, passedIssues, optionalIssues } = useMemo(() => {
    const issues = Array.isArray(analysis?.issues) ? analysis.issues : [];
    const actionable: SeoIssue[] = [];
    const passed: SeoIssue[] = [];
    const optional: SeoIssue[] = [];

    issues.forEach((issue) => {
      if (!issue) return;
      const status = (issue.status || '').toLowerCase();
      // Fixed / ignored are handled — keep them out of the active attention list.
      if (status === 'fixed' || status === 'ignored') return;

      const issuePack = packOfIssue(issue);
      const matchCategory = selectedCategory === 'all' || issuePack === selectedCategory;
      if (!matchCategory) return;

      if (issue.checker_id === 'passive_voice' && issue.data?.skipped !== true) {
        optional.push(issue);
        return;
      }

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

    return { actionableIssues: actionable, passedIssues: passed, optionalIssues: optional };
  }, [analysis?.issues, selectedCategory]);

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

  // Status filter options, counted inside the selected check group.
  const severityOptions = useMemo(() => {
    const sev = (i: SeoIssue) => (i.severity || '').toLowerCase();
    return [
      { id: 'all', label: __('Needs attention', 'digispot-ai'), count: actionableIssues.length, dot: '' },
      { id: 'critical', label: __('Critical', 'digispot-ai'), count: actionableIssues.filter((i) => sev(i) === 'critical').length, dot: 'bg-[#d63638]' },
      { id: 'warning', label: __('Warnings', 'digispot-ai'), count: actionableIssues.filter((i) => sev(i) === 'warning').length, dot: 'bg-[#dba617]' },
      { id: 'info', label: __('Notices', 'digispot-ai'), count: actionableIssues.filter((i) => sev(i) === 'info' || sev(i) === 'notice').length, dot: 'bg-[#72aee6]' },
      { id: 'success', label: __('Passed', 'digispot-ai'), count: passedIssues.length, dot: 'bg-[#00a32a]' },
    ];
  }, [actionableIssues, passedIssues]);

  // Checks that don't apply to this page (data.skipped) collapse into one line.
  const [showSkipped, setShowSkipped] = useState(false);
  const [showOptionalReadability, setShowOptionalReadability] = useState(false);
  const skippedIssues = useMemo(
    () => filteredIssues.filter((i) => i.data?.skipped === true),
    [filteredIssues],
  );
  const visibleIssues = useMemo(
    () => filteredIssues.filter((i) => i.data?.skipped !== true),
    [filteredIssues],
  );

  // One definition of "issue" for the gauge, the pack cards and the
  // Actionable card: an active critical or warning finding.
  const openIssueCounts = useMemo(() => {
    const issues = Array.isArray(analysis?.issues) ? analysis.issues : [];
    const byPack: Record<string, number> = {};
    let total = 0;
    issues.forEach((i) => {
      if (!i) return;
      const status = (i.status || '').toLowerCase();
      const sev = (i.severity || '').toLowerCase();
      if (status === 'fixed' || status === 'ignored' || (sev !== 'critical' && sev !== 'warning')) return;
      const pack = packOfIssue(i);
      byPack[pack] = (byPack[pack] ?? 0) + 1;
      total++;
    });
    return { total, byPack };
  }, [analysis?.issues]);

  // Issue counts per category
  const categoryCounts = useMemo(() => {
    const issues = Array.isArray(analysis?.issues) ? analysis.issues : [];
    const counts: Record<string, number> = { all: issues.length };
    issues.forEach((i) => {
      if (!i) return;
      const pack = packOfIssue(i);
      counts[pack] = (counts[pack] ?? 0) + 1;
    });
    return counts;
  }, [analysis?.issues]);

  // Packs present on this page report (server-computed if re-audited since
  // packs shipped, else derived from the 4 legacy score columns).
  const packScores = useMemo(() => effectivePackScores(analysis), [analysis]);

  const categoryTabs = useMemo(() => {
    const packIds = sortPackIds(Object.keys(categoryCounts).filter((id) => id !== 'all'));
    return [{ id: 'all', label: __('All Checks', 'digispot-ai') }, ...packIds.map((id) => ({ id, label: packLabel(id) }))];
  }, [categoryCounts]);

  // One critical/warning site-wide finding (HTTPS, sitemap, analytics) —
  // shown once here as a hint pointing at Site health, never duplicated
  // into this page's own issue list (it no longer runs per page).
  const [siteHealthCritical, setSiteHealthCritical] = useState(0);
  useEffect(() => {
    let cancelled = false;
    fetchSiteHealth()
      .then((d) => {
        if (!cancelled) setSiteHealthCritical(d.latest?.counts.critical ?? 0);
      })
      .catch(() => {
        /* Non-critical widget — silently skip the hint on error. */
      });
    return () => {
      cancelled = true;
    };
  }, []);

  const toggleEvidence = (issueId: number) => {
    setExpandedEvidence((prev) => ({ ...prev, [issueId]: !prev[issueId] }));
  };

  const effectiveOverallScore = useMemo(() => {
    if (!analysis) return 0;
    // The stored score is the score (0 included) — the list and the site
    // average use it; the legacy formula is only for rows that have none.
    const stored = analysis.overall_score as unknown;
    if (stored !== null && stored !== undefined && stored !== '') return Number(stored) || 0;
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
        <div className="flex flex-col items-center p-8 bg-white rounded-card border border-gray-200 shadow-card">
          <div className="animate-spin rounded-full h-10 w-10 border-2 border-brand-500 border-t-transparent mb-3.5"></div>
          <p className="text-xs text-gray-600 font-semibold">{__('Running full on-page SEO diagnostics...', 'digispot-ai')}</p>
        </div>
      </div>
    );
  }

  if (error || !analysis) {
    return (
      <EmptyState
        icon={<AlertTriangle size={36} />}
        title={__('Could not load analysis', 'digispot-ai')}
        description={
          auditing
            ? __('Auditing this page… results appear here in a few seconds.', 'digispot-ai')
            : error || __('This page has not been audited yet.', 'digispot-ai')
        }
        action={
          <div className="flex justify-center gap-2.5">
            <Button size="sm" onClick={auditNow} disabled={auditing}>
              <RefreshCw size={13} className={auditing ? 'animate-spin' : ''} />
              {auditing ? __('Auditing…', 'digispot-ai') : __('Audit this page', 'digispot-ai')}
            </Button>
            <Button variant="outline" size="sm" asChild>
              <Link to="/seo-audit">
                <ArrowLeft size={13} />
                {__('Back to SEO Audit', 'digispot-ai')}
              </Link>
            </Button>
          </div>
        }
      />
    );
  }

  // last_analyzed is site-local MySQL time with no zone; the UTC copy shows
  // the right moment in the site's own date/time format.
  const crawlStatus = analysis.last_analyzed
    ? {
        status: 'Success' as const,
        label:
          formatSiteDateTime(gmtMysqlToIso(analysis.last_analyzed_gmt)) ||
          new Date(analysis.last_analyzed.replace(' ', 'T')).toLocaleString(undefined, {
            month: 'short',
            day: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
          }),
      }
    : {
        status: 'Pending' as const,
        label: __('Not analyzed yet', 'digispot-ai'),
      };

  return (
    <div className="space-y-4 w-full pb-12">
      {toast && (
        <AppNotice
          variant={toast.type}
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
            {__('All Pages', 'digispot-ai')}
          </Link>
          <div className="min-w-0">
            <h1 className="text-sm font-bold text-gray-900 truncate">
              {analysis.post_title || __('(Untitled)', 'digispot-ai')}
            </h1>
            <p className="text-2xs text-gray-400 truncate">{analysis.post_url}</p>
            <MigrationBanner variant="compact" />
          </div>
        </div>

        <div className="flex items-center gap-2">
          {fixableIssueCount > 0 && (
            <span className="hidden sm:inline-flex items-center gap-1.5 text-2xs font-semibold text-brand-700 bg-brand-50 border border-brand-200 rounded-lg px-2.5 py-1">
              <Sparkles size={12} className="text-brand-600" />
              {sprintf(_x('%s Fixable with AI', '%s: fixable issue count', 'digispot-ai'), fixableIssueCount)}
            </span>
          )}
          <Button
            variant="outline"
            size="sm"
            onClick={() => setShowQuickEdit(true)}
          >
            <Edit size={14} />
            {__('Quick Edit Meta', 'digispot-ai')}
          </Button>
          <Button
            variant="default"
            size="sm"
            onClick={handleRefresh}
            disabled={refreshing}
          >
            <RefreshCw size={14} className={refreshing ? 'animate-spin' : ''} />
            {__('Re-Audit', 'digispot-ai')}
          </Button>
        </div>
      </div>

      {/* Top Hero Section: Score Gauge + Category Breakdown */}
      <div className="bg-white rounded-xl border border-gray-200/90 p-4 shadow-xs">
        <div className="grid grid-cols-1 lg:grid-cols-[200px_1fr] gap-5 items-center">
          {/* Overall score: the stored audit score, the same number as the page lists.
              Open issues are counted once, in the stats row beside it. */}
          <div className="flex flex-col items-center justify-center border-b lg:border-b-0 lg:border-r border-gray-100 pb-4 lg:pb-0 lg:pr-4">
            <ScoreGauge score={effectiveOverallScore} compact />
            {!cloudConnected && <ScoreDisclaimer className="mt-2 max-w-[190px] text-center" />}
          </div>

          {/* Details & Category Scores */}
          <div className="space-y-3.5 min-w-0">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="flex items-center gap-2">
                <span className="text-2xs px-2 py-0.5 bg-gray-100 text-gray-700 font-semibold rounded-md capitalize border border-gray-200">
                  {valueLabel(analysis.post_type)}
                </span>
                <span className="text-2xs px-2 py-0.5 bg-gray-100 text-gray-700 font-semibold rounded-md capitalize border border-gray-200">
                  {valueLabel(analysis.post_status)}
                </span>
                <a
                  href={analysis.post_url}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="inline-flex items-center text-xs font-medium text-brand-600 hover:text-brand-700 ml-1"
                >
                  {__('Visit Live Page', 'digispot-ai')} <ExternalLink size={11} className="ml-1" />
                </a>
              </div>

              <div className="flex items-center gap-2">
                <Badge variant={crawlStatus.status === 'Success' ? 'success' : 'warning'} size="sm">
                  <Check size={11} className="mr-1" />
                  {sprintf(_x('Audited: %s', '%s: label', 'digispot-ai'), crawlStatus.label)}
                </Badge>
              </div>
            </div>

            {/* Pack Score Chips (SEO, Content, Technical, Schema, Social, Performance, …) */}
            <PackScores
              packs={packScores.map((p) => ({ ...p, issues: openIssueCounts.byPack[p.pack] ?? 0 }))}
              selected={selectedCategory}
              onSelect={(pack) => {
                setSelectedCategory(pack);
                setActiveTab('issues');
                // After the Issues tab has rendered.
                window.requestAnimationFrame(() =>
                  document.getElementById('page-issues')?.scrollIntoView({ behavior: 'smooth', block: 'start' }),
                );
              }}
            />
            {siteHealthCritical > 0 && (
              <p className="text-2xs text-gray-500">
                {interpolate(sprintf(_nx('%s site-wide issue affects every page — <link>Site setup</link>', '%s site-wide issues affect every page — <link>Site setup</link>', siteHealthCritical, '%s: site health critical', 'digispot-ai'), siteHealthCritical), { link: (c) => <Link to="/" className="font-semibold text-brand-600 hover:text-brand-700">{c}</Link> })}
              </p>
            )}
            {builderNote(analysis.builder) && (
              <AppNotice variant="info" message={builderNote(analysis.builder)!} />
            )}

            {/* Micro Stats Row */}
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5 pt-1">
              <div className="px-3 py-2 bg-gray-50/70 border border-gray-100 rounded-xl">
                <span className="text-3xs font-semibold uppercase tracking-wider text-gray-400 flex items-center gap-1">
                  <Tag size={10} /> {__('Focus Keyword', 'digispot-ai')}
                </span>
                <span className="text-xs font-bold text-gray-800 truncate block mt-0.5">
                  {analysis.focus_keyword || __('None Set', 'digispot-ai')}
                </span>
                {analysis.focus_keyword && (
                  <div className="mt-1 flex flex-wrap items-center gap-1">
                    <KeywordDemandChip keyword={analysis.focus_keyword} />
                    <TrackKeywordButton keyword={analysis.focus_keyword} postId={analysis.post_id} source="focus" />
                  </div>
                )}
              </div>
              <div className="px-3 py-2 bg-gray-50/70 border border-gray-100 rounded-xl">
                <span className="text-3xs font-semibold uppercase tracking-wider text-gray-400 flex items-center gap-1">
                  <Activity size={10} /> {__('Keyword Density', 'digispot-ai')}
                </span>
                <span className="text-xs font-bold text-gray-800 block mt-0.5">
                  {analysis.keyword_density}%
                </span>
              </div>
              <div className="px-3 py-2 bg-gray-50/70 border border-gray-100 rounded-xl">
                <span className="text-3xs font-semibold uppercase tracking-wider text-gray-400 flex items-center gap-1">
                  <Hash size={10} /> {__('Word Count', 'digispot-ai')}
                </span>
                <span className="text-xs font-bold text-gray-800 block mt-0.5">
                  {sprintf(_nx('%s word', '%s words', analysis.word_count, '%s: number of words', 'digispot-ai'), analysis.word_count)}
                </span>
              </div>
              {(() => {
                const actionable = openIssueCounts.total;
                const tone = actionable > 0
                  ? { box: 'bg-rose-50/60 border-rose-100', label: 'text-rose-500', value: 'text-rose-700' }
                  : { box: 'bg-green-50/60 border-green-100', label: 'text-green-600', value: 'text-green-700' };
                return (
                  <button
                    type="button"
                    onClick={() => {
                      setActiveTab('issues');
                      window.requestAnimationFrame(() =>
                        document.getElementById('page-issues')?.scrollIntoView({ behavior: 'smooth', block: 'start' }),
                      );
                    }}
                    className={`px-3 py-2 border rounded-xl text-left transition-colors hover:border-gray-300 ${tone.box}`}
                  >
                    <span className={`text-3xs font-semibold uppercase tracking-wider flex items-center gap-1 ${tone.label}`}>
                      <AlertTriangle size={10} /> {__('Actionable Issues', 'digispot-ai')}
                    </span>
                    <span className={`text-xs font-bold block mt-0.5 ${tone.value}`}>
                      {actionable > 0
                        ? sprintf(_n('%d issue', '%d issues', actionable, 'digispot-ai'), actionable)
                        : __('None', 'digispot-ai')}
                    </span>
                  </button>
                );
              })()}
            </div>
          </div>
        </div>
      </div>

      {id && <PagePerformance postId={Number(id)} focus={searchParams.get('section') === 'performance'} />}

      {/* Add-ons' panels for this page (Digispot AI Pro: its Google rankings and the AI answers citing it). */}
      {id && <AddonSlot name="page.detail" className="space-y-4" props={{ postId: Number(id), url: analysis.post_url }} />}
      <ProPageTeaser />

      {indexStatus && indexStatus.bucket !== 'indexed' && indexStatus.bucket !== 'unknown' && (
        <div className="rounded-xl border border-red-200 bg-red-50/70 px-4 py-3 text-sm text-red-900">
          <span className="font-semibold">{indexStatus.bucket === 'excluded' ? __('Excluded from Google.', 'digispot-ai') : __('Not indexed by Google.', 'digispot-ai')}</span>{' '}
          {indexStatus.coverage_state ? `${indexStatus.coverage_state}.` : __('See Index status for details.', 'digispot-ai')}
          {indexStatus.canonical_mismatch && <> {__('Google chose a different canonical for this page.', 'digispot-ai')}</>}{' '}
          <Link to="/performance" className="underline font-medium">
            {__('Index status', 'digispot-ai')}
          </Link>
        </div>
      )}

      {competes && competes.total > 0 && (
        <div className="rounded-xl border border-amber-200 bg-amber-50/70 px-4 py-3 text-sm text-amber-900">
          <span className="font-semibold">{__('Competing with your own page.', 'digispot-ai')}</span>{' '}
          {competes.competes.slice(0, 2).map((c, i) => (
            <span key={c.query}>
              {i > 0 ? ' · ' : ''}
              {interpolate(
                c.keeper
                  ? sprintf(_x('For “%1$s” Google also ranks <page>%2$s</page> (#%3$s there).', '%1$s: search query, %2$s: your other page, %3$s: its average position', 'digispot-ai'), c.query, c.keeper.title || c.keeper.url, c.keeper.position.toFixed(1))
                  : sprintf(_x('For “%1$s” Google also ranks <page>%2$s</page>.', '%1$s: search query, %2$s: your other page', 'digispot-ai'), c.query, __('another page', 'digispot-ai')),
                {
                  page: (text) =>
                    c.keeper?.post_id ? (
                      <Link to={`/seo-audit/${c.keeper.post_id}`} className="underline font-medium">{text}</Link>
                    ) : (
                      <span className="font-medium">{text}</span>
                    ),
                },
              )}
            </span>
          ))}{' '}
          <Link to="/performance" className="underline font-medium">
            {__('Resolve in Insights', 'digispot-ai')}
          </Link>
        </div>
      )}

      {/* The report in sections: what to fix first, the rest one click away.
          Issues, snippet and content stay mounted so switching tabs keeps
          their state; change history loads only when opened. */}
      <Tabs value={activeTab} onValueChange={setActiveTab}>
        <TabsList className="h-auto flex-wrap justify-start" aria-label={__('Report sections', 'digispot-ai')}>
          <TabsTrigger value="issues" className="gap-1.5">
            {__('Issues', 'digispot-ai')}
            <span className={`rounded-full px-1.5 text-3xs font-bold tabular-nums ${openIssueCounts.total > 0 ? 'bg-rose-100 text-rose-700' : 'bg-gray-200 text-gray-600'}`}>
              {openIssueCounts.total}
            </span>
          </TabsTrigger>
          <TabsTrigger value="search">{__('Search appearance', 'digispot-ai')}</TabsTrigger>
          <TabsTrigger value="content">{__('Content & links', 'digispot-ai')}</TabsTrigger>
          <TabsTrigger value="history">{__('Change history', 'digispot-ai')}</TabsTrigger>
        </TabsList>

        <TabsContent value="issues" forceMount className="space-y-2.5">
          {/* Issues toolbar: one row that fits a 13" laptop — check group picker,
              status filter (counted inside the chosen group), and the tally. The
              pack cards above are the visual group picker; this is the compact one. */}
          <div
            id="page-issues"
            className="scroll-mt-36 flex flex-wrap items-center gap-x-3 gap-y-2 rounded-xl border border-gray-200/90 bg-white px-3 py-2 shadow-2xs"
          >
            <Select value={selectedCategory} onValueChange={setSelectedCategory}>
              <SelectTrigger className="h-8 w-auto min-w-[190px] gap-2 text-xs font-semibold" aria-label={__('Check group', 'digispot-ai')}>
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {categoryTabs.map((tab) => {
                  const Icon = PACK_ICONS[tab.id] ?? Layers;
                  const pack = packScores.find((ps) => ps.pack === tab.id);
                  return (
                    <SelectItem key={tab.id} value={tab.id} className="text-xs">
                      <span className="flex items-center gap-2">
                        <Icon size={13} className="text-gray-500" />
                        <span>{tab.id === 'all' ? __('All checks', 'digispot-ai') : tab.label}</span>
                        <span className="text-gray-400">
                          {pack ? `${Math.round(Number(pack.score))}/100 · ` : ''}
                          {sprintf(_n('%d check', '%d checks', categoryCounts[tab.id] ?? 0, 'digispot-ai'), categoryCounts[tab.id] ?? 0)}
                        </span>
                      </span>
                    </SelectItem>
                  );
                })}
              </SelectContent>
            </Select>

            <div className="inline-flex overflow-hidden rounded-lg border border-gray-200" role="radiogroup" aria-label={__('Status', 'digispot-ai')}>
              {severityOptions.slice(0, 3).map((sev, idx) => {
                const active = selectedSeverity === sev.id;
                return (
                  <button
                    key={sev.id}
                    type="button"
                    role="radio"
                    aria-checked={active}
                    onClick={() => setSelectedSeverity(sev.id)}
                    className={`flex items-center gap-1.5 whitespace-nowrap px-2.5 py-1.5 text-2xs font-semibold transition-colors ${
                      idx > 0 ? 'border-l border-gray-200' : ''
                    } ${active ? 'bg-gray-900 text-white' : 'bg-white text-gray-600 hover:bg-gray-50'} ${
                      sev.count === 0 && !active ? 'opacity-60' : ''
                    }`}
                  >
                    {sev.dot && <span className={`h-2 w-2 rounded-full ${sev.dot}`} aria-hidden="true" />}
                    {sev.label}
                    <span className={active ? 'text-gray-300' : 'text-gray-400'}>{sev.count}</span>
                  </button>
                );
              })}
            </div>

            <Select
              value={selectedSeverity === 'info' || selectedSeverity === 'success' ? selectedSeverity : ''}
              onValueChange={setSelectedSeverity}
            >
              <SelectTrigger
                className="h-8 w-auto min-w-[88px] gap-2 text-2xs font-semibold"
                aria-label={__('More status filters', 'digispot-ai')}
              >
                <SelectValue placeholder={__('More', 'digispot-ai')} />
              </SelectTrigger>
              <SelectContent>
                {severityOptions.slice(3).map((sev) => (
                  <SelectItem key={sev.id} value={sev.id} className="text-xs">
                    <span className="flex items-center gap-2">
                      <span className={`h-2 w-2 rounded-full ${sev.dot}`} aria-hidden="true" />
                      <span>{sev.label}</span>
                      <span className="text-gray-400">{sev.count}</span>
                    </span>
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>

            <div className="ml-auto whitespace-nowrap text-2xs font-medium text-gray-500">
              {sprintf(__('Showing %1$d of %2$d', 'digispot-ai'), visibleIssues.length, categoryCounts[selectedCategory] ?? 0)}
            </div>
          </div>

          {/* Issues List Cards */}
          {visibleIssues.length === 0 ? (
            <div className="bg-white rounded-xl border border-emerald-200 bg-emerald-50/30 p-6 text-center shadow-xs">
              <div className="inline-flex h-10 w-10 items-center justify-center rounded-full bg-emerald-100 text-emerald-600 mb-2">
                <CheckCircle size={22} />
              </div>
              <h3 className="text-sm font-bold text-gray-900 mb-0.5">{__('No Actionable Issues in This View', 'digispot-ai')}</h3>
              <p className="text-xs text-gray-600">
                {__('All checks in this category are fully optimized with passing scores!', 'digispot-ai')}
              </p>
            </div>
          ) : (
            <div className="space-y-2.5">
              {visibleIssues.map((issue) => {
                const hasEvidence = !!issue.data && Object.keys(issue.data).length > 0;
                const isEvidenceOpen = expandedEvidence[issue.id] ?? false;

                return (
                  <div
                    key={issue.id}
                    className="bg-white rounded-card border border-gray-200 shadow-card hover:border-gray-300 transition-colors p-4"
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
                              {packLabel(packOfIssue(issue))}
                            </span>
                            {issue.data?.confidence === 'low' && (
                              <span className="text-2xs font-semibold rounded bg-amber-50 text-amber-700 border border-amber-200 px-1.5 py-0.2">
                                {__('Limited Read', 'digispot-ai')}
                              </span>
                            )}
                            {issue.data?.confidence === 'medium' && (
                              <span
                                className="text-2xs font-semibold rounded bg-gray-100 text-gray-600 border border-gray-200 px-1.5 py-0.2"
                                title={__('A calibrated estimate, not a certainty', 'digispot-ai')}
                              >
                                {__('Heuristic', 'digispot-ai')}
                              </span>
                            )}
                          </div>

                          <div className="flex items-center gap-2">
                            <span
                              className={`px-2 py-0.5 text-2xs font-bold rounded uppercase tracking-wider border ${getSeverityBadgeClass(
                                issue.severity,
                              )}`}
                            >
                              {valueLabel(issue.severity)}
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
                              <span className="font-bold text-brand-700 mr-1">{__('💡 Recommended Fix:', 'digispot-ai')}</span>
                              {issue.recommendation}
                            </p>
                            {issue.checker_id === 'meta_title' && needsTitleRewrite(issue.data) && (
                              <TitleRewriteAction
                                postIds={[analysis.post_id]}
                                onDone={() => {
                                  window.setTimeout(() => fetchData(), 1500);
                                }}
                              />
                            )}
                          </div>
                        )}

                        {/* Action Bar & Evidence Toggle */}
                        <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-gray-100">
                          <div className="flex flex-wrap items-center gap-2">
                            {isAiFixableChecker(issue.checker_id) &&
                              isActionableIssue(issue) &&
                              getAiFixCapability(issue.checker_id, issue).canFix &&
                              fixAllowedForBuilder(analysis.builder, AI_FIXABLE_CHECKERS[issue.checker_id]?.field || '') && (
                              <button
                                type="button"
                                onClick={() => openAiFix(issue)}
                                disabled={loadingAiFix || applyingAiFix}
                                className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-brand-700 bg-brand-50 border border-brand-200/90 rounded-lg hover:bg-brand-100 shadow-2xs transition-colors disabled:opacity-50"
                              >
                                <Wand2 size={12} />
                                {__('Fix with AI', 'digispot-ai')}
                              </button>
                            )}
                            {isAiFixableChecker(issue.checker_id) &&
                              isActionableIssue(issue) &&
                              fixAllowedForBuilder(analysis.builder, AI_FIXABLE_CHECKERS[issue.checker_id]?.field || '') &&
                              !getAiFixCapability(issue.checker_id, issue).canFix && (
                              <span
                                className="inline-flex max-w-xs items-center px-2.5 py-1.5 text-2xs font-medium text-amber-800 bg-amber-50 border border-amber-200 rounded-lg"
                                title={getAiFixUserHint(getAiFixCapability(issue.checker_id, issue))}
                              >
                                {__('Requires manual review', 'digispot-ai')}
                              </span>
                            )}
                            <Button
                              variant="success"
                              size="sm"
                              onClick={() => handleMarkFixed(issue)}
                              disabled={issueActionId === issue.id}
                            >
                              <CheckCheck size={14} />
                              {issueActionId === issue.id ? __('Saving…', 'digispot-ai') : __('Mark fixed', 'digispot-ai')}
                            </Button>
                            <Button
                              variant="outline"
                              size="sm"
                              onClick={() => handleIgnoreIssue(issue)}
                              disabled={issueActionId === issue.id}
                            >
                              <Ban size={14} />
                              {__('Ignore', 'digispot-ai')}
                            </Button>
                            <Button
                              variant="secondary"
                              size="sm"
                              onClick={() => setShowQuickEdit(true)}
                            >
                              <Edit size={14} />
                              {__('Quick Edit Field', 'digispot-ai')}
                            </Button>
                          </div>

                          {hasEvidence && (
                            <button
                              type="button"
                              onClick={() => toggleEvidence(issue.id)}
                              className="inline-flex items-center gap-1 text-2xs font-semibold text-gray-500 hover:text-gray-800 transition-colors py-1 px-2 rounded-lg hover:bg-gray-100"
                            >
                              <span>{isEvidenceOpen ? __('Hide Detected Evidence', 'digispot-ai') : __('View Detected Evidence', 'digispot-ai')}</span>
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

          {skippedIssues.length > 0 && (
            <div className="mt-2.5">
              <button
                type="button"
                onClick={() => setShowSkipped((v) => !v)}
                className="text-2xs font-medium text-gray-500 hover:text-gray-700"
              >
                {sprintf(_nx('%s check doesn\'t apply to this page', '%s checks don\'t apply to this page', skippedIssues.length, '%s: skipped issues count', 'digispot-ai'), skippedIssues.length)}
                <ChevronDown size={11} className={`inline transition-transform ${showSkipped ? 'rotate-180' : ''}`} />
              </button>
              {showSkipped && (
                <ul className="mt-1.5 space-y-1 pl-3 border-l-2 border-gray-100">
                  {skippedIssues.map((issue) => (
                    <li key={issue.id} className="text-2xs text-gray-500">
                      {issue.checker_name}: {issue.message}
                    </li>
                  ))}
                </ul>
              )}
            </div>
          )}

          {/* Collapsible Passed Checks Accordion (Prevents excessive page scrolling) */}
          {selectedSeverity === 'all' && passedIssues.length > 0 && (
            <div className="mt-4">
              <CollapsibleSection
                tone="success"
                expanded={showPassedAccordion}
                onToggle={() => setShowPassedAccordion((v) => !v)}
                title={__('Passed Checks & Best Practices', 'digispot-ai')}
                count={passedIssues.length}
                badge={
                  <Badge variant="success" size="xs">
                    {sprintf(_x('%s Passed', '%s: passed issues count', 'digispot-ai'), passedIssues.length)}
                  </Badge>
                }
              >
                <div className="p-2.5 bg-gray-50/50 divide-y divide-gray-100">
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
                              {packLabel(packOfIssue(issue))}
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
                            title={__('Toggle Evidence', 'digispot-ai')}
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
              </CollapsibleSection>
            </div>
          )}

          {selectedSeverity === 'all' && optionalIssues.length > 0 && (
            <div className="mt-4">
              <CollapsibleSection
                tone="default"
                expanded={showOptionalReadability}
                onToggle={() => setShowOptionalReadability((expanded) => !expanded)}
                title={__('Optional readability suggestions', 'digispot-ai')}
                count={optionalIssues.length}
                badge={<Badge variant="outline" size="xs">{__('Optional', 'digispot-ai')}</Badge>}
              >
                <div className="divide-y divide-gray-100 bg-gray-50/50 px-4">
                  <p className="py-2 text-xs text-gray-500">
                    {__('Editorial guidance only. These suggestions do not affect your SEO or readability score.', 'digispot-ai')}
                  </p>
                  {optionalIssues.map((issue) => (
                    <div key={issue.id} className="py-2.5">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="text-xs font-semibold text-gray-800">{issue.checker_name}</span>
                        <span className="rounded bg-gray-100 px-1.5 py-0.5 text-3xs font-medium text-gray-600">{packLabel(packOfIssue(issue))}</span>
                      </div>
                      <p className="mt-1 text-xs text-gray-600">{issue.message}</p>
                      {issue.recommendation && <p className="mt-1 text-xs text-gray-500">{issue.recommendation}</p>}
                    </div>
                  ))}
                </div>
              </CollapsibleSection>
            </div>
          )}

        </TabsContent>

        <TabsContent value="search" forceMount className="space-y-4">
          {/* Google SERP Snippet Preview (Interactive Desktop & Mobile) */}
          <div className="bg-white rounded-xl border border-gray-200/90 p-4 shadow-xs">
            <div className="flex items-center justify-between pb-3 border-b border-gray-100 mb-3">
              <div className="flex items-center gap-2">
                <Search size={14} className="text-brand-600" />
                <h2 className="text-xs font-bold text-gray-900 uppercase tracking-wider">
                  {__('Google Search Snippet Preview', 'digispot-ai')}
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
                  <Monitor size={12} /> {__('Desktop', 'digispot-ai')}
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
                  <Smartphone size={12} /> {__('Mobile', 'digispot-ai')}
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

              {/* Title: the SEO title the page actually outputs */}
              <h3 className="text-base font-medium text-brand-800 hover:underline cursor-pointer leading-tight mb-1 truncate">
                {decodeEntities(pageData?.meta_title || '') || analysis.post_title}
              </h3>

              {/* Description: the real meta description, or what WordPress falls back to */}
              <p className="text-xs text-gray-600 leading-snug line-clamp-2">
                {decodeEntities(pageData?.meta_description || pageData?.fallback_description || '') ||
                  __('No meta description set. Search engines will pick a snippet from the page content.', 'digispot-ai')}
              </p>
            </div>
          </div>

          {/* Searched keywords behind this page: volume, CPC, where they appear, Search Console match */}
          <PageSearchDemand
            postId={analysis.post_id}
            onFocusChanged={(keyword) => {
              setAnalysis((prev) => (prev ? { ...prev, focus_keyword: keyword, has_focus_keyword: true } : prev));
              setToast({ type: 'success', msg: sprintf(_x('Focus keyword set to “%s”. Re-Audit to rescore the page.', '%s: keyword', 'digispot-ai'), keyword) });
            }}
          />

        </TabsContent>

        <TabsContent value="content" forceMount className="space-y-4">
          {id && <PageContentPanel postId={Number(id)} focus={sectionParam === 'content'} />}
          {id && <LinkSuggestionsPanel postId={Number(id)} />}
          {id && <MainImageCard postId={Number(id)} />}
        </TabsContent>

        <TabsContent value="history">
          <div className="rounded-xl border border-gray-200/90 bg-white p-3 shadow-xs">
            <ChangeHistoryList objectId={analysis.post_id} compact />
          </div>
        </TabsContent>
      </Tabs>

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
          title={sprintf(_x('Fix: %s', '%s: checker name', 'digispot-ai'), aiFixModal.checkerName)}
          description={__('Review the AI suggestion before applying it to this page.', 'digispot-ai')}
          items={[buildAiFixItem()!]}
          onApply={handleAiFixApply}
        />
      )}
    </div>
  );
};

export default SeoPageDetail;
