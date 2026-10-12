/**
 * Checkers the AI fix engine can auto-apply (meta, H1, focus keyword).
 * Shared by site-wide issues list, page detail, and Gutenberg panel.
 *
 * Rules:
 * - Only offer AI when the model can actually resolve the failure mode.
 * - Pass real current field values + issueReason so prompts don't echo titles.
 * - Reject no-op suggestions (same as current) before apply / billing waste.
 */

import { __ } from '@wordpress/i18n';
export const AI_FIXABLE_CHECKERS: Record<string, { templateId: string; field: string; label: string }> = {
  meta_title: { templateId: 'meta-title', field: 'meta_title', label: __('Meta Title', 'digispot-ai') },
  meta_description: { templateId: 'meta-description', field: 'meta_description', label: __('Meta Description', 'digispot-ai') },
  h1_tag: { templateId: 'h1-tag', field: 'h1', label: 'H1' },
  focus_keyword: { templateId: 'focus-keyword', field: 'focus_keyword', label: __('Focus Keyword', 'digispot-ai') },
};

/**
 * Checkers where the "Edit Meta" quick-edit panel is useful — these map to
 * fields the QuickEditSEO modal can actually update (title, description,
 * focus keyword, OG / Twitter / canonical / robots).
 *
 * Content-only issues like word_count, paragraph_length, heading_structure,
 * broken_links, etc. should **not** show "Edit Meta" because there is no
 * meta field to change — the user must edit the page body instead.
 */
export const META_EDITABLE_CHECKERS = new Set([
  'meta_title',
  'meta_description',
  'focus_keyword',
  'keyword_usage',
  'keyword_density',
  'og_tags',
  'twitter_cards',
  'canonical',
  'meta_robots',
  // 1.0.1
  'duplicate_meta',
  'indexability',
]);

/** True when the checker has AI-fixable capability (used to filter the AI Fixes tab). */
export function isAiFixableIssue(checkerId: string): boolean {
  return checkerId in AI_FIXABLE_CHECKERS || checkerId === 'images';
}

/** Shape returned by GET /meta/{type}/{id}. */
export interface PageEnrichment {
  title?: string;
  description?: string;
  focus_keyword?: string;
  fallback_description?: string;
  fallback_title?: string;
  canonical?: string;
  [key: string]: unknown;
}

/** Serialized checker `data` from /pages/by-issue (when present). */
export interface IssueEvidenceData {
  h1_count?: number;
  h1_tags?: string[];
  has_keyword?: boolean | null;
  in_content?: boolean;
  in_title?: boolean;
  in_description?: boolean;
  keyword?: string;
  issues?: string[];
  [key: string]: unknown;
}

export type AiFixCapability =
  | { canFix: true; reasonCode: string }
  | { canFix: false; reasonCode: string; userHint: string };

/** Safe hint for UI when AI Fix is blocked. */
export function getAiFixUserHint(capability: AiFixCapability): string {
  return capability.canFix ? '' : capability.userHint;
}

/** Translate a fixable field + AI value into the POST /update-content `changes` payload. */
export function buildUpdateChanges(field: string, value: string): Record<string, unknown> {
  const clean = String(value || '').trim();
  switch (field) {
    case 'meta_title':
      return { meta: { title: clean } };
    case 'meta_description':
      return { meta: { description: clean } };
    case 'h1':
      return { h1: clean };
    case 'focus_keyword':
      return { meta: { focus_keyword: clean } };
    default:
      return {};
  }
}

export function isAiFixableChecker(checkerId: string): boolean {
  return checkerId in AI_FIXABLE_CHECKERS;
}

/** Issues that still need attention (not passing checks). */
export function isActionableIssue(issue: { severity: string; score: number }): boolean {
  return issue.severity !== 'success' && issue.score < 90;
}

/**
 * UI filter category — remaps checkers so AI Fixes filters match user intent
 * (e.g. focus keyword body failures belong under Content, not Meta).
 */
export function getIssueUiCategory(checkerId: string, storedCategory: string): string {
  const remap: Record<string, string> = {
    focus_keyword: 'content',
    keyword_usage: 'content',
    keyword_density: 'content',
    h1_tag: 'content',
    images: 'content',
  };
  return remap[checkerId] || storedCategory || 'meta';
}

function normalizeComparable(value: string): string {
  const v = String(value || '')
    .replace(/\s+/g, ' ')
    .trim()
    .toLowerCase();
  if (!v || v === '(none)' || v === '(no alt text)' || v === '(not set)') {
    return '';
  }
  return v;
}

/** True when AI output is useless (identical / near-identical to current). */
export function isNoOpSuggestion(currentValue: string, suggestion: string): boolean {
  const a = normalizeComparable(currentValue);
  const b = normalizeComparable(suggestion);
  if (!b) return true;
  if (!a) return false;
  return a === b;
}

/**
 * Whether Digispot should spend AI tokens on this page issue.
 * Multiple H1s and "keyword not in body" are not fixed by rewriting the H1/keyword field.
 */
export function getAiFixCapability(
  checkerId: string,
  page: { message?: string; recommendation?: string; data?: IssueEvidenceData | null }
): AiFixCapability {
  const data = page.data || {};
  const message = String(page.message || '').toLowerCase();

  switch (checkerId) {
    case 'h1_tag': {
      const count =
        typeof data.h1_count === 'number'
          ? data.h1_count
          : message.includes('multiple h1')
            ? 2
            : message.includes('no h1')
              ? 0
              : 1;
      if (count > 1) {
        return {
          canFix: false,
          reasonCode: 'multiple_h1',
          userHint:
            __('This page has multiple H1 headings. AI cannot remove extras — edit the page (or Elementor) and keep a single H1.', 'digispot-ai'),
        };
      }
      if (count === 0) {
        return { canFix: true, reasonCode: 'missing_h1' };
      }
      // Single H1 — only AI-fix when keyword is missing from it
      if (data.has_keyword === false || message.includes('missing focus keyword')) {
        return { canFix: true, reasonCode: 'h1_missing_keyword' };
      }
      return {
        canFix: false,
        reasonCode: 'h1_not_ai',
        userHint: __('This H1 issue needs a manual page edit — AI rewrite would not resolve it.', 'digispot-ai'),
      };
    }
    case 'focus_keyword': {
      if (data.has_keyword === false || message.includes('no focus keyword')) {
        return { canFix: true, reasonCode: 'missing_focus_keyword' };
      }
      // Keyword set but not in body — rewriting the keyword wastes tokens
      if (data.in_content === false || message.includes('not in content') || message.includes('needs optimization') || message.includes('poorly optimized')) {
        return {
          canFix: false,
          reasonCode: 'keyword_not_in_content',
          userHint:
            __('A focus keyword is already set but missing from the page body. Edit the content to include it naturally — changing the keyword alone will not fix this.', 'digispot-ai'),
        };
      }
      return { canFix: true, reasonCode: 'focus_keyword' };
    }
    case 'meta_title':
      return { canFix: true, reasonCode: message.includes('missing') || !message ? 'meta_title' : 'meta_title' };
    case 'meta_description':
      return { canFix: true, reasonCode: 'meta_description' };
    case 'images': {
      const blob = `${page.message || ''} ${page.recommendation || ''}`.toLowerCase();
      if (blob.includes('alt')) {
        return { canFix: true, reasonCode: 'missing_alt' };
      }
      return {
        canFix: false,
        reasonCode: 'images_not_alt',
        userHint: __('This images issue is not about missing alt text (e.g. dimensions/WebP). AI Alt Text Fix only updates Media Library alt attributes.', 'digispot-ai'),
      };
    }
    default:
      if (isAiFixableChecker(checkerId)) {
        return { canFix: true, reasonCode: checkerId };
      }
      return {
        canFix: false,
        reasonCode: 'not_supported',
        userHint: __('AI Fix is not available for this issue type.', 'digispot-ai'),
      };
  }
}

/**
 * Build prompt variables + the "Current" value shown in the AI modal.
 *
 * Meta comes from /meta/{type}/{id}. H1 comes from audit evidence when available.
 */
export function buildAiFixVariables(
  field: string,
  input: {
    title: string;
    url?: string;
    message?: string;
    recommendation?: string;
    enriched?: PageEnrichment | null;
    issueData?: IssueEvidenceData | null;
    reasonCode?: string;
    /** Other page titles in the same bulk batch — used to reduce keyword/title cannibalization. */
    siblingTitles?: string[];
  }
): { currentValue: string; variables: Record<string, string> } {
  const enriched = input.enriched || {};
  const issueData = input.issueData || {};
  const pageTitle = String(input.title || enriched.fallback_title || '').trim();
  // Never fall back focus keyword to the page title — that causes the model to echo the title.
  const focusKeyword = String(enriched.focus_keyword || issueData.keyword || '').trim();
  const pageSummary = String(
    enriched.description ||
      enriched.fallback_description ||
      input.message ||
      pageTitle
  )
    .replace(/\s+/g, ' ')
    .trim()
    .slice(0, 600);

  let currentValue = '';
  switch (field) {
    case 'meta_title':
      currentValue = String(enriched.title || '').trim();
      break;
    case 'meta_description':
      currentValue = String(enriched.description || '').trim();
      break;
    case 'focus_keyword':
      currentValue = focusKeyword;
      break;
    case 'h1': {
      const tags = Array.isArray(issueData.h1_tags)
        ? issueData.h1_tags.map((t) => String(t || '').trim()).filter(Boolean)
        : [];
      if (typeof issueData.h1_count === 'number' && issueData.h1_count === 0) {
        currentValue = '';
      } else if (tags.length > 0) {
        currentValue = tags[0];
      } else {
        // Last resort only — prefer empty so the model writes a real H1
        currentValue = '';
      }
      break;
    }
    default:
      currentValue = '';
  }

  const siblings = (input.siblingTitles || [])
    .map((t) => String(t || '').trim())
    .filter((t) => t && t.toLowerCase() !== pageTitle.toLowerCase())
    .slice(0, 40);

  const issueReason =
    input.reasonCode ||
    String(input.message || '')
      .replace(/\s+/g, ' ')
      .trim()
      .slice(0, 200) ||
    'improve_field';

  return {
    currentValue: currentValue || '(none)',
    variables: {
      title: pageTitle,
      focusKeyword: focusKeyword || '(not set)',
      currentValue: currentValue || '(none)',
      description: pageSummary,
      url: String(input.url || enriched.canonical || ''),
      content: pageSummary,
      siblingPages: siblings.length ? siblings.join(' | ') : 'none',
      issueReason,
      recommendation: String(input.recommendation || '').replace(/\s+/g, ' ').trim().slice(0, 300),
      allH1s: Array.isArray(issueData.h1_tags) && issueData.h1_tags.length
        ? issueData.h1_tags.join(' | ')
        : currentValue || '(none)',
    },
  };
}

/**
 * Map audit state → generation mode for /ai/execute.
 */
export function inferAiFixMode(variables: Record<string, string>): 'create' | 'fix_issue' | 'rewrite' | 'preserve_if_good' {
  const current = String(variables.currentValue || '').trim().toLowerCase();
  const empty = !current || current === '(none)' || current === '(no alt text)';
  if (empty) {
    return 'create';
  }
  const reason = String(variables.issueReason || '').trim().toLowerCase();
  if (!reason || reason.startsWith('improve_') || reason === 'improve_field') {
    return 'preserve_if_good';
  }
  return 'fix_issue';
}
