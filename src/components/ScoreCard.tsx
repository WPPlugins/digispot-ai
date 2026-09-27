import React from 'react';
import { ScoreGauge } from './ui/ScoreGauge';

interface ScoreCardProps {
  score: number;
  title: string;
  description?: string;
  size?: 'sm' | 'md' | 'lg';
}

/**
 * Compact score tile: a full-circle radial dial with a title above and an
 * optional caption below. No card chrome of its own — the caller places it
 * inside whatever panel it needs, so it shrinks to its content (no empty space
 * or wrapping card padding).
 */
const ScoreCard: React.FC<ScoreCardProps> = ({ score, title, description, size = 'md' }) => {
  const gaugeSize = size === 'sm' ? 84 : size === 'lg' ? 128 : 104;

  return (
    <div className="flex flex-col items-center justify-center text-center">
      <h3 className="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-500">{title}</h3>
      <ScoreGauge score={score} size={gaugeSize} />
      {description && (
        <p className="mt-1.5 max-w-[180px] text-2xs leading-snug text-gray-500">{description}</p>
      )}
    </div>
  );
};

export default ScoreCard;
