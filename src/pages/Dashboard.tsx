import React, { useEffect, useState } from 'react';
import { BarChart, RefreshCw } from 'lucide-react';
import { useApp } from '../context/AppContext';
import { useGoogleConnectionStatus } from '../hooks/useGoogleConnectionStatus';
import { processBatch, QueueStats } from '../api/auditQueueApi';
import { fetchSeoStats, SeoStats } from '../api/fetchPages';
import SetupChecklist from '../components/SetupChecklist';
import SetupWelcomeBanner from '../components/SetupWelcomeBanner';
import { PageHeader } from '../components/ui/page-header';
import TopIssuesList from '../components/TopIssuesList';
import { MigrationBanner } from '../components/MigrationBanner';
import { RecentFixesWidget } from '../components/dashboard/RecentFixesWidget';
import DashboardPriorityHero from '../components/dashboard/DashboardPriorityHero';
import DashboardSkeleton from '../components/dashboard/DashboardSkeleton';
import HealthOverview from '../components/dashboard/HealthOverview';
import TrafficOverview from '../components/dashboard/TrafficOverview';
import TopKeywordsWidget from '../components/dashboard/TopKeywordsWidget';
import TopPagesWidget from '../components/dashboard/TopPagesWidget';
import OpportunitiesWidget from '../components/dashboard/OpportunitiesWidget';
import TechnicalHealthWidget from '../components/dashboard/TechnicalHealthWidget';
import { CloudUpgradeCard } from '../components/dashboard/CloudUpgradeCard';
import AppNotice from '../components/ui/app-notice';

const Dashboard: React.FC = () => {
  const { siteScore, loading, error, refreshData } = useApp();
  const { status: googleStatus } = useGoogleConnectionStatus();
  const [queueStats, setQueueStats] = useState<QueueStats | null>(null);
  const [seoStats, setSeoStats] = useState<SeoStats | null>(null);

  useEffect(() => {
    fetchSeoStats().then(setSeoStats).catch(() => setSeoStats(null));
  }, []);

  useEffect(() => {
    let timer: ReturnType<typeof setInterval> | undefined;
    let prevActive = 0;

    const tick = async () => {
      try {
        const result = await processBatch();
        setQueueStats(result.stats);
        const active = result.stats.pending + result.stats.processing;
        if (prevActive > 0 && active === 0) {
          refreshData();
          fetchSeoStats().then(setSeoStats).catch(() => {});
        }
        prevActive = active;
        if (active === 0 && timer) {
          clearInterval(timer);
          timer = undefined;
        }
      } catch {
        // best-effort
      }
    };

    tick();
    timer = setInterval(tick, 3000);
    return () => {
      if (timer) clearInterval(timer);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const auditInProgress = !!queueStats && queueStats.pending + queueStats.processing > 0;
  const hasScores = !!siteScore && Number(siteScore.checkedPages) > 0;

  const handleRefresh = () => {
    refreshData();
    fetchSeoStats().then(setSeoStats).catch(() => {});
  };

  return (
    <div className="space-y-4">
      <PageHeader
        title="Dashboard"
        description="What to fix next — health, traffic, and technical SEO"
        icon={<BarChart size={16} />}
        className="mb-0"
        actions={
          <button
            onClick={handleRefresh}
            disabled={loading}
            className={`flex items-center px-2.5 py-1 rounded-md text-xs font-medium transition-colors ${
              loading
                ? 'bg-gray-200 text-gray-500 cursor-not-allowed'
                : 'bg-white border border-gray-300 text-gray-700 hover:bg-gray-50'
            }`}
          >
            <RefreshCw size={14} className={`mr-1 ${loading ? 'animate-spin' : ''}`} />
            Refresh
          </button>
        }
      />

      <MigrationBanner />

      <SetupWelcomeBanner />
      <SetupChecklist />

      {error && (
        <AppNotice variant="error" title="Could not load dashboard" message={error} />
      )}

      {loading && !siteScore ? (
        <DashboardSkeleton />
      ) : (
        <>
          <HealthOverview
            siteScore={siteScore}
            seoStats={seoStats}
            hasScores={hasScores}
            auditInProgress={auditInProgress}
            queueStats={queueStats}
          />

          <DashboardPriorityHero
            auditInProgress={auditInProgress}
            hasScores={hasScores}
            queueStats={queueStats}
            seoStats={seoStats}
            gscConnected={googleStatus.gsc}
            ga4Connected={googleStatus.analytics}
          />

          <TrafficOverview />

          <div className="grid grid-cols-1 lg:grid-cols-2 gap-2.5">
            <TopIssuesList limit={6} />
            <OpportunitiesWidget />
          </div>

          <div className="grid grid-cols-1 md:grid-cols-3 gap-2.5">
            <TopKeywordsWidget />
            <TopPagesWidget />
            <TechnicalHealthWidget />
          </div>

          <CloudUpgradeCard />

          <RecentFixesWidget />
        </>
      )}
    </div>
  );
};

export default Dashboard;
