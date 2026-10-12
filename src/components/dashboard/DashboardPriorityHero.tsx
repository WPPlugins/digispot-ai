import { Link } from 'react-router-dom';
import {
  ArrowRight,
  AlertTriangle,
  RefreshCw,
  Sparkles,
  Target,
  type LucideIcon,
} from 'lucide-react';
import type { QueueStats } from '../../api/auditQueueApi';
import type { SeoStats } from '../../api/fetchPages';
import { __, _n, _x, _nx, sprintf } from '@wordpress/i18n';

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
    shell: 'border-blue-200/60 bg-gradient-to-r from-blue-50/90 to-white text-brand-950 shadow-sm shadow-blue-500/5',
    icon: 'text-blue-600 drop-shadow-sm',
    link: 'text-blue-700 hover:text-brand-900',
  },
  purple: {
    shell: 'border-indigo-200/60 bg-gradient-to-r from-indigo-50/90 to-white text-indigo-950 shadow-sm shadow-indigo-500/5',
    icon: 'text-indigo-600 drop-shadow-sm',
    link: 'text-indigo-700 hover:text-indigo-900',
  },
  red: {
    shell: 'border-rose-200/60 bg-gradient-to-r from-rose-50/90 to-white text-rose-950 shadow-sm shadow-rose-500/5',
    icon: 'text-rose-600 drop-shadow-sm',
    link: 'text-rose-700 hover:text-rose-900',
  },
  green: {
    shell: 'border-emerald-200/60 bg-gradient-to-r from-emerald-50/90 to-white text-emerald-950 shadow-sm shadow-emerald-500/5',
    icon: 'text-emerald-600 drop-shadow-sm',
    link: 'text-emerald-700 hover:text-emerald-900',
  },
  amber: {
    shell: 'border-amber-200/60 bg-gradient-to-r from-amber-50/90 to-white text-amber-950 shadow-sm shadow-amber-500/5',
    icon: 'text-amber-600 drop-shadow-sm',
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
  opportunities?: { count: number; clicks: number } | null;
}): PriorityAction | null {
  const { auditInProgress, hasScores, queueStats, seoStats, gscConnected, ga4Connected, opportunities } = input;

  if (auditInProgress && queueStats) {
    // Same arithmetic as the Page Score progress: failed pages are finished too.
    const done = queueStats.completed + queueStats.failed;
    const total = Math.max(queueStats.total, done + queueStats.pending + queueStats.processing);
    const pct = Math.min(100, Math.round((done / Math.max(1, total)) * 100));
    return {
      tone: 'amber',
      icon: RefreshCw,
      // With scores already shown, this run is a re-check: say so, or "24 of 88" reads as "only 24 pages analyzed".
      title: hasScores
        ? sprintf(_x('Re-checking your pages (%1$s%%)', '%1$s: percentage complete', 'digispot-ai'), pct)
        : sprintf(_x('Analyzing your site (%1$s%%)', '%1$s: percentage complete', 'digispot-ai'), pct),
      description: hasScores
        ? sprintf(_x('%1$s of %2$s pages re-checked. Scores above update as each page finishes.', '%1$s: done, %2$s: total', 'digispot-ai'), done, total)
        : sprintf(_x('%1$s of %2$s pages completed. Runs in the background.', '%1$s: done, %2$s: total', 'digispot-ai'), done, total),
      ctaLabel: __('View progress', 'digispot-ai'),
      ctaTo: '/seo-audit',
    };
  }

  if (!hasScores) {
    return {
      tone: 'blue',
      icon: Target,
      title: __('Run your first SEO audit', 'digispot-ai'),
      description: __('Score your pages and surface issues to fix.', 'digispot-ai'),
      ctaLabel: __('Run audit', 'digispot-ai'),
      ctaTo: '/seo-audit',
    };
  }

  const critical = seoStats?.critical_issues ?? 0;
  if (critical > 0) {
    return {
      tone: 'red',
      icon: AlertTriangle,
      title: sprintf(_nx('%s critical issue needs attention', '%s critical issues need attention', critical, '%s: number of critical issues', 'digispot-ai'), critical),
      // The top row shows the score; this strip is the action, with the full backlog for scale.
      description: (seoStats?.total_issues ?? 0) > critical
        ? sprintf(_n('Fix these first, then %s more open issue. Review and fix in bulk with AI.', 'Fix these first, then %s more open issues. Review and fix in bulk with AI.', (seoStats?.total_issues ?? 0) - critical, 'digispot-ai'), ((seoStats?.total_issues ?? 0) - critical).toLocaleString())
        : __('Review and fix in bulk with AI.', 'digispot-ai'),
      ctaLabel: __('Open AI Fixes', 'digispot-ai'),
      ctaTo: '/ai-seo?ai_filter=0',
    };
  }

  // Real search data beats generic issue counts: page-2 queries worth a meaningful push.
  if (gscConnected && opportunities && opportunities.count >= 3 && opportunities.clicks >= 20) {
    return {
      tone: 'green',
      icon: Target,
      title: sprintf(_x('%1$s page-2 queries could win ~%2$s clicks/mo', '%1$s: count, %2$s: clicks', 'digispot-ai'), opportunities.count, opportunities.clicks),
      description: __('Small pushes on pages that already rank close to page 1.', 'digispot-ai'),
      ctaLabel: __('See what to fix first', 'digispot-ai'),
      ctaTo: '/performance',
    };
  }
  if (!gscConnected || !ga4Connected) {
    const missing: string[] = [];
    if (!gscConnected) missing.push(__('Search Console', 'digispot-ai'));
    if (!ga4Connected) missing.push(__('Analytics', 'digispot-ai'));
    return {
      tone: 'purple',
      icon: Sparkles,
      title: sprintf(_x('Connect Google %s', '%s: Google services to connect, e.g. Search Console & Analytics', 'digispot-ai'), missing.join(' & ')),
      description: __('Unlock live organic clicks, impressions, and traffic trends.', 'digispot-ai'),
      ctaLabel: __('Connect', 'digispot-ai'),
      ctaTo: '/performance',
    };
  }

  const issues = seoStats?.total_issues ?? 0;
  if (issues > 0) {
    return {
      tone: 'amber',
      icon: AlertTriangle,
      title: sprintf(_nx('%s SEO issue to optimize', '%s SEO issues to optimize', issues, '%s: issues', 'digispot-ai'), issues),
      description: __('Improve search visibility with recommended fixes.', 'digispot-ai'),
      ctaLabel: __('Review issues', 'digispot-ai'),
      ctaTo: '/ai-seo?ai_filter=0',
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
  opportunities?: { count: number; clicks: number } | null;
}

export default function DashboardPriorityHero(props: DashboardPriorityHeroProps) {
  const action = resolvePriorityAction(props);
  if (!action) return null;

  const styles = TONE_STYLES[action.tone];
  const Icon = action.icon;
  const iconSpin = action.icon === RefreshCw;

  return (
    <div
      className={`rounded-xl border px-5 py-3 flex flex-col sm:flex-row sm:items-center justify-between gap-4 text-sm transition-all duration-300 hover:shadow-md ${styles.shell}`}
      role="status"
      aria-label={__('Suggested next step', 'digispot-ai')}
    >
      <div className="flex items-center gap-3.5 min-w-0">
        <div className="p-2 bg-white/60 backdrop-blur-sm rounded-lg shadow-2xs border border-white/40">
          <Icon
            size={18}
            className={`shrink-0 ${styles.icon} ${iconSpin ? 'animate-spin' : ''}`}
            aria-hidden
          />
        </div>
        <div className="flex flex-col min-w-0">
          <span className="font-bold text-gray-900 tracking-tight text-xs">{action.title}</span>
          <span className="text-gray-600 text-xs mt-0.5">{action.description}</span>
        </div>
      </div>
      <Link
        to={action.ctaTo}
        className={`inline-flex shrink-0 items-center justify-center gap-1.5 px-4 py-2 rounded-lg text-xs font-semibold bg-white border border-gray-200/60 shadow-sm hover:shadow hover:-translate-y-0.5 active:translate-y-0 transition-all duration-200 ${styles.link}`}
      >
        <span>{action.ctaLabel}</span>
        <ArrowRight size={14} />
      </Link>
    </div>
  );
}
