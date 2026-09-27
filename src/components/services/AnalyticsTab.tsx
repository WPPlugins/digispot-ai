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
import TimePeriodSelector, { type TimePeriod } from '../TimePeriodSelector';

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

  const [window, setWindow] = useState<TimePeriod>('90d');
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
            <h3 className="text-base font-semibold text-gray-900 mb-2">Reconnect Google Analytics</h3>
            <p className="text-sm text-gray-600 mb-4">
              Google access expired or was revoked. Reconnect to resume syncing analytics data.
            </p>
            <button
              onClick={connect}
              disabled={loading}
              className="inline-flex items-center px-4 py-2 border border-amber-300 text-sm font-medium rounded-lg text-amber-900 bg-white hover:bg-amber-50 disabled:opacity-50"
            >
              {loading ? <RefreshCw size={16} className="mr-2 animate-spin" /> : <BarChart3 size={16} className="mr-2" />}
              Reconnect Now
            </button>
          </div>
        ) : (
          <div className="border border-gray-200 rounded-lg p-6 text-center">
            <BarChart3 size={48} className="mx-auto text-gray-400 mb-3" />
            <h3 className="text-base font-semibold text-gray-900 mb-2">Connect Google Analytics</h3>
            <p className="text-sm text-gray-600 mb-4">
              Track user behavior, sessions, bounce rates, and conversions
            </p>
            <button
              onClick={connect}
              disabled={loading}
              className="inline-flex items-center px-4 py-2 border border-gray-300 text-sm font-medium rounded-lg text-gray-700 bg-white hover:bg-gray-50 disabled:opacity-50"
            >
              {loading ? <RefreshCw size={16} className="mr-2 animate-spin" /> : <BarChart3 size={16} className="mr-2" />}
              Connect Now
            </button>
          </div>
        )}
      </div>
    );
  }

  const MetricCard = ({ label, value, loading: cardLoading, hint }: { label: string; value: string | number; loading?: boolean; hint?: string }) => {
    if (cardLoading) {
      return (
        <div className="bg-white border border-gray-200 rounded-xl p-4 shadow-xs animate-pulse">
          <div className="h-3 bg-gray-200 rounded w-3/4 mb-3"></div>
          <div className="h-7 bg-gray-200 rounded w-1/2"></div>
        </div>
      );
    }

    return (
      <div className="bg-white border border-gray-200 rounded-xl p-4 shadow-xs hover:border-gray-300 transition-colors" title={hint}>
        <div className="text-2xs font-semibold text-gray-500 uppercase tracking-wider mb-1.5 flex items-center justify-between">
          <span className="truncate">{label}</span>
          {hint && <span className="text-gray-400 cursor-help ml-1">&#9432;</span>}
        </div>
        <div className="text-2xl font-bold text-gray-900 tabular-nums">
          {typeof value === 'number' ? value.toLocaleString() : value}
        </div>
      </div>
    );
  };

  const windowLabel = window === '7d' ? '7' : window === '14d' ? '14' : window === '30d' ? '30' : '90';
  const hasInsights = !!insights && insights.summary.pages_with_data > 0;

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

      {connected && !selectedProperty && properties.length === 0 && !loading && (
        <div className="border border-blue-200 bg-blue-50/50 rounded-lg p-5">
          <div className="flex items-start gap-3">
            <BarChart3 size={20} className="text-blue-600 shrink-0 mt-0.5" />
            <div className="flex-1">
              <h3 className="text-sm font-semibold text-gray-900">
                {unmatchedCount > 0 ? 'No Analytics property for this site' : 'Select a Google Analytics property'}
              </h3>
              <p className="text-sm text-gray-600 mt-1">
                {unmatchedCount > 0 ? (
                  <>
                    This Google account does not have a GA4 property whose web stream is{' '}
                    <strong>{siteHost || 'this WordPress site'}</strong>. Other Analytics properties
                    are not used. Connect the Google account that owns this site in Analytics, or add
                    a web stream for this domain.
                  </>
                ) : (
                  <>Analytics is connected, but no GA4 properties were found for this Google account.</>
                )}
              </p>
              <ul className="text-xs text-gray-600 mt-2 list-disc list-inside space-y-1">
                <li>Connect with the Google account that has access to your GA4 property</li>
                <li>Enable <strong>Google Analytics Admin API</strong> and <strong>Google Analytics Data API</strong> in Google Cloud Console</li>
              </ul>
              <button
                type="button"
                onClick={loadProperties}
                disabled={loading}
                className="mt-3 inline-flex items-center px-3 py-1.5 text-sm border border-gray-300 rounded-md hover:bg-white"
              >
                <RefreshCw size={14} className="mr-1.5" />
                Retry loading properties
              </button>
            </div>
          </div>
        </div>
      )}

      {properties && properties.length > 0 && (
        <div className="bg-white border border-gray-200 rounded-xl p-4 shadow-xs">
          <div className="flex flex-col md:flex-row md:items-end md:justify-between gap-3">
            <div className="flex-1">
              <label className="block text-2xs font-semibold uppercase tracking-wider text-gray-500 mb-1">
                Analytics Property
              </label>
              <select
                value={selectedProperty || ''}
                onChange={(e) => handlePropertyChange(e.target.value)}
                disabled={loading || syncing}
                className="w-full text-xs border-gray-300 rounded-lg focus:ring-blue-500 focus:border-brand-500 disabled:opacity-50 disabled:cursor-not-allowed bg-white"
              >
                <option value="">-- Select a property --</option>
                {properties.map((account: any) =>
                  account.propertySummaries?.map((prop: any) => (
                    <option key={prop.property} value={prop.property}>
                      {prop.displayName}
                    </option>
                  ))
                )}
              </select>
            </div>

            {selectedProperty && (
              <div className="flex items-center gap-2">
                <TimePeriodSelector value={window} onChange={setWindow} />
                {shouldHideSyncButton ? (
                  <div className="text-xs py-1.5 px-3 border border-gray-200 text-gray-600 rounded-lg flex items-center whitespace-nowrap bg-gray-50">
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
                    className="text-xs py-1.5 px-3 border border-gray-300 text-gray-700 bg-white rounded-lg hover:bg-gray-50 flex items-center disabled:opacity-50 disabled:cursor-not-allowed whitespace-nowrap shadow-xs font-medium"
                  >
                    <RefreshCw size={12} className="mr-1.5" />
                    Sync
                  </button>
                )}
              </div>
            )}
          </div>
        </div>
      )}

      {!selectedProperty && properties && properties.length > 0 && (
        <div className="bg-white border border-gray-200 rounded-xl p-6 text-center shadow-xs">
          <p className="text-sm text-gray-800 font-semibold mb-1">Select a property to view metrics</p>
          <p className="text-xs text-gray-500">Choose an Analytics property from the dropdown above</p>
        </div>
      )}

      {selectedProperty && (
        <>
          {/* KPI row */}
          <div className="grid grid-cols-2 md:grid-cols-5 gap-3">
            <MetricCard label={`Sessions (${windowLabel}d)`} value={insights?.summary.total_sessions ?? '0'} loading={loadingData} />
            <MetricCard
              label={`Daily Users (sum, ${windowLabel}d)`}
              value={insights?.summary.daily_users_sum ?? '0'}
              loading={loadingData}
              hint={`Sum of each day's active users over the last ${windowLabel} days. GA4's own "Users" counts each visitor once per range, so this runs higher when people return on more than one day. Use Sessions to compare against the GA4 dashboard.`}
            />
            <MetricCard label="Bounce Rate" value={`${insights?.summary.avg_bounce_rate ?? 0}%`} loading={loadingData} />
            <MetricCard label="Avg Session" value={formatDuration(insights?.summary.avg_session_duration ?? null)} loading={loadingData} />
            <MetricCard label="Conversions" value={insights?.summary.total_conversions ?? '0'} loading={loadingData} />
          </div>

          {loadingData ? (
            <div className="bg-white border border-gray-200 rounded-xl p-10 text-center shadow-xs">
              <RefreshCw className="animate-spin text-blue-600 mx-auto mb-2" size={24} />
              <p className="text-xs text-gray-500 font-medium">Loading analytics insights…</p>
            </div>
          ) : !hasInsights ? (
            <div className="bg-white border border-gray-200 rounded-xl p-8 text-center shadow-xs">
              <BarChart3 size={32} className="mx-auto text-gray-400 mb-2" />
              <p className="text-sm font-semibold text-gray-800">No data available yet</p>
              <p className="text-xs text-gray-500 mt-1">Sync to load location, device, and page-level analytics</p>
            </div>
          ) : (
            <>
              {/* Trend for the selected window */}
              {insights!.trend.length > 0 && (
                <div className="bg-white rounded-xl border border-gray-200 p-5 shadow-xs">
                  <div className="flex items-center justify-between mb-4">
                    <div className="flex items-center">
                      <BarChart3 size={18} className="text-blue-600 mr-2" />
                      <h3 className="text-sm font-bold text-gray-900">Users & Sessions Over Time</h3>
                    </div>
                    <div className="text-2xs font-semibold text-gray-400 uppercase tracking-wide">Last {windowLabel} days</div>
                  </div>
                  <ResponsiveContainer width="100%" height={260}>
                    <LineChart data={insights!.trend} margin={{ top: 5, right: 20, left: 0, bottom: 5 }}>
                      <CartesianGrid strokeDasharray="3 3" stroke="#f0f0f0" />
                      <XAxis dataKey="metric_date" tickFormatter={formatDate} tick={{ fontSize: 11 }} stroke="#94a3b8" />
                      <YAxis tick={{ fontSize: 11 }} stroke="#94a3b8" tickFormatter={formatNumber} />
                      <Tooltip
                        contentStyle={{ backgroundColor: 'rgba(255,255,255,0.96)', border: '1px solid #e2e8f0', borderRadius: '8px', fontSize: '12px', boxShadow: '0 2px 8px rgba(0,0,0,0.06)' }}
                        formatter={(value: any, name: string) => [(value ?? 0).toLocaleString(), name]}
                        labelFormatter={(label) => formatDate(label)}
                      />
                      <Legend wrapperStyle={{ fontSize: '12px' }} />
                      <Line type="monotone" dataKey="users" stroke="#2563eb" strokeWidth={2.5} dot={false} name="Users" activeDot={{ r: 4 }} />
                      <Line type="monotone" dataKey="sessions" stroke="#10b981" strokeWidth={2.5} dot={false} name="Sessions" activeDot={{ r: 4 }} />
                    </LineChart>
                  </ResponsiveContainer>
                </div>
              )}

              <div className="grid grid-cols-1 lg:grid-cols-2 gap-3.5">
                {/* Device breakdown */}
                <div className="bg-white rounded-xl border border-gray-200 p-4 shadow-xs">
                  <div className="flex items-center justify-between mb-3">
                    <div className="flex items-center gap-2">
                      <Smartphone size={15} className="text-gray-600" />
                      <h3 className="text-xs font-bold text-gray-900 uppercase tracking-wide">Device Breakdown</h3>
                    </div>
                    <div className="text-2xs text-gray-400 font-semibold uppercase">Last {windowLabel} days</div>
                  </div>
                  {insights!.devices.devices.length === 0 ? (
                    <div className="text-center text-gray-500 py-8 text-xs">No device data yet — sync to populate</div>
                  ) : (
                    <>
                      <div className="flex items-center gap-6">
                        <div className="flex-shrink-0">
                          <ResponsiveContainer width={150} height={150}>
                            <PieChart>
                              <Pie
                                data={insights!.devices.devices.map((d) => ({ name: d.device_category, value: d.sessions }))}
                                cx="50%" cy="50%" innerRadius={42} outerRadius={64}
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
                      <h3 className="text-xs font-bold text-gray-900 uppercase tracking-wide">Top Locations</h3>
                    </div>
                    <div className="text-2xs text-gray-400 font-semibold uppercase">Last {windowLabel} days</div>
                  </div>
                  {insights!.countries.length === 0 ? (
                    <div className="text-center text-gray-500 py-8 text-xs">No location data yet — sync to populate</div>
                  ) : (
                    <div className="flex items-center gap-6">
                      <div className="flex-shrink-0">
                        <ResponsiveContainer width={150} height={150}>
                          <PieChart>
                            <Pie
                              data={insights!.countries.slice(0, 7).map((c) => ({ name: c.country_name, value: c.sessions }))}
                              cx="50%" cy="50%" innerRadius={42} outerRadius={64}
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
                      <h3 className="text-xs font-bold text-gray-900 uppercase tracking-wide">Traffic Channels</h3>
                      <span
                        className="inline-flex"
                        title="Always shows the last 7 days, independent of the period selector above — traffic-source data is only synced for the 7-day window today."
                      >
                        <Info size={12} className="text-gray-400" />
                      </span>
                    </div>
                    <div className="text-2xs text-gray-400 font-semibold uppercase">Last 7 days</div>
                  </div>
                  {insights!.traffic_channels.channels.length === 0 ? (
                    <div className="text-center text-gray-500 py-8 text-xs">No channel data yet — sync to populate</div>
                  ) : (
                    <div className="space-y-2.5">
                      {insights!.traffic_channels.channels.map((ch, i) => (
                        <div key={i}>
                          <div className="flex items-center justify-between text-xs mb-1">
                            <span className="text-gray-700 font-medium">{ch.channel}</span>
                            <span className="font-bold text-gray-900 tabular-nums">{ch.sessions.toLocaleString()} · {ch.percentage.toFixed(1)}%</span>
                          </div>
                          <div className="h-1.5 bg-gray-100 rounded-full overflow-hidden">
                            <div
                              className="h-full rounded-full"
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
                    <h3 className="text-xs font-bold text-gray-900 uppercase tracking-wide">Top Pages</h3>
                  </div>
                  {insights!.top_pages.length === 0 ? (
                    <div className="text-center text-gray-500 py-8 text-xs">No page data yet — sync to populate</div>
                  ) : (
                    <div className="overflow-x-auto">
                      <table className="w-full text-xs">
                        <thead>
                          <tr className="text-left text-2xs font-semibold text-gray-400 uppercase tracking-wide border-b border-gray-100">
                            <th className="pb-2">Page</th>
                            <th className="pb-2 text-right">Sessions</th>
                            <th className="pb-2 text-right">Bounce</th>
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

      <div className="flex justify-end pt-4 border-t border-gray-100">
        <button
          type="button"
          onClick={disconnect}
          disabled={loading}
          className="text-sm text-red-600 hover:text-red-700 disabled:opacity-50 disabled:cursor-not-allowed"
        >
          {loading ? 'Disconnecting…' : 'Disconnect Analytics'}
        </button>
      </div>
    </div>
  );
};

export default AnalyticsTab;
