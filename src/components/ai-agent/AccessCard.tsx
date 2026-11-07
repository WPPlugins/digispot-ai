import { useEffect, useMemo, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Power, ShieldCheck, ShieldOff } from 'lucide-react';
import { Card, CardContent } from '../ui/card';
import { Button } from '../ui/button';
import { InfoTooltip } from '../ui/info-tooltip';
import type { McpAccess, McpAccessChange } from '../../api/mcpApi';

function hoursLabel(h: number) {
  if (h === 0) return __('Until I turn it off', 'digispot-ai');
  if (h >= 24 && h % 24 === 0) {
    const d = h / 24;
    /* translators: %d: number of days */
    return sprintf(_n('%d day', '%d days', d, 'digispot-ai'), d);
  }
  /* translators: %d: number of hours */
  return sprintf(_n('%d hour', '%d hours', h, 'digispot-ai'), h);
}

function remainingLabel(ms: number) {
  const mins = Math.max(1, Math.ceil(ms / 60000));
  /* translators: %d: number of minutes */
  if (mins < 60) return sprintf(_n('%d minute', '%d minutes', mins, 'digispot-ai'), mins);
  const h = Math.floor(mins / 60);
  if (h < 48) /* translators: 1: hours, 2: minutes */
  return sprintf(__('%1$d h %2$d min', 'digispot-ai'), h, mins % 60);
  const d = Math.floor(h / 24);
  /* translators: 1: days, 2: hours */
  return sprintf(__('%1$d days %2$d h', 'digispot-ai'), d, h % 24);
}

/**
 * The access switch. Off by default; on for a chosen window, then it switches
 * itself off (checked server-side on every call, so it holds even with this
 * page closed), or on until an administrator turns it off.
 */
export function AccessCard({
  access,
  onChange,
  onExpired,
}: {
  access: McpAccess;
  onChange: (change: McpAccessChange) => Promise<void>;
  onExpired: () => void;
}) {
  const [busy, setBusy] = useState(false);
  const [now, setNow] = useState(() => Date.now());
  // Deadline on this browser's clock, from the seconds the server says are left
  // (the browser clock may be off; the server's decides).
  const until = useMemo(
    () =>
      access.on && typeof access.remaining === 'number'
        ? Date.now() + access.remaining * 1000
        : access.until
          ? new Date(access.until).getTime()
          : 0,
    [access],
  );
  const forever = access.on && !!access.forever;
  const on = forever || (access.on && until > now);

  useEffect(() => {
    if (!access.on || forever) return;
    const t = window.setInterval(() => setNow(Date.now()), 30000);
    return () => window.clearInterval(t);
  }, [access.on, forever]);

  useEffect(() => {
    if (access.on && !forever && until && until <= now) onExpired();
  }, [access.on, forever, until, now, onExpired]);

  const run = async (change: McpAccessChange) => {
    setBusy(true);
    try {
      await onChange(change);
      setNow(Date.now());
    } finally {
      setBusy(false);
    }
  };

  return (
    <Card className={on ? 'border-green-300' : ''}>
      <CardContent className="space-y-3 p-4">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="flex min-w-0 items-start gap-3">
            <span className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-full ${on ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500'}`}>
              {on ? <ShieldCheck size={18} /> : <ShieldOff size={18} />}
            </span>
            <div className="min-w-0">
              <div className="font-semibold text-gray-900">
                {on ? __('AI agent access is on', 'digispot-ai') : __('AI agent access is off', 'digispot-ai')}
              </div>
              <p className="text-xs text-gray-600">
                {forever
                  ? sprintf(
                      /* translators: %s: user name */
                      __('On until you turn it off. Turned on by %s. Your guardrails and the activity log still apply to every call.', 'digispot-ai'),
                      access.turned_on_by || __('an administrator', 'digispot-ai'),
                    )
                  : on
                    ? sprintf(
                        /* translators: 1: time left, 2: clock time, 3: user name */
                        __('Switches itself off in %1$s (at %2$s). Turned on by %3$s.', 'digispot-ai'),
                        remainingLabel(until - now),
                        new Date(until).toLocaleString([], { weekday: 'short', hour: '2-digit', minute: '2-digit' }),
                        access.turned_on_by || __('an administrator', 'digispot-ai'),
                      )
                    : __('Agents cannot read anything until you allow access: for a set time, or until you turn it off (for scheduled agents and connected apps).', 'digispot-ai')}
              </p>
            </div>
          </div>
          {on && (
            <Button variant="outline" size="sm" onClick={() => run({ action: 'off' })} disabled={busy} className="border-red-300 text-red-700 hover:bg-red-50">
              <Power />
              {__('Turn off now', 'digispot-ai')}
            </Button>
          )}
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <span className="text-xs text-gray-500">{on ? __('Keep on for:', 'digispot-ai') : __('Allow for:', 'digispot-ai')}</span>
          {access.hours.map((h) => (
            <Button key={h} variant={on ? 'outline' : 'default'} size="sm" disabled={busy} onClick={() => run({ action: 'on', hours: h })}>
              {hoursLabel(h)}
            </Button>
          ))}
        </div>

        <label className="flex items-center gap-2 text-xs text-gray-600">
          <input
            type="checkbox"
            checked={access.scope === 'all'}
            disabled={busy}
            onChange={(e) => run({ scope: e.target.checked ? 'all' : 'digispot' })}
          />
          <span>{__('While off, also block other plugins’ MCP tools (recommended)', 'digispot-ai')}</span>
          <InfoTooltip content={__('Digispot tools are always blocked while access is off. Untick only if another plugin’s MCP tools must keep working during that time.', 'digispot-ai')} />
        </label>
      </CardContent>
    </Card>
  );
}
