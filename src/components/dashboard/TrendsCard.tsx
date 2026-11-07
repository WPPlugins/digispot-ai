import type { ReactNode } from 'react';
import { Area, AreaChart, Bar, BarChart, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { __ } from '@wordpress/i18n';
import { AddonSlot } from '../../sdk/AddonSlot';
import type { Overview } from '../../api/overviewApi';
import { CellHead, DeltaChip, fmt, HUE, Swatch } from './Band';
import { SEVERITY } from './DoNextList';
import { SourceChip } from './SourceChip';

const day = (iso: string) => {
  const d = new Date(`${iso}T00:00:00`);
  return Number.isNaN(d.getTime()) ? iso : d.toLocaleDateString(undefined, { day: 'numeric', month: 'short' });
};
const sum = (a: number[]) => a.reduce((x, y) => x + y, 0);
const TIP = { fontSize: 12, borderRadius: 6, border: '1px solid #dcdcde', padding: '4px 8px' };

function Tile({ title, value, delta, sub, chip, legend, children }: { title: string; value: ReactNode; delta?: ReactNode; sub?: ReactNode; chip: ReactNode; legend?: ReactNode; children: ReactNode | null }) {
  return (
    <div className="flex min-w-0 flex-col bg-white px-4 py-3">
      <CellHead label={title} />
      <div className="mt-1 flex items-center gap-2">
        <span className="text-2xl font-semibold leading-tight tabular-nums text-gray-900">{value}</span>
        {delta}
      </div>
      <div className="min-h-[16px] text-2xs text-gray-600">{sub}</div>
      {children ? <div className="mt-1.5 h-28">{children}</div> : null}
      {legend && <div className="mt-1 flex flex-wrap gap-x-3 gap-y-0.5">{legend}</div>}
      <div className="mt-2">{chip}</div>
    </div>
  );
}

const Empty = ({ children }: { children: ReactNode }) => <div className="flex h-full items-center rounded border border-dashed border-gray-300 px-3 text-xs text-gray-600">{children}</div>;

/** "Which way is it heading?" — audit and site scores, issues, organic clicks and visits over time. */
export function TrendsCard({ trends, connections }: { trends: Overview['trends']; connections: Overview['connections'] }) {
  const snaps = trends.snapshots ?? [];
  const few = snaps.length < 2;
  const scored = snaps.filter((s) => s.audit_score != null);
  const firstScore = scored[0]?.audit_score ?? null;
  const lastScore = scored[scored.length - 1]?.audit_score ?? null;
  // Days before the first audit have no issue counts (null), never a fake zero.
  const issueDays = snaps.filter((s) => s.critical != null);
  const issuesOf = (s: (typeof snaps)[number] | undefined) => (s ? (s.critical ?? 0) + (s.high ?? 0) + (s.medium ?? 0) : null);
  const issuesNow = issuesOf(issueDays[issueDays.length - 1]);
  const issuesThen = issueDays.length > 1 ? issuesOf(issueDays[0]) : null;
  const clicks = trends.clicks ?? [];
  const clickVals = clicks.map((c) => c.clicks);
  const last28 = sum(clickVals.slice(-28));
  const prev28 = clickVals.length >= 56 ? sum(clickVals.slice(-56, -28)) : null;
  const split = trends.sessions && trends.sessions.length > 1 ? trends.sessions : null;
  const total = trends.sessions_total ?? [];
  const sessions28 = split ? sum(split.slice(-28).map((s) => s.organic + s.paid + s.other)) : sum(total.slice(-28).map((s) => s.sessions));
  const SNAP_EMPTY = __('Trends fill in daily from today.', 'digispot-ai');

  return (
    <div className="space-y-3">
      <div className="grid grid-cols-2 gap-px overflow-hidden rounded-card border border-gray-200 bg-gray-200 min-[1600px]:grid-cols-4">
        <Tile
          title={__('Audit score', 'digispot-ai')}
          value={lastScore ?? '—'}
          delta={!few && firstScore != null && lastScore != null ? <DeltaChip value={lastScore - firstScore} suffix="" /> : undefined}
          sub={!few ? __('Per day, with site health', 'digispot-ai') : SNAP_EMPTY}
          chip={<SourceChip source="audit" label={__('Audit · daily', 'digispot-ai')} />}
          legend={!few ? <><Swatch color={HUE.brand} label={__('Page audit', 'digispot-ai')} /><Swatch color={HUE.grayDark} label={__('Site health', 'digispot-ai')} /></> : undefined}
        >
          {few ? null : (
            <ResponsiveContainer width="100%" height="100%">
              <LineChart data={snaps} margin={{ top: 4, right: 4, bottom: 0, left: 4 }}>
                <XAxis dataKey="date" hide />
                <YAxis hide domain={[0, 100]} />
                <Tooltip contentStyle={TIP} labelFormatter={(l) => day(String(l))} />
                <Line type="monotone" dataKey="audit_score" name={__('Page audit', 'digispot-ai')} stroke={HUE.brand} strokeWidth={2} dot={false} connectNulls />
                <Line type="monotone" dataKey="site_score" name={__('Site health', 'digispot-ai')} stroke={HUE.grayDark} strokeWidth={1.5} strokeDasharray="4 3" dot={false} connectNulls />
              </LineChart>
            </ResponsiveContainer>
          )}
        </Tile>

        <Tile
          title={__('Pages with issues', 'digispot-ai')}
          value={issuesNow == null ? '—' : fmt(issuesNow)}
          delta={!few && issuesNow != null && issuesThen != null ? <DeltaChip value={issuesNow - issuesThen} suffix="" goodWhenDown /> : undefined}
          sub={!few ? __('Critical, high and medium, per day', 'digispot-ai') : SNAP_EMPTY}
          chip={<SourceChip source="audit" label={__('Audit · daily', 'digispot-ai')} />}
          legend={!few ? (['critical', 'high', 'medium'] as const).map((k) => <Swatch key={k} color={SEVERITY[k].color} label={SEVERITY[k].label} />) : undefined}
        >
          {few ? null : (
            <ResponsiveContainer width="100%" height="100%">
              <BarChart data={snaps} margin={{ top: 4, right: 4, bottom: 0, left: 4 }} barCategoryGap={1}>
                <XAxis dataKey="date" hide />
                <YAxis hide />
                <Tooltip contentStyle={TIP} labelFormatter={(l) => day(String(l))} cursor={{ fill: '#f0f0f1' }} />
                <Bar dataKey="critical" stackId="i" name={SEVERITY.critical.label} fill={SEVERITY.critical.color} />
                <Bar dataKey="high" stackId="i" name={SEVERITY.high.label} fill={SEVERITY.high.color} />
                <Bar dataKey="medium" stackId="i" name={SEVERITY.medium.label} fill={SEVERITY.medium.color} />
              </BarChart>
            </ResponsiveContainer>
          )}
        </Tile>

        <Tile
          title={__('Organic clicks', 'digispot-ai')}
          value={clicks.length ? fmt(last28) : '—'}
          delta={prev28 ? <DeltaChip value={Math.round(((last28 - prev28) / prev28) * 1000) / 10} /> : undefined}
          sub={clicks.length ? __('Last 28 days; chart shows 90', 'digispot-ai') : undefined}
          chip={<SourceChip source="gsc" windowDays={90} />}
        >
          {clicks.length > 1 ? (
            <ResponsiveContainer width="100%" height="100%">
              <AreaChart data={clicks} margin={{ top: 4, right: 4, bottom: 0, left: 4 }}>
                <XAxis dataKey="date" hide />
                <YAxis hide />
                <Tooltip contentStyle={TIP} labelFormatter={(l) => day(String(l))} />
                <Area type="monotone" dataKey="clicks" name={__('Clicks', 'digispot-ai')} stroke={HUE.brand} strokeWidth={1.75} fill={HUE.brand} fillOpacity={0.12} />
              </AreaChart>
            </ResponsiveContainer>
          ) : (
            <Empty>{connections.gsc ? __('Fills in after the next Search Console sync.', 'digispot-ai') : __('Connect Search Console to see clicks over time.', 'digispot-ai')}</Empty>
          )}
        </Tile>

        <Tile
          title={__('Visits', 'digispot-ai')}
          value={split || total.length ? fmt(sessions28) : '—'}
          sub={split || total.length ? __('Last 28 days; chart shows 90', 'digispot-ai') : undefined}
          chip={<SourceChip source="ga4" windowDays={90} />}
          legend={split ? <><Swatch color={HUE.brand} label={__('Organic', 'digispot-ai')} /><Swatch color={HUE.amber} label={__('Paid', 'digispot-ai')} /><Swatch color={HUE.gray} label={__('Other', 'digispot-ai')} /></> : undefined}
        >
          {split ? (
            <ResponsiveContainer width="100%" height="100%">
              <AreaChart data={split} margin={{ top: 4, right: 4, bottom: 0, left: 4 }}>
                <XAxis dataKey="date" hide />
                <YAxis hide />
                <Tooltip contentStyle={TIP} labelFormatter={(l) => day(String(l))} />
                <Area type="monotone" dataKey="organic" stackId="s" name={__('Organic', 'digispot-ai')} stroke={HUE.brand} fill={HUE.brand} fillOpacity={0.75} />
                <Area type="monotone" dataKey="paid" stackId="s" name={__('Paid', 'digispot-ai')} stroke={HUE.amber} fill={HUE.amber} fillOpacity={0.75} />
                <Area type="monotone" dataKey="other" stackId="s" name={__('Other', 'digispot-ai')} stroke={HUE.gray} fill={HUE.gray} fillOpacity={0.6} />
              </AreaChart>
            </ResponsiveContainer>
          ) : total.length > 1 ? (
            <ResponsiveContainer width="100%" height="100%">
              <AreaChart data={total} margin={{ top: 4, right: 4, bottom: 0, left: 4 }}>
                <XAxis dataKey="date" hide />
                <YAxis hide />
                <Tooltip contentStyle={TIP} labelFormatter={(l) => day(String(l))} />
                <Area type="monotone" dataKey="sessions" name={__('Visits', 'digispot-ai')} stroke={HUE.brand} strokeWidth={1.75} fill={HUE.brand} fillOpacity={0.12} />
              </AreaChart>
            </ResponsiveContainer>
          ) : (
            <Empty>{connections.ga4 ? __('Fills in after the next Analytics sync.', 'digispot-ai') : __('Connect Google Analytics to see visits over time.', 'digispot-ai')}</Empty>
          )}
        </Tile>
      </div>
      <AddonSlot name="overview.trends" className="grid grid-cols-2 gap-3" />
    </div>
  );
}

export default TrendsCard;
