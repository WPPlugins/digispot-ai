import { Fragment } from 'react';
import { AlertTriangle, Monitor, Smartphone, Tablet } from 'lucide-react';
import { __, sprintf, _x } from '@wordpress/i18n';
import type { Overview } from '../../api/overviewApi';
import { CELL, CellFallback, CellHead, fmt, HUE, pct, ShareBar, Swatch, ThinBar } from './Band';
import { SourceChip } from './SourceChip';

const CHANNEL_HUE: Array<[RegExp, string]> = [
  [/^organic search$/i, HUE.brand],
  [/paid|cpc|ppc|display|cross-network/i, HUE.amber],
  [/direct/i, HUE.brandLight],
  [/referral/i, HUE.brandDeep],
  [/social/i, HUE.green],
];
const channelColor = (c: string) => CHANNEL_HUE.find(([re]) => re.test(c))?.[1] ?? HUE.gray;
const DEVICE: Record<string, { label: string; color: string; Icon: typeof Monitor }> = {
  mobile: { label: __('Mobile', 'digispot-ai'), color: HUE.brand, Icon: Smartphone },
  desktop: { label: __('Desktop', 'digispot-ai'), color: HUE.brandLight, Icon: Monitor },
  tablet: { label: __('Tablet', 'digispot-ai'), color: HUE.gray, Icon: Tablet },
};
const SYNC = __('Fills in after the next Google sync.', 'digispot-ai');

function Foot({ cell }: { cell: { source: Overview['audience']['channels']['source']; window_days?: number } }) {
  return (
    <div className="mt-auto pt-2.5">
      <SourceChip source={cell.source} windowDays={cell.window_days} />
    </div>
  );
}

function Channels({ cell, onRetry }: { cell: Overview['audience']['channels']; onRetry: () => void }) {
  const d = cell.data;
  return (
    <div className={`${CELL} col-span-6 flex flex-col`}>
      <CellHead label={__('Traffic sources', 'digispot-ai')} info={__('Visits by channel in the last 28 days, from Google Analytics.', 'digispot-ai')} to="/performance?tab=analytics" cta={__('Analytics', 'digispot-ai')} />
      {cell.state === 'ok' && d ? (
        <>
          <div className="mt-2 flex items-baseline gap-2">
            <span className="text-2xl font-semibold tabular-nums text-gray-900">{fmt(d.sessions)}</span>
            <span className="text-xs text-gray-600">{__('visits', 'digispot-ai')}</span>
          </div>
          <ShareBar className="mt-2" segments={d.rows.map((r) => ({ key: r.channel, share: r.share, color: channelColor(r.channel), label: r.channel }))} />
          <div className="mt-2 grid grid-cols-2 gap-x-6 gap-y-1">
            {d.rows.map((r) => (
              <div key={r.channel} className="flex items-center justify-between gap-2 text-xs">
                <Swatch color={channelColor(r.channel)} label={r.channel} />
                <span className="tabular-nums text-gray-700">
                  {fmt(r.sessions)} <span className="text-gray-500">· {pct(r.share)}</span>
                </span>
              </div>
            ))}
          </div>
          {d.paid_share >= 0.5 && (
            <p className="mt-2 flex items-start gap-1.5 text-xs text-amber-800">
              <AlertTriangle size={13} className="mt-0.5 shrink-0" aria-hidden />
              {sprintf(_x('Paid ads bring %1$s of visits; organic search brings %2$s.', '%1$s, %2$s: percentages', 'digispot-ai'), pct(d.paid_share), pct(d.organic_share))}
            </p>
          )}
        </>
      ) : (
        <CellFallback state={cell.state} needs="ga4" onRetry={onRetry} emptyText={SYNC} />
      )}
      <Foot cell={cell} />
    </div>
  );
}

function Devices({ cell, onRetry }: { cell: Overview['audience']['devices']; onRetry: () => void }) {
  const rows = cell.data?.rows ?? [];
  const hasVisits = rows.some((r) => r.sessions != null);
  const hasClicks = rows.some((r) => r.clicks != null);
  return (
    <div className={`${CELL} col-span-3 flex flex-col`}>
      <CellHead label={__('Devices', 'digispot-ai')} info={__('Visits (Analytics) and search clicks (Search Console) by device, last 28 days.', 'digispot-ai')} />
      {cell.state === 'ok' && rows.length ? (
        <>
          <ShareBar className="mt-3" segments={rows.map((r) => ({ key: r.device, share: r.share, color: DEVICE[r.device]?.color ?? HUE.gray, label: DEVICE[r.device]?.label ?? r.device }))} />
          <div className="mt-2.5 grid grid-cols-[minmax(0,1fr)_auto_auto] items-center gap-x-3 gap-y-1 text-xs">
            <span />
            <span className="text-right text-3xs text-gray-500">{hasVisits ? __('Visits', 'digispot-ai') : ''}</span>
            <span className="text-right text-3xs text-gray-500">{hasClicks ? __('Clicks', 'digispot-ai') : ''}</span>
            {rows.map((r) => {
              const m = DEVICE[r.device] ?? { label: r.device, color: HUE.gray, Icon: Monitor };
              return (
                <Fragment key={r.device}>
                  <span className="flex min-w-0 items-center gap-1.5 text-gray-700">
                    <m.Icon size={13} className="shrink-0 text-gray-500" aria-hidden />
                    <span className="truncate">{m.label}</span>
                    <b className="font-semibold tabular-nums text-gray-900">{pct(r.share)}</b>
                  </span>
                  <span className="text-right tabular-nums text-gray-600">{r.sessions != null ? fmt(r.sessions) : ''}</span>
                  <span className="text-right tabular-nums text-gray-600">{r.clicks != null ? fmt(r.clicks) : ''}</span>
                </Fragment>
              );
            })}
          </div>
        </>
      ) : (
        <CellFallback state={cell.state} needs="ga4" onRetry={onRetry} emptyText={SYNC} />
      )}
      <Foot cell={cell} />
    </div>
  );
}

function Places({ cell, onRetry }: { cell: Overview['audience']['places']; onRetry: () => void }) {
  const d = cell.data;
  const max = Math.max(0.0001, ...(d?.rows ?? []).map((r) => r.share));
  return (
    <div className={`${CELL} col-span-3 flex flex-col`}>
      <CellHead
        label={d?.level === 'country' ? __('Top countries', 'digispot-ai') : __('Top cities', 'digispot-ai')}
        info={__('Where visits come from in the last 28 days, from Google Analytics.', 'digispot-ai')}
      />
      {cell.state === 'ok' && d ? (
        <>
          <div className="mt-2.5 space-y-1.5">
            {d.rows.map((r) => (
              <div key={`${r.name}-${r.country}`} className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-2 gap-y-0.5 text-xs">
                <span className="truncate text-gray-700" title={r.country ? `${r.name}, ${r.country}` : r.name}>
                  {r.name}
                </span>
                <span className="tabular-nums text-gray-900">
                  {fmt(r.sessions)} <span className="text-2xs text-gray-500">{pct(r.share)}</span>
                </span>
                <span className="col-span-2">
                  <ThinBar share={r.share / max} />
                </span>
              </div>
            ))}
          </div>
          {d.level === 'country' && <p className="mt-2 text-2xs text-gray-500">{__('City detail fills in after the next Google sync.', 'digispot-ai')}</p>}
        </>
      ) : (
        <CellFallback state={cell.state} needs="ga4" onRetry={onRetry} emptyText={SYNC} />
      )}
      <Foot cell={cell} />
    </div>
  );
}

/** Who the traffic is: channel mix, devices and top cities. */
export function AudienceRow({ audience, onRetry }: { audience: Overview['audience']; onRetry: () => void }) {
  return (
    <div className="grid grid-cols-12 gap-3">
      <Channels cell={audience.channels} onRetry={onRetry} />
      <Devices cell={audience.devices} onRetry={onRetry} />
      <Places cell={audience.places} onRetry={onRetry} />
    </div>
  );
}

export default AudienceRow;
