import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { AlertTriangle, RefreshCw, Activity, ArrowRight, ShieldCheck } from 'lucide-react';
import { InfoTooltip } from '../ui/info-tooltip';
import { ScoreGauge } from '../ui/ScoreGauge';
import { Skeleton } from '../ui/skeleton';
import { fetchSiteHealth, type SiteHealth } from '../../api/auditPacksApi';
import type { QueueStats } from '../../api/auditQueueApi';
import type { SeoStats } from '../../api/fetchPages';
import type { SiteScore } from '../../types';
import { __, _n, _x, sprintf } from '@wordpress/i18n';

const GRADE_BANDS: Array<{
  key: keyof Pick<SeoStats, 'excellent' | 'good' | 'needs_improvement' | 'poor' | 'not_analyzed'>;
  label: string;
  short: string;
  to: string;
  bar: string;
  badge: string;
}> = [
  { key: 'excellent', label: __('Excellent (80+)', 'digispot-ai'), short: __('Excellent', 'digispot-ai'), to: '/seo-audit?grade=excellent', bar: 'bg-emerald-500', badge: 'text-emerald-700 bg-emerald-50' },
  { key: 'good', label: __('Good (60-79)', 'digispot-ai'), short: __('Good', 'digispot-ai'), to: '/seo-audit?grade=good', bar: 'bg-blue-500', badge: 'text-blue-700 bg-blue-50' },
  { key: 'needs_improvement', label: __('Needs work (40-59)', 'digispot-ai'), short: __('Needs work', 'digispot-ai'), to: '/seo-audit?grade=needs-improvement', bar: 'bg-amber-500', badge: 'text-amber-700 bg-amber-50' },
  { key: 'poor', label: __('Poor (<40)', 'digispot-ai'), short: __('Poor', 'digispot-ai'), to: '/seo-audit?grade=poor', bar: 'bg-rose-500', badge: 'text-rose-700 bg-rose-50' },
  { key: 'not_analyzed', label: __('Unscored', 'digispot-ai'), short: __('Unscored', 'digispot-ai'), to: '/seo-audit?grade=not-analyzed', bar: 'bg-gray-300', badge: 'text-gray-600 bg-gray-100' },
];

/** Both scores use one gauge size so neither reads as the main one. */
const GAUGE_DIAMETER = 'clamp(72px, 10vh, 112px)';

export default function HealthOverview({
  siteScore,
  seoStats,
  hasScores,
  auditInProgress,
  queueStats,
  cannibalized = null,
}: {
  siteScore: SiteScore | null;
  seoStats: SeoStats | null;
  hasScores: boolean;
  auditInProgress: boolean;
  queueStats: QueueStats | null;
  /** Queries split between own pages (Search Console); null = not connected / unknown. */
  cannibalized?: number | null;
}) {
  const total = seoStats?.total || 0;
  const issues = seoStats?.total_issues ?? siteScore?.issues ?? 0;
  const critical = seoStats?.critical_issues ?? 0;
  const analyzed = seoStats ? seoStats.analyzed : siteScore?.checkedPages ?? 0;

  // Site health has its own gauge here (a separate, site-wide score — the
  // two-engine story stays honest: page score = per-page checks, site
  // health = HTTPS/sitemap/analytics, checked once for the whole site).
  const [siteHealth, setSiteHealth] = useState<SiteHealth | null>(null);
  useEffect(() => {
    let cancelled = false;
    fetchSiteHealth()
      .then((d) => {
        if (!cancelled) setSiteHealth(d);
      })
      .catch(() => {
        /* Silent here — the Dashboard's own Site health card shows the error + retry. */
      });
    return () => {
      cancelled = true;
    };
  }, []);

  return (
    <section className="bg-white rounded-card border border-gray-200 shadow-card transition-all duration-200">
      <div className="grid grid-cols-1 lg:grid-cols-12 rounded-[inherit]">
        {/* Page Health Score Gauge */}
        <div className="lg:col-span-4 px-4 py-3 flex items-center justify-center border-b lg:border-b-0 lg:border-r border-gray-100 bg-gradient-to-br from-gray-50/60 to-white rounded-t-[inherit] lg:rounded-l-[inherit] lg:rounded-tr-none">
          {hasScores && siteScore ? (
            <Link to="/seo-audit" className="group flex items-center gap-4 hover:opacity-95 transition-opacity">
              <div className="relative shrink-0">
                <ScoreGauge score={siteScore.score} size={100} strokeWidth={9} diameter={GAUGE_DIAMETER} />
              </div>
              <div>
                <span className="text-2xs font-bold uppercase tracking-wider text-gray-500 group-hover:text-blue-600 flex items-center gap-1 transition-colors">
                  <Activity size={12} /> {__('Page Score', 'digispot-ai')}
                  <InfoTooltip content={__('The average audit score of your analyzed pages: titles, content, headings, links, images and schema, page by page. Site-wide setup is scored separately in Site Setup.', 'digispot-ai')} className="ml-0.5" />
                </span>
                <p className="text-sm text-gray-600 mt-1 font-medium">
                  {siteScore.score >= 80 ? __('Pages in good shape', 'digispot-ai') : siteScore.score >= 40 ? __('Pages need work', 'digispot-ai') : __('Pages need urgent fixes', 'digispot-ai')}
                </p>
                {analyzed > 0 && (
                  <p className="text-2xs text-gray-400 tabular-nums">
                    {sprintf(_n('Average of %s page', 'Average of %s pages', analyzed, 'digispot-ai'), analyzed.toLocaleString())}
                  </p>
                )}
              </div>
            </Link>
          ) : auditInProgress && queueStats ? (
            (() => {
              // Same arithmetic as the audit page's progress banner: failed pages
              // are finished too, and the total never undercounts what's queued.
              const done = queueStats.completed + queueStats.failed;
              const remaining = queueStats.pending + queueStats.processing;
              const total = Math.max(queueStats.total, done + remaining);
              const percent = total > 0 ? Math.min(100, Math.round((done / total) * 100)) : 0;
              return (
                <div className="w-full px-2 py-1">
                  <div className="flex items-center justify-between mb-2">
                    <div className="flex items-center gap-1.5">
                      <RefreshCw size={14} className="text-brand-600 animate-spin" />
                      <span className="text-xs font-semibold text-gray-900">{__('Analyzing site...', 'digispot-ai')}</span>
                    </div>
                    <span className="text-xs font-bold text-brand-700 tabular-nums">
                      {sprintf(_x('%s%%', '%s: percent complete', 'digispot-ai'), percent)}
                    </span>
                  </div>
                  <div className="w-full bg-gray-100 rounded-full h-2 mb-2 overflow-hidden shadow-inner">
                    <div
                      className="bg-brand-500 h-2 rounded-full transition-all duration-500 ease-out relative"
                      style={{ width: `${Math.max(2, percent)}%` }}
                    >
                      <div className="absolute inset-0 bg-white/20 animate-pulse"></div>
                    </div>
                  </div>
                  <p className="text-2xs text-gray-500 tabular-nums flex justify-between items-center">
                    <span>{sprintf(_x('%1$s of %2$s pages', '%1$s: completed, %2$s: total', 'digispot-ai'), done, total)}</span>
                    <span className="text-gray-400">
                      {sprintf(_x('%s remaining', '%s: number of pages', 'digispot-ai'), remaining)}
                    </span>
                  </p>
                </div>
              );
            })()
          ) : (
            <div className="text-center py-1">
              <p className="text-xs font-semibold text-gray-800 mb-1.5">{__('No Site Score Yet', 'digispot-ai')}</p>
              <Link
                to="/seo-audit"
                className="inline-flex items-center gap-1 text-xs font-semibold px-3 py-1.5 rounded-lg bg-blue-600 text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs shadow-xs transition-all duration-150"
              >
                {__('Run First Audit', 'digispot-ai')} <ArrowRight size={12} />
              </Link>
            </div>
          )}
        </div>

        {/* Site Health Gauge — a separate, site-wide score (own column: the
            two-engine story stays honest, this is never merged into the
            page score gauge above). */}
        <div className="lg:col-span-3 px-4 py-3 flex items-center justify-center border-b lg:border-b-0 lg:border-r border-gray-100">
          {siteHealth === null ? (
            <Skeleton className="rounded-full w-[clamp(72px,10vh,112px)] h-[clamp(72px,10vh,112px)]" />
          ) : siteHealth.status === 'never' ? (
            <Link to="/settings/modules" className="text-center hover:opacity-90 transition-opacity">
              <ShieldCheck size={20} className="mx-auto text-gray-300 mb-1" />
              <p className="text-2xs text-gray-500">{__('Site setup not checked yet', 'digispot-ai')}</p>
            </Link>
          ) : siteHealth.latest?.status === 'no_content' ? (
            <div className="text-center">
              <ShieldCheck size={20} className="mx-auto text-gray-300 mb-1" />
              <p className="text-2xs text-gray-500">{__('No published pages yet', 'digispot-ai')}</p>
            </div>
          ) : (
            // Already on the Dashboard: jump to the Site health card with the findings.
            <button
              type="button"
              onClick={() => document.getElementById('dashboard-site-health')?.scrollIntoView({ behavior: 'smooth', block: 'start' })}
              className="group flex items-center gap-3 text-left hover:opacity-95 transition-opacity"
            >
              <div className="shrink-0">
                <ScoreGauge score={siteHealth.latest?.score ?? 0} size={100} strokeWidth={9} diameter={GAUGE_DIAMETER} />
              </div>
              <div>
                <span className="text-2xs font-bold uppercase tracking-wider text-gray-500 group-hover:text-blue-600 flex items-center gap-1 whitespace-nowrap transition-colors">
                  <ShieldCheck size={12} /> {__('Site Setup', 'digispot-ai')}
                  <InfoTooltip content={__('Checks that apply to the whole site, not to one page: HTTPS and SSL, search engine visibility, sitemap, robots.txt, homepage schema, redirects and broken links, analytics and Search Console. Scored separately from Page Score.', 'digispot-ai')} className="ml-0.5" />
                </span>
                <p className="text-xs text-gray-600 mt-1 font-medium">
                  {(siteHealth.latest?.counts.critical ?? 0) > 0
                    ? sprintf(_x('%s critical', '%s: critical', 'digispot-ai'), siteHealth.latest?.counts.critical)
                    : (siteHealth.latest?.counts.warning ?? 0) > 0
                      ? sprintf(_x('%s warning', '%s: warning', 'digispot-ai'), siteHealth.latest?.counts.warning)
                      : __('All clear', 'digispot-ai')}
                </p>
              </div>
            </button>
          )}
        </div>

        {/* Grade Distribution Bar */}
        <div className="lg:col-span-5 px-4 py-3 flex flex-col justify-center">
          <div className="flex flex-wrap items-center justify-between gap-x-2 gap-y-1 mb-2">
            <span className="text-2xs font-bold uppercase tracking-wider text-gray-500 flex items-center gap-1 whitespace-nowrap">
              {__('Pages by Grade', 'digispot-ai')}
              <InfoTooltip content={__('How many pages fall in each Page Score band. A page can be Excellent and still have a few small issues.', 'digispot-ai')} />
            </span>
            {issues > 0 && (
              <span className="flex items-center gap-2 shrink-0">
                {critical > 0 && (
                  <Link
                    to="/ai-seo?severity=critical&ai_filter=0"
                    title={__('Page issues that hurt rankings the most, such as a page blocked from Google. Fix these first.', 'digispot-ai')}
                    className="inline-flex items-center gap-1 rounded-md border border-rose-200 bg-rose-50 px-1.5 py-0.5 text-2xs font-semibold text-rose-700 hover:bg-rose-100"
                  >
                    <AlertTriangle size={11} />
                    {sprintf(_n('%s critical', '%s critical', critical, 'digispot-ai'), critical)}
                  </Link>
                )}
                <Link to="/ai-seo?ai_filter=0" className="text-2xs font-semibold text-blue-600 hover:text-blue-800 hover:underline">
                  {sprintf(_x('Fix %s Open Issues →', '%s: issues', 'digispot-ai'), issues)}
                </Link>
              </span>
            )}
          </div>
          {!seoStats ? (
            <Skeleton className="h-6 w-full rounded-md" />
          ) : (
            <div className="flex h-2.5 rounded-full overflow-hidden bg-gray-100 shadow-inner">
              {GRADE_BANDS.map((band) => {
                const count = seoStats[band.key];
                const pct = total > 0 ? (count / total) * 100 : 0;
                if (pct <= 0) return null;
                return (
                  <Link
                    key={band.key}
                    to={band.to}
                    title={sprintf(_x('%1$s: %2$s pages (%3$s%%)', '%1$s: label, %2$s: count, %3$s: pct', 'digispot-ai'), band.label, count, Math.round(pct))}
                    className={`${band.bar} hover:opacity-85 transition-opacity`}
                    style={{ width: `${pct}%` }}
                  />
                );
              })}
            </div>
          )}
          {seoStats && (
            <div className="flex flex-wrap gap-x-3 gap-y-1 mt-2">
              {GRADE_BANDS.filter((band) => band.key !== 'not_analyzed' || seoStats.not_analyzed > 0).map((band) => (
                <Link
                  key={band.key}
                  to={band.to}
                  className="text-2xs text-gray-600 hover:text-gray-900 transition-colors inline-flex items-center"
                >
                  <span className={`inline-block w-2 h-2 rounded-full mr-1.5 ${band.bar}`} />
                  <span>{band.short}: <strong>{seoStats[band.key]}</strong></span>
                </Link>
              ))}
            </div>
          )}
          {cannibalized !== null && cannibalized > 0 && (
            <Link
              to="/performance"
              title={__('Pages competing for the exact same keywords, which confuses search engines and splits your ranking power.', 'digispot-ai')}
              className="mt-1.5 inline-flex items-center gap-1 self-start text-2xs font-medium text-amber-700 hover:text-amber-900 hover:underline"
            >
              {sprintf(_n('%s search split between your own pages →', '%s searches split between your own pages →', cannibalized, 'digispot-ai'), cannibalized)}
            </Link>
          )}
        </div>

      </div>
    </section>
  );
}
