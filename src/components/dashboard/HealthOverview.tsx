import React from 'react';
import { Link } from 'react-router-dom';
import { AlertTriangle, CheckCircle, RefreshCw, Activity, ArrowRight, ShieldCheck } from 'lucide-react';
import { ScoreGauge } from '../ui/ScoreGauge';
import { Skeleton } from '../ui/skeleton';
import type { QueueStats } from '../../api/auditQueueApi';
import type { SeoStats } from '../../api/fetchPages';
import type { SiteScore } from '../../types';

const GRADE_BANDS: Array<{
  key: keyof Pick<SeoStats, 'excellent' | 'good' | 'needs_improvement' | 'poor' | 'not_analyzed'>;
  label: string;
  to: string;
  bar: string;
  badge: string;
}> = [
  { key: 'excellent', label: 'Excellent (80+)', to: '/content?grade=excellent', bar: 'bg-emerald-500', badge: 'text-emerald-700 bg-emerald-50' },
  { key: 'good', label: 'Good (60-79)', to: '/content?grade=good', bar: 'bg-blue-500', badge: 'text-blue-700 bg-blue-50' },
  { key: 'needs_improvement', label: 'Needs Work', to: '/content?grade=needs-improvement', bar: 'bg-amber-500', badge: 'text-amber-700 bg-amber-50' },
  { key: 'poor', label: 'Poor (<40)', to: '/content?grade=poor', bar: 'bg-rose-500', badge: 'text-rose-700 bg-rose-50' },
  { key: 'not_analyzed', label: 'Unscored', to: '/content?grade=not-analyzed', bar: 'bg-gray-300', badge: 'text-gray-600 bg-gray-100' },
];

export default function HealthOverview({
  siteScore,
  seoStats,
  hasScores,
  auditInProgress,
  queueStats,
}: {
  siteScore: SiteScore | null;
  seoStats: SeoStats | null;
  hasScores: boolean;
  auditInProgress: boolean;
  queueStats: QueueStats | null;
}) {
  const total = seoStats?.total || 0;
  const issues = seoStats?.total_issues ?? siteScore?.issues ?? 0;
  const critical = seoStats?.critical_issues ?? 0;

  return (
    <section className="bg-white rounded-xl border border-gray-200/90 shadow-xs overflow-hidden transition-all duration-200">
      <div className="grid grid-cols-1 lg:grid-cols-12">
        {/* Health Score Gauge */}
        <div className="lg:col-span-3 px-4 py-3 flex items-center justify-center border-b lg:border-b-0 lg:border-r border-gray-100 bg-gradient-to-br from-gray-50/60 to-white">
          {hasScores && siteScore ? (
            <Link to="/seo-audit" className="group flex items-center gap-3 hover:opacity-95 transition-opacity">
              <div className="relative">
                <ScoreGauge score={siteScore.score} size={58} strokeWidth={6} />
              </div>
              <div>
                <span className="text-2xs font-bold uppercase tracking-wider text-gray-500 group-hover:text-blue-600 flex items-center gap-1 transition-colors">
                  <Activity size={12} /> Health Score
                </span>
                <p className="text-xs text-gray-600 mt-0.5 font-medium">
                  {siteScore.score >= 80 ? 'Site in good health' : siteScore.score >= 60 ? 'Optimization needed' : 'Critical fixes required'}
                </p>
              </div>
            </Link>
          ) : auditInProgress && queueStats ? (
            <div className="text-center py-2">
              <RefreshCw size={20} className="mx-auto text-blue-600 animate-spin mb-1.5" />
              <p className="text-xs font-semibold text-gray-800">Analyzing site...</p>
              <p className="text-2xs text-gray-500 tabular-nums">
                {queueStats.completed} of {queueStats.total || '—'} pages
              </p>
            </div>
          ) : (
            <div className="text-center py-1">
              <p className="text-xs font-semibold text-gray-800 mb-1.5">No Site Score Yet</p>
              <Link
                to="/seo-audit"
                className="inline-flex items-center gap-1 text-xs font-semibold px-3 py-1.5 rounded-lg bg-blue-600 text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs shadow-xs transition-all duration-150"
              >
                Run First Audit <ArrowRight size={12} />
              </Link>
            </div>
          )}
        </div>

        {/* Grade Distribution Bar */}
        <div className="lg:col-span-5 px-4 py-3 border-b lg:border-b-0 lg:border-r border-gray-100 flex flex-col justify-center">
          <div className="flex items-center justify-between mb-2">
            <span className="text-2xs font-bold uppercase tracking-wider text-gray-500">
              Page Quality Distribution
            </span>
            {issues > 0 && (
              <Link to="/ai-seo" className="text-2xs font-semibold text-blue-600 hover:text-blue-800 hover:underline">
                Fix {issues} Open Issues →
              </Link>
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
                    title={`${band.label}: ${count} pages (${Math.round(pct)}%)`}
                    className={`${band.bar} hover:opacity-85 transition-opacity`}
                    style={{ width: `${pct}%` }}
                  />
                );
              })}
            </div>
          )}
          {seoStats && (
            <div className="flex flex-wrap gap-x-3 gap-y-1 mt-2">
              {GRADE_BANDS.map((band) => (
                <Link
                  key={band.key}
                  to={band.to}
                  className="text-2xs text-gray-600 hover:text-gray-900 transition-colors inline-flex items-center"
                >
                  <span className={`inline-block w-2 h-2 rounded-full mr-1.5 ${band.bar}`} />
                  <span>{band.label.split(' ')[0]}: <strong>{seoStats[band.key]}</strong></span>
                </Link>
              ))}
            </div>
          )}
        </div>

        {/* Quick Stat Chips */}
        <div className="lg:col-span-4 px-3.5 py-3 grid grid-cols-3 gap-2 content-center bg-gray-50/40">
          <StatChip
            label="Analyzed"
            value={seoStats ? seoStats.analyzed : siteScore?.checkedPages ?? 0}
            to="/content"
            icon={<ShieldCheck size={11} className="text-blue-600" />}
          />
          <StatChip
            label="Issues"
            value={issues}
            to="/ai-seo"
            tone={issues > 0 ? 'amber' : 'green'}
          />
          <StatChip
            label="Critical"
            value={critical}
            to="/ai-seo"
            tone={critical > 0 ? 'red' : 'green'}
            icon={critical > 0 ? <AlertTriangle size={11} /> : <CheckCircle size={11} />}
          />
        </div>
      </div>
    </section>
  );
}

function StatChip({
  label,
  value,
  to,
  tone = 'gray',
  icon,
}: {
  label: string;
  value: number | string;
  to: string;
  tone?: 'gray' | 'amber' | 'red' | 'green';
  icon?: React.ReactNode;
}) {
  const tones = {
    gray: 'bg-white border-gray-200 text-gray-800 hover:border-gray-300',
    amber: 'bg-amber-50/80 border-amber-200/80 text-amber-900 hover:bg-amber-50',
    red: 'bg-rose-50/80 border-rose-200/80 text-rose-900 hover:bg-rose-50',
    green: 'bg-emerald-50/80 border-emerald-200/80 text-emerald-900 hover:bg-emerald-50',
  };
  return (
    <Link
      to={to}
      className={`rounded-xl px-2.5 py-2 border shadow-2xs hover:shadow-xs transition-all duration-150 flex flex-col justify-between ${tones[tone]}`}
    >
      <p className="text-2xs font-medium text-gray-500 flex items-center gap-1">
        {icon}
        <span className="truncate">{label}</span>
      </p>
      <p className="text-base font-bold tabular-nums leading-tight mt-0.5">{value}</p>
    </Link>
  );
}
