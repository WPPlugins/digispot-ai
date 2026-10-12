import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { ChevronDown, ChevronRight, ExternalLink, RefreshCw, Unlink } from 'lucide-react';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { PageHeader } from '../components/ui/page-header';
import { Card, CardContent } from '../components/ui/card';
import { Button } from '../components/ui/button';
import { Badge } from '../components/ui/badge';
import { ListSkeleton } from '../components/ui/skeleton';
import { EmptyState } from '../components/ui/empty-state';
import { SearchInput } from '../components/ui/search-input';
import { ToggleSwitch } from '../components/ui/toggle-switch';
import AppNotice, { type AppNoticeData } from '../components/ui/app-notice';
import { AppSelect } from '../components/ui/app-select';
import { toUserApiMessage } from '../api/apiErrors';
import {
  fixLinkUrl,
  getLinkHealthSettings,
  getLinkHealthSummary,
  getLinkUrl,
  getLinkUrls,
  recheckLinkUrl,
  runLinkCheck,
  saveLinkHealthSettings,
  type LinkFixAction,
  type LinkHealthSettings,
  type LinkHealthSummary,
  type LinkScope,
  type LinkState,
  type LinkUrl,
  type LinkUrlDetail,
  type LinkUrlPage,
} from '../api/linkHealthApi';

const inputClass =
  'w-full rounded-md border border-gray-300 bg-white px-2.5 py-1.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20';

type View = '' | LinkState | 'hidden';

const STATE_LABEL: Record<LinkState, string> = {
  broken: __('Broken', 'digispot-ai'),
  warning: __('Failing, rechecking', 'digispot-ai'),
  redirect: __('Redirected', 'digispot-ai'),
  blocked: __('Could not verify', 'digispot-ai'),
  ok: __('Working', 'digispot-ai'),
  unchecked: __('Not checked yet', 'digispot-ai'),
};

const STATE_BADGE: Record<LinkState, 'error' | 'warning' | 'default' | 'success' | 'outline'> = {
  broken: 'error',
  warning: 'warning',
  redirect: 'default',
  blocked: 'outline',
  ok: 'success',
  unchecked: 'outline',
};

/** Technical SEO → Broken links: every link in posts and pages, checked in the background. */
const BrokenLinks: React.FC = () => {
  const [summary, setSummary] = useState<LinkHealthSummary | null>(null);
  const [list, setList] = useState<LinkUrlPage | null>(null);
  const [view, setView] = useState<View>('');
  const [scope, setScope] = useState<LinkScope>('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [open, setOpen] = useState<number | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState<AppNoticeData | null>(null);
  const [running, setRunning] = useState(false);

  const loadSummary = useCallback(() => {
    getLinkHealthSummary()
      .then(setSummary)
      .catch((e) => setError(toUserApiMessage(e)));
  }, []);

  const loadList = useCallback(() => {
    setError('');
    getLinkUrls({ state: view === 'hidden' ? '' : view, scope, search, page, dismissed: view === 'hidden' })
      .then(setList)
      .catch((e) => setError(toUserApiMessage(e)));
  }, [view, scope, search, page]);

  useEffect(() => {
    loadSummary();
  }, [loadSummary]);

  useEffect(() => {
    const t = window.setTimeout(loadList, search ? 300 : 0);
    return () => window.clearTimeout(t);
  }, [loadList, search]);

  const refresh = () => {
    loadSummary();
    loadList();
  };

  const checkNow = async () => {
    setRunning(true);
    try {
      const res = await runLinkCheck();
      setSummary({ ...res.summary, module_enabled: true, check_external: summary?.check_external ?? true, next_run: summary?.next_run ?? null });
      loadList();
      if (res.locked) setNotice({ variant: 'info', message: __('A check is already running. Try again in a minute.', 'digispot-ai'), autoDismissMs: 4000 });
    } catch (e) {
      setNotice({ variant: 'error', message: toUserApiMessage(e) });
    } finally {
      setRunning(false);
    }
  };

  if (error && !summary) {
    return (
      <div className="space-y-4">
        <Header />
        <AppNotice variant="error" title={__('Could not load broken links', 'digispot-ai')} message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: refresh }} />
      </div>
    );
  }
  if (!summary) {
    return (
      <div className="space-y-4">
        <Header />
        <ListSkeleton rows={5} />
      </div>
    );
  }
  if (!summary.module_enabled) {
    return (
      <div className="space-y-4">
        <Header />
        <Card>
          <EmptyState
            icon={<Unlink size={36} />}
            title={__('Broken link checks are turned off', 'digispot-ai')}
            description={__('When on, every link in your posts and pages is checked in the background and broken ones are listed here with a fix.', 'digispot-ai')}
            action={
              <Link to="/settings/modules" className="inline-flex items-center rounded-md bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600">
                {__('Turn on in Modules', 'digispot-ai')}
              </Link>
            }
          />
        </Card>
      </div>
    );
  }

  const pending = summary.unchecked;

  return (
    <div className="space-y-4 max-w-full mx-auto">
      <Header />
      {notice && <AppNotice {...notice} onDismiss={() => setNotice(null)} />}

      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        <Tile label={__('Broken', 'digispot-ai')} value={summary.broken} tone={summary.broken ? 'text-red-700' : 'text-gray-900'} onClick={() => { setView('broken'); setPage(1); }} />
        <Tile label={__('Redirected', 'digispot-ai')} value={summary.redirect} onClick={() => { setView('redirect'); setPage(1); }} />
        <Tile label={__('Could not verify', 'digispot-ai')} value={summary.blocked} onClick={() => { setView('blocked'); setPage(1); }} />
        <Tile label={__('Links checked', 'digispot-ai')} value={summary.checked} sub={summary.total ? sprintf(_x('of %d', '%d: total links', 'digispot-ai'), summary.total - summary.dismissed) : undefined} />
      </div>

      <div className="flex flex-wrap items-center gap-3 text-sm text-gray-600">
        {summary.scanning ? (
          <span>{sprintf(__('Collecting links from your posts and pages (%d found so far). Checking starts right away and continues in the background.', 'digispot-ai'), summary.total)}</span>
        ) : summary.total === 0 ? (
          <span>{__('No links found in your published posts and pages.', 'digispot-ai')}</span>
        ) : pending > 0 ? (
          <span>{sprintf(__('Checked %1$d of %2$d links. The rest are checked a few at a time in the background.', 'digispot-ai'), summary.checked, summary.total - summary.dismissed)}</span>
        ) : (
          <span>{__('Every link has been checked. Working links are checked again every week.', 'digispot-ai')}</span>
        )}
        {(pending > 0 || summary.scanning) && (
          <Button size="sm" variant="outline" onClick={checkNow} disabled={running}>
            <RefreshCw className={running ? 'animate-spin' : ''} />
            {running ? __('Checking…', 'digispot-ai') : __('Check now', 'digispot-ai')}
          </Button>
        )}
      </div>

      <Card>
        <div className="flex flex-wrap items-center gap-2 border-b border-gray-100 p-3">
          <AppSelect
            className="w-auto min-w-[12rem]"
            value={view}
            onChange={(v) => { setView(v as View); setPage(1); setOpen(null); }}
            aria-label={__('Show', 'digispot-ai')}
            options={[
              { value: '', label: __('Links that need attention', 'digispot-ai') },
              { value: 'broken', label: STATE_LABEL.broken },
              { value: 'warning', label: STATE_LABEL.warning },
              { value: 'redirect', label: STATE_LABEL.redirect },
              { value: 'blocked', label: STATE_LABEL.blocked },
              { value: 'ok', label: STATE_LABEL.ok },
              { value: 'unchecked', label: STATE_LABEL.unchecked },
              { value: 'hidden', label: __('Hidden', 'digispot-ai') },
            ]}
          />
          <AppSelect
            className="w-auto min-w-[10rem]"
            value={scope}
            onChange={(v) => { setScope(v as LinkScope); setPage(1); }}
            aria-label={__('Links to', 'digispot-ai')}
            options={[
              { value: '', label: __('All links', 'digispot-ai') },
              { value: 'internal', label: __('Links to your site', 'digispot-ai') },
              { value: 'external', label: __('Links to other sites', 'digispot-ai') },
            ]}
          />
          <SearchInput value={search} onChange={(v) => { setSearch(v); setPage(1); }} placeholder={__('Search addresses', 'digispot-ai')} containerClassName="min-w-[12rem] flex-1" />
        </div>

        {error && <div className="p-3"><AppNotice variant="error" message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: loadList }} /></div>}
        {!list ? (
          <div className="p-3"><ListSkeleton rows={4} /></div>
        ) : list.items.length === 0 ? (
          <EmptyState icon={<Unlink size={32} />} title={view === '' ? __('No broken or redirected links found so far.', 'digispot-ai') : __('Nothing here.', 'digispot-ai')} />
        ) : (
          <ul className="divide-y divide-gray-100">
            {list.items.map((row) => (
              <UrlRow
                key={row.id}
                row={row}
                open={open === row.id}
                onToggle={() => setOpen(open === row.id ? null : row.id)}
                onChanged={(message) => {
                  setNotice({ variant: 'success', message, autoDismissMs: 5000 });
                  refresh();
                }}
                onError={(message) => setNotice({ variant: 'error', message })}
              />
            ))}
          </ul>
        )}
        {list && list.total > list.per_page && (
          <div className="flex items-center justify-between border-t border-gray-100 p-3 text-sm text-gray-600">
            <span>{sprintf(__('Page %1$d of %2$d', 'digispot-ai'), list.page, Math.ceil(list.total / list.per_page))}</span>
            <div className="flex gap-2">
              <Button size="sm" variant="outline" disabled={list.page <= 1} onClick={() => setPage(list.page - 1)}>{__('Previous', 'digispot-ai')}</Button>
              <Button size="sm" variant="outline" disabled={list.page * list.per_page >= list.total} onClick={() => setPage(list.page + 1)}>{__('Next', 'digispot-ai')}</Button>
            </div>
          </div>
        )}
      </Card>

      <SettingsCard onSaved={loadSummary} onError={(message) => setNotice({ variant: 'error', message })} />
    </div>
  );
};

function Tile({ label, value, sub, tone = 'text-gray-900', onClick }: { label: string; value: number; sub?: string; tone?: string; onClick?: () => void }) {
  const body = (
    <>
      <div className="text-xs font-medium text-gray-500">{label}</div>
      <div className={`mt-1 text-2xl font-semibold ${tone}`}>
        {value}
        {sub && <span className="ml-1 text-sm font-normal text-gray-500">{sub}</span>}
      </div>
    </>
  );
  return onClick ? (
    <button type="button" onClick={onClick} className="rounded-xl border border-gray-200 shadow-xs bg-white p-4 text-left hover:border-brand-300 hover:shadow-sm transition-all">
      {body}
    </button>
  ) : (
    <div className="rounded-xl border border-gray-200 shadow-xs bg-white p-4">{body}</div>
  );
}

/** One URL with its status; expands to the pages using it and the fixes. */
function UrlRow({ row, open, onToggle, onChanged, onError }: { row: LinkUrl; open: boolean; onToggle: () => void; onChanged: (message: string) => void; onError: (message: string) => void }) {
  const [detail, setDetail] = useState<LinkUrlDetail | null>(null);
  const [value, setValue] = useState('');
  const [busy, setBusy] = useState<string>('');
  // The parent passes a fresh callback each render; keep the load keyed on the row only.
  const onErrorRef = useRef(onError);
  onErrorRef.current = onError;

  useEffect(() => {
    if (!open) return;
    setDetail(null);
    getLinkUrl(row.id)
      .then((d) => {
        setDetail(d);
        setValue(d.final_url || '');
      })
      .catch((e) => onErrorRef.current(toUserApiMessage(e)));
  }, [open, row.id]);

  const act = async (action: LinkFixAction, v = '') => {
    setBusy(action);
    const res = await fixLinkUrl(row.id, action, v);
    setBusy('');
    if (!res.ok) {
      onError(res.message || __('The change could not be made. Please try again.', 'digispot-ai'));
      return;
    }
    const failed = (res.result.results || []).filter((r) => r.status !== 'applied');
    if (res.result.status === 'failed' || failed.length) {
      onError([res.result.message, ...failed.map((f) => f.message)].filter(Boolean).join(' '));
      if (res.result.status === 'failed') return;
    }
    onChanged(res.result.message);
  };

  const recheck = async () => {
    setBusy('recheck');
    try {
      const d = await recheckLinkUrl(row.id);
      setDetail(d);
      onChanged(sprintf(_x('Checked again: %s.', '%s: link status', 'digispot-ai'), STATE_LABEL[d.state].toLowerCase()));
    } catch (e) {
      onError(toUserApiMessage(e));
    } finally {
      setBusy('');
    }
  };

  const failing = row.state === 'broken' || row.state === 'warning';
  const path = row.url.replace(/^https?:\/\/[^/]+/, '') || '/';

  return (
    <li className="px-3 py-2.5">
      <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
        <Badge variant={STATE_BADGE[row.state]} size="xs">{STATE_LABEL[row.state]}</Badge>
        <a href={row.url} target="_blank" rel="noreferrer" className="min-w-0 max-w-full flex-1 truncate text-sm text-gray-900 hover:text-brand-700" title={row.url}>
          {row.is_internal ? path : row.url}
        </a>
        {row.http_code > 0 && <span className="text-xs text-gray-500">{row.http_code}</span>}
        <button type="button" onClick={onToggle} className="inline-flex items-center gap-1 text-xs font-medium text-brand-600 hover:text-brand-700" aria-expanded={open}>
          {open ? <ChevronDown size={14} /> : <ChevronRight size={14} />}
          {sprintf(_n('Used on %d page', 'Used on %d pages', row.pages, 'digispot-ai'), row.pages)}
        </button>
      </div>
      {row.state === 'redirect' && row.final_url && (
        <p className="mt-1 truncate text-xs text-gray-500">{sprintf(_x('Goes to %s', '%s: final address', 'digispot-ai'), row.final_url)}</p>
      )}
      {row.state === 'blocked' && <p className="mt-1 text-xs text-gray-500">{__('This site blocks automated checks. The link may well work; open it to be sure.', 'digispot-ai')}</p>}

      {open && (
        <div className="mt-3 space-y-3 rounded-xl border border-gray-100 bg-gray-50/80 p-4 shadow-inner">
          {!detail ? (
            <ListSkeleton rows={2} />
          ) : (
            <>
              <ul className="space-y-1.5">
                {detail.uses.map((u) => (
                  <li key={u.post_id} className="flex flex-wrap items-center gap-x-2 text-sm">
                    <a href={u.url} target="_blank" rel="noreferrer" className="font-medium text-gray-900 hover:text-brand-700">{u.title || u.url}</a>
                    {u.anchors.length > 0 && <span className="text-xs text-gray-500">“{u.anchors.join('”, “')}”</span>}
                    {u.edit_url && (
                      <a href={u.edit_url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-0.5 text-xs text-brand-600 hover:text-brand-700">
                        {__('Edit', 'digispot-ai')} <ExternalLink size={11} />
                      </a>
                    )}
                  </li>
                ))}
              </ul>

              {row.dismissed ? (
                <Button size="sm" variant="outline" disabled={!!busy} onClick={() => act('restore')}>{__('Show again', 'digispot-ai')}</Button>
              ) : (
                <div className="space-y-2">
                  {failing && (
                    <>
                      <div className="flex flex-wrap items-end gap-2">
                        <label className="min-w-[14rem] flex-1 text-xs font-medium text-gray-700">
                          {__('New address', 'digispot-ai')}
                          <input className={`${inputClass} mt-1`} value={value} placeholder="https://" onChange={(e) => setValue(e.target.value)} />
                        </label>
                        <Button size="sm" disabled={!!busy || !value.trim()} onClick={() => act('replace', value.trim())}>
                          {busy === 'replace' ? __('Updating…', 'digispot-ai') : __('Change the link', 'digispot-ai')}
                        </Button>
                        {row.is_internal && (
                          <Button size="sm" variant="outline" disabled={!!busy || !value.trim()} onClick={() => act('redirect', value.trim())}>
                            {__('Redirect the old address', 'digispot-ai')}
                          </Button>
                        )}
                      </div>
                      {detail.suggestions.length > 0 && (
                        <div className="flex flex-wrap items-center gap-1.5 text-xs text-gray-600">
                          <span>{__('Pages that could replace it:', 'digispot-ai')}</span>
                          {detail.suggestions.map((s) => (
                            <button key={s.post_id} type="button" className="rounded-full border border-gray-300 bg-white px-2 py-0.5 hover:border-brand-400" onClick={() => setValue(s.url)}>
                              {s.title}
                            </button>
                          ))}
                        </div>
                      )}
                    </>
                  )}
                  <div className="flex flex-wrap gap-2">
                    {row.state === 'redirect' && row.final_url && (
                      <Button size="sm" disabled={!!busy} onClick={() => act('use_final')}>{__('Link straight to the final address', 'digispot-ai')}</Button>
                    )}
                    {failing && (
                      <Button size="sm" variant="outline" disabled={!!busy} onClick={() => act('unlink')}>{__('Remove the link, keep the text', 'digispot-ai')}</Button>
                    )}
                    <Button size="sm" variant="outline" disabled={!!busy} onClick={recheck}>{busy === 'recheck' ? __('Checking…', 'digispot-ai') : __('Check again', 'digispot-ai')}</Button>
                    <Button size="sm" variant="ghost" disabled={!!busy} onClick={() => act('dismiss')}>{__('Hide', 'digispot-ai')}</Button>
                  </div>
                  <p className="text-xs text-gray-500">{__('Changes to your pages are saved in the change history, where you can undo them.', 'digispot-ai')}</p>
                </div>
              )}
            </>
          )}
        </div>
      )}
    </li>
  );
}

/** Check external links on/off and hosts to skip. */
function SettingsCard({ onSaved, onError }: { onSaved: () => void; onError: (message: string) => void }) {
  const [settings, setSettings] = useState<LinkHealthSettings | null>(null);
  const [hosts, setHosts] = useState('');

  useEffect(() => {
    getLinkHealthSettings()
      .then((s) => {
        setSettings(s);
        setHosts(s.excluded_hosts.join('\n'));
      })
      .catch(() => setSettings(null));
  }, []);

  const save = async (input: Partial<LinkHealthSettings>) => {
    try {
      const s = await saveLinkHealthSettings(input);
      setSettings(s);
      setHosts(s.excluded_hosts.join('\n'));
      onSaved();
    } catch (e) {
      onError(toUserApiMessage(e));
    }
  };

  if (!settings) return null;
  return (
    <Card>
      <CardContent className="space-y-3 p-4">
        <ToggleSwitch
          id="link-health-external"
          label={__('Check links to other sites', 'digispot-ai')}
          checked={settings.check_external}
          onChange={(on) => save({ check_external: on })}
        />
        <p className="text-xs text-gray-500">{__('Only the link address is requested, a few links at a time, and never more than two per site in each run.', 'digispot-ai')}</p>
        {settings.check_external && (
          <label className="block text-xs font-medium text-gray-700">
            {__('Sites not to check (one per line)', 'digispot-ai')}
            <textarea className={`${inputClass} mt-1 h-20`} value={hosts} placeholder="example.com" onChange={(e) => setHosts(e.target.value)} onBlur={() => save({ excluded_hosts: hosts.split(/\s+/).filter(Boolean) })} />
          </label>
        )}
      </CardContent>
    </Card>
  );
}

function Header() {
  return (
    <PageHeader
      title={__('Broken links', 'digispot-ai')}
      description={__('Every link in your posts and pages, checked in the background, with a fix for the broken and redirected ones.', 'digispot-ai')}
      icon={<Unlink size={16} />}
    />
  );
}

export default BrokenLinks;
