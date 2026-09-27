import React from 'react';

/** Tiny SVG sparkline for dashboard KPI cards. */
export default function MiniSparkline({
  values,
  color = '#2563eb',
  className = '',
}: {
  values: number[];
  color?: string;
  className?: string;
}) {
  if (values.length < 2) {
    return <div className={`h-8 ${className}`} />;
  }

  const min = Math.min(...values);
  const max = Math.max(...values);
  const span = max - min || 1;
  const w = 120;
  const h = 32;
  const pts = values
    .map((v, i) => {
      const x = (i / (values.length - 1)) * w;
      const y = h - ((v - min) / span) * (h - 4) - 2;
      return `${x.toFixed(1)},${y.toFixed(1)}`;
    })
    .join(' ');

  return (
    <svg
      viewBox={`0 0 ${w} ${h}`}
      className={`w-full h-8 ${className}`}
      preserveAspectRatio="none"
      aria-hidden
    >
      <polyline fill="none" stroke={color} strokeWidth="1.75" strokeLinejoin="round" points={pts} />
    </svg>
  );
}
