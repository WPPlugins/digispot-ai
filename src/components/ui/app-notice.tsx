import React from 'react';
import { AlertCircle, AlertTriangle, CheckCircle2, Info, X } from 'lucide-react';
import { cn } from '../../lib/utils';
import { __ } from '@wordpress/i18n';

export type AppNoticeVariant = 'success' | 'error' | 'warning' | 'info';

export interface AppNoticeData {
  variant: AppNoticeVariant;
  title?: string;
  message: string;
  action?: {
    label: string;
    onClick: () => void;
  };
  /** Auto-hide after this many ms (e.g. success toasts). */
  autoDismissMs?: number;
}

interface AppNoticeProps extends AppNoticeData {
  onDismiss?: () => void;
  className?: string;
  /** Extra content under the message (lists, buttons). */
  children?: React.ReactNode;
}

const VARIANT_STYLES: Record<
  AppNoticeVariant,
  { container: string; icon: React.ReactNode; role: 'alert' | 'status' }
> = {
  success: {
    container: 'border-green-500 bg-green-50 text-green-900',
    icon: <CheckCircle2 size={20} className="shrink-0 text-green-600" aria-hidden />,
    role: 'status',
  },
  error: {
    container: 'border-red-500 bg-red-50 text-red-900',
    icon: <AlertCircle size={20} className="shrink-0 text-red-600" aria-hidden />,
    role: 'alert',
  },
  warning: {
    container: 'border-amber-500 bg-amber-50 text-amber-900',
    icon: <AlertTriangle size={20} className="shrink-0 text-amber-600" aria-hidden />,
    role: 'alert',
  },
  info: {
    container: 'border-brand-500 bg-blue-50 text-brand-900',
    icon: <Info size={20} className="shrink-0 text-blue-600" aria-hidden />,
    role: 'status',
  },
};

/**
 * Inline app-level notice — WordPress admin notice pattern (left accent bar).
 * Use for OAuth results, global errors, and other cross-page feedback.
 */
export const AppNotice: React.FC<AppNoticeProps> = ({
  variant,
  title,
  message,
  action,
  onDismiss,
  className,
  children,
}) => {
  const styles = VARIANT_STYLES[variant];

  return (
    <div
      role={styles.role}
      aria-live={styles.role === 'alert' ? 'assertive' : 'polite'}
      className={cn('border-l-4 p-4 rounded-r-md shadow-sm', styles.container, className)}
    >
      <div className="flex gap-3">
        <div className="pt-0.5">{styles.icon}</div>
        <div className="min-w-0 flex-1">
          {title && <p className="text-sm font-semibold">{title}</p>}
          <p className={cn('text-sm', title ? 'mt-0.5 opacity-90' : '')}>{message}</p>
          {children}
          {action && (
            <button
              type="button"
              onClick={action.onClick}
              className="mt-2 text-sm font-medium underline underline-offset-2 hover:no-underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 rounded-sm"
            >
              {action.label}
            </button>
          )}
        </div>
        {onDismiss && (
          <button
            type="button"
            onClick={onDismiss}
            className="shrink-0 self-start rounded-md p-1 text-current opacity-60 hover:opacity-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40"
            aria-label={__('Dismiss notice', 'digispot-ai')}
          >
            <X size={16} />
          </button>
        )}
      </div>
    </div>
  );
};

export default AppNotice;
