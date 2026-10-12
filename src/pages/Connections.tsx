import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Cloud, Sparkles, Search, Gauge, CheckCircle2, XCircle, ArrowRight, Rocket } from 'lucide-react';
import { PageHeader } from '../components/ui/page-header';
import { Card, CardContent } from '../components/ui/card';
import { getCloudStatus } from '../api/cloudAPI';
import { getProviders } from '../api/aiSettingsApi';
import { apiJson } from '../api/getApi';
import { useGoogleConnectionStatus } from '../hooks/useGoogleConnectionStatus';
import AnalyticsTagCard from '../components/connections/AnalyticsTagCard';
import { __, _x, sprintf } from '@wordpress/i18n';

/**
 * Settings → Connections: one place to see the status of every external
 * service the plugin talks to, each linking to its full config. This is a
 * status HUB — it does not duplicate the connect forms, it surfaces state and
 * routes to where each is configured (Cloud/AI here, Google under Performance).
 */

type ConnState = 'connected' | 'disconnected' | 'unknown';

interface ConnectionRow {
  key: string;
  icon: React.ReactNode;
  title: string;
  description: string;
  state: ConnState;
  /** Human label for the connected/disconnected state. */
  stateLabel: string;
  /** Where the user goes to configure this. */
  goLabel: string;
  onGo: () => void;
}

const StatePill = ({ state, label }: { state: ConnState; label: string }) => {
  if (state === 'connected') {
    return (
      <span className="inline-flex items-center gap-1.5 rounded-full bg-green-50 px-2.5 py-1 text-xs font-semibold text-green-700">
        <CheckCircle2 className="h-3.5 w-3.5" /> {label}
      </span>
    );
  }
  if (state === 'disconnected') {
    return (
      <span className="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-xs font-semibold text-gray-500">
        <XCircle className="h-3.5 w-3.5" /> {label}
      </span>
    );
  }
  return (
    <span className="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-xs font-medium text-gray-400">
      {label}
    </span>
  );
};

export default function Connections() {
  const navigate = useNavigate();
  const [cloud, setCloud] = useState<ConnState>('unknown');
  const [ai, setAi] = useState<ConnState>('unknown');
  const [aiLabel, setAiLabel] = useState('Checking…');
  const { loading: googleLoading, connectedCount: googleConnectedCount } =
    useGoogleConnectionStatus();
  const [psi, setPsi] = useState<ConnState>('unknown');
  const [psiSource, setPsiSource] = useState<'google_key' | 'digispot' | ''>('');

  useEffect(() => {
    // Digispot AI
    getCloudStatus()
      .then((s) => setCloud(s.connected ? 'connected' : 'disconnected'))
      .catch(() => setCloud('disconnected'));

    // PageSpeed API key lives on GET /settings as psi_api_key_configured.
    // PageSpeed works with an own Google key or, for free, through the Digispot account.
    apiJson<{ psi_api_key_configured?: boolean; pagespeed_available?: boolean; pagespeed_source?: 'google_key' | 'digispot' | '' }>('/settings')
      .then((d) => {
        const available = d.pagespeed_available ?? !!d.psi_api_key_configured;
        setPsi(available ? 'connected' : 'disconnected');
        setPsiSource(d.pagespeed_source ?? (d.psi_api_key_configured ? 'google_key' : ''));
      })
      .catch(() => setPsi('disconnected'));

    // AI provider — connected if a provider is selected (managed or BYOK with key)
    getProviders()
      .then((s) => {
        const active = s.providers.find((p) => p.id === s.selected);
        if (active) {
          setAi('connected');
          setAiLabel(active.label);
        } else {
          setAi('disconnected');
          setAiLabel(__('Not configured', 'digispot-ai'));
        }
      })
      .catch(() => {
        setAi('disconnected');
        setAiLabel(__('Not configured', 'digispot-ai'));
      });

  }, []);

  const rows: ConnectionRow[] = [
    {
      key: 'cloud',
      icon: <Cloud className="h-5 w-5 text-brand-600" />,
      title: __('Digispot AI', 'digispot-ai'),
      description: __('Free keyword demand, real-user Core Web Vitals, domain age and PageSpeed — plus rank tracking, backlinks & AI content from the Digispot platform.', 'digispot-ai'),
      state: cloud,
      stateLabel: cloud === 'connected' ? __('Connected', 'digispot-ai') : __('Not connected', 'digispot-ai'),
      goLabel: cloud === 'connected' ? __('Manage', 'digispot-ai') : __('Connect', 'digispot-ai'),
      onGo: () => navigate('/settings/cloud'),
    },
    {
      key: 'ai',
      icon: <Sparkles className="h-5 w-5 text-brand-600" />,
      title: __('AI Provider', 'digispot-ai'),
      description: __('Powers one-click AI fixes. Use the managed Digispot AI or your own OpenAI / Anthropic / Gemini key.', 'digispot-ai'),
      state: ai,
      stateLabel: aiLabel,
      goLabel: ai === 'connected' ? __('Change', 'digispot-ai') : __('Set up', 'digispot-ai'),
      onGo: () => navigate('/settings/ai-provider'),
    },
    {
      key: 'google',
      icon: <Search className="h-5 w-5 text-brand-600" />,
      title: __('Google Services', 'digispot-ai'),
      description: __('Search Console & Analytics — real clicks, traffic and rankings.', 'digispot-ai'),
      state: googleLoading ? 'unknown' : googleConnectedCount > 0 ? 'connected' : 'disconnected',
      stateLabel: googleLoading ? __('Checking…', 'digispot-ai') : sprintf(_x('%s of 2 connected', '%s: google connected count', 'digispot-ai'), googleConnectedCount),
      goLabel: __('Manage', 'digispot-ai'),
      onGo: () => navigate('/performance'),
    },
    {
      key: 'pagespeed',
      icon: <Gauge className="h-5 w-5 text-brand-600" />,
      title: __('PageSpeed', 'digispot-ai'),
      description: __('Lab performance + Core Web Vitals in audits. Free through your Digispot account, or bring your own Google API key.', 'digispot-ai'),
      state: psi,
      stateLabel:
        psi === 'connected'
          ? psiSource === 'digispot'
            ? __('Via Digispot account', 'digispot-ai')
            : __('Key saved', 'digispot-ai')
          : psi === 'disconnected'
            ? __('Not set (optional)', 'digispot-ai')
            : __('Checking…', 'digispot-ai'),
      goLabel: psi === 'connected' ? __('Change', 'digispot-ai') : __('Configure', 'digispot-ai'),
      onGo: () => navigate('/settings/pagespeed'),
    },
  ];

  return (
    <div className="space-y-4">
      <PageHeader
        title={__('Connections', 'digispot-ai')}
        description={__('Connect Digispot to the services it works with. Everything you hook up lives here.', 'digispot-ai')}
        icon={<Cloud className="h-5 w-5" />}
      />

      <div className="grid grid-cols-1 gap-3">
        {rows.map((row) => (
          <Card key={row.key}>
            <CardContent className="flex items-center gap-4 py-4">
              <div className="flex h-10 w-10 flex-none items-center justify-center rounded-lg bg-gray-50">
                {row.icon}
              </div>
              <div className="min-w-0 flex-1">
                <div className="flex items-center gap-2.5">
                  <h3 className="text-sm font-semibold text-gray-900">{row.title}</h3>
                  <StatePill state={row.state} label={row.stateLabel} />
                </div>
                <p className="mt-0.5 text-xs text-gray-500">{row.description}</p>
              </div>
              <button
                onClick={row.onGo}
                className="inline-flex flex-none items-center gap-1.5 rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 transition-colors hover:border-brand-400 hover:text-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40"
              >
                {row.goLabel}
                <ArrowRight className="h-3.5 w-3.5" />
              </button>
            </CardContent>
          </Card>
        ))}
        <AnalyticsTagCard />
      </div>

      <Card className="border-dashed border-brand-200 bg-brand-50/40">
        <CardContent className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 p-4">
          <div className="flex items-start gap-3">
            <Rocket className="h-5 w-5 text-brand-600 mt-0.5 shrink-0" />
            <div>
              <p className="text-sm font-semibold text-gray-900">{__('Setup wizard', 'digispot-ai')}</p>
              <p className="text-xs text-gray-600 mt-0.5">
                {__('Re-run the guided setup for migration, first audit, and AI provider configuration.', 'digispot-ai')}
              </p>
            </div>
          </div>
          <button
            type="button"
            onClick={() => navigate('/setup-wizard')}
            className="inline-flex flex-none items-center gap-1.5 rounded-lg bg-brand-500 px-3 py-1.5 text-xs font-medium text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 cursor-pointer"
          >
            {__('Open wizard', 'digispot-ai')}
            <ArrowRight className="h-3.5 w-3.5" />
          </button>
        </CardContent>
      </Card>
    </div>
  );
}
