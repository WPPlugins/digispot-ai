import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Cloud, Sparkles, Search, Gauge, CheckCircle2, XCircle, ArrowRight, Rocket } from 'lucide-react';
import { PageHeader } from '../components/ui/page-header';
import { Card, CardContent } from '../components/ui/card';
import { getCloudStatus } from '../api/cloudAPI';
import { getProviders } from '../api/aiSettingsApi';
import { apiJson } from '../api/getApi';
import { useGoogleConnectionStatus } from '../hooks/useGoogleConnectionStatus';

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

  useEffect(() => {
    // Digispot Cloud
    getCloudStatus()
      .then((s) => setCloud(s.connected ? 'connected' : 'disconnected'))
      .catch(() => setCloud('disconnected'));

    // PageSpeed API key lives on GET /settings as psi_api_key_configured.
    apiJson<{ psi_api_key_configured?: boolean }>('/settings')
      .then((d) => setPsi(d.psi_api_key_configured ? 'connected' : 'disconnected'))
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
          setAiLabel('Not configured');
        }
      })
      .catch(() => {
        setAi('disconnected');
        setAiLabel('Not configured');
      });

  }, []);

  const rows: ConnectionRow[] = [
    {
      key: 'cloud',
      icon: <Cloud className="h-5 w-5 text-brand-600" />,
      title: 'Digispot Cloud',
      description: 'Full-site crawl audit, backlinks & AI content from the Digispot platform.',
      state: cloud,
      stateLabel: cloud === 'connected' ? 'Connected' : 'Not connected',
      goLabel: cloud === 'connected' ? 'Manage' : 'Connect',
      onGo: () => navigate('/settings/cloud'),
    },
    {
      key: 'ai',
      icon: <Sparkles className="h-5 w-5 text-brand-600" />,
      title: 'AI Provider',
      description: 'Powers one-click AI fixes. Use the managed Digispot AI or your own OpenAI / Anthropic / Gemini key.',
      state: ai,
      stateLabel: aiLabel,
      goLabel: ai === 'connected' ? 'Change' : 'Set up',
      onGo: () => navigate('/settings/ai-provider'),
    },
    {
      key: 'google',
      icon: <Search className="h-5 w-5 text-brand-600" />,
      title: 'Google Services',
      description: 'Search Console & Analytics — real clicks, traffic and rankings.',
      state: googleLoading ? 'unknown' : googleConnectedCount > 0 ? 'connected' : 'disconnected',
      stateLabel: googleLoading ? 'Checking…' : `${googleConnectedCount} of 2 connected`,
      goLabel: 'Manage',
      onGo: () => navigate('/performance'),
    },
    {
      key: 'pagespeed',
      icon: <Gauge className="h-5 w-5 text-brand-600" />,
      title: 'PageSpeed',
      description: 'A Google PageSpeed API key unlocks Core Web Vitals scoring in audits.',
      state: psi,
      stateLabel: psi === 'connected' ? 'Key saved' : psi === 'disconnected' ? 'Not set (optional)' : 'Checking…',
      goLabel: psi === 'connected' ? 'Change' : 'Configure',
      onGo: () => navigate('/settings/pagespeed'),
    },
  ];

  return (
    <div className="space-y-4">
      <PageHeader
        title="Connections"
        description="Connect Digispot to the services it works with. Everything you hook up lives here."
        icon={<Cloud className="h-5 w-5" />}
      />

      <div className="grid gap-3">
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
      </div>

      <Card className="border-dashed border-brand-200 bg-brand-50/40">
        <CardContent className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 p-4">
          <div className="flex items-start gap-3">
            <Rocket className="h-5 w-5 text-brand-600 mt-0.5 shrink-0" />
            <div>
              <p className="text-sm font-semibold text-gray-900">Setup wizard</p>
              <p className="text-xs text-gray-600 mt-0.5">
                Re-run the guided setup for migration, first audit, and AI provider configuration.
              </p>
            </div>
          </div>
          <button
            type="button"
            onClick={() => navigate('/setup-wizard')}
            className="inline-flex flex-none items-center gap-1.5 rounded-lg bg-brand-500 px-3 py-1.5 text-xs font-medium text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 cursor-pointer"
          >
            Open wizard
            <ArrowRight className="h-3.5 w-3.5" />
          </button>
        </CardContent>
      </Card>
    </div>
  );
}
