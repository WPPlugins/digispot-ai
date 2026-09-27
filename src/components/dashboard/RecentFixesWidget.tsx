import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Sparkles, CheckCircle2 } from 'lucide-react';
import { getRecentFixes, AuditHistoryIssue } from '../../api/auditHistoryApi';
import { DashboardCard, DashboardCardSkeleton, WidgetEmpty } from './DashboardCard';

const LABELS: Record<string, string> = {
  meta_title: 'Meta title',
  meta_description: 'Meta description',
  h1_tag: 'H1 heading',
  schema_markup: 'Schema',
  canonical_url: 'Canonical URL',
  image_alt: 'Image alt text',
};

export const RecentFixesWidget: React.FC = () => {
  const [issues, setIssues] = useState<AuditHistoryIssue[]>([]);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    getRecentFixes()
      .then((data) => setIssues(data.slice(0, 5)))
      .catch(() => setIssues([]))
      .finally(() => setLoading(false));
  }, []);

  if (loading) return <DashboardCardSkeleton rows={4} />;

  return (
    <DashboardCard
      title="Recent AI fixes"
      icon={<Sparkles size={16} />}
      actionLabel="Fix workspace"
      actionTo="/ai-seo"
    >
      {issues.length === 0 ? (
        <WidgetEmpty
          title="No fixes applied yet"
          body="When you apply AI suggestions, they will show up here."
          ctaLabel="Open AI Fixes"
          ctaTo="/ai-seo"
        />
      ) : (
        <ul className="space-y-1">
          {issues.map((issue) => (
            <li key={issue.id}>
              <Link
                to={issue.post_id ? `/seo-audit/${issue.post_id}` : '/ai-seo'}
                className="flex items-start gap-2 px-0.5 py-1 rounded-md hover:bg-gray-50"
              >
                <CheckCircle2 size={14} className="text-emerald-500 mt-0.5 shrink-0" />
                <div className="min-w-0">
                  <p className="text-xs text-gray-900 truncate">
                    {LABELS[issue.checker_id] || issue.checker_id.replace(/_/g, ' ')}
                  </p>
                  <p className="text-2xs text-gray-500 truncate">{issue.post_title || (issue.post_id ? `Post #${issue.post_id}` : '')}</p>
                </div>
              </Link>
            </li>
          ))}
        </ul>
      )}
    </DashboardCard>
  );
};
