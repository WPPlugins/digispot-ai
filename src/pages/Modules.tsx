import React, { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import * as Icons from 'lucide-react';
import { Blocks, AlertCircle, Loader2, ChevronRight, ShieldCheck, Settings2 } from 'lucide-react';
import { fetchModules, toggleModule, type ModuleInfo } from '../api/modulesApi';
import { Switch } from '../components/ui/switch';
import { PageHeader } from '../components/ui/page-header';
import { SearchInput } from '../components/ui/search-input';
import AppNotice from '../components/ui/app-notice';
import PackToggles from '../components/audit/PackToggles';
import AlertsSettings from '../components/audit/AlertsSettings';
import ReportEmailSettings from '../components/audit/ReportEmailSettings';
import { AccessBadge, AccessStrip } from '../components/ui/access-badge';
import { useAccess } from '../hooks/useAccess';
import { __, _x, sprintf } from '@wordpress/i18n';
import { interpolate, valueLabel } from '../lib/i18n';

/** Resolve a lucide icon by its kebab-case name (e.g. 'map-pin' → MapPin). */
function lucide(name: string = 'bot'): React.ComponentType<{ size?: number; className?: string }> {
  if (!name) name = 'bot';
  const pascal = name
    .split('-')
    .map((p) => p.charAt(0).toUpperCase() + p.slice(1))
    .join('');
  return (Icons as any)[pascal] ?? Icons.Bot;
}

// Small groups first, the large Technical group last, so the two columns on wide screens balance.
const CATEGORY_ORDER = ['Analysis', 'Google', 'Content', 'Local', 'Other', 'Technical'];

/** Where each module is configured, so a row can jump straight to its screen. */
const SETTINGS_PATH: Record<string, string> = {
  seo_analysis: '/seo-audit',
  google_services: '/settings/connections',
  redirects: '/technical/redirects',
  sitemap: '/technical',
  robots: '/technical/robots',
  llms_txt: '/ai-seo/llms',
  crawl_log: '/crawl-log',
  crawl_cleanup: '/technical/crawl-cleanup',
  titles_meta: '/technical/titles-meta',
  auto_links: '/technical/auto-links',
  link_health: '/technical/broken-links',
  analytics_tag: '/settings/connections',
  local_seo: '/content/local-seo',
  ai_agents: '/ai-agent',
};

type Filter = 'all' | 'on' | 'off' | 'free' | 'account';

const Modules: React.FC = () => {
  const [modules, setModules] = useState<ModuleInfo[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [query, setQuery] = useState('');
  const [filter, setFilter] = useState<Filter>('all');
  const [pending, setPending] = useState<Record<string, boolean>>({});
  const [toast, setToast] = useState<{ type: 'error' | 'success'; msg: string } | null>(null);
  const { access } = useAccess();

  const load = async () => {
    setLoading(true);
    setError(null);
    try {
      setModules(await fetchModules());
    } catch (e: any) {
      setError(e.message || __('Failed to load modules', 'digispot-ai'));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    load();
  }, []);

  useEffect(() => {
    if (!toast) return;
    const t = setTimeout(() => setToast(null), 3500);
    return () => clearTimeout(t);
  }, [toast]);

  const byId = useMemo(() => Object.fromEntries(modules.map((m) => [m.id, m])), [modules]);

  const handleToggle = async (mod: ModuleInfo, next: boolean) => {
    // Optimistic update with rollback on error.
    const prev = modules;
    setModules((ms) => ms.map((m) => (m.id === mod.id ? { ...m, enabled: next } : m)));
    setPending((p) => ({ ...p, [mod.id]: true }));
    try {
      const res = await toggleModule(mod.id, next);
      setModules((ms) => ms.map((m) => (m.id === mod.id ? { ...m, enabled: res.enabled } : m)));
      setToast({ type: 'success', msg: `${mod.name} ${res.enabled ? 'enabled' : 'disabled'}.` });
    } catch (e: any) {
      setModules(prev); // rollback
      setToast({ type: 'error', msg: e.message || __('Could not update module.', 'digispot-ai') });
    } finally {
      setPending((p) => ({ ...p, [mod.id]: false }));
    }
  };

  // Always-on modules (Core) are not choices, so they leave the list and sit in the header.
  const toggleable = useMemo(() => modules.filter((m) => m.can_disable), [modules]);
  const hasGated = toggleable.some((m) => m.requires !== '');

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    return toggleable.filter((m) => {
      if (filter === 'on' && !m.enabled) return false;
      if (filter === 'off' && m.enabled) return false;
      if (filter === 'free' && m.requires !== '') return false;
      if (filter === 'account' && m.requires === '') return false;
      return !q || m.name.toLowerCase().includes(q) || m.description.toLowerCase().includes(q);
    });
  }, [toggleable, query, filter]);

  const grouped = useMemo(() => {
    const map: Record<string, ModuleInfo[]> = {};
    for (const m of filtered) (map[m.category] ??= []).push(m);
    return CATEGORY_ORDER.filter((c) => map[c]?.length).map((c) => [c, map[c]] as const);
  }, [filtered]);

  const activeCount = toggleable.filter((m) => m.enabled).length;
  const filters: { id: Filter; label: string; count: number }[] = [
    { id: 'all', label: __('All', 'digispot-ai'), count: toggleable.length },
    { id: 'on', label: __('On', 'digispot-ai'), count: activeCount },
    { id: 'off', label: __('Off', 'digispot-ai'), count: toggleable.length - activeCount },
    ...(hasGated
      ? [
          { id: 'free' as Filter, label: __('Free', 'digispot-ai'), count: toggleable.filter((m) => m.requires === '').length },
          { id: 'account' as Filter, label: __('With account', 'digispot-ai'), count: toggleable.filter((m) => m.requires !== '').length },
        ]
      : []),
  ];

  return (
    // Capped so rows stay scannable on 21"+ screens; two columns from 1440px (13" MacBook width and up).
    <div className="max-w-[100rem] space-y-4">
      <PageHeader
        title={__('Modules', 'digispot-ai')}
        description={__('Each module is one feature. Most start on; Crawl Log and llms.txt start off. Switch off what you don\'t use; its settings and data are kept for when you turn it back on.', 'digispot-ai')}
        icon={<Blocks size={16} />}
        actions={
          !loading && !error ? (
            <span className="inline-flex items-center gap-3 text-xs text-gray-500 tabular-nums">
              <span className="hidden sm:inline-flex items-center gap-1" title={__('Admin app, REST API and SEO data are always active.', 'digispot-ai')}>
                <ShieldCheck size={13} className="text-emerald-500" /> {__('Core always on', 'digispot-ai')}
              </span>
              <span>
                {interpolate(sprintf(_x('<span>%1$s</span> of %2$s active', '%1$s: active count, %2$s: toggleable count', 'digispot-ai'), activeCount, toggleable.length), { span: (c) => <span className="font-semibold text-gray-900">{c}</span> })}
              </span>
            </span>
          ) : undefined
        }
      />

      <div className="flex flex-wrap items-center gap-2">
        <SearchInput
          containerClassName="w-full max-w-xs"
          value={query}
          onChange={setQuery}
          placeholder={__('Search modules…', 'digispot-ai')}
          className="rounded-md py-1.5 text-sm"
          clearable={false}
          aria-label={__('Search modules', 'digispot-ai')}
        />
        <div role="group" aria-label={__('Filter modules', 'digispot-ai')} className="inline-flex rounded-md border border-gray-200 bg-white p-0.5">
          {filters.map((f) => (
            <button
              key={f.id}
              type="button"
              onClick={() => setFilter(f.id)}
              aria-pressed={filter === f.id}
              className={`inline-flex items-center gap-1.5 rounded px-2.5 py-1 text-xs font-medium transition-colors ${filter === f.id ? 'bg-brand-50 text-brand-600' : 'text-gray-500 hover:text-gray-800'
                }`}
            >
              {f.label}
              <span className={`tabular-nums ${filter === f.id ? 'text-brand-400' : 'text-gray-400'}`}>{f.count}</span>
            </button>
          ))}
        </div>
      </div>

      {hasGated && <AccessStrip access={access} />}

      {toast && (
        <AppNotice
          variant={toast.type === 'error' ? 'error' : 'success'}
          message={toast.msg}
          onDismiss={() => setToast(null)}
        />
      )}

      {loading && (
        <div className="flex items-center gap-2 py-12 text-sm text-gray-500">
          <Loader2 size={16} className="animate-spin" /> {__('Loading modules…', 'digispot-ai')}
        </div>
      )}

      {error && !loading && (
        <AppNotice
          variant="error"
          title={__('Could not load modules', 'digispot-ai')}
          message={error}
          action={{ label: __('Retry', 'digispot-ai'), onClick: load }}
        />
      )}

      {!loading && !error && (
        // Category panels flow into two balanced columns on wide screens instead of leaving half the page empty.
        <div className="gap-4 min-[1440px]:columns-2">
          {grouped.map(([category, mods]) => {
            const onInGroup = toggleable.filter((m) => m.category === category && m.enabled).length;
            const totalInGroup = toggleable.filter((m) => m.category === category).length;
            return (
              <section key={category} className="mb-4 break-inside-avoid">
                <h2 className="mb-1.5 flex items-baseline gap-2 text-2xs font-semibold uppercase tracking-wider text-gray-400">
                  {valueLabel(category)}
                  <span className="font-normal normal-case tracking-normal tabular-nums">
                    {sprintf(_x('%1$s of %2$s on', '%1$s: on in group, %2$s: total in group', 'digispot-ai'), onInGroup, totalInGroup)}
                  </span>
                </h2>
                <ul className="divide-y divide-gray-100 overflow-hidden rounded-card border border-gray-200 bg-white shadow-card">
                  {mods.map((m) => (
                    <ModuleRow
                      key={m.id}
                      mod={m}
                      byId={byId}
                      pending={!!pending[m.id]}
                      onToggle={handleToggle}
                    />
                  ))}
                </ul>
              </section>
            );
          })}

          {grouped.length === 0 && (
            <p className="rounded-card border border-dashed border-gray-200 px-4 py-3 text-xs text-gray-500">
              {query ? <>{sprintf(_x('No modules match “%s”.', '%s: query', 'digispot-ai'), query)}</> : filter === 'off' ? __('Every module is on.', 'digispot-ai') : __('No modules in this view.', 'digispot-ai')}
            </p>
          )}
        </div>
      )}

      <div className="space-y-6 border-t border-gray-100 pt-5">
        <PackToggles />
        {/* A form reads best at form width, not stretched across a 21" screen. */}
        <div className="max-w-3xl space-y-6">
          <AlertsSettings />
          <ReportEmailSettings />
        </div>
      </div>
    </div>
  );
};

interface ModuleRowProps {
  mod: ModuleInfo;
  byId: Record<string, ModuleInfo>;
  pending: boolean;
  onToggle: (mod: ModuleInfo, next: boolean) => void;
}

const ModuleRow: React.FC<ModuleRowProps> = ({ mod: m, byId, pending, onToggle }) => {
  const Icon = lucide(m.icon);
  // Dependencies not yet enabled block enabling.
  const missingDeps = m.dependencies.filter((d) => byId[d]?.enabled === false);
  const blocked = !m.enabled && missingDeps.length > 0;
  const settingsPath = SETTINGS_PATH[m.id];
  const active = m.enabled && !m.locked;

  return (
    <li className="flex items-center gap-3 px-3.5 py-2.5 transition-colors hover:bg-gray-50/60">
      <span
        className={`flex h-7 w-7 shrink-0 items-center justify-center rounded-md ${active ? 'bg-brand-50 text-brand-500' : 'bg-gray-100 text-gray-400'
          }`}
      >
        <Icon size={15} />
      </span>

      <div className="min-w-0 flex-1">
        <div className="flex flex-wrap items-center gap-x-2 gap-y-0.5">
          <h3 className={`text-sm font-medium ${active ? 'text-gray-900' : 'text-gray-600'}`}>{m.name}</h3>
          <AccessBadge requires={m.requires} locked={m.locked} />
          {!m.enabled && !m.locked && !m.default_enabled && (
            <span className="rounded bg-gray-100 px-1.5 py-px text-2xs font-medium text-gray-500">{__('Off by default', 'digispot-ai')}</span>
          )}
          {blocked && (
            <span className="inline-flex items-center gap-1 rounded bg-amber-50 px-1.5 py-px text-2xs font-medium text-amber-700">
              <AlertCircle size={10} /> {sprintf(_x('Requires %s', '%s: names of required modules', 'digispot-ai'), missingDeps.map((d) => byId[d]?.name ?? d).join(', '))}
            </span>
          )}
        </div>
        <p className="line-clamp-2 text-xs leading-snug text-gray-500" title={m.description}>
          {m.description}
        </p>
      </div>

      {m.locked ? (
        <Link
          to="/settings/cloud"
          className="shrink-0 inline-flex items-center gap-0.5 text-xs font-medium text-brand-600 hover:text-brand-700"
        >
          {__('Connect', 'digispot-ai')} <ChevronRight size={13} />
        </Link>
      ) : (
        active &&
        settingsPath && (
          <Link
            to={settingsPath}
            title={sprintf(_x('Open %s settings', '%s: name', 'digispot-ai'), m.name)}
            aria-label={sprintf(_x('Open %s settings', '%s: name', 'digispot-ai'), m.name)}
            className="flex h-7 w-7 shrink-0 items-center justify-center rounded-md text-gray-400 transition-colors hover:bg-gray-100 hover:text-brand-600"
          >
            <Settings2 size={15} />
          </Link>
        )
      )}

      <div className="flex shrink-0 items-center gap-1.5">
        {pending && <Loader2 size={13} className="animate-spin text-gray-400" />}
        <Switch
          checked={active}
          disabled={m.locked || blocked || pending}
          onCheckedChange={(v) => onToggle(m, v)}
          className={active ? 'bg-brand-500' : ''}
          aria-label={sprintf(_x('%s module', '%s: name', 'digispot-ai'), m.name)}
        />
      </div>
    </li>
  );
};

export default Modules;
