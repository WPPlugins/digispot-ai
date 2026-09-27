import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { AlertTriangle, CheckCircle2, Radio, ShieldAlert, Map, FileCode, Bot } from 'lucide-react';
import { get404Stats } from '../../api/monitor404Api';
import { getIndexNowConfig } from '../../api/indexnowApi';
import { getCrawlStats } from '../../api/crawlLogAPI';
import { DashboardCard, DashboardCardSkeleton } from './DashboardCard';
import { formatCompact } from './format';

type Row = {
  ok: boolean;
  label: string;
  detail: string;
  to: string;
  cta: string;
  icon: React.ReactNode;
};

export default function TechnicalHealthWidget() {
  const [rows, setRows] = useState<Row[] | null>(null);

  useEffect(() => {
    Promise.all([
      get404Stats().catch(() => null),
      getIndexNowConfig().catch(() => null),
      getCrawlStats().catch(() => null),
    ]).then(([four, indexNow, crawl]) => {
      const unresolved = four?.total_urls ?? 0;
      const hits = four?.total_hits ?? 0;
      const indexOn = !!indexNow?.enabled;
      const crawlVerified = crawl?.totals?.verified ?? 0;
      const crawlHits = crawl?.totals?.hits ?? 0;
      const crawlDetail =
        crawlHits > 0
          ? crawlVerified > 0
            ? `${formatCompact(crawlVerified)} verified hits logged`
            : `${formatCompact(crawlHits)} hits logged`
          : 'No crawler hits yet';

      setRows([
        {
          ok: unresolved === 0,
          label: '404s',
          detail:
            unresolved > 0
              ? `${formatCompact(unresolved)} URLs · ${formatCompact(hits)} hits lost`
              : 'No unresolved broken URLs',
          to: '/technical/redirects',
          cta: unresolved > 0 ? 'Fix now' : 'Review',
          icon: unresolved > 0 ? <ShieldAlert size={14} /> : <CheckCircle2 size={14} />,
        },
        {
          ok: indexOn,
          label: 'IndexNow',
          detail: indexOn ? 'Bing/Yandex notified on publish' : 'Off — new URLs wait on crawl',
          to: '/technical/indexnow',
          cta: indexOn ? 'Manage' : 'Turn on',
          icon: <Radio size={14} />,
        },
        {
          ok: true,
          label: 'Sitemap',
          detail: 'Keep pages, posts, and exclusions current',
          to: '/technical',
          cta: 'Open',
          icon: <Map size={14} />,
        },
        {
          ok: true,
          label: 'Robots.txt',
          detail: 'Block junk crawlers, keep Googlebot allowed',
          to: '/technical/robots',
          cta: 'Edit',
          icon: <FileCode size={14} />,
        },
        {
          ok: true,
          label: 'Crawlers',
          detail: crawlDetail,
          to: '/crawl-log',
          cta: 'Log',
          icon: <Bot size={14} />,
        },
      ]);
    });
  }, []);

  if (!rows) return <DashboardCardSkeleton rows={4} />;

  const problems = rows.filter((r) => !r.ok).length;

  return (
    <DashboardCard
      title="Technical SEO"
      icon={problems > 0 ? <AlertTriangle size={14} className="text-amber-600" /> : <CheckCircle2 size={14} />}
      actionLabel="All tools"
      actionTo="/technical"
    >
      <ul className="divide-y divide-gray-50 -mx-1">
        {rows.map((row) => (
          <li key={row.label}>
            <Link
              to={row.to}
              className="flex items-center gap-2.5 px-2 py-1.5 hover:bg-gray-50/80 rounded-lg group transition-colors"
            >
              <div className="relative shrink-0">
                <span className={row.ok ? 'text-emerald-600' : 'text-amber-600'}>{row.icon}</span>
                <span className={`absolute -top-0.5 -right-0.5 w-1.5 h-1.5 rounded-full ${row.ok ? 'bg-emerald-500' : 'bg-amber-500 animate-pulse'}`} />
              </div>
              <div className="min-w-0 flex-1">
                <p className="text-xs font-semibold text-gray-900 leading-none flex items-center gap-1.5">
                  {row.label}
                </p>
                <p className="text-2xs text-gray-500 truncate mt-0.5">{row.detail}</p>
              </div>
              <span className="text-2xs font-semibold text-blue-600 opacity-90 group-hover:opacity-100 group-hover:underline">
                {row.cta} →
              </span>
            </Link>
          </li>
        ))}
      </ul>
    </DashboardCard>
  );
}
