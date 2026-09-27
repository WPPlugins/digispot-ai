import React, { useState, useEffect } from 'react';
import { Search, RefreshCw, TrendingUp, TrendingDown, Minus, AlertCircle } from 'lucide-react';
import { useServiceConnection } from '../../hooks/useServiceConnection';
import { useSyncManager } from '../../hooks/useSyncManager';
import * as googleApi from '../../api/googleApi';
import TimePeriodSelector, { type TimePeriod } from '../TimePeriodSelector';
import DataQualityBadge from '../DataQualityBadge';
import PerformanceTrendChart from '../gsc-widgets/PerformanceTrendChart';
import TopKeywordsTable from '../gsc-widgets/TopKeywordsTable';
import DeviceBreakdownChart from '../gsc-widgets/DeviceBreakdownChart';
import GeographicAllocationChart from '../gsc-widgets/GeographicAllocationChart';
import SEOInsights from '../gsc-widgets/SEOInsights';
import IndexCoverage from '../gsc-widgets/IndexCoverage';
import PerformanceInsights from '../gsc-widgets/PerformanceInsights';
import { ServiceTabSkeleton } from '../ui/skeleton';

const TIME_PERIOD_DAYS: Record<TimePeriod, number> = { '7d': 7, '14d': 14, '30d': 30, '90d': 90 };

// Helper function to format property display
const formatPropertyDisplay = (property: string): { label: string; value: string } => {
  if (property.startsWith('sc-domain:')) {
    return {
      label: 'Domain Property',
      value: property.replace('sc-domain:', '')
    };
  } else if (property.startsWith('https://') || property.startsWith('http://')) {
    return {
      label: 'URL Prefix Property',
      value: property
    };
  }
  return {
    label: 'Property',
    value: property
  };
};

const SearchConsoleTab: React.FC = () => {
  const { connected, needsReconnect, loading, checking, error: connectionError, properties, selectedProperty, unmatchedCount, siteHost, connect, disconnect, selectProperty, loadProperties, clearError } =
    useServiceConnection('gsc');

  const [loadingProperties, setLoadingProperties] = useState(false);

  const { syncing, syncError, shouldHideSyncButton, minutesUntilNextSync, triggerSync, setSyncStatus, clearSyncError } =
    useSyncManager('gsc');

  const [gscSummary, setGscSummary] = useState<googleApi.GSCSummaryWithDeltas | null>(null);
  const [cachedSummary, setCachedSummary] = useState<googleApi.GscSummaryResponse | null>(null);
  const [timePeriod, setTimePeriod] = useState<TimePeriod>('90d');
  const [dataError, setDataError] = useState<string | null>(null);
  const [loadingData, setLoadingData] = useState(false);
  const [showPropertyModal, setShowPropertyModal] = useState(false);
  const [pendingProperty, setPendingProperty] = useState<string>('');
  const [propertyPickerDismissed, setPropertyPickerDismissed] = useState(false);

  // Reset dismissal when disconnected so the next connect can prompt again.
  useEffect(() => {
    if (!connected) {
      setPropertyPickerDismissed(false);
    }
  }, [connected]);

  // Auto-open property picker once connected and no property saved yet.
  useEffect(() => {
    if (connected && !selectedProperty && properties.length > 0 && !propertyPickerDismissed) {
      setShowPropertyModal(true);
      setPendingProperty('');
    }
  }, [connected, selectedProperty, properties.length, propertyPickerDismissed]);

  // Load summary with deltas
  useEffect(() => {
    if (connected && selectedProperty) {
      loadGscSummary();
    }
  }, [connected, selectedProperty, timePeriod]);

  // Load cached summary with polling
  useEffect(() => {
    if (!connected || !selectedProperty) {
      setCachedSummary(null);
      return;
    }

    let pollInterval: ReturnType<typeof setTimeout> | undefined;

    const loadCachedSummary = async () => {
      try {
        const summary = await googleApi.getGscSummary(timePeriod);
        console.log('[GSC] Cached summary loaded:', {
          hasData: summary?.current?.total_pages > 0,
          totalPages: summary?.current?.total_pages,
          totalClicks: summary?.current?.total_clicks,
          source: summary?.source,
          isPartial: summary?.is_partial,
          syncProgress: summary?.sync_progress
        });
        setCachedSummary(summary);
        setDataError(null);

        // Poll if sync in progress
        if (summary.is_partial && summary.sync_progress < 100) {
          pollInterval = setTimeout(loadCachedSummary, 5000);
        }
      } catch (err: any) {
        console.error('Failed to load cached summary:', err);
        setDataError(err.message || 'Failed to load data');
      }
    };

    loadCachedSummary();

    return () => {
      if (pollInterval) clearTimeout(pollInterval);
    };
  }, [connected, selectedProperty, timePeriod]);

  const loadGscSummary = async () => {
    setLoadingData(true);
    setDataError(null);

    try {
      const summary = await googleApi.getGSCSummary(timePeriod);
      console.log('[GSC] Summary with deltas loaded:', {
        totalClicks: summary?.total_clicks,
        totalImpressions: summary?.total_impressions,
        avgCTR: summary?.avg_ctr,
        avgPosition: summary?.avg_position,
        deltaClicks: summary?.delta_clicks,
        timePeriod
      });
      setGscSummary(summary);
    } catch (err: any) {
      console.error('Failed to load GSC summary:', err);
      setDataError(err.message || 'Failed to load summary data');
    } finally {
      setLoadingData(false);
    }
  };

  const handlePropertyChangeClick = () => {
    setShowPropertyModal(true);
    setPendingProperty(selectedProperty || '');
  };

  const confirmPropertyChange = async () => {
    if (!pendingProperty || pendingProperty === selectedProperty) {
      setShowPropertyModal(false);
      return;
    }

    clearError();
    clearSyncError();

    try {
      setSyncStatus('Saving property selection...');
      await selectProperty(pendingProperty);

      setShowPropertyModal(false);

      setSyncStatus('Syncing Search Console data...');
      await triggerSync();

      await loadGscSummary();
    } catch (error: any) {
      console.error('GSC setup error:', error);
      // Error is handled by hooks
    }
  };

  const handleManualSync = async () => {
    clearSyncError();

    try {
      await triggerSync();
      await loadGscSummary();
    } catch (error: any) {
      console.error('GSC sync error:', error);
      // Error is handled by hook
    }
  };

  // Not connected state
  if (checking) {
    return <ServiceTabSkeleton />;
  }

  if (!connected || needsReconnect) {
    return (
      <div className="space-y-4">
        {connectionError && (
          <div className="border border-red-200 rounded-lg p-3 flex items-start gap-2">
            <AlertCircle size={16} className="text-red-600 flex-shrink-0 mt-0.5" />
            <div className="flex-1">
              <p className="text-sm text-red-800">{connectionError}</p>
              <button
                onClick={clearError}
                className="text-xs text-red-600 hover:text-red-700 mt-1"
              >
                Dismiss
              </button>
            </div>
          </div>
        )}

        {needsReconnect ? (
          <div className="border border-amber-200 bg-amber-50/60 rounded-lg p-6 text-center">
            <AlertCircle size={48} className="mx-auto text-amber-500 mb-3" />
            <h3 className="text-base font-semibold text-gray-900 mb-2">Reconnect Search Console</h3>
            <p className="text-sm text-gray-600 mb-4">
              Google access expired or was revoked. Reconnect to resume syncing search performance data.
            </p>
            <button
              onClick={connect}
              disabled={loading}
              className="inline-flex items-center px-4 py-2 border border-amber-300 text-sm font-medium rounded-lg text-amber-900 bg-white hover:bg-amber-50 disabled:opacity-50"
            >
              {loading ? <RefreshCw size={16} className="mr-2 animate-spin" /> : <Search size={16} className="mr-2" />}
              Reconnect Now
            </button>
            <div className="mt-3">
              <button
                type="button"
                onClick={disconnect}
                disabled={loading}
                className="text-sm text-red-600 hover:text-red-700 disabled:opacity-50"
              >
                {loading ? 'Disconnecting…' : 'Disconnect Search Console'}
              </button>
            </div>
          </div>
        ) : (
          <div className="border border-gray-200 rounded-lg p-6 text-center">
            <Search size={48} className="mx-auto text-gray-400 mb-3" />
            <h3 className="text-base font-semibold text-gray-900 mb-2">Connect Search Console</h3>
            <p className="text-sm text-gray-600 mb-4">
              Track your site's search performance, rankings, and impressions
            </p>
            <button
              onClick={connect}
              disabled={loading}
              className="inline-flex items-center px-4 py-2 border border-gray-300 text-sm font-medium rounded-lg text-gray-700 bg-white hover:bg-gray-50 disabled:opacity-50"
            >
              {loading ? <RefreshCw size={16} className="mr-2 animate-spin" /> : <Search size={16} className="mr-2" />}
              Connect Now
            </button>
          </div>
        )}
      </div>
    );
  }

  // MetricCard component
  const MetricCard = ({ label, value, previousValue, format = 'number', loading }: {
    label: string;
    value: number;
    previousValue?: number;
    format?: 'number' | 'decimal' | 'percent';
    loading?: boolean;
  }) => {
    if (loading) {
      return (
        <div className="bg-white border border-gray-200 rounded-xl p-4 shadow-xs animate-pulse">
          <div className="h-3 bg-gray-200 rounded w-3/4 mb-3"></div>
          <div className="h-7 bg-gray-200 rounded w-1/2"></div>
        </div>
      );
    }

    const numericValue = typeof value === 'number' ? value : 0;

    // Calculate trend
    let trendPercent: number | null = null;
    let trendDirection: 'up' | 'down' | 'neutral' = 'neutral';

    if (previousValue !== undefined && previousValue !== null && previousValue !== 0) {
      const change = numericValue - previousValue;
      trendPercent = (change / previousValue) * 100;

      if (Math.abs(trendPercent) < 0.1) {
        trendDirection = 'neutral';
      } else if (trendPercent > 0) {
        trendDirection = 'up';
      } else {
        trendDirection = 'down';
      }
    }

    // Format display value
    let displayValue: string;
    if (format === 'decimal') {
      displayValue = numericValue.toFixed(1);
    } else if (format === 'percent') {
      displayValue = `${numericValue.toFixed(2)}%`;
    } else {
      displayValue = numericValue.toLocaleString();
    }

    return (
      <div className="bg-white border border-gray-200 rounded-xl p-4 shadow-xs hover:border-gray-300 transition-colors">
        <div className="text-2xs font-semibold text-gray-500 uppercase tracking-wider mb-1.5">{label}</div>
        <div className="flex items-center justify-between">
          <div className="text-2xl font-bold text-gray-900 tabular-nums">{displayValue}</div>
          {trendPercent !== null && (
            <div className={`inline-flex items-center px-1.5 py-0.5 rounded text-2xs font-bold ${
              trendDirection === 'up'
                ? 'text-emerald-700 bg-emerald-50 border border-emerald-200'
                : trendDirection === 'down'
                  ? 'text-rose-700 bg-rose-50 border border-rose-200'
                  : 'text-gray-600 bg-gray-50 border border-gray-200'
            }`}>
              {trendDirection === 'up' && <TrendingUp size={11} className="mr-0.5" />}
              {trendDirection === 'down' && <TrendingDown size={11} className="mr-0.5" />}
              {trendDirection === 'neutral' && <Minus size={11} className="mr-0.5" />}
              <span>{Math.abs(trendPercent).toFixed(1)}%</span>
            </div>
          )}
        </div>
      </div>
    );
  };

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
            {/sufficient permission|permission for site/i.test(syncError) && (
              <p className="text-xs text-red-700 mt-2">
                The Google account you connected does not have access to this Search Console property.
                Disconnect, then connect again using the Google account that owns or is verified on{' '}
                <strong>{selectedProperty || 'this site'}</strong> in Search Console.
              </p>
            )}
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

      {/* Connected — pick a property before metrics can load */}
      {connected && !selectedProperty && (
        <div className="border border-brand-200 bg-brand-50/50 rounded-lg p-5">
          <div className="flex items-start gap-3">
            <Search size={20} className="text-brand-600 shrink-0 mt-0.5" />
            <div className="flex-1 min-w-0">
              <h3 className="text-sm font-semibold text-gray-900">Select a Search Console property</h3>
              <p className="text-sm text-gray-600 mt-1">
                Google is connected. Choose which site in Search Console you want to track in Digispot.
              </p>

              {loading || loadingProperties ? (
                <div className="mt-4 flex items-center gap-2 text-sm text-gray-600">
                  <RefreshCw size={14} className="animate-spin" />
                  Loading your Search Console properties…
                </div>
              ) : properties.length > 0 ? (
                <div className="mt-4 flex flex-wrap gap-2">
                  <button
                    type="button"
                    onClick={() => {
                      setPendingProperty('');
                      setShowPropertyModal(true);
                    }}
                    className="inline-flex items-center px-4 py-2 text-sm font-medium text-white bg-brand-500 rounded-md hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150"
                  >
                    Choose property
                  </button>
                  <button
                    type="button"
                    onClick={async () => {
                      setLoadingProperties(true);
                      clearError();
                      try {
                        await loadProperties();
                      } finally {
                        setLoadingProperties(false);
                      }
                    }}
                    className="inline-flex items-center px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-md hover:bg-gray-50"
                  >
                    <RefreshCw size={14} className="mr-1.5" />
                    Refresh list
                  </button>
                </div>
              ) : (
                <div className="mt-4 space-y-3">
                  <div className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                    {connectionError ? (
                      <p>{connectionError}</p>
                    ) : unmatchedCount > 0 ? (
                      <p>
                        This Google account does not have Search Console access for{' '}
                        <strong>{siteHost || 'this WordPress site'}</strong>. Other sites in this
                        account are not used. Add and verify this site in Search Console, or connect
                        the Google account that owns it.
                      </p>
                    ) : (
                      <p>
                        No properties were returned. Common causes: the <strong>Google Search Console API</strong> is
                        not enabled in your Google Cloud project, this Google account has no sites in Search Console,
                        or the API needs a few minutes after enabling.
                      </p>
                    )}
                  </div>
                  <ul className="text-xs text-gray-600 list-disc pl-4 space-y-1">
                    <li>
                      Enable the API:{' '}
                      <a
                        href="https://console.cloud.google.com/apis/library/searchconsole.googleapis.com"
                        target="_blank"
                        rel="noopener noreferrer"
                        className="text-brand-600 hover:underline"
                      >
                        Google Search Console API
                      </a>
                    </li>
                    <li>Add and verify your site at{' '}
                      <a href="https://search.google.com/search-console" target="_blank" rel="noopener noreferrer" className="text-brand-600 hover:underline">
                        search.google.com/search-console
                      </a>
                    </li>
                  </ul>
                  <button
                    type="button"
                    onClick={async () => {
                      setLoadingProperties(true);
                      clearError();
                      try {
                        await loadProperties();
                      } finally {
                        setLoadingProperties(false);
                      }
                    }}
                    className="inline-flex items-center px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-md hover:bg-gray-50"
                  >
                    <RefreshCw size={14} className="mr-1.5" />
                    Retry loading properties
                  </button>
                  <button
                    type="button"
                    onClick={disconnect}
                    disabled={loading}
                    className="ml-2 text-sm text-red-600 hover:text-red-700 disabled:opacity-50"
                  >
                    {loading ? 'Disconnecting…' : 'Disconnect this Google account'}
                  </button>
                </div>
              )}
            </div>
          </div>
        </div>
      )}

      {/* Legacy inline picker — kept for narrow layouts when modal dismissed */}
      {properties.length > 0 && !selectedProperty && !showPropertyModal && (
        <div className="border border-gray-200 rounded-lg p-4">
          <label className="block text-sm font-medium text-gray-700 mb-2">Select a Property</label>
          <button
            onClick={() => setShowPropertyModal(true)}
            className="w-full text-sm px-4 py-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50"
          >
            Choose Property...
          </button>
        </div>
      )}

      {/* Metrics Display */}
      {selectedProperty && (
        <>
          {/* Compact Grid: Property | Data Controls */}
          <div className="border border-gray-200 rounded-lg p-3">
            <div className="flex flex-col md:flex-row md:items-center md:justify-between gap-3">
              {/* Left: Property Info + Change */}
              {(() => {
                const { label, value } = formatPropertyDisplay(selectedProperty);
                return (
                  <div className="flex items-center gap-3">
                    <div>
                      <label className="block text-xs text-gray-500 mb-0.5">{label}</label>
                      <div className="text-sm font-medium text-gray-900">{value}</div>
                    </div>
                    <button
                      onClick={handlePropertyChangeClick}
                      disabled={loading || syncing}
                      className="text-xs text-brand-600 hover:text-brand-700 disabled:opacity-50 disabled:cursor-not-allowed"
                    >
                      Change
                    </button>
                  </div>
                );
              })()}

              {/* Right: Data Controls (Time Period + Status + Sync) */}
              <div className="flex items-center gap-3">
                {/* Data Quality Badge */}
                {(() => {
                  // Check if we have any actual data
                  const hasData = cachedSummary?.current && (
                    cachedSummary.current.total_pages > 0 ||
                    cachedSummary.current.total_clicks > 0 ||
                    cachedSummary.current.total_impressions > 0
                  );

                  if (!cachedSummary || !hasData) {
                    const badgeLabel = syncing ? 'Syncing' : syncError ? 'Sync Failed' : 'Not Synced';
                    const badgeDesc = syncing
                      ? 'Fetching data from Google…'
                      : syncError
                        ? 'See error above — fix and click Sync'
                        : 'Click Sync Now to fetch data';
                    const badgeColor = syncError ? 'red' as const : 'yellow' as const;
                    const badgeIcon = syncing ? 'refresh' as const : syncError ? 'alert' as const : 'clock' as const;

                    return (
                      <DataQualityBadge
                        quality={{
                          label: badgeLabel,
                          description: badgeDesc,
                          color: badgeColor,
                          icon: badgeIcon
                        }}
                      />
                    );
                  }

                  const getQuality = () => {
                    if (cachedSummary.is_partial && cachedSummary.sync_progress < 100) {
                      return {
                        label: 'Syncing',
                        description: `${cachedSummary.sync_progress}% complete`,
                        color: 'blue' as const,
                        icon: 'refresh' as const
                      };
                    } else if (cachedSummary.source === 'live') {
                      return {
                        label: 'Live',
                        description: 'Fresh data',
                        color: 'green' as const,
                        icon: 'zap' as const
                      };
                    } else if (cachedSummary.source === 'cache') {
                      return {
                        label: 'Cached',
                        description: 'Data from cache',
                        color: 'gray' as const,
                        icon: 'database' as const
                      };
                    } else {
                      return {
                        label: 'Ready',
                        description: 'Data available',
                        color: 'green' as const,
                        icon: 'check' as const
                      };
                    }
                  };
                  return <DataQualityBadge quality={getQuality()} />;
                })()}

                {/* Sync Button */}
                {shouldHideSyncButton ? (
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
                    disabled={syncing || loadingData}
                    className="text-xs py-1.5 px-3 border border-gray-300 text-gray-700 bg-white rounded-lg hover:bg-gray-50 flex items-center disabled:opacity-50 disabled:cursor-not-allowed whitespace-nowrap"
                  >
                    <RefreshCw size={12} className="mr-1.5" />
                    Sync
                  </button>
                )}

                {/* Time Period Selector */}
                <TimePeriodSelector value={timePeriod} onChange={setTimePeriod} />

              </div>
            </div>
          </div>

          {/* Summary Cards */}
          {gscSummary ? (
            <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
              <MetricCard
                label={`Total Clicks (${timePeriod})`}
                value={gscSummary.total_clicks}
                loading={loadingData}
              />
              <MetricCard
                label={`Total Impressions (${timePeriod})`}
                value={gscSummary.total_impressions}
                loading={loadingData}
              />
              <MetricCard
                label={`Avg CTR (${timePeriod})`}
                value={gscSummary.avg_ctr}
                format="percent"
                loading={loadingData}
              />
              <MetricCard
                label={`Avg Position (${timePeriod})`}
                value={gscSummary.avg_position}
                format="decimal"
                loading={loadingData}
              />
            </div>
          ) : loadingData ? (
            <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
              {[...Array(4)].map((_, i) => (
                <MetricCard key={i} label="Loading..." value={0} loading={true} />
              ))}
            </div>
          ) : (
            <div className="border border-gray-200 rounded-lg p-8 text-center">
              <Search size={48} className="mx-auto text-gray-400 mb-3" />
              <h3 className="text-base font-semibold text-gray-900 mb-2">No Search Console Data Yet</h3>
              <p className="text-sm text-gray-600 mb-4">
                {cachedSummary
                  ? "Your site may not have received any search traffic yet, or data is still being collected by Google."
                  : "Click 'Sync Now' above to fetch your Search Console metrics from Google."}
              </p>
              {!cachedSummary && !shouldHideSyncButton && (
                <button
                  onClick={handleManualSync}
                  disabled={syncing || loadingData}
                  className="inline-flex items-center px-4 py-2 border border-gray-300 text-sm font-medium rounded-lg text-gray-700 bg-white hover:bg-gray-50 disabled:opacity-50"
                >
                  <RefreshCw size={16} className="mr-2" />
                  Sync Now
                </button>
              )}
            </div>
          )}

          <PerformanceInsights window={timePeriod} />
          <IndexCoverage />
          <PerformanceTrendChart days={TIME_PERIOD_DAYS[timePeriod]} />

          {/* Device & Geographic Charts Side by Side */}
          <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
            <DeviceBreakdownChart window={timePeriod} />
            <GeographicAllocationChart window={timePeriod} />
          </div>

          <TopKeywordsTable limit={20} />
          <SEOInsights window={timePeriod} />
        </>
      )}

      {/* Disconnect */}
      <div className="flex justify-end pt-4 border-t border-gray-100">
        <button
          type="button"
          onClick={disconnect}
          disabled={loading}
          className="text-sm text-red-600 hover:text-red-700 disabled:opacity-50 disabled:cursor-not-allowed"
        >
          {loading ? 'Disconnecting…' : 'Disconnect Search Console'}
        </button>
      </div>

      {/* Property Selection Modal */}
      {showPropertyModal && (
        <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
          <div className="bg-white rounded-lg p-6 max-w-md w-full mx-4">
            <h3 className="text-lg font-semibold text-gray-900 mb-4">
              {selectedProperty ? 'Change Property' : 'Select Property'}
            </h3>

            <div className="mb-4">
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Search Console Property
              </label>
              <select
                value={pendingProperty}
                onChange={(e) => setPendingProperty(e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-brand-500 focus:border-brand-500"
              >
                <option value="">-- Select a property --</option>
                {properties.map((prop: any) => (
                  <option key={prop.siteUrl} value={prop.siteUrl}>
                    {prop.siteUrl}
                  </option>
                ))}
              </select>
            </div>

            {selectedProperty && pendingProperty && pendingProperty !== selectedProperty && (
              <div className="mb-4 p-3 bg-yellow-50 border border-yellow-200 rounded-md">
                <p className="text-xs text-yellow-800">
                  <strong>Note:</strong> Changing the property will trigger a new data sync.
                </p>
              </div>
            )}

            <div className="flex justify-end gap-2">
              <button
                onClick={() => {
                  setPropertyPickerDismissed(true);
                  setShowPropertyModal(false);
                  setPendingProperty('');
                }}
                className="px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-md hover:bg-gray-50"
              >
                Cancel
              </button>
              <button
                onClick={confirmPropertyChange}
                disabled={!pendingProperty || (pendingProperty === selectedProperty)}
                className="px-4 py-2 text-sm font-medium text-white bg-brand-500 rounded-md hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 disabled:opacity-50 disabled:cursor-not-allowed"
              >
                {selectedProperty ? 'Change & Sync' : 'Select & Sync'}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};

export default SearchConsoleTab;
