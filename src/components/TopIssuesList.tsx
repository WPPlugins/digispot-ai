import React, { useState, useEffect } from 'react';
import { AlertTriangle, AlertCircle, Info, ChevronRight, Sparkles } from 'lucide-react';
import { Link } from 'react-router-dom';
import { isAiFixableChecker } from '../lib/ai-fix-checkers';
import { throwApiError, toUserApiMessage } from '../api/apiErrors';
import { getAPIBase, getDefaultHeaders } from '../api/apiConfig';
import { DashboardCard, DashboardCardSkeleton, WidgetEmpty } from './dashboard/DashboardCard';

interface Issue {
  checker_id: string;
  checker_name: string;
  category: string;
  severity: 'critical' | 'warning' | 'info';
  affected_pages: number;
  min_score: number;
  avg_score: number;
}

interface TopIssuesListProps {
  limit?: number;
}

function fixWorkspacePath(checkerId?: string): string {
  if (!checkerId) return '/ai-seo';
  return `/ai-seo?issue=${encodeURIComponent(checkerId)}`;
}

const TopIssuesList: React.FC<TopIssuesListProps> = ({ limit = 5 }) => {
  const [issues, setIssues] = useState<Issue[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    fetchTopIssues();
  }, [limit]);

  const fetchTopIssues = async () => {
    try {
      const response = await fetch(`${getAPIBase()}/seo-audit/issues/summary`, {
        headers: getDefaultHeaders(),
      });

      if (!response.ok) await throwApiError(response, 'issues');

      const data = await response.json();
      const topIssues = (data.issues || [])
        .sort((a: Issue, b: Issue) => {
          const severityOrder = { critical: 3, warning: 2, info: 1 };
          if (severityOrder[a.severity] !== severityOrder[b.severity]) {
            return severityOrder[b.severity] - severityOrder[a.severity];
          }
          return b.affected_pages - a.affected_pages;
        })
        .slice(0, limit);

      setIssues(topIssues);
    } catch (err) {
      setError(toUserApiMessage(err, 'issues'));
    } finally {
      setLoading(false);
    }
  };

  const getSeverityIcon = (severity: string) => {
    switch (severity) {
      case 'critical':
        return <AlertTriangle size={14} className="text-red-500 shrink-0" />;
      case 'warning':
        return <AlertCircle size={14} className="text-orange-500 shrink-0" />;
      default:
        return <Info size={14} className="text-brand-500 shrink-0" />;
    }
  };

  const formatCheckerName = (name: string) =>
    name.replace(/_/g, ' ').replace(/\b\w/g, (l) => l.toUpperCase());

  const autoFixablePageCount = issues
    .filter((i) => isAiFixableChecker(i.checker_id))
    .reduce((sum, i) => sum + i.affected_pages, 0);

  if (loading) {
    return <DashboardCardSkeleton rows={limit} />;
  }

  if (error) {
    return (
      <DashboardCard title="Issues to fix" icon={<AlertTriangle size={14} />}>
        <p className="text-xs text-red-600">{error}</p>
      </DashboardCard>
    );
  }

  if (issues.length === 0) {
    return (
      <DashboardCard
        title="Issues to fix"
        icon={<AlertTriangle size={14} className="text-emerald-600" />}
        actionLabel="Audit"
        actionTo="/seo-audit"
      >
        <WidgetEmpty title="No open issues" body="Run another audit after you publish to catch new problems." />
      </DashboardCard>
    );
  }

  return (
    <DashboardCard
      title="Issues to fix"
      icon={<AlertTriangle size={14} />}
      actionLabel="All issues"
      actionTo={fixWorkspacePath()}
    >
      {autoFixablePageCount > 0 && (
        <Link
          to={fixWorkspacePath()}
          className="flex items-center gap-1.5 text-2xs font-semibold text-violet-700 bg-violet-50 rounded-md px-2 py-1 mb-1.5 hover:bg-violet-100"
        >
          <Sparkles size={12} />
          AI can auto-fix {autoFixablePageCount} page{autoFixablePageCount === 1 ? '' : 's'}
        </Link>
      )}
      <ul className="-mx-1">
        {issues.map((issue) => (
          <li key={`${issue.checker_id}-${issue.severity}`}>
            <Link
              to={fixWorkspacePath(issue.checker_id)}
              className="flex items-center gap-2 px-1 py-1.5 rounded-md hover:bg-gray-50 group"
            >
              {getSeverityIcon(issue.severity)}
              <div className="min-w-0 flex-1">
                <p className="text-xs font-medium text-gray-900 truncate">
                  {formatCheckerName(issue.checker_name)}
                </p>
                <p className="text-2xs text-gray-500">
                  {issue.affected_pages} {issue.affected_pages === 1 ? 'page' : 'pages'}
                  {isAiFixableChecker(issue.checker_id) ? ' · Auto-fix' : ''}
                </p>
              </div>
              <span className="text-2xs font-semibold text-blue-600 opacity-80 group-hover:opacity-100">
                Fix
              </span>
              <ChevronRight size={12} className="text-gray-300" />
            </Link>
          </li>
        ))}
      </ul>
    </DashboardCard>
  );
};

export default TopIssuesList;
