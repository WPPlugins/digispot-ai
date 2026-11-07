import type { ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { __, _n, sprintf, _x } from '@wordpress/i18n';
import { AddonSlot } from '../../sdk/AddonSlot';
import type { Overview } from '../../api/overviewApi';
import { Band, CELL, CellFallback, CellHead, Stat, fmt, pct } from './Band';
import { SourceChip } from './SourceChip';

type Tone = 'good' | 'watch' | 'act' | 'neutral';
const TONE: Record<Tone, string> = {
  good: 'border-l-green-600',
  watch: 'border-l-amber-500',
  act: 'border-l-red-600',
  neutral: 'border-l-gray-300',
};

function LocalTile({ label, value, sub, tone, to }: { label: string; value: ReactNode; sub: string; tone: Tone; to: string }) {
  return (
    <Link to={to} className={`block min-w-0 rounded-md border-l-[3px] bg-gray-50 px-3 py-2.5 hover:bg-gray-100 ${TONE[tone]}`}>
      <div className="truncate text-2xs font-semibold uppercase tracking-wide text-gray-500">{label}</div>
      <div className="mt-0.5 text-xl font-semibold leading-tight tabular-nums text-gray-900">{value}</div>
      <div className="truncate text-2xs text-gray-600" title={sub}>
        {sub}
      </div>
    </Link>
  );
}

function LocalBlock({ local, ga4 }: { local: NonNullable<Overview['local']>; ga4: boolean }) {
  const to = '/appearance/local-seo';
  const places = local.places.join(', ');
  return (
    <div className={CELL}>
      <CellHead label={__('Local business', 'digispot-ai')} info={__('Your business locations, whether each has its own page, local audit issues, and how much traffic and search comes from the places you serve.', 'digispot-ai')} to={to} cta={__('Local SEO', 'digispot-ai')} />
      <div className="mt-2.5 grid grid-cols-5 gap-2">
        <LocalTile label={__('Locations', 'digispot-ai')} value={fmt(local.locations)} sub={places || __('Business locations', 'digispot-ai')} tone="neutral" to={to} />
        <LocalTile
          label={__('With a page', 'digispot-ai')}
          value={`${fmt(local.with_page)} / ${fmt(local.locations)}`}
          sub={local.with_page < local.locations ? __('Give every location its own page', 'digispot-ai') : __('Every location has a page', 'digispot-ai')}
          tone={local.with_page < local.locations ? 'watch' : 'good'}
          to={to}
        />
        <LocalTile
          label={__('Local issues', 'digispot-ai')}
          value={fmt(local.local_issues)}
          sub={__('From the Local audit checks', 'digispot-ai')}
          tone={local.local_issues > 0 ? 'act' : 'good'}
          to="/seo-audit?pack=local"
        />
        <LocalTile
          label={__('Visits from your area', 'digispot-ai')}
          value={local.area_sessions == null ? '—' : fmt(local.area_sessions)}
          sub={
            local.area_sessions == null
              ? ga4
                ? __('Fills in after the next Google sync', 'digispot-ai')
                : __('Connect Google Analytics', 'digispot-ai')
              : local.area_share == null
                ? __('Visits, 28 days', 'digispot-ai')
                : sprintf(_x('%s of all visits, 28 days', '%s: percent', 'digispot-ai'), pct(local.area_share))
          }
          tone="neutral"
          to={local.area_sessions == null && !ga4 ? '/settings/connections' : '/performance?tab=analytics'}
        />
        <LocalTile
          label={__('Local searches', 'digispot-ai')}
          value={local.area_queries == null ? '—' : fmt(local.area_queries)}
          sub={local.area_clicks == null ? __('Connect Search Console', 'digispot-ai') : sprintf(_n('%s click, 28 days', '%s clicks, 28 days', local.area_clicks, 'digispot-ai'), fmt(local.area_clicks))}
          tone="neutral"
          to={local.area_queries == null ? '/settings/connections' : '/search-ai/keywords'}
        />
      </div>
    </div>
  );
}

/** "Where can this business grow?" — local presence, keyword coverage, site structure, link ideas, then add-on cards. */
export function GrowthBand({ o, onRetry }: { o: Overview; onRetry: () => void }) {
  const { keywords, structure, links } = o.across;
  const k = keywords.data;
  const s = structure.data;
  return (
    <Band question={__('Where can this business grow?', 'digispot-ai')}>
      {o.local && <LocalBlock local={o.local} ga4={o.connections.ga4} />}
      {/* Overview quarter grid: keyword coverage 3 · site structure 6 · link ideas 3, then Pro cards 6 + 6. */}
      <div className="grid grid-cols-12 gap-3">
        <div className={`${CELL} col-span-3 flex flex-col`}>
          <CellHead label={__('Keyword coverage', 'digispot-ai')} info={__('The keywords you saved and where you stand on each: in the top 3, close to page one, or with no page yet.', 'digispot-ai')} to="/search-ai/keywords" cta={__('Keywords', 'digispot-ai')} />
          {keywords.state === 'ok' && k ? (
            <div className="mt-2.5 grid grid-cols-2 gap-3">
              <Stat v={fmt(k.saved)} k={__('Saved keywords', 'digispot-ai')} to="/search-ai/keywords?tab=saved" />
              <Stat v={fmt(k.top3)} k={__('In the top 3', 'digispot-ai')} to="/search-ai/keywords?tab=saved&standing=top3" />
              <Stat v={fmt(k.striking)} k={__('Close to page one', 'digispot-ai')} to="/search-ai/keywords?tab=saved&standing=striking" />
              <Stat v={fmt(k.no_page)} k={__('No page yet', 'digispot-ai')} to="/search-ai/keywords?tab=saved&standing=no_page" />
            </div>
          ) : (
            <div className="mt-2 text-xs text-gray-600">
              {keywords.state === 'error' ? (
                <CellFallback state="error" onRetry={onRetry} />
              ) : (
                <Link to="/search-ai/keywords" className="font-medium text-brand-600 hover:underline">
                  {__('Save the keywords you want to rank for', 'digispot-ai')} →
                </Link>
              )}
            </div>
          )}
          <div className="mt-auto pt-2.5">
            <SourceChip source="local" label={__('Keywords', 'digispot-ai')} />
          </div>
        </div>

        <div className={`${CELL} col-span-6 flex flex-col`}>
          <CellHead label={__('Site structure', 'digispot-ai')} info={__('How your pages link to each other: pages nothing links to, internal links, broken links and topic clusters.', 'digispot-ai')} to="/seo-audit/structure" cta={__('Site Structure', 'digispot-ai')} />
          {structure.state === 'ok' && s ? (
            <div className="mt-2.5 grid grid-cols-4 gap-3">
              <Stat v={fmt(s.orphans)} k={__('Pages with no links in', 'digispot-ai')} to="/seo-audit/structure" />
              <Stat v={fmt(s.internal_links)} k={__('Internal links', 'digispot-ai')} />
              <Stat v={<span className={s.broken_links > 0 ? 'text-red-700' : ''}>{fmt(s.broken_links)}</span>} k={__('Broken links', 'digispot-ai')} to="/seo-audit/links" />
              <Stat v={s.clusters == null ? '—' : fmt(s.clusters)} k={__('Topic clusters', 'digispot-ai')} to="/seo-audit/structure" />
            </div>
          ) : (
            <CellFallback state={structure.state} onRetry={onRetry} emptyText={__('Link counts fill in as pages are saved or audited.', 'digispot-ai')} />
          )}
          <div className="mt-auto pt-2.5">
            <SourceChip source="local" label={__('Links', 'digispot-ai')} />
          </div>
        </div>

        <div className={`${CELL} col-span-3 flex flex-col`}>
          <CellHead label={__('Internal links to add', 'digispot-ai')} info={__('Pages on the same topic that do not link to each other yet, found by the Site Structure map.', 'digispot-ai')} to="/seo-audit/structure" cta={__('Site Structure', 'digispot-ai')} />
          {links.state === 'ok' && links.data?.opportunities != null ? (
            <div className="mt-2.5">
              <Stat v={fmt(links.data.opportunities)} k={__('Link ideas from the Site Structure map', 'digispot-ai')} to="/seo-audit/structure" />
            </div>
          ) : links.state === 'error' ? (
            <CellFallback state="error" onRetry={onRetry} />
          ) : (
            <p className="mt-2 text-xs">
              <Link to="/seo-audit/structure" className="font-medium text-brand-600 hover:underline">
                {__('Open Site Structure to find link ideas', 'digispot-ai')} →
              </Link>
            </p>
          )}
          <div className="mt-auto pt-2.5">
            <SourceChip source="local" label={__('Site map', 'digispot-ai')} />
          </div>
        </div>

        {/* A single Pro card takes the whole row instead of leaving half of it blank (OVW-9). */}
        <AddonSlot name="dashboard.cards" className="contents [&>*]:col-span-6 [&>.dspro>*]:col-span-6 [&>.dspro>*:only-child]:col-span-12" />
      </div>
    </Band>
  );
}

export default GrowthBand;
