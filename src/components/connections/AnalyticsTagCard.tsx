import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { BarChart3 } from 'lucide-react';
import { __, _x, sprintf } from '@wordpress/i18n';
import { Card, CardContent } from '../ui/card';
import { Button } from '../ui/button';
import { ToggleSwitch } from '../ui/toggle-switch';
import AppNotice, { type AppNoticeData } from '../ui/app-notice';
import { toUserApiMessage } from '../../api/apiErrors';
import {
  detectAnalyticsTag,
  getAnalyticsTag,
  lookupMeasurementId,
  saveAnalyticsTag,
  type AnalyticsTagInput,
  type AnalyticsTagPayload,
} from '../../api/analyticsTagApi';

const inputClass =
  'w-full rounded-md border border-gray-300 bg-white px-2.5 py-1.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20';

const FORM_PLUGINS: Record<string, string> = {
  // eslint-disable-next-line digispot-i18n/no-untranslated -- product name
  cf7: 'Contact Form 7',
  wpforms: 'WPForms',
  elementor: 'Elementor',
};

/** Settings → Connections: install the Google Analytics tag with one switch. */
export default function AnalyticsTagCard() {
  const [data, setData] = useState<AnalyticsTagPayload | null>(null);
  const [idDraft, setIdDraft] = useState('');
  const [busy, setBusy] = useState('');
  const [notice, setNotice] = useState<AppNoticeData | null>(null);

  useEffect(() => {
    getAnalyticsTag()
      .then((d) => {
        setData(d);
        setIdDraft(d.settings.measurement_id);
      })
      .catch((e) => setNotice({ variant: 'error', message: toUserApiMessage(e) }));
  }, []);

  const save = async (input: AnalyticsTagInput, key = 'save') => {
    setBusy(key);
    const res = await saveAnalyticsTag(input);
    setBusy('');
    if (!res.ok) {
      setNotice({ variant: 'error', message: res.message || __('Could not save. Please try again.', 'digispot-ai') });
      return;
    }
    setData(res.data);
    setIdDraft(res.data.settings.measurement_id);
  };

  const findId = async () => {
    setBusy('lookup');
    const res = await lookupMeasurementId();
    setBusy('');
    if (!res.ok) {
      setNotice({ variant: 'warning', message: res.message });
      return;
    }
    setData(res.data);
    setIdDraft(res.data.settings.measurement_id);
  };

  const recheck = async () => {
    setBusy('detect');
    try {
      setData(await detectAnalyticsTag());
    } catch (e) {
      setNotice({ variant: 'error', message: toUserApiMessage(e) });
    } finally {
      setBusy('');
    }
  };

  if (!data) {
    return notice ? <AppNotice {...notice} onDismiss={() => setNotice(null)} /> : null;
  }
  const { settings, status } = data;
  const on = settings.enabled && status.module_enabled;

  return (
    <Card>
      <CardContent className="space-y-3 p-4">
        <div className="flex items-start gap-4">
          <div className="flex h-10 w-10 flex-none items-center justify-center rounded-lg bg-gray-50">
            <BarChart3 className="h-5 w-5 text-brand-600" />
          </div>
          <div className="min-w-0 flex-1">
            <h3 className="text-sm font-semibold text-gray-900">{__('Google Analytics tag', 'digispot-ai')}</h3>
            <p className="mt-0.5 text-xs text-gray-500">
              {__('Record visits with Google Analytics, plus phone and email clicks, form submissions and shop sales.', 'digispot-ai')}
            </p>
          </div>
          <ToggleSwitch
            id="analytics-tag-enabled"
            label={__('Install tracking tag', 'digispot-ai')}
            checked={on}
            disabled={busy === 'save'}
            onChange={(v) => save({ enabled: v })}
          />
        </div>

        {notice && <AppNotice {...notice} onDismiss={() => setNotice(null)} />}

        {on && <StatusLine data={data} busy={busy} onRecheck={recheck} />}

        {on && (
          <div className="space-y-3 border-t border-gray-100 pt-3">
            <div className="flex flex-wrap items-end gap-2">
              <label className="min-w-[12rem] flex-1 text-xs font-medium text-gray-700">
                {__('Measurement ID (starts with G-)', 'digispot-ai')}
                <input className={`${inputClass} mt-1 font-mono`} value={idDraft} placeholder={_x('G-XXXXXXXXXX', 'measurement ID example', 'digispot-ai')} onChange={(e) => setIdDraft(e.target.value.trim())} />
              </label>
              <Button size="sm" variant="outline" disabled={!!busy || idDraft === settings.measurement_id} onClick={() => save({ measurement_id: idDraft })}>
                {__('Save', 'digispot-ai')}
              </Button>
              {status.analytics_connected && (
                <Button size="sm" variant="ghost" disabled={!!busy} onClick={findId}>
                  {busy === 'lookup' ? __('Looking…', 'digispot-ai') : __('Find it for me', 'digispot-ai')}
                </Button>
              )}
            </div>
            {!status.analytics_connected && !settings.measurement_id && (
              <p className="text-xs text-gray-500">
                {__('Connect Google Analytics and the ID fills in by itself, or copy it from Google Analytics → Admin → Data streams.', 'digispot-ai')}{' '}
                <Link to="/performance" className="text-brand-600 hover:text-brand-700">{__('Connect Google', 'digispot-ai')}</Link>
              </p>
            )}

            <fieldset>
              <legend className="text-xs font-medium text-gray-700">{__("Don't track visits from", 'digispot-ai')}</legend>
              <div className="mt-1 flex flex-wrap gap-x-4 gap-y-1">
                {Object.entries(status.roles).map(([role, label]) => (
                  <label key={role} className="inline-flex items-center gap-1.5 text-xs text-gray-700">
                    <input
                      type="checkbox"
                      checked={settings.exclude_roles.includes(role)}
                      onChange={(e) =>
                        save({ exclude_roles: e.target.checked ? [...settings.exclude_roles, role] : settings.exclude_roles.filter((r) => r !== role) })
                      }
                    />
                    {label}
                  </label>
                ))}
              </div>
            </fieldset>

            <div>
              <ToggleSwitch id="analytics-tag-consent" label={__('Ask for consent in Europe', 'digispot-ai')} checked={settings.consent_mode} onChange={(v) => save({ consent_mode: v })} />
              <p className="mt-1 text-xs text-gray-500">
                {__('Visitors in the EU, the UK and Switzerland are measured without cookies until they accept in your cookie banner. Digispot does not show a banner itself.', 'digispot-ai')}
              </p>
            </div>

            <div className="space-y-1.5">
              <ToggleSwitch
                id="analytics-tag-contact"
                label={__('Phone and email clicks', 'digispot-ai')}
                checked={settings.events.contact_clicks}
                onChange={(v) => save({ events: { contact_clicks: v } })}
              />
              <ToggleSwitch id="analytics-tag-forms" label={__('Form submissions', 'digispot-ai')} checked={settings.events.forms} onChange={(v) => save({ events: { forms: v } })} />
              <p className="pl-1 text-xs text-gray-500">
                {status.forms.length
                  ? sprintf(_x('Works with %s on this site.', '%s: form plugin names', 'digispot-ai'), status.forms.map((f) => FORM_PLUGINS[f] || f).join(', '))
                  : __('Works with Contact Form 7, WPForms and Elementor forms. None of these is active on this site yet.', 'digispot-ai')}
              </p>
              {status.shop && (
                <ToggleSwitch id="analytics-tag-shop" label={__('Shop sales (product views, add to cart, checkout, purchase)', 'digispot-ai')} checked={settings.events.shop} onChange={(v) => save({ events: { shop: v } })} />
              )}
            </div>
          </div>
        )}
      </CardContent>
    </Card>
  );
}

function StatusLine({ data, busy, onRecheck }: { data: AnalyticsTagPayload; busy: string; onRecheck: () => void }) {
  const { settings, status } = data;
  let tone = 'text-green-700';
  let text = __('Installed. Visits are recorded from now on.', 'digispot-ai');
  if (status.blocked_by === 'no_id') {
    tone = 'text-amber-800';
    text = __('Add your measurement ID below to start.', 'digispot-ai');
  } else if (status.blocked_by === 'other_tag') {
    tone = 'text-gray-700';
    text = sprintf(_x('Your site already sends data to Google Analytics through %s. Nothing to install.', '%s: plugin or theme', 'digispot-ai'), settings.detected.source);
  } else if (status.blocked_by === 'environment') {
    tone = 'text-gray-700';
    text = sprintf(_x('This is a %s site, so the tag stays off until the site is live.', '%s: environment type', 'digispot-ai'), status.environment);
  }
  const unchecked = settings.detected.checked_at !== '' && !settings.detected.ok;
  return (
    <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
      <span className={`font-medium ${tone}`}>{text}</span>
      {unchecked && <span className="text-gray-500">{__('Could not check for an existing tag.', 'digispot-ai')}</span>}
      {settings.detected.gtm && status.blocked_by !== 'other_tag' && (
        <span className="basis-full text-amber-800">
          {__('Google Tag Manager is on your site. If your Tag Manager container already sends data to Google Analytics, turn this tag off, or every visit is counted twice.', 'digispot-ai')}
        </span>
      )}
      {(status.blocked_by === 'other_tag' || unchecked) && (
        <Button size="sm" variant="ghost" className="h-7 px-2 text-xs" disabled={!!busy} onClick={onRecheck}>
          {busy === 'detect' ? __('Checking…', 'digispot-ai') : __('Check again', 'digispot-ai')}
        </Button>
      )}
    </div>
  );
}
