import React, { useEffect, useState } from 'react';
import { viewTabClass, viewTabListClass } from '../components/ui/tabs';
import { useSearchParams } from 'react-router-dom';
import { Search, BarChart3, Zap, History, KeyRound, FileText } from 'lucide-react';
import * as googleApi from '../api/googleApi';
import { apiJson } from '../api/getApi';
import SearchConsoleTab from '../components/services/SearchConsoleTab';
import PagesPerformanceTab from '../components/services/PagesPerformanceTab';
import TimePeriodSelector from '../components/TimePeriodSelector';
import { usePeriod } from '../context/PeriodContext';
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
import { __, _x, sprintf } from '@wordpress/i18n';

const GOOGLE_TABS: Array<{
  id: GooglePerformanceTab;
  label: string;
  icon: React.ReactNode;
}> = [
    {
      id: 'search-console',
      label: __('Search Console', 'digispot-ai'),
      icon: <Search size={16} />,
    },
    {
      id: 'analytics',
      label: __('Analytics', 'digispot-ai'),
      icon: <BarChart3 size={16} />,
    },
    {
      id: 'pages',
      label: __('Pages', 'digispot-ai'),
      icon: <FileText size={16} />,
    },
    // Business Profile tab is hidden — its sync/display is currently broken.
    // Routing in googlePerformanceTabs.ts is left intact; GoogleServices
    // redirects any ?tab=business-profile or GBP OAuth return to Search
    // Console instead of rendering it. Re-add the entry below to restore.
    // {
    //   id: 'business-profile',
    //   label: 'Business Profile',
    //   icon: <MapPin size={16} />,
    // },
    {
      id: 'pagespeed',
      label: __('PageSpeed', 'digispot-ai'),
      icon: <Zap size={16} />,
    },
    {
      id: 'sync-log',
      label: __('Sync History', 'digispot-ai'),
      icon: <History size={16} />,
    },
  ];

const GoogleServices: React.FC = () => {
  const [searchParams, setSearchParams] = useSearchParams();
  const { period, setPeriod } = usePeriod();
  const parsedTab = parseGoogleTab(searchParams.get(GOOGLE_TAB_QUERY));
  // Business Profile tab is hidden (broken) — block deep-link/OAuth-redirect
  // access too, not just the nav entry. See GOOGLE_TABS above.
  const activeTab = parsedTab === 'business-profile' ? DEFAULT_GOOGLE_TAB : parsedTab;

  const setActiveTab = (tab: GooglePerformanceTab) => {
    // Merge, so the shared ?period= survives tab switches.
    setSearchParams(
      (prev) => {
        const next = new URLSearchParams(prev);
        next.set(GOOGLE_TAB_QUERY, tab);
        return next;
      },
      { replace: true }
    );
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
        pagespeed_available?: boolean;
      }>('/settings');
      const fromConstant = !!data.google_client_id_from_constant;
      const configured = !!data.google_client_id_configured;
      setConnectUnavailable(!configured && !fromConstant);
      // Own key or the connected Digispot account (free) — either makes the tab usable.
      setPsiApiKey(data.pagespeed_available || data.psi_api_key_configured ? '***' : '');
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
    pages: gscNeedsReconnect ? 'reconnect' : gscConnected ? 'connected' : 'none',
    'business-profile': gbpNeedsReconnect ? 'reconnect' : gbpConnected ? 'connected' : 'none',
    pagespeed: psiApiKey ? 'connected' : 'none',
    'sync-log': 'none',
  };

  const setupProgress = () => {
    // Business Profile excluded — its tab is hidden, so it shouldn't count
    // toward a progress bar the user can't act on from here.
    const steps = [
      { done: gscConnected && !gscNeedsReconnect, label: __('Search Console', 'digispot-ai') },
      { done: gaConnected && !gaNeedsReconnect, label: __('Analytics', 'digispot-ai') },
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
        title={__('Google Insights', 'digispot-ai')}
        description={__('Search Console & Analytics traffic, clicks, rankings, and PageSpeed', 'digispot-ai')}
        icon={<BarChart3 size={16} />}
        actions={
          <div className="flex items-center gap-2.5">
            {(activeTab === 'search-console' || activeTab === 'analytics' || activeTab === 'pages') && (
              <TimePeriodSelector value={period} onChange={setPeriod} />
            )}
            <span className="text-2xs font-medium text-gray-500">
              {sprintf(_x('%1$s of %2$s connected', '%1$s: completed steps, %2$s: total steps', 'digispot-ai'), progress.completedSteps, progress.totalSteps)}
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
          title={__('Connect is temporarily unavailable', 'digispot-ai')}
          description={__('We couldn\'t reach Digispot\'s Google connection service. This usually resolves itself — try again in a few minutes.', 'digispot-ai')}
          action={
            <Button size="sm" onClick={loadClientIdConfig}>
              {__('Try again', 'digispot-ai')}
            </Button>
          }
        />
      )}

      <div>
        <nav className={viewTabListClass} role="tablist" aria-label={__('Google performance views', 'digispot-ai')}>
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
                className={viewTabClass(isActive)}
              >
                <span className="flex items-center gap-2">
                  {tab.icon}
                  <span>{tab.label}</span>
                  {connectionByTab[tab.id] === 'connected' && (
                    <span className="w-2 h-2 bg-green-500 rounded-full" aria-hidden title={__('Connected', 'digispot-ai')} />
                  )}
                  {connectionByTab[tab.id] === 'reconnect' && (
                    <span className="w-2 h-2 bg-amber-500 rounded-full" aria-hidden title={__('Needs reconnect', 'digispot-ai')} />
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
        {activeTab === 'pages' && <PagesPerformanceTab />}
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
