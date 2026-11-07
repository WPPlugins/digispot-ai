import React, { Suspense } from 'react';
import { NavLink, Outlet, useLocation } from 'react-router-dom';
import { Lock } from 'lucide-react';
import { CrownIcon } from './ui/premium-mark';
import { RouteSkeleton } from './ui/skeleton';
import { __ } from '@wordpress/i18n';
import { canAccess, type AccessLevel } from '../lib/access';

/**
 * A single contextual sub-tab within a section.
 * `badge` renders a small pill (e.g. "CLOUD", "SOON") after the label;
 * `premium` renders the crown used for every paid Digispot AI Cloud feature.
 * `disabled` tabs are visible but not clickable — used to preview Digispot
 * Cloud features before they ship.
 */
export interface SectionTab {
  label: string;
  /** Absolute SPA path this tab routes to, e.g. "/technical/redirects". */
  path: string;
  /** Optional pill shown after the label. */
  badge?: 'cloud' | 'ai' | 'soon' | 'beta' | 'premium' | 'pro';
  /** When true this tab matches only its exact path (used for a section's index tab). */
  end?: boolean;
  /** Other paths that belong to this tab (a sub-screen reached from it), so it stays highlighted. */
  also?: string[];
  /** Tab is visible but not navigable (e.g. upcoming Digispot AI feature). */
  disabled?: boolean;
  /** Tooltip / screen-reader hint for why the tab is disabled. */
  disabledHint?: string;
  /** Access level needed to see the tab (src/lib/access.ts); omitted = everyone in the section. */
  need?: AccessLevel;
}

interface SectionShellProps {
  /** The sub-tabs for this section. Empty array = no strip (single-view section). */
  tabs: SectionTab[];
}

const BADGE_STYLES: Record<Exclude<NonNullable<SectionTab['badge']>, 'premium' | 'pro'>, string> = {
  cloud: 'bg-brand-50 text-brand-700 border border-brand-200 font-semibold shadow-3xs',
  ai: 'bg-brand-50 text-brand-700 border border-brand-200 font-semibold',
  soon: 'bg-gray-100 text-gray-500 border border-gray-200',
  beta: 'bg-brand-50 text-brand-700 border border-brand-200 font-semibold',
};

const PREMIUM_HINT = __('Premium — needs a Digispot account', 'digispot-ai');
const PRO_HINT = __('Digispot AI Pro', 'digispot-ai');
const CLOUD_HINT = __('Runs on the Digispot AI cloud with your account', 'digispot-ai');

function TabBadge({ badge }: { badge?: SectionTab['badge'] }) {
  if (!badge) return null;
  if (badge === 'premium') {
    return (
      <span title={PREMIUM_HINT} aria-label={PREMIUM_HINT} className="inline-flex">
        <CrownIcon size={12} />
      </span>
    );
  }
  if (badge === 'pro') {
    return (
      <span title={PRO_HINT} aria-label={PRO_HINT} className="inline-flex">
        <CrownIcon size={12} />
      </span>
    );
  }
  return (
    <span
      title={badge === 'cloud' ? CLOUD_HINT : undefined}
      className={`rounded px-1.5 py-0.5 text-3xs font-bold uppercase tracking-wide ${BADGE_STYLES[badge]}`}
    >
      {badge === 'soon' ? __('Soon', 'digispot-ai') : badge === 'beta' ? __('Beta', 'digispot-ai') : badge}
    </span>
  );
}

const tabBaseClass = `
  relative -mb-px flex items-center gap-2 whitespace-nowrap
  border-b-2 px-3 py-2.5 text-sm transition-colors
  focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40
`;

/**
 * Renders a section's contextual sub-tab strip above an <Outlet/> for the
 * active child route. `Header.tsx` owns the 7 primary sections; this owns the
 * tabs *within* the current section, so the header height stays stable.
 */
const SectionShell: React.FC<SectionShellProps> = ({ tabs }) => {
  const visibleTabs = tabs.filter((tab) => canAccess(tab.need));
  const location = useLocation();

  return (
    <div>
      {visibleTabs.length > 0 && (
        <nav
          role="tablist"
          aria-label={__('Section views', 'digispot-ai')}
          className="mb-5 flex flex-wrap gap-x-1 border-b border-gray-200"
        >
          {visibleTabs.map((tab) => {
            const isActive = (tab.end
              ? location.pathname === tab.path
              : location.pathname === tab.path ||
                location.pathname.startsWith(tab.path + '/'))
              || (tab.also ?? []).some((p) => location.pathname === p || location.pathname.startsWith(p + '/'));

            if (tab.disabled) {
              return (
                <span
                  key={tab.path}
                  role="tab"
                  aria-selected={false}
                  aria-disabled="true"
                  title={tab.disabledHint}
                  className={`${tabBaseClass} cursor-not-allowed border-transparent font-medium text-gray-400`}
                >
                  <Lock size={13} className="shrink-0 opacity-70" aria-hidden />
                  <span>{tab.label}</span>
                  <TabBadge badge={tab.badge} />
                </span>
              );
            }

            return (
              <NavLink
                key={tab.path}
                to={tab.path}
                role="tab"
                aria-selected={isActive ? 'true' : 'false'}
                className={`
                  ${tabBaseClass}
                  ${isActive
                    ? 'border-brand-600 font-semibold text-brand-700'
                    : 'border-transparent font-medium text-gray-600 hover:border-gray-300 hover:text-gray-900'
                  }
                `}
              >
                <span>{tab.label}</span>
                {tab.badge && <TabBadge badge={tab.badge} />}
              </NavLink>
            );
          })}
        </nav>
      )}
      {/* Tab screens load on demand; the strip above stays put while one loads. */}
      <Suspense fallback={<RouteSkeleton />}>
        <Outlet />
      </Suspense>
    </div>
  );
};

export default SectionShell;
