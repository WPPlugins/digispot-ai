import { __ } from '@wordpress/i18n';
import type { AccessLevel } from './access';

/**
 * What moved in the 1.0.3 menu (old place → new place), for the one-time notice shown to
 * people who updated from an older version (MenuMovedNotice). Only rows whose destination
 * this user can open are returned; Page Generator exists only on Elementor sites.
 */
export interface MenuMove {
  id: string;
  from: string;
  to: string;
  path: string;
  need?: AccessLevel;
  elementorOnly?: boolean;
}

export function allMenuMoves(): MenuMove[] {
  return [
    { id: 'overview', from: __('Dashboard', 'digispot-ai'), to: __('Overview', 'digispot-ai'), path: '/' },
    { id: 'analytics', from: __('Performance', 'digispot-ai'), to: __('Analytics', 'digispot-ai'), path: '/performance' },
    { id: 'issues', from: __('AI SEO › AI Fixes', 'digispot-ai'), to: __('SEO Audit › Issues', 'digispot-ai'), path: '/seo-audit/issues' },
    { id: 'content', from: __('Content › Overview / Pages', 'digispot-ai'), to: __('SEO Audit › Content', 'digispot-ai'), path: '/seo-audit/content' },
    { id: 'structure', from: __('Content › Site Graph', 'digispot-ai'), to: __('SEO Audit › Site Structure', 'digispot-ai'), path: '/seo-audit/structure' },
    { id: 'links', from: __('Technical SEO › Broken links / Auto links', 'digispot-ai'), to: __('SEO Audit › Links', 'digispot-ai'), path: '/seo-audit/links', need: 'settings' },
    {
      id: 'appearance',
      from: __('Technical SEO › Titles & meta, Content › Local SEO, AI SEO › llms.txt, Settings › Site & Branding', 'digispot-ai'),
      to: __('Search Appearance', 'digispot-ai'),
      path: '/appearance',
      need: 'settings',
    },
    { id: 'page-generator', from: __('AI SEO › Page Generator', 'digispot-ai'), to: __('Search & AI › Page Generator', 'digispot-ai'), path: '/search-ai/page-generator', elementorOnly: true },
  ];
}

export function visibleMenuMoves(can: (level: AccessLevel) => boolean, elementor: boolean): MenuMove[] {
  return allMenuMoves().filter((m) => (!m.need || can(m.need)) && (!m.elementorOnly || elementor));
}
