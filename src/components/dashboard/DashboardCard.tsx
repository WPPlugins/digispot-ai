import React from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight } from 'lucide-react';
import { Skeleton } from '../ui/skeleton';

export function DashboardCard({
  title,
  icon,
  actionLabel,
  actionTo,
  children,
  className = '',
}: {
  title: string;
  icon?: React.ReactNode;
  actionLabel?: string;
  actionTo?: string;
  children: React.ReactNode;
  className?: string;
}) {
  return (
    <section
      className={`bg-white rounded-card border border-gray-200 shadow-card hover:shadow-sm transition-all duration-200 flex flex-col min-h-0 h-full ${className}`}
    >
      <header className="px-3.5 py-2.5 bg-gray-50/50 border-b border-gray-100 flex items-center justify-between gap-2 rounded-t-[calc(var(--radius-card)-1px)]">
        <h2 className="text-xs font-semibold text-gray-800 flex items-center min-w-0">
          {icon && <span className="mr-1.5 text-blue-600 shrink-0">{icon}</span>}
          <span className="truncate tracking-tight">{title}</span>
        </h2>
        {actionLabel && actionTo && (
          <Link
            to={actionTo}
            className="text-2xs font-semibold text-blue-600 hover:text-blue-800 inline-flex items-center gap-0.5 whitespace-nowrap transition-colors"
          >
            {actionLabel}
            <ArrowRight size={10} />
          </Link>
        )}
      </header>
      <div className="p-3.5 flex-1 flex flex-col">{children}</div>
    </section>
  );
}

export function DashboardCardSkeleton({ rows = 4 }: { rows?: number }) {
  return (
    <div className="bg-white rounded-xl border border-gray-200 p-3.5 space-y-2.5 shadow-xs">
      <Skeleton className="h-3.5 w-28 rounded-md" />
      {Array.from({ length: rows }).map((_, i) => (
        <Skeleton key={i} className="h-3.5 w-full rounded-md" />
      ))}
    </div>
  );
}

export function WidgetEmpty({
  title,
  body,
  ctaLabel,
  ctaTo,
  icon,
  align = 'center',
}: {
  title: string;
  body: string;
  ctaLabel?: string;
  ctaTo?: string;
  icon?: React.ReactNode;
  align?: 'center' | 'left';
}) {
  const isCenter = align === 'center';
  return (
    <div
      className={`flex flex-col justify-center h-full py-3.5 px-2 ${
        isCenter ? 'items-center text-center' : 'items-start text-left'
      }`}
    >
      {icon && (
        <div className="mb-2 p-2 rounded-full bg-blue-50/80 text-blue-600 inline-flex items-center justify-center">
          {icon}
        </div>
      )}
      <p className="text-xs font-semibold text-gray-800">{title}</p>
      <p className="text-2xs text-gray-500 mt-1 leading-relaxed max-w-xs">{body}</p>
      {ctaLabel && ctaTo && (
        <Link
          to={ctaTo}
          className={`mt-3 inline-flex items-center gap-1 px-3 py-1.5 text-2xs font-semibold rounded-lg bg-blue-600 text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs shadow-xs transition-all duration-150 ${
            isCenter ? 'self-center' : 'self-start'
          }`}
        >
          {ctaLabel}
          <ArrowRight size={10} />
        </Link>
      )}
    </div>
  );
}
