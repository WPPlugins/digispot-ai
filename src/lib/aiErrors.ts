/**
 * One place that turns an AI error string into something a WordPress user can act on.
 *
 * The server passes provider messages through (Digispot managed, OpenAI, Anthropic,
 * Gemini, DeepSeek), so the UI classifies by message. Order matters: "credits" must be
 * checked before "setup" because the credits message also mentions "provider".
 */
import { __, _x, sprintf } from '@wordpress/i18n';
import { digispotAppUrl } from './digispotAppUrl';
export type AiErrorKind = 'setup' | 'credits' | 'auth' | 'rate' | 'forbidden' | 'other';

export interface AiErrorInfo {
  kind: AiErrorKind;
  /** Short, user-facing sentence. */
  text: string;
  /** Where the fix lives, when there is one. */
  action?: { label: string; href?: string; to?: string };
}

const DIGISPOT_BILLING_URL = digispotAppUrl('/settings/billing', 'ai_credits');

const KINDS: AiErrorKind[] = ['setup', 'credits', 'auth', 'rate', 'forbidden', 'other'];

/**
 * Kind of an AI error from its English text. Fallback only: the server now sends
 * `error_kind`, so a translated message still lands in the right bucket; provider
 * messages passed through verbatim are English either way.
 */
function kindFromText(msg: string): AiErrorKind {
  if (/credits are exhausted|monthly ai action limit|ai action limit exceeded/i.test(msg)) return 'credits';
  if (/not allowed to run ai actions on this post|freeform ai prompts require administrator/i.test(msg)) return 'forbidden';
  if (/key is no longer valid|key rejected|invalid api key|incorrect api key|did not accept this key|error \((401|403)\)/i.test(msg)) return 'auth';
  if (/no ai provider|not configured|choose a provider|not connected|add your account key|api error:\s*not found/i.test(msg)) return 'setup';
  if (/rate limit|overloaded|error \((429|529)\)|too many requests/i.test(msg)) return 'rate';
  return 'other';
}

export function classifyAiError(raw?: string | null, serverKind?: string | null): AiErrorInfo {
  const msg = String(raw || '');
  const kind = serverKind && (KINDS as string[]).includes(serverKind) && serverKind !== 'other'
    ? (serverKind as AiErrorKind)
    : kindFromText(msg);

  switch (kind) {
    case 'credits':
      return {
        kind,
        text: __('You\'ve used this month\'s Digispot AI actions. Upgrade your plan, or switch to your own AI key in Settings → AI Provider.', 'digispot-ai'),
        action: { label: __('Upgrade plan', 'digispot-ai'), href: DIGISPOT_BILLING_URL },
      };
    case 'forbidden':
      return { kind, text: __('Your account is not allowed to run AI on this content.', 'digispot-ai') };
    case 'auth':
      return {
        kind,
        text: __('The AI key was rejected. Reconnect it in Settings → AI Provider.', 'digispot-ai'),
        action: { label: __('Open AI Provider', 'digispot-ai'), to: '/settings/ai-provider' },
      };
    case 'setup':
      return {
        kind,
        text: __('Connect an AI provider to generate suggestions — Digispot managed AI or your own OpenAI, Anthropic, Gemini or DeepSeek key.', 'digispot-ai'),
        action: { label: __('Set up AI', 'digispot-ai'), to: '/settings/ai-provider' },
      };
    case 'rate':
      return { kind, text: __('The AI provider is busy or rate-limited. Wait a moment and try again.', 'digispot-ai') };
    default:
      return {
        kind: 'other',
        text: msg ? sprintf(_x('AI could not generate a suggestion: %s', '%s: msg', 'digispot-ai'), msg) : __('AI could not generate a suggestion right now. Try again in a moment.', 'digispot-ai'),
      };
  }
}

/** True when retrying other items cannot succeed (stop a bulk run early). */
export function isAccountLevelAiError(raw?: string | null, serverKind?: string | null): boolean {
  const k = classifyAiError(raw, serverKind).kind;
  return k === 'credits' || k === 'auth' || k === 'setup';
}
