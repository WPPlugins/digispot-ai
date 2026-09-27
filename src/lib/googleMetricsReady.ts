import type { ConnectionStatus } from '../api/googleApi';

/**
 * Metrics (dashboard, header, audit lists) need OAuth plus a property that
 * belongs to this WordPress site. Property picking stays on Performance.
 */
export function isGoogleMetricsReady(status: ConnectionStatus | null | undefined): boolean {
  if (!status?.connected || status.needs_reconnect) {
    return false;
  }
  const property = status.status?.selected_property;
  return typeof property === 'string' && property.trim() !== '';
}
