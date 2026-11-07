import { useCallback, useEffect, useState } from 'react';
import { ExternalLink, Loader2 } from 'lucide-react';
import { __, _x, sprintf } from '@wordpress/i18n';
import { PageHeader } from '../components/ui/page-header';
import { Card, CardContent } from '../components/ui/card';
import { Badge } from '../components/ui/badge';
import { Button } from '../components/ui/button';
import { Switch } from '../components/ui/switch';
import AppNotice, { type AppNoticeData } from '../components/ui/app-notice';
import { CollapsibleSection } from '../components/ui/collapsible-section';
import { ListSkeleton } from '../components/ui/skeleton';
import { CrownIcon } from '../components/ui/premium-mark';
import { toUserApiMessage } from '../api/apiErrors';
import { activatePro, fetchProStatus, setProTeasers, type ProStatus } from '../api/proApi';
import { useAccess, invalidateAccess } from '../hooks/useAccess';
import { AddonSlot } from '../sdk/AddonSlot';

const WORDPRESS_CONNECTED_APPS_URL = 'https://app.digispot.ai/settings/connected-apps/wordpress?utm_source=wp_plugin&utm_medium=pro_setup';

function StatusBadge({ s }: { s: ProStatus }) {
  if (!s.installed) return <Badge variant="outline">{__('Not installed', 'digispot-ai')}</Badge>;
  if (!s.active) return <Badge variant="warning">{sprintf(_x('Installed v%s, inactive', '%s: version', 'digispot-ai'), s.version)}</Badge>;
  if (s.api_ok === false) return <Badge variant="warning">{__('Active but needs an update', 'digispot-ai')}</Badge>;
  return <Badge variant="success">{sprintf(_x('Active v%s', '%s: version', 'digispot-ai'), s.version)}</Badge>;
}

/** Settings → Pro: whether Digispot AI Pro is on this site, and how to add it. */
export default function ProSettings() {
  const [status, setStatus] = useState<ProStatus | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);
  const [notice, setNotice] = useState<AppNoticeData | null>(null);
  const [steps, setSteps] = useState<string[] | null>(null);
  const [uploadOpen, setUploadOpen] = useState(false);
  const { access } = useAccess();

  const load = useCallback(() => {
    setError(null);
    fetchProStatus()
      .then((s) => {
        setStatus(s);
        setUploadOpen(!s.installed);
      })
      .catch((e) => setError(toUserApiMessage(e)));
  }, []);
  useEffect(load, [load]);

  const run = async () => {
    setPending(true);
    setNotice(null);
    try {
      const r = await activatePro();
      if (r.action === 'manual') {
        setSteps(r.steps);
        setUploadOpen(true);
        setNotice({ variant: 'info', message: r.message });
      } else {
        invalidateAccess();
        setNotice({
          variant: 'success',
          message: __('Digispot AI Pro is active. Reload to see its tabs.', 'digispot-ai'),
          action: { label: __('Reload', 'digispot-ai'), onClick: () => window.location.reload() },
        });
        load();
      }
    } catch (e) {
      setNotice({ variant: 'error', message: toUserApiMessage(e), action: { label: __('Retry', 'digispot-ai'), onClick: run } });
    } finally {
      setPending(false);
    }
  };

  const toggleTeasers = async (enabled: boolean) => {
    if (!status) return;
    setStatus({ ...status, teasers: enabled });
    try {
      await setProTeasers(enabled);
      setNotice({
        variant: 'success',
        message: enabled ? __('Pro tabs are shown again. Reload to see them.', 'digispot-ai') : __('Pro tabs are hidden. Reload to update the menu.', 'digispot-ai'),
        action: { label: __('Reload', 'digispot-ai'), onClick: () => window.location.reload() },
      });
    } catch (e) {
      setStatus({ ...status, teasers: !enabled });
      setNotice({ variant: 'error', message: toUserApiMessage(e) });
    }
  };

  const upload = steps ?? [
    __('Install and activate Digispot AI 1.0.3 or later, and keep it active.', 'digispot-ai'),
    __('Download the Digispot AI Pro zip from your Digispot account.', 'digispot-ai'),
    __('In WordPress, open Plugins → Add New → Upload Plugin, choose the zip, click Install Now, then activate Digispot AI Pro.', 'digispot-ai'),
    __('If the site is not connected, create a WordPress key in your Digispot AI account and connect it in Digispot AI → Settings → AI Provider. There is no separate Pro licence key.', 'digispot-ai'),
  ];

  return (
    <div className="max-w-3xl space-y-3">
      <PageHeader
        title={__('Digispot AI Pro', 'digispot-ai')}
        description={__('Rank tracking, AI answer tracking and more, added to this plugin as a separate download.', 'digispot-ai')}
        icon={<CrownIcon size={16} />}
      />
      {notice && <AppNotice {...notice} onDismiss={() => setNotice(null)} />}
      {error && <AppNotice variant="error" message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: load }} />}
      {!status && !error && <ListSkeleton rows={3} />}
      {status && (
        <>
          <Card>
            <CardContent className="flex flex-col gap-3 p-4">
              <div className="flex flex-wrap items-center gap-2">
                <StatusBadge s={status} />
              </div>
              {access?.plan && (
                <p className="text-xs text-gray-600">{sprintf(_x('Plan: %s', '%s: plan name', 'digispot-ai'), access.plan.charAt(0) + access.plan.slice(1).toLowerCase())}</p>
              )}
              <p className="text-xs text-gray-600">{__('Pro is included in every paid Digispot AI plan, with no separate purchase.', 'digispot-ai')}</p>
              <div className="flex flex-wrap items-center gap-2">
                {!status.installed && (
                  <>
                    <Button asChild>
                      <a href={status.download_url} target="_blank" rel="noreferrer">{__('Download Pro from your account', 'digispot-ai')} <ExternalLink /></a>
                    </Button>
                    <Button asChild variant="outline">
                      <a href={status.pro_url} target="_blank" rel="noreferrer">{__('See paid plans', 'digispot-ai')} <ExternalLink /></a>
                    </Button>
                  </>
                )}
                {status.installed && !status.active && (
                  <Button onClick={run} disabled={pending || !status.can_activate}>
                    {pending && <Loader2 className="animate-spin" />}
                    {__('Activate', 'digispot-ai')}
                  </Button>
                )}
                {status.api_ok === false && (
                  <span className="text-xs text-gray-700">
                    {status.dormant_reason || __('Digispot AI Pro needs an update to work with this version of Digispot AI.', 'digispot-ai')}{' '}
                    {status.plugins_url && <a href={status.plugins_url} className="font-medium text-brand-600 hover:underline">{__('Open Plugins', 'digispot-ai')}</a>}
                  </span>
                )}
                {status.installed && !status.active && !status.can_activate && (
                  <span className="text-xs text-gray-600">{__('A site administrator who can activate plugins needs to activate it.', 'digispot-ai')}</span>
                )}
              </div>
            </CardContent>
          </Card>
          <AddonSlot name="settings.pro" className="space-y-3" />
          {!status.registered && (
            <Card>
              <CardContent className="flex items-center justify-between gap-4 p-4">
                <div>
                  <p className="text-sm font-medium text-gray-900">{__('Show Pro tabs', 'digispot-ai')}</p>
                  <p className="text-xs text-gray-600">{__('Shows Rankings, AI Visibility, Competitors and Backlinks as locked tabs in Search & AI, and a Pro card on each page’s audit report, until Pro is active. Turn off to hide them.', 'digispot-ai')}</p>
                </div>
                <Switch checked={status.teasers} onCheckedChange={toggleTeasers} aria-label={__('Show Pro tabs', 'digispot-ai')} />
              </CardContent>
            </Card>
          )}
          <CollapsibleSection title={__('Install by uploading the zip', 'digispot-ai')} expanded={uploadOpen} onToggle={() => setUploadOpen((o) => !o)}>
            <ol className="list-decimal space-y-1.5 px-8 py-3 text-xs text-gray-700">
              {upload.map((st) => <li key={st}>{st}</li>)}
            </ol>
            <div className="px-4 pb-3">
              <div className="flex flex-wrap gap-2">
                <Button asChild variant="outline" size="sm">
                  <a href={WORDPRESS_CONNECTED_APPS_URL} target="_blank" rel="noreferrer">{__('Create a WordPress key', 'digispot-ai')} <ExternalLink /></a>
                </Button>
                <Button asChild variant="outline" size="sm">
                  <a href={status.download_url} target="_blank" rel="noreferrer">{__('Open your Digispot account', 'digispot-ai')} <ExternalLink /></a>
                </Button>
              </div>
            </div>
          </CollapsibleSection>
        </>
      )}
    </div>
  );
}
