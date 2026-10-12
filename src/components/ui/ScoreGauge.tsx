import React from 'react';

interface ScoreGaugeProps {
  score: number | null;
  /** Outer diameter in px. Compact default suits dense admin cards. */
  size?: number;
  strokeWidth?: number;
  /**
   * Optional rendered diameter as a CSS length (e.g. `clamp(72px, 11vh, 120px)`)
   * so the dial can grow with the screen. `size`/`strokeWidth` then only set
   * the ring's proportions (the SVG scales via its viewBox).
   */
  diameter?: string;
  label?: string;
}

/**
 * Compact full-circle radial score dial.
 *
 * Replaces the earlier wide half-circle arc (which read as "thin and stretched"
 * in a card). A full ring at a small diameter is square, balanced, and fills its
 * card without leaving empty space beside it. Colors track the WP-native palette
 * (WP green/amber/red), not off-brand emerald/teal.
 */
export const ScoreGauge: React.FC<ScoreGaugeProps> = ({
  score,
  size = 90,
  strokeWidth = 8,
  diameter,
  label,
}) => {
  const radius = (size - strokeWidth) / 2;
  const circumference = 2 * Math.PI * radius; // full circle
  const center = size / 2;
  const box = diameter ?? `${size}px`;
  // Number scales with the dial so it never crowds the ring at small sizes
  // or looks lost in a large one.
  const fontSize = `max(11px, calc(${box} * 0.3))`;

  // Un-analyzed state: a muted full ring with N/A centered.
  if (score === null) {
    return (
      <div className="flex flex-col items-center justify-center">
        <div className="relative" style={{ width: box, height: box }}>
          <svg viewBox={`0 0 ${size} ${size}`} className="absolute inset-0 h-full w-full">
            <circle
              cx={center}
              cy={center}
              r={radius}
              fill="none"
              stroke="#e5e7eb"
              strokeWidth={strokeWidth}
            />
          </svg>
          <div className="absolute inset-0 flex items-center justify-center">
            <span className="font-semibold text-gray-400" style={{ fontSize: `max(11px, calc(${box} * 0.22))` }}>N/A</span>
          </div>
        </div>
        {label && <span className="mt-1.5 text-2xs font-medium uppercase tracking-wide text-gray-500">{label}</span>}
      </div>
    );
  }

  const percent = Math.max(0, Math.min(100, score));
  const offset = circumference - (percent / 100) * circumference;
  // Displayed number tracks the (clamped, integer) arc so text and ring agree
  // even if a caller passes 87.4 or an out-of-range value.
  const display = Math.round(percent);

  // WP-native semantic colors: green (excellent) / amber (good) / red (poor).
  let strokeHex = '#d63638'; // WP core red
  let textClass = 'text-[#d63638]';
  if (score >= 80) {
    strokeHex = '#00a32a'; // WP core green
    textClass = 'text-[#00a32a]';
  } else if (score >= 60) {
    strokeHex = '#dba617'; // WP core yellow/amber
    textClass = 'text-[#996800]';
  }

  return (
    <div className="flex flex-col items-center justify-center">
      <div className="relative" style={{ width: box, height: box }}>
        {/* Rotated so the arc starts at 12 o'clock and fills clockwise. */}
        <svg viewBox={`0 0 ${size} ${size}`} className="absolute inset-0 h-full w-full -rotate-90">
          {/* Track */}
          <circle
            cx={center}
            cy={center}
            r={radius}
            fill="none"
            stroke="#e5e7eb"
            strokeWidth={strokeWidth}
          />
          {/* Value */}
          <circle
            cx={center}
            cy={center}
            r={radius}
            fill="none"
            stroke={strokeHex}
            strokeWidth={strokeWidth}
            strokeLinecap="round"
            strokeDasharray={circumference}
            strokeDashoffset={offset}
            style={{ transition: 'stroke-dashoffset 1s ease-out' }}
          />
        </svg>
        <div className="absolute inset-0 flex items-center justify-center">
          <span className={`font-bold leading-none tabular-nums ${textClass}`} style={{ fontSize }}>{display}</span>
        </div>
      </div>
      {label && <span className="mt-1.5 text-2xs font-medium uppercase tracking-wide text-gray-500">{label}</span>}
    </div>
  );
};
