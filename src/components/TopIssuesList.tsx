import React, { useState, useEffect } from 'react';
import { AlertTriangle, AlertCircle, Info, ChevronRight, Sparkles } from 'lucide-react';
import { Link } from 'react-router-dom';
import { isAiFixableChecker } from '../lib/ai-fix-checkers';
import { checkerDescription } from '../lib/checker-descriptions';
import { toUserApiMessage } from '../api/apiErrors';
import { getIssuesSummary } from '../api/seoIssuesApi';
import { DashboardCard, DashboardCardSkeleton, WidgetEmpty } from './dashboard/DashboardCard';
import { __, _nx, sprintf } from '@wordpress/i18n';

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
  if (!checkerId) return '/seo-audit/issues';
  return `/seo-audit/issues?issue=${encodeURIComponent(checkerId)}`;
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
      const data = await getIssuesSummary<{ issues?: Issue[] }>();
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
      <DashboardCard title={__('Issues to fix', 'digispot-ai')} icon={<AlertTriangle size={14} />}>
        <p className="text-xs text-red-600">{error}</p>
      </DashboardCard>
    );
  }

  if (issues.length === 0) {
    return (
      <DashboardCard
        title={__('Issues to fix', 'digispot-ai')}
        icon={<AlertTriangle size={14} className="text-emerald-600" />}
        actionLabel={__('Audit', 'digispot-ai')}
        actionTo="/seo-audit"
      >
        <WidgetEmpty title={__('No open issues', 'digispot-ai')} body={__('Run another audit after you publish to catch new problems.', 'digispot-ai')} />
      </DashboardCard>
    );
  }

  return (
    <DashboardCard
      title={__('Issues to fix', 'digispot-ai')}
      icon={<AlertTriangle size={14} />}
      actionLabel={__('All issues', 'digispot-ai')}
      actionTo={fixWorkspacePath()}
    >
      {autoFixablePageCount > 0 && (
        <Link
          to={fixWorkspacePath()}
          className="flex items-center gap-1.5 text-2xs font-semibold text-violet-700 bg-violet-50 rounded-md px-2 py-1 mb-1.5 hover:bg-violet-100"
        >
          <Sparkles size={12} />
          {sprintf(_nx('AI can auto-fix %s page', 'AI can auto-fix %s pages', autoFixablePageCount, '%s: auto fixable page count', 'digispot-ai'), autoFixablePageCount)}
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
              {/* Name + count keep a fixed column; the one-line "what this
                  check is about" fills the rest of the row (stacks under the
                  name on narrow screens). */}
              <div className="min-w-0 flex-1 sm:flex sm:items-center sm:gap-4">
                <div className="min-w-0 sm:w-48 sm:shrink-0">
                  <p className="text-xs font-medium text-gray-900 truncate">
                    {formatCheckerName(issue.checker_name)}
                  </p>
                  <p className="text-2xs text-gray-500">
                    {isAiFixableChecker(issue.checker_id)
                      ? sprintf(_nx('%s page · Auto-fix', '%s pages · Auto-fix', issue.affected_pages, '%s: number of affected pages', 'digispot-ai'), issue.affected_pages)
                      : sprintf(_nx('%s page', '%s pages', issue.affected_pages, '%s: number of affected pages', 'digispot-ai'), issue.affected_pages)}
                  </p>
                </div>
                {checkerDescription(issue.checker_id) && (
                  <p
                    className="mt-0.5 sm:mt-0 min-w-0 flex-1 text-2xs leading-snug text-gray-400 group-hover:text-gray-500 line-clamp-2 sm:line-clamp-1"
                    title={checkerDescription(issue.checker_id)}
                  >
                    {checkerDescription(issue.checker_id)}
                  </p>
                )}
              </div>
              <span className="text-2xs font-semibold text-blue-600 opacity-80 group-hover:opacity-100">
                {__('Fix', 'digispot-ai')}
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
