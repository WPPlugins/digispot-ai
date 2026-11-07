import type React from 'react';
import { Link } from 'react-router-dom';
import { __, _n, sprintf, _x } from '@wordpress/i18n';
import { canAccess } from '../../lib/access';
import { timeAgo } from '../../lib/time';
import type { Cell, Overview } from '../../api/overviewApi';
import { CELL, CellFallback, CellHead, Stat, fmt, pct } from './Band';
import { SourceChip } from './SourceChip';

/**
 * What only WordPress knows, folded into the question bands: who crawls the site, sitemap and
 * IndexNow, what was fixed this month, content health, 404s and redirects, search appearance
 * coverage and the last import. Each cell opens the exact tab its numbers come from.
 */

type SiteData = NonNullable<Overview['site_data']>;

const MODULE_NAME: Record<string, string> = {
  crawl_log: __('Crawl Log', 'digispot-ai'),
  redirects: __('Redirects & 404s', 'digispot-ai'),
};

/** One quiet line when the module behind a cell is off; only administrators get the Modules link. */
function ModuleOff({ module }: { module?: string }) {
  return (
    <p className="mt-2 text-xs text-gray-600">
      {sprintf(_x('%s is off.', '%s: module name', 'digispot-ai'), MODULE_NAME[module ?? ''] ?? __('This module', 'digispot-ai'))}{' '}
      {canAccess('admin') && (
        <Link to="/settings/modules" className="font-medium text-brand-600 hover:underline">
          {__('Turn on in Modules', 'digispot-ai')} →
        </Link>
      )}
    </p>
  );
}

function SiteCell({
  head,
  chip,
  className = '',
  children,
}: {
  head: React.ReactNode;
  chip: string;
  className?: string;
  children: React.ReactNode;
}) {
  return (
    <div className={`${CELL} flex flex-col ${className}`}>
      {head}
      {children}
      <div className="mt-auto pt-2.5">
        <SourceChip source="local" label={chip} />
      </div>
    </div>
  );
}

/** Fallback for a cell that is not `ok`: module off, audit not run, error with retry, or an empty line. */
function Fallback<T>({ cell, emptyText, onRetry }: { cell: Cell<T>; emptyText: string; onRetry: () => void }) {
  if (cell.state === 'off') return <ModuleOff module={(cell.data as { module?: string } | null)?.module} />;
  return <CellFallback state={cell.state} onRetry={onRetry} emptyText={emptyText} />;
}

const red = (n: number | null | undefined) => <span className={n ? 'text-red-700' : ''}>{fmt(n)}</span>;

function CrawlersCell({ cell, onRetry }: { cell: NonNullable<SiteData['crawlers']>; onRetry: () => void }) {
  const d = cell.data;
  return (
    <SiteCell
      className="col-span-6"
      chip={__('Crawl Log · 7 days', 'digispot-ai')}
      head={
        <CellHead
          label={__('Who crawls the site', 'digispot-ai')}
          info={__('Visits from search engine and AI crawlers in the last 7 days, and people who arrived from an AI assistant, as recorded by the Crawl Log on this site.', 'digispot-ai')}
          to="/crawl-log"
          cta={__('Crawl Log', 'digispot-ai')}
        />
      }
    >
      {cell.state === 'ok' && d ? (
        <div className="mt-2.5 grid grid-cols-4 gap-3">
          <Stat v={fmt(d.google)} k={__('Googlebot visits', 'digispot-ai')} to="/crawl-log" />
          <Stat v={fmt(d.bing)} k={__('Bingbot visits', 'digispot-ai')} to="/crawl-log" />
          <Stat v={fmt(d.ai)} k={__('AI crawler visits', 'digispot-ai')} to="/crawl-log" />
          <Stat v={fmt(d.referrals)} k={__('Visits from AI assistants', 'digispot-ai')} to="/crawl-log?view=referrals" />
        </div>
      ) : (
        <Fallback cell={cell} onRetry={onRetry} emptyText={__('No crawler visits logged in the last 7 days yet.', 'digispot-ai')} />
      )}
    </SiteCell>
  );
}

function IndexingCell({ cell, onRetry }: { cell: NonNullable<SiteData['indexing']>; onRetry: () => void }) {
  const d = cell.data;
  if (cell.state !== 'ok' || !d) {
    return (
      <SiteCell className="col-span-6" chip={__('This site', 'digispot-ai')} head={<CellHead label={__('Sitemap & IndexNow', 'digispot-ai')} to="/technical" cta={__('Sitemap', 'digispot-ai')} />}>
        <Fallback cell={cell} onRetry={onRetry} emptyText={__('No sitemap built yet.', 'digispot-ai')} />
      </SiteCell>
    );
  }
  const { sitemap, indexnow } = d;
  const off = __('Off', 'digispot-ai');
  return (
    <SiteCell
      className="col-span-6"
      chip={sitemap.built_at ? sprintf(_x('Sitemap rebuilt %s', '%s: relative time', 'digispot-ai'), timeAgo(sitemap.built_at)) : __('This site', 'digispot-ai')}
      head={
        <CellHead
          label={__('Sitemap & IndexNow', 'digispot-ai')}
          info={__('How many addresses your XML sitemap lists, and how many changed pages were sent to Bing, Yandex and other IndexNow engines in the last 7 days.', 'digispot-ai')}
          to="/technical"
          cta={__('Sitemap', 'digispot-ai')}
        />
      }
    >
      <div className="mt-2.5 grid grid-cols-2 gap-3">
        <Stat
          v={sitemap.on ? fmt(sitemap.urls) : off}
          k={sitemap.on ? (sitemap.urls == null ? __('Sitemap not built yet', 'digispot-ai') : __('URLs in the sitemap', 'digispot-ai')) : __('XML sitemap is off', 'digispot-ai')}
          to="/technical"
        />
        <Stat
          v={indexnow.on ? fmt(indexnow.sent_7d) : off}
          k={indexnow.on ? __('URLs sent to IndexNow, 7 days', 'digispot-ai') : __('Turn on IndexNow', 'digispot-ai')}
          to="/technical/indexnow"
        />
      </div>
    </SiteCell>
  );
}

/** "How is the business doing in search?" — who crawls the site, and whether the sitemap and IndexNow are feeding them. Settings level. */
export function SearchAccessRow({ siteData, onRetry }: { siteData: Overview['site_data']; onRetry: () => void }) {
  if (!siteData || !canAccess('settings') || !siteData.crawlers || !siteData.indexing) return null;
  return (
    <div className="grid grid-cols-12 items-stretch gap-3">
      <CrawlersCell cell={siteData.crawlers} onRetry={onRetry} />
      <IndexingCell cell={siteData.indexing} onRetry={onRetry} />
    </div>
  );
}

const SPAN: Record<number, string> = { 1: 'col-span-12', 2: 'col-span-6', 3: 'col-span-4', 4: 'col-span-3' };

/** "What should you do now, and is the site healthy?" — fixed this month, content health, then (settings level) 404s and search appearance. Four across at 1280, so the doors read "Open" and the labels stay whole. */
export function UpkeepRow({ siteData, onRetry, onRunAudit }: { siteData: Overview['site_data']; onRetry: () => void; onRunAudit: () => void }) {
  if (!siteData) return null;
  const settings = canAccess('settings');
  const { changes, content } = siteData;
  const notFound = settings ? siteData.not_found : null;
  const appearance = settings ? siteData.appearance : null;
  const span = SPAN[2 + (notFound ? 1 : 0) + (appearance ? 1 : 0)];
  const ch = changes.data;
  const c = content.data;
  const nf = notFound?.data;
  const a = appearance?.data;
  const q = (f: string) => `/seo-audit/content/pages?filter=${f}`;

  return (
    <div className="grid grid-cols-12 items-stretch gap-3">
      <SiteCell
        className={span}
        chip={__('Change history', 'digispot-ai')}
        head={<CellHead label={__('Fixed this month', 'digispot-ai')} info={__('SEO changes saved this month from the editor, Digispot screens, one-click fixes, AI and AI agents. Imports are not counted.', 'digispot-ai')} to="/seo-audit/changes" />}
      >
        {changes.state === 'ok' && ch ? (
          <div className="mt-2.5 grid grid-cols-2 gap-3">
            <Stat v={fmt(ch.changes)} k={__('Changes made', 'digispot-ai')} to="/seo-audit/changes" />
            <Stat v={fmt(ch.pages)} k={__('Pages improved', 'digispot-ai')} to="/seo-audit/changes" />
            <Stat v={fmt(ch.fixes)} k={__('One-click and AI fixes', 'digispot-ai')} to="/seo-audit/changes" />
            <Stat v={fmt(ch.by_hand)} k={__('Edits by hand', 'digispot-ai')} to="/seo-audit/changes" />
          </div>
        ) : (
          <Fallback cell={changes} onRetry={onRetry} emptyText={__('No SEO changes yet this month.', 'digispot-ai')} />
        )}
      </SiteCell>

      <SiteCell
        className={span}
        chip={__('Audit', 'digispot-ai')}
        head={<CellHead label={__('Content health', 'digispot-ai')} info={__('What the audit read in your published pages: thin pages, heading problems and hard-to-read text. Each number opens that list.', 'digispot-ai')} to="/seo-audit/content" />}
      >
        {content.state === 'ok' && c ? (
          <div className="mt-2.5 grid grid-cols-2 gap-3">
            <Stat v={red(c.thin)} k={__('Thin pages', 'digispot-ai')} to={q('thin')} />
            <Stat v={red(c.h1)} k={__('Not exactly one H1', 'digispot-ai')} to={q('h1')} />
            <Stat v={fmt(c.hard_to_read)} k={__('Hard to read', 'digispot-ai')} to={q('hard_to_read')} />
            <Stat v={fmt(c.skipped)} k={__('Skips a heading level', 'digispot-ai')} to={q('skipped')} />
          </div>
        ) : content.state === 'no_audit' ? (
          <CellFallback state="no_audit" onRunAudit={onRunAudit} />
        ) : (
          <Fallback cell={content} onRetry={onRetry} emptyText={__('Content details fill in once the audit has read your pages.', 'digispot-ai')} />
        )}
      </SiteCell>

      {notFound && (
        <SiteCell
          className={span}
          chip={__('This site', 'digispot-ai')}
          head={<CellHead label={__('Redirects & 404s', 'digispot-ai')} info={__('Missing pages visitors and bots hit that have no redirect yet, and your redirects: active now and added this month.', 'digispot-ai')} to="/technical/redirects" />}
        >
          {notFound.state === 'ok' && nf ? (
            <div className="mt-2.5 grid grid-cols-2 gap-3">
              <Stat v={red(nf.unresolved)} k={__('Unresolved 404s', 'digispot-ai')} to="/technical/redirects?view=404" />
              <Stat v={fmt(nf.hits)} k={__('Hits on missing pages', 'digispot-ai')} to="/technical/redirects?view=404" />
              <Stat v={fmt(nf.redirects)} k={__('Active redirects', 'digispot-ai')} to="/technical/redirects" />
              <Stat v={fmt(nf.added_month)} k={__('Redirects added this month', 'digispot-ai')} to="/technical/redirects" />
            </div>
          ) : (
            <Fallback cell={notFound} onRetry={onRetry} emptyText={__('No 404s logged yet.', 'digispot-ai')} />
          )}
        </SiteCell>
      )}

      {appearance && (
        <SiteCell
          className={span}
          chip={a ? sprintf(_n('%s page', '%s pages', a.pages, 'digispot-ai'), fmt(a.pages)) : __('This site', 'digispot-ai')}
          head={
            <CellHead
              label={__('Search appearance', 'digispot-ai')}
              info={
                a && a.title_templates > 0
                  ? sprintf(_n('Share of published pages with their own SEO title, meta description and schema. %s title template also fills titles for pages without one.', 'Share of published pages with their own SEO title, meta description and schema. %s title templates also fill titles for pages without one.', a.title_templates, 'digispot-ai'), fmt(a.title_templates))
                  : __('Share of published pages with their own SEO title, meta description and schema, and whether llms.txt is live.', 'digispot-ai')
              }
              to="/appearance"
            />
          }
        >
          {appearance.state === 'ok' && a ? (
            <div className="mt-2.5 grid grid-cols-2 gap-3">
              <Stat v={a.title == null ? '—' : pct(a.title)} k={__('Own SEO title', 'digispot-ai')} to="/appearance" />
              <Stat v={a.description == null ? '—' : pct(a.description)} k={__('Own meta description', 'digispot-ai')} to="/appearance" />
              <Stat v={a.schema == null ? '—' : pct(a.schema)} k={__('Own schema', 'digispot-ai')} to="/appearance/schema" />
              <Stat v={a.llms ? __('Live', 'digispot-ai') : __('Off', 'digispot-ai')} k="llms.txt" to="/appearance/llms" />
            </div>
          ) : (
            <Fallback cell={appearance} onRetry={onRetry} emptyText={__('No published pages yet.', 'digispot-ai')} />
          )}
        </SiteCell>
      )}
    </div>
  );
}

/** One quiet line after an import from another SEO plugin (administrators only). */
export function MigrationLine({ migration }: { migration: SiteData['migration'] | undefined }) {
  if (!migration || !canAccess('admin')) return null;
  return (
    <p className="flex items-center justify-between gap-3 rounded-card border border-gray-200 bg-white px-3 py-2 text-xs text-gray-700">
      <span className="min-w-0 truncate">
        {sprintf(
          _x('Imported from %1$s %2$s: %3$s, %4$s.', '%1$s: plugin name, %2$s: relative time, %3$s: pages, %4$s: redirects', 'digispot-ai'),
          migration.label,
          timeAgo(migration.finished_at),
          sprintf(_n('%s page', '%s pages', migration.posts, 'digispot-ai'), fmt(migration.posts)),
          sprintf(_n('%s redirect', '%s redirects', migration.redirects, 'digispot-ai'), fmt(migration.redirects)),
        )}
        {migration.status === 'partly_undone' && ` ${__('Partly undone.', 'digispot-ai')}`}
      </span>
      <Link to="/settings/migration" className="flex-none whitespace-nowrap font-medium text-brand-600 hover:underline">
        {__('Migration', 'digispot-ai')} →
      </Link>
    </p>
  );
}
