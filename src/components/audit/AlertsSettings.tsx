import React, { useEffect, useState } from 'react';
import { Loader2 } from 'lucide-react';
import { ToggleSwitch } from '../ui/toggle-switch';
import { RecipientsField } from './RecipientsField';
import AppNotice from '../ui/app-notice';
import { Skeleton } from '../ui/skeleton';
import {
  fetchAlerts,
  saveAlerts,
  sendTestAlert,
  type AlertsSettings as AlertsSettingsData,
} from '../../api/auditPacksApi';
import { __ } from '@wordpress/i18n';

/**
 * "Audit alerts" section on Settings -> Modules, below Audit packs. Optional
 * email (wp_mail only, no Slack) when a critical Site health finding
 * appears — off by default, opt-in only.
 */
export const AlertsSettings: React.FC = () => {
  const [data, setData] = useState<AlertsSettingsData | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [testing, setTesting] = useState(false);
  const [notice, setNotice] = useState<{ variant: 'success' | 'error'; message: string } | null>(null);

  const load = async () => {
    setLoading(true);
    setError(null);
    try {
      setData(await fetchAlerts());
    } catch (e: any) {
      setError(e?.message || __('Could not load alert settings.', 'digispot-ai'));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    load();
  }, []);

  const persist = async (patch: { enabled?: boolean; recipients?: string[] }) => {
    setSaving(true);
    setNotice(null);
    try {
      const updated = await saveAlerts(patch);
      setData(updated);
    } catch (e: any) {
      setNotice({ variant: 'error', message: e?.message || __('Could not save alert settings.', 'digispot-ai') });
    } finally {
      setSaving(false);
    }
  };

  const handleToggle = (enabled: boolean) => {
    if (!data) return;
    setData({ ...data, enabled });
    persist({ enabled });
  };

  const handleTest = async () => {
    setTesting(true);
    setNotice(null);
    try {
      const { sent } = await sendTestAlert();
      setNotice(
        sent
          ? { variant: 'success', message: __('Test email sent.', 'digispot-ai') }
          : { variant: 'error', message: __('The test email could not be sent. Check your site’s mail setup.', 'digispot-ai') },
      );
    } catch (e: any) {
      setNotice({ variant: 'error', message: e?.message || __('Could not send a test email.', 'digispot-ai') });
    } finally {
      setTesting(false);
    }
  };

  return (
    <section>
      <h2 className="mb-2 text-2xs font-semibold uppercase tracking-wider text-gray-400">{__('Audit alerts', 'digispot-ai')}</h2>

      {loading && <Skeleton className="h-24 rounded-card" />}

      {error && !loading && (
        <AppNotice variant="error" title={__('Could not load alert settings', 'digispot-ai')} message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: load }} />
      )}

      {!loading && !error && data && (
        <div className="rounded-card border border-gray-200 bg-white p-3.5 shadow-card">
          <ToggleSwitch
            id="digispot-site-alerts-enabled"
            label={__('Email me when a critical site-wide issue appears', 'digispot-ai')}
            description={__('One email per new issue (HTTPS, sitemap, and more as they\'re added), at most once a week per issue.', 'digispot-ai')}
            checked={data.enabled}
            onChange={handleToggle}
            disabled={saving}
          />

          {notice && (
            <div className="mt-2.5">
              <AppNotice variant={notice.variant} message={notice.message} onDismiss={() => setNotice(null)} />
            </div>
          )}

          <div className="mt-3.5">
            <RecipientsField
              recipients={data.recipients}
              fallback={data.effective_recipients[0]}
              disabled={saving}
              onChange={(recipients) => persist({ recipients })}
            />
          </div>

          <button
            type="button"
            onClick={handleTest}
            disabled={testing}
            className="mt-3.5 inline-flex items-center gap-1.5 rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50 disabled:opacity-60"
          >
            {testing && <Loader2 size={12} className="animate-spin" />}
            {__('Send test email', 'digispot-ai')}
          </button>
        </div>
      )}
    </section>
  );
};

export default AlertsSettings;
