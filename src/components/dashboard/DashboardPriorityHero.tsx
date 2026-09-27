import { Link } from 'react-router-dom';
import {
  ArrowRight,
  AlertTriangle,
  RefreshCw,
  Sparkles,
  Target,
  Search,
  type LucideIcon,
} from 'lucide-react';
import type { QueueStats } from '../../api/auditQueueApi';
import type { SeoStats } from '../../api/fetchPages';

type HeroTone = 'blue' | 'purple' | 'red' | 'green' | 'amber';

interface PriorityAction {
  tone: HeroTone;
  icon: LucideIcon;
  title: string;
  description: string;
  ctaLabel: string;
  ctaTo: string;
}

/** Subtle compact strip for dashboard next steps. */
const TONE_STYLES: Record<
  HeroTone,
  { shell: string; icon: string; link: string }
> = {
  blue: {
    shell: 'border-blue-200/80 bg-blue-50/50 text-brand-950',
    icon: 'text-blue-600',
    link: 'text-blue-700 hover:text-brand-900',
  },
  purple: {
    shell: 'border-indigo-200/80 bg-indigo-50/50 text-indigo-950',
    icon: 'text-indigo-600',
    link: 'text-indigo-700 hover:text-indigo-900',
  },
  red: {
    shell: 'border-rose-200/80 bg-rose-50/60 text-rose-950',
    icon: 'text-rose-600',
    link: 'text-rose-700 hover:text-rose-900',
  },
  green: {
    shell: 'border-emerald-200/80 bg-emerald-50/50 text-emerald-950',
    icon: 'text-emerald-600',
    link: 'text-emerald-700 hover:text-emerald-900',
  },
  amber: {
    shell: 'border-amber-200/80 bg-amber-50/50 text-amber-950',
    icon: 'text-amber-600',
    link: 'text-amber-800 hover:text-amber-950',
  },
};

function resolvePriorityAction(input: {
  auditInProgress: boolean;
  hasScores: boolean;
  queueStats: QueueStats | null;
  seoStats: SeoStats | null;
  gscConnected: boolean;
  ga4Connected: boolean;
}): PriorityAction | null {
  const { auditInProgress, hasScores, queueStats, seoStats, gscConnected, ga4Connected } = input;

  if (auditInProgress && queueStats) {
    const done = queueStats.completed;
    const total = queueStats.total || done + queueStats.pending + queueStats.processing;
    return {
      tone: 'amber',
      icon: RefreshCw,
      title: `Analyzing your site (${done}/${total} pages)`,
      description: 'Runs in the background — you can keep working.',
      ctaLabel: 'View progress',
      ctaTo: '/seo-audit',
    };
  }

  if (!hasScores) {
    return {
      tone: 'blue',
      icon: Target,
      title: 'Run your first SEO audit',
      description: 'Score your pages and surface issues to fix.',
      ctaLabel: 'Run audit',
      ctaTo: '/seo-audit',
    };
  }

  const critical = seoStats?.critical_issues ?? 0;
  if (critical > 0) {
    return {
      tone: 'red',
      icon: AlertTriangle,
      title: `${critical} critical issue${critical === 1 ? '' : 's'} need attention`,
      description: 'Review and fix in bulk with AI.',
      ctaLabel: 'Open AI Fixes',
      ctaTo: '/ai-seo',
    };
  }

  if (!gscConnected || !ga4Connected) {
    const missing: string[] = [];
    if (!gscConnected) missing.push('Search Console');
    if (!ga4Connected) missing.push('Analytics');
    return {
      tone: 'purple',
      icon: Sparkles,
      title: `Connect Google ${missing.join(' & ')}`,
      description: 'Unlock live organic clicks, impressions, and traffic trends.',
      ctaLabel: 'Connect',
      ctaTo: '/performance',
    };
  }

  const issues = seoStats?.total_issues ?? 0;
  if (issues > 0) {
    return {
      tone: 'amber',
      icon: AlertTriangle,
      title: `${issues} SEO issue${issues === 1 ? '' : 's'} to optimize`,
      description: 'Improve search visibility with recommended fixes.',
      ctaLabel: 'Review issues',
      ctaTo: '/ai-seo',
    };
  }

  return null;
}

export interface DashboardPriorityHeroProps {
  auditInProgress: boolean;
  hasScores: boolean;
  queueStats: QueueStats | null;
  seoStats: SeoStats | null;
  gscConnected: boolean;
  ga4Connected: boolean;
}

export default function DashboardPriorityHero(props: DashboardPriorityHeroProps) {
  const action = resolvePriorityAction(props);
  if (!action) return null;

  const styles = TONE_STYLES[action.tone];
  const Icon = action.icon;
  const iconSpin = action.tone === 'amber';

  return (
    <div
      className={`rounded-lg border px-3.5 py-2 flex items-center justify-between gap-3 text-xs shadow-2xs ${styles.shell}`}
      role="status"
      aria-label="Suggested next step"
    >
      <div className="flex items-center gap-2 min-w-0">
        <Icon
          size={14}
          className={`shrink-0 ${styles.icon} ${iconSpin ? 'animate-spin' : ''}`}
          aria-hidden
        />
        <div className="flex items-center gap-1.5 truncate">
          <span className="font-semibold text-gray-900">{action.title}</span>
          <span className="text-gray-400 hidden sm:inline">·</span>
          <span className="text-gray-600 hidden sm:inline">{action.description}</span>
        </div>
      </div>
      <Link
        to={action.ctaTo}
        className={`inline-flex shrink-0 items-center gap-1 text-2xs font-semibold hover:underline ${styles.link}`}
      >
        <span>{action.ctaLabel}</span>
        <ArrowRight size={11} />
      </Link>
    </div>
  );
}
