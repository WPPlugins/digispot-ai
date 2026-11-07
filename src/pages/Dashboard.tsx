import React, { useCallback, useEffect, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { getOverview, type Overview } from '../api/overviewApi';
import { useAuditProgress } from '../hooks/useAuditProgress';
import { canAccess } from '../lib/access';
import AppNotice from '../components/ui/app-notice';
import SetupWelcomeBanner from '../components/SetupWelcomeBanner';
import { MigrationBanner } from '../components/migration/MigrationBanner';
import GoogleSearchStatusWidget from '../components/dashboard/GoogleSearchStatusWidget';
import DashboardSkeleton from '../components/dashboard/DashboardSkeleton';
import { OverviewHeader } from '../components/dashboard/OverviewHeader';
import { ExecutiveSummary } from '../components/dashboard/ExecutiveSummary';
import { Band } from '../components/dashboard/Band';
import { KpiBand } from '../components/dashboard/KpiBand';
import { SetupStrip } from '../components/dashboard/SetupStrip';
import { AudienceRow } from '../components/dashboard/AudienceRow';
import { DoNextList } from '../components/dashboard/DoNextList';
import { HealthCard } from '../components/dashboard/HealthCard';
import { IssuesCategories, IssuesSeverity } from '../components/dashboard/IssuesCard';
import { KeywordEngagement } from '../components/dashboard/KeywordEngagement';
import { CompetitorsBand } from '../components/dashboard/CompetitorsBand';
import { GrowthBand } from '../components/dashboard/GrowthBand';
import { TrendsCard } from '../components/dashboard/TrendsCard';
import { MigrationLine, SearchAccessRow, UpkeepRow } from '../components/dashboard/SiteDataCells';

/**
 * Overview: one GET /overview answers, in order, how the business is doing in
 * search, what to do now, how it compares, where it can grow and which way it
 * is heading. Every cell renders its own state, so partial data never blanks the page.
 */
const Dashboard: React.FC = () => {
  const [data, setData] = useState<Overview | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const seq = useRef(0);

  const load = useCallback((refresh = false) => {
    const id = ++seq.current;
    if (refresh) setRefreshing(true);
    getOverview(refresh)
      .then((o) => {
        if (id !== seq.current) return;
        setData(o);
        setError(null);
      })
      .catch((e) => {
        if (id === seq.current) setError(e instanceof Error ? e.message : String(e));
      })
      .finally(() => {
        if (id === seq.current) {
          setLoading(false);
          setRefreshing(false);
        }
      });
  }, []);

  useEffect(() => {
    load(false);
  }, [load]);

  const refresh = useCallback(() => load(true), [load]);
  const audit = useAuditProgress(refresh);

  return (
    <div className="space-y-4">
      <OverviewHeader site={data?.site ?? null} refreshing={refreshing} onRefresh={refresh} audit={audit} />

      <MigrationBanner />
      {canAccess('admin') && <SetupWelcomeBanner />}
      <GoogleSearchStatusWidget />

      {loading && !data ? (
        <DashboardSkeleton />
      ) : !data ? (
        <AppNotice
          variant="error"
          title={__('Could not load the Overview', 'digispot-ai')}
          message={error ?? __('Something went wrong. Try again in a moment.', 'digispot-ai')}
          action={{ label: __('Retry', 'digispot-ai'), onClick: () => load(true) }}
        />
      ) : (
        <>
          {error && (
            <AppNotice variant="warning" message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: refresh }} />
          )}

          <ExecutiveSummary summary={data.summary} generatedAt={data.generated_at} />

          <Band question={__('How is the business doing in search?', 'digispot-ai')} to="/performance?tab=search-console" cta={__('Google Insights', 'digispot-ai')}>
            <KpiBand o={data} onRetry={refresh} onRefresh={refresh} />
            {canAccess('settings') && <SetupStrip setup={data.setup} />}
            <AudienceRow audience={data.audience} onRetry={refresh} />
            <SearchAccessRow siteData={data.site_data} onRetry={refresh} />
          </Band>

          <Band question={__('What should you do now, and is the site healthy?', 'digispot-ai')} to="/seo-audit" cta={__('SEO Audit', 'digispot-ai')}>
            <div className="grid grid-cols-12 items-stretch gap-3">
              <div className="col-span-6 min-w-0">
                <DoNextList items={data.do_next ?? []} audited={!!data.health?.audit?.analyzed} />
              </div>
              <div className="col-span-6 flex min-w-0 flex-col gap-3">
                <HealthCard health={data.health} auditRunning={audit.running} onRunAudit={audit.start} />
                <IssuesSeverity issues={data.issues} onRetry={refresh} onRunAudit={audit.start} className="flex-1" />
              </div>
            </div>
            <IssuesCategories issues={data.issues} onRetry={refresh} onRunAudit={audit.start} />
            <UpkeepRow siteData={data.site_data} onRetry={refresh} onRunAudit={audit.start} />
            <KeywordEngagement keywords={data.keywords} engagement={data.engagement} onRetry={refresh} />
            <MigrationLine migration={data.site_data?.migration} />
          </Band>

          <CompetitorsBand connections={data.connections} />

          <GrowthBand o={data} onRetry={refresh} />

          <Band question={__('Which way is it heading?', 'digispot-ai')}>
            <TrendsCard trends={data.trends} connections={data.connections} />
          </Band>
        </>
      )}
    </div>
  );
};

export default Dashboard;
