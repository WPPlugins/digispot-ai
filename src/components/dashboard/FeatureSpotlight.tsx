import React, { useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight, Bot, ChevronDown, CheckCircle2, Search, Sparkles, Wand2 } from 'lucide-react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { canAccess } from '../../lib/access';

const STORAGE_KEY = 'digispot_spotlight_compact';

interface Feature {
  id: string;
  to: string;
  icon: React.ReactNode;
  badge: string;
  title: string;
  body: string;
  proof: string;
  cta: string;
  tone: 'brand' | 'emerald';
}

const TONES = {
  brand: {
    bar: 'from-brand-300 to-brand-500',
    tile: 'border-brand-200 bg-brand-50 text-brand-600',
    badge: 'border-brand-200 bg-brand-50 text-brand-700',
    check: 'text-brand-500',
  },
  emerald: {
    bar: 'from-emerald-300 to-emerald-500',
    tile: 'border-emerald-200 bg-emerald-50 text-emerald-600',
    badge: 'border-emerald-200 bg-emerald-50 text-emerald-700',
    check: 'text-emerald-500',
  },
};

function features(openIssues: number | null): Feature[] {
  const list: Feature[] = [
    {
      id: 'ai-fixes',
      to: '/ai-seo',
      icon: <Wand2 size={18} aria-hidden="true" />,
      badge: __('AI', 'digispot-ai'),
      title: __('Fix issues with AI', 'digispot-ai'),
      body: __('Titles, descriptions, alt text — preview, then apply.', 'digispot-ai'),
      proof:
        openIssues && openIssues > 0
          ? sprintf(_n('%s open issue to review', '%s open issues to review', openIssues, 'digispot-ai'), openIssues.toLocaleString())
          : __('You preview every fix', 'digispot-ai'),
      cta: __('Fix with AI', 'digispot-ai'),
      tone: 'brand',
    },
  ];
  if (canAccess('admin') && window.digispotAiData?.aiAgents !== false) {
    list.push({
      id: 'ai-agent',
      to: '/ai-agent',
      icon: <Bot size={18} aria-hidden="true" />,
      badge: __('New', 'digispot-ai'),
      title: __('AI agent', 'digispot-ai'),
      body: __('Claude or Cursor fixes many issues in one run.', 'digispot-ai'),
      proof: __('Approval on by default', 'digispot-ai'),
      cta: __('Set up the agent', 'digispot-ai'),
      tone: 'brand',
    });
  }
  list.push({
    id: 'keywords',
    to: '/content/keywords',
    icon: <Search size={18} aria-hidden="true" />,
    badge: __('Included', 'digispot-ai'),
    title: __('Keywords', 'digispot-ai'),
    body: __('Estimated searches and competition per page.', 'digispot-ai'),
    proof: __('Daily lookups included', 'digispot-ai'),
    cta: __('Explore keywords', 'digispot-ai'),
    tone: 'emerald',
  });
  return list;
}

function readCompact(): boolean {
  try {
    return localStorage.getItem(STORAGE_KEY) === '1';
  } catch {
    return false;
  }
}

/** Dashboard spotlight for the features that do the most work for the user. */
export default function FeatureSpotlight({ openIssues }: { openIssues: number | null }) {
  const [compact, setCompact] = useState(readCompact);
  const items = features(openIssues);

  const toggle = () => {
    const next = !compact;
    setCompact(next);
    try {
      localStorage.setItem(STORAGE_KEY, next ? '1' : '0');
    } catch {
      // Private mode: the choice lasts for this visit only.
    }
  };

  if (compact) {
    return (
      <section aria-label={__('Do more with AI', 'digispot-ai')} className="flex flex-wrap items-center gap-2">
        <span className="inline-flex items-center gap-1 text-2xs font-semibold uppercase tracking-wider text-gray-500">
          <Sparkles size={12} className="text-brand-500" aria-hidden="true" />
          {__('Do more with AI', 'digispot-ai')}
        </span>
        {items.map((f) => (
          <Link
            key={f.id}
            to={f.to}
            className="group inline-flex items-center gap-1.5 rounded-full border border-gray-200 bg-white px-2.5 py-1 text-xs font-medium text-gray-700 transition-colors hover:border-brand-300 hover:text-brand-700"
          >
            <span className={`[&>svg]:h-3.5 [&>svg]:w-3.5 ${TONES[f.tone].tile.split(' ').pop()}`}>{f.icon}</span>
            {f.cta}
            <ArrowRight size={12} className="transition-transform group-hover:translate-x-0.5" aria-hidden="true" />
          </Link>
        ))}
        <button type="button" onClick={toggle} className="ml-auto text-2xs font-medium text-gray-500 hover:text-brand-700">
          {__('Show details', 'digispot-ai')}
        </button>
      </section>
    );
  }

  return (
    <section aria-label={__('Do more with AI', 'digispot-ai')} className="space-y-1.5">
      <div className="flex items-center justify-between px-0.5">
        <h2 className="inline-flex items-center gap-1.5 text-2xs font-semibold uppercase tracking-wider text-gray-500">
          <Sparkles size={12} className="text-brand-500" aria-hidden="true" />
          {__('Do more with AI', 'digispot-ai')}
        </h2>
        <button
          type="button"
          onClick={toggle}
          className="inline-flex items-center gap-0.5 text-2xs font-medium text-gray-500 hover:text-brand-700"
          aria-label={__('Show the AI features as a compact row', 'digispot-ai')}
        >
          {__('Compact', 'digispot-ai')}
          <ChevronDown size={12} aria-hidden="true" />
        </button>
      </div>
      <div className={`grid grid-cols-1 gap-2.5 ${items.length === 3 ? 'md:grid-cols-3' : 'md:grid-cols-2'}`}>
        {items.map((f, i) => (
          <Link
            key={f.id}
            to={f.to}
            className="ds-fade-up group relative flex items-start gap-3 overflow-hidden rounded-card border border-gray-200 bg-white px-3 py-2.5 shadow-card transition-all duration-200 hover:-translate-y-0.5 hover:border-brand-300 hover:shadow-card-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-400"
            style={{ animationDelay: `${i * 70}ms` }}
          >
            <span className={`ds-sheen absolute inset-x-0 top-0 h-0.5 overflow-hidden bg-gradient-to-r ${TONES[f.tone].bar}`} aria-hidden="true" />
            <span className={`ds-glow-once mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-lg border shadow-2xs [&>svg]:h-3.5 [&>svg]:w-3.5 ${TONES[f.tone].tile}`}>
              {f.icon}
            </span>
            <span className="min-w-0 flex-1">
              <span className="flex items-center gap-1.5">
                <span className="text-xs font-bold tracking-tight text-gray-900">{f.title}</span>
                <span className={`shrink-0 rounded-full border px-1.5 py-px text-3xs font-bold uppercase tracking-wider ${TONES[f.tone].badge}`}>
                  {f.badge}
                </span>
              </span>
              <span className="mt-0.5 block text-2xs leading-snug text-gray-600">{f.body}</span>
              <span className="mt-1 flex items-center gap-1 text-2xs font-medium text-gray-700">
                <CheckCircle2 size={10} className={`shrink-0 ${TONES[f.tone].check}`} aria-hidden="true" />
                {f.proof}
              </span>
            </span>
            <ArrowRight size={14} className="mt-0.5 shrink-0 self-center text-brand-600 transition-transform duration-200 group-hover:translate-x-0.5" aria-hidden="true" />
          </Link>
        ))}
      </div>
    </section>
  );
}
