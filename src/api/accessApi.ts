import { apiJson } from './getApi';
import { __ } from '@wordpress/i18n';

/** Digispot AI Cloud credit pools — each capability is metered from its own pool. */
export type CreditPool = 'ai' | 'data' | 'pulse';

/** Access tier a feature needs: free, a Digispot AI account, or credits from one pool. */
export type AccessRequirement = '' | 'account' | 'pro' | `credits:${CreditPool}`;

export interface PoolBalance {
  used: number;
  limit: number;
  remaining: number;
}

/**
 * GET /access. Balances are for display only — the cloud decides every spend and the UI
 * reacts to its refusal (`needs_credits`), never to these numbers.
 */
export interface AccessSummary {
  account: boolean;
  plan: string | null;
  /** Whether this account's plan includes Digispot AI Pro (null when not connected or unknown). */
  plan_includes_pro?: boolean | null;
  pools: Record<CreditPool, PoolBalance | null>;
  connect_path: string;
  billing_url: string;
  /** Paid keyword research: whether this user may start it, and what it costs (display only). */
  keyword_research?: { can_spend: boolean; costs: { research: number; exact: number }; /** 1.0.3: markets paid data covers. */ markets?: string[] };
  /** The Digispot AI Pro add-on is registered (absent in older payloads). */
  pro?: boolean;
  pro_url?: string;
  /** Registered add-ons: slug → version. */
  addons?: Record<string, string>;
}

export function fetchAccess(refresh = false): Promise<AccessSummary> {
  return apiJson<AccessSummary>(`/access${refresh ? '?refresh=1' : ''}`);
}

/** One shared request per page load; every screen that asks gets the same answer. */
let cached: Promise<AccessSummary> | null = null;
const listeners = new Set<(a: AccessSummary) => void>();

/** Shared /access read; `refresh` refetches and notifies every subscriber. */
export function loadAccess(refresh = false): Promise<AccessSummary> {
  if (!cached || refresh) {
    cached = fetchAccess(refresh).then((a) => {
      listeners.forEach((l) => l(a));
      return a;
    });
    cached.catch(() => {
      cached = null; // let the next caller retry
    });
  }
  return cached;
}

/** Subscribe to fresh access answers; returns the unsubscribe function. */
export function subscribeAccess(listener: (a: AccessSummary) => void): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

/** Re-read access after the account is connected, disconnected or credits change. */
export function invalidateAccess(): void {
  void loadAccess(true).catch(() => undefined);
}

/** A pool is low under 10% of its monthly limit (display hint only). */
export function isPoolLow(b: { remaining: number; limit: number } | null | undefined): boolean {
  return !!b && b.limit > 0 && b.remaining / b.limit < 0.1;
}

export const POOL_LABEL: Record<CreditPool, string> = {
  ai: __('AI credits', 'digispot-ai'),
  data: __('Data credits', 'digispot-ai'),
  pulse: __('Keyword Pulse', 'digispot-ai'),
};

/** In-sentence unit: "80 data credits left". */
export const POOL_UNIT: Record<CreditPool, string> = {
  ai: __('AI credits', 'digispot-ai'),
  data: __('data credits', 'digispot-ai'),
  pulse: __('Keyword Pulse lookups', 'digispot-ai'),
};

export function poolOf(req: AccessRequirement | string): CreditPool | null {
  return req.startsWith('credits:') ? (req.slice(8) as CreditPool) : null;
}
