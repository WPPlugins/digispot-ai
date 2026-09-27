import React, { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Search, BarChart3, Zap, History, KeyRound } from 'lucide-react';
import * as googleApi from '../api/googleApi';
import { apiJson } from '../api/getApi';
import SearchConsoleTab from '../components/services/SearchConsoleTab';
import AnalyticsTab from '../components/services/AnalyticsTab';
import PageSpeedTab from '../components/services/PageSpeedTab';
import SyncHistory from '../components/SyncHistory';
import {
  GOOGLE_TAB_QUERY,
  DEFAULT_GOOGLE_TAB,
  parseGoogleTab,
  type GooglePerformanceTab,
} from '../lib/googlePerformanceTabs';
import { onGoogleConnectionChanged } from '../lib/googleConnectionEvents';
import { PageHeader } from '../components/ui/page-header';
import { Button } from '../components/ui/button';
import { EmptyState } from '../components/ui/empty-state';

const GOOGLE_TABS: Array<{
  id: GooglePerformanceTab;
  label: string;
  icon: React.ReactNode;
  activeClass: string;
}> = [
    {
      id: 'search-console',
      label: 'Search Console',
      icon: <Search size={16} />,
      activeClass: 'border-brand-500 text-brand-600',
    },
    {
      id: 'analytics',
      label: 'Analytics',
      icon: <BarChart3 size={16} />,
      activeClass: 'border-brand-500 text-brand-600',
    },
    // Business Profile tab is hidden — its sync/display is currently broken.
    // Routing in googlePerformanceTabs.ts is left intact; GoogleServices
    // redirects any ?tab=business-profile or GBP OAuth return to Search
    // Console instead of rendering it. Re-add the entry below to restore.
    // {
    //   id: 'business-profile',
    //   label: 'Business Profile',
    //   icon: <MapPin size={16} />,
    //   activeClass: 'border-brand-500 text-brand-600',
    // },
    {
      id: 'pagespeed',
      label: 'PageSpeed',
      icon: <Zap size={16} />,
      activeClass: 'border-brand-500 text-brand-600',
    },
    {
      id: 'sync-log',
      label: 'Sync History',
      icon: <History size={16} />,
      activeClass: 'border-brand-500 text-brand-600',
    },
  ];

const GoogleServices: React.FC = () => {
  const [searchParams, setSearchParams] = useSearchParams();
  const parsedTab = parseGoogleTab(searchParams.get(GOOGLE_TAB_QUERY));
  // Business Profile tab is hidden (broken) — block deep-link/OAuth-redirect
  // access too, not just the nav entry. See GOOGLE_TABS above.
  const activeTab = parsedTab === 'business-profile' ? DEFAULT_GOOGLE_TAB : parsedTab;

  const setActiveTab = (tab: GooglePerformanceTab) => {
    setSearchParams({ [GOOGLE_TAB_QUERY]: tab }, { replace: true });
  };

  const [gscConnected, setGscConnected] = useState(false);
  const [gaConnected, setGaConnected] = useState(false);
  const [gbpConnected, setGbpConnected] = useState(false);
  const [gscNeedsReconnect, setGscNeedsReconnect] = useState(false);
  const [gaNeedsReconnect, setGaNeedsReconnect] = useState(false);
  const [gbpNeedsReconnect, setGbpNeedsReconnect] = useState(false);
  const [psiApiKey, setPsiApiKey] = useState('');

  // Whether Connect is temporarily unavailable (the shared Digispot OAuth
  // proxy could not be reached). Never asks the user for a Client ID —
  // Connect is always seamless; this is just a "try again" state.
  const [connectUnavailable, setConnectUnavailable] = useState(false);

  const loadClientIdConfig = async () => {
    try {
      const data = await apiJson<{
        google_client_id_from_constant?: boolean;
        google_client_id_configured?: boolean;
        psi_api_key_configured?: boolean;
      }>('/settings');
      const fromConstant = !!data.google_client_id_from_constant;
      const configured = !!data.google_client_id_configured;
      setConnectUnavailable(!configured && !fromConstant);
      setPsiApiKey(data.psi_api_key_configured ? '***' : '');
    } catch (e) {
      console.error('Failed to load Google client-id config:', e);
    }
  };

  useEffect(() => {
    checkConnections();
    loadClientIdConfig();
  }, []);

  useEffect(() => onGoogleConnectionChanged(() => {
    checkConnections();
  }), []);

  // Legacy OAuth redirect with ?success=true&service=gsc on admin.php
  useEffect(() => {
    const params = new URLSearchParams(window.location.search);
    const success = params.get('success');
    const service = params.get('service');

    if (success === 'true' && service) {
      checkConnections();
      if (service === 'gsc') setActiveTab('search-console');
      else if (service === 'analytics') setActiveTab('analytics');
      // GBP OAuth still completes (connection stays usable elsewhere), but
      // the Business Profile tab itself is hidden — don't route into it.
      window.history.replaceState({}, '', window.location.pathname);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const checkConnections = async () => {
    try {
      const settled = await Promise.allSettled([
        googleApi.getConnectionStatus('gsc', { throwOnError: true }),
        googleApi.getConnectionStatus('analytics', { throwOnError: true }),
        googleApi.getConnectionStatus('gbp', { throwOnError: true }),
      ]);

      const read = (index: number) =>
        settled[index].status === 'fulfilled'
          ? settled[index].value
          : { connected: false, needs_reconnect: false };

      const gscStatus = read(0);
      const gaStatus = read(1);
      const gbpStatus = read(2);

      setGscConnected(gscStatus.connected);
      setGaConnected(gaStatus.connected);
      setGbpConnected(gbpStatus.connected);
      setGscNeedsReconnect(gscStatus.needs_reconnect);
      setGaNeedsReconnect(gaStatus.needs_reconnect);
      setGbpNeedsReconnect(gbpStatus.needs_reconnect);
    } catch (error) {
      console.error('Failed to check connections:', error);
    }
  };

  // Tab dot: green when healthy, amber when connected but needs reconnect —
  // never show a stale green dot for a dead connection.
  const connectionByTab: Record<GooglePerformanceTab, 'connected' | 'reconnect' | 'none'> = {
    'search-console': gscNeedsReconnect ? 'reconnect' : gscConnected ? 'connected' : 'none',
    analytics: gaNeedsReconnect ? 'reconnect' : gaConnected ? 'connected' : 'none',
    'business-profile': gbpNeedsReconnect ? 'reconnect' : gbpConnected ? 'connected' : 'none',
    pagespeed: psiApiKey ? 'connected' : 'none',
    'sync-log': 'none',
  };

  const setupProgress = () => {
    // Business Profile excluded — its tab is hidden, so it shouldn't count
    // toward a progress bar the user can't act on from here.
    const steps = [
      { done: gscConnected && !gscNeedsReconnect, label: 'Search Console' },
      { done: gaConnected && !gaNeedsReconnect, label: 'Analytics' },
    ];
    const completedSteps = steps.filter((s) => s.done).length;
    const totalSteps = steps.length;
    const percentage = Math.round((completedSteps / totalSteps) * 100);
    return { completedSteps, totalSteps, percentage };
  };

  const progress = setupProgress();
  const panelId = `google-tabpanel-${activeTab}`;

  return (
    <div className="space-y-4">
      <PageHeader
        title="Performance Insights"
        description="Search Console & Analytics traffic, clicks, rankings, and PageSpeed"
        icon={<BarChart3 size={16} />}
        actions={
          <div className="flex items-center gap-2.5">
            <span className="text-2xs font-medium text-gray-500">
              {progress.completedSteps} of {progress.totalSteps} connected
            </span>
            <div className="w-20 h-1.5 bg-gray-200 rounded-full overflow-hidden">
              <div
                className="h-full bg-brand-500 transition-all duration-300"
                style={{ width: `${progress.percentage}%` }}
              />
            </div>
          </div>
        }
      />

      {connectUnavailable && (
        <EmptyState
          icon={<KeyRound size={32} />}
          title="Connect is temporarily unavailable"
          description="We couldn't reach Digispot's Google connection service. This usually resolves itself — try again in a few minutes."
          action={
            <Button size="sm" onClick={loadClientIdConfig}>
              Try again
            </Button>
          }
        />
      )}

      <div className="border-b border-gray-200">
        <nav className="flex gap-1 overflow-x-auto" role="tablist" aria-label="Google performance views">
          {GOOGLE_TABS.map((tab) => {
            const isActive = activeTab === tab.id;
            const tabBtnId = `google-tab-${tab.id}`;
            return (
              <button
                key={tab.id}
                type="button"
                id={tabBtnId}
                role="tab"
                aria-selected={isActive}
                aria-controls={panelId}
                onClick={() => setActiveTab(tab.id)}
                className={`px-4 py-3 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${isActive
                    ? tab.activeClass
                    : 'border-transparent text-gray-600 hover:text-gray-900 hover:border-gray-300'
                  }`}
              >
                <span className="flex items-center gap-2">
                  {tab.icon}
                  <span>{tab.label}</span>
                  {connectionByTab[tab.id] === 'connected' && (
                    <span className="w-2 h-2 bg-green-500 rounded-full" aria-hidden title="Connected" />
                  )}
                  {connectionByTab[tab.id] === 'reconnect' && (
                    <span className="w-2 h-2 bg-amber-500 rounded-full" aria-hidden title="Needs reconnect" />
                  )}
                </span>
              </button>
            );
          })}
        </nav>
      </div>

      <div id={panelId} role="tabpanel" aria-labelledby={`google-tab-${activeTab}`}>
        {activeTab === 'search-console' && <SearchConsoleTab />}
        {activeTab === 'analytics' && <AnalyticsTab />}
        {/* Business Profile panel intentionally not rendered — see GOOGLE_TABS above. */}

        {activeTab === 'pagespeed' && (
          <PageSpeedTab keyConfigured={!!psiApiKey} />
        )}

        {activeTab === 'sync-log' && <SyncHistory />}
      </div>
    </div>
  );
};

export default GoogleServices;
