import { useCallback, useEffect, useMemo, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { AlertTriangle, Bot, Check, CheckCircle2, ChevronDown, ExternalLink, Loader2, RefreshCw, ShieldAlert, X } from 'lucide-react';
import { Card, CardContent } from '../ui/card';
import { Button } from '../ui/button';
import { Badge } from '../ui/badge';
import AppNotice from '../ui/app-notice';
import { ListSkeleton } from '../ui/skeleton';
import { toUserApiMessage } from '../../api/apiErrors';
import { timeAgo } from '../../lib/time';
import { diffLines, diffWords, hunks, type DiffOp } from '../../lib/textDiff';
import { decideMcpApproval, getMcpApprovals, type McpApproval, type McpApprovalStatus, type McpFixResult } from '../../api/mcpApi';

const STATUS: Record<McpApprovalStatus, { label: string; variant: 'default' | 'success' | 'warning' | 'error' | 'outline' }> = {
  pending: { label: __('Waiting', 'digispot-ai'), variant: 'warning' },
  approved: { label: __('Approved', 'digispot-ai'), variant: 'success' },
  rejected: { label: __('Rejected', 'digispot-ai'), variant: 'default' },
  expired: { label: __('Expired', 'digispot-ai'), variant: 'outline' },
  failed: { label: __('Failed', 'digispot-ai'), variant: 'error' },
};

const ABILITY_TITLE: Record<string, string> = {
  'digispot/update-page-seo': __('Update SEO fields', 'digispot-ai'),
  'digispot/update-pages-seo': __('Update SEO fields', 'digispot-ai'),
  'digispot/update-page-schema': __('Change page schema', 'digispot-ai'),
  'digispot/update-post-content': __('Edit page content', 'digispot-ai'),
  'digispot/add-internal-link': __('Add an internal link', 'digispot-ai'),
  'digispot/update-internal-link': __('Fix a link', 'digispot-ai'),
  'digispot/set-image-alt': __('Set image alt text', 'digispot-ai'),
  'digispot/set-content-image-alt': __('Set image alt text', 'digispot-ai'),
  'digispot/create-redirect': __('Create a redirect', 'digispot-ai'),
  'digispot/delete-redirect': __('Delete a redirect', 'digispot-ai'),
  'digispot/update-site-schema': __('Change site-wide schema', 'digispot-ai'),
  'digispot/update-site-seo-settings': __('Change title & description templates', 'digispot-ai'),
  'digispot/set-search-visibility': __('Change search engine visibility', 'digispot-ai'),
  'digispot/optimize-lcp': __('Change main image loading', 'digispot-ai'),
  'digispot/track-keywords': __('Track keywords', 'digispot-ai'),
  'digispot/undo-change': __('Undo a change', 'digispot-ai'),
};

const OPERATION_LABEL: Record<string, string> = {
  set_post_meta: __('SEO field', 'digispot-ai'),
  set_h1: __('H1 heading', 'digispot-ai'),
  set_canonical: __('Canonical URL', 'digispot-ai'),
  set_image_alt: __('Image alt text', 'digispot-ai'),
  create_redirect: __('Redirect', 'digispot-ai'),
};

/** How many pages to show before "Show all". */
const PAGES_SHOWN = 3;

function abilityTitle(ability: string): string {
  return ABILITY_TITLE[ability] ?? ability.replace(/^digispot\//, '').replace(/-/g, ' ');
}

function show(value: unknown): string {
  if (value === null || value === undefined || value === '') return '';
  if (typeof value === 'string') return value;
  if (typeof value === 'object' && value && 'source' in value && 'target' in value) {
    const r = value as { source: string; target: string; type?: number };
    return `${r.source} → ${r.target}${r.type ? ` (${r.type})` : ''}`;
  }
  return JSON.stringify(value);
}

function Value({ text, tone }: { text: string; tone: 'before' | 'after' }) {
  const [open, setOpen] = useState(false);
  const long = text.length > 220;
  const before = tone === 'before';
  return (
    <div className={`min-w-0 flex-1 rounded-md border px-2.5 py-1.5 text-xs ${before ? 'border-red-100 bg-red-50/60 text-red-900' : 'border-emerald-100 bg-emerald-50/60 text-emerald-950'}`}>
      <span className="mb-0.5 block text-3xs font-semibold uppercase tracking-wide opacity-60">
        {before ? __('Now', 'digispot-ai') : __('After approval', 'digispot-ai')}
      </span>
      {text ? (
        <span className={`block whitespace-pre-wrap break-words ${before ? 'line-through decoration-red-300' : ''} ${long && !open ? 'line-clamp-3' : ''}`}>{text}</span>
      ) : (
        <span className="italic text-gray-400">{__('empty', 'digispot-ai')}</span>
      )}
      {long && (
        <button type="button" className="mt-0.5 text-3xs font-medium text-brand-600 hover:underline" onClick={() => setOpen(!open)}>
          {open ? __('Show less', 'digispot-ai') : __('Show more', 'digispot-ai')}
        </button>
      )}
    </div>
  );
}

function Diff({ label, before, after }: { label: string; before: string; after: string }) {
  return (
    <li>
      <span className="text-xs font-medium text-gray-700">{label}</span>
      <div className="mt-1 flex flex-col gap-1.5 sm:flex-row">
        <Value text={before} tone="before" />
        <Value text={after} tone="after" />
      </div>
    </li>
  );
}

/** Operations whose before/after is a whole page body: shown as a diff. */
const CONTENT_OPERATIONS = new Set(['update_post_content', 'patch_content']);

/** One changed line: a deleted+added pair shows word-level marks. */
function DiffLine({ op, pair }: { op: DiffOp; pair?: DiffOp }) {
  if (pair) {
    return (
      <div className="whitespace-pre-wrap break-words border-l-2 border-amber-300 bg-amber-50/50 px-2 py-0.5">
        {diffWords(op.text, pair.text).map((w, i) =>
          w.type === 'same' ? (
            <span key={i}>{w.text}</span>
          ) : w.type === 'del' ? (
            <del key={i} className="bg-red-100 text-red-800 decoration-red-400">{w.text}</del>
          ) : (
            <ins key={i} className="bg-emerald-100 text-emerald-900 no-underline">{w.text}</ins>
          ),
        )}
      </div>
    );
  }
  const tone =
    op.type === 'del'
      ? 'border-red-300 bg-red-50/70 text-red-900 line-through decoration-red-300'
      : op.type === 'add'
        ? 'border-emerald-400 bg-emerald-50/70 text-emerald-950'
        : 'border-transparent text-gray-500';
  return (
    <div className={`whitespace-pre-wrap break-words border-l-2 px-2 py-0.5 ${tone}`}>
      <span className="mr-1 select-none opacity-50">{op.type === 'del' ? '−' : op.type === 'add' ? '+' : ' '}</span>
      {op.text}
    </div>
  );
}

/** Pair each run of deleted lines with the added run right after it. */
function renderHunk(ops: DiffOp[]) {
  const out: JSX.Element[] = [];
  let i = 0;
  while (i < ops.length) {
    if (ops[i].type !== 'del') {
      out.push(<DiffLine key={i} op={ops[i]} />);
      i++;
      continue;
    }
    let d = i;
    while (d < ops.length && ops[d].type === 'del') d++;
    let a = d;
    while (a < ops.length && ops[a].type === 'add') a++;
    const dels = ops.slice(i, d);
    const adds = ops.slice(d, a);
    if (dels.length === adds.length) {
      dels.forEach((op, k) => out.push(<DiffLine key={i + k} op={op} pair={adds[k]} />));
    } else {
      [...dels, ...adds].forEach((op, k) => out.push(<DiffLine key={i + k} op={op} />));
    }
    i = a;
  }
  return out;
}

/** Page body rewrite: only the changed lines, with what changed in each marked. */
function ContentDiff({ label, before, after }: { label: string; before: string; after: string }) {
  const [full, setFull] = useState(false);
  const { parts, removed, added } = useMemo(() => {
    const ops = diffLines(before, after);
    return {
      parts: hunks(ops, 1),
      removed: ops.filter((o) => o.type === 'del').length,
      added: ops.filter((o) => o.type === 'add').length,
    };
  }, [before, after]);

  if (full) {
    return (
      <>
        <Diff label={label} before={before} after={after} />
        <li>
          <button type="button" className="text-3xs font-medium text-brand-600 hover:underline" onClick={() => setFull(false)}>
            {__('Show only the changes', 'digispot-ai')}
          </button>
        </li>
      </>
    );
  }
  return (
    <li>
      <div className="flex items-center justify-between gap-2">
        <span className="text-xs font-medium text-gray-700">{label}</span>
        <span className="text-3xs text-gray-500">
          {sprintf(
            /* translators: 1: lines removed, 2: lines added */
            __('%1$d lines removed, %2$d added', 'digispot-ai'),
            removed,
            added,
          )}
        </span>
      </div>
      {parts.length === 0 ? (
        <p className="mt-1 text-xs italic text-gray-500">{__('No visible change to the text.', 'digispot-ai')}</p>
      ) : (
        <div className="mt-1 max-h-96 overflow-auto rounded-md border border-gray-200 bg-white font-mono text-2xs leading-relaxed">
          {parts.map((h, i) => (
            <div key={i}>
              {h.skippedBefore > 0 && (
                <div className="border-y border-gray-100 bg-gray-50 px-2 py-0.5 text-center text-3xs text-gray-400">
                  {sprintf(
                    /* translators: %d: number of unchanged lines hidden */
                    _n('%d unchanged line', '%d unchanged lines', h.skippedBefore, 'digispot-ai'),
                    h.skippedBefore,
                  )}
                </div>
              )}
              {renderHunk(h.ops)}
            </div>
          ))}
        </div>
      )}
      <button type="button" className="mt-1 text-3xs font-medium text-brand-600 hover:underline" onClick={() => setFull(true)}>
        {__('Show full before and after', 'digispot-ai')}
      </button>
    </li>
  );
}

/** Redirects a new redirect re-points (A -> B becomes A -> C), shown as their own rows. */
function repointedRows(r: McpFixResult) {
  return (r.repointed ?? []).map((x) => (
    <Diff
      key={`rp${x.id}`}
      label={__('Existing redirect, re-pointed to skip a hop', 'digispot-ai')}
      before={`${x.source} → ${x.target}`}
      after={`${x.source} → ${x.new_target}`}
    />
  ));
}

interface PageGroup {
  key: string;
  title: string;
  url?: string;
  rows: McpFixResult[];
}

function groupByPage(results: McpFixResult[]): PageGroup[] {
  const groups = new Map<string, PageGroup>();
  for (const r of results) {
    const key = r.post_id ? `p${r.post_id}` : 'site';
    const title = r.page_title || (r.post_id ? sprintf(__('Page #%d', 'digispot-ai'), r.post_id) : __('Site-wide', 'digispot-ai'));
    if (!groups.has(key)) groups.set(key, { key, title, url: r.page_url, rows: [] });
    groups.get(key)!.rows.push(r);
  }
  return [...groups.values()];
}

function PageLink({ url }: { url: string }) {
  return (
    <a href={url} target="_blank" rel="noreferrer" className="inline-flex shrink-0 align-middle text-gray-400 hover:text-brand-600" aria-label={__('View page', 'digispot-ai')}>
      <ExternalLink size={12} />
    </a>
  );
}

function Preview({ item }: { item: McpApproval }) {
  const [all, setAll] = useState(false);
  const p = item.preview;

  if (p?.undo?.length) {
    return (
      <div className="space-y-2">
        {p.force && (
          <p className="text-xs font-medium text-amber-700">
            {__('Forced undo: it also reverts fields that were changed again after this change.', 'digispot-ai')}
          </p>
        )}
        <ul className="space-y-2.5">
          {p.undo.map((u) => (
            /* Undo swaps the recorded after value back to before. */
            <Diff key={u.id} label={`${u.field_label} · ${u.object.title}`} before={u.after ?? ''} after={u.before ?? ''} />
          ))}
        </ul>
      </div>
    );
  }

  const groups = groupByPage(p?.results ?? []);
  if (groups.length === 0) return null;
  const shown = all ? groups : groups.slice(0, PAGES_SHOWN);
  const checks = p?.content_checks;

  return (
    <div className="space-y-2">
      {checks && checks.warnings.length > 0 && (
        <div className={`rounded-md border px-3 py-2 text-xs ${checks.risk === 'high' ? 'border-red-200 bg-red-50 text-red-900' : 'border-amber-200 bg-amber-50 text-amber-900'}`}>
          <p className="flex items-center gap-1.5 font-semibold">
            <AlertTriangle size={14} />
            {checks.risk === 'high' ? __('Check carefully: this edit removes a lot', 'digispot-ai') : __('Check before approving', 'digispot-ai')}
          </p>
          <ul className="mt-1 list-disc space-y-0.5 pl-5">
            {checks.warnings.map((w, i) => (
              <li key={i}>{w}</li>
            ))}
          </ul>
        </div>
      )}
      {shown.map((g) => (
        <div key={g.key} className="rounded-md border border-gray-200 bg-white p-2.5">
          {groups.length > 1 && (
            <div className="mb-2 flex items-center gap-1.5 text-xs font-semibold text-gray-900">
              <span className="truncate">{g.title}</span>
              {g.url && <PageLink url={g.url} />}
            </div>
          )}
          <ul className="space-y-2.5">
            {g.rows.map((r, i) => {
              const label = r.field_label || OPERATION_LABEL[r.operation] || r.operation;
              return CONTENT_OPERATIONS.has(r.operation) && typeof r.before === 'string' && typeof r.after === 'string' ? (
                <ContentDiff key={i} label={label} before={r.before} after={r.after} />
              ) : (
                [<Diff key={i} label={label} before={show(r.before)} after={show(r.after)} />, ...repointedRows(r)]
              );
            })}
          </ul>
        </div>
      ))}
      {groups.length > PAGES_SHOWN && (
        <button type="button" className="flex items-center gap-1 text-xs font-medium text-brand-600 hover:underline" onClick={() => setAll(!all)}>
          <ChevronDown size={14} className={all ? 'rotate-180' : ''} />
          {all
            ? __('Show fewer pages', 'digispot-ai')
            : sprintf(
                /* translators: %d: number of pages */
                __('Show all %d pages', 'digispot-ai'),
                groups.length,
              )}
        </button>
      )}
    </div>
  );
}

function pageCount(item: McpApproval): number {
  if (item.preview?.undo?.length) return 0;
  return groupByPage(item.preview?.results ?? []).filter((g) => g.key !== 'site').length;
}

function Summary({ item }: { item: McpApproval }) {
  const pages = pageCount(item);
  const changes = item.preview?.undo?.length ?? item.preview?.results?.length ?? 0;
  const groups = groupByPage(item.preview?.results ?? []);
  const where =
    pages === 1
      ? sprintf(
          /* translators: %s: page title */
          __('on %s', 'digispot-ai'),
          groups[0].title,
        )
      : pages > 1
        ? sprintf(
            /* translators: %d: number of pages */
            _n('on %d page', 'on %d pages', pages, 'digispot-ai'),
            pages,
          )
        : '';
  return (
    <>
      <span className="font-semibold text-gray-900">{abilityTitle(item.ability)}</span>
      {where && <span className="text-gray-600"> {where}</span>}
      {pages === 1 && groups[0].url && (
        <>
          {' '}
          <PageLink url={groups[0].url} />
        </>
      )}
      {changes > 1 && (
        <span className="ml-1.5 text-xs text-gray-500">
          {sprintf(
            /* translators: %d: number of changes */
            _n('(%d change)', '(%d changes)', changes, 'digispot-ai'),
            changes,
          )}
        </span>
      )}
    </>
  );
}

/** Agent changes waiting for the owner, with a preview and approve/reject. */
export function ApprovalsQueue({ refreshKey, onDecided }: { refreshKey: number; onDecided?: () => void }) {
  const [items, setItems] = useState<McpApproval[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState<number | null>(null);
  const [loading, setLoading] = useState(false);
  const [confirmAll, setConfirmAll] = useState<'approve' | 'reject' | null>(null);
  const [bulk, setBulk] = useState<{ done: number; total: number; decision: 'approve' | 'reject' } | null>(null);

  const load = useCallback(() => {
    setLoading(true);
    getMcpApprovals()
      .then((r) => setItems(r.items))
      .catch((e: unknown) => setError(toUserApiMessage(e)))
      .finally(() => setLoading(false));
  }, []);

  useEffect(load, [load, refreshKey]);

  useEffect(() => {
    if (!confirmAll) return;
    const t = window.setTimeout(() => setConfirmAll(null), 5000);
    return () => window.clearTimeout(t);
  }, [confirmAll]);

  /** Returns an error message, or null when the decision went through. */
  const run = async (item: McpApproval, decision: 'approve' | 'reject'): Promise<string | null> => {
    try {
      const updated = await decideMcpApproval(item.id, decision);
      setItems((list) => (list ?? []).map((i) => (i.id === updated.id ? updated : i)));
      return updated.status === 'failed' ? updated.result?.error || __('The change could not be applied.', 'digispot-ai') : null;
    } catch (e) {
      return toUserApiMessage(e);
    }
  };

  const decide = async (item: McpApproval, decision: 'approve' | 'reject') => {
    setBusy(item.id);
    setError(null);
    const err = await run(item, decision);
    setBusy(null);
    if (err) {
      setError(err);
      load(); // A stale request comes back with a refreshed preview.
    }
    onDecided?.();
  };

  const decideAll = async (decision: 'approve' | 'reject') => {
    if (confirmAll !== decision) {
      setConfirmAll(decision);
      return;
    }
    setConfirmAll(null);
    setError(null);
    const queue = pending;
    const failures: string[] = [];
    for (let i = 0; i < queue.length; i++) {
      setBulk({ done: i, total: queue.length, decision });
      setBusy(queue[i].id);
      const err = await run(queue[i], decision);
      if (err) failures.push(`${abilityTitle(queue[i].ability)}: ${err}`);
    }
    setBusy(null);
    setBulk(null);
    if (failures.length) {
      setError(
        sprintf(
          /* translators: 1: number failed, 2: error list */
          _n('%1$d request could not be completed. %2$s', '%1$d requests could not be completed. %2$s', failures.length, 'digispot-ai'),
          failures.length,
          failures.join(' · '),
        ),
      );
      load();
    }
    onDecided?.();
  };

  const pending = (items ?? []).filter((i) => i.status === 'pending');
  const decided = (items ?? []).filter((i) => i.status !== 'pending').slice(0, 10);
  const locked = busy !== null;

  return (
    <Card className={pending.length > 0 ? 'border-amber-200 ring-1 ring-amber-100' : ''}>
      <CardContent className="space-y-4 p-4 text-sm sm:p-5">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="flex min-w-0 items-start gap-3">
            <span
              className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-full ${
                pending.length > 0 ? 'bg-amber-100 text-amber-700' : 'bg-emerald-50 text-emerald-600'
              }`}
            >
              {pending.length > 0 ? <ShieldAlert size={18} /> : <CheckCircle2 size={18} />}
            </span>
            <div className="min-w-0">
              <h2 className="text-base font-semibold text-gray-900">
                {pending.length > 0
                  ? sprintf(
                      /* translators: %d: number of pending requests */
                      _n('%d change waiting for your approval', '%d changes waiting for your approval', pending.length, 'digispot-ai'),
                      pending.length,
                    )
                  : __('Approvals', 'digispot-ai')}
              </h2>
              <p className="mt-0.5 text-xs text-gray-500">
                {pending.length > 0
                  ? __('Nothing changes until you approve. Approved changes go to the change history and can be undone.', 'digispot-ai')
                  : items
                    ? __('All caught up. Changes that need your OK show up here with a before and after preview.', 'digispot-ai')
                    : __('Loading requests…', 'digispot-ai')}
              </p>
            </div>
          </div>
          <div className="flex shrink-0 items-center gap-1.5">
            {pending.length > 1 && (
              <>
                <Button size="sm" variant={confirmAll === 'approve' ? 'success' : 'default'} disabled={locked} onClick={() => decideAll('approve')}>
                  <Check />
                  {confirmAll === 'approve'
                    ? sprintf(
                        /* translators: %d: number of requests */
                        __('Click again to approve %d', 'digispot-ai'),
                        pending.length,
                      )
                    : __('Approve all', 'digispot-ai')}
                </Button>
                <Button size="sm" variant={confirmAll === 'reject' ? 'destructive' : 'outline'} disabled={locked} onClick={() => decideAll('reject')}>
                  <X />
                  {confirmAll === 'reject' ? __('Click again to reject all', 'digispot-ai') : __('Reject all', 'digispot-ai')}
                </Button>
              </>
            )}
            <Button variant="ghost" size="sm" onClick={load} disabled={loading || locked} aria-label={__('Refresh', 'digispot-ai')}>
              <RefreshCw className={loading ? 'animate-spin' : ''} />
            </Button>
          </div>
        </div>

        {bulk && (
          <p className="flex items-center gap-2 rounded-md bg-gray-50 px-3 py-2 text-xs text-gray-700">
            <Loader2 size={14} className="animate-spin" />
            {sprintf(
              /* translators: 1: done count, 2: total */
              bulk.decision === 'approve' ? __('Approving %1$d of %2$d…', 'digispot-ai') : __('Rejecting %1$d of %2$d…', 'digispot-ai'),
              bulk.done + 1,
              bulk.total,
            )}
          </p>
        )}

        {error && <AppNotice variant="error" message={error} onDismiss={() => setError(null)} />}

        {!items && !error && <ListSkeleton rows={2} />}

        {pending.length > 0 && (
          <ul className="space-y-3">
            {pending.map((item) => (
              <li key={item.id} className="rounded-lg border border-gray-200 bg-gray-50/60">
                <div className="flex flex-wrap items-start justify-between gap-3 border-b border-gray-200 px-3.5 py-3">
                  <div className="min-w-0 flex-1">
                    <p className="text-sm leading-snug">
                      <Summary item={item} />
                    </p>
                    <p className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-gray-500">
                      <span className="inline-flex items-center gap-1">
                        <Bot size={12} />
                        {item.agent_name || item.user}
                      </span>
                      <span aria-hidden>·</span>
                      <span>{timeAgo(item.created_at)}</span>
                      {item.reason === 'high_impact' && (
                        <span title={__('Changes page content, canonical URLs or schema, so it always needs your OK.', 'digispot-ai')}>
                          <Badge variant="warning" size="xs">
                            {__('High impact', 'digispot-ai')}
                          </Badge>
                        </span>
                      )}
                      {item.reason === 'suggest' && (
                        <span title={__('From an app set to Suggest changes: it always waits for you.', 'digispot-ai')}>
                          <Badge variant="default" size="xs">
                            {__('Suggestion', 'digispot-ai')}
                          </Badge>
                        </span>
                      )}
                    </p>
                  </div>
                  <div className="flex shrink-0 gap-1.5">
                    <Button size="sm" disabled={locked} onClick={() => decide(item, 'approve')}>
                      {busy === item.id ? <Loader2 className="animate-spin" /> : <Check />}
                      {__('Approve', 'digispot-ai')}
                    </Button>
                    <Button variant="outline" size="sm" disabled={locked} onClick={() => decide(item, 'reject')}>
                      <X />
                      {__('Reject', 'digispot-ai')}
                    </Button>
                  </div>
                </div>
                <div className="px-3.5 py-3">
                  <Preview item={item} />
                </div>
              </li>
            ))}
          </ul>
        )}

        {decided.length > 0 && (
          <details className="group text-xs">
            <summary className="flex cursor-pointer list-none items-center gap-1 font-medium text-gray-600 hover:text-gray-900">
              <ChevronDown size={14} className="transition-transform group-open:rotate-180" />
              {sprintf(
                /* translators: %d: number of decided requests */
                _n('%d recent decision', '%d recent decisions', decided.length, 'digispot-ai'),
                decided.length,
              )}
            </summary>
            <ul className="mt-2 divide-y divide-gray-100 rounded-md border border-gray-200">
              {decided.map((item) => (
                <li key={item.id} className="flex flex-wrap items-center gap-x-2 gap-y-1 px-3 py-2">
                  <Badge variant={STATUS[item.status].variant} size="xs">
                    {STATUS[item.status].label}
                  </Badge>
                  <span className="min-w-0 flex-1 text-gray-700">
                    <Summary item={item} />
                  </span>
                  <span className="text-gray-500">
                    {item.decided_by
                      ? sprintf(
                          /* translators: 1: person who decided, 2: relative time */
                          __('by %1$s · %2$s', 'digispot-ai'),
                          item.decided_by,
                          timeAgo(item.decided_at || item.created_at),
                        )
                      : timeAgo(item.created_at)}
                  </span>
                  {item.status === 'failed' && item.result?.error && <span className="w-full text-red-700">{item.result.error}</span>}
                </li>
              ))}
            </ul>
          </details>
        )}
      </CardContent>
    </Card>
  );
}
