import { Fragment, useCallback, useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { ChevronLeft, ChevronRight, History, RefreshCw, Undo2, ArrowRight } from 'lucide-react';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { Button } from '../ui/button';
import { Badge } from '../ui/badge';
import AppNotice from '../ui/app-notice';
import { AppSelect } from '../ui/app-select';
import { EmptyState } from '../ui/empty-state';
import { ListSkeleton } from '../ui/skeleton';
import { toUserApiMessage } from '../../api/apiErrors';
import {
  listChanges,
  undoChange,
  undoChangeBatch,
  type ChangeItem,
  type ChangeList,
  type ChangeSource,
} from '../../api/changesApi';
import { timeAgo } from '../../lib/time';
import { formatSiteDate, formatSiteDateTime, siteDayKey } from '../../lib/siteDate';

const SOURCE_LABELS: Record<ChangeSource, string> = {
  editor: __('Editor', 'digispot-ai'),
  quick_edit: __('Quick edit', 'digispot-ai'),
  bulk: __('Bulk edit', 'digispot-ai'),
  manual: __('Digispot screen', 'digispot-ai'),
  ai: __('AI', 'digispot-ai'),
  fix: __('One-click fix', 'digispot-ai'),
  import: __('Import', 'digispot-ai'),
  agent: __('AI agent', 'digispot-ai'),
  cli: 'WP-CLI',
  system: __('Automatic', 'digispot-ai'),
  link_suggestion: __('Link suggestion', 'digispot-ai'),
  link_health: __('Broken links', 'digispot-ai'),
};

type Pending = { kind: 'row' | 'batch'; item: ChangeItem; conflict?: string };
type ObjectType = ChangeItem['object_type'];

const OBJECT_TYPE_LABELS: Record<ObjectType, string> = {
  post: __('Pages & posts', 'digispot-ai'),
  option: __('Site settings', 'digispot-ai'),
  redirect: __('Redirects', 'digispot-ai'),
};

/** Values longer than this (e.g. whole post content from a link insert) start folded. */
const CLAMP_CHARS = 240;

interface ChangeHistoryListProps {
  /** Limit to one post (page detail card). */
  objectId?: number;
  /** Card mode: no filters, no page links, fewer rows. */
  compact?: boolean;
  perPage?: number;
  /** Show only changes from this source (the filter is then fixed). */
  source?: ChangeSource;
}

function formatChangeValue(value: string | null): { text: string; isCode: boolean } {
  if (!value) return { text: '', isCode: false };
  let text = value;
  let isCode = false;

  try {
    if (text.startsWith('{') || text.startsWith('[')) {
      const parsed = JSON.parse(text);
      if (typeof parsed === 'object' && parsed !== null && !Array.isArray(parsed) && 'old_url' in parsed && 'new_url' in parsed) {
         text = `${parsed.old_url}\n↓\n${parsed.new_url}\n${sprintf(
           /* translators: 1: redirect type such as 301, 2: match type such as exact */
           __('(%1$s redirect, %2$s match)', 'digispot-ai'),
           String(parsed.redirect_type || '301'),
           String(parsed.match_type || 'exact')
         )}`;
      } else {
         text = JSON.stringify(parsed, null, 2);
         isCode = true;
      }
    } else {
      isCode = text.includes('\n');
    }
  } catch (e) {
    isCode = text.includes('\n');
  }

  return { text, isCode };
}

/** One side of a change, folded when long so a 90 KB post body doesn't fill the screen. */
function DiffValue({ label, text, isCode, tone, expanded }: { label: string; text: string; isCode: boolean; tone: 'before' | 'after'; expanded: boolean }) {
  const box =
    tone === 'before'
      ? 'border-red-200/60 bg-red-50/50 text-red-900 shadow-sm'
      : 'border-emerald-200/60 bg-emerald-50/50 text-emerald-950 shadow-sm';
  return (
    <div className="min-w-0 h-full flex flex-col">
      <div className="mb-1.5 text-3xs font-bold uppercase tracking-wider text-gray-500">{label}</div>
      <div className={`break-words rounded-md border px-3 py-2.5 text-xs transition-all flex-1 ${box} ${expanded ? 'max-h-72 overflow-y-auto' : ''}`}>
        {text ? (
          <pre className={`whitespace-pre-wrap ${isCode ? 'font-mono text-2xs' :'font-sans text-xs leading-relaxed'} ${!expanded ? 'line-clamp-8' : ''}`}>
            {text}
          </pre>
        ) : (
          <span className="italic text-gray-400 text-xs">{__('empty', 'digispot-ai')}</span>
        )}
      </div>
    </div>
  );
}

function ValueDiff({ item }: { item: ChangeItem }) {
  const [expanded, setExpanded] = useState(false);
  
  const beforeFmt = formatChangeValue(item.before);
  const afterFmt = formatChangeValue(item.after);

  const countLines = (str: string) => str.split('\n').length;
  const long = 
    beforeFmt.text.length > CLAMP_CHARS || 
    afterFmt.text.length > CLAMP_CHARS || 
    countLines(beforeFmt.text) > 8 || 
    countLines(afterFmt.text) > 8;
  
  return (
    <div className="mt-3 bg-gray-50/60 rounded-lg border border-gray-100 p-3 shadow-sm">
      <div className="flex flex-col sm:flex-row sm:items-stretch gap-3">
        <div className="flex-1 min-w-0">
          <DiffValue label={__('Before', 'digispot-ai')} text={beforeFmt.text} isCode={beforeFmt.isCode} tone="before" expanded={expanded} />
        </div>
        <div className="hidden sm:flex items-center justify-center pt-5">
           <div className="w-6 h-6 rounded-full bg-white border border-gray-200 flex items-center justify-center text-gray-400 shadow-sm">
             <ArrowRight size={12} />
           </div>
        </div>
        <div className="flex-1 min-w-0">
          <DiffValue label={__('After', 'digispot-ai')} text={afterFmt.text} isCode={afterFmt.isCode} tone="after" expanded={expanded} />
        </div>
      </div>
      {long && (
        <div className="mt-3 flex justify-center">
          <button
            type="button"
            onClick={() => setExpanded((v) => !v)}
            className="text-xs font-medium text-brand-600 hover:text-brand-700 bg-white border border-gray-200 px-4 py-1.5 rounded-full shadow-sm hover:shadow transition-all"
            aria-expanded={expanded}
          >
            {expanded ? __('Show less', 'digispot-ai') : __('Show full values', 'digispot-ai')}
          </button>
        </div>
      )}
    </div>
  );
}

/** "Today", "Yesterday" or the date in the site's format, for a day group heading. */
function dayHeading(key: string, sample: string): string {
  const now = Date.now();
  if (key === siteDayKey(now)) return __('Today', 'digispot-ai');
  if (key === siteDayKey(now - 86_400_000)) return __('Yesterday', 'digispot-ai');
  return formatSiteDate(sample);
}

export function ChangeHistoryList({ objectId, compact = false, perPage, source: fixedSource }: ChangeHistoryListProps) {
  const [data, setData] = useState<ChangeList | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{ variant: 'success' | 'error'; message: string } | null>(null);
  const [source, setSource] = useState<ChangeSource | ''>(fixedSource ?? '');
  const [status, setStatus] = useState<'applied' | 'undone' | ''>('');
  const [objectType, setObjectType] = useState<ObjectType | ''>('');
  const [page, setPage] = useState(1);
  const [busy, setBusy] = useState<number | null>(null);
  const [pending, setPending] = useState<Pending | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      setData(
        await listChanges({
          object_id: objectId,
          object_type: objectId ? undefined : objectType || undefined,
          source,
          status,
          page,
          per_page: perPage ?? (compact ? 5 : 20),
        }),
      );
    } catch (e) {
      setError(toUserApiMessage(e));
    } finally {
      setLoading(false);
    }
  }, [objectId, objectType, source, status, page, perPage, compact]);

  useEffect(() => {
    load();
  }, [load]);

  const runUndo = async (target: Pending, force: boolean) => {
    setBusy(target.item.id);
    setNotice(null);
    try {
      const outcome =
        target.kind === 'batch'
          ? await undoChangeBatch(target.item.batch_id, force)
          : await undoChange(target.item.id, force);
      if (outcome.conflict && !force) {
        setPending({ ...target, conflict: outcome.message });
        if (outcome.undone.length) await load();
        return;
      }
      setPending(null);
      if (outcome.ok) {
        setNotice({
          variant: 'success',
          message: sprintf(
            /* translators: %d: number of SEO changes undone. */
            _n('Undid %d change.', 'Undid %d changes.', Math.max(1, outcome.undone.length), 'digispot-ai'),
            Math.max(1, outcome.undone.length),
          ),
        });
      } else {
        setNotice({ variant: 'error', message: outcome.message });
      }
      await load();
    } catch (e) {
      setNotice({ variant: 'error', message: toUserApiMessage(e) });
    } finally {
      setBusy(null);
    }
  };

  const items = useMemo(() => data?.items ?? [], [data]);
  const filtered = (!fixedSource && source !== '') || status !== '' || objectType !== '';
  const resetFilters = () => {
    if (!fixedSource) setSource('');
    setStatus('');
    setObjectType('');
    setPage(1);
  };

  // The full list reads by day (newest first, as the API returns it); cards stay a flat list.
  const groups = useMemo(() => {
    if (compact) return [{ key: '', heading: '', items }];
    const out: { key: string; heading: string; items: ChangeItem[] }[] = [];
    items.forEach((item) => {
      const key = siteDayKey(item.created_at);
      const last = out[out.length - 1];
      if (last && last.key === key) last.items.push(item);
      else out.push({ key, heading: dayHeading(key, item.created_at), items: [item] });
    });
    return out;
  }, [items, compact]);

  return (
    <div className="space-y-3">
      {!compact && (
        <div className="flex flex-wrap items-center gap-2">
          {!fixedSource && (
            <AppSelect
              value={source}
              onChange={(v) => {
                setSource(v as ChangeSource | '');
                setPage(1);
              }}
              size="sm"
              className="w-auto min-w-[9rem]"
              aria-label={__('Filter by who made the change', 'digispot-ai')}
              options={[
                { value: '', label: __('All sources', 'digispot-ai') },
                ...(Object.keys(SOURCE_LABELS) as ChangeSource[]).map((key) => ({
                  value: key,
                  label: SOURCE_LABELS[key],
                })),
              ]}
            />
          )}
          {!objectId && (
            <AppSelect
              value={objectType}
              onChange={(v) => {
                setObjectType(v as ObjectType | '');
                setPage(1);
              }}
              size="sm"
              className="w-auto min-w-[9rem]"
              aria-label={__('Filter by what changed', 'digispot-ai')}
              options={[
                { value: '', label: __('Everything', 'digispot-ai') },
                ...(Object.keys(OBJECT_TYPE_LABELS) as ObjectType[]).map((key) => ({
                  value: key,
                  label: OBJECT_TYPE_LABELS[key],
                })),
              ]}
            />
          )}
          <AppSelect
            value={status}
            onChange={(v) => {
              setStatus(v as 'applied' | 'undone' | '');
              setPage(1);
            }}
            size="sm"
            className="w-auto min-w-[9rem]"
            aria-label={__('Filter by status', 'digispot-ai')}
            options={[
              { value: '', label: __('Active and undone', 'digispot-ai') },
              { value: 'applied', label: __('Active', 'digispot-ai') },
              { value: 'undone', label: __('Undone', 'digispot-ai') },
            ]}
          />
          {filtered && (
            <button type="button" onClick={resetFilters} className="text-xs font-medium text-brand-600 hover:underline">
              {__('Reset filters', 'digispot-ai')}
            </button>
          )}
          <Button variant="ghost" size="sm" onClick={load} disabled={loading} aria-label={__('Refresh', 'digispot-ai')}>
            <RefreshCw className={loading ? 'animate-spin' : ''} />
          </Button>
          {data && (
            <span className="ml-auto text-xs text-gray-500">
              {sprintf(
                /* translators: %d: number of recorded SEO changes. */
                _n('%d change', '%d changes', data.total, 'digispot-ai'),
                data.total,
              )}
            </span>
          )}
        </div>
      )}

      {notice && <AppNotice variant={notice.variant} message={notice.message} onDismiss={() => setNotice(null)} />}
      {error && <AppNotice variant="error" message={error} />}

      {loading && !data ? (
        <ListSkeleton rows={compact ? 3 : 6} />
      ) : items.length === 0 && !error && filtered && !compact ? (
        <EmptyState
          icon={<History size={32} />}
          title={__('No changes match these filters', 'digispot-ai')}
          description={__('Try another source, type or status, or show everything again.', 'digispot-ai')}
          action={
            <Button variant="outline" size="sm" onClick={resetFilters}>
              {__('Reset filters', 'digispot-ai')}
            </Button>
          }
        />
      ) : items.length === 0 && !error ? (
        <EmptyState
          icon={<History size={compact ? 24 : 32} />}
          title={__('No SEO changes recorded yet', 'digispot-ai')}
          description={
            compact
              ? __('Edits to this page’s SEO fields will show here, with one-click undo.', 'digispot-ai')
              : __('Every change to titles, descriptions, robots, canonicals, schema and alt text shows here, whoever made it, with one-click undo.', 'digispot-ai')
          }
          className={compact ? 'py-6' : ''}
        />
      ) : (
        <div className="space-y-3">
          {groups.map((group) => (
            <Fragment key={group.key || 'all'}>
              {group.heading && (
                <h3 className="text-xs font-semibold text-gray-800 flex items-center gap-2 mb-2 mt-4 first:mt-0">
                  <span className="w-1.5 h-1.5 rounded-full bg-brand-500 shadow-sm"></span>
                  {group.heading}
                </h3>
              )}
              <ul className="divide-y divide-gray-100 rounded-card border border-gray-200 bg-white shadow-sm overflow-hidden">
                {group.items.map((item) => {
                  const who = item.agent || item.user?.name || '';
                  const isPending = pending?.item.id === item.id;
                  return (
                    <li key={item.id} className={`px-4 py-3.5 hover:bg-gray-50/50 transition-colors duration-200 ${item.status === 'undone' ? 'bg-gray-50/80 opacity-90' : ''}`}>
                      <div className="flex items-start gap-3">
                        <div className="min-w-0 flex-1">
                          <div className="flex flex-wrap items-center gap-x-2 gap-y-1.5 text-sm">
                            <span className="font-semibold text-gray-800">{item.field_label}</span>
                            {!compact && item.object_type === 'post' && item.object.exists && (
                              <Link to={`/seo-audit/analysis/${item.object_id}`} className="truncate text-brand-600 hover:underline">
                                {item.object.title || sprintf(_x('#%d', '%d: post ID', 'digispot-ai'), item.object_id)}
                              </Link>
                            )}
                            {!compact && item.object_type === 'post' && !item.object.exists && (
                              <span className="text-gray-400">
                                {sprintf(
                                  /* translators: %d: post ID */
                                  __('Deleted page #%d', 'digispot-ai'),
                                  item.object_id,
                                )}
                              </span>
                            )}
                            {!compact && item.object_type !== 'post' && <span className="text-gray-600 font-medium">{item.object.title}</span>}
                            {!fixedSource && (
                              <Badge variant="outline" size="xs" className="bg-gray-50 text-gray-600 border-gray-200 font-medium">
                                {SOURCE_LABELS[item.source] ?? item.source}
                              </Badge>
                            )}
                            {item.status === 'undone' && (
                              <Badge variant="default" size="xs">
                                {__('Undone', 'digispot-ai')}
                              </Badge>
                            )}
                          </div>
                          <ValueDiff item={item} />
                          <p className="mt-1 text-xs text-gray-500">
                            <time dateTime={item.created_at} title={formatSiteDateTime(item.created_at)}>
                              {timeAgo(item.created_at)}
                            </time>
                            {who && (
                              <>
                                {' · '}
                                {sprintf(
                                  /* translators: %s: user or AI agent name. */
                                  __('by %s', 'digispot-ai'),
                                  who,
                                )}
                              </>
                            )}
                            {item.note && ` · ${item.note}`}
                            {item.status === 'undone' && item.undone_at && (
                              <>
                                {' · '}
                                <time dateTime={item.undone_at} title={formatSiteDateTime(item.undone_at)}>
                                  {sprintf(
                                    /* translators: %s: how long ago, e.g. "2 hours ago". */
                                    __('undone %s', 'digispot-ai'),
                                    timeAgo(item.undone_at),
                                  )}
                                </time>
                              </>
                            )}
                          </p>
                        </div>
                        {item.can_undo && (
                          <div className="flex shrink-0 flex-col items-end gap-1">
                            <Button
                              variant="outline"
                              size="sm"
                              className="shadow-2xs hover:bg-gray-50"
                              disabled={busy !== null}
                              onClick={() => runUndo({ kind: 'row', item }, false)}
                            >
                              <Undo2 className={busy === item.id && pending?.kind !== 'batch' ? 'animate-pulse' : ''} />
                              {__('Undo', 'digispot-ai')}
                            </Button>
                            {item.batch_size > 1 && (
                              <button
                                type="button"
                                className="text-xs text-brand-600 hover:underline disabled:opacity-50"
                                disabled={busy !== null}
                                onClick={() => runUndo({ kind: 'batch', item }, false)}
                              >
                                {sprintf(
                                  /* translators: %d: number of changes saved together. */
                                  _n('Undo all %d from this save', 'Undo all %d from this save', item.batch_size, 'digispot-ai'),
                                  item.batch_size,
                                )}
                              </button>
                            )}
                          </div>
                        )}
                      </div>
                      {isPending && pending?.conflict && (
                        <AppNotice
                          className="mt-2"
                          variant="warning"
                          message={pending.conflict}
                          action={{ label: __('Undo anyway', 'digispot-ai'), onClick: () => runUndo(pending, true) }}
                          onDismiss={() => setPending(null)}
                        />
                      )}
                    </li>
                  );
                })}
              </ul>
            </Fragment>
          ))}
        </div>
      )}

      {data && data.pages > 1 && (
        <div className="flex items-center justify-end gap-2 text-xs text-gray-600">
          <Button variant="ghost" size="sm" disabled={page <= 1 || loading} onClick={() => setPage((p) => p - 1)} aria-label={__('Previous page', 'digispot-ai')}>
            <ChevronLeft />
          </Button>
          <span>
            {sprintf(
              /* translators: 1: current page number, 2: total pages. */
              __('Page %1$d of %2$d', 'digispot-ai'),
              data.page,
              data.pages,
            )}
          </span>
          <Button variant="ghost" size="sm" disabled={page >= data.pages || loading} onClick={() => setPage((p) => p + 1)} aria-label={__('Next page', 'digispot-ai')}>
            <ChevronRight />
          </Button>
        </div>
      )}
    </div>
  );
}

export default ChangeHistoryList;
