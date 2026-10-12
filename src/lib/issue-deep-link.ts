import { isAiFixableIssue } from './ai-fix-checkers';
import { packOfIssue } from './audit-packs';

/** Filters of the site-wide issues list (AI SEO → AI Fixes). */
export interface IssueListFilters {
  /** "AI fixes only" toggle. */
  aiOnly: boolean;
  search: string;
  /** Pack id or 'all'. */
  pack: string;
  /** Severity or 'all'. */
  severity: string;
}

/**
 * A link that names one issue (?issue=broken_links from the Dashboard, SEO
 * Audit, Titles & meta…) must show that issue. Returns only the filters that
 * would hide it, with the value that reveals it; {} when it already shows.
 * The change applies to this visit only: nothing is saved, so the toggle is
 * back on (its default) the next time the screen opens without a link.
 */
export function filtersToRevealIssue(
  issue: { checker_id: string; checker_name?: string; severity?: string; pack?: string; category?: string },
  filters: IssueListFilters,
): Partial<IssueListFilters> {
  const patch: Partial<IssueListFilters> = {};
  if (filters.aiOnly && !isAiFixableIssue(issue.checker_id)) patch.aiOnly = false;
  const q = filters.search.trim().toLowerCase();
  if (q && !(issue.checker_name || '').toLowerCase().includes(q)) patch.search = '';
  if (filters.pack !== 'all' && packOfIssue(issue) !== filters.pack) patch.pack = 'all';
  if (filters.severity !== 'all' && issue.severity !== filters.severity) patch.severity = 'all';
  return patch;
}
