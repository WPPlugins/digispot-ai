import React from 'react';
import { __ } from '@wordpress/i18n';
import { UI_PERIODS, isTimePeriod, type TimePeriod } from '../lib/period';
import { AppSelect } from './ui/app-select';

export { PERIOD_DAYS, UI_PERIODS, isTimePeriod, periodForDays, type TimePeriod } from '../lib/period';

function periodLabel(period: TimePeriod): string {
  switch (period) {
    case '7d':
      return __('Last 7 days', 'digispot-ai');
    case '14d':
      return __('Last 14 days', 'digispot-ai');
    case '30d':
      return __('Last 30 days', 'digispot-ai');
    case '60d':
      return __('Last 60 days', 'digispot-ai');
    default:
      return __('Last 90 days', 'digispot-ai');
  }
}

interface TimePeriodSelectorProps {
  value: TimePeriod;
  onChange: (period: TimePeriod) => void;
  className?: string;
}

/** One dropdown for every performance view (see PeriodContext). */
const TimePeriodSelector: React.FC<TimePeriodSelectorProps> = ({ value, onChange, className = '' }) => {
  const options = UI_PERIODS.includes(value) ? UI_PERIODS : [...UI_PERIODS, value];
  return (
    <AppSelect
      value={value}
      onChange={(v) => {
        if (isTimePeriod(v)) onChange(v);
      }}
      aria-label={__('Time period selector', 'digispot-ai')}
      size="sm"
      className={`w-auto min-w-[9rem] font-medium text-gray-700 ${className}`}
      options={options.map((p) => ({ value: p, label: periodLabel(p) }))}
    />
  );
};

export default TimePeriodSelector;
