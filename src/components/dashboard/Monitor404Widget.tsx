import React, { useEffect, useState } from 'react';
import { ShieldAlert, CheckCircle } from 'lucide-react';
import { get404Stats, Monitor404Stats } from '../../api/monitor404Api';
import { DashboardCard, DashboardCardSkeleton } from './DashboardCard';
import { formatCompact } from './format';

export const Monitor404Widget: React.FC = () => {
  const [stats, setStats] = useState<Monitor404Stats | null>(null);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    get404Stats()
      .then(setStats)
      .catch(() => setStats(null))
      .finally(() => setLoading(false));
  }, []);

  if (loading) return <DashboardCardSkeleton rows={3} />;

  const needsReview = stats?.needs_review ?? 0;
  const botProbes = stats?.bot_probes ?? 0;
  const hits = stats?.total_hits ?? 0;
  const hasActionableIssues = needsReview > 0;

  return (
    <DashboardCard
      title="404 monitor"
      icon={hasActionableIssues ? <ShieldAlert size={16} className="text-amber-600" /> : <CheckCircle size={16} className="text-emerald-600" />}
      actionLabel={hasActionableIssues ? 'Review 404s' : 'Manage redirects'}
      actionTo="/technical/redirects"
    >
      <div className="grid grid-cols-2 gap-3">
        <div className="rounded-lg bg-gray-50 border border-gray-100 px-3 py-2.5">
          <p className="text-2xs uppercase tracking-wide text-gray-500">Needs Review</p>
          <p className={`text-xl font-bold tabular-nums mt-0.5 ${hasActionableIssues ? 'text-amber-700' : 'text-gray-900'}`}>
            {formatCompact(needsReview)}
          </p>
        </div>
        <div className="rounded-lg bg-gray-50 border border-gray-100 px-3 py-2.5">
          <p className="text-2xs uppercase tracking-wide text-gray-500">Bot Scans Filtered</p>
          <p className="text-xl font-bold tabular-nums text-gray-900 mt-0.5">{formatCompact(botProbes)}</p>
        </div>
      </div>
      <p className="text-xs text-gray-500 mt-3">
        {hasActionableIssues
          ? `${needsReview} genuine content URLs need review to preserve search rankings.`
          : botProbes > 0
            ? `All content pages healthy. ${botProbes} automated scanner probes blocked with 404.`
            : 'No unresolved 404s recorded.'}
      </p>
    </DashboardCard>
  );
};
