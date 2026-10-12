import React, { useEffect, useState } from 'react';
import { Loader2, AlertCircle } from 'lucide-react';
import { Switch } from '../ui/switch';
import AppNotice from '../ui/app-notice';
import { Skeleton } from '../ui/skeleton';
import { fetchPacks, togglePack, type AuditPack } from '../../api/auditPacksApi';
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

/**
 * "Audit packs" section on Settings -> Modules — one row per pack the audit
 * can score, right below the module list (same screen users already know,
 * not a new Settings tab). Packs with no checkers are hidden rather than
 * shown as a dead toggle.
 */
export const PackToggles: React.FC = () => {
  const [packs, setPacks] = useState<AuditPack[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState<Record<string, boolean>>({});
  const [note, setNote] = useState<string | null>(null);

  const load = async () => {
    setLoading(true);
    setError(null);
    try {
      setPacks(await fetchPacks());
    } catch (e: any) {
      setError(e?.message || __('Could not load audit packs.', 'digispot-ai'));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    load();
  }, []);

  const handleToggle = async (pack: AuditPack, enabled: boolean) => {
    setPending((p) => ({ ...p, [pack.id]: true }));
    setPacks((prev) => prev.map((p) => (p.id === pack.id ? { ...p, enabled } : p)));
    try {
      const updated = await togglePack(pack.id, enabled);
      setPacks((prev) => prev.map((p) => (p.id === pack.id ? updated : p)));
      setNote(updated.note ?? null);
    } catch (e: any) {
      // Roll back on failure.
      setPacks((prev) => prev.map((p) => (p.id === pack.id ? { ...p, enabled: !enabled } : p)));
      setError(e?.message || __('Could not update that pack.', 'digispot-ai'));
    } finally {
      setPending((p) => ({ ...p, [pack.id]: false }));
    }
  };

  const visible = packs.filter((p) => p.available);

  return (
    <section>
      <h2 className="mb-2 text-2xs font-semibold uppercase tracking-wider text-gray-400">{__('Audit packs', 'digispot-ai')}</h2>
      <p className="mb-2.5 max-w-4xl text-xs leading-relaxed text-gray-500">
        {__('Each pack is a group of checks that feeds your SEO scores. Leaving everything on is the safe choice. Turning a pack off only skips its checks in audits and scores (they update as pages are re-checked); nothing on your site changes.', 'digispot-ai')}
      </p>

      {note && (
        <div className="mb-2.5">
          <AppNotice variant="info" message={note} onDismiss={() => setNote(null)} />
        </div>
      )}
      {error && (
        <div className="mb-2.5">
          <AppNotice variant="error" title={__('Could not update audit packs', 'digispot-ai')} message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: load }} />
        </div>
      )}

      {loading && (
        <div className="grid gap-2 min-[1440px]:grid-cols-2 min-[1440px]:gap-4">
          {[0, 1].map((i) => (
            <Skeleton key={i} className="h-48 rounded-card" />
          ))}
        </div>
      )}

      {!loading && !error && visible.length === 0 && (
        <p className="py-4 text-xs text-gray-500">{__('No audit packs available.', 'digispot-ai')}</p>
      )}

      {/* Same row style as the module list; two balanced columns from 1440px. */}
      {!loading && visible.length > 0 && (
        <div className="grid items-start gap-2 min-[1440px]:grid-cols-2 min-[1440px]:gap-4">
          {[visible.slice(0, Math.ceil(visible.length / 2)), visible.slice(Math.ceil(visible.length / 2))].map((col, i) => (
            <ul
              key={i}
              className="divide-y divide-gray-100 overflow-hidden rounded-card border border-gray-200 bg-white shadow-card"
            >
              {col.map((pack) => {
                const blocked = !pack.module_enabled;
                const isPending = !!pending[pack.id];
                return (
                  <li key={pack.id} className="flex items-center gap-3 px-3.5 py-2.5 transition-colors hover:bg-gray-50/60">
                    <div className="min-w-0 flex-1">
                      <div className="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                        <h3 className={`text-sm font-medium ${pack.enabled ? 'text-gray-900' : 'text-gray-600'}`}>{pack.label}</h3>
                        <span className="text-2xs tabular-nums text-gray-400">
                          {pack.site_checks > 0 && pack.page_checks > 0
                            ? sprintf(
                                _x('%1$s page checks · %2$s site-wide', '%1$s: page checks, %2$s: site-wide checks', 'digispot-ai'),
                                pack.page_checks,
                                pack.site_checks,
                              )
                            : pack.site_checks > 0
                              ? sprintf(_nx('%s site-wide check', '%s site-wide checks', pack.site_checks, '%s: site-wide checks', 'digispot-ai'), pack.site_checks)
                              : sprintf(_nx('%s check', '%s checks', pack.page_checks, '%s: page checks', 'digispot-ai'), pack.page_checks)}
                        </span>
                        {!pack.can_disable && (
                          <span className="rounded bg-gray-100 px-1.5 py-px text-2xs font-medium text-gray-500">{__('Always on', 'digispot-ai')}</span>
                        )}
                        {blocked && (
                          <span className="inline-flex items-center gap-1 rounded bg-amber-50 px-1.5 py-px text-2xs font-medium text-amber-700">
                            <AlertCircle size={10} /> {__('Needs the Local SEO module', 'digispot-ai')}
                          </span>
                        )}
                      </div>
                      <p className="line-clamp-3 text-xs leading-snug text-gray-500" title={pack.description}>
                        {pack.description}
                      </p>
                    </div>
                    <div className="flex shrink-0 items-center gap-1.5">
                      {isPending && <Loader2 size={13} className="animate-spin text-gray-400" />}
                      <Switch
                        checked={pack.enabled}
                        disabled={!pack.can_disable || blocked || isPending}
                        onCheckedChange={(v) => handleToggle(pack, v)}
                        className={pack.enabled ? 'bg-brand-500' : ''}
                        aria-label={sprintf(_x('%s audit pack', '%s: label', 'digispot-ai'), pack.label)}
                      />
                    </div>
                  </li>
                );
              })}
            </ul>
          ))}
        </div>
      )}
    </section>
  );
};

export default PackToggles;
