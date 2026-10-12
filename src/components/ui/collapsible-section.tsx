import React from 'react';
import { ChevronDown } from 'lucide-react';

interface CollapsibleSectionProps {
  title: React.ReactNode;
  count?: number;
  badge?: React.ReactNode;
  expanded: boolean;
  onToggle: () => void;
  children: React.ReactNode;
  tone?: 'default' | 'critical' | 'warning' | 'info' | 'success';
}

const toneHeader: Record<NonNullable<CollapsibleSectionProps['tone']>, string> = {
  default: 'bg-gray-50 hover:bg-gray-100/80',
  critical: 'bg-red-50/80 hover:bg-red-50',
  warning: 'bg-amber-50/80 hover:bg-amber-50',
  info: 'bg-blue-50/80 hover:bg-blue-50',
  success: 'bg-emerald-50/80 hover:bg-emerald-50',
};

export const CollapsibleSection: React.FC<CollapsibleSectionProps> = ({
  title,
  count,
  badge,
  expanded,
  onToggle,
  children,
  tone = 'default',
}) => (
  <div className="bg-white rounded-xl border border-gray-200 overflow-hidden">
    <button
      type="button"
      onClick={onToggle}
      aria-expanded={expanded}
      className={`w-full px-4 py-2.5 border-b border-gray-200 flex items-center justify-between gap-2 text-left transition-colors ${toneHeader[tone]}`}
    >
      <span className="text-sm font-semibold text-gray-900 flex items-center gap-2 min-w-0">
        {title}
        {count !== undefined && (
          <span className="text-gray-500 font-normal">({count})</span>
        )}
        {badge}
      </span>
      <ChevronDown
        size={18}
        className={`shrink-0 text-gray-500 transition-transform ${expanded ? 'rotate-180' : ''}`}
      />
    </button>
    {expanded && children}
  </div>
);
