import React, { useState, useEffect, useCallback } from 'react';
import AppNotice, { type AppNoticeData } from './ui/app-notice';
import { AppSelect } from './ui/app-select';
import { CheckCircle, XCircle, Clock, RefreshCw, ChevronLeft, ChevronRight, AlertTriangle } from 'lucide-react';
import * as googleApi from '../api/googleApi';
import { toUserDataLoadMessage, getSyncHistory } from '../api/googleApi';
import { __, _x, sprintf } from '@wordpress/i18n';

interface SyncJob {
  id: number;
  service: string;
  window: string;
  status: 'completed' | 'failed' | 'running' | 'pending';
  pages_synced: number;
  error: string | null;
  started_at: string;
  completed_at: string | null;
  duration: number;
}

interface SyncHistoryResponse {
  items: SyncJob[];
  total: number;
  page: number;
  per_page: number;
  total_pages: number;
}

const SyncHistory: React.FC = () => {
  const [history, setHistory] = useState<SyncHistoryResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [currentPage, setCurrentPage] = useState(1);
  const [serviceFilter, setServiceFilter] = useState<string>('');
  const [clearing, setClearing] = useState(false);
  const [notice, setNotice] = useState<AppNoticeData | null>(null);

  const perPage = 10;

  const loadHistory = useCallback(async () => {
    setLoading(true);
    setLoadError(null);
    try {
      const data = await getSyncHistory<SyncHistoryResponse>({ page: currentPage, per_page: perPage, service: serviceFilter || undefined });
      setHistory(data);
    } catch (error) {
      console.error('Failed to load sync history:', error);
      setHistory(null);
      setLoadError(toUserDataLoadMessage(error));
    } finally {
      setLoading(false);
    }
  }, [currentPage, serviceFilter]);

  useEffect(() => {
    loadHistory();
  }, [loadHistory]);

  const getServiceName = (service: string): string => {
    const names: Record<string, string> = {
      gsc: __('Search Console', 'digispot-ai'),
      ga4: 'Analytics',
      gbp: __('Business Profile', 'digispot-ai'),
      full: __('All Services', 'digispot-ai'),
    };
    return names[service] || service;
  };

  const getServiceColor = (service: string): string => {
    const colors: Record<string, string> = {
      gsc: 'bg-blue-100 text-blue-800',
      ga4: 'bg-orange-100 text-orange-800',
      gbp: 'bg-green-100 text-green-800',
      full: 'bg-purple-100 text-purple-800',
    };
    return colors[service] || 'bg-gray-100 text-gray-800';
  };

  const getStatusIcon = (status: string) => {
    switch (status) {
      case 'completed':
        return <CheckCircle size={16} className="text-green-600" />;
      case 'failed':
        return <XCircle size={16} className="text-red-600" />;
      case 'running':
        return <RefreshCw size={16} className="text-blue-600 animate-spin" />;
      default:
        return <Clock size={16} className="text-gray-600" />;
    }
  };

  const formatDuration = (seconds: number): string => {
    if (seconds < 60) return `${seconds}s`;
    const minutes = Math.floor(seconds / 60);
    const remainingSeconds = seconds % 60;
    return sprintf(_x('%1$sm %2$ss', '%1$s: minutes, %2$s: remaining seconds', 'digispot-ai'), minutes, remainingSeconds);
  };

  const formatDate = (dateString: string): string => {
    const date = new Date(dateString);
    const now = new Date();
    const diffMs = now.getTime() - date.getTime();
    const diffMins = Math.floor(diffMs / 60000);
    const diffHours = Math.floor(diffMins / 60);
    const diffDays = Math.floor(diffHours / 24);

    if (diffMins < 1) return __('Just now', 'digispot-ai');
    if (diffMins < 60) return sprintf(_x('%sm ago', '%s: diff mins', 'digispot-ai'), diffMins);
    if (diffHours < 24) return sprintf(_x('%sh ago', '%s: diff hours', 'digispot-ai'), diffHours);
    if (diffDays < 7) return sprintf(_x('%sd ago', '%s: diff days', 'digispot-ai'), diffDays);

    return date.toLocaleDateString('en-US', {
      month: 'short',
      day: 'numeric',
      hour: 'numeric',
      minute: '2-digit',
    });
  };

  const handleClearStuckJobs = async () => {
    if (!confirm(__('Clear all sync jobs that have been running for more than 5 minutes?', 'digispot-ai'))) {
      return;
    }

    setClearing(true);
    try {
      const result = await googleApi.clearStuckSyncJobs();

      if (result.cleared_count > 0) {
        setNotice({ variant: 'success', message: sprintf(_x('Successfully cleared %s stuck job(s)', '%s: cleared count', 'digispot-ai'), result.cleared_count) });
        loadHistory();
      } else {
        setNotice({ variant: 'info', message: __('No stuck jobs found', 'digispot-ai') });
      }
    } catch (error) {
      console.error('Failed to clear stuck jobs:', error);
      setNotice({ variant: 'error', message: toUserDataLoadMessage(error) });
    } finally {
      setClearing(false);
    }
  };

  const hasStuckJobs = history?.items.some(job =>
    job.status === 'running' && job.duration > 300
  );

  return (
    <div className="bg-white rounded-card border border-gray-200 shadow-card hover:shadow-md transition-all duration-200">
      <div className="p-4 border-b border-gray-200">
        {notice && (
          <div className="mb-3">
            <AppNotice {...notice} onDismiss={() => setNotice(null)} />
          </div>
        )}
        <div className="flex items-center justify-between">
          <h2 className="text-base font-semibold text-gray-900">{__('Sync History', 'digispot-ai')}</h2>
          <div className="flex items-center gap-2">
            <AppSelect
              value={serviceFilter}
              onChange={(v) => {
                setServiceFilter(v);
                setCurrentPage(1);
              }}
              size="sm"
              className="w-auto min-w-[9rem]"
              aria-label={__('Filter by service', 'digispot-ai')}
              options={[
                { value: '', label: __('All Services', 'digispot-ai') },
                { value: 'gsc', label: __('Search Console', 'digispot-ai') },
                { value: 'ga4', label: __('Analytics', 'digispot-ai') },
                { value: 'gbp', label: __('Business Profile', 'digispot-ai') },
                { value: 'full', label: __('All Services', 'digispot-ai') },
              ]}
            />
            {hasStuckJobs && (
              <button
                type="button"
                onClick={handleClearStuckJobs}
                disabled={clearing}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium text-white bg-red-600 hover:bg-red-700 rounded disabled:opacity-50 disabled:cursor-not-allowed"
                title={__('Clear jobs running > 5 minutes', 'digispot-ai')}
              >
                <AlertTriangle size={14} />
                {clearing ? __('Clearing...', 'digispot-ai') : __('Clear Stuck Jobs', 'digispot-ai')}
              </button>
            )}
            <button
              type="button"
              onClick={() => loadHistory()}
              className="p-1.5 text-gray-600 hover:text-gray-900 hover:bg-gray-100 rounded"
              aria-label={__('Refresh sync history', 'digispot-ai')}
            >
              <RefreshCw size={16} className={loading ? 'animate-spin' : ''} />
            </button>
          </div>
        </div>
      </div>

      <div className="overflow-x-auto">
        {loading && !history && !loadError ? (
          <div className="p-8 text-center text-gray-500">
            <RefreshCw size={24} className="mx-auto animate-spin mb-2" />
            <p className="text-sm">{__('Loading sync history...', 'digispot-ai')}</p>
          </div>
        ) : loadError ? (
          <div className="p-8 text-center">
            <AlertTriangle size={24} className="mx-auto text-amber-500 mb-2" />
            <p className="text-sm font-medium text-gray-900">{__('Could not load sync history', 'digispot-ai')}</p>
            <p className="text-xs text-gray-600 mt-1 max-w-md mx-auto">{loadError}</p>
            <button
              type="button"
              onClick={() => loadHistory()}
              disabled={loading}
              className="mt-4 inline-flex items-center gap-1.5 rounded-md bg-brand-500 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-600 disabled:opacity-50"
            >
              <RefreshCw size={14} className={loading ? 'animate-spin' : ''} />
              {__('Retry', 'digispot-ai')}
            </button>
          </div>
        ) : history && history.items.length > 0 ? (
          <table className="min-w-full divide-y divide-gray-200">
            <thead className="bg-gray-50">
              <tr>
                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                  {__('Service', 'digispot-ai')}
                </th>
                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                  {__('Status', 'digispot-ai')}
                </th>
                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                  {__('Pages', 'digispot-ai')}
                </th>
                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                  {__('Duration', 'digispot-ai')}
                </th>
                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                  {__('Time', 'digispot-ai')}
                </th>
                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                  {__('Details', 'digispot-ai')}
                </th>
              </tr>
            </thead>
            <tbody className="bg-white divide-y divide-gray-200">
              {history.items.map((job) => (
                <tr key={job.id} className="hover:bg-gray-50">
                  <td className="px-4 py-3 whitespace-nowrap">
                    <span className={`inline-flex items-center px-2 py-1 rounded text-xs font-medium ${getServiceColor(job.service)}`}>
                      {getServiceName(job.service)}
                    </span>
                  </td>
                  <td className="px-4 py-3 whitespace-nowrap">
                    <div className="flex items-center gap-2">
                      {getStatusIcon(job.status)}
                      <span className="text-xs text-gray-900 capitalize">{job.status}</span>
                    </div>
                  </td>
                  <td className="px-4 py-3 whitespace-nowrap">
                    <span className="text-xs text-gray-900">
                      {job.pages_synced > 0 ? (
                        <span className="font-medium">{job.pages_synced}</span>
                      ) : (
                        <span className="text-gray-400">-</span>
                      )}
                    </span>
                  </td>
                  <td className="px-4 py-3 whitespace-nowrap">
                    <span className="text-xs text-gray-600">
                      {job.duration > 0 ? formatDuration(job.duration) : '-'}
                    </span>
                  </td>
                  <td className="px-4 py-3 whitespace-nowrap">
                    <span className="text-xs text-gray-600">
                      {formatDate(job.started_at)}
                    </span>
                  </td>
                  <td className="px-4 py-3">
                    {job.error ? (
                      <span
                        className="text-xs text-red-600 truncate max-w-xs block"
                        title={job.error}
                      >
                        {toUserDataLoadMessage(new Error(job.error))}
                      </span>
                    ) : (
                      <span className="text-xs text-gray-400">-</span>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        ) : (
          <div className="p-8 text-center text-gray-500">
            <p className="text-sm">{__('No sync history found.', 'digispot-ai')}</p>
            <p className="text-xs text-gray-400 mt-1">
              {__('Sync history will appear here after you run your first sync.', 'digispot-ai')}
            </p>
          </div>
        )}
      </div>

      {history && history.total_pages > 1 && !loadError && (
        <div className="px-4 py-3 border-t border-gray-200 flex items-center justify-between">
          <div className="text-xs text-gray-500">
            {sprintf(_x('Showing %1$s to %2$s of %3$s syncs', '%1$s: current page, %2$s: min, %3$s: total', 'digispot-ai'), ((currentPage - 1) * perPage) + 1, Math.min(currentPage * perPage, history.total), history.total)}
          </div>
          <div className="flex items-center gap-2">
            <button
              type="button"
              onClick={() => setCurrentPage(p => Math.max(1, p - 1))}
              disabled={currentPage === 1}
              className="p-1.5 text-gray-600 hover:text-gray-900 hover:bg-gray-100 rounded disabled:opacity-50 disabled:cursor-not-allowed"
              aria-label={__('Previous page', 'digispot-ai')}
            >
              <ChevronLeft size={16} />
            </button>
            <span className="text-xs text-gray-600">
              {sprintf(_x('Page %1$s of %2$s', '%1$s: current page, %2$s: total pages', 'digispot-ai'), currentPage, history.total_pages)}
            </span>
            <button
              type="button"
              onClick={() => setCurrentPage(p => Math.min(history.total_pages, p + 1))}
              disabled={currentPage === history.total_pages}
              className="p-1.5 text-gray-600 hover:text-gray-900 hover:bg-gray-100 rounded disabled:opacity-50 disabled:cursor-not-allowed"
              aria-label={__('Next page', 'digispot-ai')}
            >
              <ChevronRight size={16} />
            </button>
          </div>
        </div>
      )}
    </div>
  );
};

export default SyncHistory;
