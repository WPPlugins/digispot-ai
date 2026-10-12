import React from 'react';
import { AlertCircle, RefreshCw } from 'lucide-react';
import { __, sprintf } from '@wordpress/i18n';
import { isGoogleAuthExpired } from '../../api/googleApi';
import { canAccess } from '../../lib/access';

interface GoogleErrorBannerProps {
  message: string;
  /** red for connection/sync failures, yellow for a data load that can be retried. */
  tone?: 'red' | 'yellow';
  onDismiss: () => void;
  /** Starts the Google OAuth flow again (the tab's connect()). */
  onReconnect: () => void;
  reconnecting?: boolean;
  /** Extra guidance under the message (e.g. a property-permission hint). */
  children?: React.ReactNode;
}

/**
 * Error banner for the Google tabs. When Google has expired or revoked
 * access, it says so in plain words with a Reconnect button instead of
 * showing Google's raw developer error.
 */
export function GoogleErrorBanner({ message, tone = 'red', onDismiss, onReconnect, reconnecting = false, children }: GoogleErrorBannerProps) {
  if (isGoogleAuthExpired(message)) {
    return (
      <div className="flex flex-wrap items-center gap-3 rounded-lg border border-amber-200 bg-amber-50/70 p-3" role="alert">
        <AlertCircle size={16} className="shrink-0 text-amber-600" />
        <div className="min-w-0 flex-1">
          <p className="text-sm font-semibold text-amber-900">{__('Google access expired', 'digispot-ai')}</p>
          <p className="text-xs text-amber-800">
            {__('Google stopped accepting this connection (it expired or was revoked). Reconnect to keep your data syncing.', 'digispot-ai')}
          </p>
        </div>
        {canAccess('admin') ? (
        <button
          type="button"
          onClick={onReconnect}
          disabled={reconnecting}
          className="inline-flex items-center rounded-lg border border-amber-300 bg-white px-3 py-1.5 text-sm font-medium text-amber-900 hover:bg-amber-50 disabled:opacity-50"
        >
          <RefreshCw size={14} className={`mr-1.5 ${reconnecting ? 'animate-spin' : ''}`} />
          {__('Reconnect Google', 'digispot-ai')}
        </button>
        ) : (
          <span className="text-xs font-medium text-amber-900">{__('Ask an administrator to reconnect Google.', 'digispot-ai')}</span>
        )}
        <button type="button" onClick={onDismiss} className="text-xs text-amber-700 hover:text-amber-900">
          {__('Dismiss', 'digispot-ai')}
        </button>
      </div>
    );
  }

  const c = tone === 'yellow'
    ? { box: 'border-yellow-200', icon: 'text-yellow-600', text: 'text-yellow-800', link: 'text-yellow-600 hover:text-yellow-700' }
    : { box: 'border-red-200', icon: 'text-red-600', text: 'text-red-800', link: 'text-red-600 hover:text-red-700' };
  return (
    <div className={`flex items-start gap-2 rounded-lg border p-3 ${c.box}`}>
      <AlertCircle size={16} className={`mt-0.5 shrink-0 ${c.icon}`} />
      <div className="flex-1">
        <p className={`text-sm ${c.text}`}>{message}</p>
        {children}
        <button type="button" onClick={onDismiss} className={`mt-1 text-xs ${c.link}`}>
          {__('Dismiss', 'digispot-ai')}
        </button>
      </div>
    </div>
  );
}

export default GoogleErrorBanner;

/**
 * Shown instead of the connect/property screens to people who can use the
 * SEO tools but not change the site's Google connection.
 */
export function GoogleAskAdmin({ service, needsReconnect = false }: { service: string; needsReconnect?: boolean }) {
  return (
    <div className="border border-gray-200 rounded-lg p-6 text-center">
      <AlertCircle size={40} className="mx-auto text-gray-400 mb-3" />
      <h3 className="text-base font-semibold text-gray-900 mb-2">
        {needsReconnect
          ? sprintf(__('%s needs to be reconnected', 'digispot-ai'), service)
          : sprintf(__('%s is not set up yet', 'digispot-ai'), service)}
      </h3>
      <p className="text-sm text-gray-600">
        {__('An administrator connects Google and picks the property in Settings → Connections. Once that is done, the data shows here for everyone on the team.', 'digispot-ai')}
      </p>
    </div>
  );
}
