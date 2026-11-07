import { NavLink, Outlet } from 'react-router-dom';
import { __ } from '@wordpress/i18n';
import { viewTabClass, viewTabListClass } from '../components/ui/tabs';

/**
 * SEO Audit → Links: one home for the site's links. Broken links (every link in posts and
 * pages, checked in the background) and the auto-link rules (only while that module is on)
 * are view tabs over the same section tab.
 */
export default function LinksLayout() {
  const views = [
    { label: __('Broken links', 'digispot-ai'), to: '/seo-audit/links', end: true },
    ...(window.digispotAiData?.autoLinks ? [{ label: __('Auto links', 'digispot-ai'), to: '/seo-audit/links/auto', end: false }] : []),
  ];
  return (
    <div className="space-y-4">
      {views.length > 1 && (
        <nav className={viewTabListClass} aria-label={__('Links views', 'digispot-ai')}>
          {views.map((v) => (
            <NavLink key={v.to} to={v.to} end={v.end} className={({ isActive }) => viewTabClass(isActive)}>
              {v.label}
            </NavLink>
          ))}
        </nav>
      )}
      <Outlet />
    </div>
  );
}
