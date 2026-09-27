import React from 'react';
import { NavLink, Outlet, useLocation } from 'react-router-dom';
import { Lock } from 'lucide-react';

/**
 * A single contextual sub-tab within a section.
 * `badge` renders a small pill (e.g. "CLOUD", "SOON") after the label.
 * `disabled` tabs are visible but not clickable — used to preview Digispot
 * Cloud features before they ship.
 */
export interface SectionTab {
  label: string;
  /** Absolute SPA path this tab routes to, e.g. "/technical/redirects". */
  path: string;
  /** Optional pill shown after the label. */
  badge?: 'cloud' | 'ai' | 'soon';
  /** When true this tab matches only its exact path (used for a section's index tab). */
  end?: boolean;
  /** Tab is visible but not navigable (e.g. upcoming Digispot Cloud feature). */
  disabled?: boolean;
  /** Tooltip / screen-reader hint for why the tab is disabled. */
  disabledHint?: string;
}

interface SectionShellProps {
  /** The sub-tabs for this section. Empty array = no strip (single-view section). */
  tabs: SectionTab[];
}

const BADGE_STYLES: Record<NonNullable<SectionTab['badge']>, string> = {
  cloud: 'bg-brand-50 text-brand-700 border border-brand-200 font-semibold shadow-3xs',
  ai: 'bg-brand-50 text-brand-700 border border-brand-200 font-semibold',
  soon: 'bg-gray-100 text-gray-500 border border-gray-200',
};

const tabBaseClass = `
  relative -mb-px flex items-center gap-1.5 whitespace-nowrap
  rounded-t-md px-3 py-2 text-sm font-medium transition-colors
  focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40
`;

/**
 * Renders a section's contextual sub-tab strip above an <Outlet/> for the
 * active child route. `Header.tsx` owns the 7 primary sections; this owns the
 * tabs *within* the current section, so the header height stays stable.
 */
const SectionShell: React.FC<SectionShellProps> = ({ tabs }) => {
  const location = useLocation();

  return (
    <div>
      {tabs.length > 0 && (
        <nav
          role="tablist"
          aria-label="Section views"
          className="mb-4 flex flex-wrap gap-1 border-b border-gray-200"
        >
          {tabs.map((tab) => {
            const isActive = tab.end
              ? location.pathname === tab.path
              : location.pathname === tab.path ||
                location.pathname.startsWith(tab.path + '/');

            if (tab.disabled) {
              return (
                <span
                  key={tab.path}
                  role="tab"
                  aria-selected={false}
                  aria-disabled="true"
                  title={tab.disabledHint}
                  className={`${tabBaseClass} cursor-not-allowed border border-transparent text-gray-400`}
                >
                  <Lock size={13} className="shrink-0 opacity-70" aria-hidden />
                  <span>{tab.label}</span>
                  {tab.badge && (
                    <span
                      className={`rounded px-1.5 py-0.5 text-[10px] font-bold uppercase tracking-wide ${BADGE_STYLES[tab.badge]}`}
                    >
                      {tab.badge === 'soon' ? 'Soon' : tab.badge}
                    </span>
                  )}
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
                    ? 'border border-b-0 border-gray-200 bg-white text-brand-600 shadow-[inset_0_-2px_0_var(--ds-color-primary,#2271b1)]'
                    : 'text-gray-600 hover:bg-gray-50 hover:text-brand-600'
                  }
                `}
              >
                <span>{tab.label}</span>
                {tab.badge && (
                  <span
                    className={`rounded px-1.5 py-0.5 text-[10px] font-bold uppercase tracking-wide ${BADGE_STYLES[tab.badge]}`}
                  >
                    {tab.badge === 'soon' ? 'Soon' : tab.badge}
                  </span>
                )}
              </NavLink>
            );
          })}
        </nav>
      )}
      <Outlet />
    </div>
  );
};

export default SectionShell;
