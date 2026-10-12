import React, { useState, useEffect } from 'react';
import { CheckCircle, AlertTriangle, RefreshCw, ExternalLink, FileEdit, Shield, Link2, Clock, Ban, HelpCircle } from 'lucide-react';
import * as googleApi from '../../api/googleApi';
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

const IndexCoverage: React.FC = () => {
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [data, setData] = useState<googleApi.IndexCoverageResponse | null>(null);
  const [showMissing, setShowMissing] = useState(false);

  useEffect(() => {
    loadCoverage();
  }, []);

  const loadCoverage = async () => {
    try {
      setLoading(true);
      setError(null);
      const coverage = await googleApi.getGSCIndexCoverage();
      setData(coverage);
    } catch (err: any) {
      console.error('Index coverage error:', err);
      const errorMsg = err.message || __('Failed to load index coverage', 'digispot-ai');
      // Detect JSON parse errors (API returning HTML instead of JSON)
      if (errorMsg.includes('JSON') || errorMsg.includes('Unexpected token')) {
        setError(__('API error - check WordPress error logs for details', 'digispot-ai'));
      } else {
        setError(errorMsg);
      }
    } finally {
      setLoading(false);
    }
  };

  if (loading) {
    return (
      <div className="bg-white rounded-card border border-gray-200 shadow-card p-6">
        <div className="flex items-center justify-center h-32">
          <RefreshCw className="animate-spin text-blue-600 mr-2" size={20} />
          <span className="text-gray-600 text-sm">{__('Loading coverage...', 'digispot-ai')}</span>
        </div>
      </div>
    );
  }

  if (error) {
    return (
      <div className="bg-white rounded-card border border-gray-200 shadow-card p-6">
        <div className="flex items-center text-red-600">
          <AlertTriangle size={20} className="mr-2" />
          <span className="text-sm">{error}</span>
        </div>
      </div>
    );
  }

  if (!data) return null;

  const coverageColor = data.coverage_percent >= 80 ? 'green' : data.coverage_percent >= 50 ? 'yellow' : 'red';
  const colorClasses = {
    green: { text: 'text-green-700', bg: 'bg-green-50', border: 'border-green-200', progress: 'bg-green-600' },
    yellow: { text: 'text-yellow-700', bg: 'bg-yellow-50', border: 'border-yellow-200', progress: 'bg-yellow-600' },
    red: { text: 'text-red-700', bg: 'bg-red-50', border: 'border-red-200', progress: 'bg-red-600' }
  };
  const colors = colorClasses[coverageColor];

  // Get issue icon
  const getIssueIcon = (type: string) => {
    switch (type) {
      case 'noindex': return <Ban size={14} className="text-red-600" />;
      case 'password': return <Shield size={14} className="text-red-600" />;
      case 'orphan': return <Link2 size={14} className="text-orange-600" />;
      case 'new': return <Clock size={14} className="text-blue-600" />;
      case 'uncrawled': return <AlertTriangle size={14} className="text-yellow-600" />;
      default: return <HelpCircle size={14} className="text-gray-600" />;
    }
  };

  // Get severity badge color
  const getSeverityColor = (severity: string) => {
    switch (severity) {
      case 'critical': return 'bg-red-100 text-red-800 border-red-200';
      case 'high': return 'bg-orange-100 text-orange-800 border-orange-200';
      case 'warning': return 'bg-yellow-100 text-yellow-800 border-yellow-200';
      case 'info': return 'bg-blue-100 text-blue-800 border-blue-200';
      default: return 'bg-gray-100 text-gray-800 border-gray-200';
    }
  };

  return (
    <div className="bg-white rounded-card border border-gray-200 shadow-card">
      {/* Header */}
      <div className="px-4 py-3 border-b border-gray-200">
        <div className="flex items-center justify-between">
          <div className="flex items-center">
            <CheckCircle size={18} className="text-blue-600 mr-2" />
            <h3 className="text-sm font-semibold text-gray-900">{__('Index Coverage', 'digispot-ai')}</h3>
            {/* Deliberately ignores the duration filter: indexing is a
                point-in-time state ("is this page in Google right now"), not a
                metric accumulated over a period. Say so rather than letting the
                selector imply this figure is scoped to it. */}
            <span
              className="ml-1.5 inline-flex"
              title={__('Current indexing status — a point-in-time snapshot, not affected by the selected date range.', 'digispot-ai')}
            >
              <HelpCircle size={13} className="text-gray-400" />
            </span>
          </div>
          <span className="ml-auto mr-3 text-xs text-gray-500">{__('Current status', 'digispot-ai')}</span>
          <button onClick={loadCoverage} className="text-xs text-blue-600 hover:text-blue-700 flex items-center">
            <RefreshCw size={12} className="mr-1" />
            {__('Refresh', 'digispot-ai')}
          </button>
        </div>
      </div>

      <div className="p-4">
        {/* Compact Grid Layout */}
        <div className="grid grid-cols-3 gap-3 mb-4">
          {/* Coverage Card */}
          <div className={`rounded-lg border ${colors.border} ${colors.bg} p-3`}>
            <div className="text-xs text-gray-600 mb-1">{__('Coverage', 'digispot-ai')}</div>
            <div className={`text-2xl font-bold ${colors.text}`}>{data.coverage_percent}%</div>
            <div className="text-xs text-gray-600 mt-1">
              {sprintf(_x('%1$s / %2$s pages', '%1$s: pages in gsc, %2$s: total published', 'digispot-ai'), data.pages_in_gsc, data.total_published)}
            </div>
            <div className="w-full bg-gray-200 rounded-full h-1.5 mt-2">
              <div className={`h-1.5 rounded-full ${colors.progress}`} style={{ width: `${data.coverage_percent}%` }} />
            </div>
          </div>

          {/* Posts Card */}
          <div className="rounded-xl border border-gray-200 shadow-xs bg-gray-50 p-3">
            <div className="text-xs text-gray-600 mb-1">{__('Posts', 'digispot-ai')}</div>
            <div className="text-2xl font-bold text-gray-900">
              {data.breakdown.posts.in_gsc}
            </div>
            <div className="text-xs text-gray-600 mt-1">
              {sprintf(_x('of %s indexed', '%s: published', 'digispot-ai'), data.breakdown.posts.published)}
            </div>
            <div className="text-xs font-medium text-gray-700 mt-1">
              {sprintf(_x('%s%% coverage', '%s: published', 'digispot-ai'), data.breakdown.posts.published > 0
                ? Math.round((data.breakdown.posts.in_gsc / data.breakdown.posts.published) * 100)
                : 0)}
            </div>
          </div>

          {/* Pages Card */}
          <div className="rounded-xl border border-gray-200 shadow-xs bg-gray-50 p-3">
            <div className="text-xs text-gray-600 mb-1">{__('Pages', 'digispot-ai')}</div>
            <div className="text-2xl font-bold text-gray-900">
              {data.breakdown.pages.in_gsc}
            </div>
            <div className="text-xs text-gray-600 mt-1">
              {sprintf(_x('of %s indexed', '%s: published', 'digispot-ai'), data.breakdown.pages.published)}
            </div>
            <div className="text-xs font-medium text-gray-700 mt-1">
              {sprintf(_x('%s%% coverage', '%s: published', 'digispot-ai'), data.breakdown.pages.published > 0
                ? Math.round((data.breakdown.pages.in_gsc / data.breakdown.pages.published) * 100)
                : 0)}
            </div>
          </div>
        </div>

        {/* Missing Pages with Diagnostics */}
        {data.missing_count > 0 && (
          <div className="border-t border-gray-200 pt-3">
            <button
              onClick={() => setShowMissing(!showMissing)}
              className="w-full flex items-center justify-between text-left hover:bg-gray-50 rounded px-2 py-1.5 transition-colors"
            >
              <div className="flex items-center">
                <AlertTriangle size={14} className="text-orange-600 mr-1.5" />
                <span className="text-sm font-medium text-gray-900">
                  {sprintf(_x('%s Not in Google', '%s: missing count', 'digispot-ai'), data.missing_count)}
                </span>
              </div>
              <span className="text-xs text-blue-600">{showMissing ? __('Hide', 'digispot-ai') : __('Show', 'digispot-ai')}</span>
            </button>

            {showMissing && (
              <div className="mt-2 space-y-1.5 max-h-80 overflow-y-auto">
                {data.missing_pages.map((page) => (
                  <div key={page.id} className="border border-gray-200 rounded-lg p-2 hover:bg-gray-50 transition-colors">
                    <div className="flex items-start justify-between gap-2">
                      <div className="flex-1 min-w-0">
                        <div className="text-sm font-medium text-gray-900 truncate">
                          {page.title || __('Untitled', 'digispot-ai')}
                        </div>

                        {/* Primary Issue Badge */}
                        {page.issues.length > 0 && (
                          <div className="flex items-center gap-1.5 mt-1">
                            {getIssueIcon(page.primary_issue)}
                            <span className={`text-xs px-2 py-0.5 rounded border ${getSeverityColor(page.primary_severity)}`}>
                              {page.issues[0].message}
                            </span>
                          </div>
                        )}

                        {/* Meta Info */}
                        <div className="flex items-center gap-2 mt-1 text-xs text-gray-500">
                          <span className="bg-gray-100 px-1.5 py-0.5 rounded">{page.type}</span>
                          <span>{sprintf(_x('%sd old', '%s: days old', 'digispot-ai'), page.days_old)}</span>
                          {page.internal_links > 0 && (
                            <span className="flex items-center">
                              <Link2 size={10} className="mr-0.5" />
                              {sprintf(_nx('%s link', '%s links', page.internal_links, '%s: number of links', 'digispot-ai'), page.internal_links)}
                            </span>
                          )}
                        </div>
                      </div>

                      {/* Actions */}
                      <div className="flex gap-1 flex-shrink-0">
                        <a
                          href={page.edit_link}
                          className="p-1 text-blue-600 hover:bg-blue-50 rounded"
                          title={__('Edit', 'digispot-ai')}
                        >
                          <FileEdit size={14} />
                        </a>
                        <a
                          href={page.permalink}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="p-1 text-blue-600 hover:bg-blue-50 rounded"
                          title={__('View', 'digispot-ai')}
                        >
                          <ExternalLink size={14} />
                        </a>
                      </div>
                    </div>
                  </div>
                ))}
              </div>
            )}
          </div>
        )}

        {/* Success Message */}
        {data.coverage_percent === 100 && (
          <div className="mt-3 bg-green-50 border border-green-200 rounded-lg p-2">
            <p className="text-xs text-green-900 font-medium">
              {__('Perfect! All published pages are indexed in Google Search Console.', 'digispot-ai')}
            </p>
          </div>
        )}
      </div>
    </div>
  );
};

export default IndexCoverage;
