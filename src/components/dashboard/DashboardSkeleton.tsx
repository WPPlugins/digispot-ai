import { Skeleton } from '../ui/skeleton';

/** Placeholder for the score-based cards (health overview and priority hero) while the site score loads. */
export default function DashboardSkeleton() {
  return (
    <div className="space-y-2.5">
      <Skeleton className="h-36 w-full rounded-card" />
      <Skeleton className="h-20 w-full rounded-lg" />
    </div>
  );
}
