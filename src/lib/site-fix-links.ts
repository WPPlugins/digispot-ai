import type { SiteFinding } from '../api/auditPacksApi';
import { __ } from '@wordpress/i18n';

/**
 * Pre-1.0.1 fallback only. Every checker now writes `data.fix` itself
 * (see class-checker-base.php::finding()); this covers a stored
 * digispot_site_audit row from before that change (sitemap/analytics_setup
 * used to be the only two with a fix_ops-based deep link).
 */
const LEGACY_FIX_HREF: Record<string, string> = {
  sitemap: '/technical',
  analytics_setup: '/settings/connections',
};

export interface SiteFix {
  kind: 'op' | 'href' | 'none';
  label: string;
  href?: string;
  op?: string;
  params?: Record<string, unknown>;
}

/** What a site-health finding's Fix action should do. Absolute hrefs (a real
 * wp-admin URL from admin_url()) open directly; relative ones are SPA routes. */
export function siteFixFor(finding: SiteFinding): SiteFix {
  const fix = finding.data?.fix as { label?: string; href?: string; op?: string; params?: Record<string, unknown> } | undefined;

  if (fix?.op) {
    return { kind: 'op', label: fix.label || __('Fix', 'digispot-ai'), op: fix.op, params: fix.params };
  }
  if (fix?.href) {
    return { kind: 'href', label: fix.label || __('Open', 'digispot-ai'), href: fix.href };
  }

  const legacyHref = LEGACY_FIX_HREF[finding.checker_id];
  if (legacyHref) {
    return { kind: 'href', label: __('Open', 'digispot-ai'), href: legacyHref };
  }

  return { kind: 'none', label: '' };
}

/** Technical-sounding fragments from the FixPlan validator/executor that a
 * site owner should never see verbatim (e.g. "Fix #0 uses non-whitelisted
 * operation: bogus_op", "bad_signature", "FixPlan has expired"). */
const TECHNICAL_ERROR_PATTERNS = [
  /non-whitelisted operation/i,
  /whitelisted/i,
  /signature/i,
  /site_id/i,
  /protocol_version/i,
  /fixplan/i,
  /fix #\d+/i,
];

/** Map a site-fix error message to plain, user-facing copy. Messages the
 * backend already wrote for people (e.g. "Only enabling visibility is
 * supported", "This finding has no one-click fix.") pass through unchanged. */
export function friendlySiteFixError(message: string): string {
  if (!message || TECHNICAL_ERROR_PATTERNS.some((p) => p.test(message))) {
    return __('Couldn\'t apply this fix automatically. Try the linked setting instead.', 'digispot-ai');
  }
  return message;
}
