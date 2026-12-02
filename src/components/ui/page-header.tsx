import type React from 'react';
import { InfoTooltip } from './info-tooltip';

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
    <div className={`flex flex-wrap items-start justify-between gap-x-4 gap-y-2 border-b border-gray-200 pb-2 mb-3 ${className}`}>
      <div className="flex items-start gap-2.5 min-w-0">
        {icon && (
          <span className="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-md bg-brand-50 text-brand-500">
            {icon}
          </span>
        )}
        <div className="flex min-w-0 items-center gap-2">
          <h1 className="min-w-0 break-words text-lg font-semibold tracking-tight text-gray-900">{title}</h1>
          {description && <InfoTooltip content={description} />}
        </div>
      </div>
      {/* Actions drop under the title when the row is too narrow (phones). */}
      {actions && <div className="flex max-w-full shrink-0 flex-wrap items-center gap-2">{actions}</div>}
    </div>
  );
};
