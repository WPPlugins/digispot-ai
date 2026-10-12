import React, { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Zap, RefreshCw, Settings, Cloud, AlertCircle, Smartphone, Monitor, Info } from 'lucide-react';
import { getPageSpeedSnapshot, type PageSpeedSnapshot } from '../../api/googleApi';
import { __, _x, sprintf } from '@wordpress/i18n';

type Strategy = 'mobile' | 'desktop';

function scoreTone(score: number | null): string {
  if (score === null) return 'text-gray-400';
  if (score >= 90) return 'text-emerald-600';
  if (score >= 50) return 'text-amber-600';
  return 'text-red-600';
}

function scoreRing(score: number | null): string {
  if (score === null) return 'border-gray-200';
  if (score >= 90) return 'border-emerald-500';
  if (score >= 50) return 'border-amber-500';
  return 'border-red-500';
}

function vitalStatus(
  metric: 'lcp' | 'inp' | 'cls' | 'fcp' | 'tbt' | 'si' | 'tti',
  value: number | null
): { label: string; className: string } {
  if (value === null) return { label: '—', className: 'bg-gray-100 text-gray-600' };

  const good = (ok: boolean, mid: boolean) =>
    ok
      ? { label: __('Good', 'digispot-ai'), className: 'bg-emerald-50 text-emerald-700' }
      : mid
        ? { label: __('Needs work', 'digispot-ai'), className: 'bg-amber-50 text-amber-700' }
        : { label: __('Poor', 'digispot-ai'), className: 'bg-red-50 text-red-700' };

  switch (metric) {
    case 'lcp':
      return good(value <= 2.5, value <= 4);
    case 'inp':
      return good(value <= 200, value <= 500);
    case 'cls':
      return good(value <= 0.1, value <= 0.25);
    case 'fcp':
      return good(value <= 1.8, value <= 3);
    case 'tbt':
      return good(value <= 200, value <= 600);
    case 'si':
      return good(value <= 3.4, value <= 5.8);
    case 'tti':
      return good(value <= 3.8, value <= 7.3);
    default:
      return { label: '—', className: 'bg-gray-100 text-gray-600' };
  }
}

function formatVital(
  metric: 'lcp' | 'inp' | 'cls' | 'fcp' | 'tbt' | 'si' | 'tti',
  value: number | null
): string {
  if (value === null) return '—';
  if (metric === 'cls') return value.toFixed(2);
  if (metric === 'inp' || metric === 'tbt') return `${Math.round(value)}ms`;
  return `${value.toFixed(1)}s`;
}

function formatSavings(ms: number | null | undefined): string {
  if (ms == null || ms <= 0) return '';
  if (ms >= 1000) return sprintf(_x('Est. %ss', '%s: ms', 'digispot-ai'), (ms / 1000).toFixed(1));
  return sprintf(_x('Est. %sms', '%s: ms', 'digispot-ai'), Math.round(ms));
}

interface PageSpeedTabProps {
  keyConfigured: boolean;
}

/**
 * Homepage lab dashboard for WordPress.
 * Full CrUX / multi-URL → Digispot AI (#/performance/web-vitals).
 */
const PageSpeedTab: React.FC<PageSpeedTabProps> = ({ keyConfigured }) => {
  const [strategy, setStrategy] = useState<Strategy>('mobile');
  const [snapshot, setSnapshot] = useState<PageSpeedSnapshot | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(
    async (force = false) => {
      if (!keyConfigured) {
        setSnapshot(null);
        return;
      }
      setLoading(true);
      setError(null);
      try {
        const data = await getPageSpeedSnapshot(strategy, force);
        setSnapshot(data);
        if (data.status === 'no_key') {
          setError(data.message || __('PageSpeed API key is not configured.', 'digispot-ai'));
        } else if (data.status !== 'ok') {
          setError(data.message || __('PageSpeed request failed.', 'digispot-ai'));
        }
      } catch (err) {
        setError(err instanceof Error ? err.message : __('Failed to load PageSpeed snapshot.', 'digispot-ai'));
        setSnapshot(null);
      } finally {
        setLoading(false);
      }
    },
    [keyConfigured, strategy]
  );

  useEffect(() => {
    load(false);
  }, [load]);

  if (!keyConfigured) {
    return (
      <div className="space-y-4">
        <div className="border border-gray-200 rounded-lg p-6 text-center">
          <Zap size={48} className="mx-auto text-gray-400 mb-3" />
          <h3 className="text-base font-semibold text-gray-900 mb-2">{__('PageSpeed Insights', 'digispot-ai')}</h3>
          <p className="text-sm text-gray-600 mb-4">
            {__('See homepage performance, Core Web Vitals, and top fixes. Free with a connected Digispot account — or bring your own Google PageSpeed API key.', 'digispot-ai')}
          </p>
          <div className="flex flex-wrap items-center justify-center gap-2">
            <Link
              to="/settings/cloud"
              className="inline-flex items-center px-4 py-2 text-sm font-semibold rounded-lg text-white bg-brand-500 hover:bg-brand-600"
            >
              {__('Connect Digispot (free)', 'digispot-ai')}
            </Link>
            <Link
              to="/settings/pagespeed"
              className="inline-flex items-center px-4 py-2 border border-gray-300 text-sm font-medium rounded-lg text-gray-700 bg-white hover:bg-gray-50"
            >
              <Settings size={16} className="mr-2" />
              {__('Use my own API key', 'digispot-ai')}
            </Link>
          </div>
        </div>
        <CloudUpsell />
      </div>
    );
  }

  const score = snapshot?.performance_score ?? null;
  const opportunities = snapshot?.opportunities ?? [];

  return (
    <div className="space-y-4">
      <div className="bg-white border border-gray-200 rounded-xl p-4 shadow-xs space-y-4">
        <div className="flex flex-wrap items-start justify-between gap-3">
            <div>
              <h3 className="text-sm font-semibold text-gray-900 flex items-center gap-2">
                <Zap size={16} className="text-brand-500" />
                {__('Homepage PageSpeed', 'digispot-ai')}
              </h3>
              <p className="text-2xs text-gray-500 mt-1">
                {__('Lab snapshot for your WordPress homepage. Not a live visitor score.', 'digispot-ai')}
              </p>
              {snapshot?.url && (
                <p className="text-2xs text-gray-400 mt-1 font-mono truncate max-w-md">{snapshot.url}</p>
              )}
            </div>
            <div className="flex items-center gap-2">
              <div className="inline-flex rounded-md border border-gray-200 p-0.5">
                <button
                  type="button"
                  onClick={() => setStrategy('mobile')}
                  className={`inline-flex items-center gap-1 px-2 py-1 text-2xs font-medium rounded ${
                    strategy === 'mobile' ? 'bg-gray-900 text-white' : 'text-gray-600 hover:bg-gray-50'
                  }`}
                >
                  <Smartphone size={12} /> {__('Mobile', 'digispot-ai')}
                </button>
                <button
                  type="button"
                  onClick={() => setStrategy('desktop')}
                  className={`inline-flex items-center gap-1 px-2 py-1 text-2xs font-medium rounded ${
                    strategy === 'desktop' ? 'bg-gray-900 text-white' : 'text-gray-600 hover:bg-gray-50'
                  }`}
                >
                  <Monitor size={12} /> {__('Desktop', 'digispot-ai')}
                </button>
              </div>
              <button
                type="button"
                disabled={loading}
                onClick={() => load(true)}
                className="text-xs py-1.5 px-3 border border-gray-300 text-gray-700 bg-white rounded-lg hover:bg-gray-50 flex items-center disabled:opacity-50 disabled:cursor-not-allowed whitespace-nowrap shadow-xs font-medium"
              >
                <RefreshCw size={12} className={`mr-1.5 ${loading ? 'animate-spin' : ''}`} />
                {loading ? __('Running…', 'digispot-ai') : __('Refresh', 'digispot-ai')}
              </button>
            </div>
          </div>

          <div className="flex items-start gap-2 rounded-md border border-gray-200 bg-gray-50 px-3 py-2">
            <Info size={14} className="text-gray-500 mt-0.5 shrink-0" />
            <p className="text-2xs text-gray-600 leading-relaxed">
              {__('Lab scores naturally move a few points each run (network, CPU, cache). Use Refresh sparingly — results are cached for about an hour. Stable field monitoring is on Digispot AI.', 'digispot-ai')}
            </p>
          </div>

          {error && (
            <div className="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2">
              <AlertCircle size={14} className="text-amber-600 mt-0.5 shrink-0" />
              <p className="text-xs text-amber-800">{error}</p>
            </div>
          )}

          {loading && !snapshot ? (
            <div className="py-10 text-center text-xs text-gray-500">
              <RefreshCw size={20} className="mx-auto mb-2 animate-spin text-brand-500" />
              {__('Analyzing homepage…', 'digispot-ai')}
            </div>
          ) : snapshot ? (
            <div className={loading ? 'opacity-60 transition-opacity pointer-events-none' : ''}>
              <div className="flex flex-wrap items-center gap-5">
                <div
                  className={`w-20 h-20 rounded-full border-4 flex items-center justify-center ${scoreRing(score)}`}
                >
                  <span className={`text-2xl font-bold tabular-nums ${scoreTone(score)}`}>
                    {score === null ? '—' : score}
                  </span>
                </div>
                <div>
                  <p className="text-sm font-semibold text-gray-900">{__('Performance score', 'digispot-ai')}</p>
                  <p className="text-2xs text-gray-500 mt-0.5">
                    {snapshot?.stale != null
                      ? __('Last measurement', 'digispot-ai')
                      : snapshot?.cached ? __('Cached result', 'digispot-ai') : __('Fresh lab run', 'digispot-ai')}
                    {snapshot?.fetched_at
                      ? ` · ${new Date(snapshot.fetched_at).toLocaleString()}`
                      : ''}
                  </p>
                  {snapshot?.stale != null && (
                    <p className="mt-0.5 text-2xs text-amber-700">
                      {__('PageSpeed Insights did not answer just now, so this is the last result. Digispot measures again in the background.', 'digispot-ai')}
                    </p>
                  )}
                </div>
              </div>

              <div>
                <p className="text-2xs font-semibold text-gray-500 uppercase tracking-wide mb-2">
                  {__('Core Web Vitals', 'digispot-ai')}
                </p>
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                  {(
                    [
                      { key: 'lcp' as const, title: 'LCP', hint: __('Largest Contentful Paint', 'digispot-ai') },
                      { key: 'inp' as const, title: 'INP', hint: __('Interaction to Next Paint', 'digispot-ai') },
                      { key: 'cls' as const, title: 'CLS', hint: __('Cumulative Layout Shift', 'digispot-ai') },
                    ] as const
                  ).map((m) => {
                    const value = snapshot?.[m.key] ?? null;
                    const status = vitalStatus(m.key, value);
                    return (
                      <div key={m.key} className="bg-white border border-gray-200 rounded-card shadow-card p-3">
                        <div className="flex items-center justify-between gap-2">
                          <span className="text-2xs font-semibold text-gray-500 uppercase">{m.title}</span>
                          <span className={`text-2xs font-medium px-1.5 py-0.5 rounded ${status.className}`}>
                            {status.label}
                          </span>
                        </div>
                        <p className="text-xl font-semibold text-gray-900 mt-1 tabular-nums">
                          {formatVital(m.key, value)}
                        </p>
                        <p className="text-2xs text-gray-400 mt-0.5">{m.hint}</p>
                      </div>
                    );
                  })}
                </div>
              </div>

              <div>
                <p className="text-2xs font-semibold text-gray-500 uppercase tracking-wide mb-2">
                  {__('Lab load metrics', 'digispot-ai')}
                </p>
                <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                  {(
                    [
                      { key: 'fcp' as const, title: 'FCP' },
                      { key: 'tbt' as const, title: __('TBT', 'digispot-ai') },
                      { key: 'si' as const, title: __('Speed Index', 'digispot-ai') },
                      { key: 'tti' as const, title: __('TTI', 'digispot-ai') },
                    ] as const
                  ).map((m) => {
                    const value = snapshot?.[m.key] ?? null;
                    const status = vitalStatus(m.key, value);
                    return (
                      <div key={m.key} className="bg-white border border-gray-200 rounded-card shadow-card p-3">
                        <div className="flex items-center justify-between gap-1">
                          <span className="text-2xs font-semibold text-gray-500 uppercase">{m.title}</span>
                          <span className={`text-2xs font-medium px-1.5 py-0.5 rounded ${status.className}`}>
                            {status.label}
                          </span>
                        </div>
                        <p className="text-lg font-semibold text-gray-900 mt-1 tabular-nums">
                          {formatVital(m.key, value)}
                        </p>
                      </div>
                    );
                  })}
                </div>
              </div>

              {opportunities.length > 0 && (
                <div>
                  <p className="text-2xs font-semibold text-gray-500 uppercase tracking-wide mb-2">
                    {__('Top opportunities', 'digispot-ai')}
                  </p>
                  <ul className="divide-y divide-gray-100 bg-white border border-gray-200 rounded-card shadow-card">
                    {opportunities.map((op) => (
                      <li key={op.id} className="flex items-start justify-between gap-3 px-3 py-2.5">
                        <div className="min-w-0">
                          <p className="text-xs font-medium text-gray-900">{op.title}</p>
                          {op.display ? (
                            <p className="text-2xs text-gray-500 mt-0.5">{op.display}</p>
                          ) : null}
                        </div>
                        <span className="text-2xs font-semibold text-amber-700 whitespace-nowrap">
                          {formatSavings(op.savings_ms)}
                        </span>
                      </li>
                    ))}
                  </ul>
                </div>
              )}
            </div>
          ) : null}

          <div className="flex justify-end pt-4 border-t border-gray-100">
            <Link to="/settings/pagespeed" className="text-sm font-medium text-brand-600 hover:text-brand-700">
              {__('Manage API Key in Settings', 'digispot-ai')}
            </Link>
          </div>
        </div>

      <CloudUpsell />
    </div>
  );
};

const CloudUpsell: React.FC = () => (
  <div className="bg-white border border-gray-200 rounded-xl p-4 shadow-xs flex flex-col sm:flex-row sm:items-center gap-3 justify-between">
    <div className="flex items-start gap-2.5">
      <Cloud size={18} className="text-brand-500 mt-0.5 shrink-0" />
      <div>
        <p className="text-xs font-semibold text-gray-900">{__('Full Core Web Vitals', 'digispot-ai')}</p>
        <p className="text-2xs text-gray-500 mt-0.5">
          {__('Field (CrUX) data, multi-URL monitoring, and history live on Digispot AI.', 'digispot-ai')}
        </p>
      </div>
    </div>
    <Link
      to="/performance/web-vitals"
      className="inline-flex items-center justify-center rounded-md border border-brand-200 bg-brand-50 px-3 py-1.5 text-xs font-semibold text-brand-700 hover:bg-brand-100 whitespace-nowrap"
    >
      {__('Open Core Web Vitals', 'digispot-ai')}
    </Link>
  </div>
);

export default PageSpeedTab;
