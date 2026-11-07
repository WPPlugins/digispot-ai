import React, { useState, useEffect, useMemo } from 'react';
import { Link } from 'react-router-dom';
import {
  ChevronDown,
  AlertCircle,
  CheckCircle,
  ExternalLink,
  AlertTriangle,
  MousePointerClick,
  Eye,
  TrendingUp,
  Target,
  FileSearch,
  Clock,
  Edit,
  ArrowRight,
} from 'lucide-react';
import { EmptyState } from './ui/empty-state';
import { TableSkeleton } from './ui/skeleton';
import { useGoogleConnectionStatus } from '../hooks/useGoogleConnectionStatus';
import QuickEditSEO from './QuickEditSEO';
import { TopKeywordCell } from './keywords/TopKeywordCell';
import type { PageDemandRow } from '../api/keywordPulseApi';
import { alignClass, useAddonColumns } from '../sdk/AddonColumns';
import { __, _x, sprintf } from '@wordpress/i18n';
import { interpolate, valueLabel } from '../lib/i18n';

interface SeoPage {
  post_id: number;
  post_title: string;
  post_type: string;
  post_status: string;
  overall_score: number;
  // A category with zero results (every checker in a disabled pack) is
  // stored NULL — "not measured", not a scored 0. See lib/audit-packs.ts.
  meta_score: number | null;
  content_score: number | null;
  technical_score: number | null;
  readability_score: number | null;
  pack_score?: number | null;
  grade: string;
  total_issues: number;
  critical_issues: number;
  warning_issues: number;
  info_issues: number;
  last_analyzed: string;
  gsc_clicks?: number;
  gsc_impressions?: number;
  gsc_ctr?: number;
  post_url?: string | false;
}

type SortField = 'title' | 'score' | 'issues' | 'clicks' | 'impressions' | 'ctr' | 'pack_score' | 'demand';
type HeaderSortField = Exclude<SortField, 'pack_score'>;

interface SeoPagesListProps {
  pages: SeoPage[];
  loading: boolean;
  onRefresh: () => void;
  hasFilters?: boolean;
  onClearFilters?: () => void;
  onRunAudit?: () => void;
  runningAudit?: boolean;
  /** Label of the pack the list is currently sorted/filtered by, if any. */
  activePack?: string;
  /** Pages matching the current filters across all result pages (for the count line). */
  total?: number;
  /** Stored search demand per post id; the Top keyword column shows only when provided. */
  demand?: Record<number, PageDemandRow> | null;
}

const SeoPagesList: React.FC<SeoPagesListProps> = ({
  pages,
  loading,
  onRefresh,
  hasFilters = false,
  onClearFilters,
  onRunAudit,
  runningAudit = false,
  activePack,
  total,
  demand = null,
}) => {
  const { status: googleStatus } = useGoogleConnectionStatus();
  const showGscMetrics = !!googleStatus.gsc;
  const [sortField, setSortField] = useState<SortField>('score');
  const [sortDirection, setSortDirection] = useState<'asc' | 'desc'>('asc');
  const [expandedRows, setExpandedRows] = useState<Set<number>>(new Set());
  const [quickEditPost, setQuickEditPost] = useState<SeoPage | null>(null);
  // What an add-on adds per page (Digispot AI Pro: Google rank and AI answers), keyed by post_id.
  const addonRows = useMemo(() => pages as unknown as Array<Record<string, unknown>>, [pages]);
  const addon = useAddonColumns('seo-audit.pages', addonRows);

  // A pack filter already asks the server to sort by that pack's score
  // (worst first) -- follow it here instead of re-sorting by overall_score,
  // or the server's ordering would never reach the user.
  useEffect(() => {
    setSortField(activePack ? 'pack_score' : 'score');
    setSortDirection('asc');
  }, [activePack]);

  const toggleRow = (postId: number) => {
    const newExpanded = new Set(expandedRows);
    if (newExpanded.has(postId)) {
      newExpanded.delete(postId);
    } else {
      newExpanded.add(postId);
    }
    setExpandedRows(newExpanded);
  };

  const handleSort = (field: HeaderSortField) => {
    if (field === sortField) {
      setSortDirection(sortDirection === 'asc' ? 'desc' : 'asc');
    } else {
      setSortField(field);
      setSortDirection(field === 'score' ? 'asc' : 'desc');
    }
  };

  const formatNumber = (num: number | undefined) => {
    if (num === undefined || num === null) return '-';
    return num.toLocaleString();
  };

  // Search runs server-side (SeoAudit); this only orders the current page.
  const sortedPages = [...pages].sort((a, b) => {
    if (sortField === 'title') {
      return sortDirection === 'asc'
        ? a.post_title.localeCompare(b.post_title)
        : b.post_title.localeCompare(a.post_title);
    } else if (sortField === 'score') {
      return sortDirection === 'asc'
        ? a.overall_score - b.overall_score
        : b.overall_score - a.overall_score;
    } else if (sortField === 'issues') {
      return sortDirection === 'asc'
        ? a.total_issues - b.total_issues
        : b.total_issues - a.total_issues;
    } else if (sortField === 'clicks') {
      const aClicks = a.gsc_clicks || 0;
      const bClicks = b.gsc_clicks || 0;
      return sortDirection === 'asc' ? aClicks - bClicks : bClicks - aClicks;
    } else if (sortField === 'impressions') {
      const aImpressions = a.gsc_impressions || 0;
      const bImpressions = b.gsc_impressions || 0;
      return sortDirection === 'asc' ? aImpressions - bImpressions : bImpressions - aImpressions;
    } else if (sortField === 'ctr') {
      const aCtr = a.gsc_ctr || 0;
      const bCtr = b.gsc_ctr || 0;
      return sortDirection === 'asc' ? aCtr - bCtr : bCtr - aCtr;
    } else if (sortField === 'pack_score') {
      // Not yet re-audited under the pack model (null) sorts last regardless of direction.
      if (a.pack_score == null && b.pack_score == null) return 0;
      if (a.pack_score == null) return 1;
      if (b.pack_score == null) return -1;
      return sortDirection === 'asc' ? a.pack_score - b.pack_score : b.pack_score - a.pack_score;
    } else if (sortField === 'demand') {
      const va = demand?.[a.post_id]?.top_volume ?? -1;
      const vb = demand?.[b.post_id]?.top_volume ?? -1;
      return sortDirection === 'asc' ? va - vb : vb - va;
    }
    return 0;
  });

  const sortAria = (
    field: HeaderSortField,
  ): 'none' | 'ascending' | 'descending' => {
    if (sortField !== field) return 'none';
    return sortDirection === 'asc' ? 'ascending' : 'descending';
  };

  const SortableHeader = ({
    field,
    label,
    align = 'left',
    children,
  }: {
    field: HeaderSortField;
    label: string;
    align?: 'left' | 'right';
    children?: React.ReactNode;
  }) => (
    <th
      scope="col"
      aria-sort={sortAria(field)}
      className="px-4 py-3 text-2xs font-semibold text-gray-500"
    >
      <button
        type="button"
        onClick={() => handleSort(field)}
        className={`flex w-full items-center gap-1 hover:text-gray-900 transition-colors ${
          align === 'right' ? 'justify-end' : 'justify-start'
        }`}
        aria-label={sprintf(_x('Sort by %s', '%s: label', 'digispot-ai'), label)}
      >
        {children ?? label}
        {sortField === field && <span aria-hidden>{sortDirection === 'asc' ? '↑' : '↓'}</span>}
      </button>
    </th>
  );

  const getScoreColor = (score: number) => {
    if (score >= 80) return 'text-emerald-700 bg-emerald-50 border-emerald-200';
    if (score >= 60) return 'text-amber-700 bg-amber-50 border-amber-200';
    if (score >= 40) return 'text-orange-700 bg-orange-50 border-orange-200';
    return 'text-rose-700 bg-rose-50 border-rose-200';
  };

  const isPageAnalyzed = (page: SeoPage) =>
    !!page.last_analyzed && page.last_analyzed !== '0000-00-00 00:00:00';

  const getGradeDisplay = (grade: string) => {
    const gradeMap: Record<string, { label: string; color: string }> = {
      excellent: { label: __('Excellent', 'digispot-ai'), color: 'bg-emerald-50 text-emerald-700 border-emerald-200' },
      good: { label: __('Good', 'digispot-ai'), color: 'bg-blue-50 text-blue-700 border-blue-200' },
      needs_improvement: { label: __('Needs work', 'digispot-ai'), color: 'bg-amber-50 text-amber-700 border-amber-200' },
      average: { label: __('Needs work', 'digispot-ai'), color: 'bg-amber-50 text-amber-700 border-amber-200' },
      poor: { label: __('Poor', 'digispot-ai'), color: 'bg-rose-50 text-rose-700 border-rose-200' },
      critical: { label: __('Poor', 'digispot-ai'), color: 'bg-rose-50 text-rose-700 border-rose-200' },
    };
    return gradeMap[grade] || { label: grade, color: 'bg-gray-100 text-gray-700 border-gray-200' };
  };

  const getScoreProgressColor = (score: number) => {
    if (score >= 80) return 'bg-emerald-500';
    if (score >= 60) return 'bg-amber-500';
    if (score >= 40) return 'bg-orange-500';
    return 'bg-rose-500';
  };

  // A NULL category score (every checker in a disabled pack) is "not
  // measured", not a scored 0 — shown as a plain "Not tracked" label with
  // no colour and no filled bar, never a red 0% bar.
  const renderCategoryScore = (label: string, score: number | null) => (
    <div className="bg-white rounded-lg p-3 border border-gray-200 shadow-xs">
      <div className="flex items-center justify-between mb-1.5">
        <span className="text-2xs font-medium text-gray-500">{label}</span>
        {score === null ? (
          <span className="text-2xs font-medium text-gray-400">{__('Not tracked', 'digispot-ai')}</span>
        ) : (
          <span className={`text-xs font-bold ${getScoreColor(score).split(' ')[0]}`}>{score}%</span>
        )}
      </div>
      <div className="w-full bg-gray-100 rounded-full h-1.5 overflow-hidden">
        {score !== null && (
          <div className={`h-1.5 rounded-full ${getScoreProgressColor(score)}`} style={{ width: `${score}%` }}></div>
        )}
      </div>
    </div>
  );

  if (loading) {
    return <TableSkeleton rows={8} showSearch columns={6} />;
  }

  if (pages.length === 0) {
    return (
      <div className="bg-white rounded-card border border-gray-200 shadow-card overflow-hidden">
        <EmptyState
          icon={hasFilters ? <FileSearch size={40} /> : <Target size={40} />}
          title={hasFilters ? __('No pages match your filters', 'digispot-ai') : __('No SEO data yet', 'digispot-ai')}
          description={
            hasFilters
              ? __('Try a different grade or post type, or clear filters to see all analyzed pages.', 'digispot-ai')
              : __('Run a site audit to analyze your published posts and pages. Scores and issues will appear here as the queue completes.', 'digispot-ai')
          }
          action={
            hasFilters && onClearFilters ? (
              <button
                type="button"
                onClick={onClearFilters}
                className="inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50 transition-colors shadow-xs"
              >
                {__('Clear filters', 'digispot-ai')}
              </button>
            ) : onRunAudit ? (
              <button
                type="button"
                onClick={onRunAudit}
                disabled={runningAudit}
                className="inline-flex items-center gap-1.5 rounded-lg bg-blue-600 px-4 py-2 text-xs font-semibold text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 shadow-xs disabled:cursor-not-allowed disabled:opacity-60 cursor-pointer"
              >
                <Target size={15} className={runningAudit ? 'animate-spin' : ''} />
                {runningAudit ? __('Starting audit…', 'digispot-ai') : __('Run site audit', 'digispot-ai')}
              </button>
            ) : (
              <button
                type="button"
                onClick={onRefresh}
                className="inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50 transition-colors shadow-xs"
              >
                {__('Refresh', 'digispot-ai')}
              </button>
            )
          }
        />
      </div>
    );
  }

  return (
    <div className="bg-white rounded-card border border-gray-200 shadow-card overflow-hidden">
      <div className="px-4 py-2 border-b border-gray-200 bg-gray-50/60 text-2xs text-gray-500 font-medium">
        {interpolate(sprintf(_x('Showing <strong>%1$s</strong> of %2$s pages', '%1$s: sorted pages count, %2$s: total', 'digispot-ai'), sortedPages.length, total ?? pages.length), { strong: (c) => <strong className="text-gray-900 font-bold">{c}</strong> })}
      </div>

      {!showGscMetrics && (
        <div className="text-2xs text-gray-500 px-4 py-2 border-b border-gray-100 bg-blue-50/40 flex items-center justify-between">
          <span>{__('Search clicks and impressions appear here after connecting Google Search Console.', 'digispot-ai')}</span>
          <Link to="/performance" className="text-blue-600 hover:text-blue-800 font-semibold ml-2">
            {__('Connect GSC →', 'digispot-ai')}
          </Link>
        </div>
      )}

      {/* Table */}
      <div className="overflow-x-auto">
        {addon.loaders}
        <table className="min-w-full divide-y divide-gray-200">
          <caption className="sr-only">{__('SEO audit results by page', 'digispot-ai')}</caption>
          <thead className="bg-gray-50/80">
            <tr>
              <SortableHeader field="title" label={__('Page / Title', 'digispot-ai')} />
              {demand && (
                <SortableHeader field="demand" label={__('top keyword', 'digispot-ai')}>
                  <span title={__('The page\'s main searched phrase: monthly searches and CPC (USD)', 'digispot-ai')}>{__('Top keyword', 'digispot-ai')}</span>
                </SortableHeader>
              )}
              <SortableHeader field="score" label={__('SEO Score', 'digispot-ai')} />
              <SortableHeader field="issues" label={__('Issues', 'digispot-ai')} />
              {showGscMetrics && (
                <>
                  <SortableHeader field="clicks" label="clicks" align="right">
                    <MousePointerClick size={12} className="mr-1" aria-hidden />
                    {__('Clicks (30d)', 'digispot-ai')}
                  </SortableHeader>
                  <SortableHeader field="impressions" label="impressions" align="right">
                    <Eye size={12} className="mr-1" aria-hidden />
                    {__('Impressions', 'digispot-ai')}
                  </SortableHeader>
                  <SortableHeader field="ctr" label={__('CTR', 'digispot-ai')} align="right">
                    <TrendingUp size={12} className="mr-1" aria-hidden />
                    {__('CTR', 'digispot-ai')}
                  </SortableHeader>
                </>
              )}
              {addon.columns.map((c) => (
                <th key={c.id} scope="col" className={`whitespace-nowrap px-4 py-3 text-2xs font-semibold text-gray-500 ${alignClass(c.align)}`}>
                  <span title={c.title} className={c.title ? 'cursor-help underline decoration-dotted decoration-gray-300 underline-offset-4' : undefined}>{c.label}</span>
                </th>
              ))}
              <th scope="col" className="sticky right-0 bg-gray-50 px-4 py-3 text-right text-2xs font-semibold text-gray-500 shadow-[-8px_0_8px_-8px_rgba(0,0,0,0.12)]">
                {__('Actions', 'digispot-ai')}
              </th>
            </tr>
          </thead>
          <tbody className="bg-white divide-y divide-gray-100">
            {sortedPages.map((page) => {
              const gradeDisplay = getGradeDisplay(page.grade);
              const isExpanded = expandedRows.has(page.post_id);
              const overallScore = Number(page.overall_score) || 0;
              const criticalIssues = Number(page.critical_issues) || 0;
              const warningIssues = Number(page.warning_issues) || 0;
              const totalIssues = Number(page.total_issues) || 0;
              const analyzed = isPageAnalyzed(page);

              return (
                <React.Fragment key={page.post_id}>
                  {/* Main Row */}
                  <tr className="hover:bg-blue-50/20 transition-colors group">
                    <td className="px-4 py-3.5">
                      <div className="min-w-0">
                        <Link
                          to={`/seo-audit/${page.post_id}`}
                          className="text-xs font-semibold text-gray-900 group-hover:text-blue-600 transition-colors block truncate max-w-md"
                          title={page.post_title}
                        >
                          {page.post_title || __('(No title)', 'digispot-ai')}
                        </Link>
                        {page.post_url && (
                          <a
                            href={page.post_url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="mt-0.5 flex items-center gap-0.5 text-2xs text-gray-400 hover:text-blue-600 truncate max-w-md"
                            title={page.post_url}
                          >
                            <span className="truncate">{page.post_url.replace(/^https?:\/\//i, '')}</span>
                            <ExternalLink size={10} className="shrink-0" aria-hidden />
                          </a>
                        )}
                        <div className="flex items-center gap-2 mt-0.5 text-2xs text-gray-400">
                          <span className="capitalize font-medium text-gray-500">{valueLabel(page.post_type)}</span>
                          <span>•</span>
                          <span className="capitalize">{valueLabel(page.post_status)}</span>
                        </div>
                      </div>
                    </td>

                    {demand && (
                      <td className="px-4 py-3.5 max-w-[16rem] text-xs">
                        <TopKeywordCell row={demand[page.post_id]} />
                      </td>
                    )}

                    <td className="px-4 py-3.5 whitespace-nowrap">
                      {analyzed ? (
                        <div className="flex flex-col items-start gap-1">
                        <div className="flex items-center gap-1.5">
                          <div
                            className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-bold border tabular-nums ${getScoreColor(
                              overallScore,
                            )}`}
                          >
                            {overallScore}/100
                          </div>
                          {activePack && (page.pack_score === null || page.pack_score === undefined ? (
                            <span className="text-3xs text-gray-400" title={sprintf(_x('Not yet re-audited under %s', '%s: active pack', 'digispot-ai'), activePack)}>
                              {activePack}: —
                            </span>
                          ) : (
                            <span
                              className={`inline-flex items-center px-1.5 py-0.5 rounded text-3xs font-semibold border tabular-nums ${getScoreColor(
                                page.pack_score,
                              )}`}
                              title={sprintf(_x('%s score', '%s: active pack', 'digispot-ai'), activePack)}
                            >
                              {activePack}: {page.pack_score}
                            </span>
                          ))}
                        </div>
                        <span className={`inline-flex px-2 py-0.5 text-2xs font-semibold rounded-full border ${gradeDisplay.color}`}>
                          {gradeDisplay.label}
                        </span>
                        </div>
                      ) : (
                        <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-600">
                          <Clock size={11} />
                          {__('Pending', 'digispot-ai')}
                        </span>
                      )}
                    </td>

                    <td className="px-4 py-3.5 whitespace-nowrap">
                      <div className="flex items-center gap-1.5 text-xs">
                        {criticalIssues > 0 && (
                          <span className="inline-flex items-center gap-1 px-2 py-0.5 bg-rose-50 border border-rose-200 text-rose-700 rounded text-2xs font-semibold">
                            <AlertTriangle size={11} />
                            {criticalIssues}
                          </span>
                        )}
                        {warningIssues > 0 && (
                          <span className="inline-flex items-center gap-1 px-2 py-0.5 bg-amber-50 border border-amber-200 text-amber-700 rounded text-2xs font-semibold">
                            <AlertCircle size={11} />
                            {warningIssues}
                          </span>
                        )}
                        {totalIssues === 0 && (
                          <span className="inline-flex items-center gap-1 px-2 py-0.5 bg-emerald-50 border border-emerald-200 text-emerald-700 rounded text-2xs font-semibold">
                            <CheckCircle size={11} />
                            {__('Passed', 'digispot-ai')}
                          </span>
                        )}
                      </div>
                    </td>

                    {showGscMetrics && (
                      <>
                        <td className="px-4 py-3.5 text-right whitespace-nowrap">
                          <span className="text-xs font-medium text-gray-900 tabular-nums">
                            {formatNumber(page.gsc_clicks)}
                          </span>
                        </td>
                        <td className="px-4 py-3.5 text-right whitespace-nowrap">
                          <span className="text-xs font-medium text-gray-900 tabular-nums">
                            {formatNumber(page.gsc_impressions)}
                          </span>
                        </td>
                        <td className="px-4 py-3.5 text-right whitespace-nowrap">
                          <span className="text-xs font-medium text-gray-900 tabular-nums">
                            {page.gsc_ctr !== undefined && page.gsc_ctr !== null
                              ? `${(page.gsc_ctr * 100).toFixed(1)}%`
                              : '-'}
                          </span>
                        </td>
                      </>
                    )}

                    {addon.columns.map((c) => (
                      <td key={c.id} className={`px-4 py-3.5 text-xs ${alignClass(c.align)}`}>
                        {addon.cell(c, page as unknown as Record<string, unknown>)}
                      </td>
                    ))}

                    <td className="sticky right-0 bg-white px-4 py-3.5 text-right whitespace-nowrap shadow-[-8px_0_8px_-8px_rgba(0,0,0,0.12)]">
                      <div className="inline-flex items-center gap-1.5">
                        <button
                          type="button"
                          onClick={() => setQuickEditPost(page)}
                          className="p-1.5 text-gray-600 bg-gray-50 border border-gray-200 hover:bg-gray-100 rounded transition-colors shadow-xs"
                          title={__('Quick edit the SEO title, meta description and focus keyword', 'digispot-ai')}
                          aria-label={__('Quick edit SEO title and description', 'digispot-ai')}
                        >
                          <Edit size={12} />
                        </button>
                        <Link
                          to={`/seo-audit/${page.post_id}`}
                          className="inline-flex items-center gap-1 px-2.5 py-1 text-2xs font-semibold text-blue-700 bg-blue-50 border border-blue-200 hover:bg-blue-100 rounded transition-colors shadow-xs"
                        >
                          {__('Audit Report', 'digispot-ai')} <ArrowRight size={11} />
                        </Link>
                        <button
                          type="button"
                          onClick={() => toggleRow(page.post_id)}
                          className="p-1 text-gray-400 hover:text-gray-700 hover:bg-gray-100 rounded transition-colors"
                          title={isExpanded ? __('Collapse breakdown', 'digispot-ai') : __('Expand breakdown', 'digispot-ai')}
                        >
                          <ChevronDown
                            size={14}
                            className={`transition-transform duration-200 ${isExpanded ? 'rotate-180' : ''}`}
                          />
                        </button>
                      </div>
                    </td>
                  </tr>

                  {/* Expanded Row: Category Breakdown */}
                  {isExpanded && (
                    <tr className="bg-gray-50/70 border-b border-gray-100">
                      <td colSpan={(showGscMetrics ? 7 : 4) + (demand ? 1 : 0) + addon.columns.length} className="px-6 py-4">
                        <div className="space-y-3">
                          <div className="flex items-center justify-between">
                            <h4 className="text-xs font-bold text-gray-700 uppercase tracking-wide">
                              {__('Category Score Breakdown', 'digispot-ai')}
                            </h4>
                            <span className="text-2xs text-gray-400">
                              {sprintf(_x('Last crawled: %s', '%s: to locale date string', 'digispot-ai'), page.last_analyzed ? new Date(page.last_analyzed).toLocaleDateString() : __('Never', 'digispot-ai'))}
                            </span>
                          </div>

                          <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
                            {renderCategoryScore(__('Meta & Social', 'digispot-ai'), page.meta_score)}
                            {renderCategoryScore(__('Content Quality', 'digispot-ai'), page.content_score)}
                            {renderCategoryScore(__('Technical SEO', 'digispot-ai'), page.technical_score)}
                            {renderCategoryScore('Readability', page.readability_score)}
                          </div>
                        </div>
                      </td>
                    </tr>
                  )}
                </React.Fragment>
              );
            })}
          </tbody>
        </table>
      </div>

      {/* Quick Edit Modal */}
      {quickEditPost && (
        <QuickEditSEO
          postId={quickEditPost.post_id}
          postTitle={quickEditPost.post_title}
          postUrl={quickEditPost.post_url || ''}
          onClose={() => setQuickEditPost(null)}
          onSave={() => {
            setQuickEditPost(null);
            onRefresh();
          }}
        />
      )}
    </div>
  );
};

export default SeoPagesList;
