import React, { useState, useEffect } from 'react';
import { MapPin, RefreshCw, Database, AlertCircle, Calendar } from 'lucide-react';
import { useServiceConnection } from '../../hooks/useServiceConnection';
import { useSyncManager } from '../../hooks/useSyncManager';
import * as googleApi from '../../api/googleApi';
import TimePeriodSelector, { type TimePeriod } from '../TimePeriodSelector';
import BusinessMetricsCards from '../gbp-widgets/BusinessMetricsCards';
import ReputationCard from '../gbp-widgets/ReputationCard';
import TopQueriesTable from '../gbp-widgets/TopQueriesTable';
import { ServiceTabSkeleton } from '../ui/skeleton';

const BusinessProfileTab: React.FC = () => {
  const { connected, needsReconnect, loading, checking, error: connectionError, properties, selectedProperty, connect, disconnect, selectProperty, clearError } =
    useServiceConnection('gbp');

  const { syncing, syncError, shouldHideSyncButton, minutesUntilNextSync, triggerSync, clearSyncError } =
    useSyncManager('gbp');

  const [metrics, setMetrics] = useState<googleApi.BusinessMetrics | null>(null);
  const [timePeriod, setTimePeriod] = useState<'7d' | '30d'>('7d');
  const [dataError, setDataError] = useState<string | null>(null);
  const [loadingMetrics, setLoadingMetrics] = useState(false);

  // Load business metrics
  useEffect(() => {
    if (connected && selectedProperty) {
      loadBusinessMetrics();
    }
  }, [connected, selectedProperty, timePeriod]);

  const loadBusinessMetrics = async () => {
    setLoadingMetrics(true);
    setDataError(null);

    try {
      const data = await googleApi.getBusinessMetrics(timePeriod);
      setMetrics(data);
    } catch (err: any) {
      console.error('Failed to load business metrics:', err);
      setDataError(err.message || 'Failed to load business metrics');
      setMetrics(null);
    } finally {
      setLoadingMetrics(false);
    }
  };

  const handleManualSync = async () => {
    clearSyncError();

    try {
      await triggerSync();
      await loadBusinessMetrics();
    } catch (error: any) {
      console.error('GBP sync error:', error);
      // Error is handled by hook
    }
  };

  const handlePropertyChange = async (property: string) => {
    clearError();
    clearSyncError();

    try {
      await selectProperty(property);
      await loadBusinessMetrics();
    } catch (error: any) {
      console.error('Property selection error:', error);
      // Error is handled by hook
    }
  };

  // Not connected state
  if (checking) {
    return <ServiceTabSkeleton metrics={3} />;
  }

  if (!connected || needsReconnect) {
    return (
      <div className="space-y-4">
        {connectionError && (
          <div className="border border-red-200 rounded-lg p-3 flex items-start gap-2">
            <AlertCircle size={16} className="text-red-600 flex-shrink-0 mt-0.5" />
            <div className="flex-1">
              <p className="text-sm text-red-800">{connectionError}</p>
              <button onClick={clearError} className="text-xs text-red-600 hover:text-red-700 mt-1">
                Dismiss
              </button>
            </div>
          </div>
        )}

        {needsReconnect ? (
          <div className="border border-amber-200 bg-amber-50/60 rounded-lg p-6 text-center">
            <AlertCircle size={48} className="mx-auto text-amber-500 mb-3" />
            <h3 className="text-base font-semibold text-gray-900 mb-2">Reconnect Business Profile</h3>
            <p className="text-sm text-gray-600 mb-4">
              Google access expired or was revoked. Reconnect to resume syncing business insights.
            </p>
            <button
              onClick={connect}
              disabled={loading}
              className="inline-flex items-center px-4 py-2 border border-amber-300 text-sm font-medium rounded-lg text-amber-900 bg-white hover:bg-amber-50 disabled:opacity-50"
            >
              {loading ? <RefreshCw size={16} className="mr-2 animate-spin" /> : <MapPin size={16} className="mr-2" />}
              Reconnect Now
            </button>
          </div>
        ) : (
          <div className="border border-gray-200 rounded-lg p-6 text-center">
            <MapPin size={48} className="mx-auto text-gray-400 mb-3" />
            <h3 className="text-base font-semibold text-gray-900 mb-2">Connect Business Profile</h3>
            <p className="text-sm text-gray-600 mb-4">
              Manage your local SEO, reviews, and business insights
            </p>
            <button
              onClick={connect}
              disabled={loading}
              className="inline-flex items-center px-4 py-2 border border-gray-300 text-sm font-medium rounded-lg text-gray-700 bg-white hover:bg-gray-50 disabled:opacity-50"
            >
              {loading ? <RefreshCw size={16} className="mr-2 animate-spin" /> : <MapPin size={16} className="mr-2" />}
              Connect Now
            </button>
          </div>
        )}
      </div>
    );
  }

  // No locations found
  if (properties.length === 0) {
    return (
      <div className="border border-yellow-200 rounded-lg p-4">
        <p className="text-sm text-yellow-900 font-medium mb-1">No business locations found</p>
        <p className="text-xs text-yellow-700 mb-3">
          Your Google account doesn't have any Business Profile locations.
        </p>
        <a
          href="https://business.google.com/"
          target="_blank"
          rel="noopener noreferrer"
          className="text-xs text-yellow-800 underline hover:text-yellow-900"
        >
          Manage Business Profiles →
        </a>
      </div>
    );
  }

  return (
    <div className="space-y-4">
      {/* Error Banners */}
      {connectionError && (
        <div className="border border-red-200 rounded-lg p-3 flex items-start gap-2">
          <AlertCircle size={16} className="text-red-600 flex-shrink-0 mt-0.5" />
          <div className="flex-1">
            <p className="text-sm text-red-800">{connectionError}</p>
            <button onClick={clearError} className="text-xs text-red-600 hover:text-red-700 mt-1">
              Dismiss
            </button>
          </div>
        </div>
      )}

      {syncError && (
        <div className="border border-red-200 rounded-lg p-3 flex items-start gap-2">
          <AlertCircle size={16} className="text-red-600 flex-shrink-0 mt-0.5" />
          <div className="flex-1">
            <p className="text-sm text-red-800">{syncError}</p>
            <button onClick={clearSyncError} className="text-xs text-red-600 hover:text-red-700 mt-1">
              Dismiss
            </button>
          </div>
        </div>
      )}

      {dataError && (
        <div className="border border-yellow-200 rounded-lg p-3 flex items-start gap-2">
          <AlertCircle size={16} className="text-yellow-600 flex-shrink-0 mt-0.5" />
          <div className="flex-1">
            <p className="text-sm text-yellow-800">{dataError}</p>
            <button onClick={() => setDataError(null)} className="text-xs text-yellow-600 hover:text-yellow-700 mt-1">
              Dismiss
            </button>
          </div>
        </div>
      )}

      {/* Compact Layout: Location | Data Controls */}
      <div className="border border-gray-200 rounded-lg p-3">
        <div className="flex flex-col md:flex-row md:items-end md:justify-between gap-3">
          {/* Left: Location Selector */}
          <div className="flex-1">
            <label className="block text-xs text-gray-500 mb-1">Business Location</label>
            <select
              value={selectedProperty}
              onChange={(e) => handlePropertyChange(e.target.value)}
              disabled={loading || syncing}
              className="w-full text-sm border-gray-300 rounded-md focus:ring-green-500 focus:border-green-500 disabled:opacity-50 disabled:cursor-not-allowed"
            >
              {properties.map((loc: any) => (
                <option key={loc.name} value={loc.name}>
                  {loc.accountName || loc.title || loc.name}
                </option>
              ))}
            </select>
          </div>

          {/* Right: Data Controls (Time Period + Sync) */}
          <div className="flex items-center gap-3">
            <div className="flex items-center space-x-2">
              <Calendar size={16} className="text-gray-500" />
              <select
                value={timePeriod}
                onChange={(e) => setTimePeriod(e.target.value as '7d' | '30d')}
                className="text-sm border border-gray-300 rounded-md px-3 py-1.5 bg-white
                           hover:border-gray-400 focus:outline-none focus:ring-2
                           focus:ring-blue-500 focus:border-transparent transition-all"
              >
                <option value="7d">Last 7 days</option>
                <option value="30d">Last 30 days</option>
              </select>
            </div>
            {selectedProperty && (
              shouldHideSyncButton ? (
                <div className="text-xs py-1.5 px-3 border border-gray-200 text-gray-600 rounded-lg flex items-center whitespace-nowrap">
                  {syncing ? (
                    <>
                      <RefreshCw size={12} className="mr-1.5 animate-spin" />
                      Syncing...
                    </>
                  ) : (
                    <>⏱ {minutesUntilNextSync}m</>
                  )}
                </div>
              ) : (
                <button
                  onClick={handleManualSync}
                  disabled={syncing || loadingMetrics}
                  className="text-xs py-1.5 px-3 border border-gray-300 text-gray-700 bg-white rounded-lg hover:bg-gray-50 flex items-center disabled:opacity-50 disabled:cursor-not-allowed whitespace-nowrap"
                >
                  <RefreshCw size={12} className="mr-1.5" />
                  Sync
                </button>
              )
            )}
          </div>
        </div>
      </div>

      {/* Metrics Display */}
      {selectedProperty && metrics && metrics.connected ? (
        <>
          {/* Business Metrics Cards */}
          <BusinessMetricsCards metrics={metrics.metrics || null} loading={loadingMetrics} />

          {/* Reputation Card */}
          {metrics.reputation && (
            <ReputationCard
              rating={metrics.reputation.rating || 0}
              reviewCount={metrics.reputation.review_count || 0}
              recentReviews={metrics.reputation.recent_reviews || []}
            />
          )}

          {/* Top Search Queries */}
          <TopQueriesTable
            queries={metrics.top_queries || []}
            window={timePeriod}
          />
        </>
      ) : loadingMetrics ? (
        <div className="border border-gray-200 rounded-lg p-6 text-center">
          <RefreshCw size={32} className="mx-auto text-gray-400 mb-2 animate-spin" />
          <p className="text-sm text-gray-600">Loading business metrics...</p>
        </div>
      ) : (
        <div className="border border-gray-200 rounded-lg p-6 text-center">
          <Database size={32} className="mx-auto text-gray-400 mb-2" />
          <p className="text-sm text-gray-600">No data available</p>
          <p className="text-xs text-gray-500 mt-1">Sync to load business metrics</p>
          {!syncing && (
            <button
              onClick={handleManualSync}
              className="mt-3 inline-flex items-center px-3 py-1.5 text-xs font-medium border border-gray-300 text-gray-700 bg-white rounded-lg hover:bg-gray-50"
            >
              <RefreshCw size={12} className="mr-1" />
              Sync Now
            </button>
          )}
        </div>
      )}

      {/* Disconnect */}
      <div className="flex justify-end pt-4 border-t border-gray-100">
        <button
          onClick={disconnect}
          disabled={loading || syncing}
          className="text-sm text-red-600 hover:text-red-700 disabled:opacity-50 disabled:cursor-not-allowed"
        >
          Disconnect Business Profile
        </button>
      </div>
    </div>
  );
};

export default BusinessProfileTab;
