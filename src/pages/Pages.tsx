import React, { useEffect, useState, useCallback, useRef } from 'react';
import { FileText, RefreshCw, Info, CheckCircle2, AlertTriangle, XCircle, BarChart3, X, ChevronLeft, ChevronRight, Filter, Sparkles } from 'lucide-react';
import { Link, useSearchParams } from 'react-router-dom';
import { SearchInput } from '../components/ui/search-input';
import PageTable from '../components/PageTable';
import { PageHeader } from '../components/ui/page-header';
import { EmptyState } from '../components/ui/empty-state';
import { processBatch } from '../api/auditQueueApi';
import { getAPIBase, getDefaultHeaders } from '../api/apiConfig';
import { fetchPagesPaged, fetchSeoStats, SeoStats } from '../api/fetchPages';
import { readApiErrorMessage, toUserApiMessage } from '../api/apiErrors';
import { Page } from '../types';
import AppNotice from '../components/ui/app-notice';

const PER_PAGE = 25;

const Pages: React.FC = () => {
  const [searchParams, setSearchParams] = useSearchParams();

  // Server-driven page data (one page at a time).
  const [items, setItems] = useState<Page[]>([]);
  const [total, setTotal] = useState(0);
  const [totalPages, setTotalPages] = useState(1);
  const [currentPage, setCurrentPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  // Aggregate site-wide stats for the cards (correct at any page count).
  const [stats, setStats] = useState<SeoStats | null>(null);

  const [refreshing, setRefreshing] = useState(false);
  const [queuePending, setQueuePending] = useState(false);

  // Filters
  const [gradeFilter, setGradeFilter] = useState(searchParams.get('grade') || 'all');
  const [postTypeFilter, setPostTypeFilter] = useState('all');
  const [searchQuery, setSearchQuery] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');

  // Checker/issue deep-link filter (from the SEO-audit issues list).
  const checkerFilter = searchParams.get('checker');
  const checkerSeverity = searchParams.get('severity');
  const checkerLabel = searchParams.get('label') || checkerFilter || '';
  const [checkerPostIds, setCheckerPostIds] = useState<Set<number> | null>(null);
  const [checkerFilterError, setCheckerFilterError] = useState<string | null>(null);

  // Debounce the search box
  useEffect(() => {
    const t = setTimeout(() => setDebouncedSearch(searchQuery.trim()), 350);
    return () => clearTimeout(t);
  }, [searchQuery]);

  // Load affected-page IDs when a checker filter is active
  useEffect(() => {
    if (!checkerFilter) {
      setCheckerPostIds(null);
      setCheckerFilterError(null);
      return;
    }
    let cancelled = false;
    (async () => {
      try {
        setCheckerFilterError(null);
        const severityParam = checkerSeverity ? `&severity=${encodeURIComponent(checkerSeverity)}` : '';
        const ids = new Set<number>();
        let page = 1;
        let totalIds = Infinity;
        while (ids.size < totalIds && page <= 50) {
          const res = await fetch(
            `${getAPIBase()}/seo-audit/pages/by-issue?checker_id=${encodeURIComponent(checkerFilter)}${severityParam}&per_page=100&page=${page}`,
            { headers: getDefaultHeaders() }
          );
          if (!res.ok) {
            throw new Error(await readApiErrorMessage(res, 'issues'));
          }
          const data = await res.json();
          const rows: any[] = data.items || [];
          rows.forEach((i) => ids.add(Number(i.id ?? i.post_id)));
          totalIds = Number(data.total) || ids.size;
          if (rows.length === 0) break;
          page++;
        }
        if (!cancelled) setCheckerPostIds(ids);
      } catch (e) {
        console.error('Failed to load affected pages for checker filter:', e);
        if (!cancelled) {
          setCheckerPostIds(null);
          setCheckerFilterError('Could not load the affected-pages list — showing all pages.');
        }
      }
    })();
    return () => { cancelled = true; };
  }, [checkerFilter, checkerSeverity]);

  const requestSeq = useRef(0);

  const loadPages = useCallback(async (page: number) => {
    const seq = ++requestSeq.current;
    setLoading(true);
    setError(null);

    if (gradeFilter === 'not-analyzed') {
      setItems([]);
      setLoading(false);
      return;
    }
    try {
      const grade = gradeFilter !== 'all' ? gradeFilter : undefined;

      if (checkerFilter && !checkerFilterError && checkerPostIds) {
        const matches: Page[] = [];
        let p = 1;
        let pages = 1;
        do {
          const res = await fetchPagesPaged({ page: p, perPage: 100, grade, postType: postTypeFilter !== 'all' ? postTypeFilter : undefined });
          if (seq !== requestSeq.current) return;
          pages = Math.max(1, res.pages);
          for (const row of res.items) {
            if (checkerPostIds.has(row.id)) matches.push(row);
          }
          p++;
        } while (p <= pages && p <= 100);
        
        const q = debouncedSearch.toLowerCase();
        const filtered = q ? matches.filter((m) => m.title.toLowerCase().includes(q) || (m.url || '').toLowerCase().includes(q)) : matches;
        setItems(filtered);
        setTotal(filtered.length);
        setTotalPages(1);
        setCurrentPage(1);
        return;
      }

      const res = await fetchPagesPaged({
        page,
        perPage: PER_PAGE,
        search: debouncedSearch || undefined,
        grade,
        postType: postTypeFilter !== 'all' ? postTypeFilter : undefined,
      });
      if (seq !== requestSeq.current) return;
      setItems(res.items);
      setTotal(res.total);
      setTotalPages(Math.max(1, res.pages));
      setCurrentPage(res.page);
    } catch (e: any) {
      if (seq !== requestSeq.current) return;
      console.error('Failed to load pages:', e);
      setError(toUserApiMessage(e, 'pages'));
      setItems([]);
    } finally {
      if (seq === requestSeq.current) setLoading(false);
    }
  }, [gradeFilter, postTypeFilter, debouncedSearch, checkerFilter, checkerFilterError, checkerPostIds]);

  useEffect(() => {
    loadPages(1);
  }, [loadPages]);

  const loadStats = useCallback(() => {
    fetchSeoStats(postTypeFilter !== 'all' ? postTypeFilter : undefined)
      .then(setStats)
      .catch((e) => console.error('Failed to load SEO stats:', e));
  }, [postTypeFilter]);
  useEffect(() => { loadStats(); }, [loadStats]);

  const loadPagesRef = useRef(loadPages);
  const loadStatsRef = useRef(loadStats);
  const currentPageRef = useRef(currentPage);
  useEffect(() => { loadPagesRef.current = loadPages; }, [loadPages]);
  useEffect(() => { loadStatsRef.current = loadStats; }, [loadStats]);
  useEffect(() => { currentPageRef.current = currentPage; }, [currentPage]);

  useEffect(() => {
    const grade = searchParams.get('grade');
    if (!grade) return;
    const slug = grade === 'needs_improvement' ? 'needs-improvement' : grade;
    setGradeFilter(slug);
  }, [searchParams]);

  const prevActive = useRef(0);
  useEffect(() => {
    let timer: ReturnType<typeof setInterval> | undefined;
    const tick = async () => {
      try {
        const result = await processBatch();
        const active = result.stats.pending + result.stats.processing;
        setQueuePending(active > 0);
        if (prevActive.current > 0 && active === 0) {
          loadPagesRef.current(currentPageRef.current);
          loadStatsRef.current();
        }
        prevActive.current = active;
        if (active === 0 && timer) { clearInterval(timer); timer = undefined; }
      } catch { /* best-effort */ }
    };
    tick();
    timer = setInterval(tick, 3000);
    return () => { if (timer) clearInterval(timer); };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const handleRefresh = async () => {
    setRefreshing(true);
    await Promise.all([loadPages(currentPage), loadStats()]);
    setTimeout(() => setRefreshing(false), 400);
  };

  const clearAllFilters = () => {
    setGradeFilter('all');
    setPostTypeFilter('all');
    setSearchQuery('');
    setSearchParams({});
  };

  const clearCheckerFilter = () => {
    const next = new URLSearchParams(searchParams);
    next.delete('checker');
    next.delete('severity');
    next.delete('label');
    setSearchParams(next);
  };

  const pageStats = {
    excellent: stats?.excellent ?? 0,
    good: stats?.good ?? 0,
    needsWork: stats?.needs_improvement ?? 0,
    poor: stats?.poor ?? 0,
    notAnalyzed: stats?.not_analyzed ?? 0,
    total: stats?.total ?? 0,
  };

  const setGrade = (g: string) => {
    setGradeFilter((prev) => {
      const next = prev === g ? 'all' : g;
      const params = new URLSearchParams(searchParams);
      if (next === 'all') params.delete('grade');
      else params.set('grade', next);
      setSearchParams(params, { replace: true });
      return next;
    });
  };

  const hasActiveFilters = gradeFilter !== 'all' || postTypeFilter !== 'all' || !!searchQuery || !!checkerFilter;

  const filteredEmptyState = hasActiveFilters
    ? {
        title: 'No pages match your active filters',
        description: checkerFilter
          ? `No pages currently match the "${checkerLabel}" issue filter.`
          : 'Try adjusting your score filter, post type, or search terms.',
        action: (
          <button
            type="button"
            onClick={checkerFilter ? clearCheckerFilter : clearAllFilters}
            className="inline-flex items-center rounded-lg bg-brand-500 px-4 py-2 text-xs font-semibold text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs shadow-xs transition-all duration-150 cursor-pointer"
          >
            {checkerFilter ? 'Clear issue filter' : 'Reset all filters'}
          </button>
        ),
      }
    : undefined;

  return (
    <div className="space-y-4 max-w-full mx-auto">
      <PageHeader
        title="Pages & Content Index"
        description="Comprehensive directory of all site pages with on-page SEO scores, crawl statuses, and fix workflows"
        icon={<FileText size={16} />}
        actions={
          <div className="flex items-center gap-2">
            <Link
              to="/ai-seo"
              className="hidden sm:inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md text-xs font-semibold bg-brand-50 text-brand-700 hover:bg-brand-100 border border-brand-200/80 transition-colors"
            >
              <Sparkles size={13} />
              AI Fixes
            </Link>
            <button
              onClick={handleRefresh}
              disabled={loading || refreshing}
              className={`flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold transition-all duration-150 shadow-2xs ${
                loading || refreshing
                  ? 'bg-gray-100 text-gray-400 cursor-not-allowed border border-gray-200'
                  : 'bg-white border border-gray-300/80 text-gray-700 hover:bg-gray-50 hover:text-gray-900'
              }`}
            >
              <RefreshCw size={13} className={loading || refreshing ? 'animate-spin' : ''} />
              Refresh
            </button>
          </div>
        }
      />

      {error && (
        <AppNotice variant="error" title="Could not load pages" message={error} />
      )}

      {/* Interactive Quality Filter Cards */}
      <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-2.5">
        <ScoreGradeCard
          label="Excellent"
          count={pageStats.excellent}
          subtext="Score 80-100"
          icon={<CheckCircle2 size={18} className="text-emerald-500" />}
          active={gradeFilter === 'excellent'}
          tone="emerald"
          onClick={() => setGrade('excellent')}
        />
        <ScoreGradeCard
          label="Good"
          count={pageStats.good}
          subtext="Score 60-79"
          icon={<CheckCircle2 size={18} className="text-brand-500" />}
          active={gradeFilter === 'good'}
          tone="blue"
          onClick={() => setGrade('good')}
        />
        <ScoreGradeCard
          label="Needs Work"
          count={pageStats.needsWork}
          subtext="Score 40-59"
          icon={<AlertTriangle size={18} className="text-amber-500" />}
          active={gradeFilter === 'needs-improvement'}
          tone="amber"
          onClick={() => setGrade('needs-improvement')}
        />
        <ScoreGradeCard
          label="Poor"
          count={pageStats.poor}
          subtext="Score <40"
          icon={<XCircle size={18} className="text-rose-500" />}
          active={gradeFilter === 'poor'}
          tone="rose"
          onClick={() => setGrade('poor')}
        />
        <ScoreGradeCard
          label="Not Analyzed"
          count={pageStats.notAnalyzed}
          subtext="No score yet"
          icon={<BarChart3 size={18} className="text-gray-400" />}
          active={gradeFilter === 'not-analyzed'}
          tone="gray"
          onClick={() => setGrade('not-analyzed')}
        />
      </div>

      {/* Checker-filter active badge */}
      {checkerFilter && (
        <div className="flex items-center gap-2 rounded-xl border border-brand-200 bg-brand-50/80 px-3.5 py-2.5 text-xs text-brand-900 shadow-2xs">
          <Info size={15} className="text-brand-600 shrink-0" />
          <span className="flex-1">
            Filtered by issue: <strong>{checkerLabel}</strong>
            {checkerFilterError ? ` — ${checkerFilterError}` : ''}
          </span>
          <button
            onClick={clearCheckerFilter}
            className="inline-flex items-center gap-1 text-2xs font-semibold px-2 py-1 rounded bg-brand-100 hover:bg-blue-200 text-brand-800 transition-colors"
          >
            <X size={12} /> Clear Filter
          </button>
        </div>
      )}

      {/* Modern Filter Toolbar */}
      <div className="bg-white rounded-xl shadow-xs border border-gray-200/90 p-3.5 space-y-3">
        <div className="flex flex-col sm:flex-row items-stretch sm:items-center gap-3">
          {/* Search Box */}
          <SearchInput
            containerClassName="flex-1"
            value={searchQuery}
            onChange={setSearchQuery}
            placeholder="Search pages by title or URL path..."
            className="border-gray-300 bg-gray-50/50 focus:bg-white"
            aria-label="Search pages"
          />

          {/* Post Type Selector */}
          <div className="w-full sm:w-44 flex items-center gap-2">
            <Filter size={14} className="text-gray-400 shrink-0 hidden sm:inline" />
            <select
              value={postTypeFilter}
              onChange={(e) => setPostTypeFilter(e.target.value)}
              className="w-full py-2 px-2.5 text-xs border border-gray-300 rounded-lg bg-gray-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-500/20 focus:border-brand-500 font-medium text-gray-700"
            >
              <option value="all">All Content Types</option>
              <option value="post">Posts</option>
              <option value="page">Pages</option>
            </select>
          </div>

          {hasActiveFilters && (
            <button
              onClick={clearAllFilters}
              className="px-3 py-2 text-xs font-semibold text-gray-600 hover:text-gray-900 bg-gray-100 hover:bg-gray-200 rounded-lg transition-colors whitespace-nowrap"
            >
              Reset Filters
            </button>
          )}
        </div>

        {/* Results summary pill strip */}
        <div className="flex flex-wrap items-center justify-between gap-2 pt-1 border-t border-gray-100 text-2xs text-gray-500">
          <div className="flex items-center gap-2">
            <span className="font-semibold text-gray-700">
              {gradeFilter === 'not-analyzed'
                ? `${pageStats.notAnalyzed} unanalyzed pages`
                : `Showing ${items.length} of ${total} matching items`}
            </span>
            {gradeFilter !== 'all' && (
              <span className="px-2 py-0.5 rounded-full bg-brand-50 text-brand-700 font-medium border border-brand-100">
                Grade: {gradeFilter === 'needs-improvement' ? 'Needs Work' : gradeFilter}
              </span>
            )}
            {postTypeFilter !== 'all' && (
              <span className="px-2 py-0.5 rounded-full bg-gray-100 text-gray-700 font-medium border border-gray-200">
                Type: {postTypeFilter}
              </span>
            )}
            {debouncedSearch && (
              <span className="px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 font-medium border border-amber-200">
                "{debouncedSearch}"
              </span>
            )}
          </div>

          {totalPages > 1 && !checkerFilter && (
            <span className="text-gray-400">
              Page {currentPage} of {totalPages}
            </span>
          )}
        </div>
      </div>

      {/* Main Table / Unanalyzed View */}
      {gradeFilter === 'not-analyzed' ? (
        <div className="rounded-xl border border-gray-200 bg-white p-6 shadow-xs">
          <EmptyState
            icon={<BarChart3 size={40} className="text-gray-400" />}
            title={`${pageStats.notAnalyzed} pages waiting for analysis`}
            description="These published pages do not have SEO audit scores yet. Running an audit will analyze titles, meta descriptions, headings, images, and technical factors."
            action={
              <Link
                to="/seo-audit"
                className="inline-flex items-center gap-1.5 rounded-lg bg-brand-500 px-4 py-2 text-xs font-semibold text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs shadow-xs transition-all duration-150"
              >
                Run Site Audit Now
              </Link>
            }
          />
        </div>
      ) : (
        <PageTable
          pages={items}
          loading={loading}
          queuePending={queuePending}
          emptyState={filteredEmptyState}
        />
      )}

      {/* Pagination Footer */}
      {!checkerFilter && totalPages > 1 && (
        <div className="flex items-center justify-between rounded-xl border border-gray-200 bg-white px-4 py-3 shadow-xs">
          <span className="text-xs text-gray-600 font-medium">
            Showing page <strong>{currentPage}</strong> of <strong>{totalPages}</strong> ({total} total items)
          </span>
          <div className="flex items-center gap-1.5">
            <button
              onClick={() => loadPages(currentPage - 1)}
              disabled={currentPage <= 1 || loading}
              className="inline-flex items-center gap-1 rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-700 disabled:cursor-not-allowed disabled:opacity-40 hover:bg-gray-50 transition-colors"
            >
              <ChevronLeft size={13} /> Prev
            </button>
            <button
              onClick={() => loadPages(currentPage + 1)}
              disabled={currentPage >= totalPages || loading}
              className="inline-flex items-center gap-1 rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-700 disabled:cursor-not-allowed disabled:opacity-40 hover:bg-gray-50 transition-colors"
            >
              Next <ChevronRight size={13} />
            </button>
          </div>
        </div>
      )}
    </div>
  );
};

function ScoreGradeCard({
  label,
  count,
  subtext,
  icon,
  active,
  tone,
  onClick,
}: {
  label: string;
  count: number;
  subtext: string;
  icon: React.ReactNode;
  active: boolean;
  tone: 'emerald' | 'blue' | 'amber' | 'rose' | 'gray';
  onClick: () => void;
}) {
  const tones = {
    emerald: {
      activeRing: 'border-emerald-500 ring-2 ring-emerald-200/80 bg-emerald-50/30',
      numColor: 'text-emerald-700',
    },
    blue: {
      activeRing: 'border-brand-500 ring-2 ring-blue-200/80 bg-brand-50/30',
      numColor: 'text-brand-700',
    },
    amber: {
      activeRing: 'border-amber-500 ring-2 ring-amber-200/80 bg-amber-50/30',
      numColor: 'text-amber-700',
    },
    rose: {
      activeRing: 'border-rose-500 ring-2 ring-rose-200/80 bg-rose-50/30',
      numColor: 'text-rose-700',
    },
    gray: {
      activeRing: 'border-gray-500 ring-2 ring-gray-200/80 bg-gray-50/50',
      numColor: 'text-gray-700',
    },
  };

  const style = tones[tone];

  return (
    <button
      type="button"
      onClick={onClick}
      className={`rounded-xl border p-3 text-left transition-all duration-150 shadow-2xs hover:shadow-xs bg-white ${
        active ? style.activeRing : 'border-gray-200/90 hover:border-gray-300'
      }`}
    >
      <div className="flex items-center justify-between">
        <div>
          <p className="text-2xs font-semibold text-gray-500 uppercase tracking-wider">{label}</p>
          <p className={`text-xl font-bold tabular-nums leading-tight mt-0.5 ${style.numColor}`}>{count}</p>
          <p className="text-3xs text-gray-400 mt-0.5">{subtext}</p>
        </div>
        <div className="shrink-0 p-1.5 rounded-full bg-gray-50 border border-gray-100">{icon}</div>
      </div>
    </button>
  );
}

export default Pages;
