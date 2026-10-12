/**
 * User-facing API error messages — maps REST/HTTP failures to plain language.
 * Keeps developer detail in console.error; surfaces actionable copy in the UI.
 */

import { __ } from '@wordpress/i18n';
export type ApiErrorContext =
  | 'seo-audit'
  | 'seo-analysis'
  | 'pages'
  | 'issues'
  | 'ai-fix'
  | 'audit-queue'
  | 'generic';

const CONTEXT_FALLBACKS: Record<
  ApiErrorContext,
  { default: string; notFound?: string; action?: string }
> = {
  'seo-audit': {
    default: __('Could not load SEO audit data. Refresh the page or run a new site audit.', 'digispot-ai'),
    notFound: __('SEO audit data was not found. Run a site audit to analyze your content.', 'digispot-ai'),
    action: __('Run site audit', 'digispot-ai'),
  },
  'seo-analysis': {
    default: __('Could not load this page’s SEO analysis. Refresh or run a site audit first.', 'digispot-ai'),
    notFound: __('No SEO analysis exists for this page yet. Run a site audit to generate one.', 'digispot-ai'),
  },
  pages: {
    default: __('Could not load your pages list. Refresh the page and try again.', 'digispot-ai'),
    notFound: __('No matching pages were found.', 'digispot-ai'),
  },
  issues: {
    default: __('Could not load SEO issues. Refresh the page and try again.', 'digispot-ai'),
    notFound: __('Issue data was not found. Run a site audit to refresh findings.', 'digispot-ai'),
  },
  'ai-fix': {
    default: __('The AI fix could not be completed. Check your AI provider in Settings, then try again.', 'digispot-ai'),
    action: __('Open AI Provider settings', 'digispot-ai'),
  },
  'audit-queue': {
    default: __('Could not update the audit queue. Refresh the page — your audit may still be running.', 'digispot-ai'),
  },
  generic: {
    default: __('Something went wrong. Refresh the page and try again.', 'digispot-ai'),
  },
};

export const NON_JSON_RESPONSE_MESSAGE =
  __('The server returned an unexpected response instead of data. Refresh the page. If this keeps happening, check for PHP errors on your site.', 'digispot-ai');

function stripHtml(value: string): string {
  return value.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
}

function looksTechnical(message: string): boolean {
  return (
    /^HTTP \d+/i.test(message) ||
    /Failed to fetch SEO (data|page data|stats):/i.test(message) ||
    /queue stats \d+/i.test(message) ||
    /process-batch \d+/i.test(message) ||
    /by-issue \d+/i.test(message) ||
    /trigger audit \d+/i.test(message) ||
    /^rest_[a-z_]+/i.test(message) ||
    /\b\d{3}\s+(Unauthorized|Forbidden|Not Found|Internal Server Error)\b/i.test(message)
  );
}

function mapServerMessage(message: string, context: ApiErrorContext): string | null {
  const cleaned = stripHtml(message);
  if (!cleaned) return null;

  if (/rest_cookie_invalid_nonce|cookie check failed|invalid nonce/i.test(cleaned)) {
    return statusToUserMessage(403, context);
  }
  if (/rest_forbidden|sorry, you are not allowed|permission denied/i.test(cleaned)) {
    return statusToUserMessage(403, context);
  }
  if (/rest_no_route|no route was found/i.test(cleaned)) {
    return statusToUserMessage(404, context);
  }
  if (/ai provider|api key|not configured/i.test(cleaned)) {
    return __('Configure your AI provider under Settings → AI Provider before using AI fixes.', 'digispot-ai');
  }

  if (looksTechnical(cleaned)) return null;
  return cleaned.length > 280 ? `${cleaned.slice(0, 280)}…` : cleaned;
}

export function statusToUserMessage(status: number, context: ApiErrorContext = 'generic'): string {
  const fallbacks = CONTEXT_FALLBACKS[context];

  switch (status) {
    case 401:
    case 403:
      return __('Your WordPress session may have expired. Refresh this page and try again. If it continues, re-open Digispot AI from the WordPress admin menu.', 'digispot-ai');
    case 404:
      return fallbacks.notFound ?? fallbacks.default;
    case 408:
    case 504:
      return __('The request timed out. Your server may be busy — wait a moment and try again.', 'digispot-ai');
    case 429:
      return __('Too many requests. Wait a minute and try again.', 'digispot-ai');
    case 500:
    case 502:
    case 503:
      return __('Something went wrong on the server. Try again in a moment. If this keeps happening, check for PHP errors on your site.', 'digispot-ai');
    default:
      if (status >= 500) return __('Server error — try again shortly.', 'digispot-ai');
      if (status >= 400) return fallbacks.default;
      return fallbacks.default;
  }
}

export function isJsonContentType(response: Response): boolean {
  const contentType = response.headers.get('content-type') ?? '';
  return contentType.includes('application/json');
}

/** Parse a failed Response into user-facing copy. Consumes the response body. */
export async function readApiErrorMessage(
  response: Response,
  context: ApiErrorContext = 'generic',
): Promise<string> {
  let text = '';
  try {
    text = await response.text();
  } catch {
    return statusToUserMessage(response.status, context);
  }

  if (text.trim().startsWith('<')) {
    return NON_JSON_RESPONSE_MESSAGE;
  }

  if (text) {
    try {
      const parsed = JSON.parse(text) as {
        message?: string;
        code?: string;
        error?: string;
        data?: { message?: string };
      };
      const candidate =
        parsed.message || parsed.error || parsed.data?.message || parsed.code || '';
      const mapped = mapServerMessage(String(candidate), context);
      if (mapped) return mapped;
    } catch {
      const mapped = mapServerMessage(text, context);
      if (mapped) return mapped;
    }
  }

  return statusToUserMessage(response.status, context);
}

export async function throwApiError(
  response: Response,
  context: ApiErrorContext = 'generic',
): Promise<never> {
  throw new Error(await readApiErrorMessage(response, context));
}

/** Normalize any caught error for display in UI toasts, banners, and alerts. */
export function toUserApiMessage(
  error: unknown,
  context: ApiErrorContext = 'generic',
): string {
  const raw = error instanceof Error ? error.message : String(error ?? '');
  const fallbacks = CONTEXT_FALLBACKS[context];

  if (raw && !looksTechnical(raw) && raw.length <= 280) {
    return raw;
  }

  if (/failed to fetch|networkerror|network request failed|load failed/i.test(raw)) {
    return __('Could not reach your WordPress site. Check your connection and try again.', 'digispot-ai');
  }

  if (/html instead of json|returned html|unexpected response/i.test(raw)) {
    return NON_JSON_RESPONSE_MESSAGE;
  }

  const statusMatch = raw.match(/\b(401|403|404|408|429|500|502|503|504)\b/);
  if (statusMatch) {
    return statusToUserMessage(Number(statusMatch[1]), context);
  }

  return fallbacks.default;
}
