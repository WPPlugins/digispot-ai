import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { ShieldCheck, RefreshCw, Loader2, X, Undo2 } from 'lucide-react';
import { DashboardCard, DashboardCardSkeleton, WidgetEmpty } from '../dashboard/DashboardCard';
import AppNotice from '../ui/app-notice';
import { ScoreGauge } from '../ui/ScoreGauge';
import { Button } from '../ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../ui/dialog';
import {
  fetchSiteHealth,
  runSiteHealth,
  ignoreSiteFinding,
  restoreSiteFinding,
  fixSiteFinding,
  type SiteHealth,
  type SiteFinding,
} from '../../api/auditPacksApi';
import { siteFixFor, friendlySiteFixError } from '../../lib/site-fix-links';
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

/** Ops that change something material enough to confirm before applying. */
const CONFIRM_OPS = new Set(['set_search_visibility']);

function severityDot(severity: string) {
  const cls =
    severity === 'critical'
      ? 'bg-rose-500'
      : severity === 'warning'
        ? 'bg-amber-500'
        : severity === 'success'
          ? 'bg-emerald-500'
          : 'bg-gray-300';
  return <span className={`inline-block h-2 w-2 shrink-0 rounded-full ${cls}`} aria-hidden="true" />;
}

/**
 * Site-wide problems (no HTTPS, no sitemap, no analytics, …) shown once
 * instead of on every page report. `compact` renders the one-line strip
 * used above the SEO Audit list; the default renders the full Dashboard
 * card. Both share state/fetch logic so they never disagree.
 */
export const SiteHealthCard: React.FC<{ compact?: boolean }> = ({ compact = false }) => {
  const [data, setData] = useState<SiteHealth | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [running, setRunning] = useState(false);
  const [fixingId, setFixingId] = useState<string | null>(null);
  const [confirmFinding, setConfirmFinding] = useState<SiteFinding | null>(null);
  const [fixSuccess, setFixSuccess] = useState<string | null>(null);
  const [showIgnored, setShowIgnored] = useState(false);

  const load = async () => {
    setLoading(true);
    setError(null);
    try {
      setData(await fetchSiteHealth());
    } catch (e: any) {
      setError(e?.message || __('Could not load Site setup.', 'digispot-ai'));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    load();
  }, []);

  const handleRun = async () => {
    setRunning(true);
    setError(null);
    try {
      setData(await runSiteHealth());
    } catch (e: any) {
      setError(e?.message || __('Could not run the Site setup check.', 'digispot-ai'));
    } finally {
      setRunning(false);
    }
  };

  const handleAck = async (checkerId: string, restore = false) => {
    const previous = data;
    try {
      setData(await (restore ? restoreSiteFinding(checkerId) : ignoreSiteFinding(checkerId)));
    } catch (e: any) {
      setData(previous);
      setError(e?.message || __('Could not update that finding.', 'digispot-ai'));
    }
  };

  const applyFix = async (finding: SiteFinding) => {
    setConfirmFinding(null);
    setFixingId(finding.checker_id);
    setError(null);
    setFixSuccess(null);
    try {
      const result = await fixSiteFinding(finding.checker_id);
      setData(result.site_health);
      setFixSuccess(result.message || __('Fixed.', 'digispot-ai'));
    } catch (e: any) {
      setError(friendlySiteFixError(e?.message || ''));
    } finally {
      setFixingId(null);
    }
  };

  const handleFixClick = (finding: SiteFinding) => {
    const fix = siteFixFor(finding);
    if ('op' !== fix.kind || !fix.op) return;
    if (CONFIRM_OPS.has(fix.op)) {
      setConfirmFinding(finding);
    } else {
      applyFix(finding);
    }
  };

  const critical = data?.latest?.counts.critical ?? 0;
  const noContent = data?.latest?.status === 'no_content';
  const activeFindings = (data?.latest?.results ?? []).filter(
    (r) => r.status === 'active' && (r.severity === 'critical' || r.severity === 'warning'),
  );
  const ignoredFindings = (data?.latest?.results ?? []).filter((r) => r.status === 'ignored');

  if (compact) {
    if (loading) {
      return <div className="h-11 animate-pulse rounded-lg bg-gray-100" />;
    }
    if (error) {
      return <AppNotice variant="error" message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: load }} />;
    }
    if (!data || data.status === 'never') {
      return (
        <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-gray-200 bg-gray-50/60 px-3.5 py-2.5">
          <span className="text-xs text-gray-600">
            {__('Site-wide checks (HTTPS, sitemap, analytics) haven\'t run yet.', 'digispot-ai')}
          </span>
          <button
            type="button"
            onClick={handleRun}
            disabled={running}
            className="text-xs font-semibold text-brand-600 hover:text-brand-700 disabled:opacity-60"
          >
            {running ? __('Checking…', 'digispot-ai') : __('Check now', 'digispot-ai')}
          </button>
        </div>
      );
    }
    if (noContent) {
      return (
        <div className="rounded-lg border border-gray-200 bg-gray-50/60 px-3.5 py-2.5">
          <span className="text-xs text-gray-600">{__('No published pages to check yet.', 'digispot-ai')}</span>
        </div>
      );
    }
    return (
      <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-gray-200 bg-gray-50/60 px-3.5 py-2.5">
        <div className="flex items-center gap-3">
          <ScoreGauge score={data.latest?.score ?? 0} size={44} strokeWidth={5} />
          <span className="text-sm text-gray-700">
            {critical > 0
              ? sprintf(_nx('Site setup — %s critical issue', 'Site setup — %s critical issues', critical, '%s: number of critical issues', 'digispot-ai'), critical)
              : __('Site setup — all clear', 'digispot-ai')}
          </span>
        </div>
        <Link to="/" className="text-xs font-semibold text-brand-600 hover:text-brand-700">
          {__('View on Dashboard →', 'digispot-ai')}
        </Link>
      </div>
    );
  }

  if (loading) {
    return <DashboardCardSkeleton />;
  }

  return (
    <DashboardCard title={__('Site setup', 'digispot-ai')} icon={<ShieldCheck size={14} />}>
      {error && (
        <div className="mb-2.5">
          <AppNotice variant="error" message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: load }} />
        </div>
      )}

      {!error && fixSuccess && (
        <div className="mb-2.5">
          <AppNotice variant="success" message={fixSuccess} onDismiss={() => setFixSuccess(null)} />
        </div>
      )}

      {!error && (!data || data.status === 'never') && (
        <WidgetEmpty
          title={__('Run your first site check', 'digispot-ai')}
          body={__('HTTPS, sitemap, robots.txt, homepage schema, redirects and more — checked once for the whole site, not on every page.', 'digispot-ai')}
          icon={<ShieldCheck size={20} />}
        />
      )}

      {!error && data && data.status === 'ok' && noContent && (
        <WidgetEmpty
          title={__('No published pages yet', 'digispot-ai')}
          body={__('Site setup checks the page your site treats as its front page once it has one.', 'digispot-ai')}
          icon={<ShieldCheck size={20} />}
        />
      )}

      {!error && data && data.status === 'ok' && data.latest && !noContent && (
        <div className="flex flex-1 flex-col gap-2.5">
          <div className="flex items-center gap-3">
            <ScoreGauge score={data.latest.score} size={44} strokeWidth={5} />
            <div className="min-w-0">
              <p className="text-xs font-semibold text-gray-800">
                {critical > 0
                  ? sprintf(_nx('%s critical site issue', '%s critical site issues', critical, '%s: critical', 'digispot-ai'), critical)
                  : data.latest.counts.warning > 0
                    ? sprintf(_nx('%s site warning', '%s site warnings', data.latest.counts.warning, '%s: warning', 'digispot-ai'), data.latest.counts.warning)
                    : __('Everything checks out', 'digispot-ai')}
              </p>
              {data.stale && (
                <span className="mt-0.5 inline-block rounded bg-amber-50 px-1.5 py-0.2 text-2xs font-medium text-amber-700">
                  {__('Checked a while ago', 'digispot-ai')}
                </span>
              )}
            </div>
          </div>

          {activeFindings.length > 0 && (
            <ul className="space-y-1.5">
              {activeFindings.slice(0, 4).map((finding) => {
                const fix = siteFixFor(finding);
                const isFixing = fixingId === finding.checker_id;
                return (
                  <li key={finding.checker_id} className="flex items-start gap-1.5 text-2xs text-gray-700">
                    <span className="mt-1">{severityDot(finding.severity)}</span>
                    <span className="min-w-0 flex-1 truncate">{finding.message}</span>
                    <span className="flex shrink-0 items-center gap-2">
                      {'op' === fix.kind && (
                        <button
                          type="button"
                          onClick={() => handleFixClick(finding)}
                          disabled={isFixing}
                          className="inline-flex items-center gap-1 font-semibold text-brand-600 hover:text-brand-700 disabled:opacity-60"
                        >
                          {isFixing && <Loader2 size={10} className="animate-spin" />}
                          {isFixing ? __('Fixing…', 'digispot-ai') : fix.label}
                        </button>
                      )}
                      {'href' === fix.kind && /^https?:\/\//i.test(fix.href || '') ? (
                        <a href={fix.href} className="font-semibold text-brand-600 hover:text-brand-700">
                          {fix.label} →
                        </a>
                      ) : (
                        'href' === fix.kind && (
                          <Link to={fix.href || '/'} className="font-semibold text-brand-600 hover:text-brand-700">
                            {fix.label} →
                          </Link>
                        )
                      )}
                      <button
                        type="button"
                        onClick={() => handleAck(finding.checker_id)}
                        className="text-gray-400 hover:text-gray-700"
                        aria-label={sprintf(_x('Ignore: %s', '%s: message', 'digispot-ai'), finding.message)}
                      >
                        <X size={11} />
                      </button>
                    </span>
                  </li>
                );
              })}
            </ul>
          )}

          {ignoredFindings.length > 0 && (
            <div className="text-2xs">
              <button
                type="button"
                onClick={() => setShowIgnored((v) => !v)}
                className="font-medium text-gray-500 hover:text-gray-800"
                aria-expanded={showIgnored}
              >
                {showIgnored
                  ? __('Hide ignored', 'digispot-ai')
                  : sprintf(_nx('%s ignored check — show', '%s ignored checks — show', ignoredFindings.length, '%s: number of ignored checks', 'digispot-ai'), ignoredFindings.length)}
              </button>
              {showIgnored && (
                <ul className="mt-1.5 space-y-1.5">
                  {ignoredFindings.map((finding) => (
                    <li key={finding.checker_id} className="flex items-start gap-1.5 text-gray-500">
                      <span className="mt-1">{severityDot(finding.severity)}</span>
                      <span className="min-w-0 flex-1 truncate">{finding.message}</span>
                      <button
                        type="button"
                        onClick={() => handleAck(finding.checker_id, true)}
                        className="inline-flex shrink-0 items-center gap-1 font-semibold text-brand-600 hover:text-brand-700"
                        aria-label={sprintf(_x('Restore: %s', '%s: message', 'digispot-ai'), finding.message)}
                      >
                        <Undo2 size={10} />
                        {__('Restore', 'digispot-ai')}
                      </button>
                    </li>
                  ))}
                </ul>
              )}
              <p className="mt-1 text-gray-400">{__('Ignored checks don\'t count toward the score.', 'digispot-ai')}</p>
            </div>
          )}

          <button
            type="button"
            onClick={handleRun}
            disabled={running}
            className="mt-auto inline-flex items-center gap-1 self-start text-2xs font-semibold text-brand-600 hover:text-brand-700 disabled:opacity-60"
          >
            {running ? <Loader2 size={11} className="animate-spin" /> : <RefreshCw size={11} />}
            {running ? __('Checking… this can take up to a minute', 'digispot-ai') : __('Re-check', 'digispot-ai')}
          </button>
        </div>
      )}

      <Dialog open={!!confirmFinding} onOpenChange={(o) => !o && setConfirmFinding(null)}>
        <DialogContent className="max-w-md bg-white">
          <DialogHeader>
            <DialogTitle className="text-base">{__('Make this site visible to search engines?', 'digispot-ai')}</DialogTitle>
            <DialogDescription className="text-sm text-gray-600">
              {__('This turns off "Discourage search engines from indexing this site" in Settings → Reading. Search engines will be able to crawl and index your site again.', 'digispot-ai')}
            </DialogDescription>
          </DialogHeader>
          <DialogFooter className="gap-2">
            <Button variant="outline" size="sm" onClick={() => setConfirmFinding(null)}>
              {__('Cancel', 'digispot-ai')}
            </Button>
            <Button size="sm" onClick={() => confirmFinding && applyFix(confirmFinding)}>
              {__('Make visible', 'digispot-ai')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </DashboardCard>
  );
};

export default SiteHealthCard;
