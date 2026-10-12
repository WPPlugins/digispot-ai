import React, { useCallback, useEffect, useState } from 'react';
import { Loader2, UserPlus, ExternalLink, Pencil, Trash2 } from 'lucide-react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button } from './ui/button';
import { SearchInput } from './ui/search-input';
import AppNotice from './ui/app-notice';
import { AppSelect } from './ui/app-select';
import { getTeamPeople, addTeamPerson, changeTeamRole, type TeamPeople as TeamPeopleData, type TeamLevel } from '../api/rolesApi';

const LEVEL_LABEL: Record<TeamLevel, string> = {
  admin: __('Everything', 'digispot-ai'),
  settings: __('SEO tools + settings', 'digispot-ai'),
  workspace: __('SEO tools', 'digispot-ai'),
  writer: __('SEO of own posts', 'digispot-ai'),
  none: __('No SEO access', 'digispot-ai'),
};

const LEVEL_STYLE: Record<TeamLevel, string> = {
  admin: 'bg-gray-900 text-white',
  settings: 'bg-brand-100 text-brand-800',
  workspace: 'bg-emerald-50 text-emerald-700',
  writer: 'bg-gray-100 text-gray-700',
  none: 'bg-gray-50 text-gray-400',
};

const inputClass = 'mt-1 w-full rounded-md border border-gray-300 px-2.5 py-1.5 text-sm focus:border-brand-500 focus:outline-none';

/**
 * Team access → People. Add a teammate with a role, move people up or down
 * a role, and remove them through WordPress's own confirmation screen.
 * The server applies WordPress's user rules (create_users, promote_user,
 * delete_user), so this does exactly what Users → Add New / Change role do.
 */
const TeamPeople: React.FC<{ onChanged?: () => void }> = ({ onChanged }) => {
  const [data, setData] = useState<TeamPeopleData | null>(null);
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState<number | 'add' | null>(null);
  const [adding, setAdding] = useState(false);
  const [form, setForm] = useState({ email: '', first_name: '', last_name: '', role: 'seo_manager', notify: true });

  const load = useCallback(() => {
    getTeamPeople({ search, page })
      .then((d) => {
        setData(d);
        // Default the new-person role to SEO Manager when it can be given, else the first non-admin role.
        setForm((f) => (d.roles.some((r) => r.slug === f.role) ? f : { ...f, role: d.roles.find((r) => r.level !== 'admin')?.slug ?? d.roles[0]?.slug ?? '' }));
      })
      .catch((e) => setError(e instanceof Error ? e.message : __('Could not load your team.', 'digispot-ai')));
  }, [search, page]);

  useEffect(() => {
    const t = setTimeout(load, search ? 300 : 0);
    return () => clearTimeout(t);
  }, [load, search]);

  const change = async (id: number, name: string, role: string) => {
    setBusy(id);
    setError('');
    setNotice('');
    try {
      const { person } = await changeTeamRole(id, role);
      setData((d) => (d ? { ...d, people: d.people.map((p) => (p.id === id ? person : p)) } : d));
      setNotice(sprintf(__('%1$s is now %2$s.', 'digispot-ai'), name, person.role_name));
      onChanged?.();
    } catch (e) {
      setError(e instanceof Error ? e.message : __('The role could not be changed.', 'digispot-ai'));
    } finally {
      setBusy(null);
    }
  };

  const add = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy('add');
    setError('');
    setNotice('');
    try {
      const { person, created } = await addTeamPerson(form);
      let message = sprintf(__('%1$s already had an account and was added to this site as %2$s.', 'digispot-ai'), person.name, person.role_name);
      if (created) {
        message = form.notify
          ? sprintf(__('%1$s was added as %2$s. WordPress emailed them a link to set their password.', 'digispot-ai'), person.name, person.role_name)
          : sprintf(__('%1$s was added as %2$s. Send them a password reset from Users when they are ready.', 'digispot-ai'), person.name, person.role_name);
      }
      setNotice(message);
      setForm((f) => ({ ...f, email: '', first_name: '', last_name: '' }));
      setAdding(false);
      if (search || page !== 1) {
        setSearch('');
        setPage(1);
      } else {
        load();
      }
      onChanged?.();
    } catch (err) {
      setError(err instanceof Error ? err.message : __('The person could not be added.', 'digispot-ai'));
    } finally {
      setBusy(null);
    }
  };

  const pages = data ? Math.max(1, Math.ceil(data.total / data.per_page)) : 1;

  return (
    <div className="bg-white border border-gray-200 rounded-card shadow-card">
      <div className="flex flex-wrap items-center gap-3 border-b border-gray-100 p-4">
        <div className="min-w-0 flex-1">
          <p className="text-sm font-semibold text-gray-900">{__('People', 'digispot-ai')}</p>
          <p className="text-xs text-gray-600">{__('Everyone who can write on this site, with their role and Digispot access. Change a role to move someone up or down.', 'digispot-ai')}</p>
        </div>
        <SearchInput value={search} onChange={(v) => { setSearch(v); setPage(1); }} placeholder={__('Search name or email', 'digispot-ai')} containerClassName="w-56" />
        {data?.can_create && (
          <Button size="sm" onClick={() => setAdding((a) => !a)} aria-expanded={adding}>
            <UserPlus /> {__('Add person', 'digispot-ai')}
          </Button>
        )}
      </div>

      {error && <div className="px-4 pt-3"><AppNotice variant="error" message={error} /></div>}
      {notice && <div className="px-4 pt-3"><AppNotice variant="success" message={notice} /></div>}

      {adding && data && (
        <form onSubmit={add} className="grid gap-3 border-b border-gray-100 bg-gray-50/60 p-4 sm:grid-cols-2 lg:grid-cols-5">
          <label className="text-xs text-gray-600 lg:col-span-2">
            {__('Email', 'digispot-ai')}
            <input type="email" required className={inputClass} value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} />
          </label>
          <label className="text-xs text-gray-600">
            {__('First name', 'digispot-ai')}
            <input className={inputClass} value={form.first_name} onChange={(e) => setForm({ ...form, first_name: e.target.value })} />
          </label>
          <label className="text-xs text-gray-600">
            {__('Last name', 'digispot-ai')}
            <input className={inputClass} value={form.last_name} onChange={(e) => setForm({ ...form, last_name: e.target.value })} />
          </label>
          <div className="text-xs text-gray-600">
            <span id="team-add-role-label">{__('Role', 'digispot-ai')}</span>
            <AppSelect
              aria-labelledby="team-add-role-label"
              className="mt-1"
              value={form.role}
              onChange={(v) => setForm({ ...form, role: v })}
              options={data.roles.map((r) => ({ value: r.slug, label: `${r.name} · ${LEVEL_LABEL[r.level]}` }))}
            />
          </div>
          <label className="flex items-center gap-2 text-xs text-gray-600 sm:col-span-2 lg:col-span-4">
            <input type="checkbox" checked={form.notify} onChange={(e) => setForm({ ...form, notify: e.target.checked })} />
            {__('Email them a link to set their password (the same email WordPress sends from Users → Add New)', 'digispot-ai')}
          </label>
          <div className="flex justify-end gap-2">
            <Button type="button" size="sm" variant="outline" onClick={() => setAdding(false)}>{__('Cancel', 'digispot-ai')}</Button>
            <Button type="submit" size="sm" disabled={busy === 'add'}>
              {busy === 'add' && <Loader2 className="animate-spin" />} {__('Add', 'digispot-ai')}
            </Button>
          </div>
        </form>
      )}

      {!data && !error && (
        <p className="flex items-center gap-2 p-4 text-sm text-gray-500"><Loader2 className="h-4 w-4 animate-spin" /> {__('Loading your team…', 'digispot-ai')}</p>
      )}

      {data && (
        <div className="overflow-x-auto">
          <table className="w-full text-left">
            <thead className="bg-gray-50 text-2xs uppercase tracking-wide text-gray-500">
              <tr>
                <th className="px-3 py-2">{__('Person', 'digispot-ai')}</th>
                <th className="px-3 py-2">{__('Role', 'digispot-ai')}</th>
                <th className="px-3 py-2">{__('Digispot access', 'digispot-ai')}</th>
                <th className="px-3 py-2 text-right">{__('Actions', 'digispot-ai')}</th>
              </tr>
            </thead>
            <tbody>
              {data.people.length === 0 && (
                <tr>
                  <td colSpan={4} className="px-3 py-6 text-center text-sm text-gray-500">
                    {search ? __('No one matches that search.', 'digispot-ai') : __('No one else can write on this site yet.', 'digispot-ai')}
                  </td>
                </tr>
              )}
              {data.people.map((p) => (
                <tr key={p.id} className="border-t border-gray-100">
                  <td className="px-3 py-2.5">
                    <div className="flex items-center gap-2.5">
                      <img src={p.avatar} alt="" className="h-7 w-7 rounded-full" />
                      <div className="min-w-0">
                        <p className="truncate text-sm font-medium text-gray-900">
                          {p.name}
                          {p.is_self && <span className="ml-1.5 text-2xs font-normal text-gray-500">{__('(you)', 'digispot-ai')}</span>}
                          {p.is_agent && <span className="ml-1.5 rounded bg-violet-50 px-1.5 py-0.5 text-2xs font-normal text-violet-700">{__('AI agent', 'digispot-ai')}</span>}
                        </p>
                        <p className="truncate text-2xs text-gray-500">{p.email}</p>
                      </div>
                    </div>
                  </td>
                  <td className="px-3 py-2.5">
                    {p.can_promote ? (
                      <AppSelect
                        size="sm"
                        className="w-auto min-w-[9rem]"
                        value={p.role}
                        disabled={busy !== null}
                        onChange={(v) => change(p.id, p.name, v)}
                        aria-label={sprintf(__('Role for %s', 'digispot-ai'), p.name)}
                        options={[
                          ...(!data.roles.some((r) => r.slug === p.role) ? [{ value: p.role, label: p.role_name }] : []),
                          ...data.roles.map((r) => ({ value: r.slug, label: r.name })),
                        ]}
                      />
                    ) : (
                      <span className="text-sm text-gray-700" title={p.is_self ? __('Another administrator can change your role.', 'digispot-ai') : undefined}>{p.role_name}</span>
                    )}
                    {busy === p.id && <Loader2 className="ml-2 inline h-3.5 w-3.5 animate-spin text-gray-400" />}
                  </td>
                  <td className="px-3 py-2.5">
                    <span className={`rounded-full px-2 py-0.5 text-2xs font-medium ${LEVEL_STYLE[p.level]}`}>{LEVEL_LABEL[p.level]}</span>
                  </td>
                  <td className="px-3 py-2.5">
                    <div className="flex justify-end gap-1">
                      {p.edit_url && (
                        <a href={p.edit_url} className="rounded p-1.5 text-gray-500 hover:bg-gray-100 hover:text-gray-800" title={__('Edit profile in WordPress', 'digispot-ai')} aria-label={sprintf(__('Edit %s', 'digispot-ai'), p.name)}>
                          <Pencil size={14} />
                        </a>
                      )}
                      {p.remove_url && (
                        <a
                          href={p.remove_url}
                          className="rounded p-1.5 text-gray-500 hover:bg-red-50 hover:text-red-600"
                          title={p.remove_kind === 'remove' ? __('Remove from this site', 'digispot-ai') : __('Delete user (WordPress asks what to do with their posts)', 'digispot-ai')}
                          aria-label={sprintf(__('Remove %s', 'digispot-ai'), p.name)}
                        >
                          <Trash2 size={14} />
                        </a>
                      )}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {data && (
        <div className="flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 px-4 py-2.5 text-xs text-gray-500">
          <span>
            {sprintf(_n('%d person', '%d people', data.total, 'digispot-ai'), data.total)}
            {' · '}
            {__('To take away someone’s SEO access but keep their login, change their role to Subscriber.', 'digispot-ai')}
          </span>
          <span className="flex items-center gap-2">
            {pages > 1 && (
              <>
                <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => setPage(page - 1)}>{__('Previous', 'digispot-ai')}</Button>
                <span>{sprintf(__('Page %1$d of %2$d', 'digispot-ai'), page, pages)}</span>
                <Button size="sm" variant="outline" disabled={page >= pages} onClick={() => setPage(page + 1)}>{__('Next', 'digispot-ai')}</Button>
              </>
            )}
            <a className="inline-flex items-center gap-1 font-medium text-brand-600 hover:underline" href={data.users_url}>
              {__('All users', 'digispot-ai')} <ExternalLink size={11} />
            </a>
          </span>
        </div>
      )}
    </div>
  );
};

export default TeamPeople;
