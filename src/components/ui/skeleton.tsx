/** Base shimmer block — matches existing animate-pulse patterns in the app. */
export function Skeleton({ className = '' }: { className?: string }) {
  return <div className={`animate-pulse rounded-md bg-gray-200/80 ${className}`.trim()} />;
}

/** Table placeholder with optional search bar and header row. */
export function TableSkeleton({
  rows = 8,
  showSearch = true,
  showHeader = true,
  columns = 5,
}: {
  rows?: number;
  showSearch?: boolean;
  showHeader?: boolean;
  columns?: number;
}) {
  return (
    <div className="bg-white rounded-card border border-gray-200 shadow-card overflow-hidden">
      {showSearch && (
        <div className="p-4 border-b border-gray-200">
          <Skeleton className="h-9 w-full max-w-md" />
        </div>
      )}
      {showHeader && (
        <div className="px-4 py-3 border-b border-gray-100 bg-gray-50/80 flex gap-4">
          {Array.from({ length: columns }).map((_, i) => (
            <Skeleton key={i} className="h-3 flex-1" />
          ))}
        </div>
      )}
      <div className="divide-y divide-gray-100">
        {Array.from({ length: rows }).map((_, row) => (
          <div key={row} className="px-4 py-3 flex items-center gap-4">
            <Skeleton className="h-4 flex-[2]" />
            <Skeleton className="h-4 w-14" />
            <Skeleton className="h-4 w-14" />
            <Skeleton className="h-4 w-20 hidden sm:block" />
            <Skeleton className="h-7 w-16 ml-auto" />
          </div>
        ))}
      </div>
    </div>
  );
}

/** Stacked rows for issue lists and compact widgets. */
export function ListSkeleton({ rows = 5 }: { rows?: number }) {
  return (
    <div className="space-y-3">
      {Array.from({ length: rows }).map((_, i) => (
        <Skeleton key={i} className="h-16 w-full rounded-lg" />
      ))}
    </div>
  );
}

/** Google Performance tab — connection check or data loading. */
export function ServiceTabSkeleton({ metrics = 4 }: { metrics?: number }) {
  return (
    <div className="space-y-4" aria-hidden>
      <div className="flex items-center justify-between gap-3">
        <Skeleton className="h-8 w-48" />
        <Skeleton className="h-9 w-28" />
      </div>
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
        {Array.from({ length: metrics }).map((_, i) => (
          <div key={i} className="bg-white border border-gray-200 rounded-card shadow-card p-4 space-y-2">
            <Skeleton className="h-3 w-20" />
            <Skeleton className="h-7 w-16" />
            <Skeleton className="h-3 w-24" />
          </div>
        ))}
      </div>
      <Skeleton className="h-56 w-full rounded-xl" />
      <Skeleton className="h-48 w-full rounded-xl" />
    </div>
  );
}

/** Page detail route — gauge, info cards, and content blocks. */
export function PageDetailSkeleton() {
  return (
    <div className="space-y-4 max-w-6xl" aria-hidden>
      <div className="flex justify-between gap-4">
        <div className="space-y-2 flex-1">
          <Skeleton className="h-7 w-2/3 max-w-md" />
          <Skeleton className="h-4 w-1/2 max-w-sm" />
        </div>
        <div className="flex gap-2">
          <Skeleton className="h-9 w-28" />
          <Skeleton className="h-9 w-24" />
        </div>
      </div>
      <div className="flex flex-col xl:flex-row gap-6">
        <Skeleton className="h-40 w-full xl:w-56 rounded-xl shrink-0" />
        <div className="flex-1 grid grid-cols-2 gap-3">
          {Array.from({ length: 4 }).map((_, i) => (
            <Skeleton key={i} className="h-20 rounded-lg" />
          ))}
        </div>
      </div>
      <Skeleton className="h-32 w-full rounded-xl" />
      <ListSkeleton rows={3} />
    </div>
  );
}

/** A screen that is still loading its code: title bar, a row of cards, a list. */
export function RouteSkeleton() {
  return (
    <div className="space-y-4" aria-busy="true" aria-hidden>
      <div className="flex items-center justify-between gap-3">
        <Skeleton className="h-7 w-56" />
        <Skeleton className="h-9 w-28" />
      </div>
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
        {Array.from({ length: 4 }).map((_, i) => (
          <Skeleton key={i} className="h-20 rounded-card" />
        ))}
      </div>
      <ListSkeleton rows={4} />
    </div>
  );
}
