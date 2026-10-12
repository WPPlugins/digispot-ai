import React, { useEffect, useState } from 'react';
import { BarChart, RefreshCw } from 'lucide-react';
import { useApp } from '../context/AppContext';
import { useGoogleConnectionStatus } from '../hooks/useGoogleConnectionStatus';
import { processBatch, QueueStats } from '../api/auditQueueApi';
import { fetchSeoStats, SeoStats } from '../api/fetchPages';
import { getGSCOpportunityScore, getGSCCannibalization } from '../api/googleApi';
import SetupChecklist from '../components/SetupChecklist';
import SetupWelcomeBanner from '../components/SetupWelcomeBanner';
import { PageHeader } from '../components/ui/page-header';
import TopIssuesList from '../components/TopIssuesList';
import { MigrationBanner } from '../components/migration/MigrationBanner';
import { RecentFixesWidget } from '../components/dashboard/RecentFixesWidget';
import DashboardPriorityHero from '../components/dashboard/DashboardPriorityHero';
import DashboardSkeleton from '../components/dashboard/DashboardSkeleton';
import FeatureSpotlight from '../components/dashboard/FeatureSpotlight';
import HealthOverview from '../components/dashboard/HealthOverview';
import TrafficOverview from '../components/dashboard/TrafficOverview';
import GoogleSearchStatusWidget from '../components/dashboard/GoogleSearchStatusWidget';
import { usePeriod } from '../context/PeriodContext';
import TopKeywordsWidget from '../components/dashboard/TopKeywordsWidget';
import TopPagesWidget from '../components/dashboard/TopPagesWidget';
import OpportunitiesWidget from '../components/dashboard/OpportunitiesWidget';
import TechnicalHealthWidget from '../components/dashboard/TechnicalHealthWidget';
import { ContentSnapshotWidget } from '../components/dashboard/ContentSnapshotWidget';
import SearchDemandWidget from '../components/dashboard/SearchDemandWidget';
import { CloudUpgradeCard } from '../components/dashboard/CloudUpgradeCard';
import { SiteHealthCard } from '../components/audit/SiteHealthCard';
import { DashboardCardSkeleton } from '../components/dashboard/DashboardCard';
import AppNotice from '../components/ui/app-notice';
import { __ } from '@wordpress/i18n';
import { canAccess } from '../lib/access';

const Dashboard: React.FC = () => {
  const { siteScore, loading, error, refreshData } = useApp();
  const { status: googleStatus, loading: googleStatusLoading } = useGoogleConnectionStatus();
  const { period } = usePeriod();
  const [queueStats, setQueueStats] = useState<QueueStats | null>(null);
  const [seoStats, setSeoStats] = useState<SeoStats | null>(null);
  // Query-level insights (P3-01/02) feed the priority headline and a health chip.
  const [opportunities, setOpportunities] = useState<{ count: number; clicks: number } | null>(null);
  const [cannibalized, setCannibalized] = useState<number | null>(null);

  useEffect(() => {
    if (!googleStatus.gsc) {
      setOpportunities(null);
      setCannibalized(null);
      return;
    }
    let cancelled = false;
    getGSCOpportunityScore(10, period)
      .then((r) => {
        if (cancelled) return;
        const rows = r.opportunities || [];
        setOpportunities({ count: rows.length, clicks: rows.reduce((s, o) => s + o.potential_clicks, 0) });
      })
      .catch(() => {});
    getGSCCannibalization(100, period)
      .then((r) => {
        if (!cancelled) setCannibalized(r.total ?? (r.queries || []).length);
      })
      .catch(() => {});
    return () => {
      cancelled = true;
    };
  }, [googleStatus.gsc, period]);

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
        title={__('Dashboard', 'digispot-ai')}
        description={__('What to fix next — health, traffic, and technical SEO', 'digispot-ai')}
        icon={<BarChart size={16} />}
        className="mb-0"
        actions={
          <div className="flex items-center gap-2">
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
            {__('Refresh', 'digispot-ai')}
          </button>
          </div>
        }
      />

      <MigrationBanner />

      {canAccess('admin') && <SetupWelcomeBanner />}
      {canAccess('admin') && <SetupChecklist />}

      {error && (
        <AppNotice variant="error" title={__('Could not load dashboard', 'digispot-ai')} message={error} />
      )}

      {/* Only the score-based cards wait for the score; every other widget loads its own data now. */}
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
            cannibalized={cannibalized}
          />

          <DashboardPriorityHero
            auditInProgress={auditInProgress}
            hasScores={hasScores}
            queueStats={queueStats}
            seoStats={seoStats}
            gscConnected={googleStatus.gsc}
            ga4Connected={googleStatus.analytics}
            opportunities={opportunities}
          />
        </>
      )}

      <FeatureSpotlight openIssues={seoStats?.total_issues ?? siteScore?.issues ?? null} />

      <TrafficOverview />

      <GoogleSearchStatusWidget />

      {/* Fix next: page issues and the site-wide checks, side by side. */}
      <DashboardSection title={__('Fix next', 'digispot-ai')}>
        <div className="grid grid-cols-1 lg:grid-cols-3 gap-2.5">
          <div className="lg:col-span-2 min-w-0">
            <TopIssuesList limit={6} />
          </div>
          <div id="dashboard-site-health" className="min-w-0 scroll-mt-24">
            <SiteHealthCard />
          </div>
        </div>
      </DashboardSection>

      <DashboardSection title={__('Technical & content', 'digispot-ai')}>
        <div className={`grid grid-cols-1 gap-2.5 ${canAccess('settings') ? 'lg:grid-cols-3' : ''}`}>
          {canAccess('settings') && (
            <div className="lg:col-span-2 min-w-0">
              <TechnicalHealthWidget />
            </div>
          )}
          <div className="min-w-0">
            <ContentSnapshotWidget />
          </div>
        </div>
      </DashboardSection>

      {/* Search Console widgets. Without Search Console, Traffic overview above
          carries the one "connect" prompt instead of three identical teasers. */}
      {googleStatusLoading ? (
        <div className="grid grid-cols-1 md:grid-cols-3 gap-2.5">
          <DashboardCardSkeleton rows={4} />
          <DashboardCardSkeleton rows={4} />
          <DashboardCardSkeleton rows={4} />
        </div>
      ) : (
        googleStatus.gsc && (
          <DashboardSection title={__('Search performance', 'digispot-ai')}>
            <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-2.5">
              <OpportunitiesWidget />
              <TopKeywordsWidget />
              <TopPagesWidget />
            </div>
          </DashboardSection>
        )
      )}

      <SearchDemandWidget />

      <CloudUpgradeCard />

      <RecentFixesWidget />
    </div>
  );
};

/** A labelled group of dashboard cards: gives the page a scannable hierarchy. */
function DashboardSection({ title, children }: { title: string; children: React.ReactNode }) {
  return (
    <section className="space-y-1.5" aria-label={title}>
      <h2 className="px-0.5 text-2xs font-semibold uppercase tracking-wider text-gray-500">{title}</h2>
      {children}
    </section>
  );
}

export default Dashboard;
