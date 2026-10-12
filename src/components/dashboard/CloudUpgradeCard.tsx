import React from 'react';
import { Sparkles, Globe, ArrowUpRight, BarChart3, Activity } from 'lucide-react';
import { __ } from '@wordpress/i18n';
import { digispotAppUrl } from '../../lib/digispotAppUrl';

interface CloudUpgradeCardProps {
  variant?: 'full' | 'compact' | 'sidebar';
  className?: string;
}

export const CloudUpgradeCard: React.FC<CloudUpgradeCardProps> = ({
  variant = 'full',
  className = '',
}) => {
  const ctaUrl = digispotAppUrl('/', 'dashboard_promo', 'upgrade');

  if (variant === 'compact') {
    return (
      <div
        className={`relative overflow-hidden rounded-xl border border-brand-200/90 bg-gradient-to-r from-blue-50/90 via-indigo-50/80 to-blue-50/90 p-4 text-gray-900 shadow-xs ${className}`}
      >
        <div className="absolute top-0 inset-x-0 h-1 bg-gradient-to-r from-blue-500 via-indigo-500 to-purple-500" />
        <div className="pointer-events-none absolute -right-16 -top-16 h-48 w-48 rounded-full bg-brand-200/40 blur-2xl" />
        <div className="relative z-10 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
          <div className="flex items-center gap-3">
            <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-brand-100/90 text-brand-700 border border-brand-200 shadow-2xs">
              <Sparkles className="h-5 w-5 text-brand-600" />
            </div>
            <div>
              <div className="flex items-center gap-2">
                <h4 className="text-xs sm:text-sm font-bold text-gray-900 tracking-tight">
                  {__('Full-Site Deep Crawls & Core Web Vitals Lab', 'digispot-ai')}
                </h4>
                <span className="rounded-full bg-brand-100 px-2 py-0.5 text-3xs font-bold uppercase tracking-wider text-brand-800 border border-brand-200">
                  Digispot AI
                </span>
              </div>
              <p className="text-2xs text-gray-600 mt-0.5">
                {__('Audit unlimited pages, monitor 24/7 Core Web Vitals, and track competitors on Digispot AI.', 'digispot-ai')}
              </p>
            </div>
          </div>
          <a
            href={ctaUrl}
            target="_blank"
            rel="noopener noreferrer"
            className="inline-flex items-center gap-1.5 shrink-0 rounded-lg bg-brand-500 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs px-3.5 py-1.5 text-xs font-semibold text-white shadow-xs hover:shadow-md transition-all hover:scale-[1.02] active:scale-[0.98]"
          >
            <span>{__('Visit Digispot AI', 'digispot-ai')}</span>
            <ArrowUpRight className="h-3.5 w-3.5" />
          </a>
        </div>
      </div>
    );
  }

  return (
    <div
      className={`relative overflow-hidden rounded-xl border border-brand-200/90 bg-gradient-to-br from-blue-50/80 via-indigo-50/70 to-purple-50/60 p-5 sm:p-6 text-gray-900 shadow-xs ${className}`}
    >
      {/* Top radiant gradient accent bar */}
      <div className="absolute top-0 inset-x-0 h-1 bg-gradient-to-r from-blue-500 via-indigo-500 to-purple-500" />

      {/* Subtle ambient light glows */}
      <div className="pointer-events-none absolute -top-20 -right-20 h-64 w-64 rounded-full bg-brand-200/50 blur-3xl" />
      <div className="pointer-events-none absolute -bottom-20 -left-20 h-64 w-64 rounded-full bg-indigo-200/40 blur-3xl" />

      <div className="relative z-10">
        <div className="flex flex-col lg:flex-row items-start lg:items-center justify-between gap-4 pb-4 border-b border-brand-100/90">
          <div className="space-y-1.5">
            <div className="inline-flex items-center gap-1.5 rounded-full bg-brand-100/90 border border-brand-200 px-2.5 py-0.5 text-2xs font-bold text-brand-800 uppercase tracking-wider shadow-2xs">
              <Sparkles className="h-3.5 w-3.5 text-brand-600" />
              <span>{__('DIGISPOT AI CLOUD · PRO EXPANSION', 'digispot-ai')}</span>
            </div>
            <h3 className="text-base sm:text-lg font-extrabold text-gray-900 tracking-tight leading-snug">
              {__('Scale Your SEO with Deep Full-Site Crawls & 24/7 Core Web Vitals', 'digispot-ai')}
            </h3>
            <p className="text-xs text-gray-600 max-w-2xl leading-relaxed">
              {__('Take your search rankings to the next level. Connect your website to Digispot AI for automated multi-page crawling, real-time Google vitals monitoring, and competitor gap intelligence.', 'digispot-ai')}
            </p>
          </div>

          <div className="flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5 shrink-0 w-full lg:w-auto">
            <a
              href={ctaUrl}
              target="_blank"
              rel="noopener noreferrer"
              className="inline-flex items-center justify-center gap-2 rounded-lg bg-brand-500 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs text-white px-4 py-2.5 text-xs font-bold shadow-xs hover:shadow-md hover:scale-[1.02] active:scale-[0.98] transition-all duration-150 group"
            >
              <span>{__('Explore Digispot AI', 'digispot-ai')}</span>
              <ArrowUpRight className="h-4 w-4 group-hover:translate-x-0.5 group-hover:-translate-y-0.5 transition-transform" />
            </a>
          </div>
        </div>

        {/* Feature Grid */}
        <div className="grid grid-cols-1 md:grid-cols-3 gap-3 pt-4">
          <div className="flex items-start gap-3 rounded-xl bg-white/90 hover:bg-white p-3.5 border border-brand-100 hover:border-brand-200 transition-all duration-200 shadow-2xs">
            <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-600 border border-brand-200">
              <Globe className="h-4 w-4 text-brand-600" />
            </div>
            <div>
              <h5 className="text-xs font-bold text-gray-900">{__('Full-Site Deep Crawler', 'digispot-ai')}</h5>
              <p className="text-2xs text-gray-600 mt-0.5 leading-normal">
                {__('Continuous background crawls across 10,000+ URLs with zero server load or WordPress overhead.', 'digispot-ai')}
              </p>
            </div>
          </div>

          <div className="flex items-start gap-3 rounded-xl bg-white/90 hover:bg-white p-3.5 border border-brand-100 hover:border-brand-200 transition-all duration-200 shadow-2xs">
            <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-emerald-50 text-emerald-600 border border-emerald-200">
              <Activity className="h-4 w-4 text-emerald-600" />
            </div>
            <div>
              <h5 className="text-xs font-bold text-gray-900">{__('Core Web Vitals Lab', 'digispot-ai')}</h5>
              <p className="text-2xs text-gray-600 mt-0.5 leading-normal">
                {__('Real Google Chrome UX (CrUX) field reports for LCP, INP, and CLS with live diagnostic alerts.', 'digispot-ai')}
              </p>
            </div>
          </div>

          <div className="flex items-start gap-3 rounded-xl bg-white/90 hover:bg-white p-3.5 border border-brand-100 hover:border-brand-200 transition-all duration-200 shadow-2xs">
            <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-600 border border-brand-200">
              <BarChart3 className="h-4 w-4 text-brand-600" />
            </div>
            <div>
              <h5 className="text-xs font-bold text-gray-900">{__('Competitor Gap Tracker', 'digispot-ai')}</h5>
              <p className="text-2xs text-gray-600 mt-0.5 leading-normal">
                {__('Track competitor search positions, identify keyword ranking gaps, and capture high-intent traffic.', 'digispot-ai')}
              </p>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
};

export default CloudUpgradeCard;
