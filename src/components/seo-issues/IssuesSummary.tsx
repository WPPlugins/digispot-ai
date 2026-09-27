import React, { useEffect, useState } from 'react';
import { Sparkles, AlertCircle, AlertTriangle, Info, TrendingUp, Download, RefreshCw } from 'lucide-react';
import AIBulkFixModal from './AIBulkFixModal';
import { getAPIBase, getDefaultHeaders, getNonce } from '../../api/apiConfig';
import AppNotice, { type AppNoticeData } from '../ui/app-notice';

interface Issue {
  checker_id: string;
  checker_name: string;
  category: string;
  severity: 'critical' | 'warning' | 'info';
  affected_pages: number;
  min_score: number;
  avg_score: number;
}

interface IssuesSummaryData {
  issues: Issue[];
  total_affected_pages: number;
}

const IssuesSummary: React.FC = () => {
  const [data, setData] = useState<IssuesSummaryData | null>(null);
  const [loading, setLoading] = useState(true);
  const [selectedIssue, setSelectedIssue] = useState<Issue | null>(null);
  const [notice, setNotice] = useState<AppNoticeData | null>(null);

  useEffect(() => {
    if (!notice) return;
    const t = window.setTimeout(() => setNotice(null), notice.autoDismissMs ?? 5000);
    return () => window.clearTimeout(t);
  }, [notice]);

  useEffect(() => {
    fetchIssuesSummary();
  }, []);

  const fetchIssuesSummary = async () => {
    try {
      setLoading(true);
      const response = await fetch(`${getAPIBase()}/seo-audit/issues/summary`, {
        headers: getDefaultHeaders(),
      });
      const result = await response.json();
      setData(result);
    } catch (error) {
      console.error('Failed to fetch issues summary:', error);
    } finally {
      setLoading(false);
    }
  };

  const getSeverityIcon = (severity: string) => {
    switch (severity) {
      case 'critical':
        return <AlertCircle className="w-5 h-5 text-red-500" />;
      case 'warning':
        return <AlertTriangle className="w-5 h-5 text-yellow-500" />;
      case 'info':
        return <Info className="w-5 h-5 text-brand-500" />;
      default:
        return <Info className="w-5 h-5 text-gray-500" />;
    }
  };

  const getSeverityColor = (severity: string) => {
    switch (severity) {
      case 'critical':
        return 'border-red-200 bg-red-50 hover:bg-red-100';
      case 'warning':
        return 'border-yellow-200 bg-yellow-50 hover:bg-yellow-100';
      case 'info':
        return 'border-brand-200 bg-brand-50 hover:bg-brand-100';
      default:
        return 'border-gray-200 bg-gray-50 hover:bg-gray-100';
    }
  };

  const handleViewPages = (issue: Issue) => {
    window.location.href = `/wp-admin/admin.php?page=digispot-ai#/ai-seo?issue=${encodeURIComponent(issue.checker_id)}`;
  };

  const handleBulkFix = (issue: Issue) => {
    setSelectedIssue(issue);
    // This will trigger the AI bulk fix modal
  };

  const handleExportCSV = async () => {
    const nonce = getNonce();
    window.location.href = `${getAPIBase()}/seo-audit/export?filter=critical_issues${nonce ? `&_wpnonce=${encodeURIComponent(nonce)}` : ''}`;
  };

  if (loading) {
    return (
      <div className="flex items-center justify-center p-12">
        <RefreshCw className="w-8 h-8 animate-spin text-brand-500" />
        <span className="ml-3 text-gray-600">Loading SEO issues...</span>
      </div>
    );
  }

  if (!data || data.issues.length === 0) {
    return (
      <div className="text-center p-12 bg-green-50 rounded-lg border border-green-200">
        <TrendingUp className="w-16 h-16 text-green-500 mx-auto mb-4" />
        <h3 className="text-xl font-semibold text-green-900 mb-2">Great Job!</h3>
        <p className="text-green-700">No critical SEO issues found across your site.</p>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      {notice && (
        <AppNotice {...notice} onDismiss={() => setNotice(null)} />
      )}
      {/* Header */}
      <div className="flex items-center justify-between">
        <div>
          <h2 className="text-2xl font-bold text-gray-900">SEO Issues Dashboard</h2>
          <p className="text-gray-600 mt-1">
            {data.total_affected_pages} pages need attention across {data.issues.length} issue types
          </p>
        </div>
        <div className="flex gap-3">
          <button
            onClick={handleExportCSV}
            className="flex items-center gap-2 px-4 py-2 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition-colors"
          >
            <Download className="w-4 h-4" />
            Export CSV
          </button>
          <button
            onClick={fetchIssuesSummary}
            className="flex items-center gap-2 px-4 py-2 bg-brand-500 text-white rounded-lg hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 cursor-pointer"
          >
            <RefreshCw className="w-4 h-4" />
            Refresh
          </button>
        </div>
      </div>

      {/* Issues Grid */}
      <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
        {data.issues.map((issue) => (
          <div
            key={issue.checker_id}
            className={`border-2 rounded-lg p-4 transition-all cursor-pointer ${getSeverityColor(issue.severity)}`}
          >
            {/* Issue Header */}
            <div className="flex items-start justify-between mb-3">
              <div className="flex items-center gap-2">
                {getSeverityIcon(issue.severity)}
                <h3 className="font-semibold text-gray-900">{issue.checker_name}</h3>
              </div>
              <span className="text-xs px-2 py-1 bg-white rounded-full border border-gray-300 text-gray-700">
                {issue.category}
              </span>
            </div>

            {/* Stats */}
            <div className="mb-4 space-y-2">
              <div className="flex items-center justify-between text-sm">
                <span className="text-gray-600">Affected Pages:</span>
                <span className="font-bold text-gray-900 text-lg">{issue.affected_pages}</span>
              </div>
              <div className="flex items-center justify-between text-sm">
                <span className="text-gray-600">Average Score:</span>
                <span className={`font-semibold ${issue.avg_score < 50 ? 'text-red-600' : issue.avg_score < 80 ? 'text-yellow-600' : 'text-green-600'}`}>
                  {issue.avg_score.toFixed(1)} / 100
                </span>
              </div>
            </div>

            {/* Actions */}
            <div className="flex gap-2">
              <button
                onClick={() => handleViewPages(issue)}
                className="flex-1 px-3 py-2 bg-white border border-gray-300 rounded-md text-sm font-medium text-gray-700 hover:bg-gray-50 transition-colors"
              >
                View Pages →
              </button>
              <button
                onClick={() => handleBulkFix(issue)}
                className="flex items-center gap-1 px-3 py-2 bg-brand-500 text-white rounded-md text-sm font-medium hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150"
              >
                <Sparkles className="w-4 h-4" />
                AI Fix
              </button>
            </div>
          </div>
        ))}
      </div>

      {/* AI Bulk Fix Modal */}
      {selectedIssue && (
        <AIBulkFixModal
          issue={selectedIssue}
          onClose={() => setSelectedIssue(null)}
          onComplete={fetchIssuesSummary}
          onNotify={(n) => setNotice({ ...n, autoDismissMs: 5000 })}
        />
      )}
    </div>
  );
};

export default IssuesSummary;
