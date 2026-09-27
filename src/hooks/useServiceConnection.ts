import { useState, useEffect, useCallback } from 'react';
import * as googleApi from '../api/googleApi';
import { emitGoogleConnectionChanged, onGoogleConnectionChanged } from '../lib/googleConnectionEvents';

export type ServiceType = 'gsc' | 'analytics' | 'gbp';

export interface UseServiceConnectionReturn {
  connected: boolean;
  /** True when connected but Google has invalidated the token (revoked or expired) — show a Reconnect prompt instead of treating this as healthy. */
  needsReconnect: boolean;
  loading: boolean;
  /** True while the initial connection status check is in flight. */
  checking: boolean;
  error: string | null;
  properties: any[];
  selectedProperty: string;
  unmatchedCount: number;
  siteHost: string;
  lastSync: string | null;
  connect: () => Promise<void>;
  disconnect: () => Promise<void>;
  selectProperty: (property: string) => Promise<void>;
  loadProperties: () => Promise<void>;
  clearError: () => void;
}

export function useServiceConnection(service: ServiceType): UseServiceConnectionReturn {
  const [connected, setConnected] = useState(false);
  const [needsReconnect, setNeedsReconnect] = useState(false);
  const [loading, setLoading] = useState(false);
  const [checking, setChecking] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [properties, setProperties] = useState<any[]>([]);
  const [selectedProperty, setSelectedProperty] = useState<string>('');
  const [unmatchedCount, setUnmatchedCount] = useState(0);
  const [siteHost, setSiteHost] = useState('');
  const [lastSync, setLastSync] = useState<string | null>(null);

  const loadProperties = useCallback(async () => {
    try {
      let props: any[] = [];

      if (service === 'gsc') {
        const data = await googleApi.getGSCProperties();
        props = data.properties;
        setUnmatchedCount(data.unmatched_count);
        setSiteHost(data.site_host);
        setSelectedProperty(data.selected_property || '');
      } else if (service === 'analytics') {
        const data = await googleApi.getAnalyticsProperties();
        props = data.accountSummaries || [];
        setUnmatchedCount(data.unmatched_count);
        setSiteHost(data.site_host);
        setSelectedProperty(data.selected_property || '');
      } else if (service === 'gbp') {
        props = await googleApi.getGBPAccounts();
        setUnmatchedCount(0);
        setSiteHost('');
      }

      setProperties(props);
    } catch (err: any) {
      console.error(`Failed to load ${service} properties:`, err);
      setProperties([]);
      setError(googleApi.toUserOAuthMessage(err));
    }
  }, [service]);

  const checkConnectionStatus = useCallback(async () => {
    setChecking(true);
    try {
      const status = await googleApi.getConnectionStatus(service, { throwOnError: true });
      setConnected(status.connected);
      setNeedsReconnect(status.needs_reconnect);

      if (status.status?.selected_property) {
        setSelectedProperty(status.status.selected_property);
      }

      if (status.status?.connected_at) {
        setLastSync(status.status.connected_at);
      }

      // Load properties if connected and healthy — a dead token can't list
      // properties, so skip the doomed API call and let the Reconnect
      // prompt take over instead of surfacing a confusing "load failed" error.
      if (status.connected && !status.needs_reconnect) {
        await loadProperties();
      }
    } catch (err: any) {
      console.error(`Failed to check ${service} connection:`, err);
      setError(googleApi.toUserOAuthMessage(err));
    } finally {
      setChecking(false);
    }
  }, [service, loadProperties]);

  useEffect(() => {
    void checkConnectionStatus();
  }, [service, checkConnectionStatus]);

  useEffect(() => onGoogleConnectionChanged((detail) => {
    if (detail.service !== service) {
      return;
    }
    // Property save also emits "connect" for the header pills. Skip a full
    // re-check when this tab already knows it is connected — otherwise the
    // picker flashes a skeleton.
    if (detail.action === 'connect' && connected) {
      return;
    }
    void checkConnectionStatus();
  }), [service, checkConnectionStatus, connected]);

  const connect = async () => {
    setLoading(true);
    setError(null);

    try {
      const authUrl = await googleApi.getAuthUrl(service);
      sessionStorage.setItem('digispot_pending_service', service);
      window.location.href = authUrl;
    } catch (err: any) {
      console.error(`Failed to connect ${service}:`, err);
      setError(googleApi.toUserOAuthMessage(err));
      setLoading(false);
    }
  };

  const disconnect = async () => {
    const serviceNames = {
      gsc: 'Search Console',
      analytics: 'Analytics',
      gbp: 'Business Profile'
    };

    if (!confirm(`Are you sure you want to disconnect ${serviceNames[service]}?`)) {
      return;
    }

    setLoading(true);
    setError(null);

    try {
      await googleApi.disconnectService(service);
      const status = await googleApi.getConnectionStatus(service);
      if (status.connected) {
        throw new Error('Disconnect did not clear the connection. Refresh and try again.');
      }
      setConnected(false);
      setNeedsReconnect(false);
      setProperties([]);
      setSelectedProperty('');
      setUnmatchedCount(0);
      setSiteHost('');
      setLastSync(null);
      emitGoogleConnectionChanged({ service, action: 'disconnect' });
    } catch (err: any) {
      console.error(`Failed to disconnect ${service}:`, err);
      setError(googleApi.toUserOAuthMessage(err));
    } finally {
      setLoading(false);
    }
  };

  const selectProperty = async (property: string) => {
    setError(null);

    try {
      if (service === 'gsc') {
        await googleApi.saveGSCProperty(property);
      } else if (service === 'analytics') {
        await googleApi.saveAnalyticsProperty(property);
      } else if (service === 'gbp') {
        await googleApi.saveGBPLocation(property);
      }

      setSelectedProperty(property);
      emitGoogleConnectionChanged({ service, action: 'connect' });
    } catch (err: any) {
      console.error(`Failed to save ${service} property:`, err);
      setError(googleApi.toUserOAuthMessage(err));
      throw err;
    }
  };

  const clearError = () => setError(null);

  return {
    connected,
    needsReconnect,
    loading,
    checking,
    error,
    properties,
    selectedProperty,
    unmatchedCount,
    siteHost,
    lastSync,
    connect,
    disconnect,
    selectProperty,
    loadProperties,
    clearError
  };
}
