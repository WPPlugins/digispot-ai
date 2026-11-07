import { useCallback, useEffect, useState, type ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Bot, CheckCircle2, ChevronRight, FileText, Radar, ShieldCheck, Sparkles, XCircle } from 'lucide-react';
import { PageHeader } from '../components/ui/page-header';
import { Card, CardContent } from '../components/ui/card';
import { Badge } from '../components/ui/badge';
import AppNotice from '../components/ui/app-notice';
import { ListSkeleton } from '../components/ui/skeleton';
import { toUserApiMessage } from '../api/apiErrors';
import { AddonSlot } from '../sdk/AddonSlot';
import { SearchAiSteps } from '../components/keywords/SearchAiSteps';
import { getAiVisibility, type AiCrawlerAccess, type AiVisibility as Data } from '../api/aiVisibilityApi';

type Tone = 'success' | 'warning' | 'default' | 'outline';

/** One area: what it is, where it stands, and the screen that manages it. */
function Area({ icon, title, status, tone, to, action, children }: { icon: ReactNode; title: string; status: string; tone: Tone; to: string; action: string; children: ReactNode }) {
  return (
    <Card>
      <CardContent className="flex h-full flex-col gap-3 p-4">
        <div className="flex items-start justify-between gap-3">
          <div className="flex items-center gap-2">
            <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-md bg-brand-50 text-brand-600">{icon}</span>
            <h2 className="text-sm font-semibold text-gray-900">{title}</h2>
          </div>
          <Badge variant={tone}>{status}</Badge>
        </div>
        <div className="flex-1 text-xs text-gray-600">{children}</div>
        <Link to={to} className="inline-flex items-center gap-1 self-start text-xs font-semibold text-brand-600 hover:underline">
          {action}
          <ChevronRight size={14} />
        </Link>
      </CardContent>
    </Card>
  );
}

function CrawlerList({ items }: { items: AiCrawlerAccess[] }) {
  return (
    <ul className="mt-1 flex flex-wrap gap-1.5">
      {items.map((c) => (
        <li key={c.id} className={`inline-flex items-center gap-1 rounded border px-1.5 py-0.5 text-2xs ${c.allowed ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-red-200 bg-red-50 text-red-800'}`}>
          {c.allowed ? <CheckCircle2 size={11} /> : <XCircle size={11} />}
          {c.name}
        </li>
      ))}
    </ul>
  );
}

function CrawlersArea({ d }: { d: Data }) {
  const { managed, search, training } = d.crawlers;
  const blockedSearch = search.filter((c) => !c.allowed).length;
  const blockedTraining = training.filter((c) => !c.allowed).length;
  let status = __('Open to AI search', 'digispot-ai');
  let tone: Tone = 'success';
  if (!d.site_public) {
    status = __('Site hidden from search', 'digispot-ai');
    tone = 'warning';
  } else if (!managed) {
    status = __('Not managed here', 'digispot-ai');
    tone = 'outline';
  } else if (blockedSearch > 0) {
    status = __('AI search blocked', 'digispot-ai');
    tone = 'warning';
  }
  return (
    <Area icon={<ShieldCheck size={16} />} title={__('AI crawler access', 'digispot-ai')} status={status} tone={tone} to="/technical/robots" action={__('Manage in Robots.txt', 'digispot-ai')}>
      {!managed ? (
        <p>{__('Digispot is not writing your robots.txt (the module is off, another SEO plugin manages it, or a robots.txt file sits on the server), so it cannot show which AI crawlers it lets in.', 'digispot-ai')}</p>
      ) : (
        <div className="space-y-2.5">
          <div>
            <p className="font-medium text-gray-800">{__('AI search: fetch pages so assistants can cite and link them', 'digispot-ai')}</p>
            <CrawlerList items={search} />
            {blockedSearch > 0 && <p className="mt-1 text-amber-700">{__('Blocked crawlers here keep your pages out of those assistants’ answers.', 'digispot-ai')}</p>}
          </div>
          <div>
            <p className="font-medium text-gray-800">{__('Model training: content collected to train AI models', 'digispot-ai')}</p>
            <CrawlerList items={training} />
            <p className="mt-1 text-gray-500">
              {blockedTraining > 0
                ? __('Blocking training crawlers is your choice; it does not affect AI search or Google rankings.', 'digispot-ai')
                : __('Allowed. You can block these without affecting AI search or Google rankings.', 'digispot-ai')}
            </p>
          </div>
        </div>
      )}
    </Area>
  );
}

function TrafficArea({ d }: { d: Data }) {
  const c = d.crawl_log;
  if (!c.module_enabled) {
    return (
      <Area icon={<Radar size={16} />} title={__('AI crawls and AI visits', 'digispot-ai')} status={__('Off', 'digispot-ai')} tone="outline" to="/settings/modules" action={__('Turn on Crawl Log in Modules', 'digispot-ai')}>
        <p>{__('Crawl Log records which AI crawlers fetch your pages and the visitors who arrive from ChatGPT, Claude, Perplexity, Gemini or Copilot. It is off until you turn it on.', 'digispot-ai')}</p>
      </Area>
    );
  }
  return (
    <Area icon={<Radar size={16} />} title={__('AI crawls and AI visits', 'digispot-ai')} status={__('Last 7 days', 'digispot-ai')} tone="default" to="/crawl-log?view=referrals" action={__('Open AI referrals', 'digispot-ai')}>
      <div className="flex gap-6">
        <div>
          <p className="text-lg font-semibold tabular-nums text-gray-900">{c.ai_crawls.toLocaleString()}</p>
          <p>{__('AI crawler requests', 'digispot-ai')}</p>
        </div>
        <div>
          <p className="text-lg font-semibold tabular-nums text-gray-900">{c.referrals.toLocaleString()}</p>
          <p>{__('Visits from AI assistants', 'digispot-ai')}</p>
        </div>
      </div>
      {c.by_platform.length > 0 && (
        <ul className="mt-2 flex flex-wrap gap-x-3 gap-y-1">
          {c.by_platform.map((p) => (
            <li key={p.platform} className="inline-flex items-center gap-1">
              <span className="h-2 w-2 rounded-full" style={{ backgroundColor: p.color }} />
              {p.label} <span className="tabular-nums text-gray-900">{p.hits.toLocaleString()}</span>
            </li>
          ))}
        </ul>
      )}
      <p className="mt-2 text-gray-500">{__('Clicks from Google AI Overviews and AI Mode count as Google search traffic; see Search Console for those.', 'digispot-ai')}</p>
    </Area>
  );
}

function LlmsArea({ d }: { d: Data }) {
  const l = d.llms_txt;
  const live = l.module_enabled && l.enabled;
  return (
    <Area icon={<FileText size={16} />} title="llms.txt" status={live ? __('Published', 'digispot-ai') : __('Off', 'digispot-ai')} tone={live ? 'success' : 'outline'} to={l.module_enabled ? '/appearance/llms' : '/settings/modules'} action={l.module_enabled ? __('Manage llms.txt', 'digispot-ai') : __('Turn on llms.txt in Modules', 'digispot-ai')}>
      <p>{__('A markdown index of your key pages for AI tools that read it. Optional: AI search engines find pages through crawling, your sitemap and robots.txt, and few say they use llms.txt yet.', 'digispot-ai')}</p>
      {live && (
        <a href={l.url} target="_blank" rel="noreferrer" className="mt-1 inline-block font-mono text-2xs text-gray-500 hover:text-brand-600">
          {l.url}
        </a>
      )}
    </Area>
  );
}

function AgentArea({ d }: { d: Data }) {
  const a = d.agent;
  const hours = a.on ? Math.max(1, Math.round((a.until * 1000 - Date.now()) / 3600000)) : 0;
  // "Until you revoke it" approvals carry a far-future expiry; more than a year reads as no end.
  const days = Math.round(hours / 24);
  const access = !a.on
    ? __('Lets an AI assistant you use (Claude, ChatGPT, Cursor) work on this site’s SEO through MCP. This is about your own tools, not how AI search sees the site.', 'digispot-ai')
    : hours > 24 * 366
      ? __('AI agents such as Claude or ChatGPT can read and propose changes until you revoke their access, within your guardrails.', 'digispot-ai')
      : hours > 48
        ? sprintf(
            /* translators: %d: days left */
            _n('AI agents such as Claude or ChatGPT can read and propose changes for about %d more day, within your guardrails.', 'AI agents such as Claude or ChatGPT can read and propose changes for about %d more days, within your guardrails.', days, 'digispot-ai'),
            days,
          )
        : sprintf(
            /* translators: %d: hours left */
            _n('AI agents such as Claude or ChatGPT can read and propose changes for about %d more hour, within your guardrails.', 'AI agents such as Claude or ChatGPT can read and propose changes for about %d more hours, within your guardrails.', hours, 'digispot-ai'),
            hours,
          );
  return (
    <Area
      icon={<Bot size={16} />}
      title={__('AI agent access', 'digispot-ai')}
      status={a.on ? __('On', 'digispot-ai') : __('Off', 'digispot-ai')}
      tone={a.on ? 'warning' : 'outline'}
      to={a.module_enabled ? '/ai-agent' : '/settings/modules'}
      action={a.module_enabled ? __('Manage AI Agent', 'digispot-ai') : __('Turn on AI Agent in Modules', 'digispot-ai')}
    >
      <p>{access}</p>
    </Area>
  );
}

/**
 * Search & AI → AI Visibility: how AI assistants reach this site. `embedded` = below an add-on's
 * page on the same tab (Pro's AI answers or its locked teaser), so it drops the page header and
 * the step bar that page already shows.
 */
export default function AiVisibility({ embedded = false }: { embedded?: boolean }) {
  const [data, setData] = useState<Data | null>(null);
  const [error, setError] = useState<string | null>(null);
  const dataset = window.digispotAiData;
  const showSteps = !embedded && !!(dataset?.proTeasers || dataset?.addons?.['digispot-ai-pro']);

  const load = useCallback(() => {
    setError(null);
    getAiVisibility()
      .then(setData)
      .catch((e) => setError(toUserApiMessage(e)));
  }, []);
  useEffect(load, [load]);

  return (
    <div className="space-y-4">
      {embedded ? (
        <div>
          <h2 className="text-sm font-semibold text-gray-900">{__('Can AI assistants reach this site?', 'digispot-ai')}</h2>
          <p className="text-xs text-gray-600">{__('Everything that decides how AI assistants see this site. Each part is managed on its own screen.', 'digispot-ai')}</p>
        </div>
      ) : (
        <PageHeader
          title={__('AI Visibility', 'digispot-ai')}
          description={__('Everything that decides how AI assistants see this site, in one place. Each part is managed on its own screen.', 'digispot-ai')}
          icon={<Sparkles size={18} className="text-brand-600" />}
        />
      )}
      {showSteps && <SearchAiSteps current="ai" />}
      {error && <AppNotice variant="error" message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: load }} />}
      {!data && !error && <ListSkeleton rows={4} />}
      {data && (
        <div className="grid grid-cols-1 gap-3 xl:grid-cols-2">
          <CrawlersArea d={data} />
          <TrafficArea d={data} />
          <LlmsArea d={data} />
          <AgentArea d={data} />
          <AddonSlot name="ai-visibility.cards" className="contents" />
        </div>
      )}
    </div>
  );
}
