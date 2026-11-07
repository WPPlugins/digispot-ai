import type { LucideIcon } from 'lucide-react';
import { __ } from '@wordpress/i18n';
import { canAccess, type AccessLevel } from '../lib/access';
import {
  BarChart3,
  Bot,
  KeyRound,
  LineChart,
  Network,
  Plug,
  Settings,
  Sparkles,
  Target,
} from 'lucide-react';

/**
 * The primary admin sections, in sidebar order. One list feeds the SPA header,
 * the WP-sidebar highlight (`wpSlug`) and must match the labels registered in
 * `add_admin_menu()` (class-digispot-ai.php) so a section reads the same
 * everywhere.
 *
 * - `path`  where the header link goes.
 * - `match` the route prefix that marks the section active ('/' = exact).
 */
export interface NavSection {
  id: string;
  label: string;
  path: string;
  match: string;
  wpSlug: string;
  icon: LucideIcon;
}

export const NAV_SECTIONS: NavSection[] = [
  { id: 'dashboard', label: __('Overview', 'digispot-ai'), path: '/', match: '/', wpSlug: 'digispot-ai', icon: BarChart3 },
  // Pages, issues (fixed here, with AI), content, structure and links: everything the audit found.
  { id: 'seo-audit', label: __('SEO Audit', 'digispot-ai'), path: '/seo-audit', match: '/seo-audit', wpSlug: 'digispot-ai-seo-audit', icon: Target },
  // Keywords → Rankings → AI Visibility: one journey, in the order the Spider desktop app uses.
  { id: 'search-ai', label: __('Search & AI', 'digispot-ai'), path: '/search-ai/keywords', match: '/search-ai', wpSlug: 'digispot-ai-search-ai', icon: KeyRound },
  // Free Google data (Search Console, Analytics, Core Web Vitals). The route keeps its 1.0.x prefix.
  { id: 'performance', label: __('Analytics', 'digispot-ai'), path: '/performance', match: '/performance', wpSlug: 'digispot-ai-google-services', icon: LineChart },
  // Set-once settings for how the site shows in results: titles, schema, local business, llms.txt.
  { id: 'appearance', label: __('Search Appearance', 'digispot-ai'), path: '/appearance', match: '/appearance', wpSlug: 'digispot-ai-appearance', icon: Sparkles },
  { id: 'technical', label: __('Technical SEO', 'digispot-ai'), path: '/technical', match: '/technical', wpSlug: 'digispot-ai-sitemap', icon: Network },
  { id: 'crawl-log', label: __('Crawl Log', 'digispot-ai'), path: '/crawl-log', match: '/crawl-log', wpSlug: 'digispot-ai-crawl-log', icon: Bot },
  { id: 'ai-agent', label: __('AI Agent (MCP)', 'digispot-ai'), path: '/ai-agent', match: '/ai-agent', wpSlug: 'digispot-ai-agent', icon: Plug },
  { id: 'settings', label: __('Settings', 'digispot-ai'), path: '/settings', match: '/settings', wpSlug: 'digispot-ai-settings', icon: Settings },
];

/** Access each section needs (matches the WordPress menu in add_admin_menu()). */
const SECTION_ACCESS: Record<string, AccessLevel> = {
  appearance: 'settings',
  technical: 'settings',
  'crawl-log': 'settings',
  // Every Settings tab is admin-only since Site & Branding moved to Search Appearance.
  settings: 'admin',
  'ai-agent': 'admin',
};

/** Sections to show: AI Agent only while its module is on, and only what this user can open. */
export function visibleSections(): NavSection[] {
  return NAV_SECTIONS.filter(
    (s) => (s.id !== 'ai-agent' || window.digispotAiData?.aiAgents !== false) && canAccess(SECTION_ACCESS[s.id]),
  );
}

/** True when `pathname` belongs to `section`. */
export function isSectionActive(section: NavSection, pathname: string): boolean {
  return section.match === '/' ? pathname === '/' : pathname.startsWith(section.match);
}
