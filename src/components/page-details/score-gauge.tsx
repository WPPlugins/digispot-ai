import type React from 'react';
import { __ } from '@wordpress/i18n';

interface ScoreGaugeProps {
  score: number;
  compact?: boolean;
}

/**
 * The page's overall SEO score (the stored audit score, same number as the
 * page lists) as a half-ring with its grade. Issue counts live next to it on
 * the report, so the gauge shows only the score.
 */
export const ScoreGauge: React.FC<ScoreGaugeProps> = ({ score, compact = false }) => {
  const safeScore = Number.isFinite(score) ? Math.max(0, Math.min(100, Math.round(score))) : 0;

  const getScoreConfig = (value: number) => {
    // Same grade bands as the audit and every page list (80 / 60 / 40).
    if (value >= 80) {
      return { primary: '#22c55e', secondary: '#16a34a', status: __('Excellent', 'digispot-ai'), text: 'text-green-700' };
    }
    if (value >= 60) {
      return { primary: '#eab308', secondary: '#ca8a04', status: __('Good', 'digispot-ai'), text: 'text-yellow-700' };
    }
    if (value >= 40) {
      return { primary: '#f97316', secondary: '#ea580c', status: __('Needs Improvement', 'digispot-ai'), text: 'text-orange-700' };
    }
    return { primary: '#ef4444', secondary: '#dc2626', status: __('Poor', 'digispot-ai'), text: 'text-red-700' };
  };

  const config = getScoreConfig(safeScore);
  const arcLength = Math.PI * 80;
  const progress = (safeScore / 100) * arcLength;

  return (
    <div className={`text-center ${compact ? 'w-full max-w-[200px]' : 'w-full max-w-sm'}`}>
      <h2 className="text-xs font-semibold text-gray-900">{__('SEO Score', 'digispot-ai')}</h2>

      <div className="relative w-full mx-auto" style={{ height: compact ? 92 : 120 }}>
        <svg className="w-full h-full" viewBox="0 0 200 110" preserveAspectRatio="xMidYMid meet" aria-hidden="true">
          <defs>
            <linearGradient id="trackGradient" x1="0%" y1="0%" x2="100%" y2="0%">
              <stop offset="0%" stopColor="#f1f5f9" />
              <stop offset="100%" stopColor="#e2e8f0" />
            </linearGradient>
            <linearGradient id="progressGradient" x1="0%" y1="0%" x2="100%" y2="0%">
              <stop offset="0%" stopColor={config.primary} />
              <stop offset="100%" stopColor={config.secondary} />
            </linearGradient>
          </defs>

          <path
            d="M 20 90 A 80 80 0 0 1 180 90"
            stroke="url(#trackGradient)"
            strokeWidth="14"
            fill="none"
            strokeLinecap="round"
          />
          <path
            d="M 20 90 A 80 80 0 0 1 180 90"
            stroke="url(#progressGradient)"
            strokeWidth="14"
            fill="none"
            strokeLinecap="round"
            strokeDasharray={`${progress} ${arcLength}`}
            className="transition-all duration-700 ease-out"
          />
        </svg>

        <div className="absolute inset-x-0 bottom-0 flex flex-col items-center">
          <div className={`text-3xl font-bold tabular-nums ${config.text}`}>{safeScore}</div>
          <div className="text-2xs text-gray-500 font-medium uppercase tracking-wide">{__('out of 100', 'digispot-ai')}</div>
        </div>
      </div>

      <span
        className={`mt-1.5 inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-2xs font-medium bg-gray-50 border border-gray-200 ${config.text}`}
      >
        <span className="w-1.5 h-1.5 rounded-full" style={{ backgroundColor: config.primary }} aria-hidden="true" />
        {config.status}
      </span>
    </div>
  );
};
