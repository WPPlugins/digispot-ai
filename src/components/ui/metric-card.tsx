import React from 'react';
import { TrendingUp, TrendingDown, Minus } from 'lucide-react';

export interface MetricCardProps {
  label: string;
  value: number | string;
  /** Previous-period value — used to calculate the trend badge. */
  previousValue?: number | null;
  /**
   * Percent change already computed by the caller (shown as "x.x%"); used
   * instead of previousValue when set. Never pass an absolute difference here.
   */
  delta?: number | null;
  format?: 'number' | 'decimal' | 'percent' | 'duration';
  /**
   * When true the colour logic is inverted: a negative change (e.g. Position
   * moving from 8 → 5) renders as green-positive instead of red.
   */
  invertColor?: boolean;
  loading?: boolean;
  /** Optional tooltip text shown on hover over the info icon. */
  hint?: string;
}

/**
 * Compact KPI card used across the Search Console and Analytics tabs.
 * Shows a metric value with an optional period-over-period trend badge.
 */
export const MetricCard: React.FC<MetricCardProps> = ({
  label,
  value,
  previousValue,
  delta,
  format = 'number',
  invertColor = false,
  loading = false,
  hint,
}) => {
  if (loading) {
    return (
      <div className="bg-white border border-gray-200 rounded-xl p-4 shadow-xs animate-pulse">
        <div className="h-3 bg-gray-200 rounded w-3/4 mb-3"></div>
        <div className="h-7 bg-gray-200 rounded w-1/2"></div>
      </div>
    );
  }

  const numericValue = typeof value === 'number' ? value : 0;

  // Calculate trend — prefer the explicit `delta` prop from the API.
  let trendPercent: number | null = null;
  let trendDirection: 'up' | 'down' | 'neutral' = 'neutral';

  if (delta !== undefined && delta !== null) {
    trendPercent = delta;
    if (Math.abs(delta) < 0.1) {
      trendDirection = 'neutral';
    } else if (delta > 0) {
      trendDirection = 'up';
    } else {
      trendDirection = 'down';
    }
  } else if (previousValue !== undefined && previousValue !== null && previousValue !== 0) {
    const change = numericValue - previousValue;
    trendPercent = (change / Math.abs(previousValue)) * 100;
    if (Math.abs(trendPercent) < 0.1) {
      trendDirection = 'neutral';
    } else if (trendPercent > 0) {
      trendDirection = 'up';
    } else {
      trendDirection = 'down';
    }
  }

  // Colour: green = good, red = bad. invertColor flips the meaning
  // (e.g. Position going down is an improvement).
  const isPositive = invertColor
    ? trendDirection === 'down'
    : trendDirection === 'up';
  const isNegative = invertColor
    ? trendDirection === 'up'
    : trendDirection === 'down';

  // Format display value
  let displayValue: string;
  if (typeof value === 'string') {
    displayValue = value;
  } else if (format === 'decimal') {
    displayValue = numericValue.toFixed(1);
  } else if (format === 'percent') {
    displayValue = `${numericValue.toFixed(2)}%`;
  } else if (format === 'duration') {
    const m = Math.floor(numericValue / 60);
    const s = Math.round(numericValue % 60);
    displayValue = `${m}:${s.toString().padStart(2, '0')}`;
  } else {
    displayValue = numericValue.toLocaleString();
  }

  return (
    <div className="bg-white border border-gray-200 rounded-xl p-4 shadow-xs hover:border-gray-300 transition-colors" title={hint}>
      <div className="text-2xs font-semibold text-gray-500 uppercase tracking-wider mb-1.5 flex items-center justify-between">
        <span className="truncate">{label}</span>
        {hint && <span className="text-gray-400 cursor-help ml-1">&#9432;</span>}
      </div>
      <div className="flex items-center justify-between">
        <div className="text-2xl font-bold text-gray-900 tabular-nums">{displayValue}</div>
        {trendPercent !== null && (
          <div className={`inline-flex items-center px-1.5 py-0.5 rounded text-2xs font-bold ${
            isPositive
              ? 'text-emerald-700 bg-emerald-50 border border-emerald-200'
              : isNegative
                ? 'text-rose-700 bg-rose-50 border border-rose-200'
                : 'text-gray-600 bg-gray-50 border border-gray-200'
          }`}>
            {trendDirection === 'up' && <TrendingUp size={11} className="mr-0.5" />}
            {trendDirection === 'down' && <TrendingDown size={11} className="mr-0.5" />}
            {trendDirection === 'neutral' && <Minus size={11} className="mr-0.5" />}
            <span>{Math.abs(trendPercent).toFixed(1)}%</span>
          </div>
        )}
      </div>
    </div>
  );
};
