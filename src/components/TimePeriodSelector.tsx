import React from 'react';

export type TimePeriod = '7d' | '14d' | '30d' | '90d';

interface TimePeriodSelectorProps {
  value: TimePeriod;
  onChange: (period: TimePeriod) => void;
  className?: string;
}

const TimePeriodSelector: React.FC<TimePeriodSelectorProps> = ({
  value,
  onChange,
  className = '',
}) => {
  const periods: { value: TimePeriod; label: string; short: string }[] = [
    { value: '7d', label: 'Last 7 days', short: '7D' },
    { value: '14d', label: 'Last 14 days', short: '14D' },
    { value: '30d', label: 'Last 30 days', short: '30D' },
    { value: '90d', label: 'Last 90 days', short: '90D (Default)' },
  ];

  return (
    <div
      className={`inline-flex items-center p-0.5 bg-gray-100 border border-gray-200 rounded-lg shadow-2xs ${className}`}
      role="group"
      aria-label="Time period selector"
    >
      {periods.map((period) => (
        <button
          key={period.value}
          type="button"
          onClick={() => onChange(period.value)}
          className={`px-2.5 py-1 text-2xs font-semibold rounded-md transition-all ${
            value === period.value
              ? 'bg-white text-blue-700 shadow-xs font-bold border border-gray-100'
              : 'text-gray-600 hover:text-gray-900 hover:bg-white/40'
          }`}
          title={period.label}
        >
          {period.short}
        </button>
      ))}
    </div>
  );
};

export default TimePeriodSelector;
