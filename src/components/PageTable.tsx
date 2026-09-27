import React, { useState } from 'react';
import { Link } from 'react-router-dom';
import { AlertCircle, CheckCircle2, ChevronRight, Clock, Filter, ExternalLink, Edit3, FileText, FileSearch, ArrowUpDown, ArrowUp, ArrowDown } from 'lucide-react';
import { Page } from '../types';
import QuickEditSEO from './QuickEditSEO';
import { EmptyState } from './ui/empty-state';
import { TableSkeleton } from './ui/skeleton';

interface PageTableEmptyState {
  title: string;
  description?: string;
  action?: React.ReactNode;
}

interface PageTableProps {
  pages: Page[];
  loading: boolean;
  /** True while the audit queue is still draining — un-scored rows show "Queued…". */
  queuePending?: boolean;
  emptyState?: PageTableEmptyState;
}

const PageTable: React.FC<PageTableProps> = ({
  pages,
  loading,
  queuePending = false,
  emptyState,
}) => {
  const [sortField, setSortField] = useState<'title' | 'score' | 'issues' | 'modified'>('score');
  const [sortDirection, setSortDirection] = useState<'asc' | 'desc'>('desc');
  const [quickEditPost, setQuickEditPost] = useState<{ id: number; title: string; url: string } | null>(null);

  const handleSort = (field: 'title' | 'score' | 'issues' | 'modified') => {
    if (field === sortField) {
      setSortDirection(sortDirection === 'asc' ? 'desc' : 'asc');
    } else {
      setSortField(field);
      setSortDirection('desc');
    }
  };

  const sortedPages = [...pages].sort((a, b) => {
    if (sortField === 'title') {
      return sortDirection === 'asc'
        ? a.title.localeCompare(b.title)
        : b.title.localeCompare(a.title);
    } else if (sortField === 'score') {
      if (a.score === null && b.score === null) return 0;
      if (a.score === null) return sortDirection === 'asc' ? -1 : 1;
      if (b.score === null) return sortDirection === 'asc' ? 1 : -1;
      return sortDirection === 'asc' ? a.score - b.score : b.score - a.score;
    } else if (sortField === 'issues') {
      return sortDirection === 'asc' ? a.issues - b.issues : b.issues - a.issues;
    } else if (sortField === 'modified') {
      return sortDirection === 'asc'
        ? new Date(a.modified).getTime() - new Date(b.modified).getTime()
        : new Date(b.modified).getTime() - new Date(a.modified).getTime();
    }
    return 0;
  });

  const getScoreBadge = (score: number | null) => {
    if (score === null) {
      return {
        cls: 'bg-gray-100 text-gray-600 border border-gray-200',
        label: queuePending ? 'Queued…' : 'Unanalyzed',
        scoreText: '—',
      };
    }
    if (score >= 80) {
      return {
        cls: 'bg-emerald-50 text-emerald-700 border border-emerald-200/80',
        label: 'Excellent',
        scoreText: `${score}/100`,
      };
    }
    if (score >= 60) {
      return {
        cls: 'bg-blue-50 text-blue-700 border border-blue-200/80',
        label: 'Good',
        scoreText: `${score}/100`,
      };
    }
    if (score >= 40) {
      return {
        cls: 'bg-amber-50 text-amber-800 border border-amber-200/80',
        label: 'Needs Work',
        scoreText: `${score}/100`,
      };
    }
    return {
      cls: 'bg-rose-50 text-rose-700 border border-rose-200/80',
      label: 'Poor',
      scoreText: `${score}/100`,
    };
  };

  const formatDate = (dateString: string) => {
    try {
      const date = new Date(dateString);
      return date.toLocaleDateString('en-US', {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
      });
    } catch {
      return dateString;
    }
  };

  if (loading) {
    return <TableSkeleton rows={10} showSearch={false} columns={4} />;
  }

  if (pages.length === 0) {
    const isFiltered = !!emptyState;
    return (
      <div className="bg-white rounded-xl shadow-xs border border-gray-200/90 overflow-hidden">
        <EmptyState
          icon={isFiltered ? <FileSearch size={38} className="text-gray-400" /> : <FileText size={38} className="text-gray-400" />}
          title={emptyState?.title ?? 'No pages found'}
          description={
            emptyState?.description ??
            "We couldn't find any published posts or pages to analyze. Publish content on your site, then run an SEO audit."
          }
          action={emptyState?.action}
        />
      </div>
    );
  }

  const renderSortIcon = (field: 'title' | 'score' | 'issues' | 'modified') => {
    if (sortField !== field) return <ArrowUpDown size={11} className="text-gray-400 ml-1 opacity-60" />;
    return sortDirection === 'asc' ? (
      <ArrowUp size={11} className="text-blue-600 ml-1" />
    ) : (
      <ArrowDown size={11} className="text-blue-600 ml-1" />
    );
  };

  return (
    <>
      <div className="bg-white rounded-xl shadow-xs border border-gray-200/90 overflow-hidden transition-all">
        <div className="overflow-x-auto">
          <table className="min-w-full divide-y divide-gray-100">
            <thead className="bg-gray-50/75 text-2xs font-bold uppercase tracking-wider text-gray-500">
              <tr>
                <th
                  scope="col"
                  className="px-5 py-3 text-left cursor-pointer hover:bg-gray-100/80 transition-colors"
                  onClick={() => handleSort('title')}
                >
                  <div className="flex items-center">
                    Page & URL Path
                    {renderSortIcon('title')}
                  </div>
                </th>
                <th
                  scope="col"
                  className="px-4 py-3 text-left cursor-pointer hover:bg-gray-100/80 transition-colors"
                  onClick={() => handleSort('score')}
                >
                  <div className="flex items-center">
                    SEO Score
                    {renderSortIcon('score')}
                  </div>
                </th>
                <th
                  scope="col"
                  className="px-4 py-3 text-left cursor-pointer hover:bg-gray-100/80 transition-colors"
                  onClick={() => handleSort('issues')}
                >
                  <div className="flex items-center">
                    Open Issues
                    {renderSortIcon('issues')}
                  </div>
                </th>
                <th
                  scope="col"
                  className="px-4 py-3 text-left cursor-pointer hover:bg-gray-100/80 transition-colors"
                  onClick={() => handleSort('modified')}
                >
                  <div className="flex items-center">
                    Last Modified
                    {renderSortIcon('modified')}
                  </div>
                </th>
                <th scope="col" className="px-5 py-3 text-right">
                  Actions
                </th>
              </tr>
            </thead>
            <tbody className="bg-white divide-y divide-gray-100 text-xs">
              {sortedPages.map((page) => {
                const badge = getScoreBadge(page.score);
                const isUnscored = page.score === null;

                return (
                  <tr key={page.id} className="hover:bg-blue-50/20 transition-colors duration-100 group">
                    {/* Page Title & URL */}
                    <td className="px-5 py-3.5 min-w-[14rem] max-w-sm">
                      <div className="flex items-start gap-2">
                        <div className="min-w-0 flex-1">
                          <Link
                            to={`/seo-audit/${page.id}`}
                            className="font-semibold text-gray-900 group-hover:text-blue-600 transition-colors truncate block"
                            title={page.title}
                          >
                            {page.title || '(Untitled)'}
                          </Link>
                          <div className="text-2xs text-gray-400 truncate mt-0.5 flex items-center gap-1">
                            <a
                              href={page.url}
                              target="_blank"
                              rel="noopener noreferrer"
                              className="hover:text-blue-600 flex items-center gap-0.5"
                              title={page.url}
                            >
                              {page.url.replace(/^https?:\/\//i, '')}
                              <ExternalLink size={10} className="shrink-0" />
                            </a>
                            {page.type && (
                              <span className="px-1.5 py-0.2 rounded bg-gray-100 text-gray-500 uppercase text-3xs font-medium">
                                {page.type}
                              </span>
                            )}
                          </div>
                        </div>
                      </div>
                    </td>

                    {/* SEO Score Badge */}
                    <td className="px-4 py-3.5 whitespace-nowrap">
                      <div className="flex items-center gap-2">
                        <span className={`px-2.5 py-1 inline-flex items-center gap-1 rounded-lg text-xs font-bold tabular-nums ${badge.cls}`}>
                          {badge.scoreText}
                        </span>
                        {!isUnscored && (
                          <span className="text-2xs font-medium text-gray-500 hidden sm:inline">
                            {badge.label}
                          </span>
                        )}
                      </div>
                    </td>

                    {/* Open Issues Count */}
                    <td className="px-4 py-3.5 whitespace-nowrap">
                      <div className="flex items-center gap-1.5 font-medium">
                        {page.issues > 0 ? (
                          <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-amber-50 text-amber-800 border border-amber-200/70 text-2xs font-semibold tabular-nums">
                            <AlertCircle size={12} className="text-amber-600" />
                            {page.issues} issue{page.issues === 1 ? '' : 's'}
                          </span>
                        ) : isUnscored ? (
                          <span className="text-gray-400 text-2xs">Pending audit</span>
                        ) : (
                          <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-emerald-50 text-emerald-700 border border-emerald-200/70 text-2xs font-semibold">
                            <CheckCircle2 size={12} className="text-emerald-600" />
                            All clear
                          </span>
                        )}
                      </div>
                    </td>

                    {/* Last Modified */}
                    <td className="px-4 py-3.5 whitespace-nowrap text-gray-500 text-2xs tabular-nums">
                      <div className="flex items-center gap-1">
                        <Clock size={12} className="text-gray-400" />
                        {formatDate(page.modified)}
                      </div>
                    </td>

                    {/* Actions */}
                    <td className="px-5 py-3.5 whitespace-nowrap text-right text-xs">
                      <div className="flex items-center justify-end gap-1.5">
                        <button
                          type="button"
                          onClick={() => setQuickEditPost({ id: page.id, title: page.title, url: page.url })}
                          className="inline-flex items-center gap-1 px-2 py-1 text-2xs font-semibold text-gray-700 bg-white border border-gray-300/80 hover:bg-gray-50 hover:border-gray-400 rounded-md transition-all duration-100 shadow-2xs"
                          title="Quick Edit SEO Meta Tags"
                        >
                          <Edit3 size={11} />
                          Quick Edit
                        </button>
                        <Link
                          to={`/seo-audit/${page.id}`}
                          className="inline-flex items-center gap-0.5 px-2.5 py-1 text-2xs font-semibold text-blue-600 bg-blue-50/80 hover:bg-blue-100 hover:text-blue-800 rounded-md transition-all duration-100"
                        >
                          Audit Details
                          <ChevronRight size={12} />
                        </Link>
                      </div>
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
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
            setQuickEditPost(null);
          }}
        />
      )}
    </>
  );
};

export default PageTable;