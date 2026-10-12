import { useEffect, useState } from 'react';
import {
  clearBotLogs,
  createRedirectFrom404,
  delete404Log,
  get404Logs,
  get404Stats,
  type Monitor404Entry,
  type Monitor404Stats,
} from '../../api/monitor404Api';
import {
  Loader2,
  Trash2,
  ArrowRight,
  CheckCircle2,
  Bot,
  FileQuestion,
  Info,
  ShieldCheck,
} from 'lucide-react';
import AppNotice from '../ui/app-notice';
import { __, _x, sprintf } from '@wordpress/i18n';
import { interpolate } from '../../lib/i18n';

interface Monitor404PanelProps {
  onRedirectCreated?: () => void;
}

export function Monitor404Panel({ onRedirectCreated }: Monitor404PanelProps) {
  const [stats, setStats] = useState<Monitor404Stats | null>(null);
  const [items, setItems] = useState<Monitor404Entry[]>([]);
  const [total, setTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [filter, setFilter] = useState<'needs_review' | 'bots' | 'all'>('needs_review');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [success, setSuccess] = useState<string | null>(null);
  const [redirectDraft, setRedirectDraft] = useState<Record<number, string>>({});
  const [busyId, setBusyId] = useState<number | null>(null);
  const [clearingBots, setClearingBots] = useState(false);

  const perPage = 25;

  const load = async () => {
    try {
      setLoading(true);
      setError(null);
      const [statsRes, listRes] = await Promise.all([
        get404Stats(),
        get404Logs(page, perPage, false, filter),
      ]);
      setStats(statsRes);
      setItems(listRes.items || []);
      setTotal(listRes.total || 0);
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Failed to load 404 logs', 'digispot-ai'));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    load();
  }, [page, filter]);

  const handleFilterChange = (newFilter: 'needs_review' | 'bots' | 'all') => {
    setFilter(newFilter);
    setPage(1);
  };

  const handleDelete = async (id: number) => {
    setBusyId(id);
    try {
      await delete404Log(id);
      setSuccess(__('404 log entry dismissed.', 'digispot-ai'));
      await load();
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Delete failed', 'digispot-ai'));
    } finally {
      setBusyId(null);
    }
  };

  const handleClearBots = async () => {
    if (!window.confirm(__('Dismiss all automated bot scanner and protocol probe logs? Genuine content 404s will remain intact.', 'digispot-ai'))) {
      return;
    }
    setClearingBots(true);
    try {
      const res = await clearBotLogs();
      setSuccess(sprintf(_x('Dismissed %s automated scanner records. Clean 404 status preserved.', '%s: deleted', 'digispot-ai'), res.deleted));
      await load();
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Failed to clear bot logs', 'digispot-ai'));
    } finally {
      setClearingBots(false);
    }
  };

  const handleRedirect = async (id: number, source: string) => {
    const newUrl = (redirectDraft[id] || '').trim();
    if (!newUrl) {
      setError(__('Please enter a destination URL before creating a redirect.', 'digispot-ai'));
      return;
    }
    setBusyId(id);
    try {
      await createRedirectFrom404(id, newUrl, 301);
      setSuccess(sprintf(_x('Created 301 redirect from %1$s to %2$s', '%1$s: source, %2$s: new url', 'digispot-ai'), source, newUrl));
      if (onRedirectCreated) {
        onRedirectCreated();
      }
      await load();
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Could not create redirect', 'digispot-ai'));
    } finally {
      setBusyId(null);
    }
  };

  const getBadgeStyle = (category: string) => {
    switch (category) {
      case 'content':
        return 'bg-amber-50 text-amber-700 border-amber-200/80';
      case 'protocol':
        return 'bg-brand-50 text-brand-700 border-brand-200';
      case 'bot_probe':
      default:
        return 'bg-gray-100 text-gray-700 border-gray-200';
    }
  };

  return (
    <div className="space-y-4">
      {/* Educational SEO Best Practice Callout */}
      <div className="bg-brand-50/70 border border-brand-200 rounded-xl p-3.5 flex items-start gap-3 shadow-2xs">
        <Info className="w-5 h-5 text-brand-600 shrink-0 mt-0.5" />
        <div className="text-xs text-brand-900 leading-relaxed">
          {interpolate(__('<span>Google SEO Best Practice:</span> Returning a 404 status is the correct, standard behavior for bot scanners and non-existent files. Blanket-redirecting bot noise to your homepage triggers Google <strong>Soft 404</strong> penalties. Only create 301 redirects for genuine pages that have moved or have external backlinks.', 'digispot-ai'), { span: (c) => <span className="font-semibold">{c}</span>, strong: (c) => <strong className="font-semibold">{c}</strong> })}
        </div>
      </div>

      {/* Stat Cards */}
      {stats && (
        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3.5">
          <div
            onClick={() => handleFilterChange('needs_review')}
            className={`border rounded-xl p-4 shadow-2xs flex items-center gap-3.5 cursor-pointer transition-all ${
              filter === 'needs_review'
                ? 'bg-amber-50/40 border-amber-300 ring-2 ring-amber-400/20'
                : 'bg-white border-gray-200/90 hover:border-gray-300'
            }`}
          >
            <div className="w-10 h-10 rounded-lg bg-amber-50 text-amber-600 flex items-center justify-center shrink-0">
              <FileQuestion size={18} />
            </div>
            <div className="min-w-0">
              <p className="text-xs text-gray-500 font-medium">{__('Needs Review (Content)', 'digispot-ai')}</p>
              <p className="text-xl font-bold text-amber-700 mt-0.5">
                {stats.needs_review.toLocaleString()}
                <span className="text-xs font-normal text-gray-500 ml-1.5">{__('actionable', 'digispot-ai')}</span>
              </p>
            </div>
          </div>

          <div
            onClick={() => handleFilterChange('bots')}
            className={`border rounded-xl p-4 shadow-2xs flex items-center gap-3.5 cursor-pointer transition-all ${
              filter === 'bots'
                ? 'bg-gray-50 border-gray-300 ring-2 ring-gray-400/20'
                : 'bg-white border-gray-200/90 hover:border-gray-300'
            }`}
          >
            <div className="w-10 h-10 rounded-lg bg-gray-100 text-gray-600 flex items-center justify-center shrink-0">
              <Bot size={18} />
            </div>
            <div className="min-w-0">
              <p className="text-xs text-gray-500 font-medium">{__('Bot Scanners & Probes', 'digispot-ai')}</p>
              <p className="text-xl font-bold text-gray-800 mt-0.5">
                {stats.bot_probes.toLocaleString()}
                <span className="text-xs font-normal text-gray-500 ml-1.5">{__('keep 404', 'digispot-ai')}</span>
              </p>
            </div>
          </div>

          <div className="bg-white border border-gray-200/90 rounded-xl p-4 shadow-2xs flex items-center gap-3.5">
            <div className="w-10 h-10 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0">
              <CheckCircle2 size={18} />
            </div>
            <div className="min-w-0">
              <p className="text-xs text-gray-500 font-medium">{__('Resolved via 301 Redirect', 'digispot-ai')}</p>
              <p className="text-xl font-bold text-emerald-700 mt-0.5">
                {stats.redirected.toLocaleString()}
                <span className="text-xs font-normal text-gray-500 ml-1.5">{__('active', 'digispot-ai')}</span>
              </p>
            </div>
          </div>
        </div>
      )}

      {error && (
        <AppNotice variant="error" message={error} onDismiss={() => setError(null)} />
      )}

      {success && (
        <AppNotice variant="success" message={success} onDismiss={() => setSuccess(null)} />
      )}

      {/* Filter Tabs & Bulk Actions */}
      <div className="flex flex-wrap items-center justify-between gap-2.5 pt-1">
        <div className="flex items-center gap-1.5 p-1 bg-gray-100/90 rounded-xl border border-gray-200/80 shadow-2xs">
          <button
            type="button"
            onClick={() => handleFilterChange('needs_review')}
            className={`inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg transition-all cursor-pointer ${
              filter === 'needs_review'
                ? 'bg-white text-gray-900 shadow-xs'
                : 'text-gray-600 hover:text-gray-900'
            }`}
          >
            <FileQuestion size={13} className="text-amber-600" />
            <span>{__('Needs Review', 'digispot-ai')}</span>
            {stats && (
              <span className={`px-1.5 py-0.2 rounded-full text-3xs font-bold ${
                stats.needs_review > 0 ? 'bg-amber-100 text-amber-700' : 'bg-gray-200 text-gray-600'
              }`}>
                {stats.needs_review}
              </span>
            )}
          </button>

          <button
            type="button"
            onClick={() => handleFilterChange('bots')}
            className={`inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg transition-all cursor-pointer ${
              filter === 'bots'
                ? 'bg-white text-gray-900 shadow-xs'
                : 'text-gray-600 hover:text-gray-900'
            }`}
          >
            <Bot size={13} className="text-gray-500" />
            <span>{__('Bot Scanners & Probes', 'digispot-ai')}</span>
            {stats && (
              <span className="px-1.5 py-0.2 rounded-full text-3xs font-semibold bg-gray-200 text-gray-700">
                {stats.bot_probes}
              </span>
            )}
          </button>

          <button
            type="button"
            onClick={() => handleFilterChange('all')}
            className={`inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg transition-all cursor-pointer ${
              filter === 'all'
                ? 'bg-white text-gray-900 shadow-xs'
                : 'text-gray-600 hover:text-gray-900'
            }`}
          >
            <span>{__('All 404s', 'digispot-ai')}</span>
            {stats && (
              <span className="px-1.5 py-0.2 rounded-full text-3xs font-semibold bg-gray-200 text-gray-700">
                {stats.total_urls}
              </span>
            )}
          </button>
        </div>

        {stats && stats.bot_probes > 0 && (
          <button
            type="button"
            disabled={clearingBots}
            onClick={handleClearBots}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium text-gray-700 bg-white hover:bg-gray-50 border border-gray-200/90 rounded-lg shadow-2xs transition-colors cursor-pointer disabled:opacity-60"
            title={__('Dismiss all bot scanner and protocol probe logs', 'digispot-ai')}
          >
            {clearingBots ? <Loader2 size={13} className="animate-spin text-gray-500" /> : <Trash2 size={13} className="text-gray-400" />}
            <span>{sprintf(_x('Dismiss All Bot Scans (%s)', '%s: bot probes', 'digispot-ai'), stats.bot_probes)}</span>
          </button>
        )}
      </div>

      {loading && !items.length ? (
        <div className="bg-white rounded-xl border border-gray-200/90 py-16 text-center shadow-2xs">
          <Loader2 className="mx-auto mb-3 h-7 w-7 animate-spin text-brand-600" />
          <h3 className="text-sm font-semibold text-gray-900">{__('Loading 404 monitor data…', 'digispot-ai')}</h3>
          <p className="text-xs text-gray-500 mt-1">{__('Filtering inbound traffic according to SEO best practices', 'digispot-ai')}</p>
        </div>
      ) : items.length === 0 ? (
        <div className="bg-white border border-gray-200/90 rounded-xl p-12 text-center shadow-2xs">
          <div className="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center mx-auto mb-3">
            <CheckCircle2 size={20} />
          </div>
          <h3 className="text-sm font-semibold text-gray-900">
            {filter === 'needs_review'
              ? __('No content URLs need review', 'digispot-ai')
              : filter === 'bots'
              ? __('No bot scanner records logged', 'digispot-ai')
              : __('No unresolved 404 URLs', 'digispot-ai')}
          </h3>
          <p className="text-xs text-gray-500 mt-1 max-w-sm mx-auto">
            {filter === 'needs_review'
              ? __('All real website pages and backlinks are resolving cleanly. Any new content 404s will appear here.', 'digispot-ai')
              : __('Your site traffic is clean. New 404 events will be captured automatically.', 'digispot-ai')}
          </p>
        </div>
      ) : (
        <div className="bg-white border border-gray-200/90 rounded-xl shadow-2xs overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-left border-collapse text-xs">
              <thead>
                <tr className="bg-gray-50/80 border-b border-gray-200 text-3xs font-semibold text-gray-500 uppercase tracking-wider">
                  <th className="px-4 py-3">{__('Missing 404 URL', 'digispot-ai')}</th>
                  <th className="px-4 py-3 w-28">{__('Type', 'digispot-ai')}</th>
                  <th className="px-4 py-3 w-20">{__('Hits', 'digispot-ai')}</th>
                  <th className="px-4 py-3 w-36">{__('Last Seen', 'digispot-ai')}</th>
                  <th className="px-4 py-3">{__('Recommended Action', 'digispot-ai')}</th>
                  <th className="px-4 py-3 w-24 text-right">{__('Dismiss', 'digispot-ai')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-100">
                {items.map((row) => (
                  <tr key={row.id} className="hover:bg-gray-50/80 transition-colors">
                    <td className="px-4 py-3 font-mono text-xs text-gray-800 max-w-xs truncate" title={row.url}>
                      <span className="font-semibold">{row.url}</span>
                    </td>
                    <td className="px-4 py-3 whitespace-nowrap">
                      <span
                        className={`inline-flex items-center px-2 py-0.5 rounded-full text-3xs font-medium border ${getBadgeStyle(
                          row.category
                        )}`}
                      >
                        {row.badge_label || (row.is_bot ? __('Bot Scan', 'digispot-ai') : __('Content URL', 'digispot-ai'))}
                      </span>
                    </td>
                    <td className="px-4 py-3 text-gray-700 font-mono">
                      <span className="font-semibold text-gray-900">{row.hits}</span>
                    </td>
                    <td className="px-4 py-3 text-2xs text-gray-500 whitespace-nowrap">
                      {new Date(row.last_seen).toLocaleString([], { dateStyle: 'short', timeStyle: 'short' })}
                    </td>
                    <td className="px-4 py-2.5">
                      {row.is_bot ? (
                        <div className="flex items-center gap-2 text-xs text-gray-500">
                          <span className="inline-flex items-center gap-1 text-2xs font-medium text-gray-600 bg-gray-50 border border-gray-200 px-2 py-1 rounded-md">
                            <ShieldCheck size={12} className="text-gray-500" />
                            {__('Safe to keep 404 (Do not redirect)', 'digispot-ai')}
                          </span>
                        </div>
                      ) : (
                        <div className="flex items-center gap-1.5 max-w-md">
                          <input
                            type="text"
                            placeholder="/new-page-path or https://..."
                            value={redirectDraft[row.id] || ''}
                            onChange={(e) =>
                              setRedirectDraft((d) => ({ ...d, [row.id]: e.target.value }))
                            }
                            className="flex-1 h-8 px-2.5 text-xs border border-gray-300 rounded-lg bg-white focus:outline-hidden focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500"
                          />
                          <button
                            type="button"
                            disabled={busyId === row.id}
                            onClick={() => handleRedirect(row.id, row.url)}
                            className="inline-flex items-center gap-1 h-8 px-3 text-xs font-semibold text-white bg-brand-500 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs rounded-lg transition-all duration-150 shrink-0 disabled:opacity-60 cursor-pointer shadow-2xs"
                            title={__('Create 301 redirect', 'digispot-ai')}
                          >
                            <ArrowRight size={12} />
                            <span>{__('Fix 404', 'digispot-ai')}</span>
                          </button>
                        </div>
                      )}
                    </td>
                    <td className="px-4 py-3 text-right whitespace-nowrap">
                      <button
                        type="button"
                        disabled={busyId === row.id}
                        onClick={() => handleDelete(row.id)}
                        className="p-1.5 text-gray-400 hover:text-rose-600 hover:bg-rose-50 rounded-lg transition-colors cursor-pointer"
                        title={__('Dismiss 404 log', 'digispot-ai')}
                      >
                        <Trash2 size={14} />
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {total > perPage && (
        <div className="flex justify-between items-center text-xs text-gray-600 pt-2">
          <span>
            {sprintf(_x('Showing %1$s to %2$s of %3$s items', '%1$s: page, %2$s: min, %3$s: total', 'digispot-ai'), (page - 1) * perPage + 1, Math.min(page * perPage, total), total)}
          </span>
          <div className="flex gap-2">
            <button
              type="button"
              disabled={page <= 1}
              onClick={() => setPage((p) => p - 1)}
              className="px-3 py-1.5 border border-gray-300 rounded-lg bg-white hover:bg-gray-50 disabled:opacity-40 font-medium cursor-pointer shadow-2xs"
            >
              {__('Previous', 'digispot-ai')}
            </button>
            <button
              type="button"
              disabled={page * perPage >= total}
              onClick={() => setPage((p) => p + 1)}
              className="px-3 py-1.5 border border-gray-300 rounded-lg bg-white hover:bg-gray-50 disabled:opacity-40 font-medium cursor-pointer shadow-2xs"
            >
              {__('Next', 'digispot-ai')}
            </button>
          </div>
        </div>
      )}
    </div>
  );
}
