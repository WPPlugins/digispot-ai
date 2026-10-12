/**
 * Helpers for the live check shown after fixes (see api/headCompatApi.ts).
 */
import type { HeadVerification } from '../api/headCompatApi';
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

export interface ApplyOutcome {
  id: number | string;
  /**
   * 'unsupported' (1.0.1): the fix executor's own status for a read-only
   * builder page (POST /update-content returns 422 h1_update_unsupported) —
   * distinct from 'failed' so the UI reads as "this needs the builder itself"
   * rather than "something went wrong".
   */
  status: 'success' | 'failed' | 'unsupported';
  error?: string;
  /** Live check from the server; absent on older plugin responses. */
  verification?: HeadVerification;
}

export type OutcomeTone = 'good' | 'attention' | 'neutral' | 'bad';

export function outcomeLabel(outcome: ApplyOutcome): { label: string; tone: OutcomeTone } {
  if (outcome.status === 'unsupported') return { label: outcome.error ? sprintf(_x('Not applied: %s', '%s: reason from the server', 'digispot-ai'), outcome.error) : __('Not applied', 'digispot-ai'), tone: 'neutral' };
  if (outcome.status === 'failed') return { label: __('Failed', 'digispot-ai'), tone: 'bad' };
  switch (outcome.verification?.status) {
    case 'verified':
      return { label: __('Verified live', 'digispot-ai'), tone: 'good' };
    case 'mismatch':
      return { label: __('Theme overrides this', 'digispot-ai'), tone: 'attention' };
    case 'stale_cache':
      return { label: __('Page cache still stale', 'digispot-ai'), tone: 'attention' };
    case 'unreachable':
      return { label: __('Couldn\'t reach page', 'digispot-ai'), tone: 'neutral' };
    default:
      return { label: __('Saved', 'digispot-ai'), tone: 'neutral' };
  }
}

export function outcomesSummary(outcomes: Map<number | string, ApplyOutcome>): string {
  let verified = 0;
  let attention = 0;
  let failed = 0;
  let saved = 0;
  let unsupported = 0;
  outcomes.forEach((o) => {
    if (o.status === 'unsupported') {
      unsupported += 1;
      return;
    }
    const { tone } = outcomeLabel(o);
    if (tone === 'good') verified += 1;
    else if (tone === 'attention') attention += 1;
    else if (tone === 'bad') failed += 1;
    else saved += 1;
  });
  const parts: string[] = [];
  if (verified) parts.push(sprintf(_nx('%s verified live', '%s verified live', verified, '%s: number of fixes', 'digispot-ai'), verified));
  if (attention) parts.push(sprintf(_nx('%s needs attention', '%s need attention', attention, '%s: number of fixes', 'digispot-ai'), attention));
  if (saved) parts.push(sprintf(_nx('%s saved', '%s saved', saved, '%s: number of fixes', 'digispot-ai'), saved));
  if (unsupported) parts.push(sprintf(_nx('%s not applied', '%s not applied', unsupported, '%s: number of fixes', 'digispot-ai'), unsupported));
  if (failed) parts.push(sprintf(_nx('%s failed', '%s failed', failed, '%s: number of fixes', 'digispot-ai'), failed));
  return parts.join(' · ');
}

/** Counts for a one-line summary ("4 verified live · 1 needs attention"). */
export function summarizeVerifications(list: (HeadVerification | undefined)[]): {
  verified: number;
  attention: number;
} {
  let verified = 0;
  let attention = 0;
  for (const v of list) {
    if (!v) continue;
    if (v.status === 'verified') verified += 1;
    else if (v.status === 'mismatch' || v.status === 'stale_cache') attention += 1;
  }
  return { verified, attention };
}

export function verificationSummaryText(list: (HeadVerification | undefined)[]): string {
  const { verified, attention } = summarizeVerifications(list);
  const parts: string[] = [];
  if (verified) parts.push(sprintf(_nx('%s verified live', '%s verified live', verified, '%s: number of fixes', 'digispot-ai'), verified));
  if (attention) parts.push(sprintf(_nx('%s needs attention', '%s need attention', attention, '%s: number of fixes', 'digispot-ai'), attention));
  return parts.join(' · ');
}

/** True when an issue's stored evidence carries the Title rewrite fix. */
export function needsTitleRewrite(data: unknown): boolean {
  if (!data || typeof data !== 'object') return false;
  const evidence = (data as { evidence?: { fix?: unknown } }).evidence;
  return evidence?.fix === 'enable_title_rewrite';
}
