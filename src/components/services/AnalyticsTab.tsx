import { GoogleErrorBanner, GoogleAskAdmin } from './GoogleErrorBanner';
import { canAccess } from '../../lib/access';
import React, { useState, useEffect } from 'react';
import {
  PieChart, Pie, Cell, LineChart, Line, XAxis, YAxis, CartesianGrid,
  Tooltip, Legend, ResponsiveContainer,
} from 'recharts';
import {
  BarChart3, RefreshCw, AlertCircle, Globe, Smartphone, FileText, Radio, Info,
} from 'lucide-react';
import { useServiceConnection } from '../../hooks/useServiceConnection';
import { useSyncManager } from '../../hooks/useSyncManager';
import * as googleApi from '../../api/googleApi';
import { ServiceTabSkeleton } from '../ui/skeleton';
import { PERIOD_DAYS } from '../TimePeriodSelector';
import { usePeriod } from '../../context/PeriodContext';
import { useGoogleIncidents } from '../../hooks/useGoogleIncidents';
import { overlayRanges } from '../../lib/incidents';
import { incidentAreas, IncidentLegend, incidentTooltipLabel } from '../gsc-widgets/IncidentOverlay';
import { __, _x, sprintf } from '@wordpress/i18n';
import { interpolate } from '../../lib/i18n';
import { MetricCard } from '../ui/metric-card';
import { AppSelect } from '../ui/app-select';
const DEVICE_COLORS: Record<string, string> = {
  mobile: '#3b82f6',
  desktop: '#10b981',
  tablet: '#f59e0b',
};

const COUNTRY_COLORS = ['#3b82f6', '#f97316', '#9ca3af', '#fbbf24', '#06b6d4', '#10b981', '#8b5cf6'];
const CHANNEL_COLORS = ['#2563eb', '#16a34a', '#ea580c', '#9333ea', '#0891b2', '#db2777', '#65a30d', '#64748b'];

const formatDuration = (seconds: number | null): string => {
  if (seconds === null) return '—';
  if (!seconds) return '0:00';
  const m = Math.floor(seconds / 60);
  const s = Math.round(seconds % 60);
  return `${m}:${s.toString().padStart(2, '0')}`;
};

const formatNumber = (num: number): string => {
  if (num >= 1000) return (num / 1000).toFixed(1) + 'K';
  return num.toString();
};

const formatDate = (dateStr: string) => {
  const date = new Date(dateStr);
  return date.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
};

const AnalyticsTab: React.FC = () => {
  const { connected, needsReconnect, loading, checking, error: connectionError, properties, selectedProperty, unmatchedCount, siteHost, connect, disconnect, selectProperty, loadProperties, clearError } =
    useServiceConnection('analytics');

  const { syncing, syncError, shouldHideSyncButton, minutesUntilNextSync, triggerSync, clearSyncError } =
    useSyncManager('ga4');

  // The shared performance period (page header dropdown). Named `window` as before; shadows the global.
  const { period: window } = usePeriod();
  const { data: incidents } = useGoogleIncidents(window);
  const [insights, setInsights] = useState<googleApi.AnalyticsInsights | null>(null);
  const [dataError, setDataError] = useState<string | null>(null);
  const [loadingData, setLoadingData] = useState(false);

  useEffect(() => {
    if (connected && selectedProperty) {
      loadInsights();
    }
  }, [connected, selectedProperty, window]);

  const loadInsights = async () => {
    if (!selectedProperty) return;

    setLoadingData(true);
    setDataError(null);

    try {
      const data = await googleApi.getAnalyticsInsights(window);
      setInsights(data);
    } catch (err: any) {
      console.error('Failed to load Analytics insights:', err);
      setDataError(googleApi.toUserDataLoadMessage(err));
      setInsights(null);
    } finally {
      setLoadingData(false);
    }
  };

  const handlePropertyChange = async (property: string) => {
    clearError();
    clearSyncError();

    try {
      await selectProperty(property);
      await triggerSync();
      await loadInsights();
    } catch (error: any) {
      console.error('Analytics setup error:', error);
    }
  };

  const handleManualSync = async () => {
    clearSyncError();

    try {
      await triggerSync();
      await loadInsights();
    } catch (error: any) {
      console.error('Analytics sync error:', error);
    }
  };

  if (checking) {
    return <ServiceTabSkeleton metrics={4} />;
  }

  // Connecting Google and choosing the property belong to an administrator.
  if (!canAccess('admin') && (!connected || needsReconnect || !selectedProperty)) {
    return <GoogleAskAdmin service={__('Google Analytics', 'digispot-ai')} needsReconnect={needsReconnect} />;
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
            <h3 className="text-base font-semibold text-gray-900 mb-2">{__('Reconnect Google Analytics', 'digispot-ai')}</h3>
            <p className="text-sm text-gray-600 mb-4">
              {__('Google access expired or was revoked. Reconnect to resume syncing analytics data.', 'digispot-ai')}
            </p>
            <button
              onClick={connect}
              disabled={loading}
              className="inline-flex items-center px-4 py-2 border border-amber-300 text-sm font-medium rounded-lg text-amber-900 bg-white hover:bg-amber-50 disabled:opacity-50"
            >
              {loading ? <RefreshCw size={16} className="mr-2 animate-spin" /> : <BarChart3 size={16} className="mr-2" />}
              {__('Reconnect Now', 'digispot-ai')}
            </button>
          </div>
        ) : (
          <div className="border border-gray-200 rounded-lg p-6 text-center">
            <BarChart3 size={48} className="mx-auto text-gray-400 mb-3" />
            <h3 className="text-base font-semibold text-gray-900 mb-2">{__('Connect Google Analytics', 'digispot-ai')}</h3>
            <p className="text-sm text-gray-600 mb-4">
              {__('Track user behavior, sessions, bounce rates, and conversions', 'digispot-ai')}
            </p>
            <button
              onClick={connect}
              disabled={loading}
              className="inline-flex items-center px-4 py-2 border border-gray-300 text-sm font-medium rounded-lg text-gray-700 bg-white hover:bg-gray-50 disabled:opacity-50"
            >
              {loading ? <RefreshCw size={16} className="mr-2 animate-spin" /> : <BarChart3 size={16} className="mr-2" />}
              {__('Connect Now', 'digispot-ai')}
            </button>
          </div>
        )}
      </div>
    );
  }

  // MetricCard is now imported from ../ui/metric-card
  const windowLabel = String(PERIOD_DAYS[window]);
  const hasInsights = !!insights && insights.summary.pages_with_data > 0;

  return (
    <div className="space-y-4">
      {connectionError && (
          <GoogleErrorBanner message={connectionError} onDismiss={clearError} onReconnect={connect} reconnecting={loading} />
        )}

      {syncError && (
        <GoogleErrorBanner message={syncError} onDismiss={clearSyncError} onReconnect={connect} reconnecting={loading} />
      )}

      {dataError && (
        <GoogleErrorBanner message={dataError} tone="yellow" onDismiss={() => setDataError(null)} onReconnect={connect} reconnecting={loading} />
      )}

      {connected && !selectedProperty && properties.length === 0 && !loading && (
        <div className="border border-blue-200 bg-blue-50/50 rounded-lg p-5">
          <div className="flex items-start gap-3">
            <BarChart3 size={20} className="text-blue-600 shrink-0 mt-0.5" />
            <div className="flex-1">
              <h3 className="text-sm font-semibold text-gray-900">
                {unmatchedCount > 0 ? __('No Analytics property for this site', 'digispot-ai') : __('Select a Google Analytics property', 'digispot-ai')}
              </h3>
              <p className="text-sm text-gray-600 mt-1">
                {unmatchedCount > 0 ? (
                  <>
                    {interpolate(sprintf(_x('This Google account does not have a GA4 property whose web stream is <strong>%s</strong>. Other Analytics properties are not used. Connect the Google account that owns this site in Analytics, or add a web stream for this domain.', '%s: site host', 'digispot-ai'), siteHost || __('this WordPress site', 'digispot-ai')), { strong: (c) => <strong>{c}</strong> })}
                  </>
                ) : (
                  <>{__('Analytics is connected, but no GA4 properties were found for this Google account.', 'digispot-ai')}</>
                )}
              </p>
              <ul className="text-xs text-gray-600 mt-2 list-disc list-inside space-y-1">
                <li>{__('Connect with the Google account that has access to your GA4 property', 'digispot-ai')}</li>
                <li>{interpolate(__('Enable <strong>Google Analytics Admin API</strong> and <strong2>Google Analytics Data API</strong2> in Google Cloud Console', 'digispot-ai'), { strong: (c) => <strong>{c}</strong>, strong2: (c) => <strong>{c}</strong> })}</li>
              </ul>
              <button
                type="button"
                onClick={loadProperties}
                disabled={loading}
                className="mt-3 inline-flex items-center px-3 py-1.5 text-sm border border-gray-300 rounded-md hover:bg-white"
              >
                <RefreshCw size={14} className="mr-1.5" />
                {__('Retry loading properties', 'digispot-ai')}
              </button>
            </div>
          </div>
        </div>
      )}

      {properties && properties.length > 0 && (
        <div className="bg-white border border-gray-200 rounded-xl p-4 shadow-xs">
          <div className="flex flex-col md:flex-row md:items-end md:justify-between gap-3">
            <div className="flex-1">
              <label htmlFor="digispot-ga4-property" className="block text-2xs font-semibold uppercase tracking-wider text-gray-500 mb-1">
                {__('Analytics Property', 'digispot-ai')}
              </label>
              <AppSelect
                id="digispot-ga4-property"
                value={selectedProperty || ''}
                onChange={handlePropertyChange}
                disabled={loading || syncing}
                size="sm"
                options={[
                  { value: '', label: __('-- Select a property --', 'digispot-ai') },
                  ...properties.flatMap((account: any) =>
                    (account.propertySummaries ?? []).map((prop: any) => ({ value: prop.property, label: prop.displayName }))
                  ),
                ]}
              />
            </div>

            {selectedProperty && (
              <div className="flex items-center gap-2">
                {shouldHideSyncButton ? (
                  <div className="text-xs py-1.5 px-3 border border-gray-200 text-gray-600 rounded-lg flex items-center whitespace-nowrap bg-gray-50">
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
                    className="text-xs py-1.5 px-3 border border-gray-300 text-gray-700 bg-white rounded-lg hover:bg-gray-50 flex items-center disabled:opacity-50 disabled:cursor-not-allowed whitespace-nowrap shadow-xs font-medium"
                  >
                    <RefreshCw size={12} className="mr-1.5" />
                    {__('Sync', 'digispot-ai')}
                  </button>
                )}
              </div>
            )}
          </div>
        </div>
      )}

      {!selectedProperty && properties && properties.length > 0 && (
        <div className="bg-white border border-gray-200 rounded-xl p-6 text-center shadow-xs">
          <p className="text-sm text-gray-800 font-semibold mb-1">{__('Select a property to view metrics', 'digispot-ai')}</p>
          <p className="text-xs text-gray-500">{__('Choose an Analytics property from the dropdown above', 'digispot-ai')}</p>
        </div>
      )}

      {selectedProperty && (
        <>
          {/* KPI row */}
          <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-5 gap-3">
            <MetricCard label={sprintf(_x('Sessions (%sd)', '%s: window label', 'digispot-ai'), windowLabel)} value={insights?.summary.total_sessions ?? '0'} loading={loadingData} />
            <MetricCard
              label={sprintf(_x('Daily Users (sum, %sd)', '%s: window label', 'digispot-ai'), windowLabel)}
              value={insights?.summary.daily_users_sum ?? '0'}
              loading={loadingData}
              hint={sprintf(_x('Sum of each day\'s active users over the last %s days. GA4\'s own "Users" counts each visitor once per range, so this runs higher when people return on more than one day. Use Sessions to compare against the GA4 dashboard.', '%s: window label', 'digispot-ai'), windowLabel)}
            />
            <MetricCard label={__('Bounce Rate', 'digispot-ai')} value={insights?.summary.avg_bounce_rate ?? 0} format="percent" loading={loadingData} />
            <MetricCard label={__('Avg Session', 'digispot-ai')} value={formatDuration(insights?.summary.avg_session_duration ?? null)} loading={loadingData} />
            <MetricCard label={__('Conversions', 'digispot-ai')} value={insights?.summary.total_conversions ?? '0'} loading={loadingData} />
          </div>

          {loadingData ? (
            <div className="bg-white border border-gray-200 rounded-xl p-10 text-center shadow-xs">
              <RefreshCw className="animate-spin text-blue-600 mx-auto mb-2" size={24} />
              <p className="text-xs text-gray-500 font-medium">{__('Loading analytics insights…', 'digispot-ai')}</p>
            </div>
          ) : !hasInsights ? (
            <div className="bg-white border border-gray-200 rounded-xl p-8 text-center shadow-xs">
              <BarChart3 size={32} className="mx-auto text-gray-400 mb-2" />
              <p className="text-sm font-semibold text-gray-800">{__('No data available yet', 'digispot-ai')}</p>
              <p className="text-xs text-gray-500 mt-1">{__('Sync to load location, device, and page-level analytics', 'digispot-ai')}</p>
            </div>
          ) : (
            <>
              {/* Trend for the selected window */}
              {insights!.trend.length > 0 && (
                <div className="bg-white rounded-xl border border-gray-200 p-5 shadow-xs">
                  <div className="flex items-center justify-between mb-4">
                    <div className="flex items-center">
                      <BarChart3 size={18} className="text-blue-600 mr-2" />
                      <h3 className="text-sm font-bold text-gray-900">{__('Users & Sessions Over Time', 'digispot-ai')}</h3>
                    </div>
                    <div className="text-2xs font-semibold text-gray-400 uppercase tracking-wide">{sprintf(_x('Last %s days', '%s: window label', 'digispot-ai'), windowLabel)}</div>
                  </div>
                  <ResponsiveContainer width="100%" height={260}>
                    <LineChart data={insights!.trend} margin={{ top: 5, right: 20, left: 0, bottom: 5 }}>
                      <CartesianGrid strokeDasharray="3 3" stroke="#f0f0f0" />
                      {incidentAreas(overlayRanges(incidents.incidents, insights!.trend.map((t) => t.metric_date)))}
                      <XAxis dataKey="metric_date" tickFormatter={formatDate} tick={{ fontSize: 11 }} stroke="#94a3b8" />
                      <YAxis tick={{ fontSize: 11 }} stroke="#94a3b8" tickFormatter={formatNumber} />
                      <Tooltip
                        contentStyle={{ backgroundColor: 'rgba(255,255,255,0.96)', border: '1px solid #e2e8f0', borderRadius: '8px', fontSize: '12px', boxShadow: '0 2px 8px rgba(0,0,0,0.06)' }}
                        formatter={(value: any, name: string) => [(value ?? 0).toLocaleString(), name]}
                        labelFormatter={(label) => incidentTooltipLabel(String(label), incidents.incidents, formatDate(label))}
                      />
                      <Legend wrapperStyle={{ fontSize: '12px' }} />
                      <Line type="monotone" dataKey="users" stroke="#2563eb" strokeWidth={2.5} dot={false} name="Users" activeDot={{ r: 4 }} />
                      <Line type="monotone" dataKey="sessions" stroke="#10b981" strokeWidth={2.5} dot={false} name="Sessions" activeDot={{ r: 4 }} />
                    </LineChart>
                  </ResponsiveContainer>
                  <IncidentLegend ranges={overlayRanges(incidents.incidents, insights!.trend.map((t) => t.metric_date))} incidents={incidents.incidents} />
                </div>
              )}

              <div className="grid grid-cols-1 lg:grid-cols-2 gap-3.5">
                {/* Device breakdown */}
                <div className="bg-white rounded-xl border border-gray-200 p-4 shadow-xs">
                  <div className="flex items-center justify-between mb-3">
                    <div className="flex items-center gap-2">
                      <Smartphone size={15} className="text-gray-600" />
                      <h3 className="text-xs font-bold text-gray-900 uppercase tracking-wide">{__('Device Breakdown', 'digispot-ai')}</h3>
                    </div>
                    <div className="text-2xs text-gray-400 font-semibold uppercase">{sprintf(_x('Last %s days', '%s: window label', 'digispot-ai'), windowLabel)}</div>
                  </div>
                  {insights!.devices.devices.length === 0 ? (
                    <div className="text-center text-gray-500 py-8 text-xs">{__('No device data yet — sync to populate', 'digispot-ai')}</div>
                  ) : (
                    <>
                      <div className="flex items-center gap-6">
                        <div className="flex-shrink-0">
                          <ResponsiveContainer width={180} height={180}>
                            <PieChart>
                              <Pie
                                data={insights!.devices.devices.map((d) => ({ name: d.device_category, value: d.sessions }))}
                                cx="50%" cy="50%" innerRadius={50} outerRadius={75}
                                dataKey="value" stroke="white" strokeWidth={2}
                              >
                                {insights!.devices.devices.map((d, i) => (
                                  <Cell key={i} fill={DEVICE_COLORS[d.device_category] || '#94a3b8'} />
                                ))}
                              </Pie>
                              <Tooltip formatter={(value: any) => (value ?? 0).toLocaleString() + ' sessions'} />
                            </PieChart>
                          </ResponsiveContainer>
                        </div>
                        <div className="flex-1 space-y-2">
                          {insights!.devices.devices.map((d, i) => (
                            <div key={i} className="flex items-center justify-between text-xs">
                              <div className="flex items-center gap-2">
                                <div className="w-2.5 h-2.5 rounded-full flex-shrink-0" style={{ backgroundColor: DEVICE_COLORS[d.device_category] || '#94a3b8' }} />
                                <span className="text-gray-700 capitalize font-medium">{d.device_category}</span>
                              </div>
                              <div className="font-bold text-gray-900 tabular-nums">{d.percentage.toFixed(1)}%</div>
                            </div>
                          ))}
                        </div>
                      </div>
                    </>
                  )}
                </div>

                {/* Geographic allocation */}
                <div className="bg-white rounded-xl border border-gray-200 p-4 shadow-xs">
                  <div className="flex items-center justify-between mb-3">
                    <div className="flex items-center gap-2">
                      <Globe size={15} className="text-gray-600" />
                      <h3 className="text-xs font-bold text-gray-900 uppercase tracking-wide">{__('Top Locations', 'digispot-ai')}</h3>
                    </div>
                    <div className="text-2xs text-gray-400 font-semibold uppercase">{sprintf(_x('Last %s days', '%s: window label', 'digispot-ai'), windowLabel)}</div>
                  </div>
                  {insights!.countries.length === 0 ? (
                    <div className="text-center text-gray-500 py-8 text-xs">{__('No location data yet — sync to populate', 'digispot-ai')}</div>
                  ) : (
                    <div className="flex items-center gap-6">
                      <div className="flex-shrink-0">
                        <ResponsiveContainer width={180} height={180}>
                          <PieChart>
                            <Pie
                              data={insights!.countries.slice(0, 7).map((c) => ({ name: c.country_name, value: c.sessions }))}
                              cx="50%" cy="50%" innerRadius={50} outerRadius={75}
                              dataKey="value" stroke="white" strokeWidth={2}
                            >
                              {insights!.countries.slice(0, 7).map((_, i) => (
                                <Cell key={i} fill={COUNTRY_COLORS[i % COUNTRY_COLORS.length]} />
                              ))}
                            </Pie>
                            <Tooltip formatter={(value: any) => (value ?? 0).toLocaleString() + ' sessions'} />
                          </PieChart>
                        </ResponsiveContainer>
                      </div>
                      <div className="flex-1 space-y-1.5">
                        {insights!.countries.slice(0, 5).map((c, i) => (
                          <div key={i} className="flex items-center justify-between text-xs">
                            <div className="flex items-center gap-2 min-w-0">
                              <div className="w-2.5 h-2.5 rounded-full flex-shrink-0" style={{ backgroundColor: COUNTRY_COLORS[i % COUNTRY_COLORS.length] }} />
                              <span className="text-gray-700 truncate font-medium">{c.country_name}</span>
                            </div>
                            <div className="font-bold text-gray-900 ml-2 tabular-nums">{c.percentage.toFixed(1)}%</div>
                          </div>
                        ))}
                      </div>
                    </div>
                  )}
                </div>
              </div>

              <div className="grid grid-cols-1 lg:grid-cols-2 gap-3.5">
                {/* Traffic channels */}
                <div className="bg-white rounded-xl border border-gray-200 p-4 shadow-xs">
                  <div className="flex items-center justify-between mb-3">
                    <div className="flex items-center gap-2">
                      <Radio size={15} className="text-gray-600" />
                      <h3 className="text-xs font-bold text-gray-900 uppercase tracking-wide">{__('Traffic Channels', 'digispot-ai')}</h3>
                      <span
                        className="inline-flex"
                        title={__('Always shows the last 7 days, independent of the period selector above — traffic-source data is only synced for the 7-day window today.', 'digispot-ai')}
                      >
                        <Info size={12} className="text-gray-400" />
                      </span>
                    </div>
                    <div className="text-2xs text-gray-400 font-semibold uppercase">{__('Last 7 days', 'digispot-ai')}</div>
                  </div>
                  {insights!.traffic_channels.channels.length === 0 ? (
                    <div className="text-center text-gray-500 py-8 text-xs">{__('No channel data yet — sync to populate', 'digispot-ai')}</div>
                  ) : (
                    <div className="space-y-2.5">
                      {insights!.traffic_channels.channels.map((ch, i) => (
                        <div key={i}>
                          <div className="flex items-center justify-between text-xs mb-1">
                            <span className="text-gray-700 font-medium">{ch.channel}</span>
                            <span className="font-bold text-gray-900 tabular-nums">{ch.sessions.toLocaleString()} · {ch.percentage.toFixed(1)}%</span>
                          </div>
                          <div className="h-2 bg-gray-100 rounded-full overflow-hidden">
                            <div
                              className="h-full rounded-full transition-all duration-300 hover:opacity-80"
                              style={{ width: `${ch.percentage}%`, backgroundColor: CHANNEL_COLORS[i % CHANNEL_COLORS.length] }}
                            />
                          </div>
                        </div>
                      ))}
                    </div>
                  )}
                </div>

                {/* Top pages */}
                <div className="bg-white rounded-xl border border-gray-200 p-4 shadow-xs">
                  <div className="flex items-center gap-2 mb-3">
                    <FileText size={15} className="text-gray-600" />
                    <h3 className="text-xs font-bold text-gray-900 uppercase tracking-wide">{__('Top Pages', 'digispot-ai')}</h3>
                  </div>
                  {insights!.top_pages.length === 0 ? (
                    <div className="text-center text-gray-500 py-8 text-xs">{__('No page data yet — sync to populate', 'digispot-ai')}</div>
                  ) : (
                    <div className="overflow-x-auto">
                      <table className="w-full text-xs">
                        <thead>
                          <tr className="text-left text-2xs font-semibold text-gray-400 uppercase tracking-wide border-b border-gray-100">
                            <th className="pb-2">{__('Page', 'digispot-ai')}</th>
                            <th className="pb-2 text-right">{__('Sessions', 'digispot-ai')}</th>
                            <th className="pb-2 text-right">{__('Bounce', 'digispot-ai')}</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-50">
                          {insights!.top_pages.slice(0, 8).map((p, i) => (
                            <tr key={i} className="hover:bg-gray-50 transition-colors">
                              <td className="py-2 pr-2 max-w-[220px]">
                                {p.edit_link ? (
                                  <a href={p.edit_link} className="text-blue-600 hover:text-blue-800 font-medium truncate block" title={p.url}>
                                    {p.title}
                                  </a>
                                ) : (
                                  <span className="text-gray-800 font-medium truncate block" title={p.url}>{p.title}</span>
                                )}
                              </td>
                              <td className="py-2 text-right font-bold text-gray-900 tabular-nums">{p.sessions.toLocaleString()}</td>
                              <td className="py-2 text-right text-gray-500 tabular-nums">{p.bounce_rate.toFixed(0)}%</td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                </div>
              </div>
            </>
          )}
        </>
      )}

      {canAccess('admin') && (
        <div className="flex justify-end pt-4 border-t border-gray-100">
          <button
            type="button"
            onClick={disconnect}
            disabled={loading}
            className="text-sm text-red-600 hover:text-red-700 disabled:opacity-50 disabled:cursor-not-allowed"
          >
            {loading ? __('Disconnecting…', 'digispot-ai') : __('Disconnect Analytics', 'digispot-ai')}
          </button>
        </div>
      )}
    </div>
  );
};

export default AnalyticsTab;
