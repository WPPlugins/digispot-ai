import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Sparkles, CheckCircle2 } from 'lucide-react';
import { getRecentFixes, AuditHistoryIssue } from '../../api/auditHistoryApi';
import { DashboardCard, DashboardCardSkeleton, WidgetEmpty } from './DashboardCard';
import { __, _x, sprintf } from '@wordpress/i18n';

const LABELS: Record<string, string> = {
  meta_title: __('Meta title', 'digispot-ai'),
  meta_description: __('Meta description', 'digispot-ai'),
  h1_tag: __('H1 heading', 'digispot-ai'),
  schema_markup: 'Schema',
  canonical_url: __('Canonical URL', 'digispot-ai'),
  image_alt: __('Image alt text', 'digispot-ai'),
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
      title={__('Recent AI fixes', 'digispot-ai')}
      icon={<Sparkles size={16} />}
      actionLabel={__('Fix workspace', 'digispot-ai')}
      actionTo="/ai-seo"
    >
      {issues.length === 0 ? (
        <WidgetEmpty
          title={__('No fixes applied yet', 'digispot-ai')}
          body={__('When you apply AI suggestions, they will show up here.', 'digispot-ai')}
          ctaLabel={__('Open AI Fixes', 'digispot-ai')}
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
                  <p className="text-2xs text-gray-500 truncate">{issue.post_title || (issue.post_id ? sprintf(_x('Post #%s', '%s: post id', 'digispot-ai'), issue.post_id) : '')}</p>
                </div>
              </Link>
            </li>
          ))}
        </ul>
      )}
    </DashboardCard>
  );
};
