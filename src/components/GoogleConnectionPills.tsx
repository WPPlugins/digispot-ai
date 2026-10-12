import React from 'react';
import { useNavigate } from 'react-router-dom';
import { Search, BarChart3 } from 'lucide-react';
import {
  performancePathWithTab,
  type GooglePerformanceTab,
} from '../lib/googlePerformanceTabs';
import { __, _x, sprintf } from '@wordpress/i18n';

export interface GoogleServicesStatus {
  gsc: boolean;
  analytics: boolean;
  gbp: boolean;
}

export type { GooglePerformanceTab };

interface ServiceConfig {
  key: keyof GoogleServicesStatus;
  label: string;
  shortLabel: string;
  tab: GooglePerformanceTab;
  icon: React.ReactNode;
  accent: string;
}

const SERVICES: ServiceConfig[] = [
  {
    key: 'gsc',
    label: __('Search Console', 'digispot-ai'),
    shortLabel: __('GSC', 'digispot-ai'),
    tab: 'search-console',
    icon: <Search size={13} />,
    accent: 'blue',
  },
  {
    key: 'analytics',
    label: __('Analytics', 'digispot-ai'),
    shortLabel: 'GA4',
    tab: 'analytics',
    icon: <BarChart3 size={13} />,
    accent: 'blue',
  },
  // Business Profile pill hidden — same as Performance tabs. Metrics sync
  // cannot run until Google authorizes businessprofileperformance on this
  // OAuth client. Re-add this entry when that ships.
];

const accentStyles: Record<string, { connected: string; idle: string; icon: string }> = {
  blue: {
    connected: 'border-blue-200 bg-blue-50 text-brand-900 shadow-sm',
    idle: 'border-gray-200 bg-white text-gray-600 hover:border-blue-300 hover:bg-blue-50/50',
    icon: 'text-blue-600',
  },
  orange: {
    connected: 'border-orange-200 bg-orange-50 text-orange-900 shadow-sm',
    idle: 'border-gray-200 bg-white text-gray-600 hover:border-orange-300 hover:bg-orange-50/50',
    icon: 'text-orange-600',
  },
  emerald: {
    connected: 'border-emerald-200 bg-emerald-50 text-emerald-900 shadow-sm',
    idle: 'border-gray-200 bg-white text-gray-600 hover:border-emerald-300 hover:bg-emerald-50/50',
    icon: 'text-emerald-600',
  },
};

interface GoogleConnectionPillsProps {
  status: GoogleServicesStatus;
  loading?: boolean;
  /** Hide long labels on smaller breakpoints (header toolbar). */
  responsiveLabels?: boolean;
}

const GoogleConnectionPills: React.FC<GoogleConnectionPillsProps> = ({
  status,
  loading = false,
  responsiveLabels = false,
}) => {
  const navigate = useNavigate();

  if (loading) {
    return (
      <div className="flex items-center gap-1.5" aria-hidden>
        {[0, 1].map((i) => (
          <div key={i} className="h-7 w-20 rounded-full bg-gray-100 animate-pulse" />
        ))}
      </div>
    );
  }

  return (
    <div className="flex flex-wrap items-center gap-1.5" role="list" aria-label={__('Google service connections', 'digispot-ai')}>
      {SERVICES.map((service) => {
        const connected = status[service.key];
        const styles = accentStyles[service.accent];

        return (
          <button
            key={service.key}
            type="button"
            role="listitem"
            onClick={() =>
              navigate(performancePathWithTab(service.tab as GooglePerformanceTab))
            }
            title={
              connected
                ? sprintf(_x('%s connected — open in Performance', '%s: label', 'digispot-ai'), service.label)
                : sprintf(_x('Set up %s under Performance', '%s: label', 'digispot-ai'), service.label)
            }
            className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium transition-colors ${
              connected ? styles.connected : styles.idle
            }`}
          >
            <span className={styles.icon}>{service.icon}</span>
            <span
              className={
                responsiveLabels
                  ? 'hidden xl:inline'
                  : 'hidden sm:inline'
              }
            >
              {service.label}
            </span>
            <span
              className={
                responsiveLabels
                  ? 'inline xl:hidden'
                  : 'inline sm:hidden'
              }
            >
              {service.shortLabel}
            </span>
            <span
              className={`h-1.5 w-1.5 shrink-0 rounded-full ${
                connected ? 'bg-emerald-500' : 'bg-red-500'
              }`}
              aria-hidden
            />
            <span className="sr-only">{connected ? __('Connected', 'digispot-ai') : __('Not connected', 'digispot-ai')}</span>
          </button>
        );
      })}
    </div>
  );
};

export default GoogleConnectionPills;
