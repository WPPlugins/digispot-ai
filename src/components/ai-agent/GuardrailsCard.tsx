import { useEffect, useMemo, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { ChevronRight, Eye, PenLine, ShieldCheck } from 'lucide-react';
import { Card, CardContent } from '../ui/card';
import { Switch } from '../ui/switch';
import AppNotice from '../ui/app-notice';
import { InfoTooltip } from '../ui/info-tooltip';
import { Skeleton } from '../ui/skeleton';
import { toUserApiMessage } from '../../api/apiErrors';
import { AppSelect } from '../ui/app-select';
import { getMcpGuard, updateMcpGuard, type McpAppLevel, type McpGuard, type McpGuardSettings } from '../../api/mcpApi';
import { appLevelOptions } from './AgentActivity';

type Patch = Partial<Omit<McpGuardSettings, 'paused' | 'held' | 'levels'>>;

/** One setting: a short hint under the title; anything longer goes in the hover tip. */
function Row({ title, hint, tip, children }: { title: string; hint?: React.ReactNode; tip?: string; children: React.ReactNode }) {
  return (
    <div className="flex items-start justify-between gap-3 py-2.5">
      <div className="min-w-0">
        <div className="flex items-center gap-1.5 text-sm text-gray-900">
          {title}
          {tip && <InfoTooltip content={tip} />}
        </div>
        {hint && <div className="text-xs text-gray-500">{hint}</div>}
      </div>
      <div className="shrink-0">{children}</div>
    </div>
  );
}

/** Number field that saves on blur (0 = no limit). */
function LimitInput({ value, label, onSave }: { value: number; label: string; onSave: (n: number) => void }) {
  const [draft, setDraft] = useState(String(value));
  useEffect(() => setDraft(String(value)), [value]);
  return (
    <input
      type="number"
      min={0}
      max={10000}
      value={draft}
      aria-label={label}
      onChange={(e) => setDraft(e.target.value)}
      onBlur={() => {
        const n = Math.max(0, Math.min(10000, parseInt(draft, 10) || 0));
        if (n !== value) onSave(n);
        else setDraft(String(value));
      }}
      className="w-20 rounded border border-gray-300 px-2 py-1 text-right text-sm focus:border-brand-400 focus:outline-none"
    />
  );
}

/**
 * Guardrails for AI agent changes: approval mode, write limits, protected
 * content, email alerts and the allow/deny list of every tool on the site.
 */
export function GuardrailsCard({ environment, onSaved }: { environment: string; onSaved?: () => void }) {
  const [guard, setGuard] = useState<McpGuard | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [ids, setIds] = useState('');
  const [email, setEmail] = useState('');
  const [proxies, setProxies] = useState('');

  useEffect(() => {
    getMcpGuard()
      .then((g) => {
        setGuard(g);
        setIds(g.settings.protected_ids.join(', '));
        setEmail(g.settings.alerts.email);
        setProxies(g.settings.trusted_proxies.join('\n'));
      })
      .catch((e: unknown) => setError(toUserApiMessage(e)));
  }, []);

  const save = async (patch: Patch) => {
    setError(null);
    try {
      const g = await updateMcpGuard(patch);
      setGuard(g);
      // The server drops invalid entries; show what it kept.
      if ('trusted_proxies' in patch) setProxies(g.settings.trusted_proxies.join('\n'));
      onSaved?.();
    } catch (e) {
      setError(toUserApiMessage(e));
    }
  };

  const bySource = useMemo(() => {
    const map = new Map<string, McpGuard['abilities']>();
    for (const a of guard?.abilities ?? []) map.set(a.source, [...(map.get(a.source) ?? []), a]);
    return [...map.entries()];
  }, [guard]);

  if (!guard) {
    return (
      <Card>
        <CardContent className="p-4">{error ? <AppNotice variant="error" message={error} /> : <Skeleton className="h-40 w-full" />}</CardContent>
      </Card>
    );
  }

  const s = guard.settings;
  const allowed = guard.abilities.filter((a) => !a.denied).length;
  const toggleDeny = (name: string, deny: boolean) => save({ deny: deny ? [...s.deny, name] : s.deny.filter((n) => n !== name) });

  return (
    <Card>
      <CardContent className="p-4 text-sm">
        <h2 className="mb-1 flex items-center gap-1.5 text-base font-semibold text-gray-900">
          <ShieldCheck size={14} />
          {__('Guardrails', 'digispot-ai')}
        </h2>
        <p className="text-xs text-gray-500">
          {__('Every agent change is logged with before and after and can be undone. These rules decide what an agent may change at all.', 'digispot-ai')}
        </p>
        {error && <AppNotice className="mt-2" variant="error" message={error} onDismiss={() => setError(null)} />}

        <div className="mt-2 divide-y divide-gray-100">
          <Row
            title={__('New connections may', 'digispot-ai')}
            tip={__('Each connection has its own level, changed any time under Activity → Connections. This is the level an application password starts with, and the choice preselected when an app signs in or you create an API token.', 'digispot-ai')}
            hint={
              s.default_level === 'write' && environment === 'production'
                ? <span className="text-amber-700">{__('On a live site, Suggest changes is the safer start.', 'digispot-ai')}</span>
                : __('The level a new app, token or application password starts with.', 'digispot-ai')
            }
          >
            <div className="w-44">
              <AppSelect
                size="sm"
                aria-label={__('New connections may', 'digispot-ai')}
                value={s.default_level}
                onChange={(v) => save({ default_level: v as McpAppLevel })}
                contentClassName="w-80"
                options={appLevelOptions()}
              />
            </div>
          </Row>

          <Row title={__('Change limits per agent', 'digispot-ai')} hint={__('Per hour and per day, counted per agent. 0 = no limit.', 'digispot-ai')}>
            <div className="flex items-center gap-2 text-xs text-gray-600">
              <LimitInput value={s.hourly_limit} label={__('Changes per hour', 'digispot-ai')} onSave={(n) => save({ hourly_limit: n })} />
              <span>{__('/ hour', 'digispot-ai')}</span>
              <LimitInput value={s.daily_limit} label={__('Changes per day', 'digispot-ai')} onSave={(n) => save({ daily_limit: n })} />
              <span>{__('/ day', 'digispot-ai')}</span>
            </div>
          </Row>

          <Row
            title={__('Keyword lookups per agent', 'digispot-ai')}
            tip={__('Lookups use the free allowance you share with your team; cached results are always free.', 'digispot-ai')}
            hint={__('Keyword demand and Web Vitals lookups per day. 0 = no limit.', 'digispot-ai')}
          >
            <div className="flex items-center gap-2 text-xs text-gray-600">
              <LimitInput value={s.lookup_limit} label={__('Lookups per day', 'digispot-ai')} onSave={(n) => save({ lookup_limit: n })} />
              <span>{__('/ day', 'digispot-ai')}</span>
            </div>
          </Row>

          <Row
            title={__('Protect key pages', 'digispot-ai')}
            hint={
              guard.core_pages.length
                ? sprintf(
                    /* translators: %s: comma-separated page titles */
                    __('Agents cannot change: %s.', 'digispot-ai'),
                    guard.core_pages.map((p) => p.title || `#${p.id}`).join(', '),
                  )
                : __('Your front page and privacy policy page, once set.', 'digispot-ai')
            }
          >
            <Switch checked={s.protect_core} onCheckedChange={(v) => save({ protect_core: v })} aria-label={__('Protect key pages', 'digispot-ai')} />
          </Row>

          <div className="py-2.5">
            <div className="text-sm text-gray-900">{__('Other protected content', 'digispot-ai')}</div>
            <div className="mt-1 flex flex-wrap gap-x-3 gap-y-1">
              {guard.post_types.map((t) => (
                <label key={t.name} className="inline-flex items-center gap-1.5 text-xs text-gray-700">
                  <input
                    type="checkbox"
                    checked={s.protected_types.includes(t.name)}
                    onChange={(e) =>
                      save({ protected_types: e.target.checked ? [...s.protected_types, t.name] : s.protected_types.filter((n) => n !== t.name) })
                    }
                  />
                  {/* translators: %s: post type name, e.g. Pages */ sprintf(__('All %s', 'digispot-ai'), t.label)}
                </label>
              ))}
            </div>
            <label className="mt-2 block text-xs text-gray-600">
              {__('Post IDs, comma-separated', 'digispot-ai')}
              <input
                type="text"
                value={ids}
                onChange={(e) => setIds(e.target.value)}
                onBlur={() => {
                  const list = ids.split(/[\s,]+/).map((v) => parseInt(v, 10)).filter((n) => n > 0);
                  if (list.join(',') !== s.protected_ids.join(',')) save({ protected_ids: list });
                }}
                placeholder="12, 48"
                className="mt-0.5 block w-full rounded border border-gray-300 px-2 py-1 text-sm focus:border-brand-400 focus:outline-none"
              />
            </label>
          </div>

          <Row
            title={__('Email alerts', 'digispot-ai')}
            tip={__('At most one email per agent per hour for each kind of alert.', 'digispot-ai')}
            hint={__('New agent, new network, blocked call, limit reached, or a change waiting for you.', 'digispot-ai')}
          >
            <Switch checked={s.alerts.enabled} onCheckedChange={(v) => save({ alerts: { ...s.alerts, enabled: v } })} aria-label={__('Email alerts', 'digispot-ai')} />
          </Row>
          <Row
            title={__('Hold agents on a new network', 'digispot-ai')}
            tip={__('A credential calling from a network it never used before is paused before the call runs; resume it under Activity → Connections. Its first connection is never held, and signed-in administrators are not held.', 'digispot-ai')}
            hint={__('Pause an agent that calls from an unknown network until you resume it.', 'digispot-ai')}
          >
            <Switch checked={s.hold_new_network} onCheckedChange={(v) => save({ hold_new_network: v })} aria-label={__('Hold agents on a new network', 'digispot-ai')} />
          </Row>
          {s.alerts.enabled && (
            <label className="block pb-2.5 text-xs text-gray-600">
              {__('Send to', 'digispot-ai')}
              <input
                type="email"
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                onBlur={() => email !== s.alerts.email && save({ alerts: { ...s.alerts, email } })}
                placeholder={guard.admin_email}
                className="mt-0.5 block w-full rounded border border-gray-300 px-2 py-1 text-sm focus:border-brand-400 focus:outline-none"
              />
            </label>
          )}
        </div>

        <h3 className="mt-3 text-sm font-semibold text-gray-900">{__('Privacy & network', 'digispot-ai')}</h3>
        <div className="divide-y divide-gray-100">
          <Row
            title={__('Hide the last part of IP addresses', 'digispot-ai')}
            tip={__('Helps with privacy laws such as the GDPR.', 'digispot-ai')}
            hint={__('The log and CSV keep 203.0.113.45 as 203.0.113.0.', 'digispot-ai')}
          >
            <Switch checked={s.mask_ip} onCheckedChange={(v) => save({ mask_ip: v })} aria-label={__('Hide the last part of IP addresses', 'digispot-ai')} />
          </Row>
          <Row
            title={__('Site is behind Cloudflare', 'digispot-ai')}
            tip={__('Only for requests that really come from a Cloudflare edge; anyone else sending that header is ignored.', 'digispot-ai')}
            hint={__('Log the visitor IP Cloudflare passes on.', 'digispot-ai')}
          >
            <Switch checked={s.cloudflare} onCheckedChange={(v) => save({ cloudflare: v })} aria-label={__('Site is behind Cloudflare', 'digispot-ai')} />
          </Row>
          <label className="block py-2.5 text-xs text-gray-600">
            <span className="flex items-center gap-1.5 text-sm text-gray-900">
              {__('Trusted proxies', 'digispot-ai')}
              <InfoTooltip content={__('Only a listed proxy’s forwarded IP is used; everyone else’s is ignored, so agents cannot fake theirs.', 'digispot-ai')} />
            </span>
            {__('Load balancer or proxy IPs or ranges, one per line.', 'digispot-ai')}
            <textarea
              rows={3}
              value={proxies}
              onChange={(e) => setProxies(e.target.value)}
              onBlur={() => {
                const list = proxies.split(/[\s,]+/).map((v) => v.trim()).filter(Boolean);
                if (list.join('\n') !== s.trusted_proxies.join('\n')) save({ trusted_proxies: list });
              }}
              placeholder={'10.0.0.0/8\n192.0.2.10'}
              className="mt-1 block w-full rounded border border-gray-300 px-2 py-1 font-mono text-xs focus:border-brand-400 focus:outline-none"
            />
          </label>
        </div>

        <details className="group mt-1 rounded-md border border-gray-200">
          <summary className="flex cursor-pointer list-none items-center gap-1 px-2.5 py-2 text-xs text-gray-700 hover:bg-gray-50">
            <ChevronRight size={12} className="transition-transform group-open:rotate-90" />
            {sprintf(
              /* translators: 1: allowed tools, 2: all tools */
              _n('Tools agents may use: %1$d of %2$d', 'Tools agents may use: %1$d of %2$d', guard.abilities.length, 'digispot-ai'),
              allowed,
              guard.abilities.length,
            )}
          </summary>
          <p className="px-2.5 pb-1 text-xs text-gray-500">
            {__('Every tool registered on this site, from any plugin. Untick one to block it for all agents.', 'digispot-ai')}
          </p>
          <div className="max-h-72 overflow-auto">
            {bySource.map(([source, list]) => (
              <section key={source} className="border-t border-gray-100">
                <h3 className="bg-gray-50 px-2.5 py-1 text-3xs font-medium text-gray-600">{source}</h3>
                <ul className="divide-y divide-gray-100">
                  {list.map((a) => (
                    <li key={a.name} className="flex items-center gap-2 px-2.5 py-1.5">
                      <input
                        type="checkbox"
                        checked={!a.denied}
                        disabled={!a.deniable}
                        onChange={(e) => toggleDeny(a.name, !e.target.checked)}
                        /* translators: %s: tool name */
                        aria-label={sprintf(__('Allow %s', 'digispot-ai'), a.label)}
                      />
                      {a.readonly ? (
                        <Eye size={12} className="shrink-0 text-gray-400" aria-label={__('Read-only', 'digispot-ai')} />
                      ) : (
                        <PenLine size={12} className="shrink-0 text-amber-500" aria-label={__('Can make changes', 'digispot-ai')} />
                      )}
                      <span className="min-w-0 flex-1 truncate text-xs text-gray-900" title={a.name}>
                        {a.label}
                      </span>
                      <code className="hidden truncate font-mono text-3xs text-gray-500 sm:block">{a.name}</code>
                    </li>
                  ))}
                </ul>
              </section>
            ))}
          </div>
        </details>
      </CardContent>
    </Card>
  );
}
