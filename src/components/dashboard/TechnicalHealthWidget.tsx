import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { AlertTriangle, CheckCircle2, Radio, ShieldAlert, Map, FileCode, Bot, CalendarClock, ScanSearch } from 'lucide-react';
import { get404Stats } from '../../api/monitor404Api';
import { getIndexNowConfig } from '../../api/indexnowApi';
import { getCrawlStats } from '../../api/crawlLogAPI';
import { getSiteAge, formatAge } from '../../api/cloudAPI';
import { getIndexStatusSummary } from '../../api/googleApi';
import { DashboardCard, DashboardCardSkeleton } from './DashboardCard';
import { formatCompact } from './format';
import { __, _n, _x, sprintf } from '@wordpress/i18n';

type Row = {
  /** true = checked and fine, false = needs attention, null = a tool to review (nothing measured). */
  ok: boolean | null;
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
      getSiteAge().catch(() => null),
      getIndexStatusSummary().catch(() => null),
    ]).then(([four, indexNow, crawl, age, index]) => {
      const unresolved = four?.total_urls ?? 0;
      const hits = four?.total_hits ?? 0;
      const indexOn = !!indexNow?.enabled;
      const crawlVerified = crawl?.totals?.verified ?? 0;
      const crawlHits = crawl?.totals?.hits ?? 0;
      const crawlDetail =
        crawlHits > 0
          ? crawlVerified > 0
            ? sprintf(_x('%s verified hits logged', '%s: crawl verified', 'digispot-ai'), formatCompact(crawlVerified))
            : sprintf(_x('%s hits logged', '%s: crawl hits', 'digispot-ai'), formatCompact(crawlHits))
          : __('No crawler hits yet', 'digispot-ai');

      setRows([
        {
          ok: unresolved === 0,
          label: '404s',
          detail:
            unresolved > 0
              ? sprintf(_x('%1$s URLs · %2$s hits lost', '%1$s: unresolved, %2$s: hits', 'digispot-ai'), formatCompact(unresolved), formatCompact(hits))
              : __('No unresolved broken URLs', 'digispot-ai'),
          to: '/technical/redirects',
          cta: unresolved > 0 ? __('Fix now', 'digispot-ai') : __('Review', 'digispot-ai'),
          icon: unresolved > 0 ? <ShieldAlert size={14} /> : <CheckCircle2 size={14} />,
        },
        {
          ok: indexOn,
          label: 'IndexNow',
          detail: indexOn ? __('Bing/Yandex notified on publish', 'digispot-ai') : __('Off — new URLs wait on crawl', 'digispot-ai'),
          to: '/technical/indexnow',
          cta: indexOn ? __('Manage', 'digispot-ai') : __('Turn on', 'digispot-ai'),
          icon: <Radio size={14} />,
        },
        {
          ok: null,
          label: __('Sitemap', 'digispot-ai'),
          detail: __('Keep pages, posts, and exclusions current', 'digispot-ai'),
          to: '/technical',
          cta: __('Open', 'digispot-ai'),
          icon: <Map size={14} />,
        },
        {
          ok: null,
          label: 'Robots.txt',
          detail: __('Block junk crawlers, keep Googlebot allowed', 'digispot-ai'),
          to: '/technical/robots',
          cta: __('Edit', 'digispot-ai'),
          icon: <FileCode size={14} />,
        },
        {
          ok: crawlHits > 0 ? true : null,
          label: __('Crawlers', 'digispot-ai'),
          detail: crawlDetail,
          to: '/crawl-log',
          cta: __('Log', 'digispot-ai'),
          icon: <Bot size={14} />,
        },
        ...(index?.connected
          ? [
              {
                ok: index.counts.not_indexed === 0,
                label: __('Index status', 'digispot-ai'),
                detail:
                  index.inspected === 0
                    ? __('Google checks queued — first results within a day', 'digispot-ai')
                    : index.counts.not_indexed > 0
                      ? sprintf(_x('%1$s not indexed · %2$s indexed', '%1$s: not indexed, %2$s: indexed', 'digispot-ai'), index.counts.not_indexed, index.counts.indexed)
                      : sprintf(_x('%1$s of %2$s checked pages indexed', '%1$s: indexed, %2$s: inspected', 'digispot-ai'), index.counts.indexed, index.inspected),
                to: '/performance',
                cta: index.counts.not_indexed > 0 ? __('Review', 'digispot-ai') : __('Details', 'digispot-ai'),
                icon: <ScanSearch size={14} />,
              },
            ]
          : []),
        {
          // Free Digispot lookup: registration date matters for trust/sandbox expectations.
          ok: null,
          label: __('Domain age', 'digispot-ai'),
          detail:
            age?.connected && age.ok && age.data?.birth_at
              ? sprintf(_x('%1$s · registered %2$s', '%1$s: age days, %2$s: slice', 'digispot-ai'), formatAge(age.data.age_days), String(age.data.birth_at).slice(0, 10))
              : age?.connected
                ? __('Registration date not available for this domain', 'digispot-ai')
                : __('Connect Digispot to see the registration date', 'digispot-ai'),
          to: '/settings/cloud',
          cta: age?.connected ? __('Details', 'digispot-ai') : __('Connect', 'digispot-ai'),
          icon: <CalendarClock size={14} />,
        },
      ]);
    });
  }, []);

  if (!rows) return <DashboardCardSkeleton rows={4} />;

  const problems = rows.filter((r) => r.ok === false).length;
  const tone = (ok: boolean | null) =>
    ok === false
      ? { icon: 'text-amber-600', dot: 'bg-amber-500', tile: 'border-amber-200/80 bg-amber-50/40 hover:bg-amber-50/70' }
      : ok
        ? { icon: 'text-emerald-600', dot: 'bg-emerald-500', tile: 'border-gray-100 bg-white hover:bg-gray-50/80' }
        : { icon: 'text-gray-500', dot: 'bg-gray-300', tile: 'border-gray-100 bg-white hover:bg-gray-50/80' };

  return (
    <DashboardCard
      title={__('Technical SEO', 'digispot-ai')}
      icon={problems > 0 ? <AlertTriangle size={14} className="text-amber-600" /> : <CheckCircle2 size={14} />}
      actionLabel={__('All tools', 'digispot-ai')}
      actionTo="/technical"
    >
      <p className="mb-2 text-2xs text-gray-500">
        {problems > 0
          ? sprintf(_n('%d item needs attention', '%d items need attention', problems, 'digispot-ai'), problems)
          : __('Nothing needs attention', 'digispot-ai')}
      </p>
      {/* Scannable tiles: problems first, then checked items, then tools to review. */}
      <ul className="grid grid-cols-1 sm:grid-cols-2 gap-1.5">
        {[...rows]
          .sort((a, b) => (a.ok === false ? 0 : a.ok ? 1 : 2) - (b.ok === false ? 0 : b.ok ? 1 : 2))
          .map((row) => {
            const t = tone(row.ok);
            return (
              <li key={row.label} className="min-w-0">
                <Link
                  to={row.to}
                  className={`group flex h-full items-start gap-2 rounded-lg border px-2.5 py-2 transition-colors ${t.tile}`}
                >
                  <span className={`relative mt-0.5 shrink-0 ${t.icon}`}>
                    {row.icon}
                    <span className={`absolute -top-0.5 -right-0.5 h-1.5 w-1.5 rounded-full ${t.dot}`} aria-hidden="true" />
                  </span>
                  <span className="min-w-0 flex-1">
                    <span className="flex items-center justify-between gap-2">
                      <span className="text-xs font-semibold leading-tight text-gray-900">{row.label}</span>
                      <span className="shrink-0 text-2xs font-semibold text-blue-600 group-hover:underline">{row.cta} →</span>
                    </span>
                    <span className="mt-0.5 block truncate text-2xs text-gray-500" title={row.detail}>
                      {row.detail}
                    </span>
                  </span>
                </Link>
              </li>
            );
          })}
      </ul>
    </DashboardCard>
  );
}
