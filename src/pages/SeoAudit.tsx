import React, { useEffect, useState, useRef, useCallback } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { RefreshCw, TrendingUp, AlertTriangle, CheckCircle, Target, Sparkles, ChevronLeft, ChevronRight, Gauge, BarChart3, Filter, X } from 'lucide-react';
import { PageHeader } from '../components/ui/page-header';
import { Skeleton } from '../components/ui/skeleton';
import { EmptyState } from '../components/ui/empty-state';
import AppNotice from '../components/ui/app-notice';
import { SearchInput } from '../components/ui/search-input';
import { AppSelect } from '../components/ui/app-select';
import SeoPagesList from '../components/SeoPagesList';
import QueueStatus from '../components/QueueStatus';
import TopIssuesList from '../components/TopIssuesList';
import { SiteHealthCard } from '../components/audit/SiteHealthCard';
import { cancelSiteAudit, getQueueStats, processBatch, triggerSiteAudit, type RecentCompleted } from '../api/auditQueueApi';
import { toUserApiMessage } from '../api/apiErrors';
import { fetchSeoAuditList, fetchSeoStats, gradeToScoreRange, type SeoStats } from '../api/fetchPages';
import { fetchPacks, type AuditPack } from '../api/auditPacksApi';
import { getPageDemandList, type PageDemandRow } from '../api/keywordPulseApi';
import { __, _n, _x, _nx, sprintf } from '@wordpress/i18n';
import { interpolate } from '../lib/i18n';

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
  // A category with zero results (every checker in a disabled pack) is
  // stored NULL — "not measured", not a scored 0. See lib/audit-packs.ts.
  meta_score: number | null;
  content_score: number | null;
  technical_score: number | null;
  readability_score: number | null;
  // Present only when a `pack` filter is active; null = not re-audited under the pack model yet.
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

/** URL grade slug → select value (old links used needs_improvement). */
const gradeFromUrl = (grade: string | null): string =>
  !grade || grade === 'all' ? '' : grade === 'needs_improvement' ? 'needs-improvement' : grade;

const SeoAudit: React.FC = () => {
  const navigate = useNavigate();
  const [searchParams, setSearchParams] = useSearchParams();
  const [pages, setPages] = useState<SeoPage[]>([]);
  const [listTotal, setListTotal] = useState(0);
  const [listPages, setListPages] = useState(1);
  const [currentPage, setCurrentPage] = useState(1);
  const [seoStats, setSeoStats] = useState<SeoStats | null>(null);
  const [queueStats, setQueueStats] = useState<QueueStats | null>(null);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [filterGrade, setFilterGrade] = useState<string>(() => gradeFromUrl(searchParams.get('grade')));
  const [filterPostType, setFilterPostType] = useState<string>(() => searchParams.get('type') || 'any');
  const [filterPack, setFilterPack] = useState<string>(() => searchParams.get('pack') || '');
  const [searchQuery, setSearchQuery] = useState<string>(() => searchParams.get('search') || '');
  const [debouncedSearch, setDebouncedSearch] = useState<string>(() => (searchParams.get('search') || '').trim());
  // Issue deep-link (from Top Issues, the Dashboard and AI Fixes): pages with
  // an open issue from one checker, filtered server-side.
  const checkerFilter = searchParams.get('checker') || '';
  const checkerSeverity = searchParams.get('severity') || '';
  const checkerLabel = searchParams.get('label') || checkerFilter;
  // Stored search demand for the visible rows (null = not connected: no column).
  const [demand, setDemand] = useState<Record<number, PageDemandRow> | null>(null);
  const [packs, setPacks] = useState<AuditPack[]>([]);
  const [triggeringAudit, setTriggeringAudit] = useState(false);
  const [auditSuccess, setAuditSuccess] = useState<string | null>(null);
  const [recentCompleted, setRecentCompleted] = useState<RecentCompleted[]>([]);
  const batchTimerRef = useRef<ReturnType<typeof setInterval> | null>(null);
  /** Pages waiting in the queue at the last read; the batch call runs only while > 0. */
  const pendingRef = useRef(0);
  const currentPageRef = useRef(1);
  const filterGradeRef = useRef(filterGrade);
  const filterPostTypeRef = useRef(filterPostType);
  const filterPackRef = useRef(filterPack);
  const listQueryRef = useRef({ search: debouncedSearch, checker: checkerFilter, severity: checkerSeverity });
  listQueryRef.current = { search: debouncedSearch, checker: checkerFilter, severity: checkerSeverity };

  useEffect(() => {
    currentPageRef.current = currentPage;
  }, [currentPage]);
  useEffect(() => {
    filterGradeRef.current = filterGrade;
  }, [filterGrade]);
  useEffect(() => {
    filterPostTypeRef.current = filterPostType;
  }, [filterPostType]);
  useEffect(() => {
    filterPackRef.current = filterPack;
  }, [filterPack]);

  // Debounce the search box.
  useEffect(() => {
    const t = setTimeout(() => setDebouncedSearch(searchQuery.trim()), 350);
    return () => clearTimeout(t);
  }, [searchQuery]);

  // A link to this page with new filters (e.g. a Dashboard grade chip while
  // the list is already open) updates the selects.
  const urlGrade = gradeFromUrl(searchParams.get('grade'));
  const urlType = searchParams.get('type') || 'any';
  const urlPack = searchParams.get('pack') || '';
  useEffect(() => setFilterGrade(urlGrade), [urlGrade]);
  useEffect(() => setFilterPostType(urlType), [urlType]);
  useEffect(() => setFilterPack(urlPack), [urlPack]);

  // Filters live in the URL so a filtered list can be bookmarked or shared.
  useEffect(() => {
    const next = new URLSearchParams(searchParams);
    const put = (key: string, value: string) => (value ? next.set(key, value) : next.delete(key));
    put('grade', filterGrade);
    put('type', filterPostType !== 'any' ? filterPostType : '');
    put('pack', filterPack);
    put('search', debouncedSearch);
    if (next.toString() !== searchParams.toString()) {
      setSearchParams(next, { replace: true });
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [filterGrade, filterPostType, filterPack, debouncedSearch]);

  // Top keyword column: stored rows only, never a lookup.
  useEffect(() => {
    const ids = pages.map((p) => Number(p.post_id)).filter((id) => id > 0);
    if (ids.length === 0) return;
    let cancelled = false;
    getPageDemandList({ ids: ids.slice(0, 100) })
      .then((res) => {
        if (cancelled) return;
        if (!res.connected) {
          setDemand(null);
          return;
        }
        const map: Record<number, PageDemandRow> = {};
        res.rows.forEach((r) => {
          map[r.post_id] = r;
        });
        setDemand(map);
      })
      .catch(() => !cancelled && setDemand(null));
    return () => {
      cancelled = true;
    };
  }, [pages]);

  useEffect(() => {
    fetchPacks()
      .then((rows) => setPacks(rows.filter((p) => p.available && p.page_checks > 0)))
      .catch(() => setPacks([]));
  }, []);

  const fetchList = async (page: number) => {
    // "Not analyzed" pages have no audit row, so there is no list to fetch.
    if (filterGradeRef.current === 'not-analyzed') {
      setPages([]);
      setListTotal(0);
      setListPages(1);
      setCurrentPage(1);
      return;
    }
    const params = new URLSearchParams();
    params.set('page', String(page));
    params.set('per_page', String(AUDIT_PER_PAGE));
    const range = gradeToScoreRange(filterGradeRef.current || undefined);
    if (range.minScore !== undefined) params.set('min_score', String(range.minScore));
    if (range.maxScore !== undefined) params.set('max_score', String(range.maxScore));
    if (filterPostTypeRef.current !== 'any') params.set('post_type', filterPostTypeRef.current);
    if (filterPackRef.current) params.set('pack', filterPackRef.current);
    const { search, checker, severity } = listQueryRef.current;
    if (search) params.set('search', search);
    if (checker) params.set('checker_id', checker);
    if (checker && severity) params.set('severity', severity);

    const pagesData = await fetchSeoAuditList(params);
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

      const [queue, stats] = await Promise.all([
        getQueueStats().catch(() => null),
        fetchSeoStats(filterPostTypeRef.current !== 'any' ? filterPostTypeRef.current : undefined).catch(() => null),
      ]);

      if (queue) setQueueStats(queue);
      if (stats) setSeoStats(stats);
    } catch (err) {
      setError(toUserApiMessage(err, 'seo-audit'));
      console.error('SEO Audit error:', err);
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  };

  // Start / stop the audit progress poll (every 3 s while the queue is active).
  // While pages are pending it POSTs process-batch (~3 pages on the server);
  // when only cron-held pages remain it reads the stats.
  const startBatchPolling = useCallback(() => {
    if (batchTimerRef.current) return; // already running

    let inFlight = false;
    const tick = async () => {
      // A batch can take longer than the interval: never send a second one
      // while the first is still running (it would audit the same pages twice).
      if (inFlight) return;
      inFlight = true;
      try {
        // Only pages still waiting need this screen's help; while cron is
        // already working the last ones, read the stats instead.
        let stats: QueueStats;
        if (pendingRef.current > 0) {
          const result = await processBatch();
          stats = result.stats;
          setRecentCompleted(result.recent_completed);
        } else {
          stats = await getQueueStats();
        }
        pendingRef.current = stats.pending;
        setQueueStats(stats);

        const active = stats.pending + stats.processing;
        if (active === 0) {
          // Queue drained — stop polling and refresh page data.
          stopBatchPolling();
          fetchData(currentPageRef.current);
        }
      } catch (err) {
        console.error('Batch processing error:', err);
      } finally {
        inFlight = false;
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

  // Reload list from page 1 when filters change. A filter change must not stop the audit
  // progress poll: it drives the queue on hosts with slow cron, and it only restarts when the
  // queue counts change.
  useEffect(() => {
    setLoading(true);
    fetchData(1);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [filterGrade, filterPostType, filterPack, debouncedSearch, checkerFilter, checkerSeverity]);

  // Stop polling when the screen unmounts.
  useEffect(() => () => stopBatchPolling(), [stopBatchPolling]);

  // When queueStats becomes available (from fetchData), start polling if active.
  useEffect(() => {
    if (queueStats && (queueStats.pending > 0 || queueStats.processing > 0)) {
      pendingRef.current = queueStats.pending;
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
      const { queued } = await triggerSiteAudit();

      setAuditSuccess(sprintf(_x('Queued %s pages — processing now...', '%s: queued count', 'digispot-ai'), queued));

      // Start active batch processing immediately so progress moves at once.
      startBatchPolling();
    } catch (err) {
      setError(toUserApiMessage(err, 'seo-audit'));
      console.error('Site audit error:', err);
    } finally {
      setTriggeringAudit(false);
    }
  };

  // Stop: drop the pages still waiting. Pages being audited right now finish
  // and the poll picks them up; everything else keeps its previous results.
  const handleCancelSiteAudit = async () => {
    setError(null);
    try {
      const { cancelled, stats } = await cancelSiteAudit();
      setQueueStats(stats);
      if (stats.pending + stats.processing === 0) {
        stopBatchPolling();
        fetchData(currentPageRef.current);
      }
      setAuditSuccess(
        sprintf(
          _n('Audit stopped. %s page was taken off the queue.', 'Audit stopped. %s pages were taken off the queue.', cancelled, 'digispot-ai'),
          cancelled.toLocaleString(),
        ),
      );
    } catch (err) {
      setError(toUserApiMessage(err, 'seo-audit'));
    }
  };

  const clearIssueFilter = () => {
    const next = new URLSearchParams(searchParams);
    next.delete('checker');
    next.delete('severity');
    next.delete('label');
    setSearchParams(next, { replace: true });
  };

  const clearAllFilters = () => {
    setFilterGrade('');
    setFilterPostType('any');
    setFilterPack('');
    setSearchQuery('');
    setDebouncedSearch('');
    if (checkerFilter) clearIssueFilter();
  };

  const notAnalyzedCount = seoStats?.not_analyzed ?? 0;
  const hasFilters =
    !!filterGrade || filterPostType !== 'any' || !!filterPack || !!debouncedSearch || !!checkerFilter;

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
        title={__('SEO Audit', 'digispot-ai')}
        description={__('Analyze and optimize your content for search engines', 'digispot-ai')}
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
              title={__('Run SEO audit on all published posts and pages', 'digispot-ai')}
            >
              <Target size={14} className={`mr-1.5 ${triggeringAudit ? 'animate-spin' : ''}`} />
              {triggeringAudit ? __('Starting audit…', 'digispot-ai') : __('Run site audit', 'digispot-ai')}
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
              {__('Refresh', 'digispot-ai')}
            </button>
          </>
        }
      />

      {/* Site health — site-wide checks (HTTPS, sitemap, analytics), checked
          once instead of on every page below. Full detail lives on the
          Dashboard; this is a one-line pointer to it. */}
      <SiteHealthCard compact />

      {/* Queue Status Banner */}
      {queueStats && (queueStats.pending > 0 || queueStats.processing > 0) && (
        <QueueStatus stats={queueStats} recentCompleted={recentCompleted} onCancel={handleCancelSiteAudit} />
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
            <div key={i} className="bg-white rounded-card border border-gray-200 shadow-card p-5">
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
        <div className="bg-white rounded-card border border-gray-200 shadow-card overflow-hidden">
          <EmptyState
            icon={<Target size={40} />}
            title={__('No pages analyzed yet', 'digispot-ai')}
            description={__('Run a site audit to score your published posts and pages. Results will appear here as the queue processes each page.', 'digispot-ai')}
            action={
              <button
                type="button"
                onClick={handleTriggerSiteAudit}
                disabled={triggeringAudit}
                className="inline-flex items-center gap-1.5 rounded-md bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600 disabled:opacity-60"
              >
                <Target size={16} className={triggeringAudit ? 'animate-spin' : ''} />
                {triggeringAudit ? __('Starting audit…', 'digispot-ai') : __('Run site audit', 'digispot-ai')}
              </button>
            }
          />
        </div>
      ) : (
        <div className="space-y-4">
          <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
            <StatCard
              label={__('Average Score', 'digispot-ai')}
              value={siteStats.avgScore}
              sub={sprintf(_x('%s pages analyzed', '%s: total', 'digispot-ai'), siteStats.total)}
              icon={<Gauge size={20} />}
              tone={siteStats.avgScore >= 80 ? 'green' : siteStats.avgScore >= 60 ? 'yellow' : 'red'}
              active={filterGrade === ''}
              onClick={() => {
                setFilterGrade('');
              }}
            />
            <StatCard
              label={__('Excellent (80+)', 'digispot-ai')}
              value={siteStats.excellent}
              sub={__('Click to filter', 'digispot-ai')}
              icon={<CheckCircle size={20} />}
              tone="green"
              active={filterGrade === 'excellent'}
              onClick={() => {
                const next = filterGrade === 'excellent' ? '' : 'excellent';
                setFilterGrade(next);
              }}
            />
            <StatCard
              label={__('Needs Work (40-59)', 'digispot-ai')}
              value={siteStats.needsWork}
              sub={__('Click to filter', 'digispot-ai')}
              icon={<AlertTriangle size={20} />}
              tone="yellow"
              active={filterGrade === 'needs-improvement'}
              onClick={() => {
                const next = filterGrade === 'needs-improvement' ? '' : 'needs-improvement';
                setFilterGrade(next);
              }}
            />
            <StatCard
              label={__('Critical Issues', 'digispot-ai')}
              value={siteStats.criticalIssues}
              sub={siteStats.criticalIssues > 0 ? __('Click to see and fix them', 'digispot-ai') : __('Nothing critical right now', 'digispot-ai')}
              icon={<AlertTriangle size={20} />}
              tone={siteStats.criticalIssues > 0 ? 'red' : 'green'}
              onClick={siteStats.criticalIssues > 0 ? () => navigate('/seo-audit/issues') : undefined}
            />
          </div>

          {/* Score distribution bar */}
          <div className="bg-white rounded-card border border-gray-200 shadow-card px-5 py-4">
            <div className="flex items-center justify-between mb-2">
              <p className="text-xs font-semibold text-gray-700 uppercase tracking-wide flex items-center gap-1.5">
                <TrendingUp size={13} className="text-gray-400" />
                {__('Score distribution', 'digispot-ai')}
              </p>
              <p className="text-2xs text-gray-500 font-medium">{sprintf(_x('%s total pages', '%s: total', 'digispot-ai'), siteStats.total)}</p>
            </div>
            <div className="flex h-2.5 w-full overflow-hidden rounded-full bg-gray-100 cursor-pointer">
              {siteStats.excellent > 0 && (
                <div
                  className="bg-green-500 hover:opacity-90 transition-opacity"
                  style={{ width: `${(siteStats.excellent / siteStats.total) * 100}%` }}
                  title={sprintf(_x('%s excellent (80+) — Click to filter', '%s: excellent', 'digispot-ai'), siteStats.excellent)}
                  onClick={() => {
                    setFilterGrade('excellent');
                  }}
                />
              )}
              {siteStats.good > 0 && (
                <div
                  className="bg-blue-400 hover:opacity-90 transition-opacity"
                  style={{ width: `${(siteStats.good / siteStats.total) * 100}%` }}
                  title={sprintf(_x('%s good (60-79) — Click to filter', '%s: good', 'digispot-ai'), siteStats.good)}
                  onClick={() => {
                    setFilterGrade('good');
                  }}
                />
              )}
              {siteStats.needsWork > 0 && (
                <div
                  className="bg-yellow-400 hover:opacity-90 transition-opacity"
                  style={{ width: `${(siteStats.needsWork / siteStats.total) * 100}%` }}
                  title={sprintf(_x('%s needs work (40-59) — Click to filter', '%s: needs work', 'digispot-ai'), siteStats.needsWork)}
                  onClick={() => {
                    setFilterGrade('needs-improvement');
                  }}
                />
              )}
              {siteStats.critical > 0 && (
                <div
                  className="bg-red-500 hover:opacity-90 transition-opacity"
                  style={{ width: `${(siteStats.critical / siteStats.total) * 100}%` }}
                  title={sprintf(_x('%s poor (<40) — Click to filter', '%s: critical', 'digispot-ai'), siteStats.critical)}
                  onClick={() => {
                    setFilterGrade('poor');
                  }}
                />
              )}
            </div>
            <div className="mt-2.5 flex flex-wrap gap-x-4 gap-y-1.5 text-xs text-gray-600">
              <button
                type="button"
                onClick={() => {
                  setFilterGrade(filterGrade === 'excellent' ? '' : 'excellent');
                }}
                className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded transition-colors ${
                  filterGrade === 'excellent' ? 'bg-green-100 font-semibold text-green-800' : 'hover:bg-gray-100'
                }`}
              >
                <span className="h-2 w-2 rounded-full bg-green-500" /> {sprintf(_x('Excellent (%s)', '%s: excellent', 'digispot-ai'), siteStats.excellent)}
              </button>
              <button
                type="button"
                onClick={() => {
                  setFilterGrade(filterGrade === 'good' ? '' : 'good');
                }}
                className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded transition-colors ${
                  filterGrade === 'good' ? 'bg-brand-100 font-semibold text-brand-800' : 'hover:bg-gray-100'
                }`}
              >
                <span className="h-2 w-2 rounded-full bg-blue-400" /> {sprintf(_x('Good (%s)', '%s: good', 'digispot-ai'), siteStats.good)}
              </button>
              <button
                type="button"
                onClick={() => {
                  setFilterGrade(filterGrade === 'needs-improvement' ? '' : 'needs-improvement');
                }}
                className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded transition-colors ${
                  filterGrade === 'needs-improvement' ? 'bg-yellow-100 font-semibold text-yellow-800' : 'hover:bg-gray-100'
                }`}
              >
                <span className="h-2 w-2 rounded-full bg-yellow-400" /> {sprintf(_x('Needs work (%s)', '%s: needs work', 'digispot-ai'), siteStats.needsWork)}
              </button>
              <button
                type="button"
                onClick={() => {
                  setFilterGrade(filterGrade === 'poor' ? '' : 'poor');
                }}
                className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded transition-colors ${
                  filterGrade === 'poor' ? 'bg-red-100 font-semibold text-red-800' : 'hover:bg-gray-100'
                }`}
              >
                <span className="h-2 w-2 rounded-full bg-red-500" /> {sprintf(_x('Poor (%s)', '%s: critical', 'digispot-ai'), siteStats.critical)}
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
              <h2 className="text-sm font-semibold text-gray-900">{__('Top Issues', 'digispot-ai')}</h2>
              <p className="text-xs text-gray-500 mt-1">
                {__('Issues found during audit. Open the fix workspace to apply AI fixes in bulk.', 'digispot-ai')}
              </p>
            </div>
            <Link
              to="/seo-audit/issues"
              className="inline-flex items-center gap-1.5 rounded-lg bg-brand-500 px-3 py-2 text-xs font-semibold text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-blue-600/25 hover:ring-2 hover:ring-blue-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 shadow-xs"
            >
              <Sparkles size={14} />
              {__('Open Issues', 'digispot-ai')}
              <ChevronRight size={14} />
            </Link>
          </div>
          <TopIssuesList limit={5} />
        </div>
      )}

      {/* All Pages — heading + inline filters */}
      <div className="flex flex-wrap items-center justify-between gap-3 pt-2">
        <h2 className="text-sm font-semibold text-gray-900">{__('All Pages', 'digispot-ai')}</h2>
        <div className="flex flex-wrap items-center gap-2 w-full sm:w-auto">
          <SearchInput
            containerClassName="w-full sm:w-64"
            value={searchQuery}
            onChange={setSearchQuery}
            placeholder={__('Search pages by title or URL', 'digispot-ai')}
            aria-label={__('Search pages', 'digispot-ai')}
            className="h-8 border-gray-300"
          />
          <AppSelect
            size="sm"
            value={filterGrade}
            onChange={(v) => setFilterGrade(v)}
            aria-label={__('Filter by grade', 'digispot-ai')}
            className="w-auto min-w-[9rem]"
            options={[
              { value: '', label: __('All Grades', 'digispot-ai') },
              { value: 'excellent', label: __('Excellent (80+)', 'digispot-ai') },
              { value: 'good', label: __('Good (60–79)', 'digispot-ai') },
              { value: 'needs-improvement', label: __('Needs work (40–59)', 'digispot-ai') },
              { value: 'poor', label: __('Poor (<40)', 'digispot-ai') },
              ...(notAnalyzedCount > 0 || filterGrade === 'not-analyzed'
                ? [{ value: 'not-analyzed', label: sprintf(_x('Not analyzed (%s)', '%s: not analyzed count', 'digispot-ai'), notAnalyzedCount) }]
                : []),
            ]}
          />
          <AppSelect
            size="sm"
            value={filterPostType}
            onChange={(v) => setFilterPostType(v)}
            aria-label={__('Filter by post type', 'digispot-ai')}
            className="w-auto min-w-[8rem]"
            options={[
              { value: 'any', label: __('All Types', 'digispot-ai') },
              { value: 'post', label: __('Posts', 'digispot-ai') },
              { value: 'page', label: __('Pages', 'digispot-ai') },
              ...(window.digispotAiData?.woocommerce ? [{ value: 'product', label: __('Products', 'digispot-ai') }] : []),
            ]}
          />
          {packs.length > 0 && (
            <AppSelect
              size="sm"
              value={filterPack}
              onChange={(v) => setFilterPack(v)}
              aria-label={__('Filter by pack', 'digispot-ai')}
              className="w-auto min-w-[8rem]"
              options={[
                { value: '', label: __('All Packs', 'digispot-ai') },
                ...packs.map((p) => ({ value: p.id, label: p.label })),
              ]}
            />
          )}
          {hasFilters && (
            <button
              type="button"
              onClick={clearAllFilters}
              className="px-3 py-1.5 text-sm font-medium text-brand-600 hover:text-brand-700 hover:bg-brand-50 rounded-md transition-colors"
            >
              {__('Clear filters', 'digispot-ai')}
            </button>
          )}
        </div>
      </div>

      {checkerFilter && (
        <div
          className="flex items-center gap-2 rounded-md border border-brand-200 bg-brand-50 px-3 py-2 text-xs text-gray-800"
          data-testid="issue-filter-chip"
        >
          <Filter size={13} className="text-brand-600 shrink-0" aria-hidden />
          <span className="flex-1 min-w-0">
            {interpolate(sprintf(_x('Showing pages with: <strong>%s</strong>', '%s: checker label', 'digispot-ai'), checkerLabel), { strong: (c) => <strong>{c}</strong> })}
          </span>
          <button
            type="button"
            onClick={clearIssueFilter}
            className="inline-flex items-center gap-1 rounded px-2 py-1 text-2xs font-semibold text-brand-700 hover:bg-brand-100"
          >
            <X size={12} aria-hidden /> {__('Clear', 'digispot-ai')}
          </button>
        </div>
      )}

      {/* Pages List */}
      {filterGrade === 'not-analyzed' ? (
        <div className="bg-white rounded-card border border-gray-200 shadow-card overflow-hidden">
          <EmptyState
            icon={<BarChart3 size={40} />}
            title={sprintf(_nx('%s page has no score yet', '%s pages have no score yet', notAnalyzedCount, '%s: not analyzed count', 'digispot-ai'), notAnalyzedCount)}
            description={__('Run a site audit to check their titles, descriptions, headings, images and technical basics.', 'digispot-ai')}
            action={
              <button
                type="button"
                onClick={handleTriggerSiteAudit}
                disabled={triggeringAudit}
                className="inline-flex items-center gap-1.5 rounded-md bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600 disabled:opacity-60"
              >
                <Target size={16} className={triggeringAudit ? 'animate-spin' : ''} />
                {triggeringAudit ? __('Starting audit…', 'digispot-ai') : __('Run site audit', 'digispot-ai')}
              </button>
            }
          />
        </div>
      ) : (
        <SeoPagesList
          pages={pages}
          loading={loading}
          onRefresh={() => fetchData(currentPageRef.current)}
          hasFilters={hasFilters}
          onClearFilters={clearAllFilters}
          onRunAudit={handleTriggerSiteAudit}
          runningAudit={triggeringAudit}
          activePack={filterPack ? packs.find((p) => p.id === filterPack)?.label : undefined}
          total={listTotal}
          demand={demand}
        />
      )}

      {listPages > 1 && (
        <div className="flex items-center justify-between bg-white border border-gray-200 rounded-card shadow-card px-4 py-3">
          <span className="text-sm text-gray-600">
            {sprintf(_nx('Page %1$s of %2$s · %3$s page', 'Page %1$s of %2$s · %3$s pages', listTotal, '%1$s: current page, %2$s: list pages, %3$s: list total', 'digispot-ai'), currentPage, listPages, listTotal)}
          </span>
          <div className="flex items-center gap-1">
            <button
              type="button"
              onClick={() => fetchData(currentPage - 1)}
              disabled={currentPage <= 1 || loading}
              className="inline-flex items-center gap-1 rounded-md border border-gray-300 px-2.5 py-1.5 text-sm text-gray-700 disabled:cursor-not-allowed disabled:opacity-40 hover:bg-gray-50"
            >
              <ChevronLeft size={14} /> {__('Prev', 'digispot-ai')}
            </button>
            <button
              type="button"
              onClick={() => fetchData(currentPage + 1)}
              disabled={currentPage >= listPages || loading}
              className="inline-flex items-center gap-1 rounded-md border border-gray-300 px-2.5 py-1.5 text-sm text-gray-700 disabled:cursor-not-allowed disabled:opacity-40 hover:bg-gray-50"
            >
              {__('Next', 'digispot-ai')} <ChevronRight size={14} />
            </button>
          </div>
        </div>
      )}
    </div>
  );
};

export default SeoAudit;
