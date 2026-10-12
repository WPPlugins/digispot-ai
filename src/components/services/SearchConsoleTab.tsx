import { GoogleErrorBanner, GoogleAskAdmin } from './GoogleErrorBanner';
import { canAccess } from '../../lib/access';
import React, { useState, useEffect } from 'react';
import { Search, RefreshCw, AlertCircle, Globe, Link as LinkIcon } from 'lucide-react';
import { useServiceConnection } from '../../hooks/useServiceConnection';
import { useSyncManager } from '../../hooks/useSyncManager';
import * as googleApi from '../../api/googleApi';
import { usePeriod } from '../../context/PeriodContext';
import DataQualityBadge from '../DataQualityBadge';
import PerformanceTrendChart from '../gsc-widgets/PerformanceTrendChart';
import TopKeywordsTable from '../gsc-widgets/TopKeywordsTable';
import DeviceBreakdownChart from '../gsc-widgets/DeviceBreakdownChart';
import GeographicAllocationChart from '../gsc-widgets/GeographicAllocationChart';
import SEOInsights from '../gsc-widgets/SEOInsights';
import IndexCoverage from '../gsc-widgets/IndexCoverage';
import IndexStatusPanel from '../gsc-widgets/IndexStatusPanel';
import PerformanceInsights from '../gsc-widgets/PerformanceInsights';
import { ServiceTabSkeleton } from '../ui/skeleton';
import { __, _x, sprintf } from '@wordpress/i18n';
import { interpolate } from '../../lib/i18n';
import { MetricCard } from '../ui/metric-card';
import { AppSelect } from '../ui/app-select';

// Helper function to format property display
const formatPropertyDisplay = (property: string): { label: string; value: string; icon: React.ReactNode } => {
  if (property.startsWith('sc-domain:')) {
    return {
      label: __('Domain Property', 'digispot-ai'),
      value: property.replace('sc-domain:', ''),
      icon: <Globe size={14} className="text-gray-500" aria-hidden="true" />
    };
  } else if (property.startsWith('https://') || property.startsWith('http://')) {
    return {
      label: __('URL Prefix Property', 'digispot-ai'),
      value: property,
      icon: <LinkIcon size={14} className="text-gray-500" aria-hidden="true" />
    };
  }
  return {
    label: __('Property', 'digispot-ai'),
    value: property,
    icon: <Globe size={14} className="text-gray-500" aria-hidden="true" />
  };
};

// The summary API returns ABSOLUTE differences vs the previous period (null
// when history is too short). The card shows a relative % change, so hand it
// the previous value and let it compute the percentage.
const previousFrom = (current: number, delta: number | null | undefined, hasDeltas: boolean): number | null =>
  hasDeltas && typeof delta === 'number' ? current - delta : null;

const SearchConsoleTab: React.FC = () => {
  const { connected, needsReconnect, loading, checking, error: connectionError, properties, selectedProperty, unmatchedCount, unverified, siteHost, connect, disconnect, selectProperty, loadProperties, clearError } =
    useServiceConnection('gsc');

  const [loadingProperties, setLoadingProperties] = useState(false);

  const { syncing, syncError, shouldHideSyncButton, minutesUntilNextSync, triggerSync, setSyncStatus, clearSyncError } =
    useSyncManager('gsc');

  const [gscSummary, setGscSummary] = useState<googleApi.GSCSummaryWithDeltas | null>(null);
  const [cachedSummary, setCachedSummary] = useState<googleApi.GscSummaryResponse | null>(null);
  // The shared performance period (page header dropdown).
  const { period: timePeriod, days: periodDays } = usePeriod();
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
        setDataError(err.message || __('Failed to load data', 'digispot-ai'));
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
      setDataError(err.message || __('Failed to load summary data', 'digispot-ai'));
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
      setSyncStatus(__('Saving property selection...', 'digispot-ai'));
      await selectProperty(pendingProperty);

      setShowPropertyModal(false);

      setSyncStatus(__('Syncing Search Console data...', 'digispot-ai'));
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

  // Connecting Google and choosing the property belong to an administrator.
  if (!canAccess('admin') && (!connected || needsReconnect || !selectedProperty)) {
    return <GoogleAskAdmin service={__('Search Console', 'digispot-ai')} needsReconnect={needsReconnect} />;
  }

  if (!connected || needsReconnect) {
    return (
      <div className="space-y-4">
        {connectionError && (
          <GoogleErrorBanner message={connectionError} onDismiss={clearError} onReconnect={connect} reconnecting={loading} />
        )}

        {needsReconnect ? (
          <div className="border border-amber-200 bg-amber-50/60 rounded-lg p-6 text-center">
            <AlertCircle size={48} className="mx-auto text-amber-500 mb-3" />
            <h3 className="text-base font-semibold text-gray-900 mb-2">{__('Reconnect Search Console', 'digispot-ai')}</h3>
            <p className="text-sm text-gray-600 mb-4">
              {__('Google access expired or was revoked. Reconnect to resume syncing search performance data.', 'digispot-ai')}
            </p>
            <button
              onClick={connect}
              disabled={loading}
              className="inline-flex items-center px-4 py-2 border border-amber-300 text-sm font-medium rounded-lg text-amber-900 bg-white hover:bg-amber-50 disabled:opacity-50"
            >
              {loading ? <RefreshCw size={16} className="mr-2 animate-spin" /> : <Search size={16} className="mr-2" />}
              {__('Reconnect Now', 'digispot-ai')}
            </button>
            <div className="mt-3">
              <button
                type="button"
                onClick={disconnect}
                disabled={loading}
                className="text-sm text-red-600 hover:text-red-700 disabled:opacity-50"
              >
                {loading ? __('Disconnecting…', 'digispot-ai') : __('Disconnect Search Console', 'digispot-ai')}
              </button>
            </div>
          </div>
        ) : (
          <div className="border border-gray-200 rounded-lg p-6 text-center">
            <Search size={48} className="mx-auto text-gray-400 mb-3" />
            <h3 className="text-base font-semibold text-gray-900 mb-2">{__('Connect Search Console', 'digispot-ai')}</h3>
            <p className="text-sm text-gray-600 mb-4">
              {__('Track your site\'s search performance, rankings, and impressions', 'digispot-ai')}
            </p>
            <button
              onClick={connect}
              disabled={loading}
              className="inline-flex items-center px-4 py-2 border border-gray-300 text-sm font-medium rounded-lg text-gray-700 bg-white hover:bg-gray-50 disabled:opacity-50"
            >
              {loading ? <RefreshCw size={16} className="mr-2 animate-spin" /> : <Search size={16} className="mr-2" />}
              {__('Connect Now', 'digispot-ai')}
            </button>
          </div>
        )}
      </div>
    );
  }

  // MetricCard component is now imported from ../ui/metric-card

  return (
    <div className="space-y-4">
      {/* Error Banners */}
      {connectionError && (
          <GoogleErrorBanner message={connectionError} onDismiss={clearError} onReconnect={connect} reconnecting={loading} />
        )}

      {syncError && (
        <GoogleErrorBanner message={syncError} onDismiss={clearSyncError} onReconnect={connect} reconnecting={loading}>
          {/sufficient permission|permission for site/i.test(syncError) && (
              <p className="text-xs text-red-700 mt-2">
                {interpolate(sprintf(_x('The Google account you connected does not have access to this Search Console property. Disconnect, then connect again using the Google account that owns or is verified on <strong>%s</strong> in Search Console.', '%s: selected property', 'digispot-ai'), selectedProperty || __('this site', 'digispot-ai')), { strong: (c) => <strong>{c}</strong> })}
              </p>
            )}
        </GoogleErrorBanner>
      )}

      {dataError && (
        <GoogleErrorBanner message={dataError} tone="yellow" onDismiss={() => setDataError(null)} onReconnect={connect} reconnecting={loading} />
      )}

      {/* Connected — pick a property before metrics can load */}
      {connected && !selectedProperty && (
        <div className="border border-brand-200 bg-brand-50/50 rounded-lg p-5">
          <div className="flex items-start gap-3">
            <Search size={20} className="text-brand-600 shrink-0 mt-0.5" />
            <div className="flex-1 min-w-0">
              <h3 className="text-sm font-semibold text-gray-900">{__('Select a Search Console property', 'digispot-ai')}</h3>
              <p className="text-sm text-gray-600 mt-1">
                {__('Google is connected. Choose which site in Search Console you want to track in Digispot.', 'digispot-ai')}
              </p>

              {loading || loadingProperties ? (
                <div className="mt-4 flex items-center gap-2 text-sm text-gray-600">
                  <RefreshCw size={14} className="animate-spin" />
                  {__('Loading your Search Console properties…', 'digispot-ai')}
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
                    {__('Choose property', 'digispot-ai')}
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
                    {__('Refresh list', 'digispot-ai')}
                  </button>
                </div>
              ) : (
                <div className="mt-4 space-y-3">
                  <div className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                    {connectionError ? (
                      <p>{connectionError}</p>
                    ) : unverified.length > 0 ? (
                      <p>
                        {interpolate(sprintf(_x('<strong>%s</strong> is added in Search Console for this Google account but not verified yet, so Google does not share its data. Verify it in Search Console (Settings → Ownership verification), then click Retry. A site already verified with another Google account works too: add this account under Settings → Users and permissions.', '%s: property URL', 'digispot-ai'), unverified[0]), { strong: (c) => <strong>{c}</strong> })}
                      </p>
                    ) : unmatchedCount > 0 ? (
                      <p>
                        {interpolate(sprintf(_x('This Google account does not have Search Console access for <strong>%s</strong>. Other sites in this account are not used. Add and verify this site in Search Console, or connect the Google account that owns it.', '%s: site host', 'digispot-ai'), siteHost || __('this WordPress site', 'digispot-ai')), { strong: (c) => <strong>{c}</strong> })}
                      </p>
                    ) : (
                      <p>
                        {interpolate(__('No properties were returned. Common causes: the <strong>Google Search Console API</strong> is not enabled in your Google Cloud project, this Google account has no sites in Search Console, or the API needs a few minutes after enabling.', 'digispot-ai'), { strong: (c) => <strong>{c}</strong> })}
                      </p>
                    )}
                  </div>
                  <ul className="text-xs text-gray-600 list-disc pl-4 space-y-1">
                    <li>
                      {interpolate(__('Enable the API: <a>Google Search Console API</a>', 'digispot-ai'), { a: (c) => <a
                        href="https://console.cloud.google.com/apis/library/searchconsole.googleapis.com"
                        target="_blank"
                        rel="noopener noreferrer"
                        className="text-brand-600 hover:underline"
                      >{c}</a> })}
                    </li>
                    <li>{interpolate(__('Add and verify your site at <a>search.google.com/search-console</a>', 'digispot-ai'), { a: (c) => <a href="https://search.google.com/search-console" target="_blank" rel="noopener noreferrer" className="text-brand-600 hover:underline">{c}</a> })}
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
                    {__('Retry loading properties', 'digispot-ai')}
                  </button>
                  <button
                    type="button"
                    onClick={disconnect}
                    disabled={loading}
                    className="ml-2 text-sm text-red-600 hover:text-red-700 disabled:opacity-50"
                  >
                    {loading ? __('Disconnecting…', 'digispot-ai') : __('Disconnect this Google account', 'digispot-ai')}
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
          <label className="block text-sm font-medium text-gray-700 mb-2">{__('Select a Property', 'digispot-ai')}</label>
          <button
            onClick={() => setShowPropertyModal(true)}
            className="w-full text-sm px-4 py-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50"
          >
            {__('Choose Property...', 'digispot-ai')}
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
                const { label, value, icon } = formatPropertyDisplay(selectedProperty);
                return (
                  <div className="flex items-center gap-3">
                    <div className="flex items-center justify-center w-8 h-8 rounded-full bg-gray-50 border border-gray-200">
                      {icon}
                    </div>
                    <div>
                      <label className="block text-2xs text-gray-500 mb-0.5 font-medium uppercase tracking-wider">{label}</label>
                      <div className="text-sm font-semibold text-gray-900 leading-tight">{value}</div>
                    </div>
                    <button
                      onClick={handlePropertyChangeClick}
                      disabled={loading || syncing}
                      className="ml-2 text-xs font-medium text-brand-600 hover:text-brand-700 hover:underline disabled:opacity-50 disabled:cursor-not-allowed"
                    >
                      {__('Change', 'digispot-ai')}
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
                    const badgeLabel = syncing ? 'Syncing' : syncError ? __('Sync Failed', 'digispot-ai') : __('Not Synced', 'digispot-ai');
                    const badgeDesc = syncing
                      ? __('Fetching data from Google…', 'digispot-ai')
                      : syncError
                        ? __('See error above — fix and click Sync', 'digispot-ai')
                        : __('Click Sync Now to fetch data', 'digispot-ai');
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
                        label: __('Syncing', 'digispot-ai'),
                        description: sprintf(_x('%s%% complete', '%s: sync progress', 'digispot-ai'), cachedSummary.sync_progress),
                        color: 'blue' as const,
                        icon: 'refresh' as const
                      };
                    } else if (cachedSummary.source === 'live') {
                      return {
                        label: __('Live', 'digispot-ai'),
                        description: __('Fresh data', 'digispot-ai'),
                        color: 'green' as const,
                        icon: 'zap' as const
                      };
                    } else if (cachedSummary.source === 'cache') {
                      return {
                        label: __('Cached', 'digispot-ai'),
                        description: __('Data from cache', 'digispot-ai'),
                        color: 'gray' as const,
                        icon: 'database' as const
                      };
                    } else {
                      return {
                        label: __('Ready', 'digispot-ai'),
                        description: __('Data available', 'digispot-ai'),
                        color: 'green' as const,
                        icon: 'check' as const
                      };
                    }
                  };
                  return <DataQualityBadge quality={getQuality()} />;
                })()}

                {/* Sync Button */}
                {shouldHideSyncButton ? (
                  <div className="text-xs py-1.5 px-3 border border-gray-200 text-gray-600 bg-gray-50 rounded-lg flex items-center whitespace-nowrap font-medium">
                    {syncing ? (
                      <>
                        <RefreshCw size={12} className="mr-1.5 animate-spin" />
                        {__('Syncing...', 'digispot-ai')}
                      </>
                    ) : (
                      <>⏱ {minutesUntilNextSync}m</>
                    )}
                  </div>
                ) : (
                  <button
                    onClick={handleManualSync}
                    disabled={syncing || loadingData}
                    className="text-xs py-1.5 px-3 border border-brand-200 text-brand-700 bg-brand-50 rounded-lg hover:bg-brand-100 hover:border-brand-300 flex items-center disabled:opacity-50 disabled:cursor-not-allowed whitespace-nowrap font-medium transition-colors"
                  >
                    <RefreshCw size={12} className="mr-1.5" />
                    {__('Sync Now', 'digispot-ai')}
                  </button>
                )}

                {/* Time Period Selector */}

              </div>
            </div>
          </div>

          {/* Summary Cards */}
          {gscSummary ? (
            <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
              <MetricCard
                label={sprintf(_x('Total Clicks (%s)', '%s: time period', 'digispot-ai'), timePeriod)}
                value={gscSummary.total_clicks}
                previousValue={previousFrom(gscSummary.total_clicks, gscSummary.delta_clicks, gscSummary.has_deltas)}
                loading={loadingData}
              />
              <MetricCard
                label={sprintf(_x('Total Impressions (%s)', '%s: time period', 'digispot-ai'), timePeriod)}
                value={gscSummary.total_impressions}
                previousValue={previousFrom(gscSummary.total_impressions, gscSummary.delta_impressions, gscSummary.has_deltas)}
                loading={loadingData}
              />
              <MetricCard
                label={sprintf(_x('Avg CTR (%s)', '%s: time period', 'digispot-ai'), timePeriod)}
                value={gscSummary.avg_ctr}
                previousValue={previousFrom(gscSummary.avg_ctr, gscSummary.delta_ctr, gscSummary.has_deltas)}
                format="percent"
                loading={loadingData}
              />
              <MetricCard
                label={sprintf(_x('Avg Position (%s)', '%s: time period', 'digispot-ai'), timePeriod)}
                value={gscSummary.avg_position}
                previousValue={previousFrom(gscSummary.avg_position, gscSummary.delta_position, gscSummary.has_deltas)}
                format="decimal"
                invertColor={true}
                loading={loadingData}
              />
            </div>
          ) : loadingData ? (
            <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
              {[...Array(4)].map((_, i) => (
                <MetricCard key={i} label={__('Loading...', 'digispot-ai')} value={0} loading={true} />
              ))}
            </div>
          ) : (
            <div className="border border-gray-200 rounded-lg p-8 text-center">
              <Search size={48} className="mx-auto text-gray-400 mb-3" />
              <h3 className="text-base font-semibold text-gray-900 mb-2">{__('No Search Console Data Yet', 'digispot-ai')}</h3>
              <p className="text-sm text-gray-600 mb-4">
                {cachedSummary
                  ? __('Your site may not have received any search traffic yet, or data is still being collected by Google.', 'digispot-ai')
                  : __('Click \'Sync Now\' above to fetch your Search Console metrics from Google.', 'digispot-ai')}
              </p>
              {!cachedSummary && !shouldHideSyncButton && (
                <button
                  onClick={handleManualSync}
                  disabled={syncing || loadingData}
                  className="inline-flex items-center px-4 py-2 border border-gray-300 text-sm font-medium rounded-lg text-gray-700 bg-white hover:bg-gray-50 disabled:opacity-50"
                >
                  <RefreshCw size={16} className="mr-2" />
                  {__('Sync Now', 'digispot-ai')}
                </button>
              )}
            </div>
          )}

          <PerformanceInsights window={timePeriod} />
          {/* Coverage overview and per-page verdicts — stacked vertically because
              IndexCoverage is compact while IndexStatusPanel is a full table;
              side-by-side creates an unappealing whitespace imbalance. */}
          <IndexCoverage />
          <IndexStatusPanel />
          <PerformanceTrendChart days={periodDays} />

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
      {canAccess('admin') && (
        <div className="flex justify-end pt-4 border-t border-gray-100">
          <button
            type="button"
            onClick={disconnect}
            disabled={loading}
            className="text-sm text-red-600 hover:text-red-700 disabled:opacity-50 disabled:cursor-not-allowed"
          >
            {loading ? __('Disconnecting…', 'digispot-ai') : __('Disconnect Search Console', 'digispot-ai')}
          </button>
        </div>
      )}

      {/* Property Selection Modal */}
      {showPropertyModal && (
        <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
          <div className="bg-white rounded-lg p-6 max-w-md w-full mx-4">
            <h3 className="text-base font-semibold text-gray-900 mb-4">
              {selectedProperty ? __('Change Property', 'digispot-ai') : __('Select Property', 'digispot-ai')}
            </h3>

            <div className="mb-4">
              <label htmlFor="digispot-gsc-property" className="block text-sm font-medium text-gray-700 mb-2">
                {__('Search Console Property', 'digispot-ai')}
              </label>
              <AppSelect
                id="digispot-gsc-property"
                value={pendingProperty}
                onChange={setPendingProperty}
                options={[
                  { value: '', label: __('-- Select a property --', 'digispot-ai') },
                  ...properties.map((prop: any) => ({ value: prop.siteUrl, label: prop.siteUrl })),
                ]}
              />
            </div>

            {selectedProperty && pendingProperty && pendingProperty !== selectedProperty && (
              <div className="mb-4 p-3 bg-yellow-50 border border-yellow-200 rounded-md">
                <p className="text-xs text-yellow-800">
                  {interpolate(__('<strong>Note:</strong> Changing the property will trigger a new data sync.', 'digispot-ai'), { strong: (c) => <strong>{c}</strong> })}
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
                {__('Cancel', 'digispot-ai')}
              </button>
              <button
                onClick={confirmPropertyChange}
                disabled={!pendingProperty || (pendingProperty === selectedProperty)}
                className="px-4 py-2 text-sm font-medium text-white bg-brand-500 rounded-md hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 disabled:opacity-50 disabled:cursor-not-allowed"
              >
                {selectedProperty ? __('Change & Sync', 'digispot-ai') : __('Select & Sync', 'digispot-ai')}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};

export default SearchConsoleTab;
