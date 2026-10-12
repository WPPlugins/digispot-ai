import React, { useEffect, useState } from 'react';
import { Eye, Loader2, Mail } from 'lucide-react';
import { __, _x, sprintf } from '@wordpress/i18n';
import { ToggleSwitch } from '../ui/toggle-switch';
import { AppSelect } from '../ui/app-select';
import AppNotice from '../ui/app-notice';
import { Skeleton } from '../ui/skeleton';
import { Button } from '../ui/button';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '../ui/dialog';
import { RecipientsField } from './RecipientsField';
import {
  getReportEmail,
  previewReportEmail,
  saveReportEmail,
  sendTestReportEmail,
  type ReportEmailPatch,
  type ReportEmailPreview,
  type ReportEmailSettings as ReportSettings,
  type ReportFrequency,
  type ReportSection,
} from '../../api/reportsApi';

const FREQUENCY_LABEL: Record<ReportFrequency, string> = {
  weekly: __('Every week (Monday)', 'digispot-ai'),
  biweekly: __('Every two weeks (Monday)', 'digispot-ai'),
  monthly: __('Every month (the 1st)', 'digispot-ai'),
};

const SECTION_LABEL: Record<ReportSection, string> = {
  summary: __('Clicks, impressions, position and site score', 'digispot-ai'),
  keywords: __('Tracked keywords that moved most', 'digispot-ai'),
  pages: __('Pages losing clicks', 'digispot-ai'),
  fixes: __('SEO changes made', 'digispot-ai'),
  health: __('Index status and site-wide issues', 'digispot-ai'),
  next: __('One thing to do next', 'digispot-ai'),
};

function formatWhen(iso: string | null): string {
  if (!iso) return '';
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? '' : d.toLocaleString(undefined, { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
}

/**
 * "Email report" card under Settings → Modules, next to Audit alerts. Optional
 * (off by default) weekly/biweekly/monthly SEO summary built from the site's
 * own data; Preview shows exactly what will be sent.
 */
export const ReportEmailSettings: React.FC = () => {
  const [data, setData] = useState<ReportSettings | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [testing, setTesting] = useState(false);
  const [previewing, setPreviewing] = useState(false);
  const [preview, setPreview] = useState<ReportEmailPreview | null>(null);
  const [notice, setNotice] = useState<{ variant: 'success' | 'error' | 'info'; message: string } | null>(null);

  const load = async () => {
    setLoading(true);
    setError(null);
    try {
      setData(await getReportEmail());
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Could not load report settings.', 'digispot-ai'));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    load();
  }, []);

  const persist = async (patch: ReportEmailPatch) => {
    setSaving(true);
    setNotice(null);
    try {
      setData(await saveReportEmail(patch));
    } catch (e) {
      setNotice({ variant: 'error', message: e instanceof Error ? e.message : __('Could not save report settings.', 'digispot-ai') });
    } finally {
      setSaving(false);
    }
  };

  const openPreview = async () => {
    setPreviewing(true);
    setNotice(null);
    try {
      setPreview(await previewReportEmail());
    } catch (e) {
      setNotice({ variant: 'error', message: e instanceof Error ? e.message : __('Could not build the preview.', 'digispot-ai') });
    } finally {
      setPreviewing(false);
    }
  };

  const sendTest = async () => {
    setTesting(true);
    setNotice(null);
    try {
      const { sent } = await sendTestReportEmail();
      setNotice(
        sent
          ? { variant: 'success', message: __('Test report sent.', 'digispot-ai') }
          : { variant: 'error', message: __('The test report could not be sent. Check your site’s mail setup.', 'digispot-ai') },
      );
      void load();
    } catch (e) {
      setNotice({ variant: 'error', message: e instanceof Error ? e.message : __('Could not send a test report.', 'digispot-ai') });
    } finally {
      setTesting(false);
    }
  };

  const lastFailed = !!data?.last_error_at && (!data.last_sent_at || data.last_error_at > data.last_sent_at);

  return (
    <section>
      <h2 className="mb-2 text-2xs font-semibold uppercase tracking-wider text-gray-400">{__('Email report', 'digispot-ai')}</h2>

      {loading && !data && <Skeleton className="h-24 rounded-card" />}

      {error && !loading && (
        <AppNotice variant="error" title={__('Could not load report settings', 'digispot-ai')} message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: load }} />
      )}

      {data && (
        <div className="rounded-card border border-gray-200 bg-white p-3.5 shadow-card">
          <ToggleSwitch
            id="digispot-report-email-enabled"
            label={__('Email me an SEO report', 'digispot-ai')}
            description={__('What changed and what to do next: clicks, tracked keywords, pages losing traffic, fixes made and site setup. Built from your own site data, free.', 'digispot-ai')}
            checked={data.enabled}
            onChange={(enabled) => {
              setData({ ...data, enabled });
              persist({ enabled });
            }}
            disabled={saving}
          />

          {lastFailed && (
            <div className="mt-2.5">
              <AppNotice
                variant="warning"
                message={sprintf(_x('The last report could not be sent (%s). It will try again at the next scheduled time. Check your site’s mail setup.', '%s: date and time', 'digispot-ai'), formatWhen(data.last_error_at))}
              />
            </div>
          )}
          {notice && (
            <div className="mt-2.5">
              <AppNotice variant={notice.variant} message={notice.message} onDismiss={() => setNotice(null)} />
            </div>
          )}

          <div className="mt-3.5 grid gap-3.5 sm:grid-cols-2">
            <div>
              <label htmlFor="digispot-report-frequency" className="mb-1.5 block text-2xs font-semibold uppercase tracking-wider text-gray-400">
                {__('How often', 'digispot-ai')}
              </label>
              <AppSelect
                id="digispot-report-frequency"
                value={data.frequency}
                disabled={saving}
                onChange={(v) => persist({ frequency: v as ReportFrequency })}
                size="sm"
                className="max-w-xs"
                options={(Object.keys(FREQUENCY_LABEL) as ReportFrequency[]).map((f) => ({ value: f, label: FREQUENCY_LABEL[f] }))}
              />
              <p className="mt-1 text-2xs text-gray-500">
                {data.enabled && data.next_send_at
                  ? sprintf(_x('Next report: %s', '%s: date and time', 'digispot-ai'), formatWhen(data.next_send_at))
                  : __('Sent at 8:00 in your site’s time zone.', 'digispot-ai')}
                {data.last_sent_at && ' · ' + sprintf(_x('Last sent: %s', '%s: date and time', 'digispot-ai'), formatWhen(data.last_sent_at))}
              </p>
            </div>
            <RecipientsField
              recipients={data.recipients}
              fallback={data.effective_recipients[0]}
              max={data.max_recipients}
              disabled={saving}
              onChange={(recipients) => persist({ recipients })}
            />
          </div>

          <fieldset className="mt-3.5">
            <legend className="mb-1.5 text-2xs font-semibold uppercase tracking-wider text-gray-400">{__('Include', 'digispot-ai')}</legend>
            <div className="grid gap-1 sm:grid-cols-2">
              {(Object.keys(SECTION_LABEL) as ReportSection[]).map((id) => (
                <label key={id} className="inline-flex items-center gap-2 text-xs text-gray-700">
                  <input
                    type="checkbox"
                    className="rounded border-gray-300 text-brand-600 focus:ring-brand-500"
                    checked={data.sections[id] !== false}
                    disabled={saving}
                    onChange={(e) => {
                      const sections = { ...data.sections, [id]: e.target.checked };
                      setData({ ...data, sections });
                      persist({ sections: { [id]: e.target.checked } });
                    }}
                  />
                  {SECTION_LABEL[id]}
                </label>
              ))}
            </div>
            <p className="mt-1 text-2xs text-gray-500">{__('A part with nothing new is left out, and no email is sent when there is nothing to report.', 'digispot-ai')}</p>
          </fieldset>

          <div className="mt-4 flex flex-wrap items-center gap-2 border-t border-gray-100 pt-3">
            <Button type="button" size="sm" variant="outline" onClick={openPreview} disabled={previewing}>
              {previewing ? <Loader2 size={14} className="animate-spin" /> : <Eye size={14} />}
              {__('Live preview', 'digispot-ai')}
            </Button>
            <Button type="button" size="sm" variant="outline" onClick={sendTest} disabled={testing}>
              {testing ? <Loader2 size={14} className="animate-spin" /> : <Mail size={14} />}
              {__('Send test email', 'digispot-ai')}
            </Button>
          </div>
        </div>
      )}

      <Dialog open={!!preview} onOpenChange={(o) => !o && setPreview(null)}>
        <DialogContent className="max-h-[90vh] w-[calc(100%-2rem)] max-w-3xl overflow-hidden bg-white p-4">
          <DialogHeader>
            <DialogTitle className="pr-6 text-sm">{preview?.subject}</DialogTitle>
          </DialogHeader>
          {preview && !preview.has_content && (
            <AppNotice variant="info" message={__('Nothing to report yet, so no email would be sent right now. This is how an empty report looks.', 'digispot-ai')} />
          )}
          {preview && (
            <iframe
              title={__('Email report preview', 'digispot-ai')}
              srcDoc={preview.html}
              sandbox=""
              className="h-[65vh] w-full rounded-md border border-gray-200"
            />
          )}
        </DialogContent>
      </Dialog>
    </section>
  );
};

export default ReportEmailSettings;
