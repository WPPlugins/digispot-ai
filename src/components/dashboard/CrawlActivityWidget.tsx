import React, { useEffect, useState } from 'react';
import { Bot } from 'lucide-react';
import { getCrawlStats, type CrawlStats } from '../../api/crawlLogAPI';
import { Skeleton } from '../ui/skeleton';
import { DashboardCard, WidgetEmpty } from './DashboardCard';
import { formatCompact } from './format';

export default function CrawlActivityWidget() {
  const [stats, setStats] = useState<CrawlStats | null>(null);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    getCrawlStats()
      .then(setStats)
      .catch(() => setStats(null))
      .finally(() => setLoading(false));
  }, []);

  const bots = (stats?.by_bot || []).slice(0, 5);
  const hits = stats?.totals?.hits ?? 0;

  return (
    <DashboardCard
      title="Crawler activity"
      icon={<Bot size={16} />}
      actionLabel="Crawl log"
      actionTo="/crawl-log"
    >
      {loading ? (
        <div className="space-y-2">
          <Skeleton className="h-6 w-20" />
          <Skeleton className="h-16 w-full" />
        </div>
      ) : !stats || hits === 0 ? (
        <WidgetEmpty
          title="No crawler hits recorded"
          body="Verified Googlebot and other crawler visits will show here as they hit the site."
          ctaLabel="Open crawl log"
          ctaTo="/crawl-log"
        />
      ) : (
        <div>
          <div className="flex gap-4 mb-3">
            <div>
              <p className="text-2xs uppercase tracking-wide text-gray-500">Hits</p>
              <p className="text-lg font-bold tabular-nums text-gray-900">{formatCompact(hits)}</p>
            </div>
            <div>
              <p className="text-2xs uppercase tracking-wide text-gray-500">Verified</p>
              <p className="text-lg font-bold tabular-nums text-gray-900">
                {formatCompact(stats.totals.verified)}
              </p>
            </div>
            <div>
              <p className="text-2xs uppercase tracking-wide text-gray-500">AI bots</p>
              <p className="text-lg font-bold tabular-nums text-gray-900">
                {formatCompact(stats.totals.ai_hits)}
              </p>
            </div>
          </div>
          <ul className="space-y-1">
            {bots.map((bot) => (
              <li key={bot.bot_id} className="flex justify-between text-xs text-gray-600">
                <span className="truncate capitalize">{bot.bot_id.replace(/_/g, ' ')}</span>
                <span className="tabular-nums">{formatCompact(bot.hits)}</span>
              </li>
            ))}
          </ul>
        </div>
      )}
    </DashboardCard>
  );
}
