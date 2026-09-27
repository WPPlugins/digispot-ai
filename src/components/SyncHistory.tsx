import React, { useState, useEffect, useCallback } from 'react';
import { CheckCircle, XCircle, Clock, RefreshCw, ChevronLeft, ChevronRight, AlertTriangle } from 'lucide-react';
import * as googleApi from '../api/googleApi';
import { toUserDataLoadMessage } from '../api/googleApi';
import { getAPIBase, getDefaultHeaders } from '../api/apiConfig';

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

  const perPage = 10;

  const loadHistory = useCallback(async () => {
    setLoading(true);
    setLoadError(null);
    try {
      const params = new URLSearchParams({
        page: currentPage.toString(),
        per_page: perPage.toString(),
      });

      if (serviceFilter) {
        params.append('service', serviceFilter);
      }

      const response = await fetch(`${getAPIBase()}/google/sync-history?${params}`, {
        headers: getDefaultHeaders(),
      });

      if (!response.ok) {
        let message = `Request failed (${response.status})`;
        try {
          const body = await response.json();
          if (body?.message) message = String(body.message);
        } catch {
          /* non-JSON */
        }
        setHistory(null);
        setLoadError(toUserDataLoadMessage(new Error(message)));
        return;
      }

      const data = (await response.json()) as SyncHistoryResponse;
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
      gsc: 'Search Console',
      ga4: 'Analytics',
      gbp: 'Business Profile',
      full: 'All Services',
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
    return `${minutes}m ${remainingSeconds}s`;
  };

  const formatDate = (dateString: string): string => {
    const date = new Date(dateString);
    const now = new Date();
    const diffMs = now.getTime() - date.getTime();
    const diffMins = Math.floor(diffMs / 60000);
    const diffHours = Math.floor(diffMins / 60);
    const diffDays = Math.floor(diffHours / 24);

    if (diffMins < 1) return 'Just now';
    if (diffMins < 60) return `${diffMins}m ago`;
    if (diffHours < 24) return `${diffHours}h ago`;
    if (diffDays < 7) return `${diffDays}d ago`;

    return date.toLocaleDateString('en-US', {
      month: 'short',
      day: 'numeric',
      hour: 'numeric',
      minute: '2-digit',
    });
  };

  const handleClearStuckJobs = async () => {
    if (!confirm('Clear all sync jobs that have been running for more than 5 minutes?')) {
      return;
    }

    setClearing(true);
    try {
      const result = await googleApi.clearStuckSyncJobs();

      if (result.cleared_count > 0) {
        alert(`Successfully cleared ${result.cleared_count} stuck job(s)`);
        loadHistory();
      } else {
        alert('No stuck jobs found');
      }
    } catch (error) {
      console.error('Failed to clear stuck jobs:', error);
      alert(toUserDataLoadMessage(error));
    } finally {
      setClearing(false);
    }
  };

  const hasStuckJobs = history?.items.some(job =>
    job.status === 'running' && job.duration > 300
  );

  return (
    <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200">
      <div className="p-4 border-b border-gray-200">
        <div className="flex items-center justify-between">
          <h2 className="text-lg font-semibold text-gray-900">Sync History</h2>
          <div className="flex items-center gap-2">
            <select
              value={serviceFilter}
              onChange={(e) => {
                setServiceFilter(e.target.value);
                setCurrentPage(1);
              }}
              className="text-xs border-gray-300 rounded-md focus:ring-blue-500 focus:border-brand-500"
              aria-label="Filter by service"
            >
              <option value="">All Services</option>
              <option value="gsc">Search Console</option>
              <option value="ga4">Analytics</option>
              <option value="gbp">Business Profile</option>
              <option value="full">All Services</option>
            </select>
            {hasStuckJobs && (
              <button
                type="button"
                onClick={handleClearStuckJobs}
                disabled={clearing}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium text-white bg-red-600 hover:bg-red-700 rounded disabled:opacity-50 disabled:cursor-not-allowed"
                title="Clear jobs running > 5 minutes"
              >
                <AlertTriangle size={14} />
                {clearing ? 'Clearing...' : 'Clear Stuck Jobs'}
              </button>
            )}
            <button
              type="button"
              onClick={() => loadHistory()}
              className="p-1.5 text-gray-600 hover:text-gray-900 hover:bg-gray-100 rounded"
              aria-label="Refresh sync history"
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
            <p className="text-sm">Loading sync history...</p>
          </div>
        ) : loadError ? (
          <div className="p-8 text-center">
            <AlertTriangle size={24} className="mx-auto text-amber-500 mb-2" />
            <p className="text-sm font-medium text-gray-900">Could not load sync history</p>
            <p className="text-xs text-gray-600 mt-1 max-w-md mx-auto">{loadError}</p>
            <button
              type="button"
              onClick={() => loadHistory()}
              disabled={loading}
              className="mt-4 inline-flex items-center gap-1.5 rounded-md bg-brand-500 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-600 disabled:opacity-50"
            >
              <RefreshCw size={14} className={loading ? 'animate-spin' : ''} />
              Retry
            </button>
          </div>
        ) : history && history.items.length > 0 ? (
          <table className="min-w-full divide-y divide-gray-200">
            <thead className="bg-gray-50">
              <tr>
                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                  Service
                </th>
                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                  Status
                </th>
                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                  Pages
                </th>
                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                  Duration
                </th>
                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                  Time
                </th>
                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                  Details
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
            <p className="text-sm">No sync history found.</p>
            <p className="text-xs text-gray-400 mt-1">
              Sync history will appear here after you run your first sync.
            </p>
          </div>
        )}
      </div>

      {history && history.total_pages > 1 && !loadError && (
        <div className="px-4 py-3 border-t border-gray-200 flex items-center justify-between">
          <div className="text-xs text-gray-500">
            Showing {((currentPage - 1) * perPage) + 1} to {Math.min(currentPage * perPage, history.total)} of {history.total} syncs
          </div>
          <div className="flex items-center gap-2">
            <button
              type="button"
              onClick={() => setCurrentPage(p => Math.max(1, p - 1))}
              disabled={currentPage === 1}
              className="p-1.5 text-gray-600 hover:text-gray-900 hover:bg-gray-100 rounded disabled:opacity-50 disabled:cursor-not-allowed"
              aria-label="Previous page"
            >
              <ChevronLeft size={16} />
            </button>
            <span className="text-xs text-gray-600">
              Page {currentPage} of {history.total_pages}
            </span>
            <button
              type="button"
              onClick={() => setCurrentPage(p => Math.min(history.total_pages, p + 1))}
              disabled={currentPage === history.total_pages}
              className="p-1.5 text-gray-600 hover:text-gray-900 hover:bg-gray-100 rounded disabled:opacity-50 disabled:cursor-not-allowed"
              aria-label="Next page"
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
