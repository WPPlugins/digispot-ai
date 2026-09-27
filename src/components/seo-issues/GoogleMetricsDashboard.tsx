import React, { useState, useEffect } from 'react';
import { RefreshCw, AlertCircle, CheckCircle, Clock, Database } from 'lucide-react';
import * as googleApi from '../../api/googleApi';
import PerformanceMetricsCard from './PerformanceMetricsCard';
import TopPagesTable from './TopPagesTable';
import { MousePointerClick, Eye, BarChart3, TrendingUp, Users, Target } from 'lucide-react';

interface GoogleMetricsDashboardProps {
  servicesConnected: {
    gsc: boolean;
    ga4: boolean;
    gbp: boolean;
  };
}

const GoogleMetricsDashboard: React.FC<GoogleMetricsDashboardProps> = ({ servicesConnected }) => {
  const [summary, setSummary] = useState<googleApi.SiteSummary | null>(null);
  const [topPages, setTopPages] = useState<googleApi.TopPage[]>([]);
  const [syncStatus, setSyncStatus] = useState<googleApi.SyncStatus | null>(null);
  const [dbStats, setDbStats] = useState<googleApi.DatabaseStats | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const anyServiceConnected = servicesConnected.gsc || servicesConnected.ga4;

  useEffect(() => {
    if (anyServiceConnected) {
      loadMetricsData();
    }
  }, [anyServiceConnected]);

  const loadMetricsData = async () => {
    setLoading(true);
    setError(null);

    try {
      const [summaryData, topPagesData, syncStatusData, dbStatsData] = await Promise.all([
        googleApi.getSiteSummary().catch(() => null),
        googleApi.getTopPages(10).catch(() => []),
        googleApi.getSyncStatus().catch(() => null),
        googleApi.getDatabaseStats().catch(() => null),
      ]);

      setSummary(summaryData);
      setTopPages(topPagesData);
      setSyncStatus(syncStatusData);
      setDbStats(dbStatsData);
    } catch (err: any) {
      console.error('Error loading metrics:', err);
      setError(err.message || 'Failed to load metrics data');
    } finally {
      setLoading(false);
    }
  };

  if (!anyServiceConnected) {
    return (
      <div className="bg-brand-50 border border-brand-200 rounded-lg p-6 text-center">
        <AlertCircle size={48} className="text-brand-600 mx-auto mb-4" />
        <h3 className="text-lg font-semibold text-brand-900 mb-2">Connect Services to See Metrics</h3>
        <p className="text-brand-700 text-sm">
          Connect at least one Google service above to start tracking performance metrics
        </p>
      </div>
    );
  }

  if (loading) {
    return (
      <div className="flex items-center justify-center py-12">
        <RefreshCw size={32} className="animate-spin text-brand-600 mr-3" />
        <span className="text-lg text-gray-600">Loading metrics dashboard...</span>
      </div>
    );
  }

  if (error) {
    return (
      <div className="bg-red-50 border border-red-200 rounded-lg p-6 text-center">
        <AlertCircle size={32} className="text-red-600 mx-auto mb-3" />
        <p className="text-red-800 font-medium">{error}</p>
        <button
          onClick={loadMetricsData}
          className="mt-4 inline-flex items-center px-4 py-2 bg-red-600 text-white rounded-lg hover:bg-red-700"
        >
          <RefreshCw size={16} className="mr-2" />
          Retry
        </button>
      </div>
    );
  }

  if (!summary || summary.total_pages === 0) {
    return (
      <div className="bg-yellow-50 border border-yellow-200 rounded-lg p-6 text-center">
        <Clock size={48} className="text-yellow-600 mx-auto mb-4" />
        <h3 className="text-lg font-semibold text-yellow-900 mb-2">Waiting for First Sync</h3>
        <p className="text-yellow-700 text-sm mb-4">
          Your site is connected! Metrics will appear after the first automated sync.
        </p>
        {syncStatus && syncStatus.next_sync && (
          <div className="text-xs text-yellow-600 bg-yellow-100 inline-block px-3 py-2 rounded">
            Next sync: {syncStatus.next_sync?.today || 'Scheduled soon'}
          </div>
        )}
      </div>
    );
  }

  const formatDate = (dateString: string | null) => {
    if (!dateString) return 'Never';
    const date = new Date(dateString);
    const now = new Date();
    const diffMs = now.getTime() - date.getTime();
    const diffMins = Math.floor(diffMs / 60000);

    if (diffMins < 60) return `${diffMins} minutes ago`;
    if (diffMins < 1440) return `${Math.floor(diffMins / 60)} hours ago`;
    return `${Math.floor(diffMins / 1440)} days ago`;
  };

  return (
    <div className="space-y-8">
      {/* Header with Sync Status */}
      <div className="bg-gradient-to-r from-blue-50 to-indigo-50 rounded-lg p-6 border border-brand-200">
        <div className="flex items-center justify-between">
          <div>
            <h2 className="text-2xl font-bold text-gray-900 mb-2">Performance Dashboard</h2>
            <p className="text-sm text-gray-600">
              Tracking {summary.total_pages?.toLocaleString() || '0'} pages across your site
            </p>
          </div>
          <button
            onClick={loadMetricsData}
            className="inline-flex items-center px-4 py-2 bg-brand-500 text-white rounded-lg hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 cursor-pointer"
          >
            <RefreshCw size={16} className="mr-2" />
            Refresh
          </button>
        </div>

        {syncStatus && syncStatus.last_sync && (
          <div className="mt-4 flex items-center space-x-6 text-sm">
            <div className="flex items-center text-green-700">
              <CheckCircle size={16} className="mr-2" />
              <span>Last sync: {formatDate(syncStatus.last_sync?.['7d'] || null)}</span>
            </div>
            {dbStats && (
              <div className="flex items-center text-gray-600">
                <Database size={16} className="mr-2" />
                <span>{dbStats.total_snapshots?.toLocaleString() || '0'} daily snapshots</span>
              </div>
            )}
          </div>
        )}
      </div>

      {/* Site-Wide Metrics Grid */}
      <div>
        <h3 className="text-lg font-semibold text-gray-900 mb-4">Site-Wide Metrics (Last 7 Days)</h3>
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
          {servicesConnected.gsc && (
            <>
              <PerformanceMetricsCard
                label="Total Clicks"
                value={summary.gsc?.total_clicks_7d?.toLocaleString() || '0'}
                icon={<MousePointerClick size={20} />}
                color="blue"
                subtitle="Search Console"
              />
              <PerformanceMetricsCard
                label="Total Impressions"
                value={summary.gsc?.total_impressions_7d?.toLocaleString() || '0'}
                icon={<Eye size={20} />}
                color="indigo"
                subtitle="Search Console"
              />
              <PerformanceMetricsCard
                label="Avg CTR"
                value={`${summary.gsc?.avg_ctr_7d?.toFixed(2) || '0.00'}%`}
                icon={<BarChart3 size={20} />}
                color="purple"
                subtitle="Search Console"
              />
              <PerformanceMetricsCard
                label="Avg Position"
                value={summary.gsc?.avg_position_7d?.toFixed(1) || '0.0'}
                icon={<TrendingUp size={20} />}
                color="green"
                subtitle="Search Console"
              />
            </>
          )}

          {servicesConnected.ga4 && (
            <>
              <PerformanceMetricsCard
                label="Total Users"
                value={summary.ga4?.total_users_7d?.toLocaleString() || '0'}
                icon={<Users size={20} />}
                color="orange"
                subtitle="Google Analytics"
              />
              <PerformanceMetricsCard
                label="Total Sessions"
                value={summary.ga4?.total_sessions_7d?.toLocaleString() || '0'}
                icon={<BarChart3 size={20} />}
                color="orange"
                subtitle="Google Analytics"
              />
              <PerformanceMetricsCard
                label="Avg Bounce Rate"
                value={`${summary.ga4?.avg_bounce_rate_7d?.toFixed(1) || '0.0'}%`}
                icon={<TrendingUp size={20} />}
                color="blue"
                subtitle="Google Analytics"
              />
              <PerformanceMetricsCard
                label="Total Conversions"
                value={summary.ga4?.total_conversions_7d?.toLocaleString() || '0'}
                icon={<Target size={20} />}
                color="green"
                subtitle="Google Analytics"
              />
            </>
          )}
        </div>
      </div>

      {/* Top Performing Pages */}
      {topPages.length > 0 && (
        <div>
          <div className="flex items-center justify-between mb-4">
            <h3 className="text-lg font-semibold text-gray-900">Top Performing Pages</h3>
            <span className="text-sm text-gray-500">Ranked by search clicks</span>
          </div>
          <TopPagesTable pages={topPages} loading={false} />
        </div>
      )}

      {/* Database Stats */}
      {dbStats && (
        <div className="bg-gray-50 rounded-lg p-6 border border-gray-200">
          <h3 className="text-sm font-semibold text-gray-700 mb-4">Database Statistics</h3>
          <div className="grid grid-cols-2 md:grid-cols-4 gap-4 text-sm">
            <div>
              <p className="text-gray-600">Pages with GSC data</p>
              <p className="text-xl font-bold text-brand-600">
                {dbStats.pages_with_gsc_data?.toLocaleString() || '0'}
              </p>
            </div>
            <div>
              <p className="text-gray-600">Pages with GA4 data</p>
              <p className="text-xl font-bold text-orange-600">
                {dbStats.pages_with_ga4_data?.toLocaleString() || '0'}
              </p>
            </div>
            <div>
              <p className="text-gray-600">GBP locations</p>
              <p className="text-xl font-bold text-green-600">
                {dbStats.gbp_locations_connected?.toLocaleString() || '0'}
              </p>
            </div>
            <div>
              <p className="text-gray-600">Data retention</p>
              <p className="text-xl font-bold text-gray-900">30 days</p>
            </div>
          </div>
          {dbStats.oldest_snapshot && (
            <p className="text-xs text-gray-500 mt-4">
              Historical data from {new Date(dbStats.oldest_snapshot).toLocaleDateString()} to{' '}
              {new Date(dbStats.newest_snapshot).toLocaleDateString()}
            </p>
          )}
        </div>
      )}
    </div>
  );
};

export default GoogleMetricsDashboard;
