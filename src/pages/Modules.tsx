import React, { useEffect, useMemo, useState } from 'react';
import * as Icons from 'lucide-react';
import { Blocks, AlertCircle, Loader2 } from 'lucide-react';
import { fetchModules, toggleModule, type ModuleInfo } from '../api/modulesApi';
import { Switch } from '../components/ui/switch';
import { PageHeader } from '../components/ui/page-header';
import { SearchInput } from '../components/ui/search-input';
import AppNotice from '../components/ui/app-notice';

/** Resolve a lucide icon by its kebab-case name (e.g. 'map-pin' → MapPin). */
function lucide(name: string = 'bot'): React.ComponentType<{ size?: number; className?: string }> {
  if (!name) name = 'bot';
  const pascal = name
    .split('-')
    .map((p) => p.charAt(0).toUpperCase() + p.slice(1))
    .join('');
  return (Icons as any)[pascal] ?? Icons.Bot;
}

const CATEGORY_ORDER = ['Core', 'Analysis', 'Google', 'Content', 'Technical', 'Local', 'Other'];

const Modules: React.FC = () => {
  const [modules, setModules] = useState<ModuleInfo[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [query, setQuery] = useState('');
  const [pending, setPending] = useState<Record<string, boolean>>({});
  const [toast, setToast] = useState<{ type: 'error' | 'success'; msg: string } | null>(null);

  const load = async () => {
    setLoading(true);
    setError(null);
    try {
      setModules(await fetchModules());
    } catch (e: any) {
      setError(e.message || 'Failed to load modules');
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

  const enabledById = useMemo(
    () => Object.fromEntries(modules.map((m) => [m.id, m.enabled])),
    [modules]
  );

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
      setToast({ type: 'error', msg: e.message || 'Could not update module.' });
    } finally {
      setPending((p) => ({ ...p, [mod.id]: false }));
    }
  };

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    if (!q) return modules;
    return modules.filter(
      (m) => m.name.toLowerCase().includes(q) || m.description.toLowerCase().includes(q)
    );
  }, [modules, query]);

  const grouped = useMemo(() => {
    const map: Record<string, ModuleInfo[]> = {};
    for (const m of filtered) (map[m.category] ??= []).push(m);
    return CATEGORY_ORDER.filter((c) => map[c]?.length).map((c) => [c, map[c]] as const);
  }, [filtered]);

  const activeCount = modules.filter((m) => m.enabled).length;

  return (
    <div className="space-y-4 max-w-5xl">
      <PageHeader
        title="Modules"
        description="Turn Digispot features on or off. Disable what you don't need to keep the admin lean."
        icon={<Blocks size={16} />}
        actions={
          <span className="text-xs text-gray-500 tabular-nums">
            <span className="font-semibold text-gray-900">{activeCount}</span> of {modules.length} active
          </span>
        }
      />

      {/* Search */}
      <SearchInput
        containerClassName="mb-4 max-w-xs"
        value={query}
        onChange={setQuery}
        placeholder="Search modules…"
        className="rounded-md py-1.5 text-sm"
        clearable={false}
        aria-label="Search modules"
      />

      {toast && (
        <AppNotice
          variant={toast.type === 'error' ? 'error' : 'success'}
          message={toast.msg}
          onDismiss={() => setToast(null)}
        />
      )}

      {loading && (
        <div className="flex items-center gap-2 py-12 text-sm text-gray-500">
          <Loader2 size={16} className="animate-spin" /> Loading modules…
        </div>
      )}

      {error && !loading && (
        <AppNotice
          variant="error"
          title="Could not load modules"
          message={error}
          action={{ label: 'Retry', onClick: load }}
        />
      )}

      {!loading && !error && (
        <div className="space-y-6">
          {grouped.map(([category, mods]) => (
            <section key={category}>
              <h2 className="mb-2 text-2xs font-semibold uppercase tracking-wider text-gray-400">
                {category}
              </h2>
              <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-3">
                {mods.map((m) => {
                  const Icon = lucide(m.icon);
                  // Dependencies not yet enabled block enabling.
                  const missingDeps = m.dependencies.filter((d) => enabledById[d] === false);
                  const blocked = !m.enabled && missingDeps.length > 0;
                  const isPending = !!pending[m.id];

                  return (
                    <div
                      key={m.id}
                      className={`group relative flex flex-col rounded-card border bg-white p-3.5 shadow-card transition-shadow hover:shadow-card-hover ${m.enabled ? 'border-gray-200' : 'border-gray-200/80'
                        }`}
                    >
                      <div className="flex items-start justify-between gap-3">
                        <span
                          className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-md ${m.enabled ? 'bg-brand-50 text-brand-500' : 'bg-gray-100 text-gray-400'
                            }`}
                        >
                          <Icon size={16} />
                        </span>
                        <div className="flex items-center gap-1.5">
                          {isPending && <Loader2 size={13} className="animate-spin text-gray-400" />}
                          <Switch
                            checked={m.enabled}
                            disabled={!m.can_disable || blocked || isPending}
                            onCheckedChange={(v) => handleToggle(m, v)}
                            className={m.enabled ? 'bg-brand-500' : ''}
                          />
                        </div>
                      </div>

                      <h3 className="mt-2.5 text-sm font-semibold text-gray-900">{m.name}</h3>
                      <p className="mt-0.5 text-xs leading-snug text-gray-500">{m.description}</p>

                      {/* Footer meta */}
                      <div className="mt-2.5 flex flex-wrap items-center gap-1.5">
                        {!m.can_disable && (
                          <span className="rounded bg-gray-100 px-1.5 py-0.5 text-2xs font-medium text-gray-500">
                            Always on
                          </span>
                        )}
                        {m.can_disable && !m.enabled && m.id === 'llms_txt' && (
                          <span className="rounded bg-brand-50 px-1.5 py-0.5 text-2xs font-medium text-brand-600">
                            Off by default — enable to publish /llms.txt for AI crawlers
                          </span>
                        )}
                        {blocked && (
                          <span className="inline-flex items-center gap-1 rounded bg-amber-50 px-1.5 py-0.5 text-2xs font-medium text-amber-700">
                            <AlertCircle size={11} /> Requires: {missingDeps.join(', ')}
                          </span>
                        )}
                      </div>
                    </div>
                  );
                })}
              </div>
            </section>
          ))}

          {grouped.length === 0 && (
            <p className="py-12 text-center text-sm text-gray-500">No modules match “{query}”.</p>
          )}
        </div>
      )}
    </div>
  );
};

export default Modules;
