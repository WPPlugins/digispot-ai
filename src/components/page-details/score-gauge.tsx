import type React from 'react';

interface ScoreGaugeProps {
  score: number;
  issuesCount: number;
  compact?: boolean;
}

export const ScoreGauge: React.FC<ScoreGaugeProps> = ({ score, issuesCount, compact = false }) => {
  const safeScore = Number.isFinite(score) ? Math.max(0, Math.min(100, Math.round(score))) : 0;

  const getScoreConfig = (value: number) => {
    if (value >= 85) {
      return { primary: '#22c55e', secondary: '#16a34a', status: 'Excellent', text: 'text-green-700' };
    }
    if (value >= 70) {
      return { primary: '#eab308', secondary: '#ca8a04', status: 'Good', text: 'text-yellow-700' };
    }
    if (value >= 50) {
      return { primary: '#f97316', secondary: '#ea580c', status: 'Needs Improvement', text: 'text-orange-700' };
    }
    return { primary: '#ef4444', secondary: '#dc2626', status: 'Poor', text: 'text-red-700' };
  };

  const config = getScoreConfig(safeScore);
  const arcLength = Math.PI * 80;
  const progress = (safeScore / 100) * arcLength;

  return (
    <div className={compact ? 'w-full max-w-[240px]' : 'w-full max-w-sm'}>
      <div className="bg-white rounded-xl border border-gray-200 shadow-sm p-4 h-full flex flex-col justify-center">
        <div className="text-center">
          <h2 className="text-sm font-semibold text-gray-900 mb-2">SEO Score</h2>

          <div className="relative w-full mx-auto" style={{ height: compact ? 100 : 120 }}>
            <svg className="w-full h-full" viewBox="0 0 200 110" preserveAspectRatio="xMidYMid meet">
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
              <div className="text-2xs text-gray-500 font-medium uppercase tracking-wide">out of 100</div>
            </div>
          </div>

          <div className="mt-2 mb-3">
            <span
              className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-2xs font-medium bg-gray-50 border border-gray-200 ${config.text}`}
            >
              <span className="w-1.5 h-1.5 rounded-full" style={{ backgroundColor: config.primary }} />
              {config.status}
            </span>
          </div>

          <div className="grid grid-cols-2 gap-3 text-center border-t border-gray-100 pt-3">
            <div>
              <div className="text-lg font-bold text-gray-900 tabular-nums">{issuesCount}</div>
              <div className="text-2xs text-gray-500 uppercase tracking-wide">Issues</div>
            </div>
            <div>
              <div className="text-lg font-bold text-gray-900 tabular-nums">{100 - safeScore}</div>
              <div className="text-2xs text-gray-500 uppercase tracking-wide">To Gain</div>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
};
