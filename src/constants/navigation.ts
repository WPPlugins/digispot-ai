import type { LucideIcon } from 'lucide-react';
import { __ } from '@wordpress/i18n';
import { canAccess, type AccessLevel } from '../lib/access';
import {
  BarChart3,
  Bot,
  FileText,
  Link as LinkIcon,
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
  { id: 'dashboard', label: __('Dashboard', 'digispot-ai'), path: '/', match: '/', wpSlug: 'digispot-ai', icon: BarChart3 },
  { id: 'seo-audit', label: __('SEO Audit', 'digispot-ai'), path: '/seo-audit', match: '/seo-audit', wpSlug: 'digispot-ai-seo-audit', icon: Target },
  { id: 'performance', label: __('Performance', 'digispot-ai'), path: '/performance', match: '/performance', wpSlug: 'digispot-ai-google-services', icon: LinkIcon },
  { id: 'ai-seo', label: __('AI SEO', 'digispot-ai'), path: '/ai-seo', match: '/ai-seo', wpSlug: 'digispot-ai-ai-settings', icon: Sparkles },
  { id: 'content', label: __('Content', 'digispot-ai'), path: '/content', match: '/content', wpSlug: 'digispot-ai-pages', icon: FileText },
  { id: 'technical', label: __('Technical SEO', 'digispot-ai'), path: '/technical', match: '/technical', wpSlug: 'digispot-ai-sitemap', icon: Network },
  { id: 'crawl-log', label: __('Crawl Log', 'digispot-ai'), path: '/crawl-log', match: '/crawl-log', wpSlug: 'digispot-ai-crawl-log', icon: Bot },
  { id: 'ai-agent', label: __('AI Agent (MCP)', 'digispot-ai'), path: '/ai-agent', match: '/ai-agent', wpSlug: 'digispot-ai-agent', icon: Plug },
  { id: 'settings', label: __('Settings', 'digispot-ai'), path: '/settings', match: '/settings', wpSlug: 'digispot-ai-settings', icon: Settings },
];

/** Access each section needs (matches the WordPress menu in add_admin_menu()). */
const SECTION_ACCESS: Record<string, AccessLevel> = {
  technical: 'settings',
  'crawl-log': 'settings',
  settings: 'settings',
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
