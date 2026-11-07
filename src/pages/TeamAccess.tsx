import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Users, Loader2 } from 'lucide-react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Switch } from '../components/ui/switch';
import AppNotice from '../components/ui/app-notice';
import { PageHeader } from '../components/ui/page-header';
import TeamPeople from '../components/TeamPeople';
import { AgentAccountsTable } from '../components/ai-agent/AgentAccountsTable';
import { getTeamAccess, saveTeamAccess, type TeamAccess as TeamAccessData, type TeamRole } from '../api/rolesApi';

/**
 * Settings → Team access (administrators). Who on the team can do what, in
 * WordPress terms: a page's own SEO follows WordPress's edit rights; the two
 * Digispot permissions add the SEO workspace and the site-wide SEO settings.
 */
const LEVELS: Array<{ title: string; text: string }> = [
  {
    title: __("A page's SEO", 'digispot-ai'),
    text: __('Anyone who can edit a page can edit its SEO, score it and fix it with AI, in the editor and the Posts and Pages lists. Nothing to set up.', 'digispot-ai'),
  },
  {
    title: __('Use SEO tools', 'digispot-ai'),
    text: __('Opens the SEO workspace: Overview, SEO Audit (issues, content and AI fixes), Search & AI and Analytics, across the whole site.', 'digispot-ai'),
  },
  {
    title: __('Change Digispot settings', 'digispot-ai'),
    text: __('Also opens the site-wide SEO settings: redirects, sitemaps, robots.txt, llms.txt, titles and templates, schema, Local SEO and the Crawl Log.', 'digispot-ai'),
  },
  {
    title: __('Administrators only', 'digispot-ai'),
    text: __('Connections and keys, AI provider, modules, imports, team access and AI agents.', 'digispot-ai'),
  },
];

const TeamAccess: React.FC = () => {
  const [data, setData] = useState<TeamAccessData | null>(null);
  const [error, setError] = useState('');
  const [saving, setSaving] = useState('');

  const loadMatrix = () =>
    getTeamAccess()
      .then(setData)
      .catch((e) => setError(e instanceof Error ? e.message : __('Could not load team access.', 'digispot-ai')));

  useEffect(() => {
    loadMatrix();
  }, []);

  const save = async (key: string, change: Parameters<typeof saveTeamAccess>[0]) => {
    setSaving(key);
    setError('');
    try {
      setData(await saveTeamAccess(change));
    } catch (e) {
      setError(e instanceof Error ? e.message : __('The change could not be saved.', 'digispot-ai'));
    } finally {
      setSaving('');
    }
  };

  const roleRow = (role: TeamRole) => {
    const defaultWorkspace = !data?.restricted && role.edits_others;
    return (
      <tr key={role.slug} className="border-t border-gray-100">
        <td className="px-3 py-2.5">
          <p className="text-sm font-medium text-gray-900">{role.name}</p>
          <p className="text-2xs text-gray-500">{sprintf(_n('%d person', '%d people', role.users, 'digispot-ai'), role.users)}</p>
        </td>
        <td className="px-3 py-2.5 text-xs text-gray-600">
          {role.edits_others
            ? __('All pages and posts', 'digispot-ai')
            : role.edits_content
              ? __('Their own posts', 'digispot-ai')
              : __('None', 'digispot-ai')}
        </td>
        <td className="px-3 py-2.5">
          <div className="flex items-center gap-2">
            <Switch
              checked={role.manage_seo || defaultWorkspace || role.manage_settings}
              disabled={saving !== '' || defaultWorkspace || role.manage_settings}
              onCheckedChange={(on) => save(role.slug + ':seo', { roles: [{ slug: role.slug, manage_seo: on }] })}
              aria-label={sprintf(__('Use SEO tools: %s', 'digispot-ai'), role.name)}
            />
            {defaultWorkspace && !role.manage_seo && <span className="text-2xs text-gray-500">{__('Included', 'digispot-ai')}</span>}
          </div>
        </td>
        <td className="px-3 py-2.5">
          <Switch
            checked={role.manage_settings}
            disabled={saving !== ''}
            onCheckedChange={(on) => save(role.slug + ':settings', { roles: [{ slug: role.slug, manage_settings: on }] })}
            aria-label={sprintf(__('Change Digispot settings: %s', 'digispot-ai'), role.name)}
          />
        </td>
      </tr>
    );
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title={__('Team Access', 'digispot-ai')}
        description={__('Decide who on your team can do what. It builds on WordPress roles, so people keep the logins and roles they already have.', 'digispot-ai')}
        icon={<Users size={16} />}
      />

      {error && <AppNotice variant="error" message={error} />}

      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        {LEVELS.map((level) => (
          <div key={level.title} className="rounded-card border border-gray-200 bg-white p-4 shadow-card hover:shadow-md transition-shadow">
            <p className="text-sm font-bold text-gray-900">{level.title}</p>
            <p className="mt-1.5 text-xs text-gray-600 leading-relaxed">{level.text}</p>
          </div>
        ))}
      </div>

      {!data && !error && (
        <p className="flex items-center gap-2 text-sm text-gray-500">
          <Loader2 className="h-4 w-4 animate-spin" /> {__('Loading roles…', 'digispot-ai')}
        </p>
      )}

      {data && (
        <>
          <div className="bg-white border border-gray-200 rounded-card shadow-card p-4">
            <div className="flex items-start gap-3">
              <Switch
                checked={data.restricted}
                disabled={saving !== ''}
                onCheckedChange={(on) => save('restricted', { restricted: on })}
                aria-label={__('Only roles I choose use the SEO tools', 'digispot-ai')}
              />
              <div>
                <p className="text-sm font-medium text-gray-900">{__('Only roles I choose use the SEO tools', 'digispot-ai')}</p>
                <p className="text-xs text-gray-600">
                  {data.restricted
                    ? __('On: only administrators and the roles ticked below open the SEO workspace or edit SEO fields, even on pages they can edit.', 'digispot-ai')
                    : __('Off: editors (anyone who edits other people’s content) open the SEO workspace, and everyone who edits a page can edit its SEO. Right for most sites and small teams.', 'digispot-ai')}
                </p>
              </div>
            </div>
          </div>

          <div className="overflow-x-auto bg-white border border-gray-200 rounded-card shadow-card">
            <table className="w-full text-left">
              <thead className="bg-gray-50 text-2xs uppercase tracking-wide text-gray-500">
                <tr>
                  <th className="px-3 py-2">{__('Role', 'digispot-ai')}</th>
                  <th className="px-3 py-2">{__("Edits SEO of", 'digispot-ai')}</th>
                  <th className="px-3 py-2">{__('Use SEO tools', 'digispot-ai')}</th>
                  <th className="px-3 py-2">{__('Change Digispot settings', 'digispot-ai')}</th>
                </tr>
              </thead>
              <tbody>
                <tr className="border-t border-gray-100 bg-gray-50/50">
                  <td className="px-3 py-2.5">
                    <p className="text-sm font-medium text-gray-900">{__('Administrator', 'digispot-ai')}</p>
                    <p className="text-2xs text-gray-500">{sprintf(_n('%d person', '%d people', data.administrators, 'digispot-ai'), data.administrators)}</p>
                  </td>
                  <td className="px-3 py-2.5 text-xs text-gray-600">{__('All pages and posts', 'digispot-ai')}</td>
                  <td className="px-3 py-2.5 text-xs text-gray-600" colSpan={2}>{__('Everything, always', 'digispot-ai')}</td>
                </tr>
                {data.roles.map(roleRow)}
              </tbody>
            </table>
          </div>

          <TeamPeople onChanged={loadMatrix} />

          {window.digispotAiData?.aiAgents !== false && <AgentAccountsTable onChanged={loadMatrix} />}

          <div className="bg-white border border-gray-200 rounded-card shadow-card p-4 text-xs text-gray-600 space-y-2">
            <p>
              <strong className="text-gray-900">{__('SEO Manager role', 'digispot-ai')}</strong>{' '}
              {__('Made for an SEO specialist or agency: edits every page and post and their SEO, and changes Digispot settings, but cannot publish, delete, or manage plugins, users or WordPress settings. Pick it for a person in People above.', 'digispot-ai')}
            </p>
            <p>
              <strong className="text-gray-900">{__('AI agents', 'digispot-ai')}</strong>{' '}
              {__('Each AI app gets its own account: SEO auditor (page SEO through Digispot tools) or Full access (also site-wide tools). Either way it changes the site only through its agent tools, under your guardrails. Manage them in AI agent accounts above, or connect a new one on', 'digispot-ai')}{' '}
              <Link className="font-medium text-brand-600 hover:underline" to="/ai-agent">{__('AI Agent (MCP)', 'digispot-ai')}</Link>
            </p>
          </div>
        </>
      )}
    </div>
  );
};

export default TeamAccess;
