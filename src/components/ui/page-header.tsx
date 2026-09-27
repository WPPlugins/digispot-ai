import type React from 'react';

interface PageHeaderProps {
  title: string;
  description?: string;
  icon?: React.ReactNode;
  actions?: React.ReactNode;
  className?: string;
}

/**
 * Compact, consistent page header used across admin screens.
 * Sets the world-class baseline: tight spacing, readable type, WP-blue accent.
 */
export const PageHeader: React.FC<PageHeaderProps> = ({ title, description, icon, actions, className = '' }) => {
  return (
    <div className={`flex items-start justify-between gap-4 border-b border-gray-200 pb-2 mb-3 ${className}`}>
      <div className="flex items-start gap-2.5 min-w-0">
        {icon && (
          <span className="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-md bg-brand-50 text-brand-500">
            {icon}
          </span>
        )}
        <div className="min-w-0">
          <h1 className="text-lg font-semibold text-gray-900 tracking-tight truncate">{title}</h1>
          {description && <p className="text-xs text-gray-500 mt-0.5 leading-snug">{description}</p>}
        </div>
      </div>
      {actions && <div className="flex shrink-0 items-center gap-2">{actions}</div>}
    </div>
  );
};
