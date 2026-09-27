import React, { useEffect, useState, useRef, useCallback } from 'react';
import { Link } from 'react-router-dom';
import { RefreshCw, TrendingUp, AlertTriangle, CheckCircle, Target, Sparkles, ChevronLeft, ChevronRight, Gauge } from 'lucide-react';
import { PageHeader } from '../components/ui/page-header';
import { Skeleton } from '../components/ui/skeleton';
import { EmptyState } from '../components/ui/empty-state';
import AppNotice from '../components/ui/app-notice';
import SeoPagesList from '../components/SeoPagesList';
import QueueStatus from '../components/QueueStatus';
import TopIssuesList from '../components/TopIssuesList';
import { processBatch, type RecentCompleted } from '../api/auditQueueApi';
import {
  isJsonContentType,
  NON_JSON_RESPONSE_MESSAGE,
  throwApiError,
  toUserApiMessage,
} from '../api/apiErrors';
import { getDefaultHeaders, pluginRestUrl } from '../api/apiConfig';
import { fetchSeoStats, gradeToScoreRange, type SeoStats } from '../api/fetchPages';

interface QueueStats {
  pending: number;
  processing: number;
  completed: number;
  failed: number;
  total: number;
}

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

const STAT_TONES = {
  green: { chip: 'bg-green-50 text-green-600', value: 'text-green-600' },
  yellow: { chip: 'bg-yellow-50 text-yellow-600', value: 'text-yellow-600' },
  red: { chip: 'bg-red-50 text-red-600', value: 'text-red-600' },
} as const;

const StatCard: React.FC<{
  label: string;
  value: number;
  sub: string;
  icon: React.ReactNode;
  tone: keyof typeof STAT_TONES;
  active?: boolean;
  onClick?: () => void;
}> = ({ label, value, sub, icon, tone, active = false, onClick }) => {
  const tones = STAT_TONES[tone];
  return (
    <button
      type="button"
      onClick={onClick}
      disabled={!onClick}
      className={`text-left bg-white rounded-xl shadow-xs border transition-all duration-200 p-4 w-full ${
        active
          ? 'border-blue-500 ring-2 ring-brand-500/20 shadow-sm bg-brand-50/20'
          : 'border-gray-200 hover:border-gray-300 hover:shadow-xs'
      } ${onClick ? 'cursor-pointer' : 'cursor-default'}`}
    >
      <div className="flex items-center gap-3.5">
        <div className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-lg ${tones.chip}`}>
          {icon}
        </div>
        <div className="min-w-0 flex-1">
          <p className="text-xs font-medium text-gray-500 truncate">{label}</p>
          <p className={`text-xl font-bold leading-tight tabular-nums ${tones.value}`}>{value}</p>
          <p className="text-2xs text-gray-400 truncate">{sub}</p>
        </div>
      </div>
    </button>
  );
};

const AUDIT_PER_PAGE = 25;

const SeoAudit: React.FC = () => {
  const [pages, setPages] = useState<SeoPage[]>([]);
  const [listTotal, setListTotal] = useState(0);
  const [listPages, setListPages] = useState(1);
  const [currentPage, setCurrentPage] = useState(1);
  const [seoStats, setSeoStats] = useState<SeoStats | null>(null);
  const [queueStats, setQueueStats] = useState<QueueStats | null>(null);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [filterGrade, setFilterGrade] = useState<string>('');
  const [filterPostType, setFilterPostType] = useState<string>('any');
  const [triggeringAudit, setTriggeringAudit] = useState(false);
  const [auditSuccess, setAuditSuccess] = useState<string | null>(null);
  const [recentCompleted, setRecentCompleted] = useState<RecentCompleted[]>([]);
  const batchTimerRef = useRef<ReturnType<typeof setInterval> | null>(null);
  const currentPageRef = useRef(1);
  const filterGradeRef = useRef(filterGrade);
  const filterPostTypeRef = useRef(filterPostType);

  useEffect(() => {
    currentPageRef.current = currentPage;
  }, [currentPage]);
  useEffect(() => {
    filterGradeRef.current = filterGrade;
  }, [filterGrade]);
  useEffect(() => {
    filterPostTypeRef.current = filterPostType;
  }, [filterPostType]);

  const fetchList = async (page: number) => {
    const params = new URLSearchParams();
    params.set('page', String(page));
    params.set('per_page', String(AUDIT_PER_PAGE));
    const range = gradeToScoreRange(filterGradeRef.current || undefined);
    if (range.minScore !== undefined) params.set('min_score', String(range.minScore));
    if (range.maxScore !== undefined) params.set('max_score', String(range.maxScore));
    if (filterPostTypeRef.current !== 'any') params.set('post_type', filterPostTypeRef.current);

    const pagesResponse = await fetch(pluginRestUrl(`/seo-audit/pages?${params.toString()}`), {
      headers: getDefaultHeaders(),
    });

    if (!pagesResponse.ok) {
      await throwApiError(pagesResponse, 'seo-audit');
    }

    if (!isJsonContentType(pagesResponse)) {
      const htmlPreview = (await pagesResponse.text()).substring(0, 500);
      console.error('Received HTML instead of JSON:', htmlPreview);
      throw new Error(NON_JSON_RESPONSE_MESSAGE);
    }

    const pagesData = await pagesResponse.json();
    setPages(pagesData.items || []);
    setListTotal(Number(pagesData.total) || 0);
    setListPages(Math.max(1, Number(pagesData.pages) || 1));
    setCurrentPage(Number(pagesData.page) || page);
  };

  const fetchData = async (page?: number) => {
    const targetPage = page ?? currentPageRef.current;
    try {
      setError(null);
      await fetchList(targetPage);

      const [queueResponse, stats] = await Promise.all([
        fetch(pluginRestUrl('/seo-audit/queue/stats'), { headers: getDefaultHeaders() }),
        fetchSeoStats(filterPostTypeRef.current !== 'any' ? filterPostTypeRef.current : undefined).catch(() => null),
      ]);

      if (queueResponse.ok) {
        setQueueStats(await queueResponse.json());
      }
      if (stats) setSeoStats(stats);
    } catch (err) {
      setError(toUserApiMessage(err, 'seo-audit'));
      console.error('SEO Audit error:', err);
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  };

  // Start / stop the active batch-processing poll.
  // While there are pending or processing items, we POST to process-batch every
  // 3 seconds — each call processes ~3 pages synchronously on the server.
  const startBatchPolling = useCallback(() => {
    if (batchTimerRef.current) return; // already running

    const tick = async () => {
      try {
        const result = await processBatch();
        setQueueStats(result.stats);
        setRecentCompleted(result.recent_completed);

        const active = result.stats.pending + result.stats.processing;
        if (active === 0) {
          // Queue drained — stop polling and refresh page data.
          stopBatchPolling();
          fetchData(currentPageRef.current);
        }
      } catch (err) {
        console.error('Batch processing error:', err);
      }
    };

    // Fire once immediately, then every 3 seconds.
    tick();
    batchTimerRef.current = setInterval(tick, 3000);
  }, []);

  const stopBatchPolling = useCallback(() => {
    if (batchTimerRef.current) {
      clearInterval(batchTimerRef.current);
      batchTimerRef.current = null;
    }
  }, []);

  // Reload list from page 1 when filters change.
  useEffect(() => {
    setLoading(true);
    fetchData(1);
    return () => stopBatchPolling();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [filterGrade, filterPostType]);

  // When queueStats becomes available (from fetchData), start polling if active.
  useEffect(() => {
    if (queueStats && (queueStats.pending > 0 || queueStats.processing > 0)) {
      startBatchPolling();
    }
  }, [queueStats?.pending, queueStats?.processing]);

  // Auto-dismiss success message after 5 seconds
  useEffect(() => {
    if (auditSuccess) {
      const timeout = setTimeout(() => {
        setAuditSuccess(null);
      }, 5000);
      return () => clearTimeout(timeout);
    }
  }, [auditSuccess]);

  const handleRefresh = async () => {
    setRefreshing(true);
    await fetchData();
  };

  const handleTriggerSiteAudit = async () => {
    setTriggeringAudit(true);
    setError(null);
    setAuditSuccess(null);
    setRecentCompleted([]);

    try {
      const response = await fetch(pluginRestUrl('/seo-audit/trigger-site'), {
        method: 'POST',
        headers: getDefaultHeaders(),
      });

      if (!response.ok) {
        await throwApiError(response, 'seo-audit');
      }

      const data = await response.json();

      setAuditSuccess(`Queued ${data.queued_count} pages — processing now...`);

      // Start active batch processing immediately so progress moves at once.
      startBatchPolling();
    } catch (err) {
      setError(toUserApiMessage(err, 'seo-audit'));
      console.error('Site audit error:', err);
    } finally {
      setTriggeringAudit(false);
    }
  };

  const siteStats = {
    total: seoStats?.analyzed ?? 0,
    excellent: seoStats?.excellent ?? 0,
    good: seoStats?.good ?? 0,
    needsWork: seoStats?.needs_improvement ?? 0,
    critical: seoStats?.poor ?? 0,
    avgScore: seoStats?.avg_score ?? 0,
    totalIssues: seoStats?.total_issues ?? 0,
    criticalIssues: seoStats?.critical_issues ?? 0,
  };

  return (
    <div className="space-y-4 max-w-full mx-auto">
      <PageHeader
        title="SEO Audit"
        description="Analyze and optimize your content for search engines"
        icon={<Target size={16} />}
        actions={
          <>
            <button
              onClick={handleTriggerSiteAudit}
              disabled={loading || triggeringAudit || !!(queueStats && queueStats.processing > 0)}
              className={`flex items-center px-3 py-1.5 rounded-md text-xs font-medium transition-all duration-150 ${loading || triggeringAudit || (queueStats && queueStats.processing > 0)
                ? 'bg-gray-200 text-gray-500 cursor-not-allowed'
                : 'bg-brand-500 text-white hover:bg-brand-600 shadow-xs'
                }`}
              title="Run SEO audit on all published posts and pages"
            >
              <Target size={14} className={`mr-1.5 ${triggeringAudit ? 'animate-spin' : ''}`} />
              {triggeringAudit ? 'Starting Audit...' : 'Run Site Audit'}
            </button>
            <button
              onClick={handleRefresh}
              disabled={loading || refreshing}
              className={`flex items-center px-3 py-1.5 rounded-md text-xs font-medium transition-colors duration-150 ${loading || refreshing
                ? 'bg-gray-200 text-gray-500 cursor-not-allowed'
                : 'bg-white border border-gray-300 text-gray-700 hover:bg-gray-50'
                }`}
            >
              <RefreshCw size={14} className={`mr-1.5 ${loading || refreshing ? 'animate-spin' : ''}`} />
              Refresh
            </button>
          </>
        }
      />

      {/* Queue Status Banner */}
      {queueStats && (queueStats.pending > 0 || queueStats.processing > 0) && (
        <QueueStatus stats={queueStats} recentCompleted={recentCompleted} />
      )}

      {/* Success Message */}
      {auditSuccess && (
        <AppNotice variant="success" message={auditSuccess} onDismiss={() => setAuditSuccess(null)} />
      )}

      {/* Error State */}
      {error && <AppNotice variant="error" message={error} onDismiss={() => setError(null)} />}

      {/* Site-wide Stats */}
      {loading ? (
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
          {Array.from({ length: 4 }).map((_, i) => (
            <div key={i} className="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
              <div className="flex items-center gap-4">
                <Skeleton className="h-11 w-11 rounded-lg" />
                <div className="flex-1 space-y-2">
                  <Skeleton className="h-3 w-24" />
                  <Skeleton className="h-6 w-14" />
                </div>
              </div>
            </div>
          ))}
        </div>
      ) : siteStats.total === 0 ? (
        <div className="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
          <EmptyState
            icon={<Target size={40} />}
            title="No pages analyzed yet"
            description="Run a site audit to score your published posts and pages. Results will appear here as the queue processes each page."
            action={
              <button
                type="button"
                onClick={handleTriggerSiteAudit}
                disabled={triggeringAudit}
                className="inline-flex items-center gap-1.5 rounded-md bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600 disabled:opacity-60"
              >
                <Target size={16} className={triggeringAudit ? 'animate-spin' : ''} />
                {triggeringAudit ? 'Starting audit…' : 'Run site audit'}
              </button>
            }
          />
        </div>
      ) : (
        <div className="space-y-4">
          <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
            <StatCard
              label="Average Score"
              value={siteStats.avgScore}
              sub={`${siteStats.total} pages analyzed`}
              icon={<Gauge size={20} />}
              tone={siteStats.avgScore >= 80 ? 'green' : siteStats.avgScore >= 60 ? 'yellow' : 'red'}
              active={filterGrade === ''}
              onClick={() => {
                setFilterGrade('');
                fetchData(1);
              }}
            />
            <StatCard
              label="Excellent (80+)"
              value={siteStats.excellent}
              sub="Click to filter"
              icon={<CheckCircle size={20} />}
              tone="green"
              active={filterGrade === 'excellent'}
              onClick={() => {
                const next = filterGrade === 'excellent' ? '' : 'excellent';
                setFilterGrade(next);
                fetchData(1);
              }}
            />
            <StatCard
              label="Needs Work (40-59)"
              value={siteStats.needsWork}
              sub="Click to filter"
              icon={<AlertTriangle size={20} />}
              tone="yellow"
              active={filterGrade === 'needs-improvement'}
              onClick={() => {
                const next = filterGrade === 'needs-improvement' ? '' : 'needs-improvement';
                setFilterGrade(next);
                fetchData(1);
              }}
            />
            <StatCard
              label="Critical Issues"
              value={siteStats.criticalIssues}
              sub="Click to filter poor (<40)"
              icon={<AlertTriangle size={20} />}
              tone="red"
              active={filterGrade === 'poor'}
              onClick={() => {
                const next = filterGrade === 'poor' ? '' : 'poor';
                setFilterGrade(next);
                fetchData(1);
              }}
            />
          </div>

          {/* Score distribution bar */}
          <div className="bg-white rounded-xl shadow-xs border border-gray-200 px-5 py-4">
            <div className="flex items-center justify-between mb-2">
              <p className="text-xs font-semibold text-gray-700 uppercase tracking-wide flex items-center gap-1.5">
                <TrendingUp size={13} className="text-gray-400" />
                Score distribution
              </p>
              <p className="text-2xs text-gray-500 font-medium">{siteStats.total} total pages</p>
            </div>
            <div className="flex h-2.5 w-full overflow-hidden rounded-full bg-gray-100 cursor-pointer">
              {siteStats.excellent > 0 && (
                <div
                  className="bg-green-500 hover:opacity-90 transition-opacity"
                  style={{ width: `${(siteStats.excellent / siteStats.total) * 100}%` }}
                  title={`${siteStats.excellent} excellent (80+) — Click to filter`}
                  onClick={() => {
                    setFilterGrade('excellent');
                    fetchData(1);
                  }}
                />
              )}
              {siteStats.good > 0 && (
                <div
                  className="bg-blue-400 hover:opacity-90 transition-opacity"
                  style={{ width: `${(siteStats.good / siteStats.total) * 100}%` }}
                  title={`${siteStats.good} good (60-79) — Click to filter`}
                  onClick={() => {
                    setFilterGrade('good');
                    fetchData(1);
                  }}
                />
              )}
              {siteStats.needsWork > 0 && (
                <div
                  className="bg-yellow-400 hover:opacity-90 transition-opacity"
                  style={{ width: `${(siteStats.needsWork / siteStats.total) * 100}%` }}
                  title={`${siteStats.needsWork} needs work (40-59) — Click to filter`}
                  onClick={() => {
                    setFilterGrade('needs-improvement');
                    fetchData(1);
                  }}
                />
              )}
              {siteStats.critical > 0 && (
                <div
                  className="bg-red-500 hover:opacity-90 transition-opacity"
                  style={{ width: `${(siteStats.critical / siteStats.total) * 100}%` }}
                  title={`${siteStats.critical} poor (<40) — Click to filter`}
                  onClick={() => {
                    setFilterGrade('poor');
                    fetchData(1);
                  }}
                />
              )}
            </div>
            <div className="mt-2.5 flex flex-wrap gap-x-4 gap-y-1.5 text-xs text-gray-600">
              <button
                type="button"
                onClick={() => {
                  setFilterGrade(filterGrade === 'excellent' ? '' : 'excellent');
                  fetchData(1);
                }}
                className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded transition-colors ${
                  filterGrade === 'excellent' ? 'bg-green-100 font-semibold text-green-800' : 'hover:bg-gray-100'
                }`}
              >
                <span className="h-2 w-2 rounded-full bg-green-500" /> Excellent ({siteStats.excellent})
              </button>
              <button
                type="button"
                onClick={() => {
                  setFilterGrade(filterGrade === 'good' ? '' : 'good');
                  fetchData(1);
                }}
                className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded transition-colors ${
                  filterGrade === 'good' ? 'bg-brand-100 font-semibold text-brand-800' : 'hover:bg-gray-100'
                }`}
              >
                <span className="h-2 w-2 rounded-full bg-blue-400" /> Good ({siteStats.good})
              </button>
              <button
                type="button"
                onClick={() => {
                  setFilterGrade(filterGrade === 'needs-improvement' ? '' : 'needs-improvement');
                  fetchData(1);
                }}
                className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded transition-colors ${
                  filterGrade === 'needs-improvement' ? 'bg-yellow-100 font-semibold text-yellow-800' : 'hover:bg-gray-100'
                }`}
              >
                <span className="h-2 w-2 rounded-full bg-yellow-400" /> Needs work ({siteStats.needsWork})
              </button>
              <button
                type="button"
                onClick={() => {
                  setFilterGrade(filterGrade === 'poor' ? '' : 'poor');
                  fetchData(1);
                }}
                className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded transition-colors ${
                  filterGrade === 'poor' ? 'bg-red-100 font-semibold text-red-800' : 'hover:bg-gray-100'
                }`}
              >
                <span className="h-2 w-2 rounded-full bg-red-500" /> Poor ({siteStats.critical})
              </button>
            </div>
          </div>
        </div>
      )}

      {/* Issue summary — fixes live in AI SEO → AI Fixes */}
      {!loading && siteStats.total > 0 && (
        <div className="space-y-4">
          <div className="flex flex-wrap items-end justify-between gap-3">
            <div>
              <h2 className="text-sm font-semibold text-gray-900">Top Issues</h2>
              <p className="text-xs text-gray-500 mt-1">
                Issues found during audit. Open the fix workspace to apply AI fixes in bulk.
              </p>
            </div>
            <Link
              to="/ai-seo"
              className="inline-flex items-center gap-1.5 rounded-lg bg-brand-500 px-3 py-2 text-xs font-semibold text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-blue-600/25 hover:ring-2 hover:ring-blue-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 shadow-xs"
            >
              <Sparkles size={14} />
              Open AI Fixes
              <ChevronRight size={14} />
            </Link>
          </div>
          <TopIssuesList limit={5} />
        </div>
      )}

      {/* All Pages — heading + inline filters */}
      <div className="flex flex-wrap items-center justify-between gap-3 pt-2">
        <h2 className="text-sm font-semibold text-gray-900">All Pages</h2>
        <div className="flex flex-wrap items-center gap-2">
          <select
            value={filterGrade}
            onChange={(e) => setFilterGrade(e.target.value)}
            aria-label="Filter by grade"
            className="px-3 py-1.5 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500 text-sm bg-white text-gray-700"
          >
            <option value="">All Grades</option>
            <option value="excellent">Excellent (80+)</option>
            <option value="good">Good (60–79)</option>
            <option value="needs-improvement">Needs work (40–59)</option>
            <option value="poor">Poor (&lt;40)</option>
          </select>
          <select
            value={filterPostType}
            onChange={(e) => setFilterPostType(e.target.value)}
            aria-label="Filter by post type"
            className="px-3 py-1.5 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500 text-sm bg-white text-gray-700"
          >
            <option value="any">All Types</option>
            <option value="post">Posts</option>
            <option value="page">Pages</option>
          </select>
          {(filterGrade || filterPostType !== 'any') && (
            <button
              type="button"
              onClick={() => {
                setFilterGrade('');
                setFilterPostType('any');
              }}
              className="px-3 py-1.5 text-sm font-medium text-brand-600 hover:text-brand-700 hover:bg-brand-50 rounded-md transition-colors"
            >
              Clear filters
            </button>
          )}
        </div>
      </div>

      {/* Pages List */}
      <SeoPagesList
        pages={pages}
        loading={loading}
        onRefresh={() => fetchData(currentPageRef.current)}
        hasFilters={!!filterGrade || filterPostType !== 'any'}
        onClearFilters={() => {
          setFilterGrade('');
          setFilterPostType('any');
        }}
        onRunAudit={handleTriggerSiteAudit}
        runningAudit={triggeringAudit}
      />

      {listPages > 1 && (
        <div className="flex items-center justify-between rounded-lg border border-gray-200 bg-white px-4 py-3">
          <span className="text-sm text-gray-600">
            Page {currentPage} of {listPages} · {listTotal} page{listTotal === 1 ? '' : 's'}
          </span>
          <div className="flex items-center gap-1">
            <button
              type="button"
              onClick={() => fetchData(currentPage - 1)}
              disabled={currentPage <= 1 || loading}
              className="inline-flex items-center gap-1 rounded-md border border-gray-300 px-2.5 py-1.5 text-sm text-gray-700 disabled:cursor-not-allowed disabled:opacity-40 hover:bg-gray-50"
            >
              <ChevronLeft size={14} /> Prev
            </button>
            <button
              type="button"
              onClick={() => fetchData(currentPage + 1)}
              disabled={currentPage >= listPages || loading}
              className="inline-flex items-center gap-1 rounded-md border border-gray-300 px-2.5 py-1.5 text-sm text-gray-700 disabled:cursor-not-allowed disabled:opacity-40 hover:bg-gray-50"
            >
              Next <ChevronRight size={14} />
            </button>
          </div>
        </div>
      )}
    </div>
  );
};

export default SeoAudit;
