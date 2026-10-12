import React, { useState, useEffect, useMemo } from 'react';
import { ChevronDown, AlertTriangle, AlertCircle, Info, CheckCircle, ExternalLink, Edit, Wand2, X, ListFilter } from 'lucide-react';
import { SearchInput } from './ui/search-input';
import { Link, useSearchParams } from 'react-router-dom';
import QuickEditSEO from './QuickEditSEO';
import AIActionModal from './AIActionModal';
import type { AIActionItem, ApplyOutcome } from './AIActionModal';
import { verificationFromUpdate } from '../api/headCompatApi';
import TitleRewriteAction from './fix-verification/TitleRewriteAction';
import { needsTitleRewrite, verificationSummaryText } from '../lib/fixVerification';
import { toUserApiMessage } from '../api/apiErrors';
import { getIssuesSummary, getPagesByIssue, getImagesWithoutAlt, saveImageAlts } from '../api/seoIssuesApi';
import { getPageMeta, newChangeBatch, updateContent, UpdateContentError } from '../api/pageContentApi';
import {
  AI_FIXABLE_CHECKERS,
  META_EDITABLE_CHECKERS,
  buildAiFixVariables,
  buildUpdateChanges,
  getAiFixCapability,
  getAiFixUserHint,
  isAiFixableIssue,
  isNoOpSuggestion,
  type IssueEvidenceData,
  type PageEnrichment,
} from '../lib/ai-fix-checkers';
import { packLabel, packOfIssue, sortPackIds } from '../lib/audit-packs';
import { filtersToRevealIssue } from '../lib/issue-deep-link';
import { fixAllowedForBuilder, type PageBuilderInfo } from '../lib/builder-support';
import { ListSkeleton } from './ui/skeleton';
import AppNotice, { type AppNoticeData } from './ui/app-notice';
import { EmptyState } from './ui/empty-state';
import { __, _x, _nx, sprintf } from '@wordpress/i18n';
import { interpolate, valueLabel } from '../lib/i18n';

interface Issue {
  checker_id: string;
  checker_name: string;
  category: string;
  /** Server-stamped since B2; packOfIssue() falls back to `category` when absent. */
  pack?: string;
  severity: 'critical' | 'warning' | 'info';
  affected_pages: number;
  min_score: number;
  avg_score: number;
}

interface AffectedPage {
  id: number;
  title: string;
  post_type: string;
  post_status: string;
  post_slug: string;
  url: string;
  edit_url: string;
  severity: string;
  message: string;
  recommendation: string;
  overall_score: number;
  grade: string;
  data?: IssueEvidenceData | null;
  /** Additive (1.0.1) — absent on a cached/older response; treat as writable. */
  builder?: PageBuilderInfo;
}

interface ImageWithoutAlt {
  attachment_id: number;
  filename: string;
  src: string;
  page_id: number;
  page_title: string;
  focus_keyword: string;
  current_alt: string;
}

interface SiteWideIssuesListProps {
  onRefresh?: () => void;
  /** Deep-link: auto-expand this checker row (e.g. from SEO Audit or Dashboard). */
  initialExpandedChecker?: string | null;
  /** When true, only show issues that have AI-fix capability (for the AI Fixes tab). */
  onlyAiFixable?: boolean;
  /** Deep-link: open the image alt-text fixer once on load (Titles & meta → Images). */
  autoOpenImageAltFix?: boolean;
}

const SiteWideIssuesList: React.FC<SiteWideIssuesListProps> = ({
  onRefresh,
  initialExpandedChecker = null,
  onlyAiFixable = false,
  autoOpenImageAltFix = false,
}) => {
  const [issues, setIssues] = useState<Issue[]>([]);
  const [expandedIssue, setExpandedIssue] = useState<string | null>(null);
  // checker_ids whose full affected-pages list is expanded (otherwise capped).
  const [showAllPages, setShowAllPages] = useState<Set<string>>(new Set());
  const [affectedPages, setAffectedPages] = useState<Record<string, AffectedPage[]>>({});
  const [loading, setLoading] = useState(true);
  const [loadingPages, setLoadingPages] = useState<Record<string, boolean>>({});
  const [error, setError] = useState<string | null>(null);
  const [searchQuery, setSearchQuery] = useState('');
  const [searchParams, setSearchParams] = useSearchParams();
  const severityParam = searchParams.get('severity') as 'all' | 'critical' | 'warning' | 'info' | null;
  const [filterSeverity, setFilterSeverity] = useState<'all' | 'critical' | 'warning' | 'info'>(severityParam || 'all');

  // Sync state with URL changes (e.g., clicking dashboard chips)
  useEffect(() => {
    if (severityParam) {
      setFilterSeverity(severityParam);
    }
  }, [severityParam]);

  // Update URL when filter changes
  const handleSeverityChange = (newSeverity: 'all' | 'critical' | 'warning' | 'info') => {
    setFilterSeverity(newSeverity);
    const next = new URLSearchParams(searchParams);
    if (newSeverity === 'all') {
      next.delete('severity');
    } else {
      next.set('severity', newSeverity);
    }
    setSearchParams(next, { replace: true });
  };
  const [filterCategory, setFilterCategory] = useState<string>('all');
  
  const aiFilterParam = searchParams.get('ai_filter');
  // When onlyAiFixable prop is true, this toggle defaults to ON; user can switch it off to see all 27 checks.
  const [aiFilterActive, setAiFilterActive] = useState<boolean>(() => {
    if (aiFilterParam === '1') return true;
    if (aiFilterParam === '0') return false;
    // If the user navigates directly with a severity filter (e.g. ?severity=critical) 
    // and didn't specify an ai_filter preference, default to showing ALL issues of that severity
    // rather than hiding critical manual-fix issues.
    if (severityParam) return false;
    return onlyAiFixable;
  });

  const [quickEditPost, setQuickEditPost] = useState<{ id: number; title: string; url: string } | null>(null);
  const [notice, setNotice] = useState<AppNoticeData | null>(null);

  useEffect(() => {
    if (!notice?.autoDismissMs) return;
    const t = window.setTimeout(() => setNotice(null), notice.autoDismissMs);
    return () => window.clearTimeout(t);
  }, [notice]);

  // AI Bulk Fix modal state
  const CLOSED_BULK_FIX_MODAL = {
    isOpen: false,
    templateId: '',
    field: '',
    checkerId: '',
    pages: [] as AffectedPage[],
    enrichedData: {} as Record<number, PageEnrichment>,
  };
  const [aiBulkFixModal, setAiBulkFixModal] = useState(CLOSED_BULK_FIX_MODAL);

  // Loading states for AI Bulk Fix
  const [loadingEnrichment, setLoadingEnrichment] = useState(false);
  const [applyingFixes, setApplyingFixes] = useState(false);
  const [applyProgress, setApplyProgress] = useState({ current: 0, total: 0 });

  // Image alt-text bulk fix state (keyed by attachment, not page)
  const [imageAltModal, setImageAltModal] = useState<{
    isOpen: boolean;
    images: ImageWithoutAlt[];
  }>({ isOpen: false, images: [] });
  const [loadingImages, setLoadingImages] = useState(false);

  useEffect(() => {
    fetchIssuesSummary();
  }, []);

  // Row to scroll to once a deep link (?issue=…) has revealed and expanded it.
  const [scrollToKey, setScrollToKey] = useState<string | null>(null);

  useEffect(() => {
    if (!initialExpandedChecker || issues.length === 0) return;
    const match = issues.find((issue) => issue.checker_id === initialExpandedChecker);
    if (!match) return;
    // The link names this issue: clear any filter that would hide it (this visit only).
    const reveal = filtersToRevealIssue(match, {
      aiOnly: aiFilterActive,
      search: searchQuery,
      pack: filterCategory,
      severity: filterSeverity,
    });
    if (reveal.aiOnly === false) {
      setAiFilterActive(false);
      setNotice({
        variant: 'info',
        message: sprintf(_x('“%s” needs a manual fix, so all issues are shown. Switch AI Fixes Only back on any time.', '%s: issue name', 'digispot-ai'), match.checker_name),
        autoDismissMs: 8000,
      });
    }
    if (reveal.search !== undefined) setSearchQuery(reveal.search);
    if (reveal.pack !== undefined) setFilterCategory(reveal.pack);
    if (reveal.severity !== undefined) handleSeverityChange(reveal.severity as typeof filterSeverity);
    const issueKey = `${match.checker_id}-${match.severity}`;
    setExpandedIssue(issueKey);
    setScrollToKey(issueKey);
    fetchAffectedPages(match.checker_id, match.severity);
    // Runs when the link or the loaded list changes, not when the viewer changes a filter afterwards.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [initialExpandedChecker, issues]);

  useEffect(() => {
    if (!scrollToKey) return;
    const row = document.getElementById(`sitewide-issue-${scrollToKey}`);
    if (!row) return;
    row.scrollIntoView({ behavior: 'smooth', block: 'start' });
    setScrollToKey(null);
  }, [scrollToKey]);

  const fetchIssuesSummary = async () => {
    try {
      const data = await getIssuesSummary();
      setIssues(data.issues || []);
    } catch (err) {
      setError(toUserApiMessage(err, 'issues'));
    } finally {
      setLoading(false);
    }
  };

  const fetchAffectedPages = async (checkerId: string, severity?: string, force = false) => {
    const key = severity ? `${checkerId}-${severity}` : checkerId;
    if (!force && affectedPages[key]) {
      return; // Already loaded
    }

    setLoadingPages(prev => ({ ...prev, [key]: true, [checkerId]: true }));

    try {
      const all: AffectedPage[] = [];
      let page = 1;
      let total = Infinity;
      while (all.length < total && page <= 50) {
        const data = await getPagesByIssue<{ items?: AffectedPage[]; total?: number }>(checkerId, { severity: severity || undefined, page, perPage: 100 });
        const items: AffectedPage[] = data.items || [];
        all.push(...items);
        total = Number(data.total) || all.length;
        if (items.length === 0) break;
        page++;
      }

      setAffectedPages(prev => ({ ...prev, [key]: all, [checkerId]: all }));
    } catch (err) {
      console.error(`Failed to load pages for ${key}:`, err);
    } finally {
      setLoadingPages(prev => ({ ...prev, [key]: false, [checkerId]: false }));
    }
  };

  const toggleIssue = (issueKey: string, checkerId: string, severity?: string) => {
    if (expandedIssue === issueKey) {
      setExpandedIssue(null);
    } else {
      setExpandedIssue(issueKey);
      fetchAffectedPages(checkerId, severity);
    }
  };

  const getSeverityIcon = (severity: string) => {
    switch (severity) {
      case 'critical':
        return <AlertTriangle size={16} className="text-red-600 shrink-0" />;
      case 'warning':
        return <AlertCircle size={16} className="text-yellow-600 shrink-0" />;
      case 'info':
        return <Info size={16} className="text-brand-600 shrink-0" />;
      default:
        return <CheckCircle size={16} className="text-green-600 shrink-0" />;
    }
  };

  const getSeverityBadge = (severity: string) => {
    const styles = {
      critical: 'bg-red-100 text-red-800 border-red-200',
      warning: 'bg-yellow-100 text-yellow-800 border-yellow-200',
      info: 'bg-brand-100 text-brand-800 border-brand-200',
    };
    return styles[severity as keyof typeof styles] || 'bg-gray-100 text-gray-800 border-gray-200';
  };

  const getCategoryBadge = (pack: string) => {
    const styles: Record<string, string> = {
      seo: 'bg-brand-100 text-brand-800',
      content: 'bg-green-100 text-green-800',
      technical: 'bg-brand-100 text-brand-800',
      readability: 'bg-orange-100 text-orange-800',
      schema: 'bg-brand-100 text-brand-800',
      social: 'bg-green-100 text-green-800',
      performance: 'bg-orange-100 text-orange-800',
      aeo: 'bg-brand-100 text-brand-800',
      geo: 'bg-brand-100 text-brand-800',
      local: 'bg-green-100 text-green-800',
    };
    return styles[pack] || 'bg-gray-100 text-gray-800';
  };

  const reloadExpandedPages = () => {
    if (expandedIssue) {
      const lastDash = expandedIssue.lastIndexOf('-');
      if (lastDash !== -1) {
        const cId = expandedIssue.substring(0, lastDash);
        const sev = expandedIssue.substring(lastDash + 1);
        fetchAffectedPages(cId, sev, true);
      } else {
        fetchAffectedPages(expandedIssue, undefined, true);
      }
    }
  };

  const openAIBulkFix = async (checkerId: string, targetPages?: AffectedPage[], issueKey?: string) => {
    const pages = targetPages || (issueKey && affectedPages[issueKey]) || affectedPages[checkerId] || [];
    const aiConfig = AI_FIXABLE_CHECKERS[checkerId];

    if (!aiConfig || pages.length === 0) return;

    // Read-only builder pages (Divi/Bricks/WPBakery, or Elementor/Beaver
    // Builder inactive) are skipped BEFORE the modal ever opens for h1/
    // content fixes — a request for one of these would just come back a
    // 422 from the server. Meta/schema fixes aren't builder-gated.
    const builderSkipped = pages.filter((page) => !fixAllowedForBuilder(page.builder, aiConfig.field));
    const capabilityFiltered = pages.filter((page) => fixAllowedForBuilder(page.builder, aiConfig.field));

    const fixablePages = capabilityFiltered.filter((page) => getAiFixCapability(checkerId, page).canFix);
    if (fixablePages.length === 0) {
      if (builderSkipped.length > 0 && capabilityFiltered.length === 0) {
        setNotice({
          variant: 'info',
          title: __('This fix needs the page builder itself', 'digispot-ai'),
          message: sprintf(_x('Built with %1$s: %2$s. Change headings and text there — Digispot still applies meta, canonical, robots and schema.', '%1$s: page builder name, %2$s: list of page titles', 'digispot-ai'), builderSkipped[0].builder?.label || __('a page builder', 'digispot-ai'), builderSkipped.map((p) => p.title).join(', ')),
          autoDismissMs: 10000,
        });
        return;
      }
      const capability = getAiFixCapability(checkerId, pages[0]);
      const hint =
        getAiFixUserHint(capability) ||
        __('AI Fix is not available for this issue — edit the page manually.', 'digispot-ai');
      setNotice({
        variant: 'info',
        title: __('AI Fix not available for this issue', 'digispot-ai'),
        message: hint,
        autoDismissMs: 8000,
      });
      return;
    }

    if (builderSkipped.length > 0) {
      setNotice({
        variant: 'info',
        title: sprintf(_nx('%s page skipped', '%s pages skipped', builderSkipped.length, '%s: builder skipped count', 'digispot-ai'), builderSkipped.length),
        message: sprintf(_x('Built with %1$s: %2$s. Change headings and text there — Digispot still applies meta, canonical, robots and schema.', '%1$s: page builder name, %2$s: list of page titles', 'digispot-ai'), builderSkipped[0].builder?.label || __('a page builder', 'digispot-ai'), builderSkipped.map((p) => p.title).join(', ')),
        autoDismissMs: 10000,
      });
    }

    // Fetch SEO meta for current values + context. /pages/{id} is the audit
    // detail shape and does not carry meta_title / focus_keyword fields the
    // AI modal needs — that mismatch produced empty "Current" values and weak prompts.
    setLoadingEnrichment(true);
    try {
      const enrichedDataResults = await Promise.allSettled(
        fixablePages.map(async (page) => {
          try {
            const data = await getPageMeta<PageEnrichment>(page.post_type || 'page', page.id);
            return { id: page.id, data };
          } catch (error) {
            console.warn(`Error fetching page ${page.id}:`, error);
            return { id: page.id, data: null as PageEnrichment | null };
          }
        }),
      );

      const enrichedData: Record<number, PageEnrichment> = {};
      enrichedDataResults.forEach((result) => {
        if (result.status === 'fulfilled' && result.value.data) {
          enrichedData[result.value.id] = result.value.data;
        }
      });

      setAiBulkFixModal({
        isOpen: true,
        templateId: aiConfig.templateId,
        field: aiConfig.field,
        checkerId,
        pages: fixablePages,
        enrichedData,
      });
    } catch (error) {
      console.error('Failed to enrich page data:', error);
      setNotice({ variant: 'error', message: toUserApiMessage(error, 'ai-fix') });
    } finally {
      setLoadingEnrichment(false);
    }
  };

  const handleAIBulkApply = async (
    results: Array<{ id: number | string; value: string }>,
  ): Promise<ApplyOutcome[] | void> => {
    const actionable = results.filter((result) => {
      const page = aiBulkFixModal.pages.find((p) => p.id === Number(result.id));
      const enriched = (aiBulkFixModal.enrichedData[page?.id || 0] || {}) as PageEnrichment;
      const built = buildAiFixVariables(aiBulkFixModal.field, {
        title: page?.title || '',
        message: page?.message,
        recommendation: page?.recommendation,
        enriched,
        issueData: page?.data,
      });
      return !isNoOpSuggestion(built.currentValue, result.value);
    });

    if (actionable.length === 0) {
      setNotice({
        variant: 'warning',
        title: __('Nothing to apply', 'digispot-ai'),
        message: __('AI suggestions matched the current values. No pages were updated.', 'digispot-ai'),
        autoDismissMs: 6000,
      });
      return;
    }

    setApplyingFixes(true);
    setApplyProgress({ current: 0, total: actionable.length });

    try {
      const BATCH_SIZE = 5;
      const batches: Array<typeof actionable> = [];
      for (let i = 0; i < actionable.length; i += BATCH_SIZE) {
        batches.push(actionable.slice(i, i + BATCH_SIZE));
      }

      const allResults: ApplyOutcome[] = [];
      let processedCount = 0;
      // One change-history batch for the whole run: "Undo all" reverts it.
      const changeBatch = newChangeBatch();

      // Process each batch sequentially
      for (const batch of batches) {
        const batchResults = await Promise.allSettled(
          batch.map(async (result) => {
            try {
              const changes = buildUpdateChanges(aiBulkFixModal.field, result.value);
              const page = aiBulkFixModal.pages.find(p => p.id === Number(result.id));

              let json;
              try {
                json = await updateContent({ id: result.id, type: page?.post_type || 'page', changes, change_source: 'ai', change_batch: changeBatch });
              } catch (e) {
                // 422 = read-only builder (h1_update_unsupported) — a page
                // whose builder status changed since the list was fetched.
                // Distinct from a genuine failure (fixVerification.ts::outcomeLabel).
                if (e instanceof UpdateContentError && e.status === 422) {
                  return { id: result.id, status: 'unsupported' as const, error: e.message };
                }
                throw e;
              }
              return { id: result.id, status: 'success' as const, verification: verificationFromUpdate(json) };
            } catch (error) {
              console.error(`Failed to update page ${result.id}:`, error);
              return {
                id: result.id,
                status: 'failed' as const,
                error: error instanceof Error ? error.message : __('Unknown error', 'digispot-ai')
              };
            }
          })
        );

        // Collect results
        batchResults.forEach((result) => {
          if (result.status === 'fulfilled') {
            allResults.push(result.value);
          } else {
            allResults.push({ id: 0, status: 'failed', error: result.reason });
          }
        });

        // Update progress
        processedCount += batch.length;
        setApplyProgress({ current: processedCount, total: actionable.length });
      }

      // Count successes and failures
      const succeeded = allResults.filter(r => r.status === 'success').length;
      const failed = allResults.filter(r => r.status === 'failed').length;

      const liveSummary = verificationSummaryText(allResults.map((r) => r.verification));

      // In-plugin notice (not browser alert)
      if (failed === 0) {
        setNotice({
          variant: 'success',
          title: __('AI fixes applied', 'digispot-ai'),
          message: liveSummary
            ? sprintf(_nx('Updated %1$s page · %2$s.', 'Updated %1$s pages · %2$s.', succeeded, '%1$s: number of pages, %2$s: summary of what changed', 'digispot-ai'), succeeded, liveSummary)
            : sprintf(_nx('Updated %s page with AI suggestions.', 'Updated %s pages with AI suggestions.', succeeded, '%s: number of pages', 'digispot-ai'), succeeded),
          autoDismissMs: 5000,
        });
      } else if (succeeded === 0) {
        setAiBulkFixModal(CLOSED_BULK_FIX_MODAL);
        setNotice({
          variant: 'error',
          title: __('Could not update pages', 'digispot-ai'),
          message: __('Check your AI provider settings and connection, then try again.', 'digispot-ai'),
        });
      } else {
        setNotice({
          variant: 'warning',
          title: __('Partial success', 'digispot-ai'),
          message: sprintf(_nx('Updated %1$s page%2$s; %3$s failed.', 'Updated %1$s pages%2$s; %3$s failed.', succeeded, '%1$s: succeeded, %2$s: live summary, %3$s: failed', 'digispot-ai'), succeeded, liveSummary ? ` · ${liveSummary}` : '', failed),
          autoDismissMs: 7000,
        });
      }

      // Refresh the issues list
      fetchIssuesSummary();
      reloadExpandedPages();

      if (onRefresh && succeeded > 0) {
        onRefresh();
      }

      // Keep the modal open on its results step (live check per page).
      if (succeeded > 0) {
        return allResults.filter((r) => r.id !== 0);
      }
    } catch (error) {
      console.error('Failed to apply AI bulk fixes:', error);
      setNotice({
        variant: 'error',
        title: __('Apply failed', 'digispot-ai'),
        message: toUserApiMessage(error, 'ai-fix'),
      });
    } finally {
      setApplyingFixes(false);
      setApplyProgress({ current: 0, total: 0 });
    }
  };

  // Open the image alt-text bulk fixer: fetch all images missing alt, then
  // present them in the AI modal (one item per attachment).
  const openImageAltFix = async () => {
    setLoadingImages(true);
    try {
      const data = await getImagesWithoutAlt<{ items?: ImageWithoutAlt[] }>();
      const images: ImageWithoutAlt[] = data.items || [];

      if (images.length === 0) {
        // Common on Elementor/CDN sites: audit can flag missing alt on <img>
        // tags we cannot map to a Media Library attachment, so there is
        // nothing for AI Alt Text Fix to write.
        setNotice({
          variant: 'warning',
          title: __('Nothing for AI Alt Text Fix to update', 'digispot-ai'),
          message:
            __('No Media Library images are missing alt text. External, CDN, or builder-only images are audited but cannot be fixed here — set alt in Elementor/Media Library, or upload the image to the Media Library first.', 'digispot-ai'),
          autoDismissMs: 10000,
        });
        window.scrollTo({ top: 0, behavior: 'smooth' });
        return;
      }
      setImageAltModal({ isOpen: true, images });
    } catch (error) {
      console.error('Failed to load images without alt:', error);
      setNotice({
        variant: 'error',
        title: __('Could not load images', 'digispot-ai'),
        message: toUserApiMessage(error, 'issues'),
      });
      window.scrollTo({ top: 0, behavior: 'smooth' });
    } finally {
      setLoadingImages(false);
    }
  };

  const autoOpenedImageAlt = React.useRef(false);
  useEffect(() => {
    if (!autoOpenImageAltFix || autoOpenedImageAlt.current) return;
    autoOpenedImageAlt.current = true;
    openImageAltFix();
  }, [autoOpenImageAltFix]);

  // Apply AI-generated alt text to attachments, then re-audit affected pages.
  const handleImageAltApply = async (results: Array<{ id: number | string; value: string }>) => {
    const updates = results.map((r) => ({ attachment_id: Number(r.id), alt: r.value }));
    // Collect the pages these attachments belong to so their audits refresh.
    const postIds = Array.from(
      new Set(
        results
          .map((r) => imageAltModal.images.find((img) => img.attachment_id === Number(r.id))?.page_id)
          .filter((id): id is number => typeof id === 'number')
      )
    );

    try {
      const data = await saveImageAlts<any>(updates, postIds);

      setImageAltModal({ isOpen: false, images: [] });

      if (data.failed === 0) {
        setNotice({
          variant: 'success',
          title: __('Alt text applied', 'digispot-ai'),
          message: sprintf(_nx('Added alt text to %s image.', 'Added alt text to %s images.', data.updated, '%s: updated', 'digispot-ai'), data.updated),
          autoDismissMs: 5000,
        });
      } else {
        setNotice({
          variant: 'warning',
          title: __('Partial success', 'digispot-ai'),
          message: sprintf(_x('%1$s updated, %2$s failed.', '%1$s: updated, %2$s: failed', 'digispot-ai'), data.updated, data.failed),
          autoDismissMs: 7000,
        });
      }

      fetchIssuesSummary();
      reloadExpandedPages();
      if (onRefresh && data.updated > 0) onRefresh();
    } catch (error) {
      console.error('Failed to apply image alt text:', error);
      setNotice({
        variant: 'error',
        title: __('Apply failed', 'digispot-ai'),
        message: toUserApiMessage(error, 'ai-fix'),
      });
    }
  };

  /** Base list after applying the AI-only toggle (if active). */
  const baseIssues = useMemo(() => {
    const list = Array.isArray(issues) ? issues : [];
    return aiFilterActive ? list.filter((i) => i && isAiFixableIssue(i.checker_id)) : list;
  }, [issues, aiFilterActive]);

  const activeCategoryIssues = useMemo(() => {
    return filterCategory === 'all'
      ? baseIssues
      : baseIssues.filter((i) => i && packOfIssue(i) === filterCategory);
  }, [baseIssues, filterCategory]);

  const severityCounts = useMemo(() => {
    const list = Array.isArray(activeCategoryIssues) ? activeCategoryIssues : [];
    return {
      all: list.length,
      critical: list.filter((i) => i && i.severity === 'critical').length,
      warning: list.filter((i) => i && i.severity === 'warning').length,
      info: list.filter((i) => i && i.severity === 'info').length,
    };
  }, [activeCategoryIssues]);

  /** Every pack actually present in this list, in manifest display order. */
  const presentPacks = useMemo(() => {
    const ids = new Set<string>();
    baseIssues.forEach((i) => i && ids.add(packOfIssue(i)));
    return sortPackIds([...ids]);
  }, [baseIssues]);

  const categoryCounts = useMemo(() => {
    const counts: Record<string, number> = { all: baseIssues.length };
    presentPacks.forEach((pack) => {
      counts[pack] = baseIssues.filter((i) => i && packOfIssue(i) === pack).length;
    });
    return counts;
  }, [baseIssues, presentPacks]);

  const filteredIssues = useMemo(() => {
    return baseIssues.filter((issue) => {
      if (!issue) return false;
      const checkerName = issue.checker_name || '';
      if (searchQuery.trim() && !checkerName.toLowerCase().includes(searchQuery.toLowerCase())) return false;
      if (filterCategory !== 'all' && packOfIssue(issue) !== filterCategory) return false;
      if (filterSeverity !== 'all' && issue.severity !== filterSeverity) return false;
      return true;
    });
  }, [baseIssues, searchQuery, filterCategory, filterSeverity]);

  if (loading) {
    return (
      <div className="bg-white rounded-card border border-gray-200 shadow-card overflow-hidden p-5">
        <ListSkeleton rows={6} />
      </div>
    );
  }

  if (error) {
    return (
      <div className="bg-rose-50 border border-rose-200 rounded-xl p-4">
        <div className="flex items-center gap-3">
          <AlertTriangle className="h-5 w-5 text-rose-500 shrink-0" />
          <p className="text-xs font-semibold text-rose-800">{error}</p>
        </div>
      </div>
    );
  }

  const hasActiveFilters = searchQuery.trim() !== '' || filterSeverity !== 'all' || filterCategory !== 'all';

  return (
    <>
      <div className="space-y-3">
        {notice && (
          <AppNotice
            {...notice}
            onDismiss={() => setNotice(null)}
          />
        )}
        {/* Unified Filter Toolbar */}
        <div className="bg-white rounded-card border border-gray-200 p-3.5 shadow-card space-y-3">
          <div className="flex flex-wrap items-center justify-between gap-3">
            {/* Search Input */}
            <SearchInput
              containerClassName="flex-1 min-w-[220px] max-w-md"
              value={searchQuery}
              onChange={setSearchQuery}
              placeholder={__('Search issues by name or type...', 'digispot-ai')}
              className="border-gray-200 bg-gray-50/70 py-1.5"
              aria-label={__('Search issues', 'digispot-ai')}
            />

            {/* AI Fixes Only Toggle — only visible when rendered inside AI Fixes tab */}
            {onlyAiFixable && (
              <button
                type="button"
                onClick={() => setAiFilterActive((prev) => !prev)}
                className={`inline-flex items-center gap-2 px-3 py-1.5 rounded-lg text-xs font-semibold border transition-all duration-150 cursor-pointer ${aiFilterActive
                  ? 'bg-brand-50 text-brand-700 border-brand-300 shadow-2xs'
                  : 'bg-gray-50 text-gray-600 border-gray-200 hover:bg-gray-100'
                  }`}
                title={aiFilterActive ? __('Showing only AI-fixable issues. Click to show all issues.', 'digispot-ai') : __('Showing all issues. Click to filter to AI-fixable only.', 'digispot-ai')}
              >
                <ListFilter size={13} className={aiFilterActive ? 'text-brand-500' : 'text-gray-400'} />
                <span>{aiFilterActive ? __('AI Fixes Only', 'digispot-ai') : __('All Issues', 'digispot-ai')}</span>
                {/* Mini toggle indicator */}
                <span
                  className={`relative inline-flex h-4 w-7 shrink-0 rounded-full border-2 border-transparent transition-colors duration-200 ${aiFilterActive ? 'bg-brand-500' : 'bg-gray-300'
                    }`}
                >
                  <span
                    className={`inline-block h-3 w-3 transform rounded-full bg-white shadow-xs transition duration-200 ${aiFilterActive ? 'translate-x-3' : 'translate-x-0'
                      }`}
                  />
                </span>
              </button>
            )}

            {/* Status & Quick Clear */}
            <div className="flex items-center gap-2">
              {hasActiveFilters && (
                <button
                  type="button"
                  onClick={() => {
                    setSearchQuery('');
                    handleSeverityChange('all');
                    setFilterCategory('all');
                  }}
                  className="inline-flex items-center gap-1 text-2xs font-semibold text-brand-600 hover:text-brand-700 bg-brand-50 hover:bg-brand-100 rounded-md px-2 py-1 transition-colors"
                >
                  <X size={11} /> {__('Reset Filters', 'digispot-ai')}
                </button>
              )}
              <span className="text-xs font-medium text-gray-500 tabular-nums">
                {interpolate(sprintf(_nx('Showing <strong>%1$s</strong> of %2$s issue', 'Showing <strong>%1$s</strong> of %2$s issues', baseIssues.length, '%1$s: filtered issues count, %2$s: base issues count', 'digispot-ai'), filteredIssues.length, baseIssues.length), { strong: (c) => <strong className="text-gray-900">{c}</strong> })}
              </span>
            </div>
          </div>

          {/* Filter Pills Grid */}
          <div className="flex flex-wrap items-center justify-between gap-3 pt-2.5 border-t border-gray-100">
            {/* Pack Switcher */}
            <div className="flex flex-wrap items-center gap-1">
              <span className="text-3xs font-bold uppercase tracking-wider text-gray-400 mr-1">{__('Pack:', 'digispot-ai')}</span>
              {[
                { id: 'all', label: __('All', 'digispot-ai'), count: categoryCounts.all },
                ...presentPacks.map((pack) => ({ id: pack, label: packLabel(pack), count: categoryCounts[pack] ?? 0 })),
              ].map((cat) => (
                <button
                  key={cat.id}
                  type="button"
                  onClick={() => {
                    setFilterCategory(cat.id);
                    // If current severity is no longer present in new category, reset severity to all
                    if (filterSeverity !== 'all') {
                      const matchingInNewCat = baseIssues.filter(
                        (i) =>
                          (cat.id === 'all' || packOfIssue(i) === cat.id) &&
                          i.severity === filterSeverity
                      );
                      if (matchingInNewCat.length === 0) {
                        handleSeverityChange('all');
                      }
                    }
                  }}
                  className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-semibold transition-all ${filterCategory === cat.id
                    ? 'bg-brand-500 text-white shadow-2xs'
                    : 'bg-gray-100/80 text-gray-600 hover:bg-gray-200/80 hover:text-gray-900'
                    }`}
                >
                  {cat.label}
                  <span className={`text-3xs px-1.5 py-0.2 rounded-full tabular-nums ${filterCategory === cat.id ? 'bg-brand-700/80 text-white' : 'bg-gray-200 text-gray-600'
                    }`}>
                    {cat.count}
                  </span>
                </button>
              ))}
            </div>

            {/* Context-Aware Severity Badges */}
            <div className="flex flex-wrap items-center gap-1">
              <span className="text-3xs font-bold uppercase tracking-wider text-gray-400 mr-1">{__('Severity:', 'digispot-ai')}</span>
              {[
                { id: 'all', label: __('All', 'digispot-ai'), count: severityCounts.all, color: 'text-gray-700' },
                { id: 'critical', label: __('Critical', 'digispot-ai'), count: severityCounts.critical, color: 'text-rose-600' },
                { id: 'warning', label: __('Warning', 'digispot-ai'), count: severityCounts.warning, color: 'text-amber-600' },
                { id: 'info', label: __('Info', 'digispot-ai'), count: severityCounts.info, color: 'text-brand-600' },
              ].map((sev) => {
                const disabled = sev.count === 0 && sev.id !== 'all';
                return (
                  <button
                    key={sev.id}
                    type="button"
                    disabled={disabled}
                    onClick={() => handleSeverityChange(sev.id as any)}
                    className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-xs font-semibold transition-all ${filterSeverity === sev.id
                      ? 'bg-brand-500 text-white shadow-2xs'
                      : disabled
                        ? 'opacity-40 bg-gray-50 text-gray-400 cursor-not-allowed'
                        : 'bg-gray-100/80 text-gray-600 hover:bg-gray-200/80 hover:text-gray-900'
                      }`}
                  >
                    <span className={filterSeverity === sev.id ? 'text-white' : sev.color}>●</span>
                    {sev.label}
                    <span className={`text-3xs px-1.5 py-0.2 rounded-full tabular-nums ${filterSeverity === sev.id ? 'bg-brand-600 text-white' : 'bg-gray-200 text-gray-600'
                      }`}>
                      {sev.count}
                    </span>
                  </button>
                );
              })}
            </div>
          </div>
        </div>

        {/* Issues List Container */}
        <div className="space-y-2.5">
          {filteredIssues.length === 0 ? (
            <EmptyState
              icon={<CheckCircle size={40} />}
              title={hasActiveFilters ? __('No matching issues', 'digispot-ai') : __('No actionable issues', 'digispot-ai')}
              description={
                hasActiveFilters
                  ? __('Try adjusting your search or severity filters.', 'digispot-ai')
                  : __('All published pages are passing your critical and warning SEO checks.', 'digispot-ai')
              }
              action={
                hasActiveFilters ? (
                  <button
                    type="button"
                    onClick={() => {
                      setSearchQuery('');
                      handleSeverityChange('all');
                      setFilterCategory('all');
                    }}
                    className="inline-flex items-center rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                  >
                    {__('Clear filters', 'digispot-ai')}
                  </button>
                ) : (
                  <Link
                    to="/seo-audit"
                    className="inline-flex items-center rounded-md bg-brand-500 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-600"
                  >
                    {__('Open SEO Audit', 'digispot-ai')}
                  </Link>
                )
              }
            />
          ) : (
            filteredIssues.map((issue) => {
              const issueKey = `${issue.checker_id}-${issue.severity}`;
              const isExpanded = expandedIssue === issueKey;
              return (
                <div
                  key={issueKey}
                  id={`sitewide-issue-${issueKey}`}
                  className={`scroll-mt-24 rounded-xl border transition-all duration-150 overflow-hidden ${isExpanded
                    ? 'border-brand-400 bg-white ring-2 ring-brand-500/10 shadow-xs'
                    : 'border-gray-200/90 bg-white hover:border-brand-300 hover:shadow-2xs'
                    }`}
                >
                  <button
                    type="button"
                    onClick={() => toggleIssue(issueKey, issue.checker_id, issue.severity)}
                    className="w-full flex items-center justify-between gap-3.5 p-3.5 sm:p-4 text-left cursor-pointer group bg-white"
                  >
                    <div className="flex items-center gap-3 min-w-0 flex-1">
                      <div
                        className={`p-2.5 rounded-xl shrink-0 ${issue.severity === 'critical'
                          ? 'bg-rose-50 text-rose-600 border border-rose-100'
                          : issue.severity === 'warning'
                            ? 'bg-amber-50 text-amber-600 border border-amber-100'
                            : 'bg-brand-50 text-brand-600 border border-brand-100'
                          }`}
                      >
                        {getSeverityIcon(issue.severity || '')}
                      </div>

                      <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-2 mb-1">
                          <h3 className="text-sm font-bold text-gray-900 group-hover:text-brand-600 transition-colors truncate">
                            {issue.checker_name || issue.checker_id}
                          </h3>
                          <span
                            className={`px-2 py-0.5 text-3xs font-semibold rounded-md uppercase tracking-wide shrink-0 ${getCategoryBadge(
                              packOfIssue(issue)
                            )}`}
                          >
                            {packLabel(packOfIssue(issue))}
                          </span>
                          <span
                            className={`px-2 py-0.5 text-3xs font-bold rounded-full border shrink-0 ${getSeverityBadge(
                              issue.severity || ''
                            )}`}
                          >
                            {valueLabel(issue.severity || 'info').toLocaleUpperCase()}
                          </span>
                        </div>
                        <p className="text-xs text-gray-500 flex items-center gap-2">
                          <span>
                            {interpolate(sprintf(_nx('Impacts <b>%s page</b>', 'Impacts <b>%s pages</b>', issue.affected_pages, '%s: number of pages', 'digispot-ai'), issue.affected_pages), { b: (c) => <span className="font-semibold text-gray-800">{c}</span> })}
                          </span>
                          <span>·</span>
                          <span>
                            {__('Avg score:', 'digispot-ai')} <span className="font-semibold text-gray-800">{Math.round(Number(issue.avg_score) || 0)}/100</span>
                          </span>
                        </p>
                      </div>
                    </div>

                    {/* Subtle Accordion Toggle Pill (Not primary) */}
                    <div className="shrink-0 flex items-center gap-2">
                      <span
                        className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-medium transition-all ${isExpanded
                          ? 'bg-gray-100 hover:bg-gray-200/80 text-gray-700 border border-gray-200/90 shadow-2xs'
                          : 'bg-gray-50 text-gray-700 border border-gray-200/90 group-hover:bg-brand-50/60 group-hover:text-brand-700 group-hover:border-brand-200/80 shadow-2xs'
                          }`}
                      >
                        {isExpanded ? __('Hide Pages', 'digispot-ai') : __('View Affected Pages', 'digispot-ai')}
                        <ChevronDown
                          size={13}
                          className={`transition-transform duration-200 ${isExpanded ? 'rotate-180 text-gray-500' : 'text-gray-400 group-hover:text-brand-600'
                            }`}
                        />
                      </span>
                    </div>
                  </button>

                  {/* Expanded Content Drawer */}
                  {isExpanded && (
                    <div className="px-5 py-4 bg-gray-50/80 border-t border-gray-100">
                      {(() => {
                        const currentPages = affectedPages[issueKey] || affectedPages[issue.checker_id] || [];
                        const isLoadingCurrentPages = loadingPages[issueKey] ?? loadingPages[issue.checker_id];
                        const PAGE_CAP = 15;
                        const expanded = showAllPages.has(issueKey) || showAllPages.has(issue.checker_id);
                        const visiblePages = expanded ? currentPages : currentPages.slice(0, PAGE_CAP);
                        const hiddenCount = currentPages.length - visiblePages.length;

                        return (
                          <>
                            {/* Top Action Toolbar */}
                            <div className="flex flex-wrap items-center justify-between gap-3 mb-3.5 pb-3 border-b border-gray-200/80">
                              <div className="flex items-center gap-2.5">
                                <span className="text-xs font-bold text-gray-900">
                                  {sprintf(_x('Affected Pages (%s):', '%s: affected pages', 'digispot-ai'), currentPages.length > 0 ? currentPages.length : issue.affected_pages)}
                                </span>
                                <Link
                                  to={`/seo-audit?checker=${encodeURIComponent(issue.checker_id)}&severity=${encodeURIComponent(
                                    issue.severity
                                  )}&label=${encodeURIComponent(issue.checker_name || issue.checker_id)}`}
                                  className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-semibold text-brand-700 bg-brand-50/90 hover:bg-brand-100/90 border border-brand-200/80 shadow-2xs transition-colors"
                                >
                                  <span>{__('View in Content Table', 'digispot-ai')}</span>
                                  <ExternalLink size={11} />
                                </Link>
                              </div>

                              <div className="flex flex-wrap items-center gap-2">
                                {/* AI Bulk Fix — only when at least one loaded page is AI-resolvable */}
                                {AI_FIXABLE_CHECKERS[issue.checker_id] &&
                                  currentPages.some((p) => getAiFixCapability(issue.checker_id, p).canFix) && (
                                    <button
                                      type="button"
                                      onClick={(e) => {
                                        e.stopPropagation();
                                        openAIBulkFix(issue.checker_id, undefined, issueKey);
                                      }}
                                      disabled={loadingEnrichment}
                                      className={`inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg transition-all duration-150 font-semibold text-xs shadow-xs cursor-pointer ${loadingEnrichment
                                        ? 'bg-gray-400 cursor-not-allowed text-white'
                                        : 'bg-brand-500 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs text-white'
                                        }`}
                                    >
                                      {loadingEnrichment ? (
                                        <>
                                          <div className="animate-spin rounded-full h-3.5 w-3.5 border-2 border-white border-t-transparent"></div>
                                          {__('Loading...', 'digispot-ai')}
                                        </>
                                      ) : (
                                        <>
                                          <Wand2 size={13} />
                                          {sprintf(_x('AI Bulk Fix (%s)', '%s: filter count', 'digispot-ai'), currentPages.filter((p) =>
                                            getAiFixCapability(issue.checker_id, p).canFix
                                          ).length)}
                                        </>
                                      )}
                                    </button>
                                  )}

                                {/* Image alt-text bulk fix */}
                                {issue.checker_id === 'images' &&
                                  getAiFixCapability('images', {
                                    message: issue.checker_name,
                                    recommendation: 'alt',
                                  }).canFix && (
                                    <button
                                      type="button"
                                      onClick={(e) => {
                                        e.stopPropagation();
                                        openImageAltFix();
                                      }}
                                      disabled={loadingImages}
                                      className={`inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg transition-all duration-150 font-semibold text-xs shadow-xs cursor-pointer ${loadingImages
                                        ? 'bg-gray-400 cursor-not-allowed text-white'
                                        : 'bg-brand-500 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs text-white'
                                        }`}
                                    >
                                      {loadingImages ? (
                                        <>
                                          <div className="animate-spin rounded-full h-3.5 w-3.5 border-2 border-white border-t-transparent"></div>
                                          {__('Loading...', 'digispot-ai')}
                                        </>
                                      ) : (
                                        <>
                                          <Wand2 size={13} />
                                          {__('AI Alt Text Fix', 'digispot-ai')}
                                        </>
                                      )}
                                    </button>
                                  )}
                              </div>
                            </div>

                            {isLoadingCurrentPages ? (
                              <div className="flex justify-center py-8">
                                <div className="animate-spin rounded-full h-8 w-8 border-2 border-brand-500 border-t-transparent"></div>
                              </div>
                            ) : (
                              <div className="max-h-[380px] overflow-y-auto space-y-2 pr-1 scrollbar-thin">
                                {visiblePages.map((page) => (
                                  <div
                                    key={page.id}
                                    className="bg-white rounded-xl border border-gray-200/90 p-3.5 hover:border-brand-300 shadow-2xs transition-colors"
                                  >
                                    <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
                                      <div className="flex-1 min-w-0">
                                        <div className="flex flex-wrap items-center gap-2 mb-1.5">
                                          <Link
                                            to={`/seo-audit/${page.id}`}
                                            className="text-xs font-bold text-gray-900 hover:text-brand-600 truncate"
                                          >
                                            {page.title}
                                          </Link>
                                          <span className="px-1.5 py-0.2 text-3xs font-semibold rounded uppercase bg-gray-100 text-gray-600">
                                            {page.post_type}
                                          </span>
                                          <span
                                            className={`px-2 py-0.2 text-3xs font-bold rounded-md tabular-nums ${page.overall_score >= 80
                                              ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                                              : page.overall_score >= 60
                                                ? 'bg-brand-50 text-brand-700 border border-brand-200'
                                                : 'bg-rose-50 text-rose-700 border border-rose-200'
                                              }`}
                                          >
                                            {page.overall_score}/100
                                          </span>
                                        </div>
                                        <p className="text-xs text-gray-600 mb-1.5">{page.message}</p>
                                        {page.recommendation && (
                                          <p className="text-2xs text-brand-900 bg-brand-50/80 rounded-md px-2.5 py-1.5 border border-brand-100">
                                            <span className="font-bold text-brand-700">{__('Recommended Fix:', 'digispot-ai')}</span>{' '}
                                            {page.recommendation}
                                          </p>
                                        )}
                                        {issue.checker_id === 'meta_title' && needsTitleRewrite(page.data) && (
                                          <TitleRewriteAction
                                            postIds={visiblePages.filter((p) => needsTitleRewrite(p.data)).map((p) => p.id)}
                                            onDone={() => {
                                              fetchIssuesSummary();
                                              reloadExpandedPages();
                                            }}
                                          />
                                        )}
                                      </div>
                                      <div className="shrink-0 flex flex-wrap items-center gap-1.5">
                                        {AI_FIXABLE_CHECKERS[issue.checker_id] &&
                                          getAiFixCapability(issue.checker_id, page).canFix && (
                                            <button
                                              type="button"
                                              onClick={() => openAIBulkFix(issue.checker_id, [page], issueKey)}
                                              disabled={loadingEnrichment}
                                              className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-white bg-brand-500 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs rounded-lg transition-all duration-150 shadow-2xs cursor-pointer disabled:opacity-60"
                                            >
                                              <Wand2 size={12} className="text-white" />
                                              {__('AI Fix', 'digispot-ai')}
                                            </button>
                                          )}
                                        {AI_FIXABLE_CHECKERS[issue.checker_id] &&
                                          !getAiFixCapability(issue.checker_id, page).canFix && (
                                            <span
                                              className="max-w-[11rem] text-3xs leading-snug text-amber-800 bg-amber-50 border border-amber-200 rounded-md px-2 py-1"
                                              title={getAiFixUserHint(getAiFixCapability(issue.checker_id, page))}
                                            >
                                              {__('Requires manual review', 'digispot-ai')}
                                            </span>
                                          )}
                                        {META_EDITABLE_CHECKERS.has(issue.checker_id) && (
                                          <button
                                            type="button"
                                            onClick={() =>
                                              setQuickEditPost({ id: page.id, title: page.title, url: page.url })
                                            }
                                            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-brand-700 bg-white hover:bg-brand-50 rounded-lg transition-colors border border-brand-300 shadow-2xs cursor-pointer"
                                          >
                                            <Edit size={12} />
                                            {__('Edit Meta', 'digispot-ai')}
                                          </button>
                                        )}
                                        {page.edit_url && (
                                          <a
                                            href={page.edit_url}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="inline-flex items-center gap-1.5 px-2.5 py-1.5 text-xs font-medium text-gray-700 bg-white hover:bg-gray-50 rounded-lg transition-colors border border-gray-300 shadow-2xs"
                                            title={__('Open in WordPress Page Editor', 'digispot-ai')}
                                          >
                                            <Edit size={11} className="text-gray-500" />
                                            <span>{__('Edit Page', 'digispot-ai')}</span>
                                          </a>
                                        )}
                                        <a
                                          href={page.url}
                                          target="_blank"
                                          rel="noopener noreferrer"
                                          className="p-1.5 text-gray-400 hover:text-gray-700 hover:bg-gray-100 rounded-lg transition-colors"
                                          title={__('View Live Page', 'digispot-ai')}
                                        >
                                          <ExternalLink size={13} />
                                        </a>
                                      </div>
                                    </div>
                                  </div>
                                ))}
                                {currentPages.length > PAGE_CAP && (
                                  <button
                                    type="button"
                                    onClick={() =>
                                      setShowAllPages((prev) => {
                                        const next = new Set(prev);
                                        const toggleKey = issueKey;
                                        if (next.has(toggleKey)) next.delete(toggleKey);
                                        else next.add(toggleKey);
                                        return next;
                                      })
                                    }
                                    className="w-full mt-1.5 px-3 py-1.5 text-xs font-semibold text-brand-600 hover:text-brand-700 hover:bg-brand-50/80 rounded-lg transition-colors border border-brand-200/80"
                                  >
                                    {expanded
                                      ? __('Show Less', 'digispot-ai')
                                      : sprintf(_x('Show All (%1$s pages · %2$s more)', '%1$s: current pages count, %2$s: hidden count', 'digispot-ai'), currentPages.length, hiddenCount)}
                                  </button>
                                )}
                              </div>
                            )}
                          </>
                        );
                      })()}
                    </div>
                  )}
                </div>
              );
            })
          )}
        </div>
      </div>

      {/* Quick Edit Modal */}
      {quickEditPost && (
        <QuickEditSEO
          postId={quickEditPost.id}
          postTitle={quickEditPost.title}
          postUrl={quickEditPost.url}
          onClose={() => setQuickEditPost(null)}
          onSave={() => {
            fetchIssuesSummary();
            reloadExpandedPages();
            if (onRefresh) onRefresh();
            setQuickEditPost(null);
          }}
        />
      )}

      {/* AI Bulk Fix Modal */}
      {aiBulkFixModal.isOpen && (
        <AIActionModal
          isOpen={aiBulkFixModal.isOpen}
          onClose={() => {
            if (!applyingFixes) {
              setAiBulkFixModal(CLOSED_BULK_FIX_MODAL);
            }
          }}
          templateId={aiBulkFixModal.templateId}
          items={aiBulkFixModal.pages.map((page): AIActionItem => {
            const enriched = (aiBulkFixModal.enrichedData[page.id] || {}) as PageEnrichment;
            const siblingTitles = aiBulkFixModal.pages.map((p) => p.title);
            const capability = getAiFixCapability(aiBulkFixModal.checkerId || '', page);
            const built = buildAiFixVariables(aiBulkFixModal.field, {
              title: page.title,
              url: page.url,
              message: page.message,
              recommendation: page.recommendation,
              enriched,
              issueData: page.data,
              reasonCode: capability.canFix ? capability.reasonCode : page.message,
              siblingTitles,
            });

            return {
              id: page.id,
              title: page.title,
              currentValue: built.currentValue,
              variables: built.variables,
            };
          })}
          onApply={handleAIBulkApply}
        />
      )}

      {/* Image alt-text AI modal (items keyed by attachment) */}
      {imageAltModal.isOpen && (
        <AIActionModal
          isOpen={imageAltModal.isOpen}
          onClose={() => setImageAltModal({ isOpen: false, images: [] })}
          templateId="alt-text"
          title={__('AI Alt Text', 'digispot-ai')}
          description={sprintf(_nx('Generate alt text for %s image', 'Generate alt text for %s images', imageAltModal.images.length, '%s: images count', 'digispot-ai'), imageAltModal.images.length)}
          items={imageAltModal.images.map((img): AIActionItem => ({
            id: img.attachment_id,
            title: img.filename,
            currentValue: img.current_alt || '(no alt text)',
            variables: {
              filename: img.filename,
              pageTitle: img.page_title,
              title: img.page_title,
              focusKeyword: img.focus_keyword || '(not set)',
              // Nearby caption/heading when available — do not reuse page title as imageContext.
              imageContext: (img as { caption?: string; nearby_heading?: string }).caption
                || (img as { nearby_heading?: string }).nearby_heading
                || '',
              nearbyHeading: (img as { nearby_heading?: string }).nearby_heading
                || (img as { caption?: string }).caption
                || '',
              currentValue: img.current_alt || '(no alt text)',
              issueReason: 'missing_alt_text',
            },
          }))}
          onApply={handleImageAltApply}
        />
      )}

      {/* Progress Indicator Overlay */}
      {applyingFixes && (
        <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
          <div className="bg-white rounded-card border border-gray-200 shadow-card hover:shadow-md transition-all duration-200 p-6 max-w-sm w-full mx-4">
            <div className="text-center">
              <div className="animate-spin rounded-full h-12 w-12 border-4 border-brand-500 border-t-transparent mx-auto mb-4"></div>
              <h3 className="text-base font-semibold text-gray-900 mb-2">{__('Applying AI Fixes...', 'digispot-ai')}</h3>
              <p className="text-sm text-gray-600 mb-4">
                {sprintf(_x('Processing %1$s of %2$s pages', '%1$s: current, %2$s: total', 'digispot-ai'), applyProgress.current, applyProgress.total)}
              </p>
              <div className="w-full bg-gray-200 rounded-full h-2">
                <div
                  className="bg-brand-500 h-2 rounded-full transition-all duration-300"
                  style={{ width: `${(applyProgress.current / applyProgress.total) * 100}%` }}
                ></div>
              </div>
              <p className="text-xs text-gray-500 mt-2">{__('Please don\'t close this window', 'digispot-ai')}</p>
            </div>
          </div>
        </div>
      )}
    </>
  );
};

export default SiteWideIssuesList;
