import { useState, type ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { AlertTriangle } from 'lucide-react';
import { __, _n, sprintf, _x } from '@wordpress/i18n';
import { InfoTooltip } from '../ui/info-tooltip';
import { AddonSlot } from '../../sdk/AddonSlot';
import { useAddonRegistry } from '../../sdk/hooks';
import { slotEntries } from '../../sdk/registry';
import { getSiteAge } from '../../api/cloudAPI';
import type { Buckets, Overview } from '../../api/overviewApi';
import MiniSparkline from './MiniSparkline';
import { CellFallback, DeltaChip, fmt, HUE, pct } from './Band';
import { SourceChip } from './SourceChip';
import { LockedProCell } from './LockedProCell';
import type { CellSource } from '../../api/overviewApi';

function Tile({
  label,
  info,
  source,
  windowDays,
  warn,
  chipLabel,
  alert,
  spark,
  className = '',
  children,
}: {
  label: string;
  info: string;
  source: CellSource;
  windowDays?: number;
  warn?: boolean;
  chipLabel?: string;
  alert?: boolean;
  spark?: ReactNode;
  className?: string;
  children: ReactNode;
}) {
  return (
    <div className={`flex min-w-0 flex-col bg-white px-4 py-3 ${alert ? 'bg-amber-50/70 shadow-[inset_0_2px_0_#dba617]' : ''} ${className}`}>
      <span className="flex items-center gap-1">
        <span className="whitespace-nowrap text-2xs font-semibold uppercase tracking-wide text-gray-500">{label}</span>
        <InfoTooltip content={info} />
      </span>
      <div className="flex-1">{children}</div>
      <div className="mt-2.5 space-y-2">
        {spark}
        <SourceChip source={source} windowDays={windowDays} warn={warn} label={chipLabel} />
      </div>
    </div>
  );
}

const Value = ({ children, muted }: { children: ReactNode; muted?: boolean }) => (
  <div className={`mt-1.5 flex items-center gap-2 whitespace-nowrap text-3xl font-semibold leading-tight tracking-tight tabular-nums ${muted ? 'text-gray-400' : 'text-gray-900'}`}>{children}</div>
);
const Sub = ({ children }: { children: ReactNode }) => <div className="mt-0.5 text-xs text-gray-600">{children}</div>;
const Line = ({ k, v }: { k: string; v: ReactNode }) => (
  <div className="flex items-baseline justify-between gap-2 text-xs">
    <span className="text-gray-600">{k}</span>
    <span className="font-medium tabular-nums text-gray-900">{v}</span>
  </div>
);

const BUCKETS: Array<{ key: keyof Buckets; label: string; to?: string }> = [
  { key: 'top3', label: __('Top 3', 'digispot-ai') },
  { key: 'p4_10', label: __('4–10', 'digispot-ai') },
  { key: 'p11_20', label: __('11–20', 'digispot-ai'), to: '/search-ai/keywords?tab=potential' },
  { key: 'p21', label: __('21+', 'digispot-ai') },
];

function PositionBars({ seen, all, min }: { seen: Buckets; all: Buckets; min: number }) {
  const max = Math.max(1, ...BUCKETS.map((b) => seen[b.key]));
  const grid = 'grid grid-cols-[40px_1fr_44px_36px] items-center gap-2';
  return (
    <div className="mt-2 space-y-0.5">
      <div className={`${grid} text-3xs text-gray-500`}>
        <span />
        <span />
        <span className="text-right" title={sprintf(__('Searches with %s+ impressions, where the average position is reliable', 'digispot-ai'), min)}>
          {sprintf(_x('%s+ impr.', '%s: minimum impressions', 'digispot-ai'), min)}
        </span>
        <span className="text-right">{__('All', 'digispot-ai')}</span>
      </div>
      {BUCKETS.map((b, i) => {
        const body = (
          <>
            <span className="whitespace-nowrap text-xs text-gray-600">{b.label}</span>
            <span className="h-1.5 overflow-hidden rounded-full bg-gray-100">
              <span className="block h-full rounded-full bg-brand-500" style={{ width: `${seen[b.key] ? Math.max(2, (seen[b.key] / max) * 100) : 0}%`, opacity: 1 - i * 0.18 }} />
            </span>
            <b className="text-right text-xs font-semibold tabular-nums text-gray-900">{fmt(seen[b.key])}</b>
            <span className="text-right text-2xs tabular-nums text-gray-500">{fmt(all[b.key])}</span>
          </>
        );
        return b.to ? (
          <Link key={b.key} to={b.to} className={`${grid} -mx-1 rounded px-1 py-px hover:bg-gray-50`} title={__('Page 2: closest to a page-one win', 'digispot-ai')}>
            {body}
          </Link>
        ) : (
          <div key={b.key} className={`${grid} py-px`}>
            {body}
          </div>
        );
      })}
    </div>
  );
}

function PagesFunnel({ d, gsc }: { d: NonNullable<Overview['kpi']['pages']['data']>; gsc: boolean }) {
  const reached = d.in_search ?? d.indexed ?? d.indexable;
  const rows: Array<{ k: string; v: number | null; hint: string }> = [
    { k: __('Indexable', 'digispot-ai'), v: d.indexable, hint: __('Published pages that ask to be indexed', 'digispot-ai') },
    {
      k: d.inspected ? sprintf(_x('Indexed (of %s checked)', '%s: pages checked', 'digispot-ai'), fmt(d.inspected)) : __('Indexed', 'digispot-ai'),
      v: d.indexed,
      hint: __('Google URL Inspection results for the pages checked so far', 'digispot-ai'),
    },
    { k: __('Showing in search', 'digispot-ai'), v: d.in_search, hint: __('Pages with at least one impression in 28 days', 'digispot-ai') },
    { k: __('Getting clicks', 'digispot-ai'), v: d.with_clicks, hint: __('Pages with at least one click in 28 days', 'digispot-ai') },
  ];
  const base = Math.max(1, d.published);
  return (
    <>
      <Value>
        {fmt(reached)}
        <span className="text-sm font-medium text-gray-500">/ {fmt(d.published)}</span>
      </Value>
      <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-gray-100" role="img" aria-label={sprintf(__('%1$s of %2$s published pages', 'digispot-ai'), fmt(reached), fmt(d.published))}>
        <span className="block h-full rounded-full bg-brand-500" style={{ width: `${Math.min(100, ((reached ?? 0) / base) * 100)}%` }} />
      </div>
      <div className="mt-2 space-y-0.5">
        {rows.map((r) => (
          <div key={r.k} title={r.hint}>
            <Line k={r.k} v={r.v == null ? '—' : fmt(r.v)} />
          </div>
        ))}
      </div>
      {!!d.not_indexed && (
        <Link to="/performance?tab=search-console&bucket=not_indexed" className="mt-1.5 inline-block text-xs font-medium text-amber-800 hover:underline">
          {sprintf(_n('%s not indexed', '%s not indexed', d.not_indexed, 'digispot-ai'), fmt(d.not_indexed))} →
        </Link>
      )}
      {!gsc && <CellFallback state="not_connected" needs="gsc" />}
    </>
  );
}

function DomainAge({ cell, onLooked }: { cell: Overview['kpi']['domain_age']; onLooked: () => void }) {
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  if (cell.state === 'not_connected') return <CellFallback state="not_connected" needs="account" />;
  if (cell.state === 'error') return <CellFallback state="error" onRetry={onLooked} />;
  const d = cell.data;
  if (cell.state === 'ok' && d) {
    const years = d.age_days != null ? Math.floor(d.age_days / 365.25) : null;
    const since = d.birth_at ? new Date(d.birth_at).toLocaleDateString(undefined, { month: 'short', year: 'numeric' }) : null;
    return (
      <p className="mt-2 text-xs text-gray-700">
        {years != null && <b className="font-semibold text-gray-900">{sprintf(_n('Domain age: %s year', 'Domain age: %s years', years, 'digispot-ai'), years)}</b>}
        {since && <span className="text-gray-600"> · {sprintf(_x('registered %s', '%s: month and year', 'digispot-ai'), since)}</span>}
      </p>
    );
  }
  const look = () => {
    setBusy(true);
    setErr(null);
    getSiteAge()
      .then((r) => {
        if (!r.ok) setErr(r.message || __('Domain age is not available for this site.', 'digispot-ai'));
        onLooked();
      })
      .catch((e) => setErr(e instanceof Error ? e.message : String(e)))
      .finally(() => setBusy(false));
  };
  return (
    <p className="mt-2 text-xs">
      <button type="button" onClick={look} disabled={busy} className="font-medium text-brand-600 hover:underline disabled:opacity-60">
        {busy ? __('Looking up…', 'digispot-ai') : __('Look up domain age (free)', 'digispot-ai')}
      </button>
      {err && <span className="block text-2xs text-gray-600">{err}</span>}
    </p>
  );
}

/** "How is the business doing in search?" — five facts in one bordered row. */
export function KpiBand({ o, onRetry, onRefresh }: { o: Overview; onRetry: () => void; onRefresh: () => void }) {
  const reg = useAddonRegistry();
  const { clicks, queries, pages, domain_age, key_events } = o.kpi;
  const authoritySlot = slotEntries('overview.authority', reg).length > 0;
  const showLocked = !authoritySlot && o.connections.teasers && !o.connections.pro;
  const span = 'col-span-2 min-[1600px]:col-span-1';
  const wide = 'col-span-3 min-[1600px]:col-span-1';
  const ke = key_events.data;
  const keWarn = key_events.state === 'ok' && !!ke && ke.key_events === 0 && ke.sessions > 0;
  const spark = (o.trends.clicks ?? []).map((p) => p.clicks);

  return (
    <div className="grid grid-cols-6 gap-px overflow-hidden rounded-card border border-gray-200 bg-gray-200 min-[1600px]:grid-cols-5">
      <Tile
        className={span}
        label={__('Organic clicks', 'digispot-ai')}
        info={__('Clicks from Google search results to your site in the last 28 days, compared with the 28 days before.', 'digispot-ai')}
        source="gsc"
        windowDays={28}
        spark={clicks.state === 'ok' && spark.length > 1 ? <MiniSparkline values={spark} color={HUE.brand} /> : undefined}
      >
        {clicks.state === 'ok' && clicks.data ? (
          <>
            <Value>
              {fmt(clicks.data.clicks)}
              <DeltaChip value={clicks.data.delta_pct} />
            </Value>
            <Sub>
              {clicks.data.prev != null
                ? sprintf(_x('%s in the prior 28 days', '%s: clicks', 'digispot-ai'), fmt(clicks.data.prev))
                : sprintf(_x('%s impressions', '%s: impressions', 'digispot-ai'), fmt(clicks.data.impressions))}
            </Sub>
            <div className="mt-2 space-y-0.5">
              <Line k={__('Click-through rate', 'digispot-ai')} v={`${clicks.data.ctr.toFixed(1)}%`} />
              <Line k={__('Average position', 'digispot-ai')} v={clicks.data.position ? clicks.data.position.toFixed(1) : '—'} />
              <Line k={__('Non-brand share', 'digispot-ai')} v={clicks.data.non_brand_share == null ? '—' : pct(clicks.data.non_brand_share)} />
            </div>
          </>
        ) : (
          <>
            <Value muted>—</Value>
            <CellFallback state={clicks.state} needs="gsc" hint={__('Clicks from Google over 28 days, and how they changed.', 'digispot-ai')} onRetry={onRetry} emptyText={__('Fills in after the next Search Console sync.', 'digispot-ai')} />
          </>
        )}
      </Tile>

      <Tile
        className={span}
        label={__('Search queries', 'digispot-ai')}
        info={__('Searches your pages appeared for in 28 days, grouped by average position. The bars count searches with 10 or more impressions, where the position is reliable.', 'digispot-ai')}
        source="gsc"
        windowDays={28}
      >
        {queries.state === 'ok' && queries.data ? (
          <>
            <Value>{fmt(queries.data.total)}</Value>
            <Sub>{sprintf(_x('%1$s with %2$s+ impressions', '%1$s: searches, %2$s: minimum impressions', 'digispot-ai'), fmt(queries.data.meaningful), queries.data.min_impressions)}</Sub>
            <PositionBars seen={queries.data.seen} all={queries.data.all} min={queries.data.min_impressions} />
          </>
        ) : (
          <>
            <Value muted>—</Value>
            <CellFallback state={queries.state} needs="gsc" hint={__('The searches your pages show up for, by position.', 'digispot-ai')} onRetry={onRetry} emptyText={__('Fills in after the next Search Console sync.', 'digispot-ai')} />
          </>
        )}
      </Tile>

      <Tile
        className={span}
        label={__('Pages in search', 'digispot-ai')}
        info={__('Published pages, how many can be indexed, what Google says about the pages checked, and how many show up and get clicks.', 'digispot-ai')}
        source="audit_gsc"
        windowDays={o.connections.gsc ? 28 : undefined}
      >
        {pages.state === 'ok' && pages.data ? <PagesFunnel d={pages.data} gsc={o.connections.gsc} /> : <CellFallback state={pages.state} onRetry={onRetry} />}
      </Tile>

      <Tile
        className={wide}
        label={__('Authority', 'digispot-ai')}
        info={__('How established the site is: domain age (a free lookup), plus linking sites and backlinks with Digispot AI Pro.', 'digispot-ai')}
        source="cloud"
        chipLabel={authoritySlot ? __('Digispot AI', 'digispot-ai') : __('Domain lookup', 'digispot-ai')}
      >
        {authoritySlot && <AddonSlot name="overview.authority" className="mt-1.5" props={{ domainAge: domain_age.data }} />}
        {showLocked && <LockedProCell className="mt-2" text={__('Sites linking to you, backlinks and authority score.', 'digispot-ai')} to="/search-ai/backlinks" />}
        <DomainAge cell={domain_age} onLooked={onRefresh} />
      </Tile>

      <Tile
        className={wide}
        label={__('Key events', 'digispot-ai')}
        info={__('Actions you marked as key events in Google Analytics, such as enquiries, calls and bookings, in the last 28 days.', 'digispot-ai')}
        source="ga4"
        windowDays={28}
        warn={keWarn}
        alert={keWarn}
      >
        {key_events.state === 'ok' && ke ? (
          <>
            <Value>
              {fmt(ke.key_events)}
              <DeltaChip value={ke.delta_pct} />
            </Value>
            <Sub>{sprintf(_n('from %s visit', 'from %s visits', ke.sessions, 'digispot-ai'), fmt(ke.sessions))}</Sub>
            {keWarn && (
              <p className="mt-2 flex items-start gap-1.5 text-xs font-medium text-amber-800">
                <AlertTriangle size={13} className="mt-0.5 shrink-0" aria-hidden />
                {__('No key events recorded. Mark enquiries, calls and bookings as key events in Google Analytics.', 'digispot-ai')}
              </p>
            )}
          </>
        ) : (
          <>
            <Value muted>—</Value>
            <CellFallback state={key_events.state} needs="ga4" hint={__('The actions visitors take, like calls and form sends.', 'digispot-ai')} onRetry={onRetry} emptyText={__('Fills in after the next Analytics sync.', 'digispot-ai')} />
          </>
        )}
      </Tile>
    </div>
  );
}

export default KpiBand;
