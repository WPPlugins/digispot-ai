/**
 * Head output: Theme & Cache settings, page-cache purge, and the live-check
 * result attached to every fix (see digispot-ai/includes/frontend/).
 */
import { apiJson } from './getApi';
import { __ } from '@wordpress/i18n';

export interface HeadCompat {
  theme: {
    name: string;
    slug: string;
    parent: string | null;
    is_block_theme: boolean;
    supports_title_tag: boolean;
  };
  head_owner: { digispot: boolean; other_plugin: string | null };
  title_rewrite: { enabled: boolean; recommended: boolean; active: boolean };
  builders: {
    genesis: { active: boolean };
    bricks: { active: boolean };
    divi: { active: boolean; seo_options_on: boolean };
    amp: { active: boolean };
  };
  cache: {
    vendors: { id: string; name: string; scope: 'post' | 'all' }[];
    last_purge: number | null;
  };
  headless: { enabled: boolean; url: string };
  /** Present on POST responses. */
  cache_purged?: boolean;
}

export type HeadVerificationStatus =
  | 'verified'
  | 'mismatch'
  | 'stale_cache'
  | 'unreachable'
  | 'skipped'
  | 'deferred';

/** Live check of a saved fix (update-content `data.verification`, fix results `verification`). */
export interface HeadVerification {
  status: HeadVerificationStatus;
  url: string;
  fields: Record<string, { expected: string; actual: string; ok: boolean }>;
  hint: string;
  vendors: string[];
  fix?: 'enable_title_rewrite' | null;
}

export interface PurgeResult {
  scope: 'post' | 'all';
  post_id?: number;
  vendors: string[];
  vendor_names: string[];
  purged_at: number;
}

function request<T>(endpoint: string, init?: RequestInit): Promise<T> {
  return apiJson<T>(endpoint, { credentials: 'same-origin', ...init }, __('Something went wrong. Please try again.', 'digispot-ai'));
}

export const getHeadCompat = (): Promise<HeadCompat> => request<HeadCompat>('/head/compat');

/** Fired on window after every successful save, so every screen reflects the new settings. */
export const HEAD_COMPAT_EVENT = 'digispot-head-compat-changed';

export const saveHeadCompat = async (changes: { title_rewrite?: boolean; headless?: boolean }): Promise<HeadCompat> => {
  const compat = await request<HeadCompat>('/head/compat', { method: 'POST', body: JSON.stringify(changes) });
  window.dispatchEvent(new CustomEvent<HeadCompat>(HEAD_COMPAT_EVENT, { detail: compat }));
  return compat;
};

export const purgeCache = (postId?: number): Promise<PurgeResult> =>
  request<PurgeResult>('/head/purge-cache', {
    method: 'POST',
    body: JSON.stringify(postId ? { post_id: postId } : {}),
  });

/** Read `verification` from an /update-content JSON body; undefined for older responses. */
export function verificationFromUpdate(json: unknown): HeadVerification | undefined {
  if (!json || typeof json !== 'object') return undefined;
  const data = (json as { data?: { verification?: unknown } }).data;
  const v = data?.verification;
  if (v && typeof v === 'object' && typeof (v as { status?: unknown }).status === 'string') {
    return v as HeadVerification;
  }
  return undefined;
}

// summarizeVerifications() and verificationSummaryText() live in
// src/lib/fixVerification.ts, next to the other fix-outcome summary helpers
// (outcomeLabel, outcomesSummary) that build on this module's HeadVerification type.
