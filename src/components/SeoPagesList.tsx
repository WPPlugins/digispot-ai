import React, { useState } from 'react';
import { Link } from 'react-router-dom';
import {
  ChevronRight,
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
  Sparkles,
} from 'lucide-react';
import { EmptyState } from './ui/empty-state';
import { SearchInput } from './ui/search-input';
import { TableSkeleton } from './ui/skeleton';
import { useGoogleConnectionStatus } from '../hooks/useGoogleConnectionStatus';
import QuickEditSEO from './QuickEditSEO';

interface SeoPage {
  post_id: number;
  post_title: string;
  post_type: string;
  post_status: string;
  overall_score: number;
  meta_score: number;
  content_score: number;
  technical_score: number;
  readability_score: number;
  grade: string;
  total_issues: number;
  critical_issues: number;
  warning_issues: number;
  info_issues: number;
  last_analyzed: string;
  gsc_clicks?: number;
  gsc_impressions?: number;
  gsc_ctr?: number;
}

interface SeoPagesListProps {
  pages: SeoPage[];
  loading: boolean;
  onRefresh: () => void;
  hasFilters?: boolean;
  onClearFilters?: () => void;
  onRunAudit?: () => void;
  runningAudit?: boolean;
}

const SeoPagesList: React.FC<SeoPagesListProps> = ({
  pages,
  loading,
  onRefresh,
  hasFilters = false,
  onClearFilters,
  onRunAudit,
  runningAudit = false,
}) => {
  const { status: googleStatus } = useGoogleConnectionStatus();
  const showGscMetrics = !!googleStatus.gsc;
  const [searchTerm, setSearchTerm] = useState('');
  const [sortField, setSortField] = useState<'title' | 'score' | 'issues' | 'clicks' | 'impressions' | 'ctr'>('score');
  const [sortDirection, setSortDirection] = useState<'asc' | 'desc'>('asc');
  const [expandedRows, setExpandedRows] = useState<Set<number>>(new Set());
  const [quickEditPost, setQuickEditPost] = useState<SeoPage | null>(null);

  const toggleRow = (postId: number) => {
    const newExpanded = new Set(expandedRows);
    if (newExpanded.has(postId)) {
      newExpanded.delete(postId);
    } else {
      newExpanded.add(postId);
    }
    setExpandedRows(newExpanded);
  };

  const handleSort = (field: 'title' | 'score' | 'issues' | 'clicks' | 'impressions' | 'ctr') => {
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

  // Filter and sort
  const filteredPages = pages.filter((page) =>
    page.post_title.toLowerCase().includes(searchTerm.toLowerCase()),
  );

  const sortedPages = [...filteredPages].sort((a, b) => {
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
    }
    return 0;
  });

  const sortAria = (
    field: 'title' | 'score' | 'issues' | 'clicks' | 'impressions' | 'ctr',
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
    field: 'title' | 'score' | 'issues' | 'clicks' | 'impressions' | 'ctr';
    label: string;
    align?: 'left' | 'right';
    children?: React.ReactNode;
  }) => (
    <th
      scope="col"
      aria-sort={sortAria(field)}
      className="px-4 py-3 text-2xs font-semibold text-gray-500 uppercase tracking-wider"
    >
      <button
        type="button"
        onClick={() => handleSort(field)}
        className={`flex w-full items-center gap-1 hover:text-gray-900 transition-colors ${
          align === 'right' ? 'justify-end' : 'justify-start'
        }`}
        aria-label={`Sort by ${label}`}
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
      excellent: { label: 'Excellent', color: 'bg-emerald-50 text-emerald-700 border-emerald-200' },
      good: { label: 'Good', color: 'bg-blue-50 text-blue-700 border-blue-200' },
      needs_improvement: { label: 'Needs work', color: 'bg-amber-50 text-amber-700 border-amber-200' },
      average: { label: 'Needs work', color: 'bg-amber-50 text-amber-700 border-amber-200' },
      poor: { label: 'Poor', color: 'bg-rose-50 text-rose-700 border-rose-200' },
      critical: { label: 'Poor', color: 'bg-rose-50 text-rose-700 border-rose-200' },
    };
    return gradeMap[grade] || { label: grade, color: 'bg-gray-100 text-gray-700 border-gray-200' };
  };

  const getScoreProgressColor = (score: number) => {
    if (score >= 80) return 'bg-emerald-500';
    if (score >= 60) return 'bg-amber-500';
    if (score >= 40) return 'bg-orange-500';
    return 'bg-rose-500';
  };

  if (loading) {
    return <TableSkeleton rows={8} showSearch columns={6} />;
  }

  if (pages.length === 0) {
    return (
      <div className="bg-white rounded-xl shadow-xs border border-gray-200 overflow-hidden">
        <EmptyState
          icon={hasFilters ? <FileSearch size={40} /> : <Target size={40} />}
          title={hasFilters ? 'No pages match your filters' : 'No SEO data yet'}
          description={
            hasFilters
              ? 'Try a different grade or post type, or clear filters to see all analyzed pages.'
              : 'Run a site audit to analyze your published posts and pages. Scores and issues will appear here as the queue completes.'
          }
          action={
            hasFilters && onClearFilters ? (
              <button
                type="button"
                onClick={onClearFilters}
                className="inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50 transition-colors shadow-xs"
              >
                Clear filters
              </button>
            ) : onRunAudit ? (
              <button
                type="button"
                onClick={onRunAudit}
                disabled={runningAudit}
                className="inline-flex items-center gap-1.5 rounded-lg bg-blue-600 px-4 py-2 text-xs font-semibold text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 shadow-xs disabled:cursor-not-allowed disabled:opacity-60 cursor-pointer"
              >
                <Target size={15} className={runningAudit ? 'animate-spin' : ''} />
                {runningAudit ? 'Starting audit…' : 'Run site audit'}
              </button>
            ) : (
              <button
                type="button"
                onClick={onRefresh}
                className="inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50 transition-colors shadow-xs"
              >
                Refresh
              </button>
            )
          }
        />
      </div>
    );
  }

  return (
    <div className="bg-white rounded-xl shadow-xs border border-gray-200 overflow-hidden">
      {/* Search Bar */}
      <div className="p-3 border-b border-gray-200 flex items-center justify-between gap-3 bg-gray-50/60">
        <SearchInput
          containerClassName="flex-1 max-w-md"
          value={searchTerm}
          onChange={setSearchTerm}
          placeholder="Search pages by title..."
          aria-label="Search audited pages"
          className="h-8.5 border-gray-300 shadow-2xs"
        />

        <div className="text-2xs text-gray-500 font-medium shrink-0">
          Showing <strong className="text-gray-900 font-bold">{sortedPages.length}</strong> of {pages.length} pages
        </div>
      </div>

      {!showGscMetrics && (
        <div className="text-2xs text-gray-500 px-4 py-2 border-b border-gray-100 bg-blue-50/40 flex items-center justify-between">
          <span>Search clicks and impressions appear here after connecting Google Search Console.</span>
          <Link to="/performance" className="text-blue-600 hover:text-blue-800 font-semibold ml-2">
            Connect GSC →
          </Link>
        </div>
      )}

      {/* Table */}
      <div className="overflow-x-auto">
        <table className="min-w-full divide-y divide-gray-200">
          <caption className="sr-only">SEO audit results by page</caption>
          <thead className="bg-gray-50/80">
            <tr>
              <SortableHeader field="title" label="Page / Title" />
              <SortableHeader field="score" label="SEO Score" />
              <SortableHeader field="issues" label="Issues" />
              <th scope="col" className="px-4 py-3 text-left text-2xs font-semibold text-gray-500 uppercase tracking-wider">
                Grade
              </th>
              {showGscMetrics && (
                <>
                  <SortableHeader field="clicks" label="clicks" align="right">
                    <MousePointerClick size={12} className="mr-1" aria-hidden />
                    Clicks (30d)
                  </SortableHeader>
                  <SortableHeader field="impressions" label="impressions" align="right">
                    <Eye size={12} className="mr-1" aria-hidden />
                    Impressions
                  </SortableHeader>
                  <SortableHeader field="ctr" label="CTR" align="right">
                    <TrendingUp size={12} className="mr-1" aria-hidden />
                    CTR
                  </SortableHeader>
                </>
              )}
              <th scope="col" className="px-4 py-3 text-right text-2xs font-semibold text-gray-500 uppercase tracking-wider">
                Actions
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
                          {page.post_title || '(No title)'}
                        </Link>
                        <div className="flex items-center gap-2 mt-0.5 text-2xs text-gray-400">
                          <span className="capitalize font-medium text-gray-500">{page.post_type}</span>
                          <span>•</span>
                          <span className="capitalize">{page.post_status}</span>
                        </div>
                      </div>
                    </td>

                    <td className="px-4 py-3.5 whitespace-nowrap">
                      {analyzed ? (
                        <div
                          className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-bold border tabular-nums ${getScoreColor(
                            overallScore,
                          )}`}
                        >
                          {overallScore}/100
                        </div>
                      ) : (
                        <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-600">
                          <Clock size={11} />
                          Pending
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
                            Passed
                          </span>
                        )}
                      </div>
                    </td>

                    <td className="px-4 py-3.5 whitespace-nowrap">
                      <span
                        className={`inline-flex px-2 py-0.5 text-2xs font-semibold rounded-full border ${gradeDisplay.color}`}
                      >
                        {gradeDisplay.label}
                      </span>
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

                    <td className="px-4 py-3.5 text-right whitespace-nowrap">
                      <div className="inline-flex items-center gap-1.5">
                        <button
                          type="button"
                          onClick={() => setQuickEditPost(page)}
                          className="px-2 py-1 text-2xs font-medium text-gray-600 bg-gray-50 border border-gray-200 hover:bg-gray-100 rounded transition-colors shadow-xs"
                          title="Quick Edit Meta"
                        >
                          <Edit size={12} className="inline mr-0.5" /> Quick Edit
                        </button>
                        <Link
                          to={`/seo-audit/${page.post_id}`}
                          className="inline-flex items-center gap-1 px-2.5 py-1 text-2xs font-semibold text-blue-700 bg-blue-50 border border-blue-200 hover:bg-blue-100 rounded transition-colors shadow-xs"
                        >
                          Audit Report <ArrowRight size={11} />
                        </Link>
                        <button
                          type="button"
                          onClick={() => toggleRow(page.post_id)}
                          className="p-1 text-gray-400 hover:text-gray-700 hover:bg-gray-100 rounded transition-colors"
                          title={isExpanded ? 'Collapse breakdown' : 'Expand breakdown'}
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
                      <td colSpan={showGscMetrics ? 8 : 5} className="px-6 py-4">
                        <div className="space-y-3">
                          <div className="flex items-center justify-between">
                            <h4 className="text-xs font-bold text-gray-700 uppercase tracking-wide">
                              Category Score Breakdown
                            </h4>
                            <span className="text-2xs text-gray-400">
                              Last crawled: {page.last_analyzed ? new Date(page.last_analyzed).toLocaleDateString() : 'Never'}
                            </span>
                          </div>

                          <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
                            <div className="bg-white rounded-lg p-3 border border-gray-200 shadow-xs">
                              <div className="flex items-center justify-between mb-1.5">
                                <span className="text-2xs font-medium text-gray-500">Meta & Social</span>
                                <span className={`text-xs font-bold ${getScoreColor(Number(page.meta_score) || 0).split(' ')[0]}`}>
                                  {Number(page.meta_score) || 0}%
                                </span>
                              </div>
                              <div className="w-full bg-gray-100 rounded-full h-1.5 overflow-hidden">
                                <div
                                  className={`h-1.5 rounded-full ${getScoreProgressColor(Number(page.meta_score) || 0)}`}
                                  style={{ width: `${Number(page.meta_score) || 0}%` }}
                                ></div>
                              </div>
                            </div>

                            <div className="bg-white rounded-lg p-3 border border-gray-200 shadow-xs">
                              <div className="flex items-center justify-between mb-1.5">
                                <span className="text-2xs font-medium text-gray-500">Content Quality</span>
                                <span className={`text-xs font-bold ${getScoreColor(Number(page.content_score) || 0).split(' ')[0]}`}>
                                  {Number(page.content_score) || 0}%
                                </span>
                              </div>
                              <div className="w-full bg-gray-100 rounded-full h-1.5 overflow-hidden">
                                <div
                                  className={`h-1.5 rounded-full ${getScoreProgressColor(Number(page.content_score) || 0)}`}
                                  style={{ width: `${Number(page.content_score) || 0}%` }}
                                ></div>
                              </div>
                            </div>

                            <div className="bg-white rounded-lg p-3 border border-gray-200 shadow-xs">
                              <div className="flex items-center justify-between mb-1.5">
                                <span className="text-2xs font-medium text-gray-500">Technical SEO</span>
                                <span className={`text-xs font-bold ${getScoreColor(Number(page.technical_score) || 0).split(' ')[0]}`}>
                                  {Number(page.technical_score) || 0}%
                                </span>
                              </div>
                              <div className="w-full bg-gray-100 rounded-full h-1.5 overflow-hidden">
                                <div
                                  className={`h-1.5 rounded-full ${getScoreProgressColor(Number(page.technical_score) || 0)}`}
                                  style={{ width: `${Number(page.technical_score) || 0}%` }}
                                ></div>
                              </div>
                            </div>

                            <div className="bg-white rounded-lg p-3 border border-gray-200 shadow-xs">
                              <div className="flex items-center justify-between mb-1.5">
                                <span className="text-2xs font-medium text-gray-500">Readability</span>
                                <span className={`text-xs font-bold ${getScoreColor(Number(page.readability_score) || 0).split(' ')[0]}`}>
                                  {Number(page.readability_score) || 0}%
                                </span>
                              </div>
                              <div className="w-full bg-gray-100 rounded-full h-1.5 overflow-hidden">
                                <div
                                  className={`h-1.5 rounded-full ${getScoreProgressColor(Number(page.readability_score) || 0)}`}
                                  style={{ width: `${Number(page.readability_score) || 0}%` }}
                                ></div>
                              </div>
                            </div>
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
          postUrl=""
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
