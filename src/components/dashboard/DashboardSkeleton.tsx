import { Skeleton } from '../ui/skeleton';

/** Overview placeholder in the band layout: summary, KPI row, two-up rows. */
export default function DashboardSkeleton() {
  return (
    <div className="space-y-4" aria-busy="true">
      <Skeleton className="h-24 w-full rounded-card" />
      <div className="space-y-2">
        <Skeleton className="h-4 w-64 rounded" />
        <div className="grid grid-cols-6 gap-px overflow-hidden rounded-card border border-gray-200 bg-gray-200 min-[1600px]:grid-cols-5">
          {[0, 1, 2, 3, 4].map((i) => (
            <div key={i} className={`space-y-2 bg-white p-4 ${i < 3 ? 'col-span-2' : 'col-span-3'} min-[1600px]:col-span-1`}>
              <Skeleton className="h-3 w-24 rounded" />
              <Skeleton className="h-7 w-20 rounded" />
              <Skeleton className="h-3 w-full rounded" />
              <Skeleton className="h-3 w-4/5 rounded" />
            </div>
          ))}
        </div>
      </div>
      <div className="grid grid-cols-12 gap-3">
        <Skeleton className="col-span-6 h-48 rounded-card" />
        <Skeleton className="col-span-6 h-48 rounded-card" />
      </div>
      <div className="grid grid-cols-12 gap-3">
        <Skeleton className="col-span-6 h-40 rounded-card" />
        <Skeleton className="col-span-6 h-40 rounded-card" />
      </div>
    </div>
  );
}
